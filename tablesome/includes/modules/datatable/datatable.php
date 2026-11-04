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
        public $table_crud_wp;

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

            $this->table_crud_wp = new \Tablesome\Includes\Lib\Table_Crud_WP\Table_Crud_WP();
        }

        public function reset_entire_table_data($params)
        {

            // error_log('reset_entire_table_data() :');
            // error_log('params:' . print_r($params, true));
            $columns = isset($params['columns']) ? $params['columns'] : [];
            $table_id = isset($params['table_id']) ? $params['table_id'] : 0;

            // error_log('reset_entire_table_data columns:' . print_r($columns, true));

            $table_name = $this->wp_prefix . 'tablesome_table_' . $table_id;
            // error_log('table_name:' . print_r($table_name, true));
            // 0. Delete the table in DB
            $this->myque->delete_table($table_id);

            // 1. Create table again in DB
            $create_table = $this->myque->create_table($table_name, $columns);

            if (!$create_table) {
                error_log('reset_entire_table_data() : create_table failed');
                error_log('last_error: ' . print_r($this->wpdb->last_error, true));
                // error_log('$create_table: ' . print_r($create_table, true));
            }

            // 2. Update post_meta

            // Reset 'last_column_id' to 0
            tablesome_update_last_column_id($table_id, -1);

            $meta_data = get_tablesome_data($table_id);
            $meta_data['columns'] = $columns;
            // $meta_data['last_column_id'] = 0;

            set_tablesome_data($table_id, $meta_data);

            // 3. Insert records
            $recordsData = $params['recordsData'];
            $recordsData['table_id'] = $table_id;
            $recordsData['meta_data'] = $meta_data;

            $this->run_crud($recordsData);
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
            if (isset($params['records_updated']) && !empty($params['records_updated']) && empty($params['records_updated_filtered'])) {
                $db_records = $this->get_db_records($params['table_id']);
                $changed_records = $this->get_changed_records($params['table_id'], $params['records_updated'], $db_records, $params['meta_data']);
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
            $data['partial_save'] = ($data['inserted_records_count'] + $data['updated_records_count'] + $data['deleted_records_count']) > 0;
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

        public function has_record_changed($input_record, $db_record, $meta_data = [], $ignore_unranked = false) {
            return $this->records->has_record_changed($input_record, $db_record, $meta_data, $ignore_unranked);
        }

        /**
         * @param bool $ignore_unranked See Records::has_record_changed().
         * @return array The input records that are new, have no stored row, or differ from their stored row.
         */
        public function get_changed_records($table_id, $input_records, $db_records, $meta_data, $ignore_unranked = false)
        {
            // ... existing code ...

            // Create a lookup array for db_records
            $db_records_lookup = [];
            foreach ($db_records as $db_record) {
                $db_records_lookup[$db_record['id']] = $db_record;
            }

            $changed_records = [];

            foreach ($input_records as $input_record) {
                $input_record_transformed = $this->table_crud_wp->helper->get_column_ided_record($table_id, $meta_data, $input_record);
                $record_id = isset($input_record['record_id']) ? $input_record['record_id'] : 0;
                $input_record_transformed['rank_order'] = isset($input_record['rank_order']) ? $input_record['rank_order'] : '';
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

