<?php

namespace Tablesome\Includes\Modules;

if (!defined('ABSPATH')) {
    exit;
} // Exit if accessed directly

if (!class_exists('\Tablesome\Includes\Modules\Onboarding')) {
    class Onboarding
    {
        public $tablesome_db;
        public $datatable;

        public function __construct()
        {
            $this->tablesome_db = new \Tablesome\Includes\Modules\TablesomeDB\TablesomeDB();
            $this->datatable = new \Tablesome\Includes\Modules\Datatable\Datatable();
        }

        public function init()
        {
            $this->create_email_logs_table();
        }

        public static function email_logs_table_ids()
        {
            $ids = array('publish' => 0, 'draft' => 0);
            $tables = get_posts(array(
                'post_type' => TABLESOME_CPT,
                'post_status' => array('publish', 'draft'),
                'orderby' => 'ID',
                'order' => 'DESC',
                'posts_per_page' => -1,
                'cache_results' => false,
            ));
            foreach ($tables as $table) {
                if ($ids[$table->post_status]) {
                    continue;
                }
                foreach ((array) get_tablesome_table_triggers($table->ID) as $trigger) {
                    if (self::is_email_logs_trigger($trigger)) {
                        $ids[$table->post_status] = (int) $table->ID;
                        break;
                    }
                }
                if ($ids['publish'] && $ids['draft']) {
                    break;
                }
            }
            return $ids;
        }

        private static function is_email_logs_trigger($trigger)
        {
            if (($trigger['integration'] ?? '') !== 'email' || (int) ($trigger['trigger_id'] ?? 0) !== 8
                || (int) ($trigger['status'] ?? 0) !== 1) {
                return false;
            }
            foreach ((array) ($trigger['actions'] ?? array()) as $action) {
                if (($action['integration'] ?? '') === 'tablesome' && (int) ($action['action_id'] ?? 0) === 1
                    && (int) ($action['status'] ?? 0) === 1) {
                    return true;
                }
            }
            return false;
        }

        public function enable_email_logs()
        {
            global $wpdb;
            $name = 'tablesome_email_logs_' . md5(DB_NAME . '|' . $wpdb->prefix);
            if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, 5)) !== '1') {
                return new \WP_Error('email_logs_busy', __('Email Logs setup is in progress.', 'tablesome'), array('status' => 409));
            }

            try {
                $ids = self::email_logs_table_ids();
                if ($ids['publish']) {
                    return $ids['publish'];
                }
                if ($ids['draft']) {
                    $instance = $this->tablesome_db->create_table_instance($ids['draft']);
                    if ($instance->ok) {
                        $published = wp_update_post(array('ID' => $ids['draft'], 'post_status' => 'publish'), true);
                        if (!is_wp_error($published) && $published) {
                            return (int) $published;
                        }
                    }
                } else {
                    $created = $this->create_email_logs_table('publish');
                    if ($created) {
                        return (int) $created;
                    }
                }
                return new \WP_Error('email_logs_failed', __('Could not enable Email Logs.', 'tablesome'), array('status' => 500));
            } finally {
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
            }
        }

        public function create_email_logs_table($status = 'draft')
        {
            $post_id = $this->datatable->post->save(0, $this->get_post_data('Email Logs', 'email-logs-draft-table', 'draft'));
            if (is_wp_error($post_id) || !$post_id) {return 0;}
            $tablesome_data = [
                'columns' => [
                    [
                        'id' => 1,
                        'name' => 'To',
                        'format' => 'text',
                    ],
                    [
                        'id' => 2,
                        'name' => 'Subject',
                        'format' => 'text',
                    ],
                    [
                        'id' => 3,
                        'name' => 'Message',
                        'format' => 'textarea',
                    ],
                    [
                        'id' => 4,
                        'name' => 'Attachments',
                        'format' => 'textarea',
                    ],
                    [
                        'id' => 5,
                        'name' => 'Submission Date',
                        'format' => 'date',
                    ],
                ],
                'meta' => array(
                    'last_column_id' => 5,
                ),
            ];
            set_tablesome_data($post_id, $tablesome_data);
            $table_meta = get_tablesome_data($post_id);
            $triggersmeta = [
                [
                    'status' => 1,
                    'trigger_id' => 8,
                    'integration' => 'email',
                    'actions' => [
                        [
                            'action_id' => 1,
                            'integration' => 'tablesome',
                            'status' => 1,
                            'autodetect_enabled' => 1,
                            'match_columns' => [
                                [
                                    'column_id' => 1,
                                    'column_status' => 'published',
                                    'field_name' => 'to',
                                    'field_type' => 'trigger_source',
                                    'detection_mode' => 'manual',
                                ],
                                [
                                    'column_id' => 2,
                                    'column_status' => 'published',
                                    'field_name' => 'subject',
                                    'field_type' => 'trigger_source',
                                    'detection_mode' => 'manual',
                                ],
                                [
                                    'column_id' => 3,
                                    'column_status' => 'published',
                                    'field_name' => 'message',
                                    'field_type' => 'trigger_source',
                                    'detection_mode' => 'manual',
                                ],
                                [
                                    'column_id' => 4,
                                    'column_status' => 'published',
                                    'field_name' => 'attachments',
                                    'field_type' => 'trigger_source',
                                    'detection_mode' => 'manual',
                                ],
                                [
                                    'column_id' => 5,
                                    'column_status' => 'published',
                                    'detection_mode' => 'enabled',
                                    'field_name' => 'created_at',
                                    'field_type' => 'tablesome_smart_fields',
                                    'field_label' => 'Submission Date',
                                ],
                                [
                                    'column_id' => 0,
                                    'column_status' => 'pending',
                                    'detection_mode' => 'disabled',
                                    'field_name' => 'page_source_url',
                                    'field_type' => 'tablesome_smart_fields',
                                    'field_label' => 'Page Source URL',
                                ],
                                [
                                    'column_id' => 0,
                                    'column_status' => 'pending',
                                    'detection_mode' => 'disabled',
                                    'field_name' => 'ip_address',
                                    'field_type' => 'tablesome_smart_fields',
                                    'field_label' => 'IP Address',
                                ],
                            ],
                        ],
                    ],
                ],
            ];
            set_tablesome_table_triggers($post_id, $triggersmeta);

            $instance = $this->tablesome_db->create_table_instance($post_id, $table_meta);
            $saved_triggers = (array) get_tablesome_table_triggers($post_id);
            if (!$instance->ok || !self::is_email_logs_trigger($saved_triggers[0] ?? array())) {
                wp_delete_post($post_id, true);
                return 0;
            }
            if ($status !== 'draft') {
                $updated = wp_update_post(array('ID' => $post_id, 'post_status' => $status), true);
                if (is_wp_error($updated) || !$updated) {
                    wp_delete_post($post_id, true);
                    return 0;
                }
            }

            return $post_id;
        }

        public function create_sample_table()
        {
            $option_name = TABLESOME_SAMPLE_TABLE_OPTION;

            $existing_sample_id = (int) \get_option($option_name, 0);

            /** Reuse existing non-trashed sample table id cleanly */
            if ($existing_sample_id > 0) {
                $existing_post = get_post($existing_sample_id);
                if ($existing_post && $existing_post->post_type === TABLESOME_CPT && $existing_post->post_status !== 'trash') {
                    $this->tablesome_db->create_table_instance($existing_sample_id);
                    return $existing_sample_id;
                }
            }

            $post_id = (int) $this->datatable->post->save(0, $this->get_post_data());

            if (empty($post_id)) {
                return 0;
            }

            /** Store sample table id in db */
            update_option($option_name, $post_id);
            $table_data = $this->get_table_data($post_id);
            $tablesome_data = [
                'columns' => $table_data['columns'],
                'meta' => array(
                    'last_column_id' => $table_data['last_column_id'],
                ),
            ];
            set_tablesome_data($post_id, $tablesome_data);
            $table_meta = get_tablesome_data($post_id);

            $this->tablesome_db->create_table_instance($post_id, $table_meta);
            $this->datatable->records->insert_many($post_id, $table_meta, $table_data['records_inserted']);

            return $post_id;
        }

        public function get_post_data($post_title = 'Sample Table', $post_name = '', $status = 'publish')
        {
            return array(
                'post_title' => $post_title,
                'post_name' => !empty($post_name) ? $post_name : sanitize_title($post_title),
                'post_type' => TABLESOME_CPT,
                'post_content' => '',
                'post_status' => $status,
            );
        }

        public function store_default_attachments($post_id, $limit)
        {
            //Ref: https://hotexamples.com/examples/-/-/media_handle_sideload/php-media_handle_sideload-function-examples.html

            $attachments = array();
            require_once ABSPATH . 'wp-admin/includes/image.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';

            foreach (range(1, $limit) as $no) {

                if ($limit > 11) {break;}

                $url = TABLESOME_URL . 'assets/images/ava' . $no . '.jpg';
                $tmp = download_url($url);

                preg_match('/[^\?]+\.(jpg|jpe|jpeg|gif|png)/i', $url, $matches);
                $file_array = array(
                    'name' => basename($matches[0]),
                    'tmp_name' => $tmp,
                );

                if (is_wp_error($file_array['tmp_name'])) {
                    continue;
                }

                $attachment_id = media_handle_sideload($file_array, $post_id);

                if (is_wp_error($attachment_id)) {
                    continue;
                }
                $attachments[$no] = array(
                    'id' => $attachment_id,
                    'src' => wp_get_attachment_url($attachment_id),
                );
            }
            return $attachments;
        }

        public function get_table_data($post_id)
        {
            $columns = $this->get_default_columns();
            return array(
                'columns' => $columns,
                'last_column_id' => count($columns),
                'records_inserted' => $this->get_default_records($post_id),
            );
        }

        public function get_default_columns()
        {
            return array(
                array(
                    'id' => 1,
                    'name' => 'Image',
                    'format' => 'file',
                ),
                array(
                    'id' => 2,
                    'name' => 'Text',
                    'format' => 'text',
                ),
                array(
                    'id' => 3,
                    'name' => 'Rich Text',
                    'format' => 'textarea',
                ),
                array(
                    'id' => 4,
                    'name' => 'Number',
                    'format' => 'number',
                ),
                array(
                    'id' => 5,
                    'name' => 'Date',
                    'format' => 'date',
                ),
                array(
                    'id' => 6,
                    'name' => 'Email',
                    'format' => 'email',
                ),
                array(
                    'id' => 7,
                    'name' => 'Link',
                    'format' => 'url',
                    'no_follow' => true,
                    'open_in_new_tab' => true,
                    'link_default_text' => 'View Profile',
                    'default_text' => 'View Profile',
                ),
            );
        }

        /**
         * Build a static-asset file cell descriptor without creating WP media attachments.
         *
         * @param int $index
         * @return array<string, string>
         */
        private function make_static_avatar_cell($index)
        {
            $url = TABLESOME_URL . 'assets/images/ava' . absint($index) . '.jpg';
            return array(
                'value' => '',
                'file_url' => $url,
                'file_type' => 'image/jpeg',
                'type' => 'file',
                'link' => $url,
                'html' => '',
            );
        }

        public function get_default_records($post_id)
        {
            return array(
                array(
                    'record_id' => 0,
                    'content' => array(
                        $this->make_static_avatar_cell(1),
                        array(
                            'value' => 'Vivian Harrell',
                            'html' => 'Vivian Harrell',
                        ),
                        array(
                            'value' => 'Marriage & Family Therapist License: California / LMFT 47915 School: Ryokan College Year Graduated: 2010',
                            'html' => '<p><span class="ql-size-large">Marriage &amp; Family Therapist</span></p><p><span class="ql-size-small"><span class="ql-cursor">﻿</span></span></p><ol><li><strong>License:</strong> California / LMFT 47915 </li><li><strong>School: Ryokan</strong> College </li><li><strong>Year Graduated: </strong>2010 </li></ol>',
                        ),
                        array(
                            'value' => 33,
                        ),
                        array(
                            'value' => strtotime('January 12, 2009') * 1000,
                            'html' => 'January 12, 2009',
                        ),
                        array(
                            'value' => 'vivianharrell@company.com',
                            'html' => 'vivianharrell@company.com',
                        ),
                        array(
                            'value' => 'https://pauple.com/wordpress-table-plugin/',
                            'linkText' => 'View Profile',
                            'html' => 'https://pauple.com/wordpress-table-plugin/',
                        ),
                    ),
                    'rank_order' => '0|100000:',
                ),
                array(
                    'record_id' => 0,
                    'content' => array(
                        $this->make_static_avatar_cell(2),
                        array(
                            'value' => 'Ashton Cox',
                            'html' => 'Ashton Cox',
                        ),
                        array(
                            'value' => 'Accomplished Explorer Photographer Not so Creative Director Speaker & Author',
                            'html' => '<p class="ql-align-right">Accomplished Explorer</p><p class="ql-align-right">Photographer</p><p class="ql-align-right"><s>Not so</s> Creative Director </p><p class="ql-align-right">Speaker &amp;</p><p class="ql-align-right">Author</p>',
                        ),
                        array(
                            'value' => 40,
                        ),
                        array(
                            'value' => strtotime('November 27, 2008') * 1000,
                            'html' => 'November 27, 2008',
                        ),
                        array(
                            'value' => 'ashtoncox@company.com',
                            'html' => 'ashtoncox@company.com',
                        ),
                        array(
                            'value' => 'https://pauple.com/wordpress-table-plugin/',
                            'linkText' => 'View Profile',
                            'html' => 'https://pauple.com/wordpress-table-plugin/',
                        ),
                    ),
                    'rank_order' => '0|100008:',
                ),
                array(
                    'record_id' => 0,
                    'content' => array(
                        $this->make_static_avatar_cell(3),
                        array(
                            'value' => 'Bruno Nash',
                            'html' => 'Bruno Nash',
                        ),
                        array(
                            'value' => 'TED and TEDx speaker',
                            'html' => '<p class="ql-align-center"><span class="ql-size-huge">TED and TEDx speaker</span><span class="ql-size-large">﻿</span></p>',
                        ),
                        array(
                            'value' => 38,
                        ),
                        array(
                            'value' => strtotime('October 8, 2009') * 1000,
                            'html' => 'October 8, 2009',
                        ),
                        array(
                            'value' => 'brunonash@company.com',
                            'html' => 'brunonash@company.com',
                        ),
                        array(
                            'value' => 'https://pauple.com/wordpress-table-plugin/',
                            'linkText' => 'View Profile',
                            'html' => 'https://pauple.com/wordpress-table-plugin/',
                        ),
                    ),
                    'rank_order' => '0|10000g:',
                ),
                array(
                    'record_id' => 0,
                    'content' => array(
                        $this->make_static_avatar_cell(4),
                        array(
                            'value' => 'Brenden Brenden',
                            'html' => 'Brenden Brenden',
                        ),
                        array(
                            'value' => 'Freelance SEO content writer Content strategist for SaaS and tech brands',
                            'html' => '<ul><li>Freelance SEO <strong>content writer</strong></li><li>Content strategist for <em>SaaS and tech brands</em></li></ul><p>    </p>',
                        ),
                        array(
                            'value' => 39,
                        ),
                        array(
                            'value' => strtotime('December 2, 2012') * 1000,
                            'html' => 'December 2, 2012',
                        ),
                        array(
                            'value' => 'brendenwagner@company.com',
                            'html' => 'brendenwagner@company.com',
                        ),
                        array(
                            'value' => 'https://pauple.com/wordpress-table-plugin/',
                            'linkText' => 'View Profile',
                            'html' => 'https://pauple.com/wordpress-table-plugin/',
                        ),
                    ),
                    'rank_order' => '0|10000o:',
                ),
                array(
                    'record_id' => 0,
                    'content' => array(
                        $this->make_static_avatar_cell(5),
                        array(
                            'value' => 'Cara Stevens',
                            'html' => 'Cara Stevens',
                        ),
                        array(
                            'value' => 'Political Anthropologist 🏳️‍🌈',
                            'html' => '<p><span class="ql-size-large">Political Anthropologist 🏳️‍🌈</span></p>',
                        ),
                        array(
                            'value' => 31,
                        ),
                        array(
                            'value' => strtotime('December 5, 2011') * 1000,
                            'html' => 'December 5, 2011',
                        ),
                        array(
                            'value' => 'carastevens@company.com',
                            'html' => 'carastevens@company.com',
                        ),
                        array(
                            'value' => 'https://pauple.com/wordpress-table-plugin/',
                            'linkText' => 'View Profile',
                            'html' => 'https://pauple.com/wordpress-table-plugin/',
                        ),
                    ),
                    'rank_order' => '0|10000w:',
                ),
                array(
                    'record_id' => 0,
                    'content' => array(
                        $this->make_static_avatar_cell(6),
                        array(
                            'value' => 'Sakura Yamamoto',
                            'html' => 'Sakura Yamamoto',
                        ),
                        array(
                            'value' => 'Creative Consultant for: Murals Lettering Illustration Graphic design See my work here.',
                            'html' => '<p>Creative Consultant for:</p><p><br></p><ul><li>Murals</li><li>Lettering</li><li>Illustration</li><li>Graphic design</li></ul><p><a href="https://pauple.com/wordpress-table-plugin/" rel="noopener noreferrer" target="_blank">See my work here.</a></p>',
                        ),
                        array(
                            'value' => 51,
                        ),
                        array(
                            'value' => strtotime('April 9, 2009') * 1000,
                            'html' => 'April 9, 2009',
                        ),
                        array(
                            'value' => 'sakurayamamoto@company.com',
                            'html' => 'sakurayamamoto@company.com',
                        ),
                        array(
                            'value' => 'https://pauple.com/wordpress-table-plugin/',
                            'linkText' => 'View Profile',
                            'html' => 'https://pauple.com/wordpress-table-plugin/',
                        ),
                    ),
                    'rank_order' => '0|100014:',
                ),
                array(
                    'record_id' => 0,
                    'content' => array(
                        $this->make_static_avatar_cell(7),
                        array(
                            'value' => 'Rhona Davidson',
                            'html' => 'Rhona Davidson',
                        ),
                        array(
                            'value' => 'Systems Administrator',
                            'html' => '<p>Systems Administrator</p>',
                        ),
                        array(
                            'value' => 60,
                        ),
                        array(
                            'value' => strtotime('October 12, 2012') * 1000,
                            'html' => 'October 12, 2012',
                        ),
                        array(
                            'value' => 'rhonadavidson@company.com',
                            'html' => 'rhonadavidson@company.com',
                        ),
                        array(
                            'value' => 'https://pauple.com/wordpress-table-plugin/',
                            'linkText' => 'View Profile',
                            'html' => 'https://pauple.com/wordpress-table-plugin/',
                        ),
                    ),
                    'rank_order' => '0|10001c:',
                ),
                array(
                    'record_id' => 0,
                    'content' => array(
                        $this->make_static_avatar_cell(8),
                        array(
                            'value' => 'Bradley Greer',
                            'html' => 'Bradley Greer',
                        ),
                        array(
                            'value' => 'Marketing Designer',
                            'html' => '<p>Marketing Designer</p>',
                        ),
                        array(
                            'value' => 63,
                        ),

                        array(
                            'value' => strtotime('April 8, 2012') * 1000,
                            'html' => 'April 8, 2012',
                        ),
                        array(
                            'value' => 'bradleygreer@company.com',
                            'html' => 'bradleygreer@company.com',
                        ),
                        array(
                            'value' => 'https://pauple.com/wordpress-table-plugin/',
                            'linkText' => 'View Profile',
                            'html' => 'https://pauple.com/wordpress-table-plugin/',
                        ),
                    ),
                    'rank_order' => '0|10001k:',
                ),
                array(
                    'record_id' => 0,
                    'content' => array(
                        $this->make_static_avatar_cell(9),
                        array(
                            'value' => 'Fiona Green',
                            'html' => 'Fiona Green',
                        ),
                        array(
                            'value' => 'Regional Director',
                            'html' => '<p>Regional Director</p>',
                        ),
                        array(
                            'value' => 25,
                        ),
                        array(
                            'value' => strtotime('December 1, 2012') * 1000,
                            'html' => 'December 1, 2012',
                        ),
                        array(
                            'value' => 'fionagreen@company.com',
                            'html' => 'fionagreen@company.com',
                        ),
                        array(
                            'value' => 'https://pauple.com/wordpress-table-plugin/',
                            'linkText' => 'View Profile',
                            'html' => 'https://pauple.com/wordpress-table-plugin/',
                        ),
                    ),
                    'rank_order' => '0|10001s:',
                ),
                array(
                    'record_id' => 0,
                    'content' => array(
                        $this->make_static_avatar_cell(10),
                        array(
                            'value' => 'Tatyana Fitzpatrick',
                            'html' => 'Tatyana Fitzpatrick',
                        ),
                        array(
                            'value' => 'System Architect',
                            'html' => '<p>System Architect</p>',
                        ),
                        array(
                            'value' => 28,
                        ),
                        array(
                            'value' => strtotime('October 12, 2012') * 1000,
                            'html' => 'October 12, 2012',
                        ),
                        array(
                            'value' => 'tatyanafitzpatrick@company.com',
                            'html' => 'tatyanafitzpatrick@company.com',
                        ),
                        array(
                            'value' => 'https://pauple.com/wordpress-table-plugin/',
                            'linkText' => 'View Profile',
                        ),
                    ),
                    'rank_order' => '0|100020:',
                ),
            );
        }
    }
}
