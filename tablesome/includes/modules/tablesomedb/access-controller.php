<?php

namespace Tablesome\Components\TablesomeDB;

if (!class_exists('\Tablesome\Components\TablesomeDB\Access_Controller')) {
    class Access_Controller
    {
        public function __construct()
        {
        }

        public function can_update_table($args)
        {
            $table_meta_data = isset($args['meta_data']) ? $args['meta_data'] : [];
            $permissions = $this->get_permissions($table_meta_data);
            $mode = isset($args['mode']) ? $args['mode'] : '';
            if ($mode === 'editor') {
                return $this->has_backend_edit_access($args);
            }
            return !empty($permissions['can_edit']);
        }

        public function can_manage_table($table_id)
        {
            $user_id = get_current_user_id();
            $post = get_post($table_id);
            return $user_id > 0 && $post && $post->post_type === TABLESOME_CPT
                && (current_user_can('manage_options') || current_user_can('edit_others_posts')
                    || (int) $post->post_author === $user_id);
        }

        /**
         * Empty Table (admin_action_empty_the_tablesome_table) edits the table post. The table-list
         * row action and its handler both use this, so the link shows only when the action works.
         */
        public function can_empty_table($table_id)
        {
            $post = get_post($table_id);
            return $post && $post->post_type === TABLESOME_CPT && current_user_can('edit_post', $post->ID);
        }

        /**
         * Duplicate (admin_action_duplicate_the_tablesome_table) also creates a table, and
         * create_posts is mapped to manage_options for the Tablesome CPT (cpt.php).
         */
        public function can_duplicate_table($table_id)
        {
            return $this->can_empty_table($table_id) && current_user_can('manage_options');
        }

        public function has_backend_edit_access($args)
        {
            return isset($args['mode']) && $args['mode'] === 'editor'
                && (!isset($args['origin_location']) || $args['origin_location'] !== 'frontend')
                && $this->can_manage_table(isset($args['table_id']) ? $args['table_id'] : 0);
        }

        public function get_permissions($table_meta, $current_user = null)
        {
            // $dummy_data = $this->get_dummy_data();
            $access_control = isset($table_meta['options']['access_control']) ? $table_meta['options']['access_control'] : [];
            $enable_frontend_editing = isset($access_control['enable_frontend_editing']) ? $access_control['enable_frontend_editing'] : false;

            $can_edit = $this->does_user_have_general_frontend_edit_access($access_control, $current_user);

            $editable_column_ids = [];
            $can_edit_columns = false;
            $can_delete_own_records = false;
            $can_add_records = false;
            $record_edit_access = "";

            if ($can_edit) {
                $editable_column_ids = isset($access_control['editable_columns']) ? $access_control['editable_columns'] : $editable_column_ids;
                $can_edit_columns = count($editable_column_ids) > 0 ? true : false;
                $can_delete_own_records = isset($access_control['can_delete_own_records']) ? $access_control['can_delete_own_records'] : false;
                $record_edit_access = isset($access_control['record_edit_access']) ? $access_control['record_edit_access'] : '';
                $can_add_records = isset($access_control['can_add_records']) ? $access_control['can_add_records'] : false;
            }

            return [
                'enable_frontend_editing' => $enable_frontend_editing,
                // 'user_can_allow_to_modify' => $user_can_allow_to_modify,
                'can_edit' => $can_edit,
                'can_edit_columns' => $can_edit_columns,
                'editable_columns' => $editable_column_ids,
                'record_edit_access' => $record_edit_access,
                'can_delete_own_records' => $can_delete_own_records,
                'can_add_records' => $can_add_records,
            ];
        }

        public function does_user_have_general_frontend_edit_access($access_control, $current_user = null)
        {
            $enable_frontend_editing = isset($access_control['enable_frontend_editing']) ? $access_control['enable_frontend_editing'] : false;

            // FALSE - ESCAPE CONDITIONS
            if (!$enable_frontend_editing) {
                return false;
            }

            if (!can_use_tablesome_premium()) {
                return false;
            }

            // TRUE - CONDITIONS
            if ($this->is_site_admin_with_user($current_user)) {
                return true;
            }

            if ($this->is_user_role_allowed_in_settings($access_control, $current_user)) {
                return true;
            }

            // Does not match any of the above conditions
            return false;
            // $can_edit = $enable_frontend_editing && $user_can_allow_to_modify && tablesome_fs()->can_use_premium_code__premium_only() ? true : false;
        }

        public function is_user_role_allowed_in_settings($access_control, $current_user = null)
        {
            $allowed_roles = isset($access_control['allowed_roles']) ? $access_control['allowed_roles'] : [];
            if ($current_user === null) {
                $current_user = wp_get_current_user();
            }
            return $current_user && $current_user->ID > 0
                && count(array_intersect((array) $current_user->roles, (array) $allowed_roles)) > 0;
        }

        public function is_site_admin()
        {
            return $this->is_site_admin_with_user();
        }

        public function is_site_admin_with_user($current_user = null)
        {
            if ($current_user === null) {
                $current_user = wp_get_current_user();
            }
            return $current_user && $current_user->ID > 0
                && (user_can($current_user, 'manage_options')
                    || (is_multisite() && is_super_admin($current_user->ID)));
        }

        /**
         * A saved Filter Table condition that matches the authenticated identity is a private view.
         * Own Records is deliberately not a read policy. Read this from saved workflows, never
         * from shortcode/request filters, and keep it effective if Premium eligibility expires.
         */
        public function get_private_view_filter($table_id)
        {
            $utils = new \Tablesome\Includes\Utils();
            $action = $utils->get_workflow_action_meta($table_id, 9);
            $filters = isset($action['filters']) && is_array($action['filters']) ? $action['filters'] : [];
            foreach ($filters as $group) {
                $conditions = isset($group['conditions']) && is_array($group['conditions']) ? $group['conditions'] : [];
                foreach ($conditions as $condition) {
                    $operand = isset($condition['operand_2']) && is_array($condition['operand_2']) ? $condition['operand_2'] : [];
                    if ((isset($operand['value']) && $operand['value'] === 'current_user')
                        || (isset($operand['extra_options']) && $operand['extra_options'] === 'current_user_email')
                        || (isset($condition['operand_2']) && $condition['operand_2'] === 'current_user')) {
                        return $action;
                    }
                }
            }
            return [];
        }

        /** Apply a configured private view to a public-facing read, including exports. */
        public function scope_private_view_query($args)
        {
            $action = $this->get_private_view_filter($args['table_id']);
            // Site managers retain their existing unrestricted read access.
            if (empty($action) || $this->is_site_admin()
                || (is_admin() && $this->can_manage_table($args['table_id']))) {
                return $args;
            }
            if (get_current_user_id() <= 0) {
                return new \WP_Error('UNAUTHORIZED', __('Please log in to view these records.', 'tablesome'), ['status' => 403]);
            }
            $conditions = $this->private_view_conditions($args['table_id'], $action);
            if (is_wp_error($conditions)) {
                return $conditions;
            }
            $current_user = wp_get_current_user();
            foreach ($action['filters'] as $group) {
                foreach (isset($group['conditions']) ? $group['conditions'] : [] as $condition) {
                    if (isset($condition['operand_2']['extra_options'])
                        && $condition['operand_2']['extra_options'] === 'current_user_email'
                        && !is_email(trim((string) $current_user->user_email))) {
                        return new \WP_Error('UNAUTHORIZED', __('Your account needs a valid email address to view these records.', 'tablesome'), ['status' => 403]);
                    }
                }
            }
            $args['where'] = array_merge(isset($args['where']) && is_array($args['where']) ? $args['where'] : [], $conditions);
            return $args;
        }

        /** Never let the display query builder silently discard a saved privacy predicate. */
        private function private_view_conditions($table_id, $action)
        {
            $invalid = new \WP_Error('PRIVATE_VIEW_INVALID', __('The saved private view cannot be enforced. Contact the table administrator.', 'tablesome'), ['status' => 403]);
            $crud = new \Tablesome\Includes\Lib\Table_Crud_WP\Table_Crud_WP();
            $table_name = $crud->get_table_name($table_id);
            $mysql = new \Tablesome\Includes\Modules\Myque\Mysql();
            $definitions = $mysql->get_table_columns($table_name);
            $columns = array_column($definitions, 'Field');
            $storage_types = array_column($definitions, 'Type', 'Field');
            $filter = new \Tablesome\Components\Table\Filter_Table_Model();
            $conditions = [];
            foreach ($action['filters'] as $group) {
                if (!is_array($group) || empty($group['conditions']) || !is_array($group['conditions'])) {
                    return $invalid;
                }
                foreach ($group['conditions'] as $condition) {
                    if (!is_array($condition) || !isset($condition['operand_1']['id'], $condition['operand_1']['data_type'], $condition['operator'])
                        || !is_scalar($condition['operand_1']['id']) || !is_string($condition['operator'])
                        || !isset($condition['operand_2']) || !is_array($condition['operand_2'])
                        || !array_key_exists('value', $condition['operand_2']) || !is_scalar($condition['operand_2']['value'])
                        || !isset($condition['operand_2']['meta']) || !is_array($condition['operand_2']['meta'])) {
                        return $invalid;
                    }
                    foreach ($condition['operand_2']['meta'] as $meta) {
                        if (!is_array($meta) || !isset($meta['id'], $meta['value']) || !is_scalar($meta['id']) || !is_scalar($meta['value'])) {
                            return $invalid;
                        }
                    }
                    $operand = $condition['operand_2'];
                    $email = isset($operand['extra_options']) && $operand['extra_options'] === 'current_user_email';
                    $identity = $email || $operand['value'] === 'current_user';
                    if ($identity && ($condition['operator'] !== '='
                        || !in_array($condition['operand_1']['data_type'], $email ? ['string', 'text'] : ['number', 'string', 'text'], true))) {
                        return $invalid;
                    }
                    $transformed = $filter->get_transformed_filters([['conditions' => [$condition]]]);
                    if (count($transformed) !== 1 || !in_array($transformed[0]['operand_1'], $columns, true)
                        || $mysql->convert_conditions_to_sql_string($transformed, $table_name) === '') {
                        return $invalid;
                    }
                    $storage_type = isset($storage_types[$transformed[0]['operand_1']]) ? strtolower($storage_types[$transformed[0]['operand_1']]) : '';
                    // MySQL otherwise coerces a string email to zero against a numeric column.
                    if (($email && !preg_match('/^(?:var)?char|^(?:tiny|medium|long)?text/', $storage_type))
                        || ($identity && $condition['operand_1']['data_type'] === 'number'
                            && !preg_match('/^(?:tinyint|smallint|mediumint|int|bigint|decimal|numeric|float|double|real|bit)\b/', $storage_type))) {
                        return $invalid;
                    }
                    $conditions[] = $transformed[0];
                }
            }
            return $conditions;
        }

        public function can_edit_record($record, $table_meta, $record_edit_access, $current_user = null, $current_user_id = null)
        {
            // Allow all records
            if ($record_edit_access == 'all_records') {
                return true;
            }
            
            // Check email-based access
            if ($record_edit_access == 'email_column_match') {
                return $this->can_edit_record_by_email($record, $table_meta, $current_user);
            }
            
            // Check author-based access (own records)
            $created_by = isset($record->author_id) ? $record->author_id : 0;
            if ($current_user_id === null) {
                $current_user_id = get_current_user_id();
            }
            if ($record_edit_access == 'own_records' && $created_by == $current_user_id) {
                return true;
            }
            
            return false;
        }
        
        public function can_edit_record_by_email($record, $table_meta, $current_user = null)
        {
            $access_control = isset($table_meta['options']['access_control']) ? $table_meta['options']['access_control'] : [];
            $email_column_id = isset($access_control['email_column_for_row_access']) ? $access_control['email_column_for_row_access'] : null;
            
            // If no email column configured, deny access
            if ($email_column_id === null || $email_column_id === '') {
                error_log('Tablesome Security: Email column match enabled but no email column configured');
                return false;
            }
            
            // Get current user's email (use cached user if provided)
            if ($current_user === null) {
                $current_user = wp_get_current_user();
            }
            if (!$current_user || !$current_user->user_email) {
                error_log('Tablesome Security: No current user or email found');
                return false;
            }
            $user_email = strtolower(trim($current_user->user_email));
            
            // Get email value from record
            $column_key = 'column_' . $email_column_id;
            $record_email = isset($record->$column_key) ? $record->$column_key : '';
            $record_email = strtolower(trim($record_email));
            
            // Check if emails match
            if ($user_email === $record_email) {
                return true;
            }
            
            // Log failed access attempt
            error_log('Tablesome Security: Email mismatch - User: ' . $user_email . ' vs Record: ' . $record_email);
            return false;
        }

        public function can_delete_record($record, $table_meta, $permissions, $current_user = null, $current_user_id = null)
        {
            $can_delete_own_records = isset($permissions['can_delete_own_records']) ? $permissions['can_delete_own_records'] : false;
            if (!$can_delete_own_records) {
                return false;
            }
            
            // Get record edit access mode
            $access_control = isset($table_meta['options']['access_control']) ? $table_meta['options']['access_control'] : [];
            $record_edit_access = isset($access_control['record_edit_access']) ? $access_control['record_edit_access'] : '';
            
            // Allow deletion of all records
            if ($record_edit_access === 'all_records') {
                return true;
            }
            
            // Check email-based access
            if ($record_edit_access === 'email_column_match') {
                return $this->can_edit_record_by_email($record, $table_meta, $current_user);
            }
            
            // Check author-based access (own records)
            $created_by = isset($record->author_id) ? $record->author_id : 0;
            if ($current_user_id === null) {
                $current_user_id = get_current_user_id();
            }
            if ($record_edit_access === 'own_records' && $created_by == $current_user_id) {
                return true;
            }
            
            return false;
        }

        // public function get_dummy_data()
        // {
        //     $file_path = TABLESOME_PATH . "includes/data/dummy/frontend-editing-dummy.json";
        //     $dummydata = get_data_from_json_file('', $file_path);
        //     // error_log('$dummydata : ' . print_r($dummydata, true));

        //     return $dummydata;
        // }
    } // end class
}
