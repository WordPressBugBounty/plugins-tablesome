<?php

namespace Tablesome\Includes\Modules\Datatable;

use Tablesome\Includes\Modules\TablesomeDB\TablesomeDB;

if (!class_exists('\Tablesome\Includes\Modules\Datatable\Records')) {
    class Records
    {
        public $myque;
        // public $tablesome_db;
        public $access_controller;
        public $table_catalog;
        public $record;
        // public $datatable;

        public function __construct()
        {
            // $this->datatable = $datatable;
            $this->myque = new \Tablesome\Includes\Modules\Myque\Myque();
            // $this->tablesome_db = new \Tablesome\Includes\Modules\TablesomeDB\TablesomeDB();
            $this->access_controller = new \Tablesome\Components\TablesomeDB\Access_Controller();
            $this->table_catalog = new \Tablesome\Includes\Modules\Myque\TableCatalog();
            $this->record = new \Tablesome\Includes\Modules\Datatable\Record();
        }

        public function get($args)
        {
            $default_args = array(
                'number' => 0,
                'orderby' => array('rank_order', 'id'),
                'order' => 'ASC',
                'limit' => TABLESOME_MAX_RECORDS_TO_READ,
            );

            $args = wp_parse_args($args, $default_args); // array or string args merge

            $records = $this->myque->get_rows($args);

            // $rows = $this->tablesome_db->get_formatted_rows($records, $args['table_meta'], $args['collection']);
            $rows = [];
            return $rows;
        }

        public function update_records($args, $response_data = [])
        {
            $args['table_name'] = $this->table_catalog->get_table_name($args['table_id'], 1);

            $user_can_update = $this->access_controller->can_update_table($args);
            $response_data = [];
            $response_data['updated_records_count'] = 0;
            $response_data['updated_record_ids'] = [];
            $response_data['unchanged_record_ids'] = [];
            $response_data['inserted_records_count'] = 0;
            // See Datatable::run_crud(): [record_id => column ids] and [['client_id', 'record_id']].
            $response_data['stripped_cells'] = [];
            $response_data['inserted_records'] = [];

            if ($user_can_update == false) {
                return $response_data;
            }

            // $records = [];
            // $modified_records = [];
            $has_column_bypass = $this->has_column_bypass($args);
            $active_editable_columns = $this->get_editable_columns($args['meta_data'], $has_column_bypass);
            $modified_records = isset($args['records_updated']) ? $args['records_updated'] : array();

            // error_log('$modified_records : ' . print_r($modified_records, true));
            $ignore_unranked = !$this->access_controller->has_backend_edit_access($args);
            foreach ($modified_records as $record) {
                $record_id = isset($record['record_id']) ? $record['record_id'] : 0;
                $user_record = $this->get_user_record($args, $record);
                $update_record = false;

                if ($this->is_new_record($record)) {
                    $sent_record = $user_record;
                    $user_record = $this->limit_inserted_cells($args, $user_record);
                    $inserted = $this->record->insert($user_record);
                    // Myque returns the inserted cells with the new record_id.
                    $inserted_id = is_array($inserted) && isset($inserted['record_id']) ? (int) $inserted['record_id'] : 0;
                    if ($inserted_id <= 0) {
                        return new \WP_Error('INSERT_FAILED', __('Unable to insert all requested records.', 'tablesome'), array_merge($response_data, ['status' => 500]));
                    }
                    $response_data['inserted_records_count']++;
                    if ($inserted_id > 0) {
                        $response_data['inserted_records'][] = ['client_id' => $this->get_client_id($record), 'record_id' => $inserted_id];
                        $stripped_ids = $this->get_stripped_insert_column_ids($sent_record, $user_record);
                        if (!empty($stripped_ids)) {
                            $response_data['stripped_cells'][$inserted_id] = $stripped_ids;
                        }
                    }
                    continue;
                }

                $db_record = $this->record->get_db_record($record_id, $args);
                if (!$db_record) {
                    continue;
                }

                $row_permissions = $this->get_row_action_permissions($db_record, $args['meta_data'], $args);

                $stripped_ids = [];
                if (!$has_column_bypass) {
                    $editable_record = $this->record->get_editable_cells($user_record, $active_editable_columns);
                    $stripped_ids = $this->get_stripped_update_column_ids($user_record, $editable_record, (array) $db_record, $args['meta_data']);
                    $user_record = $editable_record;
                    // Nothing left to change once the non-editable cells are stripped.
                    if (!$this->has_record_changed($user_record, (array) $db_record, $args['meta_data'], $ignore_unranked)) {
                        continue;
                    }
                }

                // error_log('$row_permissions : ' . print_r($row_permissions, true));
                // error_log('$user_record : ' . print_r($user_record, true));
                if ($row_permissions['is_editable']) {
                    $update_record = $this->record->update_single_record($args['table_name'], $record_id, $user_record, $db_record);
                    if ($update_record === false) {
                        return new \WP_Error('UPDATE_FAILED', __('Unable to update all requested records.', 'tablesome'), array_merge($response_data, ['status' => 500]));
                    }
                }

                // error_log('$record_id : ' . $record_id);
                // error_log('$row_permissions : ' . print_r($row_permissions, true));
                // error_log('$user_record : ' . print_r($user_record, true));
                // error_log('$db_record : ' . print_r($db_record, true));
                // error_log('$update_record : ' . $update_record);

                if ($update_record) {
                    $response_data['updated_record_ids'][] = (int) $record_id;
                    $response_data['updated_records_count'] = isset($response_data['updated_records_count']) ? ++$response_data['updated_records_count'] : 1;
                    if (!empty($stripped_ids)) {
                        $response_data['stripped_cells'][(int) $record_id] = $stripped_ids;
                    }
                } elseif ($update_record === 0) {
                    $response_data['unchanged_record_ids'][] = (int) $record_id;
                    if (!empty($stripped_ids)) {
                        $response_data['stripped_cells'][(int) $record_id] = $stripped_ids;
                    }
                }

            } // END foreach

            return $response_data;

        }

        /**
         * Column limits apply unless the actor has backend authority over the table or is a site admin.
         */
        public function has_column_bypass($args)
        {
            return $this->access_controller->has_backend_edit_access($args) || $this->access_controller->is_site_admin_with_user();
        }

        /**
         * Ids of the columns whose cells the actor may change.
         *
         * A configured-empty editable_columns means every column of the table (settings UI: "When
         * columns are left empty. All columns are thought to be modifiable."). Without the column
         * bypass, the email column is then removed under email_column_match. A non-empty list that
         * this removal empties (e.g. [email column]) means no column: it never falls back to all.
         *
         * @param bool $has_column_bypass From has_column_bypass(). Without it the email column is protected.
         */
        public function get_editable_columns($table_meta, $has_column_bypass = false)
        {
            $permissions = $this->access_controller->get_permissions($table_meta);
            if (!$has_column_bypass && empty($permissions['can_edit'])) {
                return []; // No general frontend edit access.
            }
            $configured_columns = isset($permissions['editable_columns']) ? array_values((array) $permissions['editable_columns']) : [];
            $editable_columns = empty($configured_columns) ? $this->get_table_column_ids($table_meta) : $configured_columns;

            // SECURITY: Protect email column from being edited when email_column_match is enabled
            // Only site admins and backend authority can still edit the email column
            $access_control = isset($table_meta['options']['access_control']) ? $table_meta['options']['access_control'] : [];
            $record_edit_access = isset($access_control['record_edit_access']) ? $access_control['record_edit_access'] : '';
            $email_column_id = isset($access_control['email_column_for_row_access']) ? $access_control['email_column_for_row_access'] : null;
            
            // If email_column_match mode is enabled and email column is set, remove it from editable columns (non-admins only)
            if ($record_edit_access === 'email_column_match' && $email_column_id !== null && $email_column_id !== '' && !$has_column_bypass) {
                // Remove email column from editable columns array
                $editable_columns = array_diff($editable_columns, [$email_column_id]);
                
                // Log security event
                error_log('Tablesome Security: Email column ' . $email_column_id . ' automatically excluded from editable columns (email_column_match mode)');
            }

            return array_values($editable_columns);
        }

        /** Ids of the table's columns (meta columns), the set a configured-empty editable_columns stands for. */
        public function get_table_column_ids($table_meta)
        {
            $columns = isset($table_meta['columns']) && is_array($table_meta['columns']) ? $table_meta['columns'] : [];
            $ids = [];
            foreach ($columns as $column) {
                if (is_array($column) && isset($column['id']) && is_scalar($column['id'])) {
                    $ids[] = $column['id'];
                }
            }
            return $ids;
        }

        /**
         * Limit the cells of a row that the actor inserts (records_inserted, or records_updated with record_id 0).
         *
         * Without the column bypass, cells of columns the actor may not edit (get_editable_columns(),
         * the same set as for updates) are stored empty, column_N_meta included. Under
         * email_column_match the email column gets the authenticated user's email, whatever was sent,
         * so the new row matches its creator.
         *
         * @param array $args  The records request (meta_data, mode, origin_location, table_id).
         * @param array $cells A row in DB form (column_N, column_N_meta and other fields).
         */
        public function limit_inserted_cells($args, $cells)
        {
            if ($this->has_column_bypass($args)) {
                return $cells;
            }
            $table_meta = isset($args['meta_data']) ? $args['meta_data'] : [];
            $editable_columns = $this->get_editable_columns($table_meta, false);
            foreach ($cells as $key => $value) {
                if (preg_match('/^column_(\d+)(_meta)?$/', $key, $matches) && !in_array($matches[1], $editable_columns)) {
                    $cells[$key] = '';
                }
            }

            $email_column_id = $this->get_protected_email_column_id($table_meta);
            if ($email_column_id !== null) {
                $current_user = wp_get_current_user();
                $cells['column_' . $email_column_id] = ($current_user && $current_user->ID) ? $current_user->user_email : '';
            }
            return $cells;
        }

        /**
         * The id of the email column that email_column_match protects for actors without the column
         * bypass, or null if the mode is off or the configured column is not a column of the table.
         */
        public function get_protected_email_column_id($table_meta)
        {
            $access_control = isset($table_meta['options']['access_control']) ? $table_meta['options']['access_control'] : [];
            $record_edit_access = isset($access_control['record_edit_access']) ? $access_control['record_edit_access'] : '';
            $email_column_id = isset($access_control['email_column_for_row_access']) ? $access_control['email_column_for_row_access'] : null;
            if ($record_edit_access !== 'email_column_match' || !is_scalar($email_column_id) || !preg_match('/^\d+$/', (string) $email_column_id)) {
                return null;
            }
            return in_array($email_column_id, $this->get_table_column_ids($table_meta)) ? (int) $email_column_id : null;
        }

        /**
         * Ids of the columns whose changed cells were dropped from an applied update.
         *
         * @param array $user_record     The sent row in DB form (get_user_record()).
         * @param array $editable_record The same row with only the editable cells (Record::get_editable_cells()).
         * @param array $db_record       The stored row.
         * @return int[] Ascending, unique.
         */
        public function get_stripped_update_column_ids($user_record, $editable_record, $db_record, $meta_data)
        {
            $column_ids = [];
            foreach (array_diff_key($user_record, $editable_record) as $key => $value) {
                if (preg_match('/^column_(\d+)(_meta)?$/', $key, $matches) && $this->has_record_changed([$key => $value], $db_record, $meta_data)) {
                    $column_ids[] = (int) $matches[1];
                }
            }
            return $this->normalize_column_ids($column_ids);
        }

        /**
         * Ids of the columns whose sent cells limit_inserted_cells() did not store as sent: non-empty
         * cells of non-editable columns, and the email column forced on email-match inserts if the
         * sent value differed. A sent meta and a stored meta that both hold no value are the same.
         *
         * @param array $sent_cells   The sent row in DB form.
         * @param array $stored_cells The row after limit_inserted_cells().
         * @return int[] Ascending, unique.
         */
        public function get_stripped_insert_column_ids($sent_cells, $stored_cells)
        {
            $column_ids = [];
            foreach ($sent_cells as $key => $value) {
                if (!preg_match('/^column_(\d+)(_meta)?$/', $key, $matches)) {
                    continue;
                }
                $stored = array_key_exists($key, $stored_cells) ? $stored_cells[$key] : '';
                if (!empty($matches[2]) && $this->is_empty_cell_meta($value) && $this->is_empty_cell_meta($stored)) {
                    continue;
                }
                if ($this->get_cell_string($value) !== $this->get_cell_string($stored)) {
                    $column_ids[] = (int) $matches[1];
                }
            }
            return $this->normalize_column_ids($column_ids);
        }

        /** The sent stateRecordID (the row id in the page) as a positive int, or null. */
        public function get_client_id($record)
        {
            $client_id = is_array($record) && isset($record['stateRecordID']) ? $record['stateRecordID'] : null;
            if (!is_int($client_id) && !(is_string($client_id) && ctype_digit($client_id))) {
                return null;
            }
            $client_id = filter_var($client_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            return $client_id === false ? null : $client_id;
        }

        /**
         * inserted_records of a save response: each [client_id, record_id] entry plus what a table load
         * would give the current user for the new row, so the page can replace its row without a reload:
         *  - cells: the stored row as TablesomeDB::get_rows() formats it (record_id, rank_order, content,
         *    created_at, updated_at), without the row-action flags; null if the row is gone;
         *  - is_editable, is_deletable: get_row_action_permissions() for the stored row, as for updates.
         * Bulk imports keep the identifiers only, since the import screen opens the editor on success.
         *
         * @param array $args             The records request (table_id, meta_data, mode, origin_location).
         * @param array $inserted_records [['client_id' => int|null, 'record_id' => int]]
         */
        public function describe_inserted_records($args, $inserted_records)
        {
            if (empty($inserted_records)) {
                return [];
            }
            // The import screen opens the editor after saving. It does not render inserted cells.
            if (($args['origin_location'] ?? '') === 'import' && $this->access_controller->has_backend_edit_access($args)) {
                return $inserted_records;
            }
            $table_meta = isset($args['meta_data']) ? $args['meta_data'] : [];
            $row_args = ['table_name' => $this->table_catalog->get_table_name($args['table_id'], 1)];
            $tablesome_db = new \Tablesome\Includes\Modules\TablesomeDB\TablesomeDB();
            $described = [];
            foreach ($inserted_records as $entry) {
                $entry['cells'] = null;
                $entry['is_editable'] = false;
                $entry['is_deletable'] = false;
                $db_record = $this->myque->get_row($entry['record_id'], $row_args);
                if ($db_record) {
                    $loaded_rows = $tablesome_db->get_formatted_rows([$db_record], $table_meta, []);
                    $loaded_row = $loaded_rows[0];
                    unset($loaded_row['is_editable'], $loaded_row['is_deletable']);
                    $entry['cells'] = $loaded_row;
                    $inserted_permissions = $this->get_row_action_permissions($db_record, $table_meta, $args);
                    $entry['is_editable'] = (bool) $inserted_permissions['is_editable'];
                    $entry['is_deletable'] = (bool) $inserted_permissions['is_deletable'];
                }
                $described[] = $entry;
            }
            return $described;
        }

        /**
         * stripped_cells of a save response: [['record_id' => int, 'column_ids' => int[]]] sorted by record_id.
         *
         * @param array $stripped [record_id => column ids]
         */
        public function format_stripped_cells($stripped)
        {
            ksort($stripped, SORT_NUMERIC);
            $formatted = [];
            foreach ($stripped as $record_id => $column_ids) {
                $formatted[] = ['record_id' => (int) $record_id, 'column_ids' => $this->normalize_column_ids($column_ids)];
            }
            return $formatted;
        }

        private function normalize_column_ids($column_ids)
        {
            $column_ids = array_unique(array_map('intval', (array) $column_ids));
            sort($column_ids, SORT_NUMERIC);
            return array_values($column_ids);
        }

        private function get_cell_string($value)
        {
            return (is_scalar($value) || $value === null) ? (string) $value : (string) wp_json_encode($value);
        }

        /** Does a column_N_meta hold no value (empty, or JSON whose fields other than "type" are all empty)? */
        private function is_empty_cell_meta($meta)
        {
            if ($meta === null || $meta === '') {
                return true;
            }
            $decoded = is_string($meta) ? $this->decode_cell_meta($meta) : null;
            if (!is_array($decoded)) {
                return false;
            }
            unset($decoded['type']);
            foreach ($decoded as $field) {
                if ($field !== '' && $field !== null) {
                    return false;
                }
            }
            return true;
        }

        /**
         * @param array|null $request_args The records request for inserts made by a user through the
         *                                 records routes: its cells are limited by limit_inserted_cells().
         *                                 Null (imports, onboarding, migrations) inserts the cells as given.
         */
        public function insert_many($table_id, $meta_data, $records, $request_args = null)
        {
            $props = [
                'columns' => isset($meta_data['columns']) ? $meta_data['columns'] : [],
                'rows_count' => 0,
                'rows' => array(),
                'meta_data' => $meta_data,
                'records_inserted_count' => 0,
            ];
            if (is_array($request_args)) {
                return $this->insert_request_records($table_id, $props, $records, $request_args);
            }
            $current_batch_no = 1;
            $record_counter = 0;
            foreach ($records as $index => $record) {

                $props["rows"][] = $record;

                $end_row_index = ($current_batch_no * TABLESOME_BATCH_SIZE) - 1;
                if ($index == $end_row_index) {
                    $current_batch_no++;

                    $params = $this->get_inserts_record_values($table_id, $props);
                    $result = $this->table_catalog->insert_many($table_id, $params);
                    if ($result) {
                        $records_inserted_count = intval($props['records_inserted_count']) + intval($result);
                        $props['records_inserted_count'] = $records_inserted_count;
                    }
                    unset($props['rows']);

                }

                $record_counter++;

                if ($record_counter == TABLESOME_MAX_RECORDS_TO_READ) {
                    break;
                }
            }

            if (isset($props["rows"]) && !empty($props["rows"]) && $record_counter <= $end_row_index) {
                $params = $this->get_inserts_record_values($table_id, $props);
                $result = $this->table_catalog->insert_many($table_id, $params);

                if ($result) {
                    $records_inserted_count = intval($props['records_inserted_count']) + intval($result);
                    $props['records_inserted_count'] = $records_inserted_count;
                }
                unset($props['rows']);
            }

            $props["rows_count"] = $record_counter;

            return $props;
        }

        /**
         * insert_many() for the rows a user inserts through the records routes: one INSERT per row,
         * so that each new record id is known, with the same columns for every row (as in one
         * multi-row INSERT) and the cells limited by limit_inserted_cells().
         *
         * @param array $request_args The records request; limit_inserted_cells() uses it for every row.
         * @return array $props plus 'inserted_records' ([['client_id' => int|null, 'record_id' => int]], request
         *               order) and 'stripped_cells' ([record_id => column ids] of the rows with dropped cells).
         */
        private function insert_request_records($table_id, $props, $records, $request_args)
        {
            $records = array_slice(array_values((array) $records), 0, TABLESOME_MAX_RECORDS_TO_READ);
            $props['inserted_records'] = [];
            $props['stripped_cells'] = [];
            $props['rows_count'] = count($records);
            if (empty($records)) {
                return $props;
            }

            // The sent cells in DB form; limit_inserted_cells() is applied per row below.
            $sent_rows = $this->get_inserts_record_values($table_id, array_merge($props, ['rows' => $records]));
            $fields = [];
            foreach ($sent_rows as $sent_row) {
                $fields += array_fill_keys(array_keys($sent_row), '');
            }

            foreach ($sent_rows as $index => $sent_row) {
                $row = $this->limit_inserted_cells($request_args, $sent_row);
                if (!$this->table_catalog->insert_many($table_id, [array_merge($fields, $row)])) {
                    return new \WP_Error('INSERT_FAILED', __('Unable to insert all requested records.', 'tablesome'), [
                        'status' => 500, 'inserted_records_count' => $props['records_inserted_count'],
                        'inserted_records' => $props['inserted_records'], 'stripped_cells' => $props['stripped_cells'],
                    ]);
                }
                $record_id = (int) $this->table_catalog->wpdb->insert_id;
                $props['records_inserted_count']++;
                $props['inserted_records'][] = ['client_id' => $this->get_client_id($records[$index]), 'record_id' => $record_id];
                $stripped_ids = $this->get_stripped_insert_column_ids($sent_row, $row);
                if (!empty($stripped_ids)) {
                    $props['stripped_cells'][$record_id] = $stripped_ids;
                }
            }
            unset($props['rows']);
            return $props;
        }

        public function is_new_record($record)
        {
            return !isset($record['record_id']) || intval($record['record_id']) === 0;
        }

        public function has_new_records($args)
        {
            if (!empty($args['records_inserted'])) {
                return true;
            }
            $records_updated = isset($args['records_updated']) && is_array($args['records_updated']) ? $args['records_updated'] : [];
            foreach ($records_updated as $record) {
                if ($this->is_new_record($record)) {
                    return true;
                }
            }
            return false;
        }

        /**
         * Authorize a delete batch before any row is deleted. Ids without a row are skipped.
         *
         * @return array|\WP_Error Existing record ids, or a 403 error if any of them may not be deleted.
         */
        public function get_deletable_record_ids($args, $record_ids)
        {
            $args['table_name'] = $this->table_catalog->get_table_name($args['table_id'], 1);
            $table_meta_data = isset($args['meta_data']) ? $args['meta_data'] : [];

            $deletable_ids = [];
            foreach (array_filter(wp_parse_id_list($record_ids)) as $record_id) {
                if (!$this->record->get_db_record($record_id, $args)) {
                    continue;
                }
                if (!$this->record->can_user_delete_record($record_id, $args, $table_meta_data)) {
                    return new \WP_Error('UNAUTHORIZED', __('You do not have permission to delete these records.', 'tablesome'), ['status' => 403]);
                }
                $deletable_ids[] = $record_id;
            }
            return $deletable_ids;
        }

        /** A records_updated entry in DB form (column_N, column_N_meta), with post_id and rank_order. */
        public function get_user_record($args, $record)
        {
            $user_record = $this->table_catalog->helper->get_column_ided_record($args['table_id'], $args['meta_data'], $record);
            $user_record['post_id'] = $args['table_id'];
            if (empty($args['partial_record_updates']) || isset($record['rank_order'])) {
                $user_record['rank_order'] = $record['rank_order'] ?? '';
            }
            return $user_record;
        }

        /**
         * Split updates of changed rows into the ones to apply and the ones to skip. Nothing is written.
         *
         * A skipped update is ignored (the row stays as it is) and reported:
         *  - not_found: no row has this id;
         *  - not_editable: the row policy does not let the actor edit the row;
         *  - columns_not_editable: the row is editable, but every changed cell is in a column the actor may not edit.
         * New records (record_id 0) are kept for update_records() to insert.
         *
         * @param array $records Changed records, or submitted window records with validated columns.
         * @param array|null $stored_rows Already loaded rows for a window batch whose columns were validated.
         * @return array ['records' => records to apply, 'skipped' => [['record_id' => int, 'reason' => string]],
         *               'denied' => true if a changed existing row was sent by an actor who cannot update the table at all]
         */
        public function filter_record_updates($args, $records, ?array $stored_rows = null)
        {
            $args['table_name'] = $this->table_catalog->get_table_name($args['table_id'], 1);
            $table_meta_data = isset($args['meta_data']) ? $args['meta_data'] : [];
            $can_update = $this->access_controller->can_update_table($args);
            $has_column_bypass = $this->has_column_bypass($args);
            $editable_columns = $this->get_editable_columns($table_meta_data, $has_column_bypass);
            $ignore_unranked = !$this->access_controller->has_backend_edit_access($args);
            $stored_by_id = $stored_rows === null ? null : array_column($stored_rows, null, 'id');

            $result = ['records' => [], 'skipped' => [], 'denied' => false];
            foreach ($records as $record) {
                if ($this->is_new_record($record)) {
                    $result['records'][] = $record;
                    continue;
                }
                $record_id = (int) $record['record_id'];
                $db_record = $stored_by_id === null
                    ? $this->record->get_db_record($record_id, $args)
                    : (isset($stored_by_id[$record_id]) ? (object) $stored_by_id[$record_id] : null);
                if (!$db_record) {
                    $result['skipped'][] = ['record_id' => $record_id, 'reason' => 'not_found'];
                    continue;
                }
                if (!$can_update) {
                    $result['denied'] = true;
                    continue;
                }
                $row_permissions = $this->get_row_action_permissions($db_record, $table_meta_data, $args);
                if (!$row_permissions['is_editable']) {
                    $result['skipped'][] = ['record_id' => $record_id, 'reason' => 'not_editable'];
                    continue;
                }
                if (!$has_column_bypass && $stored_by_id === null) {
                    $user_record = $this->record->get_editable_cells($this->get_user_record($args, $record), $editable_columns);
                    if (!$this->has_record_changed($user_record, (array) $db_record, $table_meta_data, $ignore_unranked)) {
                        $result['skipped'][] = ['record_id' => $record_id, 'reason' => 'columns_not_editable'];
                        continue;
                    }
                }
                $result['records'][] = $record;
            }
            return $result;
        }

        /**
         * Does a record in DB form (from get_user_record()) differ from the stored row?
         *
         * Only column_N, column_N_meta and rank_order count. A sent cell is unchanged if it equals the
         * stored bytes or the projection of the stored value: the DB form of the cell the table page
         * renders from it (see get_cell_projection()). So a row that the page loads and sends back
         * untouched is not a change, and every other value is (5.5 -> 5.50, & -> &amp;).
         *
         * @param bool $ignore_unranked True: a stored empty rank_order matches any sent rank (the client
         *                              generates a rank for unranked rows when it loads the table).
         */
        public function has_record_changed($input_record, $db_record, $meta_data = [], $ignore_unranked = false)
        {
            $db_record = (array) $db_record;
            $formats = [];
            $columns = isset($meta_data['columns']) && is_array($meta_data['columns']) ? $meta_data['columns'] : [];
            foreach ($columns as $column) {
                if (isset($column['id'])) {
                    $formats[(string) $column['id']] = isset($column['format']) ? $column['format'] : 'text';
                }
            }

            foreach ($input_record as $key => $value) {
                $stored = array_key_exists($key, $db_record) ? $db_record[$key] : null;
                if ($key === 'rank_order') {
                    $stored = (string) $stored;
                    if (($ignore_unranked && $stored === '') || !is_scalar($value) || (string) $value === $stored) {
                        continue;
                    }
                    return true;
                }
                if (!preg_match('/^column_(\d+)(_meta)?$/', $key, $matches)) {
                    continue;
                }
                $format = isset($formats[$matches[1]]) ? $formats[$matches[1]] : 'text';
                $column_key = 'column_' . $matches[1];
                $stored_value = isset($db_record[$column_key]) ? $db_record[$column_key] : '';
                $stored_meta = isset($db_record[$column_key . '_meta']) ? $db_record[$column_key . '_meta'] : '';
                if (!empty($matches[2])) {
                    $same = $this->is_same_cell_meta($format, $value, $stored_meta, $stored_value);
                } else {
                    $same = $this->is_same_cell_value($format, $value, $stored_value, $stored_meta);
                }
                if (!$same) {
                    return true;
                }
            }

            return false;
        }

        /** Is a sent column_N value the stored value, or what the page shows from it? */
        private function is_same_cell_value($format, $value, $stored_value, $stored_meta)
        {
            if (!is_scalar($value) && $value !== null) {
                return false;
            }
            $value = (string) $value;
            if ($value === (string) $stored_value) {
                return true;
            }
            if (TablesomeDB::uses_literal_cell_value($format)) {
                return false;
            }
            $projection = $this->get_cell_projection($format, $stored_value, $stored_meta);
            return $value === $projection['column'];
        }

        /**
         * Is a sent column_N_meta (url, button, file) the stored meta, or what the page shows from it?
         * File meta: the page fills file_type and link from the attachment, so it is compared as the
         * fields the page reads from it.
         */
        private function is_same_cell_meta($format, $value, $stored_meta, $stored_value)
        {
            if (!is_scalar($value) && $value !== null) {
                return false;
            }
            $value = (string) $value;
            $stored_meta = (string) $stored_meta;
            if ($value === $stored_meta) {
                return true;
            }
            if ($format === 'url' || $format === 'button') {
                $projection = $this->get_cell_projection($format, $stored_value, $stored_meta);
                return $value === $projection['meta'];
            }
            if ($format !== 'file') {
                return false;
            }
            // An empty file cell as the client sends it, for a cell that was never set.
            if ($stored_meta === '' && $value === '{"file_url":"","type":"text","file_type":"","link":""}') {
                return true;
            }
            $sent_meta = $this->decode_cell_meta($value);
            $stored_decoded = $this->decode_cell_meta($stored_meta);
            if ($sent_meta === null || $stored_decoded === null) {
                return false;
            }
            return $sent_meta == $stored_decoded || $this->get_file_meta_view($sent_meta) === $this->get_file_meta_view($stored_decoded);
        }

        /**
         * The projection of a stored cell: the cell the table page renders from it
         * (TablesomeDB::get_formatted_row() and the value changes of the cell types: Text, Textarea,
         * Date), after the page's JSON round trip, in the DB form the write path builds from it
         * (Helper::get_column_ided_record()).
         *
         * @return array ['column' => string, 'meta' => string|null (url/button only)]
         */
        private function get_cell_projection($format, $stored_value, $stored_meta)
        {
            $link_value = in_array($format, ['url', 'button'], true);
            $content = $stored_value === null ? '' : (string) $stored_value;
            if (!$link_value) {
                $content = tablesome_wp_kses($content);
            }
            $cell = ['type' => $format, 'html' => $content, 'value' => $content];

            $meta = in_array($format, ['url', 'button', 'file'], true) && !empty($stored_meta) ? $this->decode_cell_meta((string) $stored_meta) : null;
            if (!empty($meta)) {
                $cell = array_merge($cell, TablesomeDB::sanitize_cell_meta_for_display($meta, $format));
            }

            // Cell types (components/cell-types) that change the value; the stored meta may set the type.
            $utils = new \Tablesome\Includes\Utils();
            if ($cell['type'] == 'text') {
                $cell['value'] = ($utils->isNotEmptyExceptZero($cell['value']) && is_string($cell['value'])) ? html_entity_decode($cell['value']) : '';
                $cell['html'] = $cell['value'];
            } elseif ($cell['type'] == 'textarea') {
                $cell['value'] = html_entity_decode($cell['value']);
            } elseif ($cell['type'] == 'date' && is_string($cell['value']) && trim($cell['value']) !== '' && strlen($cell['value']) >= 9 && is_numeric($cell['value'])) {
                // A number in the page JSON; JSON.parse() makes a whole float an integer.
                $number = (float) $cell['value'];
                $cell['value'] = (floor($number) === $number && abs($number) < 9007199254740992) ? (string) (int) $number : (string) $number;
            }

            // Helper::get_column_ided_record().
            $value = isset($cell['value']) ? $cell['value'] : '';
            $html = isset($cell['html']) ? $cell['html'] : $value;
            if ($format === 'text' || $format === 'textarea') {
                $value = is_scalar($value) ? (string) $value : '';
            }
            $value = $utils->isNotEmptyExceptZero($value) ? $value : '';
            $html = $utils->isNotEmptyExceptZero($html) ? $html : '';
            $column = $format === 'textarea' ? $html : $value;

            $projection = ['column' => is_scalar($column) ? (string) $column : '', 'meta' => null];
            if ($link_value) {
                $projection['meta'] = wp_json_encode([
                    'linkText' => isset($cell['linkText']) ? $cell['linkText'] : '',
                    'value' => isset($cell['value']) ? $cell['value'] : '',
                ], JSON_UNESCAPED_UNICODE);
            }
            return $projection;
        }

        /** @return array|null The decoded meta ([] for an empty cell), or null if it is not JSON. */
        private function decode_cell_meta($meta)
        {
            if ($meta === '') {
                return [];
            }
            $decoded = json_decode($meta, true);
            if (!is_array($decoded)) {
                // Legacy rows were stored with escaped quotes (see TablesomeDB::get_formatted_row()).
                $decoded = json_decode(stripslashes($meta), true);
            }
            return is_array($decoded) ? $decoded : null;
        }

        private function get_file_meta_view(array $meta)
        {
            $view = [];
            // A meta without "type" leaves the cell type "file" on the page.
            $defaults = ['file_url' => '', 'type' => 'file', 'file_type' => '', 'link' => ''];
            foreach ($defaults as $key => $default) {
                $view[$key] = isset($meta[$key]) && is_scalar($meta[$key]) ? (string) $meta[$key] : $default;
            }
            $view['file_url'] = $this->normalize_link($view['file_url']);
            $view['link'] = $this->normalize_link($view['link']);
            return $view;
        }

        private function normalize_link($value)
        {
            if ($value === '') {
                return '';
            }
            return html_entity_decode(esc_url(html_entity_decode($value, ENT_QUOTES | ENT_HTML401, 'UTF-8')), ENT_QUOTES | ENT_HTML401, 'UTF-8');
        }

        public function delete_records($args, $record_ids)
        {
            if (empty($record_ids)) {return 0;}

            $record_ids = $this->get_deletable_record_ids($args, $record_ids);
            if (\is_wp_error($record_ids)) {
                return $record_ids;
            }
            $table_id = (int) ($args['table_id'] ?? 0);
            $table_name = $this->table_catalog->get_table_name($table_id, 1);
            $test_record_id = (int) get_post_meta($table_id, \Tablesome\Includes\Modules\Onboarding_Forms_Service::TEST_RECORD_META_KEY, true);
            $deleted_count = 0;
            foreach ($record_ids as $record_id) {
                if (empty($table_name) || !$this->myque->delete_record($table_name, $record_id)) {
                    return new \WP_Error('DELETE_FAILED', __('Unable to delete the requested records.', 'tablesome'), [
                        'status' => 500, 'deleted_records_count' => $deleted_count,
                        'deleted_record_ids' => array_slice($record_ids, 0, $deleted_count),
                    ]);
                }
                if ($record_id === $test_record_id) {
                    \Tablesome\Includes\Modules\Onboarding_Forms_Service::clear_test_entry_metadata($table_id, $record_id);
                }
                $deleted_count++;
            }
            return $deleted_count;
        }

        public function get_inserts_record_values($table_id, $props)
        {
            $timestamp = current_time('timestamp');
            $datetime = date('Y-m-d H:i:s', $timestamp);
            $author_id = get_current_user_id();

            $params = array();

            $defaults = array(
                'post_id' => $table_id,
                'author_id' => $author_id,
                'updated_by' => $author_id,
                'created_at' => $datetime,
                'updated_at' => $datetime,
            );

            foreach ($props['rows'] as $index => $row) {
                $defaults['rank_order'] = isset($row['rank_order']) ? $row['rank_order'] : '';
                $column_values_args = $this->table_catalog->helper->get_column_ided_record($table_id, $props['meta_data'], $row);
                $params[] = array_merge($defaults, $column_values_args);
            }

            return $params;
        }

        // public function save($params)
        // {
        //     //  $user_permissions = $this->tablesome_db->get_user_permissions();

        //     if (isset($params['records_deleted']) && is_array($params['records_deleted']) && !empty($params['records_deleted'])) {
        //         $this->delete_records($params, $params['records_deleted']);
        //     }

        //     if (isset($params['records_inserted']) && !empty($params['records_inserted']) && is_array($params['records_inserted'])) {
        //         $insert_info = $this->insert_many($params['table_id'], $params['meta_data'], $params['records_inserted']);
        //         $inserted_records_count = isset($insert_info) && $insert_info['records_inserted_count'] ? $insert_info['records_inserted_count'] : 0;
        //     }

        //     // $response_data = $datatable->records->update_records($params);
        //     $response_data['inserted_records_count'] = $inserted_records_count;

        //     return $response_data;
        // }

        // public function delete_records($args, $record_ids)
        // {
        //     $args['table_name'] = $this->table_catalog->get_table_name($args['table_id'], 1);
        //     $query = isset($args['query']) ? $args['query'] : null;
        //     $table_meta_data = isset($args['meta_data']) ? $args['meta_data'] : [];

        //     /** Returen if the record_ids array is empty */
        //     if (empty($record_ids)) {return;}

        //     foreach ($record_ids as $record_id) {
        //         $can_delete = $this->can_user_delete_record($record_id, $args, $table_meta_data);

        //         error_log('$can_delete : ' . $can_delete);
        //         if ($can_delete) {
        //             $query->delete_item($record_id);
        //         }
        //     }
        //     return true;
        // }

        public function get_row_action_permissions($record, $table_meta, $args = [])
        {
            $permissions = $this->access_controller->get_permissions($table_meta);

            $is_administrator = $this->access_controller->is_site_admin();

            $is_rest_backend = (defined('REST_REQUEST') && REST_REQUEST);

            $is_admin = $this->access_controller->is_site_admin() || $this->access_controller->has_backend_edit_access($args);
            $can_edit = false;
            $record_edit_access = '';

            if (!$is_admin) {
                // Don't need to get permissions data if user accessing the table in admin area
                $permissions = $this->access_controller->get_permissions($table_meta);
                $can_edit = isset($permissions['can_edit']) ? $permissions['can_edit'] : false;
                $record_edit_access = isset($permissions['record_edit_access']) ? $permissions['record_edit_access'] : '';
            }

            $row_permissions = [
                'is_editable' => false,
                'is_deletable' => false,
            ];

            // error_log('is_admin: ' . $is_admin);
            // error_log('is_admin(): ' . is_admin());
            // error_log('is_rest_backend: ' . $is_rest_backend);
            // error_log('$can_edit: ' . $can_edit);
            // error_log('record_edit_access: ' . $record_edit_access);

            if ($is_admin || ($is_administrator && $can_edit)) {
                // error_log('get_row_action_permissions - admin? $row_permissions: ' . print_r($row_permissions, true));
                $row_permissions['is_editable'] = true;
                $row_permissions['is_deletable'] = true;
                return $row_permissions;
            }

            // NOT ADMIN area or ADMINISTRATOR user

            if (!$can_edit) {
                $row_permissions['is_editable'] = false;
                $row_permissions['is_deletable'] = false;
                return $row_permissions;
            }

            // Cache user data to avoid repeated wp_get_current_user() calls
            $current_user = wp_get_current_user();
            $current_user_id = $current_user ? $current_user->ID : 0;

            $row_permissions['is_deletable'] = $this->access_controller->can_delete_record($record, $table_meta, $permissions, $current_user, $current_user_id);

            if (!empty($record_edit_access)) {
                $row_permissions['is_editable'] = $this->access_controller->can_edit_record($record, $table_meta, $record_edit_access, $current_user, $current_user_id);
            }

            return $row_permissions;
        }

    } // END CLASS

}
