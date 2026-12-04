<?php

namespace Tablesome\Includes\Modules\Myque;

// Query Builder for MySQL
if (!class_exists('\Tablesome\Includes\Modules\Myque\Myque')) {
    class Myque
    {

        public $mysql;

        public function __construct()
        {
            // $this->doctrine = new \Tablesome\Includes\Modules\Myque\Doctrine();
            $this->mysql = new \Tablesome\Includes\Modules\Myque\Mysql();
        }

        public function create_table($table_name, $columns)
        {
            return $this->mysql->create_table($table_name, $columns);
        }

        public function get_row_count($table_id)
        {
            return $this->mysql->get_row_count($table_id);
        }

        public function check_and_add_missing_columns($record, $table_name)
        {
            return $this->mysql->check_and_add_missing_columns($record, $table_name);
        }

        public function insert_record($record, $table_name, $insert_args)
        {
            $response = $this->mysql->insert_record($record, $table_name, $insert_args);
            return $response;
        }

        public function update_record($record, $table_name, $insert_args)
        {
            $response = $this->mysql->update_record($record, $table_name, $insert_args);
            return $response;
        }

        /**
         * @return \Tablesome\Includes\Domain\Write_Outcome
         */
        public function get_last_write_outcome()
        {
            return $this->mysql->get_last_write_outcome();
        }

        public function insert_column($args, $response = array())
        {
            $response = $this->mysql->insert_column($args, $response);
            return $response;
        }

        public function duplicate_column($args, $response = array())
        {
            $response = $this->mysql->duplicate_column($args, $response);
            return $response;
        }

        public function get_rows($args)
        {
            $results = $this->mysql->get_rows($args);
            return $results;
        }

        public function get_rows_page($args)
        {
            return $this->mysql->get_rows_page($args);
        }

        public function get_row($record_id, $args)
        {
            return $this->mysql->get_row($record_id, $args);
        }

        // public function doctrine_get_rows($args) {
        //     $results = $this->doctrine->get_rows($args);
        //     return $results;
        // }

        public function ensure_table($table_id, array $table_meta = array(), array $requests = array())
        {
            return $this->mysql->ensure_table($table_id, $table_meta, $requests);
        }

        public function reset_retained_columns($table_id, array $table_meta, array $columns_deleted)
        {
            return $this->mysql->reset_retained_columns($table_id, $table_meta, $columns_deleted);
        }

        public function drop_unused_columns($table_id, array $table_meta, array $columns_deleted)
        {
            return $this->mysql->drop_unused_columns($table_id, $table_meta, $columns_deleted);
        }

        public function delete_record($table_name, $record_id)
        {
            return $this->mysql->delete_record($table_name, $record_id);
        }

        public function update_record_by_id($table_name, $record_id, array $data)
        {
            return $this->mysql->update_record_by_id($table_name, $record_id, $data);
        }

        public function duplicate_table_storage($source_table_id, $destination_table_id)
        {
            return $this->mysql->duplicate_table_storage($source_table_id, $destination_table_id);
        }

        public function delete_table($table_id)
        {
            $result = $this->mysql->delete_table($table_id);
            return $result;
        }

        public function empty_the_table($table_id)
        {
            $result = $this->mysql->empty_the_table($table_id);
            return $result;
        }

    }
}
