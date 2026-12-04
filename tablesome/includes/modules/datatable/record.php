<?php

namespace Tablesome\Includes\Modules\Datatable;

use Tablesome\Includes\Domain\Write_Outcome;

if (!class_exists('\Tablesome\Includes\Modules\Datatable\Record')) {
    class Record
    {
        public $id;
        public $cells;
        public $must_have_cells;
        public $access_controller;
        public $wpdb;
        public $myque;
        public $table_catalog;
        /** @var Write_Outcome|null */
        private $last_write_outcome = null;

        public function __construct()
        {
            global $wpdb;
            $this->access_controller = new \Tablesome\Components\TablesomeDB\Access_Controller();
            $this->wpdb = $wpdb;
            $this->myque = new \Tablesome\Includes\Modules\Myque\Myque();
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
         * @param array $data
         * @param array $insert_args
         * @return array<string, mixed>
         */
        public function insert_with_outcome($data, $insert_args = [])
        {
            $result = $this->insert($data, $insert_args);
            return array(
                'result' => $result,
                'outcome' => $this->get_last_write_outcome(),
            );
        }

        public function insert($data, $insert_args = [])
        {
            $this->last_write_outcome = Write_Outcome::unknown('insert_pending');

            $post_id = isset($data['post_id']) ? $data['post_id'] : 0;
            /** Return, if post-id doesn't exists or that value is 0 */
            if (empty($post_id)) {
                $this->last_write_outcome = Write_Outcome::failed('Missing post_id.', 'invalid_post_id');
                return false;
            }

            /***
             * Add the default values  (like author_id, created_at, updated_at) to $data array if that array doesn't have.
             */
            $data = $this->get_additional_data($data);

            $table_name = $this->table_catalog->get_table_name($post_id, 1);

            $is_duplicate = $this->check_if_duplicate($data, $table_name, $insert_args);
            $should_update = isset($insert_args['enable_duplication_prevention']) &&  isset($insert_args['on_duplicate']) && $insert_args['on_duplicate'] == 'update';

            $should_update = $is_duplicate && $should_update;
            if ($should_update) {
                $record_result = $this->myque->update_record($data, $table_name, $insert_args);
                $this->last_write_outcome = $this->myque->get_last_write_outcome();
                if ($record_result === false || $this->last_write_outcome->is_failed()) {
                    return false;
                }
                return !empty($record_result) ? $record_result : false;
            }

            $record_result = $this->myque->insert_record($data, $table_name, $insert_args);
            $this->last_write_outcome = $this->myque->get_last_write_outcome();
            if ($record_result === false || !is_array($record_result)) {
                if ($this->last_write_outcome->is_persisted()) {
                    $this->last_write_outcome = Write_Outcome::failed('Insert returned non-record result.', 'invalid_insert_response');
                }
                return false;
            }

            $record_id = isset($record_result['record_id']) && is_numeric($record_result['record_id']) ? (int) $record_result['record_id'] : 0;
            if ($record_id <= 0) {
                if ($this->last_write_outcome->is_persisted()) {
                    $this->last_write_outcome = Write_Outcome::failed('Insert did not produce a positive record_id.', 'invalid_record_id');
                }
                return false;
            }

            return $record_result;
        }

        public function check_if_duplicate($data, $table_name, $insert_args)
        {

            $prevent_field_column = isset($insert_args['prevent_field_column']) ? $insert_args['prevent_field_column'] : "";

            // Return false if no duplicate prevention column is specified
            if (empty($prevent_field_column)) {
                return false;
            }

            // Sanitize column name to prevent SQL injection
            $mysql = new \Tablesome\Includes\Modules\Myque\Mysql();
            $sanitized_column = $mysql->sanitize_column_name($prevent_field_column);
            if (empty($sanitized_column)) {
                error_log('check_if_duplicate: rejected invalid prevent_field_column');
                return false;
            }

            $prevent_field_value = isset($data[$sanitized_column]) ? $data[$sanitized_column] : "";

            global $wpdb;
            $query = $wpdb->prepare(
                "SELECT * FROM `$table_name` WHERE `$sanitized_column` = %s LIMIT 1;",
                $prevent_field_value
            );
            $result = $wpdb->get_results($query);
            return !empty($result) ? true : false;
        }

        public function get_editable_cells($data, $active_editable_columns)
        {

            $allowed_cells = [];
            foreach ($data as $column_name => $value) {
                // column_N_meta follows column N.
                if (preg_match('/^column_(\d+)(_meta)?$/', $column_name, $matches)) {
                    if (in_array($matches[1], $active_editable_columns)) {
                        $allowed_cells[$column_name] = $value;
                    }
                } else {
                    // add non numeric columns
                    $allowed_cells[$column_name] = $value;
                }
            }
            return $allowed_cells;
        }

        public function update_single_record($table_name, $record_id, $user_record, $db_record_obj)
        {
            $this->last_write_outcome = Write_Outcome::unknown('update_pending');

            $post_id = isset($user_record['post_id']) ? $user_record['post_id'] : 0;

            // error_log('update_single_record post_id: ' . $post_id);

            // Return, if post-id doesn't exists or the value as 0
            if (empty($record_id) || empty($post_id)) {
                $this->last_write_outcome = Write_Outcome::failed(
                    'Missing record_id or post_id.',
                    'invalid_record_or_post_id',
                    is_numeric($record_id) ? (int) $record_id : 0
                );
                return false;
            }

            $updates_rank = array_key_exists('rank_order', $user_record);
            $user_record = $this->get_additional_data($user_record);
            if (!$updates_rank) {
                unset($user_record['rank_order']);
            }

            // Don't update the created_at, author_id columns when updating the record

            foreach (['created_at', 'author_id'] as $excluded_column) {
                if (isset($user_record[$excluded_column])) {
                    unset($user_record[$excluded_column]);
                }
            }

            // Preserve the old editor update behavior for array-valued cells.
            // Myque itself still requires scalar SQL values.
            foreach ($user_record as $column => $value) {
                if (is_array($value) && preg_match('/^column_[0-9]+$/D', $column)) {
                    $user_record[$column] = '';
                }
            }

            // Myque stores the values as sent (unslashed).
            $result = $this->myque->update_record_by_id($table_name, $record_id, $user_record);

            // A zero-row UPDATE is reported as false. Distinguish an error-free
            // no-op from an actual storage error.
            if ($result === true || ($result === false && $this->wpdb->last_error === ''
                && $this->wpdb->rows_affected === 0 && preg_match('/^\s*UPDATE\b/i', $this->wpdb->last_query))) {
                $this->last_write_outcome = Write_Outcome::unchanged((int) $record_id, 'zero_change_update');
                return 0;
            }
            if ($result === false) {
                $error_message = $this->wpdb->last_error !== '' ? (string) $this->wpdb->last_error : 'Database update failed.';
                $this->last_write_outcome = Write_Outcome::failed($error_message, 'update_failed', (int) $record_id);
                return false;
            }
            $this->last_write_outcome = Write_Outcome::updated((int) $record_id, is_int($result) ? $result : 1);
            return $result;
        }

        public function get_additional_data($data)
        {
            $timestamp = current_time('timestamp');
            $datetime = date('Y-m-d H:i:s', $timestamp);

            $data['author_id'] = isset($data['author_id']) && !empty($data['author_id']) ? $data['author_id'] : get_current_user_id();
            $data['updated_by'] = isset($data['updated_by']) && !empty($data['updated_by']) ? $data['updated_by'] : get_current_user_id();
            $data['created_at'] = isset($data['created_at']) && !empty($data['created_at']) ? $data['created_at'] : $datetime;
            $data['updated_at'] = isset($data['updated_at']) && !empty($data['updated_at']) ? $data['updated_at'] : $datetime;
            $data['rank_order'] = isset($data['rank_order']) && !empty($data['rank_order']) ? $data['rank_order'] : '';

            return $data;
        }

        public function can_user_delete_record($record_id, $args, $table_meta_data)
        {
            $db_record = $this->get_db_record($record_id, $args);
            if (!$db_record) {
                return false;
            }
            if ($this->access_controller->has_backend_edit_access($args)) {
                return true;
            }

            $current_user = wp_get_current_user();
            $permissions = $this->access_controller->get_permissions($table_meta_data, $current_user);
            if (empty($permissions['can_edit'])) {
                return false;
            }
            if ($this->access_controller->is_site_admin_with_user($current_user)) {
                return true;
            }
            // Use the same all/own/email policy that produced the frontend controls.
            return $this->access_controller->can_delete_record(
                $db_record, $table_meta_data, $permissions, $current_user, $current_user->ID
            );
        }

        public function get_db_record($record_id, $args)
        {
            $db_record = $this->myque->get_row($record_id, $args);
            return $db_record;
        }

    } // end class
}
