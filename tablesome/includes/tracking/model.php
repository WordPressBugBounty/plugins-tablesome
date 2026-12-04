<?php

namespace Tablesome\Includes\Tracking;

use Tablesome\Includes\Domain\Form_Ref;
use Tablesome\Includes\Domain\Onboarding_Attribution_SM;
use Tablesome\Includes\Domain\Trigger_Binding_Parser;
use Tablesome\Includes\Modules\Onboarding_Forms_Service;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

if (!class_exists('\Tablesome\Includes\Tracking\Model')) {
    class Model
    {
        const SUPPORTED_FORM_INTEGRATIONS = array(
            'cf7',
            'wpforms',
            'elementor',
            'fluent',
            'forminator',
            'gravity',
        );

        const ELEMENTOR_FORMS_TRANSIENT = Onboarding_Forms_Service::ELEMENTOR_FORMS_TRANSIENT;
        const ELEMENTOR_FORMS_CACHE_TTL = 300;
        const ELEMENTOR_FORMS_QUERY_LIMIT = 50;

        public function get_data()
        {
            $tables = $this->get_tables();
            $options_data = $this->get_options_data();
            $data = $this->get_required_fields_data_from_setting($options_data);
            $args = $this->get_exclude_tables_args();

            $table_collection_data = $this->get_table_collection_data($args);
            $table_features = $this->get_table_features($tables);
            $workflow_events = $this->get_workflow_events($tables);

            $data = array_merge($data, $table_collection_data, $table_features, $workflow_events);

            /**
             * Differentiate the old and new data
             */
            $data = $this->get_differentiated_data($data);

            $data = $this->remove_not_needed_data($data);

            return $data;
        }

        public function remove_not_needed_data($data)
        {
            foreach (array('num_of_records_per_page', 'hide_table_header', 'sorting', 'min_column_width', 'plugins_info', 'themes_info') as $event_name) {
                if (isset($data[$event_name])) {
                    unset($data[$event_name]);
                }
            }
            return $data;
        }

        public function get_exclude_tables_args()
        {
            $option_name = TABLESOME_SAMPLE_TABLE_OPTION;
            $sample_table_id = \get_option($option_name);

            if (empty($sample_table_id)) {
                return [];
            }
            return array(
                'post__not_in' => array($sample_table_id),
            );
        }

        public function get_options_data()
        {
            $option_name = TABLESOME_OPTIONS;
            return \get_option($option_name);
        }

        public function get_required_fields()
        {
            return array(
                "search",
                "filters",
                "mobile_layout_mode",
                "style_disable",
            );
        }

        public function get_required_fields_data_from_setting($data)
        {
            if (!is_array($data)) {
                return array();
            }

            $required_fields = $this->get_required_fields();

            foreach ($data as $key => $value) {
                if (!in_array($key, $required_fields)) {
                    unset($data[$key]);
                }
            }
            return $data;
        }

        /**
         * Zero-PII, null-safe user/site metadata properties.
         *
         * @param array<string, mixed> $context
         * @return array<string, mixed>
         */
        public function get_user_props(array $context = array())
        {
            $event_handler = new \Tablesome\Includes\Tracking\Event();
            $props = $event_handler->get_general_properties($context);

            $current_user = function_exists('wp_get_current_user') ? wp_get_current_user() : null;
            if (is_object($current_user) && isset($current_user->roles) && is_array($current_user->roles)) {
                $props['role'] = isset($current_user->roles[0]) ? $current_user->roles[0] : '';
            }

            return $props;
        }

        public function get_browser_name($user_agent = '')
        {
            if (!is_string($user_agent) || $user_agent === '') {
                return 'Other';
            }

            if (strpos($user_agent, 'Opera') !== false || strpos($user_agent, 'OPR/') !== false) {
                return 'Opera';
            } elseif (strpos($user_agent, 'Edge') !== false) {
                return 'Edge';
            } elseif (strpos($user_agent, 'Chrome') !== false) {
                return 'Chrome';
            } elseif (strpos($user_agent, 'Safari') !== false) {
                return 'Safari';
            } elseif (strpos($user_agent, 'Firefox') !== false) {
                return 'Firefox';
            } elseif (strpos($user_agent, 'MSIE') !== false || strpos($user_agent, 'Trident/7') !== false) {
                return 'Internet Explorer';
            }

            return 'Other';
        }

        /**
         * Collect active supported forms count and builders safely across the 6 supported integrations.
         *
         * @return array<string, mixed>
         */
        public function get_supported_forms_summary()
        {
            $summary = (new Onboarding_Forms_Service())->get_supported_forms_summary();

            $filtered = apply_filters('tablesome/supported_forms_summary', $summary);
            if (!is_array($filtered)) {
                return $summary;
            }

            $filtered_forms = isset($filtered['forms']) && is_array($filtered['forms']) ? $filtered['forms'] : $summary['forms'];
            $filtered_builders = isset($filtered['detected_builders']) && is_array($filtered['detected_builders'])
                ? array_values(array_unique(array_map('strval', $filtered['detected_builders'])))
                : $summary['detected_builders'];
            $filtered_count = isset($filtered['supported_forms_count']) && is_numeric($filtered['supported_forms_count'])
                ? max(0, (int) $filtered['supported_forms_count'])
                : count($filtered_forms);

            return array(
                'supported_forms_count' => $filtered_count,
                'detected_builders' => $filtered_builders,
                'forms' => $filtered_forms,
            );
        }

        /**
         * Collect zero-PII Loop 1 metrics (non-sample tables, captured rows, form bindings, unsupported builders).
         *
         * @return array<string, mixed>
         */
        public function get_loop_metrics()
        {
            $exclude_args = $this->get_exclude_tables_args();
            $post_args = array(
                'post_type' => TABLESOME_CPT,
                'numberposts' => -1,
                'post_status' => array('publish', 'private'),
            );
            if (!empty($exclude_args['post__not_in'])) {
                $post_args['post__not_in'] = $exclude_args['post__not_in'];
            }
            $tables = get_posts($post_args);
            $tables = is_array($tables) ? $tables : array();

            $myque = new \Tablesome\Includes\Modules\Myque\Myque();
            $catalog = new \Tablesome\Includes\Modules\Myque\TableCatalog();
            $is_premium = (bool) apply_filters(
                'tablesome/form_binding_is_premium',
                function_exists('can_use_tablesome_premium') ? can_use_tablesome_premium() : false
            );

            $onboarding = new Onboarding_Forms_Service();
            $captured_rows_count = 0;
            $linked_form_tables_count = 0;
            $live_verified_form_tables_count = 0;
            $table_meta_rows = array();

            foreach ($tables as $table) {
                $table_id = isset($table->ID) ? (int) $table->ID : 0;
                if ($table_id <= 0) {
                    continue;
                }

                $row_count = $this->records_table_exists($table_id, $catalog) ? max(0, (int) $myque->get_row_count($table_id)) : 0;
                $real_row_count = max(0, $row_count - (int) ($onboarding->resolve_active_test_record_id($table_id) > 0));
                $captured_rows_count += $real_row_count;

                $triggers_meta = get_tablesome_table_triggers($table_id);
                $table_meta_rows[] = array(
                    'table_id' => $table_id,
                    'row_count' => $row_count,
                    'triggers' => $triggers_meta,
                );

                if ($this->table_has_active_form_add_row($triggers_meta, $is_premium)) {
                    $linked_form_tables_count++;
                    if ($real_row_count > 0) {
                        $live_verified_form_tables_count++;
                    }
                }
            }

            $forms_summary = $this->get_supported_forms_summary();
            $unverified_forms_count = 0;
            $forms = $forms_summary['forms'];

            if (!empty($forms)) {
                foreach ($forms as $form) {
                    if (!is_array($form) || empty($form['integration']) || !isset($form['id'])) {
                        continue;
                    }
                    $ref = new Form_Ref(
                        (string) $form['integration'],
                        (string) $form['id'],
                        isset($form['title']) ? (string) $form['title'] : ''
                    );
                    $snapshot = Trigger_Binding_Parser::inspect_many($table_meta_rows, $ref, $is_premium);
                    if (!$snapshot->is_linked()) {
                        $unverified_forms_count++;
                    }
                }
            } elseif ($forms_summary['supported_forms_count'] > 0) {
                $unverified_forms_count = max(0, $forms_summary['supported_forms_count'] - $linked_form_tables_count);
            }

            return array(
                'tables_count' => count($tables),
                'preexisting_tables_count' => count($tables),
                'linked_form_tables_count' => $linked_form_tables_count,
                'live_verified_form_tables_count' => $live_verified_form_tables_count,
                'captured_rows_count' => $captured_rows_count,
                'captured_rows_bucket' => Onboarding_Attribution_SM::bucket_captured_rows($captured_rows_count),
                'supported_forms_count' => $forms_summary['supported_forms_count'],
                'unverified_forms_count' => $unverified_forms_count,
                'detected_builders' => $forms_summary['detected_builders'],
                'unmatched_builders' => Breadcrumbs::detect_unsupported_builders(),
            );
        }

        /**
         * Probe whether a table's physical or temporary records table exists without emitting SQL errors.
         *
         * @param int                                              $table_id
         * @param \Tablesome\Includes\Modules\Myque\TableCatalog $catalog
         * @return bool
         */
        private function records_table_exists($table_id, \Tablesome\Includes\Modules\Myque\TableCatalog $catalog)
        {
            global $wpdb;
            $table_name = $catalog->get_table_name($table_id);
            if ($table_name === '') {
                return false;
            }

            $table_name_escaped = esc_sql($table_name);
            $sql = $wpdb->prepare('SELECT 1 FROM %1s LIMIT 0', $table_name_escaped);
            if (!is_string($sql) || $sql === '') {
                return false;
            }

            $suppress = $wpdb->suppress_errors(true);
            $prev_error = $wpdb->last_error;
            $wpdb->last_error = '';
            $wpdb->query($sql);
            $exists = ($wpdb->last_error === '');
            $wpdb->last_error = $prev_error;
            $wpdb->suppress_errors($suppress);

            return $exists;
        }

        /**
         * @param mixed $triggers_meta
         * @param bool  $is_premium
         * @return bool
         */
        private function table_has_active_form_add_row($triggers_meta, $is_premium = false)
        {
            if (!is_array($triggers_meta) || empty($triggers_meta)) {
                return false;
            }

            foreach ($triggers_meta as $trigger) {
                if (!is_array($trigger)) {
                    continue;
                }
                $integration = isset($trigger['integration']) && is_scalar($trigger['integration'])
                    ? strtolower(trim((string) $trigger['integration']))
                    : '';
                $form_id = isset($trigger['form_id']) && is_scalar($trigger['form_id'])
                    ? trim((string) $trigger['form_id'])
                    : '';
                if ($form_id === '' || !in_array($integration, self::SUPPORTED_FORM_INTEGRATIONS, true)) {
                    continue;
                }

                $target = new Form_Ref($integration, $form_id, '');
                $snapshot = Trigger_Binding_Parser::inspect($triggers_meta, $target, 1, 0, (bool) $is_premium);
                if ($snapshot->is_linked()) {
                    return true;
                }
            }

            return false;
        }

        public function get_differentiated_data($current_events_data)
        {
            $last_time_stored_insights_data = get_tablesome_insights_data();

            $differentiated_data = tablesome_multi_array_diff_assoc($current_events_data, $last_time_stored_insights_data);

            $storing_data = array_merge($current_events_data, $differentiated_data);

            /**
             * Store current data
             */
            set_tablesome_insights_data($storing_data);

            return $differentiated_data;
        }

        public function get_themes_and_plugins_data()
        {
            return array(
                'plugins_info' => $this->get_plugins_info(),
                'themes_info' => $this->get_themes_info(),
            );
        }

        private function get_plugins_info()
        {
            $plugins = array();
            $helpers = new \Tablesome\Includes\Helpers();
            $all_plugins = $helpers->get_plugins_data();

            if (empty($all_plugins)) {
                return $plugins;
            }

            foreach ($all_plugins as $plugin) {
                $domain = $plugin['TextDomain'];

                $plugins[$domain] = array(
                    'name' => $plugin['Name'],
                    'version' => $plugin['Version'],
                    'is_active' => $plugin['is_active'],
                    'author' => $plugin['Author'],
                );
            }

            return $plugins;
        }

        private function get_themes_info()
        {
            $themes = array();
            $all_themes = wp_get_themes();

            if (empty($all_themes)) {
                return $themes;
            }

            $current_theme = wp_get_theme();
            $current_theme_domain = $current_theme->get('TextDomain');

            foreach ($all_themes as $theme) {
                $domain = $theme->get('TextDomain');
                $is_active = ($domain == $current_theme_domain);

                $themes[$domain] = array(
                    'name' => $theme->get('Name'),
                    'version' => $theme->get('Version'),
                    'is_active' => $is_active ? 1 : 0,
                );
            }
            return $themes;
        }

        public function get_workflow_events($tables)
        {
            $events = [];
            $status = $this->get_triggers_and_actions_status();
            $events['triggers_and_actions_used'] = $status;

            if (empty($status)) {
                return $events;
            }

            $integration_counts = $this->get_trigger_integration_counts($tables);

            $events['triggers_collection'] = $integration_counts['triggers_collection'];
            $events['actions_collection'] = $integration_counts['actions_collection'];

            return $events;
        }

        /**
         * Use of the below method for checking users are using the triggers and actions feature or not.
         * If return true then the user is using the triggers and actions feature.
         * If return false then the user is not using the triggers and actions feature.
         */
        public function get_triggers_and_actions_status()
        {
            global $wpdb;

            $query = "SELECT count(pm.post_id) as records_count FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ";
            $query .= "ON p.ID = pm.post_id WHERE p.post_type = 'tablesome_cpt' AND p.post_status='publish' AND pm.meta_key = 'tablesome_table_triggers'";

            $result = $wpdb->get_var($query);

            return $result > 0 ? true : false;
        }

        public function get_trigger_integration_counts($tables)
        {
            if (!isset($tables) || empty($tables)) {
                return [];
            }

            $triggers_collection = array();
            $actions_collection = array();

            foreach ($tables as $table) {

                $triggers_meta = get_tablesome_table_triggers($table->ID);

                if (!isset($triggers_meta) || empty($triggers_meta)) {
                    continue;
                }

                foreach ($triggers_meta as $trigger_meta) {

                    $trigger_integration_name = isset($trigger_meta['integration']) ? $trigger_meta['integration'] : '';

                    $actions = isset($trigger_meta['actions']) ? $trigger_meta['actions'] : [];

                    foreach ($actions as $action_meta) {
                        $action_integration_name = isset($action_meta['integration']) ? $action_meta['integration'] : 'tablesome';
                        $action_id = isset($action_meta['action_id']) ? $action_meta['action_id'] : 0;
                        $action_name = $this->get_action_name_by_id($action_id);

                        // Collect what are the triggers they are using it and their count.
                        if (!isset($triggers_collection[$trigger_integration_name])) {
                            $triggers_collection[$trigger_integration_name]['count'] = 0;
                            $triggers_collection[$trigger_integration_name]['integrated'] = 1;
                        }

                        if (isset($triggers_collection[$trigger_integration_name])) {
                            $triggers_collection[$trigger_integration_name]['count']++;
                            $triggers_collection[$trigger_integration_name]['integrated'] = 1;
                        }

                        // Collect what are the integrations they are using and their count.
                        if (!isset($actions_collection[$action_integration_name])) {
                            $actions_collection[$action_integration_name]['count'] = 0;
                            $actions_collection[$action_integration_name]['active'] = 1;
                        }

                        if (isset($actions_collection[$action_integration_name])) {
                            $actions_collection[$action_integration_name]['count']++;
                            $actions_collection[$action_integration_name]['active'] = 1;
                        }

                        // Collect actions count. how many actions they are using in entire site.
                        if (!isset($actions_collection[$action_integration_name][$action_name])) {
                            $actions_collection[$action_integration_name][$action_name] = 0;
                        }

                        if (isset($actions_collection[$action_integration_name][$action_name])) {
                            $actions_collection[$action_integration_name][$action_name]++;
                        }
                    }
                }
            }

            return array(
                'triggers_collection' => $triggers_collection,
                'actions_collection' => $actions_collection,
            );
        }

        public function get_action_name_by_id($action_id)
        {
            $name = 'incorrect_action';
            if (empty($action_id)) {
                return $name;
            }
            $action_name = tablesome_workflow_manager()->get_action_prop_value_by_id($action_id, 'name');
            return !empty($action_name) ? $action_name : $name;
        }

        public function get_table_features($tables)
        {
            $features = [];
            if (!isset($tables) || empty($tables)) {
                return $features;
            }
            $add_row_action_auto_mapping_off_count = 0;
            $frontend_editing_tables_count = 0;
            foreach ($tables as $table) {
                $tablemeta = get_tablesome_data($table->ID);
                $table_triggersmeta = get_tablesome_table_triggers($table->ID);

                // Check if the table has frontend editing enabled.
                $access_control = isset($tablemeta['options']['access_control']) ? $tablemeta['options']['access_control'] : [];
                $enable_frontend_editing = isset($access_control['enable_frontend_editing']) ? $access_control['enable_frontend_editing'] : false;
                if ($enable_frontend_editing) {
                    $frontend_editing_tables_count++;
                }

                $add_row_action_auto_mapping_off_count = $this->get_add_row_action_auto_mapping_off_count($table_triggersmeta, $add_row_action_auto_mapping_off_count);
            }

            $features['frontend_editing_tables_count'] = $frontend_editing_tables_count;
            $features['add_row_action_auto_mapping_off_count'] = $add_row_action_auto_mapping_off_count;
            return $features;
        }

        /**
         * Tables count, column format counts and records count of the site.
         *
         * @param array $args Reads $args['post__not_in']: table ids to leave out.
         */
        public function get_table_collection_data(array $args = array())
        {
            $post_args = array(
                'post_type' => TABLESOME_CPT,
                'numberposts' => -1,
            );
            if (!empty($args['post__not_in'])) {
                $post_args['post__not_in'] = $args['post__not_in'];
            }
            $tables = get_posts($post_args);

            $tablesome_db = new \Tablesome\Includes\Modules\TablesomeDB\TablesomeDB();

            return array(
                'tables_count' => !empty($tables) ? count($tables) : 0,
                'tables_column_format_collection' => $this->get_tables_column_formats_count($tables),
                'tables_records_count' => $tablesome_db->get_tables_records_count($tables),
            );
        }

        private function get_tables_column_formats_count($tables)
        {
            $collection = array();
            foreach ($tables as $table) {
                $table_meta = get_tablesome_data($table->ID);
                $columns = isset($table_meta['columns']) ? $table_meta['columns'] : array();
                foreach ($columns as $column) {
                    $format = isset($column['format']) ? $column['format'] : '';
                    if (empty($format)) {
                        continue;
                    }
                    $collection[$format] = isset($collection[$format]) ? $collection[$format] + 1 : 1;
                }
            }
            return $collection;
        }

        private function get_tables()
        {
            $tables = get_posts(array('post_type' => TABLESOME_CPT, 'numberposts' => -1));
            return $tables;
        }

        private function get_add_row_action_auto_mapping_off_count($table_triggersmeta, $add_row_action_auto_mapping_off_count)
        {
            if (!isset($table_triggersmeta) || empty($table_triggersmeta)) {
                return $add_row_action_auto_mapping_off_count;
            }

            foreach ($table_triggersmeta as $trigger_meta) {
                $actions = isset($trigger_meta['actions']) ? $trigger_meta['actions'] : [];
                foreach ($actions as $action_meta) {
                    $action_id = isset($action_meta['action_id']) ? $action_meta['action_id'] : 0;
                    $action_name = $this->get_action_name_by_id($action_id);
                    $autodetect_enabled = isset($action_meta['autodetect_enabled']) ? $action_meta['autodetect_enabled'] : false;
                    if ($action_name == 'add_row' && !$autodetect_enabled) {
                        $add_row_action_auto_mapping_off_count++;
                    }
                }
            }
            return $add_row_action_auto_mapping_off_count;
        }
    }
}
