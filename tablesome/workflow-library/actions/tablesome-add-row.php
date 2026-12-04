<?php

namespace Tablesome\Workflow_Library\Actions;

use Tablesome\Includes\Domain\Schema_Plan_Builder;
use Tablesome\Includes\Domain\Write_Outcome;
use Tablesome\Includes\Modules\Myque\Helper;
use Tablesome\Includes\Modules\Workflow\Action;
use Tablesome\Includes\Modules\Workflow\Traits\Cell_Format;
use Tablesome\Includes\Modules\Workflow\Traits\Tablesome_Add_Row_Preprocessor;
use Tablesome\Workflow_Library\Triggers\Elementor;

if (!defined('ABSPATH')) {
    exit;
} // Exit if accessed directly

if (!class_exists('\Tablesome\Workflow_Library\Actions\Tablesome_Add_Row')) {
    class Tablesome_Add_Row extends Action
    {
        use Cell_Format;
        use Tablesome_Add_Row_Preprocessor;
        public $match_columns = [];
        public $new_last_column_id;
        public $table_meta_needs_update = false;
        public $last_column_id;
        public $exception_table_id = 254;
        public $datatable;
        public $myque;
        /** @var Write_Outcome|null */
        private $last_write_outcome = null;

        public function __construct()
        {
            $this->myque = new \Tablesome\Includes\Modules\Myque\Myque();
            $this->datatable = new \Tablesome\Includes\Modules\Datatable\Datatable();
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
        public function get_config()
        {
            return array(
                'id' => 1,
                'name' => 'add_row',
                'label' => __('Add / Update Row', 'tablesome'),
                'integration' => 'tablesome',
                'is_premium' => false,
            );
        }

        public function do_action($trigger_event, $trigger_config)
        {
            $this->last_write_outcome = Write_Outcome::unknown('action_pending');
            $event_params = $this->get_params_for_action($trigger_event, $trigger_config);

            if ($this->is_valid_event($event_params) === false) {
                $this->last_write_outcome = Write_Outcome::skipped_policy('invalid_event');
                return false;
            }

            $event_params = $this->update_source_data($event_params);
            // Should come after update_source_data()
            $event_params = $this->update_fields_map($event_params);

            // 1. Add Table Columns (if needed)
            $event_params = $this->update_table_columns($event_params);

            $row_values = $this->get_row_values($event_params);
            if ($row_values === false) {
                $this->last_write_outcome = Write_Outcome::failed('Invalid link cell value.', 'invalid_link_cell');
                do_action('tablesome_after_action', false, 'tablesome_add_row');
                return false;
            }

            // 3. Update Table Meta
            $event_params = $this->update_postmeta($event_params);

            // 2. Add Table Rows
            $result = $this->check_and_insert_table_row($row_values, $event_params);

            // 4. Update Triggers Meta
            $this->update_triggers_meta($event_params);

            do_action('tablesome_after_action', $result, 'tablesome_add_row');

            return $result;
        }

        // public function after_add_row_example($result, $action_name)
        // {

        //     if ($action_name != 'tablesome_add_row') {
        //         return;
        //     }

        //     error_log('after_add_row');

        //     error_log('after_add_row $result: ' . print_r($result, true));
        // }

        private function get_row_values($event_params)
        {
            // error_log('get_row_values');

            $source_data = $event_params['source_data'];
            $fields_map = $event_params['fields_map'];
            $destination_formats = array_column($event_params['table_columns'], 'format', 'id');

            // error_log('$source_data:' . print_r($source_data, true));
            // error_log('$fields_map:' . print_r($fields_map, true));

            $row_values = array();

            if (empty($fields_map)) {
                return $row_values;
            }

            // error_log('$fields_map:' . print_r($fields_map, true));

            foreach ($fields_map as $field_set) {

                $column_id = isset($field_set['column_id']) ? intval($field_set['column_id']) : 0;
                $detection_mode = isset($field_set['detection_mode']) ? $field_set['detection_mode'] : '';
                $field_name = isset($field_set['field_name']) ? strval($field_set['field_name']) : '';

                $invalid_field_name = empty($field_name) && $field_name !== '0';

                // error_log('get_row_values - $field_name:' . $field_name);
                // error_log('get_row_values - $invalid_field_name:' . $invalid_field_name);

                // Skip disabled fields
                if ('disabled' == $detection_mode || $invalid_field_name || empty($column_id)) {
                    continue;
                }

                $column_format = $this->get_column_type($field_name, $event_params);

                // error_log('$column_format:' . $column_format);
                // error_log('$field_set:' . print_r($field_set, true));
                // error_log('$source_data:' . print_r($source_data[$field_name], true));

                $db_column_name = "column_{$column_id}";
                $field_data = isset($source_data[$field_name]) ? $source_data[$field_name] : array();
                $field_value = isset($field_data['final_value']) ? $field_data['final_value'] : '';

                //  error_log('get_row_values() $field_name:' . $field_name);
                // error_log('get_row_values() $field_value:' . $field_value);
                // Special case - wpforms date-time field with 'time' format (field option in wpforms)
                if ($column_format == 'text' && isset($field_data['type']) && $field_data['type'] == 'date-time') {
                    $field_value = $field_data['value'];
                }
                if (in_array($destination_formats[$column_id] ?? '', ['url', 'button'], true)
                    && !Helper::is_valid_link_cell(['value' => $field_value] + $field_data)) {
                    return false;
                }
                if ($column_format == 'text') {
                    $field_value = (string) $field_value;
                }

                $row_values[$db_column_name] = $field_value;
                // error_log('get_row_values() $column_format:' . $column_format);

                if ($column_format == 'file' || $column_format == 'url' || $column_format == 'button') {
                    $row_values = $this->store_meta_values($row_values, $field_data, $db_column_name);
                }

            }

            // error_log('$row_values: ' . print_r($row_values, true));
            return $row_values;
        }

        private function store_meta_values($row_values, $field_data, $db_column_name)
        {

            // error_log('store_meta_values field_data: ' . print_r($field_data, true));
            // if (empty($meta_values)) {
            //     return;
            // }
            $meta_values = [];

            foreach ($field_data as $key => $meta_value) {
                if ($key == 'final_value' || $key == 'value') {
                    continue;
                }
                $meta_values[$key] = $meta_value;
            }

            $row_values[$db_column_name . '_meta'] = wp_json_encode($meta_values);

            // error_log('store_meta_values row_values: ' . print_r($row_values, true));

            return $row_values;
        }

        private function check_and_insert_table_row($row_values, $event_params)
        {
            if (empty($row_values)) {
                $this->last_write_outcome = Write_Outcome::skipped_policy('empty_row_values');
                return false;
            }

            $tablesome_db = new \Tablesome\Includes\Modules\TablesomeDB\TablesomeDB();
            $db_table = $tablesome_db->create_table_instance($event_params['table_id'], $event_params['table_meta']);

            $default_record_values = $this->get_record_default($event_params['table_id']);
            $insert_record_data = array_merge(array(), $default_record_values, $row_values);
            $insert_record_data = (new \Tablesome\Includes\Modules\Myque\Helper())->sanitize_record_markup(
                $insert_record_data,
                $event_params['table_meta']
            );

            $conditional_args = $this->get_conditional_args($event_params['action_meta']);

            $this->insert_missing_columns($insert_record_data, $db_table->name);
            $result = $this->datatable->record->insert($insert_record_data, $conditional_args);
            $this->last_write_outcome = $this->datatable->record->get_last_write_outcome();

            if ($result === false || !is_array($result)) {
                return false;
            }

            $status = $this->last_write_outcome->get_status();
            if ($status !== Write_Outcome::STATUS_UNCHANGED && $status !== Write_Outcome::STATUS_UPDATED) {
                $record_id = isset($result['record_id']) && is_numeric($result['record_id']) ? (int) $result['record_id'] : 0;
                if ($record_id <= 0 || !$this->last_write_outcome->is_persisted()) {
                    return false;
                }
            }

            return $result;
        }

        private function get_existing_record_id($event_params, $row_values)
        {
            $action_meta = $event_params['action_meta'];
            $prevent_field_column = $this->get_prevent_field_column($action_meta);

            $row_values['author_id'] = get_current_user_id();
                
            // error_log('get_existing_record_id()prevent_field_column: ' . $prevent_field_column);
            // error_log('get_existing_record_id()row_values: ' . print_r($row_values, true));

            if (empty($prevent_field_column)) {
                return false;
            }
            
            // Store original column name for array access
            $original_column_name = $prevent_field_column;
            
            // Security: Sanitize column name for SQL use - only allow alphanumeric and underscore
            $sanitized_column_name = preg_replace('/[^a-zA-Z0-9_]/', '', $prevent_field_column);
            if (empty($sanitized_column_name)) {
                error_log('Tablesome: Invalid column name for duplicate prevention');
                return false;
            }
            
            // Check if original column name exists in row_values (use original key for array access)
            if (!isset($row_values[$original_column_name])) {
                return false;
            }
            
            global $wpdb;
            $table_id = intval($event_params['table_id']);
            $table_name = $wpdb->prefix . 'tablesome_table_' . $table_id;
            
            // Use original column name to access array value
            $field_value = $row_values[$original_column_name];

            // error_log('get_existing_record_id() field_value: ' . $field_value);
           
            // error_log('get_existing_record_id()table_name: ' . $table_name);
            // Security: Use sanitized column name for SQL query and $wpdb->prepare() for parameterized query
            $query = $wpdb->prepare(
                "SELECT id FROM `{$table_name}` WHERE `{$sanitized_column_name}` = %s LIMIT 1",
                $field_value
            );
            
            return $wpdb->get_var($query);
        }

        private function update_existing_record($record_id, $row_values, $event_params, $db_table)
        {
            if (empty($record_id) || !is_numeric($record_id)) {
                return false;
            }

            // Add default values for updated_at and updated_by
            $row_values['updated_at'] = current_time('mysql', true);
            $row_values['updated_by'] = get_current_user_id();

            // Update the record
            global $wpdb;
            $table_name = $wpdb->prefix . $db_table->name;
            
            // Security: Build safe update data array with sanitized column names
            $update_data = array();
            $format = array();
            
            foreach ($row_values as $column => $value) {
                // Security: Sanitize column names - only alphanumeric and underscore
                $safe_column = preg_replace('/[^a-zA-Z0-9_]/', '', $column);
                if (empty($safe_column) || $safe_column !== $column) {
                    error_log('Tablesome: Invalid column name skipped: ' . $column);
                    continue;
                }
                
                $update_data[$safe_column] = $value;
                $format[] = '%s'; // All values as strings for safety
            }
            
            // Security: Use $wpdb->update() instead of raw query
            $result = $wpdb->update(
                $table_name,
                $update_data,
                array('id' => intval($record_id)),
                $format,
                array('%d')
            );
            
            return $result !== false ? ['record_id' => intval($record_id), 'status' => 'updated'] : false;
        }

        private function insert_missing_columns($insert_record_data, $table_name)
        {
            global $wpdb;
            $table_name = $wpdb->prefix . $table_name;
            $this->myque->check_and_add_missing_columns($insert_record_data, $table_name);
        }

        public function get_record_default($table_id)
        {
            global $globalCurrentUserID;
            return array(
                'post_id' => $table_id,
                'author_id' => $globalCurrentUserID,
                'updated_by' => $globalCurrentUserID,
                'created_at' => current_time('mysql', true),
                'updated_at' => current_time('mysql', true),
                'rank_order' => '',
            );
        }

        private function get_conditional_args($action_meta)
        {
            $prevent_field_column = $this->get_prevent_field_column($action_meta);
            $enable_submission_limit = isset($action_meta['enable_submission_limit']) ? $action_meta['enable_submission_limit'] : false;
            $enable_submission_limit = $enable_submission_limit && tablesome_fs()->can_use_premium_code__premium_only();
            $on_duplicate = isset($action_meta['on_duplicate']) ? $action_meta['on_duplicate'] : 'skip';
            $on_duplicate =  tablesome_fs()->can_use_premium_code__premium_only() ? $on_duplicate : 'skip';

            return array(
                'enable_duplication_prevention' => isset($action_meta['enable_duplication_prevention']) ? $action_meta['enable_duplication_prevention'] : false,
                'enable_submission_limit' => $enable_submission_limit,
                'max_allowed_submissions' => isset($action_meta['max_allowed_submissions']) ? $action_meta['max_allowed_submissions'] : false,
                'prevent_field_column' => $prevent_field_column,
                'on_duplicate' => isset($action_meta['on_duplicate']) ? $action_meta['on_duplicate'] : '',
            );
        }

        private function get_prevent_field_column($action_meta)
        {
            $duplicate_criteria_field = isset($action_meta['duplicate_criteria_field']) ? $action_meta['duplicate_criteria_field'] : "";
            $match_columns = isset($action_meta['match_columns']) ? $action_meta['match_columns'] : [];
            if (empty($duplicate_criteria_field)) {
                return '';
            }

            // If non table column fields
            if ($duplicate_criteria_field == 'created_at_datetime') {
                return 'created_at';
            } else if ($duplicate_criteria_field == 'created_by') {
                return 'author_id';
            }

            $column_name = '';
            foreach ($match_columns as $match_column) {
                $field_name = isset($match_column['field_name']) ? $match_column['field_name'] : '';
                $column_id = isset($match_column['column_id']) ? $match_column['column_id'] : '';
                if ($field_name == $duplicate_criteria_field && !empty($column_id) && is_numeric($column_id)) {
                    $column_name = "column_" . $column_id;
                    break;
                }
            }

            return $column_name;
        }

        private function get_params_for_action($trigger_event, $trigger_config)
        {
            $table_id = isset($trigger_config['table_id']) ? $trigger_config['table_id'] : 0;
            $table_meta = get_tablesome_data($table_id) ?? [];
            $table_columns = isset($table_meta['columns']) && is_array($table_meta['columns']) ? $table_meta['columns'] : [];

            $action_meta = isset($trigger_config['action_meta']) ? $trigger_config['action_meta'] : [];
            $fields_map = isset($action_meta['match_columns']) && is_array($action_meta['match_columns']) ? $action_meta['match_columns'] : [];

            $trigger_source_data = isset($trigger_event->trigger_source_data['data']) ? $trigger_event->trigger_source_data['data'] : [];
            $autodetect_enabled = isset($action_meta['autodetect_enabled']) ? $action_meta['autodetect_enabled'] : false;

            $integration = isset($trigger_event->trigger_source_data['integration']) ? $trigger_event->trigger_source_data['integration'] : '';

            $last_column_id = isset($table_meta['meta']['last_column_id']) ? (int) $table_meta['meta']['last_column_id'] : 1;
            foreach ($table_columns as $col) {
                if (is_array($col) && isset($col['id']) && is_numeric($col['id']) && (int) $col['id'] > $last_column_id) {
                    $last_column_id = (int) $col['id'];
                }
            }

            // Reset legacy instance properties per call so zero state bleeds across multiple tables.
            $this->last_column_id = $last_column_id;
            $this->new_last_column_id = $last_column_id;
            $this->table_meta_needs_update = false;

            $declared_fields = $this->resolve_declared_fields($trigger_event, $integration);

            $event_params = [
                'table_id' => $table_id,
                'table_meta' => $table_meta,
                'action_meta' => $action_meta,
                'fields_map' => $fields_map,
                'original_fields_map' => $fields_map,
                'source_data' => $trigger_source_data,
                'auto_detect' => $autodetect_enabled,
                'table_columns' => $table_columns,
                'integration' => $integration,
                'declared_fields' => $declared_fields,
                'last_column_id' => $last_column_id,
                'new_last_column_id' => $last_column_id,
                'table_meta_needs_update' => false,
                'action_position' => $trigger_config['action_position'],
                'trigger_position' => $trigger_config['trigger_position'],
            ];

            $event_params = $this->preprocessing_event_params($event_params); // Uses Trait preprocessing

            return $event_params;
        }

        /**
         * Resolve the declared field schema from a supported form trigger when available.
         * Returns null only when no builder schema can be resolved (non-form triggers or synthetic tests without a form post).
         *
         * @param object|mixed $trigger_event
         * @param string       $integration
         * @return array<int|string, mixed>|null
         */
        private function resolve_declared_fields($trigger_event, $integration)
        {
            if (is_object($trigger_event) && isset($trigger_event->trigger_source_data['declared_fields']) && is_array($trigger_event->trigger_source_data['declared_fields'])) {
                return $trigger_event->trigger_source_data['declared_fields'];
            }

            if (!is_object($trigger_event)) {
                return null;
            }

            $trigger_cfg = method_exists($trigger_event, 'get_config') ? $trigger_event->get_config() : array();
            $trigger_type = isset($trigger_cfg['trigger_type']) ? $trigger_cfg['trigger_type'] : '';
            if ($trigger_type !== 'forms' || !method_exists($trigger_event, 'get_post_fields')) {
                return null;
            }

            $form_id = '';
            if (isset($trigger_event->trigger_source_data['form_id']) && is_scalar($trigger_event->trigger_source_data['form_id'])) {
                $form_id = $trigger_event->trigger_source_data['form_id'];
            } elseif (isset($trigger_event->trigger_source_id) && is_scalar($trigger_event->trigger_source_id)) {
                $form_id = $trigger_event->trigger_source_id;
            }

            if ($trigger_event instanceof Elementor) {
                return $trigger_event->get_capture_fields($form_id);
            }

            $post_fields = $trigger_event->get_post_fields($form_id);
            if (!is_array($post_fields)) {
                return null;
            }

            if (!empty($post_fields)) {
                return $post_fields;
            }

            if ($this->is_overridden_get_post_fields($trigger_event) || $this->has_resolvable_form_schema($integration, $form_id)) {
                return array();
            }

            return null;
        }

        /**
         * @param object $trigger_event
         * @return bool
         */
        private function is_overridden_get_post_fields($trigger_event)
        {
            $builtin_triggers = array(
                'Tablesome\Workflow_Library\Triggers\Cf7',
                'Tablesome\Workflow_Library\Triggers\WP_Forms',
                'Tablesome\Workflow_Library\Triggers\Fluent',
                'Tablesome\Workflow_Library\Triggers\Forminator',
                'Tablesome\Workflow_Library\Triggers\Gravity',
            );

            return !in_array(get_class($trigger_event), $builtin_triggers, true);
        }

        /**
         * @param string     $integration
         * @param int|string $form_id
         * @return bool
         */
        private function has_resolvable_form_schema($integration, $form_id)
        {
            if (trim((string) $form_id) === '') {
                return false;
            }

            switch ($integration) {
                case 'cf7':
                    return class_exists('\WPCF7_ContactForm') && !empty(\WPCF7_ContactForm::get_instance($form_id));
                case 'wpforms':
                    return function_exists('wpforms')
                        && !empty(wpforms()->form)
                        && method_exists(wpforms()->form, 'get')
                        && !empty(wpforms()->form->get($form_id, array('content_only' => true)));
                case 'fluent':
                    if (!function_exists('wpFluent')) {
                        return false;
                    }
                    $form = wpFluent()->table('fluentform_forms')->where('id', $form_id)->first();
                    return !empty($form);
                case 'forminator':
                    if (!class_exists('Forminator') || !class_exists('\Forminator_API')) {
                        return false;
                    }
                    $form = \Forminator_API::get_form($form_id);
                    return !is_wp_error($form) && !empty($form);
                case 'gravity':
                    return class_exists('GFAPI') && !empty(\GFAPI::get_form($form_id));
            }

            return false;
        }

        private function update_fields_map($event_params)
        {
            $fields_map = isset($event_params['fields_map']) && is_array($event_params['fields_map']) ? $event_params['fields_map'] : [];
            $source_data = isset($event_params['source_data']) && is_array($event_params['source_data']) ? $event_params['source_data'] : [];
            $original_fields_map = isset($event_params['original_fields_map']) ? $event_params['original_fields_map'] : $fields_map;

            if (!empty($event_params['auto_detect'])) {
                $unmapped_fields = $this->get_unmapped_fields($fields_map, $source_data);
                $fields_map = $this->add_fields_before_smart_fields($fields_map, $unmapped_fields);
            }

            $submitted_fields = array();
            $smart_fields = array();

            foreach ($fields_map as $field_set) {
                if (!is_array($field_set)) {
                    continue;
                }
                $field_name = isset($field_set['field_name']) ? strval($field_set['field_name']) : '';
                if ($field_name === '') {
                    continue;
                }
                $field_type = isset($field_set['field_type']) ? $field_set['field_type'] : 'trigger_source';
                if ($field_type === 'tablesome_smart_fields') {
                    $smart_fields[] = $field_set;
                    continue;
                }

                $descriptor = array(
                    'id' => $field_name,
                    'field_name' => $field_name,
                    'column_id' => isset($field_set['column_id']) ? (int) $field_set['column_id'] : 0,
                    'detection_mode' => isset($field_set['detection_mode']) ? $field_set['detection_mode'] : 'manual',
                );

                if (isset($source_data[$field_name]) && is_array($source_data[$field_name])) {
                    if (isset($source_data[$field_name]['label']) && $source_data[$field_name]['label'] !== '') {
                        $descriptor['label'] = $source_data[$field_name]['label'];
                    }
                    if (isset($source_data[$field_name]['type']) && $source_data[$field_name]['type'] !== '') {
                        $descriptor['type'] = $source_data[$field_name]['type'];
                    }
                    if (isset($source_data[$field_name]['ts_data_type']) && $source_data[$field_name]['ts_data_type'] !== '') {
                        $descriptor['ts_data_type'] = $source_data[$field_name]['ts_data_type'];
                    }
                } elseif (isset($field_set['label']) && $field_set['label'] !== '') {
                    $descriptor['label'] = $field_set['label'];
                }

                $submitted_fields[] = $descriptor;
            }

            $declared_fields = !empty($event_params['auto_detect']) && isset($event_params['declared_fields'])
                ? $event_params['declared_fields']
                : null;
            $max_columns = defined('TABLESOME_MAX_COLUMNS_TO_READ')
                ? (int) TABLESOME_MAX_COLUMNS_TO_READ
                : Schema_Plan_Builder::DEFAULT_MAX_COLUMNS;
            $existing_columns = isset($event_params['table_columns']) && is_array($event_params['table_columns'])
                ? $event_params['table_columns']
                : array();
            $last_column_id = isset($event_params['last_column_id']) ? (int) $event_params['last_column_id'] : 0;

            $plan = Schema_Plan_Builder::plan(
                $existing_columns,
                $last_column_id,
                $declared_fields,
                $submitted_fields,
                $smart_fields,
                $max_columns
            );

            $existing_column_ids = array();
            foreach ($existing_columns as $col) {
                if (is_array($col) && isset($col['id']) && is_numeric($col['id']) && (int) $col['id'] > 0) {
                    $existing_column_ids[(int) $col['id']] = true;
                }
            }

            $skipped_undeclared = array_flip(array_map('strval', $plan['skipped_undeclared']));
            $skipped_cap = array_flip(array_map('strval', $plan['skipped_cap']));
            $field_column_map = $plan['field_column_map'];

            $updated_fields_map = array();
            foreach ($fields_map as $field_set) {
                if (!is_array($field_set)) {
                    continue;
                }
                $field_name = isset($field_set['field_name']) ? strval($field_set['field_name']) : '';
                $existing_col_id = isset($field_set['column_id']) ? (int) $field_set['column_id'] : 0;
                $has_existing_column = $existing_col_id > 0 && isset($existing_column_ids[$existing_col_id]);

                if ($field_name !== '' && isset($skipped_undeclared[$field_name]) && !$has_existing_column) {
                    continue;
                }

                if (isset($source_data[$field_name]['label']) && $source_data[$field_name]['label'] !== '') {
                    $field_set['label'] = $source_data[$field_name]['label'];
                }

                $detection_mode = isset($field_set['detection_mode']) ? $field_set['detection_mode'] : '';
                if ($detection_mode === 'disabled') {
                    $updated_fields_map[] = $field_set;
                    continue;
                }

                if ($field_name !== '' && isset($skipped_cap[$field_name])) {
                    if ($this->search_field_name($original_fields_map, $field_name)) {
                        $field_set['column_id'] = isset($field_set['column_id']) ? (int) $field_set['column_id'] : 0;
                        $updated_fields_map[] = $field_set;
                    }
                    continue;
                }

                if ($field_name !== '' && isset($field_column_map[$field_name])) {
                    $field_set['column_id'] = (int) $field_column_map[$field_name];
                    $field_set['column_status'] = 'published';
                } elseif (isset($field_set['column_id']) && (int) $field_set['column_id'] > 0) {
                    $field_set['column_status'] = 'published';
                }

                $updated_fields_map[] = $field_set;
            }

            $event_params['fields_map'] = $updated_fields_map;
            $event_params['table_columns'] = $plan['columns'];
            $event_params['new_last_column_id'] = (int) $plan['last_column_id'];
            $event_params['schema_plan'] = $plan;
            $event_params['table_meta_needs_update'] = !empty($plan['needs_update'])
                || $updated_fields_map !== $original_fields_map;

            $this->new_last_column_id = $event_params['new_last_column_id'];
            $this->table_meta_needs_update = $event_params['table_meta_needs_update'];

            return $event_params;
        }

        private function add_fields_before_smart_fields($fields_map, $unmapped_fields)
        {
            $index_of_first_smart_field = $this->get_index_of_first_smart_field($fields_map);
            $start_position = $index_of_first_smart_field;

            array_splice($fields_map, $start_position, 0, $unmapped_fields);

            // for ($ii = 0; $ii < count($unmapped_fields); $ii++) {
            //     $single_field = $unmapped_fields[$ii];
            //     );
            //     $start_position++;
            // }

            return $fields_map;

        }

        private function get_index_of_first_smart_field($fields_map)
        {
            $index_of_first_smart_field = 0;

            foreach ($fields_map as $key => $field_set) {
                if (isset($field_set['field_type']) && $field_set['field_type'] == 'tablesome_smart_fields') {
                    $index_of_first_smart_field = $key;
                    break;
                }
            }

            return $index_of_first_smart_field;
        }

        private function update_source_data($event_params)
        {
            // Get Trigger Source Data
            $trigger_data = $event_params['source_data'];
            $enabled_smart_fields = $this->get_enabled_smart_fields($event_params);

            // error_log('trigger_data: ' . print_r($trigger_data, true));
            // error_log('enabled_smart_fields: ' . print_r($enabled_smart_fields, true));

            // Merge Trigger Source Data with Smart Fields Data
            // $source_data = array_merge($trigger_data, $enabled_smart_fields);

            // Maintain the $keys even for numeric keys (important for wpforms)
            $source_data = $trigger_data + $enabled_smart_fields;

            // error_log('update_source_data() after source_data: ' . print_r($source_data, true));

            $event_params['source_data'] = $source_data;

            return $event_params;
        }

        private function get_enabled_smart_fields($event_params)
        {
            // error_log('get_enabled_smart_fields');
            $enabled_smart_fields = [];
            // Get Smart Fields Data
            $smart_fields_data = $this->get_extra_information();

            $fields_map = $event_params['fields_map'];

            foreach ($fields_map as $key => $field_set) {
                $field_name = isset($field_set['field_name']) ? $field_set['field_name'] : '';

                if (!isset($smart_fields_data[$field_name])) {
                    continue;
                }

                // error_log('field_set: ' . print_r($field_set, true));
                // error_log('smart_fields_data of $field_name: ' . print_r($smart_fields_data[$field_name], true));

                if (!isset($fields_map[$key]['detection_mode'])) {
                    continue;
                }

                if ('enabled' == $fields_map[$key]['detection_mode']) {
                    $enabled_smart_fields[$field_name] = $smart_fields_data[$field_name];
                }
            }

            return $enabled_smart_fields;
        }

        public function get_extra_information()
        {
            $current_datetime = date('Y-m-d H:i:s');
            $unix_timestamp = strtotime($current_datetime);

            $ip_address = [
                'label' => 'IP Address',
                'value' => get_tablesome_ip_address(),
                'type' => 'text',
                'final_value' => get_tablesome_ip_address(),
                'field_type' => 'tablesome_smart_fields',
            ];

            $page_source_url = [
                'label' => 'Page Source URL',
                'value' => get_tablesome_request_url(),
                'type' => 'url',
                'final_value' => get_tablesome_request_url(),
                'field_type' => 'tablesome_smart_fields',
            ];

            $created_at_datetime = [
                'label' => 'Submission Date',
                'value' => $current_datetime,
                'type' => 'date',
                'final_value' => $current_datetime,
                'field_type' => 'tablesome_smart_fields',
            ];

            $created_by = [
                'label' => 'Author ID',
                'value' => $this->get_current_user_id(),
                'type' => 'number',
                'final_value' => $this->get_current_user_id(),
                'field_type' => 'tablesome_smart_fields',
            ];

            $created_at = [
                'label' => 'Submission Date',
                'value' => $unix_timestamp * 1000,
                'type' => 'date',
                'final_value' => $unix_timestamp * 1000,
                'field_type' => 'tablesome_smart_fields',
            ];

            $values = array(
                'ip_address' => $ip_address,
                'page_source_url' => $page_source_url,
                'created_at_datetime' => $created_at_datetime,
                'created_at' => $created_at,
                'created_by' => $created_by,
            );

            // error_log('get_current_user_id: ' . $this->get_current_user_id(), );

            return $values;
        }

        private function get_current_user_id()
        {
            $user_id = apply_filters('determine_current_user', false);
            // wp_set_current_user($user_id);
            // $current_user = wp_get_current_user();
            return $user_id;
        }

        public function update_table_columns($event_params)
        {
            if (isset($event_params['schema_plan'])) {
                return $event_params;
            }

            $fields_map = isset($event_params['fields_map']) && is_array($event_params['fields_map']) ? $event_params['fields_map'] : [];
            $max_columns = defined('TABLESOME_MAX_COLUMNS_TO_READ')
                ? (int) TABLESOME_MAX_COLUMNS_TO_READ
                : Schema_Plan_Builder::DEFAULT_MAX_COLUMNS;

            foreach ($fields_map as $field_set) {
                if (isset($field_set['detection_mode']) && $field_set['detection_mode'] == 'disabled') {
                    continue;
                }

                $column_id = isset($field_set['column_id']) ? (int) $field_set['column_id'] : 0;
                if ($column_id <= 0) {
                    continue;
                }

                $label_exists = (isset($field_set['label']) && !empty($field_set['label']));
                $name = $label_exists ? $field_set['label'] : $field_set['field_name'];

                $column = $this->get_column_from_table_columns($event_params['table_columns'], $column_id);
                $column_format = $this->get_column_type($field_set['field_name'], $event_params);

                if ($column == false) {
                    if (count($event_params['table_columns']) >= $max_columns) {
                        continue;
                    }
                    $event_params['table_columns'][] = array(
                        'id' => $column_id,
                        'name' => $name,
                        'format' => $column_format,
                    );
                }
            }

            return $event_params;
        }

        private function update_table_meta_column($column_format, $column_id, $event_params)
        {
            error_log('update_table_meta_column $column_format: ' . $column_format);
            // return;
            $table_columns = $event_params['table_columns'];
            $column_needs_meta = false;
            $column_has_meta = false;

            if ($column_format == 'file' || $column_format == 'url' || $column_format == 'button') {
                $column_needs_meta = true;
            }

            $meta_column_id = $column_id . '_meta';
            $meta_column = $this->get_column_from_table_columns($table_columns, $meta_column_id);

            if ($meta_column) {
                $column_has_meta = true;
            }

            if ($column_needs_meta == true && $column_has_meta == false) {
                // Is New Column
                $event_params['table_columns'][] = array(
                    'id' => $meta_column_id,
                    'name' => $meta_column_id,
                    'format' => 'text',
                );

            }

            return $event_params;
        }

        private function get_column_from_table_columns($table_columns, $column_id)
        {
            foreach ($table_columns as $column) {
                if ($column['id'] == $column_id) {
                    return $column;
                }
            }

            return false;
        }

        public function get_unmapped_fields($fields_map, $source_data)
        {
            $new_fields = [];
            error_log('--get_unmapped_fields()');
            // error_log('$source_data' . print_r($source_data, true));
            // error_log('$fields_map' . print_r($fields_map, true));

            foreach ($source_data as $field_name => $field_set) {
                $single_map = [];
                $field_type = isset($field_set['field_type']) ? $field_set['field_type'] : 'trigger_source';
                $column_id = isset($fields_map['column_id']) ? $fields_map['column_id'] : 0;

                $field_found = $this->search_field_name($fields_map, $field_name);
                // error_log("get_unmapped_fields() " . $field_name . " field_found: " . $field_found);
                $is_new_field = !$field_found;

                if ($is_new_field == false) {
                    continue;
                }

                $single_map['field_name'] = $field_name;
                $single_map['field_type'] = $field_type;
                if ($field_type == 'trigger_source') {
                    $single_map['detection_mode'] = 'automatic';
                } else {
                    $single_map['detection_mode'] = 'enabled';
                }

                $new_fields[] = $single_map;
            }


            // error_log("new_fields: " . print_r($new_fields, true));

            return $new_fields;
        }

        private function search_field_name($fields_map, $field_name)
        {
            // error_log("search_field_name() field_name: " . $field_name);
            $found = false;

            if (empty($fields_map)) {
                return $found;
            }

            foreach ($fields_map as $key => $field_set) {
                // error_log("search_field_name() field_set: " . print_r($field_set, true));
                // Use strval() to convert numbers to string.. ...Mainly for wpforms
                if (isset($field_set['field_name']) && strval($field_set['field_name']) == strval($field_name)) {
                    $found = true;
                    break;
                }
            }

            return $found;
        }

        private function get_column_type($field_name, $event_params)
        {
            // error_log("get_column_type() source_data: " . print_r($event_params['source_data'], true));
            // error_log("get_column_type() field_name: " . $field_name);

            $field_source = isset($event_params['source_data'][$field_name]) ? $event_params['source_data'][$field_name] : [];
            $field_type = isset($field_source['type']) ? $field_source['type'] : '';

            $column_type = $this->get_cell_format_by_field_type($field_type);

            // WPFORM SPECIAL CASES - 'time' format -> 'text' column type
            if (isset($field_source['ts_data_type']) && $field_source['ts_data_type'] != '') {
                $column_type = $field_source['ts_data_type'];
            }

            // error_log("get_column_type() field_source: " . print_r($field_source, true));
            // error_log("get_column_type() field_type: " . $field_type);
            // error_log("get_column_type() field_name: " . $field_name);
            // error_log("get_column_type() column_type: " . $column_type);
            return $column_type;
        }

        private function update_postmeta($event_params)
        {
            $needs_update = array_key_exists('table_meta_needs_update', $event_params)
                ? !empty($event_params['table_meta_needs_update'])
                : (bool) $this->table_meta_needs_update;

            if ($needs_update) {
                $new_last_column_id = isset($event_params['new_last_column_id'])
                    ? (int) $event_params['new_last_column_id']
                    : (int) $this->new_last_column_id;
                $event_params['table_meta']['columns'] = $event_params['table_columns'];
                $event_params['table_meta']['meta']['last_column_id'] = $new_last_column_id;
                $event_params['table_meta'] = set_tablesome_data($event_params['table_id'], $event_params['table_meta']);
            }

            return $event_params;
        }

        private function update_triggers_meta($event_params)
        {
            $needs_update = array_key_exists('table_meta_needs_update', $event_params)
                ? !empty($event_params['table_meta_needs_update'])
                : (bool) $this->table_meta_needs_update;

            if ($needs_update) {
                $match_columns = $event_params['fields_map'];
                $triggersmeta = get_tablesome_table_triggers($event_params['table_id']);

                if (is_array($triggersmeta) && isset($triggersmeta[$event_params['trigger_position']]['actions'][$event_params['action_position']])) {
                    $triggersmeta[$event_params['trigger_position']]['actions'][$event_params['action_position']]['match_columns'] = $match_columns;
                    set_tablesome_table_triggers($event_params['table_id'], $triggersmeta);
                }
            }
        }

        private function is_valid_event($event_params)
        {
            // Return if table id is empty or action meta is empty
            if (empty($event_params['table_id']) || is_null($event_params['table_id'])
                || empty($event_params['action_meta']) || empty($event_params['table_meta'])
                || empty($event_params['source_data'])) {
                return false;
            }

            return true;
        }

    } // END CLASS
}
