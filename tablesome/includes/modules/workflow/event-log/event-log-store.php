<?php

namespace Tablesome\Includes\Modules\Workflow\Event_Log;

if (!defined('ABSPATH')) {
    exit;
} // Exit if accessed directly

if (!class_exists('\Tablesome\Includes\Modules\Workflow\Event_Log\Event_Log_Store')) {
    /**
     * Storage of the workflow event log: the {prefix}tablesome_event_log table.
     */
    class Event_Log_Store
    {
        const TABLE_NAME = 'tablesome_event_log';

        /** Column name => type (i: stored as an integer, s: stored as a string). */
        const COLUMNS = array(
            'id' => 'i',
            'user_id' => 'i',
            'type' => 's',
            'table_id' => 'i',
            'trigger_id' => 'i',
            'action_id' => 'i',
            'status' => 'i',
            'content' => 's',
            'user_ip' => 's',
            'user_agent' => 's',
            'created_at' => 's',
        );

        /** Columns the list can be ordered by. */
        const SORTABLE_COLUMNS = array('id', 'type', 'table_id', 'content', 'user_ip', 'created_at');

        public $wpdb;

        public function __construct()
        {
            global $wpdb;
            $this->wpdb = $wpdb;
        }

        public function get_table_name()
        {
            return $this->wpdb->prefix . self::TABLE_NAME;
        }

        public function exists()
        {
            $like = $this->wpdb->esc_like($this->get_table_name());
            $found = $this->wpdb->get_var($this->wpdb->prepare('SHOW TABLES LIKE %s', $like));
            return $found === $this->get_table_name();
        }

        public function install()
        {
            $schema = array(
                'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
                'user_id BIGINT UNSIGNED DEFAULT "0"',
                'type VARCHAR(25) NULL',
                'table_id BIGINT UNSIGNED DEFAULT "0"',
                'trigger_id INT(11) UNSIGNED DEFAULT "0"',
                'action_id INT(11) UNSIGNED DEFAULT "0"',
                'status TINYINT UNSIGNED DEFAULT "0"',
                'content TEXT DEFAULT NULL',
                'user_ip VARBINARY(16) NULL',
                'user_agent TEXT DEFAULT NULL',
                'created_at DATETIME DEFAULT "0000-00-00 00:00:00" NULL',
                'PRIMARY KEY (id)',
            );

            $table_name = $this->get_table_name();
            $this->wpdb->query("CREATE TABLE IF NOT EXISTS {$table_name} ( " . implode(',', $schema) . ' ) ' . $this->wpdb->get_charset_collate() . ';');

            return $this->exists();
        }

        /** @return int Number of logged events (0 if the table is missing). */
        public function count()
        {
            $table_name = $this->get_table_name();
            return (int) $this->wpdb->get_var("SELECT COUNT(*) FROM `{$table_name}`");
        }

        /**
         * Store one event. Values are stored as given (unslashed); keys that are not columns are ignored.
         *
         * @param array $data column name => value
         * @return int|false The new event id, false if nothing was stored.
         */
        public function add_item(array $data)
        {
            $row = array_intersect_key($data, self::COLUMNS);
            unset($row['id']);
            if (empty($row)) {
                return false;
            }

            $formats = array();
            foreach ($row as $column => $value) {
                if (!is_scalar($value) && !is_null($value)) {
                    return false;
                }
                $formats[] = self::COLUMNS[$column] === 'i' ? '%d' : '%s';
            }

            $result = $this->wpdb->insert($this->get_table_name(), $row, $formats);
            if (empty($result)) {
                return false;
            }
            return (int) $this->wpdb->insert_id;
        }

        /**
         * @param array $args number (default 100), offset, orderby (column names; sortable ones only,
         *                    default id), order (ASC or DESC, default DESC).
         * @return object[] Events with typed properties; the event id is also available as ID.
         */
        public function get_items(array $args = array())
        {
            $number = isset($args['number']) ? max(0, (int) $args['number']) : 100;
            $offset = isset($args['offset']) ? max(0, (int) $args['offset']) : 0;
            $order = isset($args['order']) && 'ASC' === strtoupper((string) $args['order']) ? 'ASC' : 'DESC';

            $orderby = array();
            foreach ((array) (isset($args['orderby']) ? $args['orderby'] : array()) as $column) {
                if (is_string($column) && in_array($column, self::SORTABLE_COLUMNS, true)) {
                    $orderby[] = "`{$column}` {$order}";
                }
            }
            if (empty($orderby)) {
                $orderby[] = "`id` {$order}";
            }

            $table_name = $this->get_table_name();
            $sql = "SELECT * FROM `{$table_name}` ORDER BY " . implode(', ', $orderby);
            if ($number > 0) {
                $sql .= $this->wpdb->prepare(' LIMIT %d OFFSET %d', $number, $offset);
            }

            $rows = $this->wpdb->get_results($sql, ARRAY_A);
            if (empty($rows)) {
                return array();
            }
            return array_map(array($this, 'shape_item'), $rows);
        }

        private function shape_item(array $row)
        {
            $item = new \stdClass();
            foreach (self::COLUMNS as $column => $type) {
                if (!array_key_exists($column, $row)) {
                    continue;
                }
                $item->$column = ($type === 'i' && !is_null($row[$column])) ? (int) $row[$column] : $row[$column];
            }
            $item->ID = isset($item->id) ? $item->id : 0;
            return $item;
        }
    }
}
