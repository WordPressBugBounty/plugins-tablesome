<?php

namespace Tablesome\Includes\Modules\TablesomeDB;

use Tablesome\Includes\Debug\Large_Table_Diagnostics;

if (!class_exists('\Tablesome\Includes\Modules\TablesomeDB\TablesomeDB')) {
    class TablesomeDB
    {
        public $table_catalog;
        public $myque;
        public $access_controller;
        public $wpdb;
        public $record;
        public $datatable;
        public $permissions;

        public function __construct()
        {
            global $wpdb;
            $this->table_catalog = new \Tablesome\Includes\Modules\Myque\TableCatalog();
            $this->myque = new \Tablesome\Includes\Modules\Myque\Myque();
            $this->access_controller = new \Tablesome\Components\TablesomeDB\Access_Controller();
            $this->wpdb = $wpdb;
            $this->record = new \Tablesome\Components\Record();
            $this->datatable = new \Tablesome\Includes\Modules\Datatable\Datatable();
        }

        public function get_rows($args)
        {
            $default_args = array(
                'number' => 0,
                'orderby' => array('rank_order', 'id'),
                'order' => 'ASC',
                'limit' => TABLESOME_MAX_RECORDS_TO_READ,
            );
            $args = wp_parse_args($args, $default_args); // array or string args merge

            $diagnostics = class_exists(Large_Table_Diagnostics::class, false) ? Large_Table_Diagnostics::get_instance() : null;
            $started = $diagnostics ? microtime(true) : null;
            $records = $this->myque->get_rows($args);
            if ($diagnostics) {
                $diagnostics->log_timing('Full table query', $started);
            }
            return $this->format_loaded_rows($records, $args, $diagnostics, 'Format full table');
        }

        public function get_rows_page($args)
        {
            $args = wp_parse_args($args, [
                'orderby' => ['rank_order', 'id'],
                'order' => 'ASC',
                'limit' => 25,
                'offset' => 0,
                'collection' => [],
            ]);
            $diagnostics = class_exists(Large_Table_Diagnostics::class, false) ? Large_Table_Diagnostics::get_instance() : null;
            $started = $diagnostics ? microtime(true) : null;
            $page = $this->myque->get_rows_page($args);
            if ($diagnostics) {
                $diagnostics->log_timing('Window query and count', $started);
            }
            if ($page === null) {
                return new \WP_Error(
                    'tablesome_page_unavailable',
                    __('Could not load this table page.', 'tablesome'),
                    ['status' => 500]
                );
            }

            if ($page['rows'] !== []) {
                $page['rows'] = $this->format_loaded_rows($page['rows'], $args, $diagnostics, 'Format window');
            }
            return $page;
        }

        private function format_loaded_rows($records, array $args, ?Large_Table_Diagnostics $diagnostics, string $label)
        {
            $started = $diagnostics ? microtime(true) : null;
            $rows = $this->get_formatted_rows($records, $args['table_meta'], $args['collection']);
            if ($diagnostics) {
                $table_id = (int) ($args['table_id'] ?? 0);
                $diagnostics->log_timing($label . ' for table #' . $table_id . ' (' . count($rows) . ' rows)', $started);
            }
            return $rows;
        }

        /**
         * Create the records table of a table if it is missing and bring its columns in line with the
         * table meta (see Myque::ensure_table()).
         *
         * @return TableInstance Handle of the table. name is '' / ok is false for an invalid id;
         *                       ok is false when CREATE/ALTER failed.
         */
        public function create_table_instance($table_id, array $table_meta = array(), array $requests = array())
        {
            $table_name = $this->table_catalog->get_table_name($table_id, 0);
            if (empty($table_name)) {
                return new TableInstance(0, '', false);
            }

            if (empty($table_meta)) {
                $table_meta = get_tablesome_data($table_id);
            }
            $ensured = $this->myque->ensure_table($table_id, $table_meta, $requests + ['defer_drops' => empty($requests['columns_deleted'])]);
            if (!$ensured) {
                return new TableInstance($table_id, $table_name, false);
            }

            return new TableInstance($table_id, $table_name, true);
        }

        public function table_exists($table_id)
        {
            return $this->table_catalog->table_exists($table_id);
        }

        public function check_permission_for_record($permission, $record, $columns_meta)
        {
            $operand_1_source = $permission['operand_1'];
            $operator = $permission['operator'];
            $operand_2 = $permission['operand_2'];

            $column_number = str_replace("column_", "", $operand_1_source);
            $column_index = (int) array_search($column_number, array_column($columns_meta, 'id'));
            // error_log('$columns_meta : ' . print_r($columns_meta, true));
            // error_log('$column_index : ' . $column_index);
            // error_log('$operand_1_source : ' . $operand_1_source);
            // error_log('$record : ' . print_r($record, true));
            // Set operand_1 value from source
            $operand_1 = $record['content'][$column_index]['value'];

            $args = array(
                'operand_1' => $operand_1,
                'operand_2' => $operand_2,
                'operator' => $operator,
            );

            if ('datetime' == $permission['data_type'] || 'date' == $permission['data_type']) {
                // $args['operand_1'] = new \DateTime($operand_1);
                $args['operand_2'] = strtotime($operand_2);
                $args['operand_2'] = $args['operand_2'] * 1000; // js timestamp
            }

            $condition = false;
            $condition = $this->compare($args);

            return $condition;
        }

        public function compare($args)
        {
            $condition = false;
            if ($args['operator'] == '=') {
                $condition = $args['operand_1'] == $args['operand_2'];
            } else if ($args['operator'] == '<') {
                $condition = $args['operand_1'] < $args['operand_2'];
            } else if ($args['operator'] == '>') {
                $condition = $args['operand_1'] > $args['operand_2'];
            } else if ($args['operator'] == '<=') {
                $condition = $args['operand_1'] <= $args['operand_2'];
            } else if ($args['operator'] == '>=') {
                $condition = $args['operand_1'] >= $args['operand_2'];
            } else {
                $condition = $args['operand_1'] == $args['operand_2'];
            }

            return $condition;
        }

        public function delete_table($table_id)
        {
            return $this->myque->delete_table($table_id);
        }

        /**
         * Duplicate the records table of a table.
         *
         * @param integer|TableInstance $table Source table id (or its instance)
         * @param integer $duplicate_table_id
         * @return bool
         */
        public function duplicate_table($table, $duplicate_table_id)
        {
            $source_table_id = $table instanceof TableInstance ? $table->table_id : $table;
            if (empty($duplicate_table_id)) {return false;}

            return $this->myque->duplicate_table_storage($source_table_id, $duplicate_table_id);
        }

        public function get_formatted_rows($records, $table_meta, array $collection = array())
        {
            $processed_rows = array();

            if (empty($records)) {
                $columns = isset($table_meta['columns']) ? $table_meta['columns'] : [];
                $empty_record = $this->record->get_empty_record($columns);
                array_push($processed_rows, $empty_record);
                return $processed_rows;
            }

            $is_admin = is_admin();
            
            // Cache current user data once before the loop to avoid repeated expensive calls
            // Get user once and reuse for both is_site_admin() check and permission checks
            $current_user = wp_get_current_user();
            $current_user_id = $current_user ? $current_user->ID : 0;
            $is_administrator = $this->access_controller->is_site_admin_with_user($current_user);

            // Get permissions - pass cached user to avoid repeated wp_get_current_user() calls
            $permissions = $this->access_controller->get_permissions($table_meta, $current_user);
            $can_edit = isset($permissions['can_edit']) ? $permissions['can_edit'] : false;
            $record_edit_access = isset($permissions['record_edit_access']) ? $permissions['record_edit_access'] : '';
            
            // In admin area, skip per-record permission checks (all records are editable)
            if ($is_admin) {
                $can_edit = false; // Will be handled by is_admin check in loop
            }

            // Pre-process exclude_column_ids once to avoid repeated explode() calls
            $exclude_column_ids = isset($collection['exclude_column_ids']) && !empty($collection['exclude_column_ids']) 
                ? explode(",", $collection['exclude_column_ids']) 
                : [];

            foreach ($records as $record) {
                $formatted_content = $this->get_formatted_row($record, $table_meta, $collection, $exclude_column_ids);
                
                $process_row = array(
                    'record_id' => $record->id,
                    'rank_order' => $record->tablesome_window_rank ?? $record->rank_order,
                    'content' => $formatted_content,
                    'created_at' => $record->created_at,
                    'updated_at' => $record->updated_at,
                    'is_editable' => false,
                    'is_deletable' => false,
                );

                if ($is_admin || ($is_administrator && $can_edit)) {
                    $process_row['is_editable'] = true;
                    $process_row['is_deletable'] = true;
                    $processed_rows[] = $process_row;
                    continue; // skip to next record
                }

                // NOT ADMIN area or ADMINISTRATOR user
                if (!$can_edit) {
                    $process_row['is_editable'] = false;
                    $process_row['is_deletable'] = false;
                    $processed_rows[] = $process_row;
                    continue; // skip to next record
                }

                // CAN EDIT - Pass cached user data to avoid repeated wp_get_current_user() calls
                $process_row['is_deletable'] = $this->access_controller->can_delete_record($record, $table_meta, $permissions, $current_user, $current_user_id);

                if (!empty($record_edit_access)) {
                    $process_row['is_editable'] = $this->access_controller->can_edit_record($record, $table_meta, $record_edit_access, $current_user, $current_user_id);
                }

                $processed_rows[] = $process_row;
            }

            return $processed_rows;
        }

        public function get_formatted_row($record, $table_meta, $collection, $exclude_column_ids = null)
        {
            $row_content = array();
            /** get exclude column ids - use pre-processed array if provided, otherwise process it */
            if ($exclude_column_ids === null) {
                $exclude_column_ids = isset($collection['exclude_column_ids']) && !empty($collection['exclude_column_ids']) 
                    ? explode(",", $collection['exclude_column_ids']) 
                    : [];
            }
            $columns = isset($table_meta['columns']) ? $table_meta['columns'] : [];
            // error_log('$columns : ' . print_r($columns, true));
            foreach ($columns as $column) {

                $column_id = isset($column['id']) ? $column['id'] : 0;
                $column_format = isset($column['format']) ? $column['format'] : 'text';

                if (in_array($column_id, $exclude_column_ids)) {
                    continue;
                }

                $db_column_name = 'column_' . $column_id;
                $db_meta_column_name = $db_column_name . '_meta';

                $cell_content = isset($record->$db_column_name) ? $record->$db_column_name : '';
                $cell_meta_content = isset($record->$db_meta_column_name) ? $record->$db_meta_column_name : '';

                $literal_value = self::uses_literal_cell_value($column_format);
                $link_value = in_array($column_format, ['url', 'button'], true);
                $value = $literal_value
                    ? (is_scalar($cell_content) ? (string) $cell_content : '')
                    : ($link_value ? (is_string($cell_content) ? $cell_content : '') : $this->sanitize_cell_content($cell_content, $column_format));

                $cell = [
                    'type' => esc_textarea($column_format),
                    'html' => ($literal_value || $link_value) ? esc_html($value) : $value,
                    'value' => $value,
                    'column_id' => intval($column_id),
                ];

                // error_log('$cell : ' . print_r($cell, true));

                $meta_columns = ($column_format == 'url' || $column_format == 'button' || $column_format == 'file');
                if ($meta_columns && !empty($cell_meta_content)) {
                    // Optimize: Decode JSON first, then sanitize only HTML fields if needed
                    // wp_kses_post() on JSON is expensive - decode first, sanitize selectively
                    // Try direct json_decode first (for properly stored data)
                    $meta_content = json_decode($cell_meta_content, true);
                    if ($meta_content === null && json_last_error() !== JSON_ERROR_NONE) {
                        // Fall back to stripslashes for legacy data that might have WordPress magic quotes
                        $meta_content = json_decode(stripslashes($cell_meta_content), true);
                    }

                    if (is_array($meta_content)) {
                        $cell = array_merge($cell, self::sanitize_cell_meta_for_display($meta_content, $column_format));
                    }
                }

                $cell['column_format'] = $column_format;

                $cell = apply_filters("tablesome_get_cell_data", $cell);

                $row_content[$column_id] = $cell;
            }
            return $row_content;
        }

        public static function uses_literal_cell_value($format)
        {
            return in_array($format, ['text', 'select', 'dropdown', 'number', 'email'], true);
        }

        public static function sanitize_cell_meta_for_display(array $meta, $format)
        {
            if (in_array($format, ['url', 'button'], true)) {
                $link_meta = [];
                foreach (['value', 'linkText'] as $key) {
                    if (isset($meta[$key]) && is_string($meta[$key]) && $meta[$key] !== '') {
                        $link_meta[$key] = $meta[$key];
                    }
                }
                return $link_meta;
            }
            $sanitize = [
                'html' => 'tablesome_wp_kses',
                'linkText' => 'sanitize_text_field',
                'link' => 'esc_url',
                'value' => 'sanitize_text_field',
            ];
            foreach ($sanitize as $key => $callback) {
                if (isset($meta[$key]) && is_string($meta[$key])) {
                    $meta[$key] = $callback($meta[$key]);
                } else {
                    unset($meta[$key]);
                }
            }
            return $meta;
        }

        private function sanitize_cell_content($content, $format)
        {
            static $plain_formats = [
                'textarea' => true,
                'date' => true,
                'datetime' => true,
                'file' => true,
                'checkbox' => true,
            ];

            // Keep the existing value and HTML representation when KSES would leave it unchanged.
            // Legacy markup, entities, and WordPress content filters still use KSES.
            if (isset($plain_formats[$format]) && is_string($content)
                && preg_match('/[<>&\x00-\x08\x0B\x0C\x0E-\x1F]/', $content) === 0
                && $this->kses_preserves_plain_text()) {
                return $content;
            }

            return tablesome_wp_kses($content);
        }

        private function kses_preserves_plain_text()
        {
            global $wp_filter;

            if (has_filter('all') || has_filter('block_parser_class')) {
                return false;
            }

            if (!isset($wp_filter['pre_kses'])) {
                return true;
            }

            // The two core callbacks process angle brackets and block markup only.
            // Give any third-party pre_kses callbacks the original KSES pipeline.
            foreach ($wp_filter['pre_kses']->callbacks as $callbacks) {
                foreach ($callbacks as $callback) {
                    if (!in_array($callback['function'], ['wp_pre_kses_less_than', 'wp_pre_kses_block_attributes'], true)) {
                        return false;
                    }
                }
            }

            return true;
        }

        public function extract_link_content($column_format, $cell_content)
        {
            $data = array();
            $required_props = array('value', 'html', 'linkText');

            foreach ($required_props as $key) {

                $pattern = '/\[' . $key . '\]';
                $pattern .= '\(';
                $pattern .= '(.*?)';
                $pattern .= '\)/';

                preg_match($pattern, $cell_content, $results);
                $cell_value = isset($results[1]) ? $results[1] : '';

                if (!empty($cell_value)) {
                    $cell_value = str_replace('TS_{', '(', $cell_value);
                    $cell_value = str_replace('TS_}', ')', $cell_value);
                }

                $data[$key] = $cell_value;
            }

            // $cell_data = explode("||", $cell_content);
            // if ($column_format == 'button') {
            //     return array(
            //         'value' => isset($cell_data[0]) ? $cell_data[0] : '',
            //         'linkText' => isset($cell_data[1]) ? $cell_data[1] : '',
            //         'html' => isset($cell_data[2]) ? $cell_data[2] : '',
            //     );
            // }
            // return array(
            //     'value' => isset($cell_data[0]) ? $cell_data[0] : '',
            //     'html' => isset($cell_data[1]) ? $cell_data[1] : '',
            // );

            return $data;
        }

        public function get_tables_records_count($tables)
        {
            if (empty($tables)) {
                return 0;
            }
            $records_count = 0;
            foreach ($tables as $table) {
                $records_count = intval($records_count) + intval($this->myque->get_row_count($table->ID));
            }
            return $records_count;
        }

        public function get_max_rank_order_value($table_id)
        {
            $min_rank_order = '0|100000:';
            // Only a positive integer table id yields a real table. get_table_name() returns ''
            // for anything else; never run a query built from a non-numeric id.
            $table_id = filter_var($table_id, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
            if ($table_id === false) {
                return $min_rank_order;
            }

            global $wpdb;
            $table_name = $this->table_catalog->get_table_name($table_id, 1);
            if (empty($table_name)) {
                return $min_rank_order;
            }
            $query = "select max(rank_order) as rank_order from `{$table_name}`";
            $rank_order = $wpdb->get_var($query);
            $rank_order = !empty($rank_order) ? $rank_order : $min_rank_order;
            return $rank_order;
        }

    }
}
