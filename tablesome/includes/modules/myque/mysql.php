<?php

namespace Tablesome\Includes\Modules\Myque;

use Tablesome\Includes\Domain\Write_Outcome;

// Refactor this class

// Query Builder for MySQL
if (!class_exists('\Tablesome\Includes\Modules\Myque\Mysql')) {
    class Mysql
    {
        // The exact binary64 midpoint between the largest finite value and overflow (2^1024 - 2^970).
        private const BINARY64_OVERFLOW_MIDPOINT = '17976931348623158079372897140530341507993413271003782693617377898044496829276475094664901797758720709633028641669'
            . '288791094655554785194040263065748867150582068190890200070838367627385484581771153176447573027006985557136695962'
            . '2842914819860834936475292719074168444365510704342711559699508093042880177904174497792';

        public $wpdb;
        public $schema;
        public $table_catalog;
        /** @var Write_Outcome|null */
        private $last_write_outcome = null;

        public function __construct()
        {
            global $wpdb;
            $this->wpdb = $wpdb;
            $this->schema = new \Tablesome\Includes\Modules\Myque\Schema();
            $this->table_catalog = new \Tablesome\Includes\Modules\Myque\TableCatalog();
        }

        /**
         * @return Write_Outcome
         */
        public function get_last_write_outcome()
        {
            if ($this->last_write_outcome instanceof Write_Outcome) {
                return $this->last_write_outcome;
            }

            return Write_Outcome::unknown('no_write_recorded');
        }

        /**
         * Return the canonical, WordPress-prefixed form of a Tablesome table
         * identifier. Callers historically pass both generated forms, but SQL
         * must always target the table belonging to the current site prefix.
         *
         * @param mixed $table_name Tablesome table name.
         * @return string|false Canonical table name, or false when invalid.
         */
        private function normalize_tablesome_table_name($table_name)
        {
            if (!is_string($table_name)) {
                return false;
            }

            $table_prefix = $this->wpdb->prefix;

            // Check the complete prefixed form first. A custom prefix such as
            // "tablesome_" starts with the unprefixed table namespace, so a
            // prefix check based on strpos() would mistake the unprefixed name
            // for an already-prefixed identifier.
            $table_base_pattern = preg_quote(TABLESOME_TABLE_NAME, '/');
            $prefixed_pattern = '/^' . preg_quote($table_prefix, '/') . $table_base_pattern . '_[0-9]+$/D';
            if ($table_prefix !== '' && preg_match($prefixed_pattern, $table_name) === 1) {
                return $table_name;
            }

            $unprefixed_pattern = '/^' . $table_base_pattern . '_[0-9]+$/D';
            if (preg_match($unprefixed_pattern, $table_name) === 1) {
                return $table_prefix . $table_name;
            }

            return false;
        }

        public function create_table($table_name, $columns)
        {
            $column_names = array();

            // error_log('columns : ' . print_r($columns, true));

            foreach ($columns as $column) {
                $name = "column_" . $column['id'];
                $column_names[] = $name;

            }

            $table_name = $this->normalize_tablesome_table_name($table_name);
            if ($table_name === false || empty($columns)) {
                error_log('create_table: $table_name or $columns is empty');
                return false;
            }

            $query = "CREATE TABLE IF NOT EXISTS $table_name";
            $query .= " ( ";
            $query .= $this->schema->get_schema($column_names);
            $query .= " ); ";

            // error_log('$query : ' . $query);

            $result = $this->wpdb->query($query);

            return $result;
        }

        public function get_row_count($table_id)
        {
            $table_id = intval($table_id);
            if( empty($table_id) || $table_id == 0 ){
                return 0;
            }
            $table_name = TABLESOME_TABLE_NAME . '_' . $table_id;
            $table_name = $this->wpdb->prefix . $table_name;
            $query = "SELECT COUNT(*) FROM `$table_name`";
            return $this->wpdb->get_var($query);
        }

        public function check_and_add_missing_columns($record, $table_name)
        {
            // error_log('check_and_add_missing_columns $record : ' . print_r($record, true));
            // error_log('check_and_add_missing_columns $table_name : ' . print_r($table_name, true));
            $table_columns = $this->get_table_columns($table_name);
            $record_columns = array_keys($record);
            // $missing_columns = array_diff($record_columns, $table_columns);
            $missing_columns = [];

            foreach($record_columns as $record_column){
                $isColumnMissing = true;
                // error_log('check_and_add_missing_columns $record_column : ' . $record_column);
                foreach($table_columns as $table_column) {
                    // error_log('check_and_add_missing_columns $table_column : ' . $table_column['Field']);
                    if($table_column['Field'] == $record_column){
                        $isColumnMissing = false;
                        break;
                    }
                }
                if($isColumnMissing){
                    $missing_columns[] = ['name' => $record_column, 'format' => 'TEXT', 'table_name' => $table_name];
                }
            }


            // error_log('check_and_add_missing_columns $table_columns : ' . print_r($table_columns, true));
            // error_log('check_and_add_missing_columns $record_columns : ' . print_r($record_columns, true));
            // error_log('check_and_add_missing_columns $missing_columns : ' . print_r($missing_columns, true));

            if(empty($missing_columns)){
                return;
            }

            $response = [];

            foreach($missing_columns as $column){
                $this->insert_column($column, $response);
            }

            return;
        }

        public function insert_record($record, $table_name, $insert_args = array())
        {
            // error_log('insert_record $record : ' . print_r($record, true));
            // error_log('insert_record $table_name : ' . print_r($table_name, true));
            global $wpdb;
            $db = $this->wpdb ?: $wpdb;

            $this->last_write_outcome = Write_Outcome::unknown('insert_pending');

            $table_name = $this->normalize_tablesome_table_name($table_name);
            if ($table_name === false) {
                error_log('insert_record: invalid table name');
                $this->last_write_outcome = Write_Outcome::failed('Invalid table name.', 'invalid_table');
                return false;
            }

            if (!isset($record) || is_null($record) || !is_array($record)) {
                $this->last_write_outcome = Write_Outcome::failed('Invalid record payload.', 'invalid_record');
                return false;
            }

            if (count($record) == 0) {
                $this->last_write_outcome = Write_Outcome::failed('Empty record payload.', 'empty_record');
                return false;
            }

            // Filter to only valid column names, keeping columns and values in sync
            $columns = [];
            $values = [];
            foreach ($record as $key => $value) {
                $column_name = $this->sanitize_column_name($key);
                if (empty($column_name)) {
                    continue;
                }
                $columns[] = "`$column_name`";
                $values[] = "'" . esc_sql($value) . "'";
            }

            if (empty($columns)) {
                $this->last_write_outcome = Write_Outcome::failed('No valid columns to insert.', 'no_valid_columns');
                return false;
            }

            $query = "INSERT INTO $table_name (" . implode(", ", $columns) . ") SELECT " . implode(", ", $values);

            $query .= " ";
            $enabled_prevent_duplication = isset($insert_args['enable_duplication_prevention']) && $insert_args['enable_duplication_prevention'] == 1 ? true : false;
            $enabled_limit_submission = isset($insert_args['enable_submission_limit']) && $insert_args['enable_submission_limit'] == 1 ? true : false;
            $submission_limit = isset($insert_args['max_allowed_submissions']) && !empty($insert_args['max_allowed_submissions']) ? intval($insert_args['max_allowed_submissions']) : 100;
            $prevent_field_column = isset($insert_args['prevent_field_column']) ? $this->sanitize_column_name($insert_args['prevent_field_column']) : "";
            $has_duplication_condition = ($enabled_prevent_duplication && !empty($prevent_field_column) && isset($record[$prevent_field_column]));
            $has_limit_condition = $enabled_limit_submission;
            $can_add_prevent_query = ($has_duplication_condition || $has_limit_condition);

            if ($can_add_prevent_query) {
                // WHERE clause
                $query .= "FROM (SELECT COUNT(*) cnt FROM " . $table_name . ") sub";
                $query .= " "; // space
                $query .= "WHERE ";

                if ($has_duplication_condition) {
                    $query .= $db->prepare(
                        "NOT EXISTS (SELECT 1 FROM " . $table_name . " WHERE `" . $prevent_field_column . "` = %s ) ",
                        $record[$prevent_field_column]
                    );
                }

                $query .= " "; // space

                if ($has_duplication_condition && $has_limit_condition) {
                    $query .= "AND ";
                }

                if ($has_limit_condition) {
                    $query .= "cnt < " . $submission_limit . ";";
                }
            }

            $insert_result = $db->query($query);
            $rows_affected = isset($db->rows_affected) ? (int) $db->rows_affected : (is_int($insert_result) ? $insert_result : 0);
            $inserted_record_id = isset($db->insert_id) ? (int) $db->insert_id : 0;
            $last_error = isset($db->last_error) ? trim((string) $db->last_error) : '';

            if ($insert_result === false) {
                $error_message = $last_error !== '' ? $last_error : 'Database insert query failed.';
                error_log('insert_record: ' . $error_message);
                $this->last_write_outcome = Write_Outcome::failed($error_message, 'query_failed');
                return false;
            }

            if ($rows_affected <= 0) {
                if ($last_error !== '') {
                    error_log('insert_record: ' . $last_error);
                    $this->last_write_outcome = Write_Outcome::failed($last_error, 'query_error');
                    return false;
                }
                if ($can_add_prevent_query) {
                    $this->last_write_outcome = Write_Outcome::skipped_policy('conditional_insert_skipped');
                } else {
                    $this->last_write_outcome = Write_Outcome::failed('Insert affected zero rows.', 'zero_rows_affected');
                }
                return false;
            }

            if ($inserted_record_id <= 0) {
                $error_message = $last_error !== '' ? $last_error : 'Insert affected rows without a positive insert_id.';
                error_log('insert_record: ' . $error_message);
                $this->last_write_outcome = Write_Outcome::failed($error_message, 'missing_insert_id');
                return false;
            }

            $this->last_write_outcome = Write_Outcome::inserted($inserted_record_id, $rows_affected);
            $record['record_id'] = $inserted_record_id;

            return $record;
        }

        public function update_record($record, $table_name, $insert_args = array())
        {
            // error_log('update_record $record : ' . print_r($record, true));
            global $wpdb;
            $db = $this->wpdb ?: $wpdb;

            $this->last_write_outcome = Write_Outcome::unknown('update_pending');

            $table_name = $this->normalize_tablesome_table_name($table_name);
            if ($table_name === false) {
                error_log('update_record: invalid table name');
                $this->last_write_outcome = Write_Outcome::failed('Invalid table name.', 'invalid_table');
                return false;
            }

            $prevent_field_column = isset($insert_args['prevent_field_column']) ? $this->sanitize_column_name($insert_args['prevent_field_column']) : "";
            $prevent_field_value = isset($record[$prevent_field_column]) ? $record[$prevent_field_column] : "";

            if (empty($prevent_field_column)) {
                error_log('update_record: invalid prevent_field_column');
                $this->last_write_outcome = Write_Outcome::failed('Invalid prevent_field_column.', 'invalid_prevent_field');
                return false;
            }

            $assignments = [];
            foreach ($record as $key => $value) {
                $sanitized_key = $this->sanitize_column_name($key);
                if (empty($sanitized_key)) {
                    continue;
                }
                $value = esc_sql($value);
                $assignments[] = "`$sanitized_key` = '$value'";
            }

            if (empty($assignments)) {
                error_log('update_record: no valid columns to update');
                $this->last_write_outcome = Write_Outcome::failed('No valid columns to update.', 'no_valid_columns');
                return false;
            }

            $query = "UPDATE `$table_name` SET " . implode(", ", $assignments);
            $query = $db->prepare(
                $query . " WHERE `$prevent_field_column` = %s LIMIT 1;",
                $prevent_field_value
            );
            $update_result = $db->query($query);
            $rows_affected = isset($db->rows_affected) ? (int) $db->rows_affected : 0;
            $last_error = isset($db->last_error) ? trim((string) $db->last_error) : '';

            if ($update_result === false) {
                $error_message = $last_error !== '' ? $last_error : 'Database update query failed.';
                error_log('update_record: ' . $error_message);
                $this->last_write_outcome = Write_Outcome::failed($error_message, 'update_failed');
                return false;
            }

            $raw_matched_id = $db->get_var(
                $db->prepare(
                    "SELECT id FROM `{$table_name}` WHERE `{$prevent_field_column}` = %s LIMIT 1",
                    $prevent_field_value
                )
            );
            $lookup_error = isset($db->last_error) ? trim((string) $db->last_error) : '';
            $matched_id = is_numeric($raw_matched_id) ? (int) $raw_matched_id : 0;

            if ($lookup_error !== '') {
                error_log('update_record lookup: ' . $lookup_error);
                $this->last_write_outcome = Write_Outcome::failed($lookup_error, 'update_lookup_failed', $matched_id);
                return false;
            }

            if ($last_error !== '') {
                $this->last_write_outcome = Write_Outcome::failed($last_error, 'update_error', $matched_id);
                return false;
            }

            if ($rows_affected > 0) {
                if ($matched_id > 0) {
                    $this->last_write_outcome = Write_Outcome::updated($matched_id, $rows_affected);
                } else {
                    $this->last_write_outcome = Write_Outcome::unknown('updated_without_matched_id');
                }
            } elseif ($matched_id > 0) {
                $this->last_write_outcome = Write_Outcome::unchanged($matched_id, 'zero_change_update');
            } else {
                $this->last_write_outcome = Write_Outcome::unchanged(0, 'no_matching_row');
            }

            if ($matched_id > 0) {
                $record['record_id'] = $matched_id;
            }

            return $record;
        }   

        public function insert_column($args , $response = array()){
            global $wpdb;
            $table_name = isset($args['table_name']) ? $args['table_name'] : '';
            $args['table_name'] = $table_name;
            $column_name = $this->sanitize_column_name($args['name']);
            $column_type = $this->sanitize_column_type($args['format']);

            $table_name = $this->normalize_tablesome_table_name($table_name);
            if ($table_name === false || empty($column_name) || empty($column_type)) {
                error_log('insert_column: invalid column name or type');
                $response['new_column_created'] = false;
                return $response;
            }

            $query = "ALTER TABLE `$table_name` ADD `$column_name` $column_type DEFAULT ''";
            // error_log('insert_column $query : ' . $query);
            $response['new_column_created'] = $wpdb->query($query);
            return $response;
        }

        public function copy_column_content($args, $response = array())
        {
            global $wpdb;
            $table_name = isset($args['table_name']) ? $args['table_name'] : '';
            $args['table_name'] = $table_name;
            $source_column = isset($args['source_column']) ? $this->sanitize_column_name($args['source_column']) : '';
            $target_column = isset($args['target_column']) ? $this->sanitize_column_name($args['target_column']) : '';

            $table_name = $this->normalize_tablesome_table_name($table_name);
            if($table_name === false || empty($source_column) || empty($target_column)){
                error_log('copy_column_content: $source_column or $target_column is empty or invalid');
                return $response;
            }

            $query = "UPDATE `$table_name` SET `$target_column` = `$source_column`";
            $response['copied_column_records'] = $wpdb->query($query);
            return $response;
        }

        public function duplicate_column($args, $response = array())
        {

            // error_log('args: ' . print_r($args, true));
            global $wpdb;
            $table_name = isset($args['table_name']) ? $args['table_name'] : '';
            $args['table_name'] = $table_name;
            $source_column = isset($args['source_column']) ? $this->sanitize_column_name($args['source_column']) : '';
            $target_column = isset($args['target_column']) ? $this->sanitize_column_name($args['target_column']) : '';

            $table_name = $this->normalize_tablesome_table_name($table_name);
            if($table_name === false || empty($source_column) || empty($target_column)){
                error_log('duplicate_column: $source_column or $target_column is empty or invalid');
                return $response;
            }

            // If target column already exists, return
            $columns = $this->get_table_columns($table_name);
            if($this->does_column_exists($columns, $target_column)){
                $response = $this->copy_column_content($args, $response);
                return $response;
            }

            // Create New Column
            $query = "ALTER TABLE `$table_name` ADD `$target_column` TEXT NOT NULL";
            $response['new_column_created'] = $wpdb->query($query);

            // Copy Data from Source Column to Target Column
            $query = "UPDATE `$table_name` SET `$target_column` = `$source_column`";
            // error_log('$query : ' . $query);
            $response['copied_column_records'] = $wpdb->query($query);

            return $response;
        }

        public function get_row($record_id, $args)
        {
            if (empty($record_id)) {
                return null;
            }
            $record_id = intval($record_id);
            $table_name = isset($args['table_name']) ? $args['table_name'] : '';
            $table_name = $this->normalize_tablesome_table_name($table_name);
            if ($table_name === false) {
                return null;
            }
            $query = $this->wpdb->prepare("SELECT * FROM {$table_name} WHERE id = %d", $record_id);
            $db_record = $this->wpdb->get_row($query);
            if (is_wp_error($db_record)) {
                error_log("get_record error:" . $db_record->get_error_message());
                return null;
            }
            return $db_record;

        }
        public function get_rows($args)
        {
            $table_name = isset($args['table_name'])
                ? $this->normalize_tablesome_table_name($args['table_name'])
                : false;
            if ($table_name === false) {
                return [];
            }

            $args['table_name'] = $table_name;

            $query = 'SELECT *' . $this->get_rows_source($table_name, $args) . $this->orderby($args);
            $limit = max(1, intval($args['limit']));
            if (isset($args['offset'])) {
                $query .= $this->wpdb->prepare(' LIMIT %d OFFSET %d', $limit, max(0, intval($args['offset'])));
            } else {
                $query .= $this->wpdb->prepare(' LIMIT %d', $limit);
            }

            return $this->wpdb->get_results($query);
        }

        /** Read one page and count the records in the same filtered view. */
        public function get_rows_page($args)
        {
            $table_name = $this->normalize_tablesome_table_name($args['table_name'] ?? '');
            if ($table_name === false) {
                return null;
            }

            $args['table_name'] = $table_name;
            $args['orderby'][] = 'id';
            $args['orderby'] = array_unique($args['orderby']);

            $source = $this->get_rows_source($table_name, $args);
            $order_by = $this->orderby($args, true);
            $export = isset($args['export_rows']);
            $limit = $export ? (int) $args['export_rows'] : max(1, (int) $args['limit']);
            $offset = $export ? 0 : max(0, (int) $args['offset']);
            $include_neighbors = !empty($args['rank_neighbors']);
            $before = $include_neighbors && $offset > 0 ? 1 : 0;
            $lookahead = $include_neighbors ? 1 : 0;
            $window = $this->wpdb->prepare(' LIMIT %d OFFSET %d', $limit + $before + $lookahead, $offset - $before);
            $rank = !empty($args['editor_window']) && in_array('rank_order', $args['orderby'], true);
            $projection = $rank ? ', ' . $this->window_rank_expression($table_name) . ' AS tablesome_window_rank' : '';
            $rows = $this->wpdb->get_results('SELECT *' . $projection . $source . $order_by . $window);
            if (!is_array($rows) || $this->wpdb->last_error !== '') {
                return null;
            }

            // An export is one ordered SELECT. A second count could see a later set of rows.
            if ($export) {
                return ['rows' => $rows, 'total' => count($rows), 'export_snapshot' => true];
            }
            $page = ['rows' => $rows];
            $unfiltered_source = " FROM $table_name";
            if (!empty($args['editor_window']) && $source !== $unfiltered_source) {
                $table_total = $this->wpdb->get_var($this->wpdb->prepare("SELECT COUNT(%d)", 1) . $unfiltered_source);
                if ($table_total === null || $this->wpdb->last_error !== '') {
                    return null;
                }
                $page['table_total'] = (int) $table_total;
            }
            if ($include_neighbors) {
                $page['rank_neighbors'] = [
                    'before' => $before && isset($rows[0]) ? (string) ($rows[0]->tablesome_window_rank ?? $rows[0]->rank_order ?? '') : null,
                    'after' => isset($rows[$before + $limit]) ? (string) ($rows[$before + $limit]->tablesome_window_rank ?? $rows[$before + $limit]->rank_order ?? '') : null,
                ];
                $page['rows'] = array_slice($rows, $before, $limit);
            }
            if (!empty($args['calculation_ids'])) {
                $summary = $this->get_window_calculations($args, $source, $order_by, $page['rows'], $offset);
                if ($summary === null) {
                    return null;
                }
                return $this->with_editor_total($page + $summary, $args);
            }

            $total = $this->wpdb->get_var($this->wpdb->prepare('SELECT COUNT(%d)', 1) . $source);
            if ($total === null || $this->wpdb->last_error !== '') {
                return null;
            }
            $page['total'] = (int) $total;
            return $this->with_editor_total($page, $args);
        }

        private function with_editor_total(array $page, array $args)
        {
            if (!empty($args['editor_window'])) {
                $page['table_total'] = $page['table_total'] ?? $page['total'];
            }
            return $page;
        }

        private function get_window_calculations($args, $source, $order_by, array $rows, $offset)
        {
            $visible_ids = array_map('intval', array_column($rows, 'id'));
            $outside_page = '1 = 1';
            if ($visible_ids !== []) {
                $placeholders = implode(',', array_fill(0, count($visible_ids), '%d'));
                $outside_page = $this->wpdb->prepare("id NOT IN ($placeholders)", $visible_ids);
            }

            $fields = array_column($this->get_table_columns($args['table_name']), 'Field');
            $aggregates = [$this->wpdb->prepare('COUNT(%d) AS total', 1)];
            $column_ids = [];
            foreach (array_unique(array_map('intval', $args['calculation_ids'])) as $id) {
                if ($id <= 0 || !in_array('column_' . $id, $fields, true)) {
                    continue;
                }
                $column_ids[] = $id;
                $value = "CASE WHEN $outside_page THEN NULLIF((`column_$id` + 0e0), 0) END";
                $aggregates[] = "SUM($value) AS sum_$id";
                $aggregates[] = "COUNT($value) AS nonzero_$id";
                $aggregates[] = "MIN($value) AS min_$id";
                $aggregates[] = "MAX($value) AS max_$id";
            }

            $result = $this->wpdb->get_row('SELECT ' . implode(', ', $aggregates) . $source, ARRAY_A);
            if (!is_array($result) || $this->wpdb->last_error !== '') {
                return null;
            }

            $total = (int) $result['total'];
            $outside_count = max(0, $total - count($rows));
            $first_outside = [];
            if ($outside_count > 0 && $column_ids !== []) {
                $projection = array_map(static function ($id) { return "(`column_$id` + 0e0) AS first_$id"; }, $column_ids);
                $first_window = $this->wpdb->prepare(' LIMIT %d OFFSET %d', 1, $offset === 0 ? count($rows) : 0);
                $first = $this->wpdb->get_row('SELECT ' . implode(', ', $projection) . $source . $order_by . $first_window, ARRAY_A);
                if (!is_array($first) || $this->wpdb->last_error !== '') {
                    return null;
                }
                foreach ($column_ids as $id) {
                    $first_outside[$id] = (float) $first['first_' . $id];
                }
            }

            $columns = [];
            foreach ($column_ids as $id) {
                $columns[$id] = [
                    'sum' => (float) $result['sum_' . $id],
                    'nonzero' => (int) $result['nonzero_' . $id],
                    'min' => isset($result['min_' . $id]) ? (float) $result['min_' . $id] : null,
                    'max' => isset($result['max_' . $id]) ? (float) $result['max_' . $id] : null,
                ];
            }
            return [
                'total' => $total,
                'calculations' => ['outside_count' => $outside_count, 'first_outside' => $first_outside, 'columns' => $columns],
            ];
        }

        private function get_rows_source($table_name, $args)
        {
            $where = $this->convert_conditions_to_sql_string($args['where'] ?? null, $table_name);
            if (!isset($args['view_search']) && empty($args['view_filters'])) {
                return " FROM $table_name" . $where;
            }

            $fields = array_column($this->get_table_columns($table_name), 'Field');
            $predicates = [];
            if (isset($args['view_search'])) {
                $search = $args['view_search'];
                $pattern = '%' . $this->wpdb->esc_like($search['text']) . '%';
                $matches = [];
                foreach (array_intersect($search['columns'], $fields) as $column) {
                    if (preg_match('/^column_[0-9]+$/D', $column) === 1) {
                        $expressions = ["`$column`"];
                        if (in_array($column, $search['link_columns'] ?? [], true)) {
                            $expressions = $this->window_link_expressions($column, $fields);
                        }
                        foreach ($expressions as $expression) {
                            $matches[] = $this->wpdb->prepare("LOWER($expression) LIKE LOWER(%s)", $pattern);
                        }
                    }
                }
                $predicates[] = $matches ? '(' . implode(' OR ', $matches) . ')' : '0 = 1';
            }
            foreach ($args['view_filters'] ?? [] as $filter) {
                $predicates[] = $this->get_window_filter_sql($filter, $fields);
            }
            $where .= ($where === '' ? ' WHERE ' : ' AND ') . implode(' AND ', $predicates);
            return " FROM $table_name" . $where;
        }

        private function get_window_filter_sql($filter, $fields)
        {
            $field = $filter['column'];
            if (preg_match('/^column_[0-9]+$/D', $field) !== 1 || !in_array($field, $fields, true)) {
                return '0 = 1';
            }
            $column = "`$field`";
            $operator = $filter['operator'];
            $format = $filter['format'];
            $value = $filter['value'];
            if ($operator === 'empty' || $operator === 'not_empty') {
                $comparison = $operator === 'empty' ? '=' : '<>';
                return "COALESCE($column, '') $comparison ''";
            }
            if ($format === 'number' || $format === 'date') {
                if (!in_array($operator, ['=', '!=', '<', '>', '<=', '>='], true)) {
                    return '0 = 1';
                }
                return $format === 'date'
                    ? $this->get_window_date_sql($column, $operator, $filter)
                    : $this->get_window_number_sql($column, $operator, $value);
            }
            if ($format === 'dropdown' && in_array($operator, ['is', 'is_not'], true)) {
                $comparison = $operator === 'is' ? '=' : '<>';
                return $this->wpdb->prepare("CAST(COALESCE($column, '') AS BINARY) $comparison CAST(%s AS BINARY)", $value);
            }

            $expressions = ["COALESCE($column, '')"];
            if (in_array($format, ['url', 'button'], true)) {
                $expressions = $this->window_link_expressions($field, $fields, $filter['link_default_text'] ?? '');
            } elseif ($format === 'textarea' && $this->supports_regexp_replace()) {
                $expressions = ["REGEXP_REPLACE(COALESCE($column, ''), '<[^>]+>', '')"];
            }

            $matches = [];
            foreach ($expressions as $expression) {
                $matches[] = $this->get_window_text_sql($expression, $operator, $value);
            }
            $join = in_array($operator, ['is_not', 'does_not_contain'], true) ? ' AND ' : ' OR ';
            return '(' . implode($join, $matches) . ')';
        }

        private function window_link_expressions($field, array $fields, $default_caption = '')
        {
            $url = "COALESCE(`$field`, '')";
            $label = 'NULL';
            if (in_array($field . '_meta', $fields, true)) {
                $meta = "`{$field}_meta`";
                $json = "CASE WHEN JSON_VALID($meta) THEN $meta ELSE '{}' END";
                $string_field = static function ($key) use ($json) {
                    $value = "JSON_EXTRACT(($json), '$.$key')";
                    $text = "JSON_UNQUOTE($value)";
                    return "CASE WHEN JSON_TYPE($value) = 'STRING' AND LENGTH($text) > 0 THEN $text END";
                };
                $url = "COALESCE(" . $string_field('value') . ", $url)";
                $label = $string_field('linkText');
            }
            $fallback = $default_caption === ''
                ? "''"
                : $this->wpdb->prepare("CASE WHEN LENGTH($url) > 0 THEN %s ELSE '' END", $default_caption);
            return [$url, "COALESCE($label, $fallback)"];
        }

        private function get_window_number_sql($column, $operator, $value)
        {
            $value = trim($value);
            if (!is_numeric($value)) {
                return '0 = 1';
            }
            $approximate = (float) $value;
            if (!is_finite($approximate)) {
                return '0 = 1';
            }

            $number = $this->window_number_expression($column, true);
            if ($approximate == 0 || abs($approximate) === PHP_FLOAT_MAX) {
                return $this->wpdb->prepare("$number $operator (%s + 0e0)", $value);
            }

            // Break binary64 ties using decimal text. This preserves exact comparison even for
            // 53-digit values rounding to the former DECIMAL(65, 12) range boundary.
            [$mantissa, $exponent] = array_pad(explode('e', strtolower(ltrim($value, '+-')), 2), 2, '0');
            $digit_text = str_replace('.', '', $mantissa);
            $operand_digits = ltrim($digit_text, '0');
            $integer_part = explode('.', $mantissa, 2)[0];
            $operand_power = strlen($integer_part) - (strlen($digit_text) - strlen($operand_digits)) - 1 + (int) $exponent;
            [$significand, $decimal_power] = $this->window_decimal_parts("TRIM($column)");
            $sign = $approximate < 0 ? -1 : 1;
            return $this->wpdb->prepare(
                "CASE WHEN $number = (%s + 0e0) THEN
                    (%d * CASE WHEN $decimal_power <> %d THEN SIGN($decimal_power - (%d))
                        ELSE STRCMP(CAST(TRIM(TRAILING '0' FROM $significand) AS BINARY), CAST(%s AS BINARY))
                    END) $operator 0
                    ELSE $number $operator (%s + 0e0) END",
                $value,
                $sign,
                $operand_power,
                $operand_power,
                rtrim($operand_digits, '0'),
                $value
            );
        }

        private function window_number_expression($column, $floating_point = false)
        {
            $trimmed = "TRIM($column)";
            $number = $floating_point
                ? $this->window_finite_number_expression($trimmed)
                : "CAST($trimmed AS DECIMAL(65, 12))";
            return $this->wpdb->prepare(
                "CASE WHEN $trimmed REGEXP %s THEN $number END",
                '^[+-]?([0-9]+([.][0-9]*)?|[.][0-9]+)([eE][+-]?[0-9]+)?$'
            );
        }

        private function window_finite_number_expression($text)
        {
            // The caller has checked the decimal grammar. Inspect the magnitude before conversion,
            // because both engines can clamp an overflow or fail the query at the exact midpoint.
            [$significand, $decimal_power] = $this->window_decimal_parts($text);
            $midpoint = self::BINARY64_OVERFLOW_MIDPOINT;
            $double = "($text + 0e0)";

            return "CASE
                WHEN LENGTH($text) < 309 AND LOCATE('e', LOWER($text)) = 0 THEN $double
                WHEN LENGTH($significand) = 0 OR $decimal_power < -324 THEN 0e0
                WHEN $decimal_power > 308 OR ($decimal_power = 308
                    AND CAST($significand AS BINARY) >= CAST('$midpoint' AS BINARY)) THEN NULL
                ELSE $double END";
        }

        private function window_decimal_parts($text)
        {
            $unsigned = "TRIM(LEADING '+' FROM TRIM(LEADING '-' FROM LOWER($text)))";
            $mantissa = "SUBSTRING_INDEX($unsigned, 'e', 1)";
            $digits = "REPLACE($mantissa, '.', '')";
            $significand = "TRIM(LEADING '0' FROM $digits)";
            $exponent_text = "SUBSTRING_INDEX($unsigned, 'e', -1)";
            $exponent_digits = "TRIM(LEADING '0' FROM TRIM(LEADING '+' FROM TRIM(LEADING '-' FROM $exponent_text)))";
            // An 11-digit exponent exceeds the maximum number of digits a LONGTEXT value can hold.
            $exponent_size = "CASE WHEN LENGTH($exponent_digits) > 10 THEN 10000000000
                ELSE CAST(CONCAT('0', $exponent_digits) AS SIGNED) END";
            $exponent = "CASE WHEN LOCATE('e', $unsigned) = 0 THEN 0
                WHEN LEFT($exponent_text, 1) = '-' THEN -($exponent_size) ELSE ($exponent_size) END";
            $decimal_power = "(CAST(LENGTH(SUBSTRING_INDEX($mantissa, '.', 1)) AS SIGNED)
                - CAST(LENGTH($digits) AS SIGNED) + CAST(LENGTH($significand) AS SIGNED) - 1 + ($exponent))";
            return [$significand, $decimal_power];
        }

        private function get_window_text_sql($expression, $operator, $value)
        {
            if ($operator === 'is' || $operator === 'is_not') {
                $comparison = $operator === 'is' ? '=' : '<>';
                return $this->wpdb->prepare("LOWER($expression) $comparison LOWER(%s)", $value);
            }
            if (!in_array($operator, ['contains', 'does_not_contain', 'starts_with', 'ends_with'], true)) {
                return '0 = 1';
            }
            $pattern = $this->wpdb->esc_like($value);
            if ($operator !== 'starts_with') {
                $pattern = '%' . $pattern;
            }
            if ($operator !== 'ends_with') {
                $pattern .= '%';
            }
            $comparison = $operator === 'does_not_contain' ? 'NOT LIKE' : 'LIKE';
            return $this->wpdb->prepare("LOWER($expression) $comparison LOWER(%s)", $pattern);
        }

        private function get_window_date_sql($column, $operator, $filter)
        {
            $date = $this->window_date_expression($column);
            $context = $filter['context'] ?? '';
            if ($context === 'month') {
                return $this->wpdb->prepare("MONTH($date) $operator %d", $filter['value']);
            }

            $today = new \DateTimeImmutable('today', wp_timezone());
            $end = null;
            switch ($context) {
                case 'year':
                    $year = (int) $filter['value'];
                    if ($year < 1000 || $year > 9998) {
                        return '0 = 1';
                    }
                    $start = $today->setDate($year, 1, 1);
                    $end = $start->modify('+1 year');
                    break;
                case 'exact_date':
                    $value = (string) $filter['value'];
                    if (preg_match('/^-?[0-9]{1,15}$/D', $value)) {
                        $value = gmdate('Y-m-d', (int) floor((int) $value / 1000));
                    }
                    if (!preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', $value)) {
                        return '0 = 1';
                    }
                    $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $today->getTimezone());
                    if ($start === false || $start->format('Y-m-d') !== $value) {
                        return '0 = 1';
                    }
                    break;
                case 'today':
                case 'today_and_after':
                case 'today_and_before':
                    $start = $today;
                    break;
                case 'tomorrow':
                    $start = $today->modify('+1 day');
                    break;
                case 'yesterday':
                    $start = $today->modify('-1 day');
                    break;
                case 'last_seven_days':
                case 'last_thirty_days':
                    $start = $today->modify($context === 'last_seven_days' ? '-7 days' : '-30 days');
                    $end = $today;
                    break;
                case 'current_month':
                    $start = $today->modify('first day of this month');
                    $end = $start->modify('+1 month');
                    break;
                case 'current_year':
                    $start = $today->setDate((int) $today->format('Y'), 1, 1);
                    $end = $start->modify('+1 year');
                    break;
                default:
                    return '0 = 1';
            }
            $end = $end ?? $start->modify('+1 day');
            $lower = $this->window_date_boundary($column, $start);
            $upper = $this->window_date_boundary($column, $end);
            if ($context === 'today_and_after' || $context === 'today_and_before') {
                $match = $context === 'today_and_after' ? "$date >= $lower" : "$date < $upper";
                return $operator === '!=' ? "NOT ($match)" : "($match)";
            }
            if (in_array($context, ['year', 'exact_date'], true)) {
                $comparisons = ['<' => "< $lower", '<=' => "< $upper", '>' => ">= $upper", '>=' => ">= $lower"];
                if (isset($comparisons[$operator])) {
                    return "$date {$comparisons[$operator]}";
                }
            }
            $match = "$date >= $lower AND $date < $upper";
            return $operator === '!=' ? "NOT ($match)" : "($match)";
        }

        private function window_date_boundary($column, \DateTimeImmutable $local)
        {
            $utc = $local->setTimezone(new \DateTimeZone('UTC'));
            return $this->wpdb->prepare(
                "CASE WHEN RIGHT(TRIM($column), 1) <> 'Z' AND SUBSTRING(TRIM($column), 5, 1) = '-' THEN %s ELSE %s END",
                $local->format('Y-m-d H:i:s.u'),
                $utc->format('Y-m-d H:i:s.u')
            );
        }

        private function window_date_expression($column)
        {
            $value = "TRIM($column)";
            $day = '[1-9][0-9]{3}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])';
            $time = '([01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]';
            $iso = $this->wpdb->prepare("$value REGEXP %s", "^$day(T{$time}Z| $time)?$");
            $milliseconds = $this->wpdb->prepare("$value REGEXP %s", '^-?[0-9]{1,15}$');
            $last_day = "DAY(LAST_DAY(CONCAT(LEFT($value, 7), '-01')))";
            $clock = "CASE WHEN CHAR_LENGTH($value) = 10 THEN '00:00:00' ELSE SUBSTRING($value, 12, 8) END";
            return "CASE WHEN $iso THEN
                CASE WHEN CAST(SUBSTRING($value, 9, 2) AS UNSIGNED) <= $last_day
                    THEN CAST(CONCAT(LEFT($value, 10), ' ', $clock) AS DATETIME(6)) END
                WHEN $milliseconds THEN TIMESTAMPADD(MICROSECOND, NULLIF(CAST($value AS SIGNED), 0) * 1000, '1970-01-01 00:00:00.000000')
                END";
        }

        private function supports_regexp_replace()
        {
            $mariadb = stripos($this->wpdb->db_server_info(), 'MariaDB') !== false;
            return version_compare($this->wpdb->db_version(), $mariadb ? '10.0.5' : '8.0.0', '>=');
        }

        private function window_rank_expression($table_name)
        {
            // Unranked records sort before the normal ranks. Their IDs define stable fractional
            // positions near zero, so LexoRank can insert between any two imported records.
            return "COALESCE(NULLIF(`$table_name`.`rank_order`, ''), "
                . "CONCAT('0|000000:', LOWER(LPAD(CONV(`$table_name`.`id`, 10, 36), 13, '0')), '1'))";
        }

        public function orderby($args, $order_each_column = false)
        {
            $sql_string = " ORDER BY ";
            $orderByArgs = [];

            // Validate orderby column names against actual table columns
            $table_columns = $this->get_table_columns($args['table_name']);
            $allowed_columns = ['id', 'rank_order'];
            foreach ($table_columns as $col) {
                $allowed_columns[] = $col['Field'];
            }

            foreach ($args['orderby'] as $key => $value) {
                $value = sanitize_key($value);
                if (in_array($value, $allowed_columns, true)) {
                    $column = "`" . $args['table_name'] . "`.`" . $value . "`";
                    if ($order_each_column && $value === 'rank_order' && !empty($args['editor_window'])) {
                        $column = $this->window_rank_expression($args['table_name']);
                    } elseif ($order_each_column && in_array($value, $args['numeric_orderby'] ?? [], true)) {
                        $column = $this->window_number_expression($column);
                    } elseif ($order_each_column && in_array($value, $args['date_orderby'] ?? [], true)) {
                        $column = $this->window_date_expression($column);
                    } elseif ($order_each_column && in_array($value, $args['link_orderby'] ?? [], true)) {
                        [$url, $label] = $this->window_link_expressions($value, $allowed_columns);
                        $column = "LOWER(TRIM(COALESCE(NULLIF($label, ''), $url)))";
                    }
                    $orderByArgs[] = $column;
                }
            }

            if (empty($orderByArgs)) {
                $orderByArgs[] = "`" . $args['table_name'] . "`.`id`";
            }

            // Whitelist order direction
            $order = strtoupper(trim($args['order']));
            $direction = in_array($order, ['ASC', 'DESC'], true) ? ' ' . $order : ' ASC';
            $separator = $order_each_column ? $direction . ',' : ',';

            return $sql_string . implode($separator, $orderByArgs) . $direction;
        }

        public function get_table_columns($table_name)
        {
            global $wpdb;

            $table_name = $this->normalize_tablesome_table_name($table_name);
            if ($table_name === false) {
                return [];
            }

            $table_name_escaped = esc_sql($table_name);
            $sql = $this->wpdb->prepare("SHOW COLUMNS FROM %1s", $table_name_escaped);

            // $query = "SHOW COLUMNS FROM $table_name";
            $result = $wpdb->get_results($sql, 'ARRAY_A');

            // error_log(' result: ' . print_r($result, true));
            return $result;
        }

        public function does_column_exists($columns, $column_name)
        {
            foreach ($columns as $key => $column) {
                if ($column['Field'] == $column_name) {
                    return true;
                }
            }
            return false;
        }

        public function convert_conditions_to_sql_string($conditions, $table_name)
        {

            $table_name = $this->normalize_tablesome_table_name($table_name);
            if (!is_array($conditions) || $table_name === false) {
                return "";
            }

            $columns = $this->get_table_columns($table_name);
            foreach ($conditions as $key => $condition) {
                if (!is_array($condition)) {
                    unset($conditions[$key]);
                    continue;
                }
                $column_name = isset($condition['operand_1']) ? $condition['operand_1'] : '';

                // Remove columns which are not in Table
                if (!$this->does_column_exists($columns, $column_name)) {
                    unset($conditions[$key]);
                    continue;
                }

                if (isset($condition['conditions'])) {
                    if (!is_array($condition['conditions'])) {
                        unset($conditions[$key]);
                        continue;
                    }

                    foreach ($condition['conditions'] as $nested_key => $nested_condition) {
                        $nested_column_name = isset($nested_condition['operand_1']) ? $nested_condition['operand_1'] : '';
                        if (!$this->does_column_exists($columns, $nested_column_name)) {
                            unset($condition['conditions'][$nested_key]);
                        }
                    }

                    if (empty($condition['conditions'])) {
                        unset($conditions[$key]);
                        continue;
                    }

                    $conditions[$key] = $condition;
                }

                $operator = isset($condition['operator']) ? $condition['operator'] : '';
                if ($operator == 'empty' || $operator == 'is_empty') {
                    // Convert empty and not_empty to a condition_group
                    $conditions[$key] = $this->convert_condition_to_condition_group($condition, 'OR');
                    $new_condition = $condition;
                    $new_condition['operator'] = 'is_null';
                    array_push($conditions[$key]['conditions'], $new_condition);
                }

                if ($operator == 'not_empty' || $operator == 'is_not_empty') {
                    // Convert empty and not_empty to a condition_group
                    $conditions[$key] = $this->convert_condition_to_condition_group($condition, 'AND');
                    $new_condition = $condition;
                    $new_condition['operator'] = 'is_not_null';
                    array_push($conditions[$key]['conditions'], $new_condition);
                }
            }

            // error_log('$conditions : ' . print_r($conditions, true));

            // Return if filter conditions are empty
            if (empty($conditions)) {
                return "";
            }

            $condition_sql = [];
            foreach ($conditions as $condition) {

                if (isset($condition['conditions'])) {
                    $sql = $this->get_condition_group_sql($condition, $table_name);
                } else {
                    $sql = $this->get_single_condition_sql($condition, $table_name);
                }

                if ($sql !== '') {
                    $condition_sql[] = $sql;
                }
            }

            return empty($condition_sql) ? "" : " WHERE " . implode(" AND ", $condition_sql);
        }

        public function get_condition_group_sql($condition_group, $table_name)
        {
            if (!isset($condition_group['conditions']) || !is_array($condition_group['conditions'])) {
                return "";
            }

            $relation = isset($condition_group['relation']) ? strtoupper($condition_group['relation']) : 'AND';
            if ($relation !== 'AND' && $relation !== 'OR') {
                $relation = 'AND';
            }

            $condition_sql = array();
            foreach ($condition_group['conditions'] as $condition) {
                $sql = $this->get_single_condition_sql($condition, $table_name);
                if ($sql !== '') {
                    $condition_sql[] = $sql;
                }
            }

            if (empty($condition_sql)) {
                return "";
            }

            return " ( " . implode(" " . $relation . " ", $condition_sql) . " ) ";
        }

        public function convert_condition_to_condition_group($condition, $relation)
        {
            $condition_group = [
                'conditions' => [
                    $condition,
                ],
                'relation' => $relation,
            ];

            return $condition_group;
        }

        public function get_single_condition_sql($condition, $table_name)
        {
            $sql_string = '';
            $table_name = $this->normalize_tablesome_table_name($table_name);
            if (!is_array($condition) || $table_name === false) {
                return $sql_string;
            }

            $data_type = isset($condition['data_type']) && is_string($condition['data_type'])
                ? strtolower(trim($condition['data_type']))
                : '';
            $data_type_aliases = [
                'string' => 'text',
                'array' => 'json',
                'date' => 'datetime',
            ];
            if (isset($data_type_aliases[$data_type])) {
                $data_type = $data_type_aliases[$data_type];
            }
            if (!in_array($data_type, ['text', 'json', 'number', 'datetime'], true)) {
                return $sql_string;
            }
            $condition['data_type'] = $data_type;

            $operand1 = isset($condition['operand_1']) ? $this->sanitize_column_name($condition['operand_1']) : '';
            if (empty($operand1)) {
                return $sql_string;
            }

            $condition['operand_1'] = $operand1;
            $condition = $this->condition_modifier($condition);
            $operand1 = $condition['operand_1'];
            $mysql_operator = $condition['mysql_operator'];
            $operand2 = $condition['operand_2'];

            if ($condition['data_type'] == 'datetime') {
                // Todo: Detect operand2 format and convert to unix timestamp
                $sql_string .= $this->date_statements($condition, $table_name);
                // $sql_string .= "FROM_UNIXTIME(CAST($table_name.$operand1 / 1000 as UNSIGNED)) $mysql_operator '$operand2'";
            } else if ($condition['data_type'] == 'number') {
                $sql_string .= "CAST($table_name.$operand1 as UNSIGNED) $mysql_operator $operand2";
            } else if ($condition['data_type'] == 'json') {
                $json_expression = "JSON_EXTRACT($table_name.$operand1, '$.value')";
                if (!empty($condition['json_contains'])) {
                    $json_negation = !empty($condition['json_contains_not']) ? 'NOT ' : '';
                    $sql_string .= $json_negation . "JSON_CONTAINS($json_expression, $operand2)";
                } else if ($condition['operator'] == 'is' || $condition['operator'] == 'is_not') {
                    $json_equals = "JSON_CONTAINS($json_expression, $operand2) AND JSON_CONTAINS($operand2, $json_expression)";
                    $sql_string .= $condition['operator'] == 'is_not'
                        ? "NOT ($json_equals)"
                        : "($json_equals)";
                } else {
                    $sql_string .= "CAST($json_expression AS CHAR) $mysql_operator $operand2";
                }
            } else {
                $sql_string .= "TRIM(" . $table_name . "." . $operand1 . ") " . $mysql_operator . " " . $operand2;
            }

            return $sql_string;
        }

        public function date_statements($condition, $table_name)
        {
            $sql_string = '';
            $operand1 = $condition['operand_1'];
            $mysql_operator = $condition['mysql_operator'];
            $operand2 = $condition['operand_2'];
            $operand2_meta = isset($condition['operand_2_meta']) ? $condition['operand_2_meta'] : '';
            $operand1_date_format = isset($condition['operand_1_date_format']) ? $condition['operand_1_date_format'] : 'js_timestamp';
            $operator = isset($condition['operator']) ? $condition['operator'] : '';

            if ($condition['data_type'] != 'datetime') {
                return $sql_string;
            }

            $date_keywords = array(
                'today_and_after',
                'today_and_before',
                'today',
                'tomorrow',
                'yesterday',
                'last_seven_days',
                'last_thirty_days',
                'last_n_days',
                'next_n_days',
                'current_month',
                'current_year',
                'month',
                'year',
                'exact_date',
            );

            if (!in_array($operand2, $date_keywords, true)) {
                $operand2 = (int) $operand2;
            }
            $operand2_meta = (int) $operand2_meta;

            if ($operand2 == 'last_seven_days' || $operand2 == 'last_thirty_days' || $operand2 == 'last_n_days' || $operand2 == 'next_n_days') {
                if ($mysql_operator == 'is' || $mysql_operator == '=') {
                    $mysql_operator = 'BETWEEN';
                } else if ($mysql_operator == 'is_not' || $mysql_operator == '!=') {
                    $mysql_operator = 'NOT BETWEEN';
                }
            }

            if ($operand1_date_format == "js_timestamp") {
                $operand1_query_string = "FROM_UNIXTIME(CAST($table_name.$operand1 / 1000 as UNSIGNED))";
            } else {
                $operand1_query_string = $table_name . "." . $operand1;
            }

            // error_log('$mysql_operator : ' . $mysql_operator);
            // error_log('date_statements $condition : ' . print_r($condition, true));

            /* Special case for null and not null */
            if ($operator == 'null' || $operator == 'not_null' || $operator == 'is_null' || $operator == 'is_not_null') {
                $sql_string .= " $operand1_query_string $mysql_operator ";
                return $sql_string;
            }

            if ($operand2 == 'today_and_after') {
                $negate = ($mysql_operator == '!=' || $mysql_operator == 'is_not');
                $sql_string .= "DATE($operand1_query_string) " . ($negate ? '<' : '>=') . " CURDATE()";
            } else if ($operand2 == 'today_and_before') {
                $negate = ($mysql_operator == '!=' || $mysql_operator == 'is_not');
                $sql_string .= "DATE($operand1_query_string) " . ($negate ? '>' : '<=') . " CURDATE()";
            } else if ($operand2 == 'today') {
                $sql_string .= "DATE($operand1_query_string) $mysql_operator CURDATE()";
            } else if ($operand2 == 'tomorrow') {
                $sql_string .= "DATEDIFF($operand1_query_string, CURDATE()) $mysql_operator 1";
            } else if ($operand2 == 'yesterday') {
                $sql_string .= "DATEDIFF($operand1_query_string, CURDATE()) $mysql_operator -1";
            } else if ($operand2 == 'last_seven_days') {
                $sql_string .= "$operand1_query_string $mysql_operator  CURDATE() - INTERVAL 7 DAY AND CURDATE()";
            } else if ($operand2 == 'last_thirty_days') {
                $sql_string .= "$operand1_query_string $mysql_operator  CURDATE() - INTERVAL 30 DAY AND CURDATE()";
            } else if ($operand2 == 'last_n_days') {
                $operand2_meta = isset($operand2_meta) ? (int) $operand2_meta : 0;
                $sql_string .= "$operand1_query_string $mysql_operator  CURDATE() - INTERVAL $operand2_meta DAY AND CURDATE()";
            } else if ($operand2 == 'next_n_days') {
                $operand2_meta = isset($operand2_meta) ? (int) $operand2_meta : 0;
                $sql_string .= "$operand1_query_string $mysql_operator  CURDATE() AND CURDATE() + INTERVAL $operand2_meta DAY";
            } else if ($operand2 == 'current_month') {
                $sql_string .= "MONTH($operand1_query_string) $mysql_operator MONTH(CURRENT_DATE())";
            } else if ($operand2 == 'current_year') {
                $sql_string .= "YEAR($operand1_query_string) $mysql_operator YEAR(CURRENT_DATE())";
            } else if ($operand2 == 'month') {
                $sql_string .= "MONTH($operand1_query_string) $mysql_operator CAST($operand2_meta as UNSIGNED)";
            } else if ($operand2 == 'year') {
                $sql_string .= "YEAR($operand1_query_string) $mysql_operator CAST($operand2_meta as UNSIGNED)";
            } else if ($operand2 == 'exact_date') {
                $sql_string .= "DATE($operand1_query_string) $mysql_operator DATE(FROM_UNIXTIME(CAST($operand2_meta / 1000 as UNSIGNED)))";
            } else {
                $sql_string .= "DATE($operand1_query_string) $mysql_operator DATE(FROM_UNIXTIME(CAST($operand2 / 1000 as UNSIGNED)))";
            }

            return $sql_string;

        }

        public function condition_modifier($condition)
        {
            if ($this->is_general_condition($condition)) {
                $condition = $this->general_condition_modifier($condition);
                return $condition;
            }

            if ($condition['data_type'] == 'json') {
                return $this->json_condition_modifier($condition);
            }

            // Number and Datetime
            $condition = $this->number_condition_modifier($condition);

            // Text, RichText
            $condition = $this->string_condition_modifier($condition);

            return $condition;
        }

        /**
         * Prepare JSON-backed condition operands without coercing arrays to
         * the string "Array". JSON_CONTAINS handles both scalar and list
         * candidates for array-valued fields; equality compares the persisted
         * JSON value as a JSON document.
         *
         * @param array $condition Condition data.
         * @return array Prepared condition data.
         */
        public function json_condition_modifier($condition)
        {
            $operator = isset($condition['operator']) ? $condition['operator'] : '';
            $operand = isset($condition['operand_2']) ? $condition['operand_2'] : '';
            $json_operand = wp_json_encode(is_array($operand) ? array_values($operand) : $operand);

            if ($json_operand === false) {
                $json_operand = 'null';
            }

            $condition['operand_2'] = "'" . esc_sql($json_operand) . "'";

            if ($operator == 'contains' || $operator == 'does_not_contain') {
                $condition['mysql_operator'] = 'JSON_CONTAINS';
                $condition['json_contains'] = true;
                $condition['json_contains_not'] = ($operator == 'does_not_contain');
                return $condition;
            }

            if ($operator == 'is') {
                $condition['mysql_operator'] = '=';
                return $condition;
            }

            if ($operator == 'is_not') {
                $condition['mysql_operator'] = '<>';
                return $condition;
            }

            $validated_operator = $this->validate_operator(
                $operator,
                $this->get_allowed_string_operators()
            );
            $condition['mysql_operator'] = $validated_operator === false ? '=' : $validated_operator;

            return $condition;
        }

        public function is_general_condition($condition)
        {
            $general_conditions = array('empty', 'is_empty', 'not_empty', 'is_not_empty', 'is_null', 'is_not_null');
            return in_array($condition['operator'], $general_conditions);
        }

        public function general_condition_modifier($condition)
        {
            if ($condition['operator'] == 'empty' || $condition['operator'] == 'is_empty') {
                $condition['operand_2'] = "''";
                $condition['mysql_operator'] = "=";
            } else if ($condition['operator'] == 'not_empty' || $condition['operator'] == 'is_not_empty') {
                $condition['operand_2'] = "''";
                $condition['mysql_operator'] = "<>";
            } else if ($condition['operator'] == 'is_null') {
                $condition['operand_2'] = "";
                $condition['mysql_operator'] = "IS NULL";
            } else if ($condition['operator'] == 'is_not_null') {
                $condition['operand_2'] = "";
                $condition['mysql_operator'] = "IS NOT NULL";
            }

            return $condition;
        }

        /**
         * Get whitelist of allowed SQL operators for number/datetime data types
         * 
         * @return array Whitelist of safe SQL operators
         */
        private function get_allowed_number_operators()
        {
            return array(
                '=',
                '!=',
                '<>',
                '<',
                '<=',
                '>',
                '>=',
                'BETWEEN',
                'NOT BETWEEN',
                'IS',       // Used for date comparisons (e.g., date is today)
                'IS_NOT',   // Used for date exclusions (e.g., date is_not today)
            );
        }

        /**
         * Get whitelist of allowed SQL operators for text/json data types
         * 
         * @return array Whitelist of safe SQL operators
         */
        private function get_allowed_string_operators()
        {
            return array(
                '=',
                '!=',
                '<>',
                'LIKE',
                'NOT LIKE',
            );
        }

        /**
         * Validate and sanitize SQL operator
         * 
         * @param string $operator The operator to validate
         * @param array $allowed_operators Whitelist of allowed operators
         * @return string|false Validated operator or false if invalid
         */
        private function validate_operator($operator, $allowed_operators)
        {
            if (empty($operator) || !is_string($operator)) {
                return false;
            }

            // Remove any whitespace and convert to uppercase for comparison
            $operator_clean = strtoupper(trim($operator));

            // Check if operator is in whitelist
            if (in_array($operator_clean, array_map('strtoupper', $allowed_operators), true)) {
                return $operator_clean;
            }

            return false;
        }

        public function number_condition_modifier($condition)
        {
            // Allow only number and datetime
            if ($condition['data_type'] != 'number' && $condition['data_type'] != 'datetime') {
                return $condition;
            }

            // SECURITY FIX: Validate operator against whitelist
            $allowed_operators = $this->get_allowed_number_operators();
            $validated_operator = $this->validate_operator($condition['operator'], $allowed_operators);

            if ($validated_operator === false) {
                // Invalid operator - use safe default
                $condition['mysql_operator'] = '=';
            } else {
                $condition['mysql_operator'] = $validated_operator;
            }

            // The UI uses the semantic operators `is` and `is_not` for date
            // comparisons. MySQL's `IS` operator is intended for NULL tests,
            // so emit ordinary equality/inequality for date values.
            if ($condition['data_type'] == 'datetime' && is_string($condition['operator'])) {
                $operator = strtolower(trim($condition['operator']));
                if ($operator == 'is') {
                    $condition['mysql_operator'] = '=';
                } else if ($operator == 'is_not') {
                    $condition['mysql_operator'] = '!=';
                }
            }

            // SECURITY FIX: Cast operand_2 to numeric to prevent SQL injection
            // For number conditions, operand_2 is interpolated directly into SQL
            if ($condition['data_type'] == 'number') {
                $condition['operand_2'] = floatval($condition['operand_2']);
            }

            return $condition;

        }

        public function string_condition_modifier($condition)
        {

            // Allow only text and json
            if ($condition['data_type'] != 'text' && $condition['data_type'] != 'json') {
                // $condition['mysql_operator'] = $condition['operator'];
                return $condition;
            }

            // Map user-friendly operators to SQL operators
            if ($condition['operator'] == 'contains') {
                $condition['operand_2'] = "%" . $condition['operand_2'] . "%";
                $condition['mysql_operator'] = "LIKE";
            } else if ($condition['operator'] == 'does_not_contain') {
                $condition['operand_2'] = "%" . $condition['operand_2'] . "%";
                $condition['mysql_operator'] = "NOT LIKE";
            } else if ($condition['operator'] == 'starts_with') {
                $condition['operand_2'] = $condition['operand_2'] . "%";
                $condition['mysql_operator'] = "LIKE";
            } else if ($condition['operator'] == 'ends_with') {
                $condition['operand_2'] = "%" . $condition['operand_2'];
                $condition['mysql_operator'] = "LIKE";
            } else if ($condition['operator'] == 'is') {
                $condition['operand_2'] = $condition['operand_2'];
                $condition['mysql_operator'] = "=";
            } else if ($condition['operator'] == 'is_not') {
                $condition['operand_2'] = $condition['operand_2'];
                $condition['mysql_operator'] = "<>";
            } else {
                // SECURITY FIX: Validate operator against whitelist instead of direct assignment
                $allowed_operators = $this->get_allowed_string_operators();
                $validated_operator = $this->validate_operator($condition['operator'], $allowed_operators);

                if ($validated_operator === false) {
                    // Invalid operator - use safe default
                    $condition['mysql_operator'] = '=';
                } else {
                    $condition['mysql_operator'] = $validated_operator;
                }
            }

            // Escape operand_2 value to prevent SQL injection
            $condition['operand_2'] = "'" . esc_sql($condition['operand_2']) . "'";

            return $condition;
        }

        /**
         * Sanitize a column name to prevent SQL injection.
         * Only allows alphanumeric characters and underscores (matching the column_N pattern).
         *
         * @param string $column_name The column name to sanitize
         * @return string Sanitized column name, or empty string if invalid
         */
        public function sanitize_column_name($column_name)
        {
            if (empty($column_name) || !is_string($column_name)) {
                return '';
            }

            // Column names must match pattern: word characters only (letters, digits, underscores)
            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $column_name)) {
                error_log('sanitize_column_name: rejected invalid column name: ' . substr($column_name, 0, 100));
                return '';
            }

            return $column_name;
        }

        /**
         * Sanitize a column type for ALTER TABLE statements.
         * Only allows known MySQL data types.
         *
         * @param string $column_type The column type to sanitize
         * @return string Sanitized column type, or empty string if invalid
         */
        public function sanitize_column_type($column_type)
        {
            if (empty($column_type) || !is_string($column_type)) {
                return '';
            }

            $allowed_types = [
                'text', 'TEXT',
                'varchar', 'VARCHAR',
                'int', 'INT',
                'integer', 'INTEGER',
                'bigint', 'BIGINT',
                'float', 'FLOAT',
                'double', 'DOUBLE',
                'decimal', 'DECIMAL',
                'date', 'DATE',
                'datetime', 'DATETIME',
                'timestamp', 'TIMESTAMP',
                'boolean', 'BOOLEAN',
                'tinyint', 'TINYINT',
                'smallint', 'SMALLINT',
                'mediumint', 'MEDIUMINT',
                'mediumtext', 'MEDIUMTEXT',
                'longtext', 'LONGTEXT',
                'json', 'JSON',
            ];

            $type_upper = strtoupper(trim($column_type));

            // Handle types with length specifiers like VARCHAR(255)
            if (preg_match('/^([A-Z]+)(\(\d+\))?$/', $type_upper, $matches)) {
                if (in_array($matches[1], array_map('strtoupper', $allowed_types), true)) {
                    return $type_upper;
                }
            }

            // Check for exact match
            if (in_array($column_type, $allowed_types, true)) {
                return $column_type;
            }

            error_log('sanitize_column_type: rejected invalid column type: ' . substr($column_type, 0, 100));
            return '';
        }

        /**
         * Create the records table of a table if it is missing, then bring its columns in line with
         * the table meta: add the missing columns, add or drop the column_N_meta columns of url,
         * button and file cells, and drop the columns the request deleted. Rows are never touched.
         *
         * @param integer $table_id
         * @param array $table_meta The table meta data (columns). Empty creates only the default columns.
         * @param array $requests Reads $requests['columns_deleted']: ids of the columns to drop.
         * @return bool False for an invalid table id or when CREATE/ALTER fails; true otherwise.
         */
        public function ensure_table($table_id, array $table_meta = array(), array $requests = array())
        {
            $table_name = $this->table_catalog->get_table_name($table_id);
            if (empty($table_name)) {
                return false;
            }

            $table_columns = $this->table_catalog->helper->get_table_columns($table_meta);

            if (!$this->table_catalog->table_exists($table_id)) {
                $schema = $this->schema->get_schema($table_columns);
                // Do not re-check table_exists() here: WP unit tests rewrite CREATE to TEMPORARY
                // tables, which SHOW TABLES / INFORMATION_SCHEMA do not list.
                $created = $this->wpdb->query("CREATE TABLE IF NOT EXISTS {$table_name} ( {$schema} ) " . $this->wpdb->get_charset_collate());
                if ($created === false || $this->wpdb->last_error !== '') {
                    return false;
                }
            }

            $existing_columns = array_column((array) $this->get_table_columns($table_name), 'Field');
            if ($this->wpdb->last_error !== '') {
                return false;
            }

            foreach ($table_columns as $table_column) {
                if (!$this->add_text_column($table_name, $table_column, $existing_columns)) {
                    return false;
                }
            }

            foreach ($this->cell_meta_columns($table_meta) as $name => $required) {
                if ($required && !$this->add_text_column($table_name, $name, $existing_columns)) {
                    return false;
                }
            }

            $columns_deleted = (array) ($requests['columns_deleted'] ?? []);
            return !empty($requests['defer_drops']) || (
                $this->reset_retained_columns($table_id, $table_meta, $columns_deleted) !== false
                && $this->drop_unused_columns($table_id, $table_meta, $columns_deleted)
            );
        }

        /**
         * @return bool False when the ALTER fails; true when the column exists or was added.
         */
        private function add_text_column($table_name, $column_name, array &$existing_columns)
        {
            $column_name = $this->sanitize_column_name($column_name);
            if (empty($column_name) || in_array($column_name, $existing_columns, true)) {
                return true;
            }
            $result = $this->wpdb->query("ALTER TABLE {$table_name} ADD COLUMN `{$column_name}` text default '';");
            if ($result === false || $this->wpdb->last_error !== '') {
                return false;
            }
            $existing_columns[] = $column_name;
            return true;
        }

        /**
         * A legacy column deletion can name a retained column. Clear its old values
         * before row writes and keep the column available for the incoming cells.
         */
        public function reset_retained_columns($table_id, array $table_meta, array $columns_deleted)
        {
            $active = $this->table_catalog->helper->get_table_columns($table_meta);
            $retained = array_intersect($this->requested_column_names($columns_deleted), $active);
            $meta_columns = $this->cell_meta_columns($table_meta);
            $drop = $restore = $retained;
            foreach ($retained as $name) {
                $meta_name = $name . '_meta';
                $drop[] = $meta_name;
                if (!empty($meta_columns[$meta_name])) {
                    $restore[] = $meta_name;
                }
            }

            if (!$this->alter_columns($table_id, $drop, $restore)) {
                return false;
            }
            return array_map('intval', array_keys(array_intersect($active, $retained)));
        }

        /** Remove obsolete columns and metadata after the save's other writes. */
        public function drop_unused_columns($table_id, array $table_meta, array $columns_deleted)
        {
            $active = $this->table_catalog->helper->get_table_columns($table_meta);
            $obsolete = array_diff($this->requested_column_names($columns_deleted), $active);
            $drop = array_keys(array_filter($this->cell_meta_columns($table_meta), function ($required) {
                return !$required;
            }));
            foreach ($obsolete as $name) {
                $drop[] = $name;
                $drop[] = $name . '_meta';
            }

            return $this->alter_columns($table_id, $drop);
        }

        private function requested_column_names(array $ids)
        {
            $names = [];
            foreach ($ids as $id) {
                if ((is_int($id) && $id >= 0) || (is_string($id) && ctype_digit($id))) {
                    $names[] = 'column_' . $id;
                }
            }
            return $names;
        }

        /** Apply the selected DROP and ADD clauses in one ALTER. */
        private function alter_columns($table_id, array $drop, array $restore = [])
        {
            $table_name = $this->table_catalog->get_table_name($table_id);
            if (empty($table_name)) {
                return false;
            }

            if (empty($drop)) {
                return true;
            }

            $existing = array_column((array) $this->get_table_columns($table_name), 'Field');
            if ($this->wpdb->last_error !== '') {
                return false;
            }
            $drop = array_intersect(array_unique($drop), $existing);
            if (empty($drop)) {
                return true;
            }

            // Clause names are generated from validated numeric IDs and matched to the physical schema.
            $clauses = array_map(function ($name) {
                return 'DROP COLUMN `' . $name . '`';
            }, $drop);
            foreach (array_intersect(array_unique($restore), $drop) as $name) {
                $clauses[] = 'ADD COLUMN `' . $name . "` TEXT DEFAULT ''";
            }
            $sql = $this->wpdb->prepare('ALTER TABLE %1s ' . implode(', ', $clauses), $table_name);
            $result = $this->wpdb->query($sql);
            return $result !== false && $this->wpdb->last_error === '';
        }

        private function cell_meta_columns(array $table_meta)
        {
            $columns = [];
            foreach (($table_meta['columns'] ?? []) as $column) {
                $id = $column['id'] ?? null;
                if ((is_int($id) && $id >= 0) || (is_string($id) && ctype_digit($id))) {
                    $columns['column_' . $id . '_meta'] = in_array($column['format'] ?? '', ['url', 'button', 'file'], true);
                }
            }
            return $columns;
        }

        /**
         * Delete one row of a records table.
         *
         * @param string $table_name The table name, with or without the table prefix.
         * @param integer|string $record_id
         * @return int|false The number of deleted rows (1), false if the row does not exist, the
         *                   id or table name is invalid, or the delete failed.
         */
        public function delete_record($table_name, $record_id)
        {
            $table_name = $this->normalize_tablesome_table_name($table_name);
            $record_id = $this->normalize_record_id($record_id);
            if ($table_name === false || $record_id === 0) {
                return false;
            }

            $result = $this->wpdb->delete($table_name, array('id' => $record_id), array('%d'));
            return empty($result) ? false : $result;
        }

        /**
         * Update columns of one row of a records table. The values are stored exactly as given
         * (pass them unslashed); only keys that are columns of the table are written, never `id`.
         *
         * @param string $table_name The table name, with or without the table prefix.
         * @param integer|string $record_id
         * @param array $data column name => value
         * @return int|bool The number of changed rows; true if no given value differs from the
         *                  stored row (no query is run); false if the row does not exist, the id,
         *                  table name or a value is invalid, the update failed or changed no row
         *                  (then $wpdb->last_error is empty and $wpdb->rows_affected is 0).
         */
        public function update_record_by_id($table_name, $record_id, array $data)
        {
            $table_name = $this->normalize_tablesome_table_name($table_name);
            $record_id = $this->normalize_record_id($record_id);
            if ($table_name === false || $record_id === 0) {
                return false;
            }

            $item = $this->wpdb->get_row($this->wpdb->prepare("SELECT * FROM {$table_name} WHERE id = %d", $record_id), ARRAY_A);
            if (empty($item)) {
                return false;
            }

            unset($data['id']);
            $data = array_intersect_key($data, $item);

            $changed = false;
            foreach ($data as $column => $value) {
                if (!is_scalar($value) && !is_null($value)) {
                    return false;
                }
                // wpdb returns every column as a string (or null).
                if ((is_null($value) ? null : (string) $value) !== $item[$column]) {
                    $changed = true;
                }
            }
            if (!$changed) {
                return true;
            }

            $save = array();
            foreach ($data as $column => $value) {
                if (in_array($column, array('post_id', 'author_id'), true)) {
                    $value = intval($value);
                } elseif (in_array($column, array('created_at', 'updated_at'), true)) {
                    $timestamp = is_null($value) ? false : strtotime((string) $value);
                    if ($timestamp === false) {
                        continue;
                    }
                    $value = gmdate('Y-m-d H:i:s', $timestamp);
                }
                $save[$column] = $value;
            }
            if (empty($save)) {
                return false;
            }

            $result = $this->wpdb->update($table_name, $save, array('id' => $record_id));
            return empty($result) ? false : $result;
        }

        /** @return int The positive integer id, or 0 if $record_id is not one. */
        private function normalize_record_id($record_id)
        {
            if (!is_int($record_id) && !(is_string($record_id) && ctype_digit($record_id))) {
                return 0;
            }
            return absint($record_id);
        }

        /**
         * Copy the records table of a table to the records table of another: create the destination
         * with the schema of the source, then copy the rows.
         *
         * An empty source is a successful duplicate (the cloned schema is kept). A failed count is
         * never mistaken for an empty source.
         *
         * @param integer $source_table_id
         * @param integer $destination_table_id
         * @return bool
         */
        public function duplicate_table_storage($source_table_id, $destination_table_id)
        {
            $source = $this->table_catalog->get_table_name($source_table_id);
            $destination = $this->table_catalog->get_table_name($destination_table_id);
            if (empty($source) || empty($destination)) {
                return false;
            }

            $cloned = $this->wpdb->query("CREATE TABLE IF NOT EXISTS {$destination} LIKE {$source}");
            if (empty($cloned)) {
                return false;
            }

            $source_records_count = intval($this->wpdb->get_var("SELECT COUNT(*) FROM {$source}"));
            if ($this->wpdb->last_error !== '') {
                return false;
            }
            if ($source_records_count === 0) {
                return true;
            }

            // INSERT ... SELECT of zero rows would report 0, which is why an empty source returns above.
            $copied = $this->wpdb->query("INSERT INTO {$destination} SELECT * FROM {$source}");
            return !empty($copied);
        }

        public function delete_table($table_id)
        {
            global $wpdb;
            $table_id = intval($table_id);
            $table_name = TABLESOME_TABLE_NAME . '_' . $table_id;
            $table_name = $wpdb->prefix . $table_name;
            $query = "DROP TABLE IF EXISTS `$table_name`";
            $result = $wpdb->query($query);
            // error_log('delete_table $result : ' . $result);
            return $result;
        }

        public function empty_the_table($table_id)
        {
            global $wpdb;
            $table_id = intval($table_id);
            $table_name = TABLESOME_TABLE_NAME . '_' . $table_id;
            $table_name = $wpdb->prefix . $table_name;
            $test_record_id = (int) get_post_meta($table_id, \Tablesome\Includes\Modules\Onboarding_Forms_Service::TEST_RECORD_META_KEY, true);
            $query = "DELETE FROM `$table_name`";
            $result = $wpdb->query($query);
            if ($result !== false) {
                \Tablesome\Includes\Modules\Onboarding_Forms_Service::clear_test_entry_metadata($table_id, $test_record_id);
            }
            return $result;
        }

    } // END CLASS
}

//
