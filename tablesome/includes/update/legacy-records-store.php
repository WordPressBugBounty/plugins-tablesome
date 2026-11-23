<?php

namespace Tablesome\Includes\Update;

if (!defined('ABSPATH')) {
    exit;
} // Exit if accessed directly

if (!class_exists('\Tablesome\Includes\Update\Legacy_Records_Store')) {
    /**
     * Reads and writes the generation-1 records table ({prefix}tablesome_records) that the
     * 0.2 / 0.2.6 / 0.5.9.x upgrade routines still need. Records of current tables live in their own
     * {prefix}tablesome_table_{id} tables (see Myque), never here.
     */
    class Legacy_Records_Store
    {
        public $wpdb;
        public $table_name;

        public function __construct()
        {
            global $wpdb;
            $this->wpdb = $wpdb;
            $this->table_name = $wpdb->prefix . TABLESOME_RECORDS_TABLE_NAME;
        }

        public function get_all_rows($table_id)
        {
            $table_id = absint($table_id);
            if (empty($table_id)) {
                return array();
            }
            $rows = $this->wpdb->get_results($this->wpdb->prepare(
                "SELECT * FROM `{$this->table_name}` WHERE post_id = %d ORDER BY `rank_order`, `record_id`",
                $table_id
            ));
            return is_array($rows) ? $rows : array();
        }

        /** @return array[] record_id, content (decoded) and rank_order of each row. */
        public function get_decoded_rows($table_id)
        {
            $decoded_rows = array();
            foreach ($this->get_all_rows($table_id) as $row) {
                $decoded_rows[] = array(
                    'record_id' => $row->record_id,
                    'content' => json_decode($row->content, true),
                    'rank_order' => !empty($row->rank_order) ? $row->rank_order : '',
                );
            }
            return $decoded_rows;
        }

        public function insert($table_id, array $content, $rank_order = '')
        {
            $table_id = absint($table_id);
            if (empty($table_id)) {
                return false;
            }
            $datetime = gmdate('Y-m-d H:i:s', current_time('timestamp'));
            return $this->wpdb->insert($this->table_name, array(
                'post_id' => $table_id,
                'content' => wp_json_encode($content),
                'author_id' => get_current_user_id(),
                'created_at' => $datetime,
                'updated_at' => $datetime,
                'rank_order' => $rank_order,
            ));
        }

        public function update($table_id, $record_id, array $content, $rank_order = '')
        {
            $table_id = absint($table_id);
            $record_id = absint($record_id);
            if (empty($table_id) || empty($record_id)) {
                return false;
            }
            return $this->wpdb->update(
                $this->table_name,
                array(
                    'content' => wp_json_encode($content),
                    'author_id' => get_current_user_id(),
                    'updated_at' => gmdate('Y-m-d H:i:s', current_time('timestamp')),
                    'rank_order' => $rank_order,
                ),
                array('post_id' => $table_id, 'record_id' => $record_id),
                array('%s', '%d', '%s', '%s'),
                array('%d', '%d')
            );
        }
    }
}
