<?php

namespace Tablesome\Includes\Modules\Datatable;

if (!class_exists('\Tablesome\Includes\Modules\Datatable\Datatable')) {
    class Datatable
    {
        public $wpdb;
        public $wp_prefix;
        public $table_name;
        public $records;
        public $columns;
        public $options;
        public $myque;
        public $tablesomedb_rest_api;
        public $tablesome_db;
        public $post;
        public $record;
        public $settings;
        public $access_controller;
        public $table_catalog;

        private const SHEET_PUBLICATION = '_tablesome_sheet_publication';
        // Readers and the publish step take turns on the publication lock. Each waits this long
        // for the other before it reports that the table is updating.
        private const SHEET_LOCK_WAIT_SECONDS = 3;
        private static $sheet_locks = [];

        // public $source;

        public function __construct()
        {
            // $this->records = new \Tablesome\Includes\Modules\Datatable\Records();
            $this->myque = new \Tablesome\Includes\Modules\Myque\Myque();
            // $this->tablesome_db = new \Tablesome\Includes\Modules\TablesomeDB\TablesomeDB();
            // $this->tablesomedb_rest_api = new \Tablesome\Includes\Modules\TablesomeDB_Rest_Api\TablesomeDB_Rest_Api();

            global $wpdb;
            $this->wpdb = $wpdb;
            $this->wp_prefix = $this->wpdb->prefix;

            $this->post = new \Tablesome\Includes\Modules\Datatable\Post();

            // Single Records
            $this->records = new \Tablesome\Includes\Modules\Datatable\Records();

            // Single Record
            $this->record = new \Tablesome\Includes\Modules\Datatable\Record($this);
            $this->settings = new \Tablesome\Includes\Modules\Datatable\Settings();

            $this->access_controller = new \Tablesome\Components\TablesomeDB\Access_Controller();

            $this->table_catalog = new \Tablesome\Includes\Modules\Myque\TableCatalog();
        }

        public function reset_entire_table_data($params)
        {
            $columns = isset($params['columns']) && is_array($params['columns']) ? $params['columns'] : [];
            $table_id = $params['table_id'] ?? 0;
            $publication = $this->publication_columns($columns);
            $live = $this->get_table_name($table_id);
            $incoming = $live . '_incoming';
            $previous = $live . '_previous';
            if ($live === '' || !$publication || $this->quote_replacement_identifier($live, $incoming) === ''
                || $this->quote_replacement_identifier($live, $previous) === '') {
                return false;
            }

            // One refresh owns the fixed staging names. Another request, including one on this
            // connection, leaves the last published rows and column meta untouched.
            $result = $this->with_sheet_lock($this->sheet_lock_name('tablesome_gsheet_', $table_id), function () use ($table_id, $live, $incoming, $previous, $publication, $params) {
                $test_record_id = (int) get_post_meta($table_id, \Tablesome\Includes\Modules\Onboarding_Forms_Service::TEST_RECORD_META_KEY, true);
                $replaced = $this->replace_locked_table($table_id, $live, $incoming, $previous, $publication, $params);
                if ($replaced === true) {
                    \Tablesome\Includes\Modules\Onboarding_Forms_Service::clear_test_entry_metadata($table_id, $test_record_id);
                }
                return $replaced;
            });
            return $result === true;
        }

        private function publication_columns(array $columns)
        {
            if (!$columns) {
                return [];
            }
            $last = -1;
            $published = [];
            foreach ($columns as $column) {
                if (!is_array($column)) {
                    return [];
                }
                if (!isset($column['id']) || empty($column['id'])) {
                    $last++;
                    $column['id'] = $last;
                }
                if (!preg_match('/\A[0-9]+\z/', (string) $column['id'])) {
                    return [];
                }
                if (!isset($column['format']) || $column['format'] === '' || $column['format'] === null) {
                    $column['format'] = 'text';
                }
                $published[] = $column;
            }
            if ($last < 0) {
                foreach ($published as $column) {
                    $last = max($last, (int) $column['id']);
                }
            }
            return [
                'columns' => $published,
                'last_column_id' => $last,
            ];
        }

        public static function is_sheet_table($table_id)
        {
            return (bool) (new \Tablesome\Includes\Utils())->get_workflow_action_meta($table_id, 17);
        }

        public static function sheet_schema(array $columns)
        {
            return hash('sha256', serialize($columns));
        }

        public static function sheet_changed()
        {
            return new \WP_Error('tablesome_sheet_schema_changed', __('This Google Sheets table changed. Reload the page.', 'tablesome'), ['status' => 409]);
        }

        public function with_published_sheet($table_id, callable $read)
        {
            $live = $this->get_table_name($table_id);
            if ($live === '') {
                return $this->sheet_publication_busy();
            }
            $previous = $live . '_previous';
            return $this->with_sheet_publication_lock($table_id, function () use ($table_id, $live, $previous, $read) {
                if (metadata_exists('post', $table_id, self::SHEET_PUBLICATION) || $this->replacement_table_exists($live, $previous) !== false) {
                    return $this->sheet_publication_busy();
                }
                return $read();
            });
        }

        private function sheet_publication_busy()
        {
            return new \WP_Error('tablesome_sheet_publication_busy', __('This Google Sheets table is updating. Try again.', 'tablesome'), ['status' => 503]);
        }

        private function with_sheet_publication_lock($table_id, callable $operation)
        {
            $name = $this->sheet_lock_name('tablesome_gsheet_publish_', $table_id);
            return $this->with_sheet_lock($name, function () use ($table_id, $operation) {
                // The workflow lookup may have primed the metadata before the lock.
                wp_cache_delete($table_id, 'post_meta');
                return $operation();
            }, self::SHEET_LOCK_WAIT_SECONDS);
        }

        private function sheet_lock_name($base, $table_id)
        {
            // MySQL advisory locks are server-wide. Scope them to this site's database and
            // table prefix. Names stay within MySQL's 64-character limit.
            $database = $this->wpdb->dbname ?: (defined('DB_NAME') ? DB_NAME : '');
            $site = substr(md5($database . '|' . $this->wp_prefix), 0, 12);
            return $base . $site . '_' . (int) $table_id;
        }

        private function with_sheet_lock($name, callable $operation, $wait_seconds = 0)
        {
            if (isset(self::$sheet_locks[$name]) || !($this->wpdb->dbh instanceof \mysqli)) {
                return $this->sheet_publication_busy();
            }
            $got = $this->wpdb->get_var($this->wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, (int) $wait_seconds));
            if ((string) $got !== '1') {
                return $this->sheet_publication_busy();
            }

            $connection = $this->wpdb->dbh;
            if (!($connection instanceof \mysqli)) {
                return $this->sheet_publication_busy();
            }
            $thread_id = @$connection->thread_id;
            if (!$thread_id) {
                return $this->sheet_publication_busy();
            }
            $same_session = function () use ($connection, $thread_id) {
                try {
                    return $this->wpdb->dbh === $connection && @$connection->thread_id === $thread_id;
                } catch (\Error $error) {
                    return false;
                }
            };
            $session_lost = new \RuntimeException('The Sheets database session changed.');
            $guard = static function ($query) use ($same_session, $session_lost) {
                if (!$same_session()) {
                    throw $session_lost;
                }
                return $query;
            };
            // wpdb otherwise reconnects and replays the original SQL without the
            // old connection's advisory lock. Scope the setting to the operation.
            $retries = $this->wpdb->reconnect_retries;
            $this->wpdb->reconnect_retries = 0;
            self::$sheet_locks[$name] = true;
            add_filter('query', $guard, PHP_INT_MAX);
            try {
                $result = $operation();
                return $same_session() ? $result : $this->sheet_publication_busy();
            } catch (\RuntimeException $error) {
                if ($error !== $session_lost) {
                    throw $error;
                }
                return $this->sheet_publication_busy();
            } finally {
                remove_filter('query', $guard, PHP_INT_MAX);
                unset(self::$sheet_locks[$name]);
                try {
                    if ($same_session()) {
                        $this->wpdb->get_var($this->wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
                    }
                } finally {
                    $this->wpdb->reconnect_retries = $retries;
                }
            }
        }

        private function replace_locked_table($table_id, $live, $incoming, $previous, array $publication, array $params)
        {
            $recovered = $this->with_sheet_publication_lock($table_id, function () use ($table_id, $live, $incoming, $previous) {
                return $this->recover_sheet_publication($table_id, $live, $incoming, $previous);
            });
            if ($recovered !== true) {
                return false;
            }

            $columns = $publication['columns'];
            // Stage rows without holding the publication lock. Readers can still read the live table.
            $this->drop_replacement_table($live, $incoming);
            if (!$this->create_replacement_table($live, $incoming, $columns)) {
                $this->drop_replacement_table($live, $incoming);
                return false;
            }

            $rows = array_values($params['recordsData']['records_inserted'] ?? []);
            $expected = min(count($rows), (int) TABLESOME_MAX_RECORDS_TO_READ);
            $inserted = $expected === 0
                ? 0
                : $this->insert_replacement_rows($table_id, $live, $incoming, $columns, array_slice($rows, 0, $expected));
            if ($inserted !== $expected) {
                $this->drop_replacement_table($live, $incoming);
                return false;
            }

            $published = $this->with_sheet_publication_lock($table_id, function () use ($table_id, $live, $incoming, $previous, $publication) {
                $data = get_post_meta($table_id, 'tablesome_data', true);
                $existing = is_array($data) ? $data : [];
                $generation = wp_generate_uuid4();
                $stored_data = [
                    'editorState' => isset($existing['editorState']) && is_array($existing['editorState']) ? $existing['editorState'] : [],
                    'options' => isset($existing['options']) && is_array($existing['options']) ? $existing['options'] : [],
                    'columns' => $publication['columns'],
                    'rows' => [],
                    'meta' => [
                        'last_column_id' => $publication['last_column_id'],
                        'sheet_generation' => $generation,
                    ],
                ];
                $had_live = $this->replacement_table_exists($live, $live);
                if ($had_live === null) {
                    return false;
                }
                $journal = [
                    'generation' => $generation,
                    'expected_data' => hash('sha256', serialize($stored_data)),
                    'had_live' => $had_live,
                    'had_meta' => metadata_exists('post', $table_id, 'tablesome_data'),
                    'old_data' => $data,
                ];
                if (!add_post_meta($table_id, self::SHEET_PUBLICATION, wp_slash($journal), true)) {
                    return false;
                }

                $stored = false;
                if ($this->publish_replacement_table($live, $incoming, $previous, $had_live)) {
                    update_post_meta($table_id, 'tablesome_data', wp_slash($stored_data));
                    $stored = $this->sheet_metadata_matches($table_id, $journal);
                }
                // Keep the journal if cleanup or rollback fails, so the next refresh
                // must resolve it before it reuses the staging names.
                $this->recover_sheet_publication($table_id, $live, $incoming, $previous);
                return $stored;
            });
            if (is_wp_error($published)) {
                $this->drop_replacement_table($live, $incoming);
            }
            return $published === true;
        }

        private function recover_sheet_publication($table_id, $live, $incoming, $previous)
        {
            $has_previous = $this->replacement_table_exists($live, $previous);
            if ($has_previous === null) {
                return false;
            }
            $journal = get_post_meta($table_id, self::SHEET_PUBLICATION, true);
            if (!metadata_exists('post', $table_id, self::SHEET_PUBLICATION)) {
                // An earlier build may have left a backup without recording its generation.
                return !$has_previous;
            }
            if (!is_array($journal) || empty($journal['generation']) || !is_string($journal['expected_data'] ?? null)
                || !is_bool($journal['had_live'] ?? null) || !is_bool($journal['had_meta'] ?? null)
                || !array_key_exists('old_data', $journal)) {
                return false;
            }

            $has_live = $this->replacement_table_exists($live, $live);
            if ($has_live === null) {
                return false;
            }
            if ($this->sheet_metadata_matches($table_id, $journal)) {
                if (!$has_live || ($has_previous && !$this->drop_replacement_table($live, $previous))) {
                    return false;
                }
            } else {
                // Preserve the backup until the old metadata is also available.
                if (!$this->restore_sheet_metadata($table_id, $journal)) {
                    return false;
                }
                if ($has_previous) {
                    if (!$this->restore_previous_table($live, $incoming, $previous, $has_live)) {
                        return false;
                    }
                } elseif ($journal['had_live']) {
                    if (!$has_live) {
                        return false;
                    }
                } elseif ($has_live && !$this->drop_replacement_table($live, $live)) {
                    return false;
                }
            }

            return $this->drop_replacement_table($live, $incoming)
                && delete_post_meta($table_id, self::SHEET_PUBLICATION);
        }

        private function sheet_metadata_matches($table_id, array $journal)
        {
            $saved = get_post_meta($table_id, 'tablesome_data', true);
            return ($saved['meta']['sheet_generation'] ?? null) === $journal['generation']
                && hash('sha256', serialize($saved)) === $journal['expected_data'];
        }

        private function restore_sheet_metadata($table_id, array $journal)
        {
            if (!$journal['had_meta']) {
                delete_post_meta($table_id, 'tablesome_data');
                return !metadata_exists('post', $table_id, 'tablesome_data');
            }

            if (get_post_meta($table_id, 'tablesome_data', true) !== $journal['old_data']) {
                update_post_meta($table_id, 'tablesome_data', wp_slash($journal['old_data']));
            }
            return get_post_meta($table_id, 'tablesome_data', true) === $journal['old_data'];
        }

        private function quote_replacement_identifier($live, $name)
        {
            if (!is_string($live) || !is_string($name)
                || !preg_match('/\A[A-Za-z0-9_]+\z/', $live)
                || !preg_match('/\A[A-Za-z0-9_]+\z/', $name)) {
                return '';
            }
            if ($name !== $live && $name !== $live . '_incoming' && $name !== $live . '_previous') {
                return '';
            }
            return '`' . $name . '`';
        }

        private function drop_replacement_table($live, $name)
        {
            $quoted = $this->quote_replacement_identifier($live, $name);
            if ($quoted === '') {
                return false;
            }
            return $this->wpdb->query('DROP TABLE IF EXISTS ' . $quoted) !== false;
        }

        private function replacement_table_exists($live, $name)
        {
            $definition = $this->replacement_table_definition($live, $name);
            return $definition === null ? null : $definition !== false;
        }

        private function replacement_table_definition($live, $name)
        {
            $quoted = $this->quote_replacement_identifier($live, $name);
            if ($quoted === '') {
                return null;
            }
            // SHOW CREATE also sees the WordPress harness's session tables.
            $suppressed = $this->wpdb->suppress_errors(true);
            try {
                $row = $this->wpdb->get_row('SHOW CREATE TABLE ' . $quoted, ARRAY_N);
                if (is_array($row) && isset($row[1])) {
                    return $row[1];
                }
                // ER_NO_SUCH_TABLE is the only confirmed absence. All other
                // failures leave table ownership unknown.
                return $this->wpdb->last_error && $this->wpdb->dbh->errno === 1146 ? false : null;
            } finally {
                $this->wpdb->suppress_errors($suppressed);
                $this->wpdb->last_error = '';
            }
        }

        private function create_replacement_table($live, $name, array $columns)
        {
            $quoted = $this->quote_replacement_identifier($live, $name);
            if ($quoted === '') {
                return false;
            }
            $names = [];
            foreach ($columns as $column) {
                if (!is_array($column) || !isset($column['id']) || !preg_match('/\A[0-9]+\z/', (string) $column['id'])) {
                    return false;
                }
                $names[] = 'column_' . $column['id'];
            }
            if (!$names) {
                return false;
            }
            $schema = (new \Tablesome\Includes\Modules\Myque\Schema())->get_schema($names);
            return $this->wpdb->query('CREATE TABLE ' . $quoted . ' (' . $schema . ')') !== false;
        }

        private function insert_replacement_rows($table_id, $live, $name, array $columns, array $rows)
        {
            $meta = get_tablesome_data($table_id);
            if (!is_array($meta)) {
                $meta = [];
            }
            $meta['columns'] = $columns;
            $inserted = 0;
            $batch = max(1, (int) TABLESOME_BATCH_SIZE);
            foreach (array_chunk($rows, $batch) as $chunk) {
                $records = $this->records->get_inserts_record_values($table_id, [
                    'rows' => $chunk,
                    'meta_data' => $meta,
                ]);
                $count = $this->insert_replacement_records($live, $name, $records);
                if (!$count) {
                    return $inserted;
                }
                $inserted += (int) $count;
            }
            return $inserted;
        }

        private function insert_replacement_records($live, $name, array $records)
        {
            $quoted = $this->quote_replacement_identifier($live, $name);
            if ($quoted === '' || !$records) {
                return 0;
            }
            $table_columns = $this->wpdb->get_col('SHOW COLUMNS FROM ' . $quoted);
            if (!is_array($table_columns) || !$table_columns) {
                return 0;
            }
            $fields = [];
            foreach ($records as $item) {
                if (!is_array($item)) {
                    continue;
                }
                foreach (array_keys($item) as $field) {
                    if (is_string($field) && preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $field)
                        && in_array($field, $table_columns, true) && !in_array($field, $fields, true)) {
                        $fields[] = $field;
                    }
                }
            }
            if (!$fields) {
                return 0;
            }
            $field_sql = array_map(static function ($field) {
                return '`' . $field . '`';
            }, $fields);
            $row_placeholder = '(' . implode(', ', array_fill(0, count($fields), '%s')) . ')';
            $row_placeholders = [];
            $values = [];
            foreach ($records as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $row_placeholders[] = $row_placeholder;
                foreach ($fields as $field) {
                    $values[] = $item[$field] ?? '';
                }
            }
            if (!$row_placeholders) {
                return 0;
            }
            $query = 'INSERT INTO ' . $quoted . ' (' . implode(', ', $field_sql) . ') VALUES ' . implode(', ', $row_placeholders);
            $result = $this->wpdb->query($this->wpdb->prepare($query, $values));
            $this->wpdb->flush();
            return $result ? (int) $result : 0;
        }

        private function publish_replacement_table($live, $incoming, $previous, $had_live)
        {
            $live_sql = $this->quote_replacement_identifier($live, $live);
            $incoming_sql = $this->quote_replacement_identifier($live, $incoming);
            $previous_sql = $this->quote_replacement_identifier($live, $previous);
            if ($live_sql === '' || $incoming_sql === '' || $previous_sql === '') {
                return false;
            }
            $temporary = $this->replacement_is_temporary($live, $incoming);
            if ($temporary === null) {
                return false;
            }
            if ($temporary) {
                return $this->publish_temporary_replacement($live_sql, $incoming_sql, $previous_sql, $had_live);
            }
            $sql = $had_live
                ? 'RENAME TABLE ' . $live_sql . ' TO ' . $previous_sql . ', ' . $incoming_sql . ' TO ' . $live_sql
                : 'RENAME TABLE ' . $incoming_sql . ' TO ' . $live_sql;
            return $this->wpdb->query($sql) !== false;
        }

        private function restore_previous_table($live, $incoming, $previous, $has_live)
        {
            $live_sql = $this->quote_replacement_identifier($live, $live);
            $incoming_sql = $this->quote_replacement_identifier($live, $incoming);
            $previous_sql = $this->quote_replacement_identifier($live, $previous);
            if ($live_sql === '' || $incoming_sql === '' || $previous_sql === '') {
                return false;
            }
            $temporary = $this->replacement_is_temporary($live, $has_live ? $live : $previous);
            if ($temporary === null) {
                return false;
            }
            if (!$has_live) {
                $rename = $temporary
                    ? 'ALTER TABLE ' . $previous_sql . ' RENAME TO ' . $live_sql
                    : 'RENAME TABLE ' . $previous_sql . ' TO ' . $live_sql;
                return $this->wpdb->query($rename) !== false;
            }
            if ($temporary) {
                if ($this->wpdb->query('ALTER TABLE ' . $live_sql . ' RENAME TO ' . $incoming_sql) === false) {
                    return false;
                }
                if ($this->wpdb->query('ALTER TABLE ' . $previous_sql . ' RENAME TO ' . $live_sql) === false) {
                    return false;
                }
                return true;
            }
            return $this->wpdb->query('RENAME TABLE ' . $live_sql . ' TO ' . $incoming_sql . ', ' . $previous_sql . ' TO ' . $live_sql) !== false;
        }

        private function replacement_is_temporary($live, $name)
        {
            $definition = $this->replacement_table_definition($live, $name);
            return is_string($definition) ? stripos($definition, 'CREATE TEMPORARY TABLE') === 0 : null;
        }

        private function publish_temporary_replacement($live_sql, $incoming_sql, $previous_sql, $had_live)
        {
            // MySQL cannot RENAME a temporary table. ALTER keeps the test session's tables,
            // and a failed second rename puts the previous table back.
            if ($had_live) {
                if ($this->wpdb->query('ALTER TABLE ' . $live_sql . ' RENAME TO ' . $previous_sql) === false) {
                    return false;
                }
                if ($this->wpdb->query('ALTER TABLE ' . $incoming_sql . ' RENAME TO ' . $live_sql) === false) {
                    $this->wpdb->query('ALTER TABLE ' . $previous_sql . ' RENAME TO ' . $live_sql);
                    return false;
                }
                return true;
            }
            return $this->wpdb->query('ALTER TABLE ' . $incoming_sql . ' RENAME TO ' . $live_sql) !== false;
        }

        public function run_crud_with_monitoring($params)
        {
            $debug_enabled = defined('TABLESOME_DEBUG_LARGE_TABLES') && TABLESOME_DEBUG_LARGE_TABLES === true;

            if (!$debug_enabled) {
                return $this->run_crud($params);
            }

            // Performance monitoring - only when debug is enabled
            $start_memory = memory_get_usage(true);
            $start_time = microtime(true);
            $start_cpu = sys_getloadavg();

            $response_data = $this->run_crud($params);

            $end_cpu = sys_getloadavg();
            $cpu_usage = $end_cpu[0] - $start_cpu[0];
            $end_memory = memory_get_usage(true);
            $end_time = microtime(true);
            $memory_usage = ($end_memory - $start_memory) / (1024 * 1024);
            $time_taken = $end_time - $start_time;

            error_log('run_crud_with_monitoring() - CPU: ' . $cpu_usage . ', Memory: ' . $memory_usage . 'MB, Time: ' . $time_taken . 's');

            return $response_data;
        }

        public function update_columns_in_db($params)
        {
            $table_id = isset($params['table_id']) ? $params['table_id'] : 0;
            $table_name = $this->get_table_name($table_id);

            $columns_inserted = isset($params['columns_inserted']) ? $params['columns_inserted'] : [];
            $columns_updated = isset($params['columns_updated']) ? $params['columns_updated'] : [];
            $columns_deleted = isset($params['columns_deleted']) ? $params['columns_deleted'] : [];

            foreach ($columns_inserted as $column) {
                $column['name'] = 'column_' . $column['id'];
                $column['label'] = $column['name'];
                $column['table_name'] = $table_name;
                $this->myque->insert_column($column);
            }
            
            // $this->myque->update_column($columns_updated);
            // $this->myque->delete_column($columns_deleted);

        }

        public function duplicate_columns($params) {

            if(!isset($params['columns_duplicated']) || empty($params['columns_duplicated'])) {
                return;
            }

            // error_log('params[columns_duplicated]: ' . print_r($params['columns_duplicated'], true));
            $columns_duplicated = $params['columns_duplicated'];
            foreach ($columns_duplicated as $column) {
                $column['source_column'] = "column_" . $column['source_column_id'];
                $column['table_name'] = $this->get_table_name($params['table_id']);
                $column['target_column'] = "column_" . $column['id'];

                // error_log('column: ' . print_r($column, true));
                $this->myque->duplicate_column($column);
            }
        }
        public function run_crud($params)
        {
            
            $columns_deleted = (array) ($params['columns_deleted'] ?? []);
            $reset_column_ids = [];
            if (!empty($params['finish_schema_save']) && $columns_deleted) {
                $reset_column_ids = $this->myque->reset_retained_columns(
                    $params['table_id'], $params['meta_data'], $columns_deleted
                );
                if ($reset_column_ids === false) {
                    return new \WP_Error(
                        'SCHEMA_RESET_FAILED',
                        __('Could not reset the requested columns.', 'tablesome'),
                        ['status' => 500, 'table_id' => (int) $params['table_id']]
                    );
                }
            }
            $params['reset_column_ids'] = $reset_column_ids;

            $this->duplicate_columns($params);
            // return $this->run_crud_with_monitoring($params);

            # log number of inserted, updated and deleted records from $params
            $num_inserted = isset($params['records_inserted']) ? count($params['records_inserted']) : 0;
            $num_updated = isset($params['records_updated']) ? count($params['records_updated']) : 0;
            $num_deleted = isset($params['records_deleted']) ? count($params['records_deleted']) : 0;

            // Find added or deleted columns from $params
            // $columns_inserted = isset($params['columns_inserted']) ? $params['columns_inserted'] : [];

            $this->update_columns_in_db($params);

            // return $params;

            // error_log('params: ' . print_r($params, true));
            // error_log('num_inserted: ' . $num_inserted);
            // error_log('num_updated: ' . $num_updated);
            // error_log('num_deleted: ' . $num_deleted);


            // The REST handler already filters the updates of actors without backend authority (before any write).
            $skipped_records = isset($params['skipped_records']) && is_array($params['skipped_records']) ? $params['skipped_records'] : [];
            $unchanged_record_ids = $params['unchanged_record_ids'] ?? [];
            if (isset($params['records_updated']) && !empty($params['records_updated']) && empty($params['records_updated_filtered'])) {
                $db_records = $this->get_db_records_for_updates($params['table_id'], $params['records_updated']);
                if (\is_wp_error($db_records)) {
                    return $db_records;
                }
                $changed_records = $this->get_changed_records($params['table_id'], $params['records_updated'], $db_records, $params['meta_data'], false, !empty($params['partial_record_updates']));
                $unchanged_record_ids = $this->get_unchanged_record_ids($params['records_updated'], $changed_records);
                $updates = $this->records->filter_record_updates($params, $changed_records);
                $params['records_updated'] = $updates['records'];
                $skipped_records = array_merge($skipped_records, $updates['skipped']);
            }

            // $tablesome_db = new \Tablesome\Includes\Modules\TablesomeDB\TablesomeDB();

            $deleted_records_count = 0;
            if (isset($params['records_deleted']) && is_array($params['records_deleted']) && !empty($params['records_deleted'])) {
                $deleted_records_count = $this->records->delete_records($params, $params['records_deleted']);
                if (\is_wp_error($deleted_records_count)) {
                    return $this->storage_failure($deleted_records_count, $params);
                }
            }

            /** Insert all records  */
            $inserted_records_count = 0;
            $inserted_records = [];
            $stripped_cells = [];
            if (isset($params['records_inserted']) && !empty($params['records_inserted']) && is_array($params['records_inserted'])) {
                // Pass the request so the inserted cells follow the actor's editable columns.
                $insert_info = $this->records->insert_many($params['table_id'], $params['meta_data'], $params['records_inserted'], $params);
                if (\is_wp_error($insert_info)) {
                    return $this->storage_failure($insert_info, $params, [
                        'deleted_records_count' => $deleted_records_count,
                        'deleted_record_ids' => isset($params['records_deleted']) ? $params['records_deleted'] : [],
                    ]);
                }
                $inserted_records_count = isset($insert_info) && $insert_info['records_inserted_count'] ? $insert_info['records_inserted_count'] : 0;
                $inserted_records = isset($insert_info['inserted_records']) ? $insert_info['inserted_records'] : [];
                $stripped_cells = isset($insert_info['stripped_cells']) ? $insert_info['stripped_cells'] : [];
            }

            // TODO: Need implement updating bulk record
            /**  */
            $response_data = $this->records->update_records($params);
            if (\is_wp_error($response_data)) {
                return $this->storage_failure($response_data, $params, [
                    'deleted_records_count' => $deleted_records_count,
                    'deleted_record_ids' => isset($params['records_deleted']) ? $params['records_deleted'] : [],
                    'inserted_records_count' => $inserted_records_count, 'inserted_records' => $inserted_records,
                    'stripped_cells' => $stripped_cells,
                ]);
            }
            $response_data['inserted_records_count'] = $inserted_records_count + $response_data['inserted_records_count'];
            $response_data['deleted_records_count'] = $deleted_records_count;
            $response_data['deleted_record_ids'] = array_merge($params['records_deleted'] ?? [], $params['already_deleted_record_ids'] ?? []);
            $response_data['unchanged_record_ids'] = array_merge($unchanged_record_ids, $response_data['unchanged_record_ids'] ?? []);
            // Updates that were ignored: [{record_id, reason: not_found|not_editable|columns_not_editable}].
            $response_data['skipped_records'] = array_values($skipped_records);
            $response_data['skipped_records_count'] = count($response_data['skipped_records']);
            // Applied rows (updated or inserted) with dropped cells: [{record_id, column_ids}] sorted by record_id.
            $stripped_cells = $stripped_cells + (isset($response_data['stripped_cells']) ? $response_data['stripped_cells'] : []);
            $response_data['stripped_cells'] = $this->records->format_stripped_cells($stripped_cells);
            // Every inserted row, records_inserted then records_updated with record_id 0:
            // [{client_id, record_id, cells, is_editable, is_deletable}] (Records::describe_inserted_records()).
            $response_data['inserted_records'] = array_merge($inserted_records, isset($response_data['inserted_records']) ? $response_data['inserted_records'] : []);
            $response_data['inserted_records'] = $this->records->describe_inserted_records($params, $response_data['inserted_records']);

            if (!empty($params['finish_schema_save']) && !$this->myque->drop_unused_columns(
                $params['table_id'], $params['meta_data'], $columns_deleted
            )) {
                // The rows and metadata are already durable. Reuse the partial-save response
                // so the editor acknowledges saved rows before it retries the column deletion.
                $response_data['status'] = 500;
                $response_data['table_id'] = (int) $params['table_id'];
                if ($reset_column_ids) {
                    $response_data['reset_column_ids'] = $reset_column_ids;
                }
                $response_data['partial_save'] = true;
                $response_data['deleted_record_ids'] = $params['records_deleted'] ?? [];
                return new \WP_Error(
                    'SCHEMA_CLEANUP_FAILED',
                    __('The table and row changes were saved. Retry to finish removing columns.', 'tablesome'),
                    $response_data
                );
            }

            return $response_data;

        }

        /**
         * A save is not a transaction. Report only confirmed effects, stop on the first storage
         * failure, and return insert identities so a frontend retry cannot reinsert applied rows.
         */
        private function storage_failure($error, $params, $previous = [])
        {
            $data = (array) $error->get_error_data();
            foreach (['inserted_records_count', 'updated_records_count', 'deleted_records_count'] as $key) {
                $data[$key] = (isset($data[$key]) ? (int) $data[$key] : 0) + (isset($previous[$key]) ? (int) $previous[$key] : 0);
            }
            foreach (['inserted_records', 'updated_record_ids', 'deleted_record_ids'] as $key) {
                $data[$key] = array_merge(isset($previous[$key]) ? $previous[$key] : [], isset($data[$key]) ? $data[$key] : []);
            }
            $stripped = (isset($previous['stripped_cells']) ? $previous['stripped_cells'] : [])
                + (isset($data['stripped_cells']) ? $data['stripped_cells'] : []);
            $data['stripped_cells'] = $this->records->format_stripped_cells($stripped);
            $data['inserted_records'] = $this->records->describe_inserted_records($params, $data['inserted_records']);
            $data['status'] = isset($data['status']) ? (int) $data['status'] : 500;
            $data['table_id'] = (int) $params['table_id'];
            if (!empty($params['reset_column_ids'])) {
                $data['reset_column_ids'] = $params['reset_column_ids'];
            }
            $data['partial_save'] = ($data['inserted_records_count'] + $data['updated_records_count'] + $data['deleted_records_count']) > 0 || !empty($data['reset_column_ids']);
            $message = $error->get_error_message();
            if ($data['partial_save']) {
                $message .= ' ' . __('Some changes were saved. The remaining changes are still pending.', 'tablesome');
            }
            return new \WP_Error($error->get_error_code(), $message, $data);
        }

        public function get_db_records($table_id)
        {
            $table_name = $this->get_table_name($table_id);
            $query = "SELECT * FROM $table_name";
            return $this->wpdb->get_results($query, ARRAY_A);
        }

        /** Load only the stored rows needed to compare a submitted record batch. */
        public function get_db_records_for_updates($table_id, array $updates)
        {
            $record_ids = array_filter(array_unique(array_map('intval', array_column($updates, 'record_id'))), static function ($id) {
                return $id > 0;
            });
            if ($record_ids === []) {
                return [];
            }

            $table_name = $this->get_table_name($table_id);
            if ($table_name === '') {
                return new \WP_Error('INVALID_POST', __('Could not load these table records.', 'tablesome'), ['status' => 400]);
            }

            $records = [];
            foreach (array_chunk($record_ids, 500) as $ids) {
                $placeholders = implode(',', array_fill(0, count($ids), '%d'));
                $query = $this->wpdb->prepare("SELECT * FROM $table_name WHERE id IN ($placeholders)", $ids);
                $batch = $this->wpdb->get_results($query, ARRAY_A);
                if (!is_array($batch) || $this->wpdb->last_error !== '') {
                    return new \WP_Error('RECORDS_UNAVAILABLE', __('Could not load these table records.', 'tablesome'), ['status' => 500]);
                }
                array_push($records, ...$batch);
            }
            return $records;
        }

        public function get_unchanged_record_ids(array $submitted, array $changed)
        {
            $submitted_ids = array_filter(array_map('intval', array_column($submitted, 'record_id')));
            $changed_ids = array_map('intval', array_column($changed, 'record_id'));
            return array_values(array_unique(array_diff($submitted_ids, $changed_ids)));
        }

        public function has_record_changed($input_record, $db_record, $meta_data = [], $ignore_unranked = false) {
            return $this->records->has_record_changed($input_record, $db_record, $meta_data, $ignore_unranked);
        }

        /**
         * @param bool $ignore_unranked See Records::has_record_changed().
         * @return array The input records that are new, have no stored row, or differ from their stored row.
         */
        public function get_changed_records($table_id, $input_records, $db_records, $meta_data, $ignore_unranked = false, $partial_record_updates = false)
        {
            // ... existing code ...

            // Create a lookup array for db_records
            $db_records_lookup = [];
            foreach ($db_records as $db_record) {
                $db_records_lookup[$db_record['id']] = $db_record;
            }

            $changed_records = [];

            foreach ($input_records as $input_record) {
                $input_record_transformed = $this->table_catalog->helper->get_column_ided_record($table_id, $meta_data, $input_record);
                $record_id = isset($input_record['record_id']) ? $input_record['record_id'] : 0;
                if (!$partial_record_updates || isset($input_record['rank_order'])) {
                    $input_record_transformed['rank_order'] = $input_record['rank_order'] ?? '';
                }
                // $input_record = $input_record_transformed;

                // Check if the record exists in the lookup array
                if (isset($db_records_lookup[$record_id])) {
                    $db_record = $db_records_lookup[$record_id];
                    $has_record_changed = $this->has_record_changed($input_record_transformed, $db_record, $meta_data, $ignore_unranked);

                    if ($has_record_changed) {
                        $changed_records[] = $input_record;
                    }
                } else {
                    // If the record does not exist in db_records, consider it changed
                    $changed_records[] = $input_record;
                }
            }

            // error_log('changed_records: ' . print_r($changed_records, true));
            return $changed_records;
        }
       

        public function get_table_name($table_id, $prefix = 1)
        {
            // Reject non-integer ids so they can never reach a SQL identifier. Callers always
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

        public function get_table()
        {

        }

        // create or update table
        // public function save_table($params)
        // {
        //     $can_save_table = $this->can_save_table($params);

        //     if (!$can_save_table) {
        //         return;
        //     }

        //     // Create a WordPress post of tablesome's post_type (if not update)

        //     if ($params['mode'] == 'create') {
        //         $params = $this->create_cpt_post($params);
        //         $params = $this->create_db_table($params);
        //     }

        //     $this->save_table_settings($params);

        //     $this->records->save($params);

        //     return $this->send_response($params);
        // }

        // public function can_save_table($params)
        // {
        //     $can_save_table = false;

        //     // Early Return
        //     if ($params['mode'] == 'read-only') {
        //         return $can_save_table;
        //     }

        //     // User Permissions

        //     return $can_save_table;
        // }

        // public function delete_table()
        // {

        // }

    } // END CLASS

}

