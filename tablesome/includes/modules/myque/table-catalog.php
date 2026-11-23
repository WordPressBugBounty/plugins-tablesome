<?php

namespace Tablesome\Includes\Modules\Myque;

if (!defined('ABSPATH')) {
    exit;
} // Exit if accessed directly

if (!class_exists('\Tablesome\Includes\Modules\Myque\TableCatalog')) {
    /**
     * Names, existence, columns and multi-row inserts of the per-table records tables
     * ({$wpdb->prefix}tablesome_table_{table_id}). Together with Mysql it is the only storage gateway.
     */
    class TableCatalog
    {
        public $wpdb;
        public $wp_prefix;
        public $helper;
        public $schema;

        public function __construct()
        {
            global $wpdb;
            $this->wpdb = $wpdb;
            $this->wp_prefix = $this->wpdb->prefix;

            $this->helper = new \Tablesome\Includes\Modules\Myque\Helper();
            $this->schema = new \Tablesome\Includes\Modules\Myque\Schema();
        }

        /**
         * The table name of a table id.
         *
         * @param integer|string $table_id
         * @param integer $prefix 0 returns the name without the WordPress table prefix.
         * @return string The table name, or '' if $table_id is not a positive integer.
         */
        public function get_table_name($table_id, $prefix = 1)
        {
            // A Tablesome table id is always a positive integer post id. Reject anything else
            // so a non-numeric id can never be concatenated into a SQL identifier. All callers
            // pass a table/post id, never a pre-built table name.
            $table_id = filter_var($table_id, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
            if ($table_id === false) {
                return '';
            }

            $table_name = TABLESOME_TABLE_NAME . '_' . $table_id;
            if ($prefix == 0) {
                return $table_name;
            }
            return $this->wp_prefix . $table_name;
        }

        public function table_exists($table_id)
        {
            $table_name = $this->get_table_name($table_id);
            if (empty($table_name)) {
                return false;
            }

            $result = $this->wpdb->get_var($this->wpdb->prepare('SHOW TABLES LIKE %s', $this->wpdb->esc_like($table_name)));
            return !empty($result);
        }

        /**
         * The column names of the table in the database.
         *
         * @param integer $table_id
         * @return array $column_fields
         */
        public function get_table_columns_from_db($table_id)
        {
            $table_id = filter_var($table_id, FILTER_VALIDATE_INT, array(
                'options' => array('min_range' => 1),
            ));
            if ($table_id === false) {
                return array();
            }

            $table_name = $this->get_table_name($table_id);
            $table_name_escaped = esc_sql($table_name);

            $sql = $this->wpdb->prepare("SHOW COLUMNS FROM %1s", $table_name_escaped);

            $results = $this->wpdb->get_results($sql, ARRAY_A);
            $column_fields = array_column((array) $results, 'Field');
            return $column_fields;
        }

        public function insert_many($table_id, array $data = array())
        {
            $table_id = intval($table_id);
            if (empty($table_id) || empty($data)) {
                return;
            }

            $table_name = $this->get_table_name($table_id);
            $table_columns = $this->get_table_columns_from_db($table_id);
            $fields = array();

            foreach ($data as $item) {
                if (!is_array($item)) {
                    continue;
                }

                foreach (array_keys($item) as $field) {
                    if (
                        is_string($field)
                        && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $field)
                        && in_array($field, $table_columns, true)
                        && !in_array($field, $fields, true)
                    ) {
                        $fields[] = $field;
                    }
                }
            }

            if (empty($fields)) {
                return false;
            }

            $field_sql = array_map(
                static function ($field) {
                    return '`' . $field . '`';
                },
                $fields
            );
            $row_placeholder = '(' . implode(', ', array_fill(0, count($fields), '%s')) . ')';
            $row_placeholders = array();
            $values = array();

            foreach ($data as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $row_placeholders[] = $row_placeholder;
                foreach ($fields as $field) {
                    $values[] = isset($item[$field]) ? $item[$field] : '';
                }
            }

            if (empty($row_placeholders)) {
                return false;
            }

            $query = "INSERT INTO `" . $table_name . "` (" . implode(', ', $field_sql) . ") VALUES " . implode(', ', $row_placeholders);
            $query = $this->wpdb->prepare($query, $values);

            $result = $this->wpdb->query($query);
            $this->wpdb->flush();

            if ($result) {
                return $result;
            }
            return false;
        }
    }
}
