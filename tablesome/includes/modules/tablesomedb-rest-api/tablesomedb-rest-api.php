<?php

namespace Tablesome\Includes\Modules\TablesomeDB_Rest_Api;

use Tablesome\Includes\Modules\Datatable\Datatable;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

if (!class_exists('\Tablesome\Includes\Modules\TablesomeDB_Rest_Api\TablesomeDB_Rest_Api')) {
    class TablesomeDB_Rest_Api
    {
        public $tablesome_db;
        public $workflow_library;
        public $response;
        public $datatable;

        public function __construct()
        {
            $this->datatable = new \Tablesome\Includes\Modules\Datatable\Datatable();
            $this->tablesome_db = new \Tablesome\Includes\Modules\TablesomeDB\TablesomeDB();
        }

        public function init()
        {
            $namespece = 'tablesome/v1';

            /** All REST-API Routes */
            $routes_controller = new \Tablesome\Includes\Modules\TablesomeDB_Rest_Api\Routes();
            $routes = $routes_controller->get_routes();

            foreach ($routes as $route) {
                /** Register the REST route */
                \register_rest_route($namespece, $route['url'], $route['args']);
            }
        }

        public function api_backend_permission()
        {
            $can = \current_user_can('manage_options');
            // error_log('api_backend_permission() can: ' . $can);
            if ($can) {
                return true;
            }
            $error_code = "UNAUTHORIZED";
            return $this->get_rest_error($error_code);
        }
        
        public function api_nonce_check($request)
        {
            $params = $request->get_params();
            $nonce = isset($params['client_wp_nonce']) ? $params['client_wp_nonce'] : '';

            $stored_nonce = get_transient('tablesome_workflow_nonce');

            if (!empty($nonce) && $stored_nonce == $nonce) {
                // Single-use: invalidate immediately so the same redirect
                // URL cannot be replayed within the transient TTL.
                delete_transient('tablesome_workflow_nonce');
                return true;
            }
            $error_code = "UNAUTHORIZED";
            return $this->get_rest_error($error_code);
        }
        
        public function api_access_permission()
        {
            $debug_enabled = defined('TABLESOME_DEBUG_LARGE_TABLES') && TABLESOME_DEBUG_LARGE_TABLES === true;

            // A REST nonce is CSRF protection, not proof of an authenticated user.
            $user_id = \get_current_user_id();
            if ($user_id > 0) {
                return true;
            }

            // Debug logging - only when explicitly enabled
            if ($debug_enabled) {
                error_log('=== api_access_permission() - All authentication methods failed ===');
                error_log('REQUEST_METHOD: ' . (isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'N/A'));
                error_log('REQUEST_URI: ' . (isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : 'N/A'));
            }

            $error_code = "UNAUTHORIZED";
            return $this->get_rest_error($error_code);
        }

        /**
         * Permission callback for REST API endpoints that read table data.
         * Requires admin-level access (manage_options capability) to prevent
         * unauthorized access to sensitive table data like email logs.
         *
         * @return bool|\WP_Error True if user has permission, WP_Error otherwise
         */
        public function api_table_read_permission()
        {
            // Require admin-level access for reading table data via REST API
            if (!\current_user_can('manage_options')) {
                $error_code = "UNAUTHORIZED";
                return $this->get_rest_error($error_code);
            }
            return true;
        }

        /**
         * Permission callback for the table export endpoint.
         *
         * Security model:
         *  - If public export is enabled for a table (allow_public_export = true),
         *    anyone may export it (including unauthenticated users).
         *  - If public export is disabled:
         *      - Only Editors/Admins (edit_others_posts / manage_options) may export.
         *      - Contributors and lower roles are blocked, even on their own tables.
         *
         * This ensures that the REST export endpoint is restricted to privileged
         * backend roles while the frontend export button can continue to use
         * client-side XLSX based on UI permissions.
         *
         * @param \WP_REST_Request $request
         * @return bool|\WP_Error
         */
        public function api_table_export_permission($request)
        {
            $table_id = intval($request->get_param('table_id'));

            if (!$table_id) {
                $error_code = 'REQUIRED_POST_ID';
                return $this->get_rest_error($error_code);
            }

            $post = \get_post($table_id);
            if (!$post || $post->post_type !== TABLESOME_CPT) {
                $error_code = 'INVALID_POST';
                return $this->get_rest_error($error_code);
            }

            $table_meta = \get_tablesome_data($table_id);
            $access_control = isset($table_meta['options']['access_control']) ? $table_meta['options']['access_control'] : [];
            $allow_public_export = isset($access_control['allow_public_export']) ? $access_control['allow_public_export'] : false;

            $access_controller = new \Tablesome\Components\TablesomeDB\Access_Controller();
            $scoped = $access_controller->scope_private_view_query(['table_id' => $table_id]);
            if (\is_wp_error($scoped)) {
                return $scoped;
            }

            // When public export is enabled, allow anyone permitted by the saved read policy.
            if ($allow_public_export) {
                return true;
            }

            // When public export is disabled, only Editors/Admins are allowed.
            $can_edit_others_posts = \current_user_can('edit_others_posts');
            $can_manage_options = \current_user_can('manage_options');

            if ($can_manage_options || $can_edit_others_posts) {
                return true;
            }

            $error_code = 'UNAUTHORIZED';
            return $this->get_rest_error($error_code);
        }

        /**
         * Build a REST error with an explicit HTTP status.
         *
         * WordPress defaults permission callback errors without status metadata
         * to HTTP 500, which incorrectly represents an authorization denial as
         * a server failure.
         *
         * @param string $error_code The Tablesome REST error code.
         * @return \WP_Error
         */
        private function get_rest_error($error_code)
        {
            return new \WP_Error(
                $error_code,
                $this->get_error_message($error_code),
                array('status' => $this->get_http_status_for_error($error_code))
            );
        }

        public function get_error_message($error_code)
        {
            $messages = array(
                'UNAUTHORIZED' => "You don't have an permission to access this resource",
                'REQUIRED_POST_ID' => "Required, Tablesome table ID ",
                'INVALID_POST' => "Invalid, Tablesome post",
                'REQUIRED_RECORD_IDS' => "Required, Tablesome table record IDs",
                'INVALID_RECORD_IDS' => "Invalid, Tablesome table record IDs",
                'UNABLE_TO_CREATE' => "Unable to create a post.",
                'SCHEMA_ENSURE_FAILED' => "Could not prepare the table storage schema.",
            );

            $message = isset($messages[$error_code]) ? $messages[$error_code] : 'Something Went Wrong, try later';
            return $message;
        }

        /**
         * Map error codes to appropriate HTTP status codes
         *
         * @param string $error_code The error code
         * @return int HTTP status code
         */
        public function get_http_status_for_error($error_code)
        {
            $status_map = array(
                'UNAUTHORIZED' => 403,        // Forbidden - user doesn't have permission
                'REQUIRED_POST_ID' => 400,    // Bad Request - missing required parameter
                'INVALID_POST' => 404,        // Not Found - resource doesn't exist
                'REQUIRED_RECORD_IDS' => 400, // Bad Request - missing required parameter
                'INVALID_RECORD_IDS' => 400,  // Bad Request - malformed record id
                'UNABLE_TO_CREATE' => 500,    // Internal Server Error - server-side failure
                'INVALID_RESPONSE' => 500,    // Internal Server Error - invalid response format
                'SCHEMA_ENSURE_FAILED' => 500, // Internal Server Error - CREATE/ALTER failed
            );

            return isset($status_map[$error_code]) ? $status_map[$error_code] : 400; // Default to 400 for validation errors
        }

        public function is_admin_user()
        {
            if (\current_user_can('manage_options')) {
                return true;
            }
            return false;
        }

        /** Title, columns and settings of an existing table (Settings::save() keeps sort and triggers admin-only). */
        private function can_change_table_settings()
        {
            return \current_user_can('manage_options') || \current_user_can('edit_others_posts');
        }

        public function get_params($params)
        {
            // $params = $request->get_params();
            $params['table_id'] = isset($params['table_id']) ? intval($params['table_id']) : 0;
            $params['columns'] = isset($params['columns']) ? $params['columns'] : [];
            $params['last_column_id'] = isset($params['last_column_id']) ? intval($params['last_column_id']) : 0;
            $params['triggers'] = isset($params['triggers']) ? $params['triggers'] : [];
            $params['editorState'] = isset($params['editorState']) ? $params['editorState'] : [];
            $params['display'] = isset($params['display']) ? $params['display'] : [];
            $params['style'] = isset($params['style']) ? $params['style'] : [];
            $params['access_control'] = isset($params['access_control']) ? $params['access_control'] : [];
            $params['mode'] = isset($params['mode']) ? $params['mode'] : '';
            $params['records_updated'] = isset($params['records_updated']) ? $params['records_updated'] : [];
            $params['records_deleted'] = isset($params['records_deleted']) ? $params['records_deleted'] : [];
            $params['records_inserted'] = isset($params['records_inserted']) ? $params['records_inserted'] : [];
            $params['origin_location'] = isset($params['origin_location']) ? $params['origin_location'] : 'backend';

            // error_log('params : ' . print_r($params, true));

            // $filters = new \Tablesome\Includes\Filters();
            // $params = $filters->sanitizing_the_array_values($params);

            $params = $this->get_sanitized_params($params);

            return $params;
        }

        public function get_sanitized_params($params)
        {
            $params['records_updated'] = $this->get_sanitized_records($params['records_updated']);
            $params['records_deleted'] = $this->get_sanitized_records($params['records_deleted']);
            $params['records_inserted'] = $this->get_sanitized_records($params['records_inserted']);

            return $params;
        }

        public function get_sanitized_records($records_updated = [])
        {
            if (empty($records_updated)) {
                return $records_updated;
            }

            foreach ($records_updated as $key => $value) {

                $content = isset($value['content']) ? $value['content'] : [];
                foreach ($content as $key2 => $cell) {
                    $type = isset($cell['type']) ? $cell['type'] : 'text';

                    if (isset($records_updated[$key]['content'][$key2]['value'])) {
                        $records_updated[$key]['content'][$key2]['value'] = $this->sanitize_by_type($type, $value);
                    }
                    if (isset($records_updated[$key]['content'][$key2]['html'])) {
                        $records_updated[$key]['content'][$key2]['html'] = $this->sanitize_by_type('html', $value);
                    }
                }
            }

            return $records_updated;

        }

        public function sanitize_by_type($type, $content)
        {
            if ($type == 'text') {
                return \sanitize_text_field($content);
            } else if ($type == 'html') {
                return \tablesome_wp_kses($content);
            } else if ($type == 'number') {
                return intval($content);
            } else {
                return \tablesome_wp_kses($content);
            }

        }

        public function get_param_rules()
        {

            $rules = [
                'column' => [
                    'id' => 'number',
                    'name' => 'string',
                    'type' => 'string',
                    'show_time' => 'number',
                    'index' => 'number',
                ],
                'record' => [
                    'record_id' => 'number',
                    'rank_order' => 'string',
                    'content' => 'cell',
                    'cell' => [
                        'type' => 'string',
                        'html' => 'html',
                        'value' => '',
                        'column_id' => 'number',
                    ],

                ],

            ];
            return $rules;

        }

        public function dispatch_mixpanel_event($params, $response_status = null)
        {

            $event_params = [];
            // error_log('dispatch_mixpanel_event() params[triggers] : ' . print_r($params['triggers'], true));

            if (!empty($params['triggers'])) {
                $event_params = $this->get_triggers_and_actions($params['triggers'], $event_params);
                // error_log('dispatch_mixpanel_event() event_params : ' . print_r($event_params, true));
            }

            // error_log('dispatch_mixpanel_event() params : ' . print_r($params, true));
            $event_params = $this->update_records_count($params, $event_params);
            $event_params = $this->update_columns($params, $event_params);
            $event_params = $this->update_editor_settings($params, $event_params);
            $event_params = $this->update_display_settings($params, $event_params);
            $event_params = $this->update_style_settings($params, $event_params);

            $event_params['table_id'] = isset($params['table_id']) ? $params['table_id'] : 0;
            $event_params['mode'] = isset($params['mode']) ? $params['mode'] : '';
            $event_params['triggers_count'] = $this->count_items($params, 'triggers');
            $event_params['columns_count'] = $this->count_items($params, 'columns');

            $event_params['update_type'] = isset($params['update_type']) ? $params['update_type'] : 'edit';
            $event_params['origin_location'] = isset($params['origin_location']) ? $params['origin_location'] : 'backend';
            // Send Response
            if ($response_status !== null) {
                $event_params['response_status'] = (string) $response_status;
            } else {
                $event_params['response_status'] = isset($this->response['status']) ? $this->response['status'] : '';
            }
            $dispatcher = new \Tablesome\Includes\Tracking\Dispatcher_Mixpanel();

            $dispatcher->send_single_event('tablesome_table_save', $event_params);

            // error_log('dispatch_mixpanel_event() event_params : ' . print_r($event_params, true));
        }

        /**
         * Queue Mixpanel dispatch when running inside a Sheets publication lock, or dispatch immediately otherwise.
         *
         * @param array<string, mixed>                  $params
         * @param string|null                           $response_status
         * @param array<int, array<string, mixed>>|null $pending_telemetry
         * @return void
         */
        private function record_or_dispatch_mixpanel_event($params, $response_status = null, ?array &$pending_telemetry = null)
        {
            $resolved_status = $response_status !== null
                ? (string) $response_status
                : (isset($this->response['status']) ? (string) $this->response['status'] : '');

            if ($pending_telemetry !== null) {
                $pending_telemetry[] = array(
                    'params' => $params,
                    'response_status' => $resolved_status,
                );
                return;
            }

            $this->dispatch_mixpanel_event($params, $resolved_status);
        }

        /**
         * Flush deferred Mixpanel events after releasing the Sheets publication lock.
         *
         * @param array<int, array<string, mixed>> $pending_telemetry
         * @return void
         */
        private function flush_pending_mixpanel_events(array $pending_telemetry)
        {
            foreach ($pending_telemetry as $event) {
                $this->dispatch_mixpanel_event($event['params'], $event['response_status']);
            }
        }

        /**
         * Populate triggers from stored postmeta when omitted on record-only saves so triggers_count stays accurate.
         *
         * @param array<string, mixed> $params
         * @param bool                 $when_empty
         * @return array<string, mixed>
         */
        private function populate_existing_triggers(array $params, $when_empty = false)
        {
            $should_populate = $when_empty
                ? empty($params['triggers'])
                : !array_key_exists('triggers', $params);
            if (!$should_populate) {
                return $params;
            }

            $table_id = isset($params['table_id']) ? (int) $params['table_id'] : 0;
            if ($table_id <= 0 || !function_exists('get_tablesome_table_triggers')) {
                return $params;
            }

            $existing_triggers = \get_tablesome_table_triggers($table_id);
            $params['triggers'] = is_array($existing_triggers) ? $existing_triggers : array();
            return $params;
        }

        /**
         * Identify post-auth persistence/schema failures that should emit failed tablesome_table_save telemetry (excluding 403 auth denials).
         *
         * @param \WP_Error $error
         * @return bool
         */
        private function is_persistence_failure_error(\WP_Error $error)
        {
            $code = (string) $error->get_error_code();
            if ($code === 'UNAUTHORIZED') {
                return false;
            }

            $data = $error->get_error_data();
            if (is_array($data) && isset($data['status']) && (int) $data['status'] === 403) {
                return false;
            }

            return in_array($code, array(
                'SCHEMA_ENSURE_FAILED',
                'TABLE_METADATA_SAVE_FAILED',
                'TABLE_TRIGGERS_SAVE_FAILED',
                'SCHEMA_RESET_FAILED',
                'SCHEMA_CLEANUP_FAILED',
                'INSERT_FAILED',
                'UPDATE_FAILED',
                'DELETE_FAILED',
                'RECORDS_UNAVAILABLE',
            ), true);
        }

        public function count_items($params, $key)
        {
            $count = 0;
            if (isset($params[$key]) && !empty($params[$key])) {
                $count = count($params[$key]);
            }
            return $count;
        }

        public function update_style_settings($params, $event_params)
        {
            $event_params['style'] = isset($params['style']) ? $params['style'] : [];
            return $event_params;
        }

        public function update_display_settings($params, $event_params)
        {
            $event_params['display'] = isset($params['display']) ? $params['display'] : [];
            return $event_params;
        }

        public function update_editor_settings($params, $event_params)
        {
            $event_params['access_control'] = isset($params['access_control']) ? $params['access_control'] : [];
            return $event_params;
        }

        public function update_columns($params, $event_params)
        {
            // $event_params['columns_count'] = $this->count_items($params, 'columns');
            // $event_params['columns'] = $params['columns'];

            if (!isset($event_params['columns']) || empty($event_params['columns'])) {
                return $event_params;
            }

            foreach ($params['columns'] as $key => $column) {
                $format = isset($column['format']) ? $column['format'] : 'text';
                if (!isset($event_params['columns'][$format])) {
                    $event_params['columns'][$format] = 1;
                } else {
                    $event_params['columns'][$format] += 1;
                }

            }

            return $event_params;
        }

        public function update_records_count($params, $event_params)
        {
            $records_data = isset($params['recordsData']) && is_array($params['recordsData']) ? $params['recordsData'] : $params;
            $event_params['records_updated_count'] = isset($records_data['records_updated']) && is_array($records_data['records_updated']) ? count($records_data['records_updated']) : 0;
            $event_params['records_deleted_count'] = isset($records_data['records_deleted']) && is_array($records_data['records_deleted']) ? count($records_data['records_deleted']) : 0;
            $event_params['records_inserted_count'] = isset($records_data['records_inserted']) && is_array($records_data['records_inserted']) ? count($records_data['records_inserted']) : 0;

            $event_params['records_count'] = $event_params['records_updated_count'] + $event_params['records_deleted_count'] + $event_params['records_inserted_count'];

            return $event_params;
        }

        public function get_triggers_and_actions($triggers, $event_params)
        {
            $event_params['triggers'] = [];
            $event_params['actions'] = [];
            // $workflow_library = new \Tablesome\Includes\Workflow\Library();

            if (!isset($triggers) || empty($triggers)) {
                return $event_params;
            }

            $this->workflow_library = \get_tablesome_workflow_library();

            // error_log('get_triggers_and_actions() $triggers : ' . print_r($triggers, true));

            if (isset($triggers) && !empty($triggers) && is_array($triggers)) {

                foreach ($triggers as $trigger) {

                    if (empty($trigger) || !is_array($trigger) || !isset($trigger['trigger_id'])) {
                        continue;
                    }
                    $trigger_id = $trigger['trigger_id'];
                    $trigger_name = $this->workflow_library->get_trigger_name($trigger_id);

                    if (!isset($event_params['triggers'][$trigger_name])) {
                        $event_params['triggers'][$trigger_name] = 1;
                    } else {
                        $event_params['triggers'][$trigger_name]++;
                    }

                    if (!isset($trigger['actions']) || empty($trigger['actions'])) {
                        continue;
                    }

                    foreach ($trigger['actions'] as $action) {
                        if (!is_array($action) || !isset($action['action_id'])) {
                            continue;
                        }
                        $action_id = $action['action_id'];
                        $action_name = $this->workflow_library->get_action_name($action_id);
                        // $event_params['action_names'][] = $action_name;
                        if (!isset($event_params['actions'][$action_name])) {
                            $event_params['actions'][$action_name] = [];
                        }
                        if (!isset($event_params['actions'][$action_name]['count'])) {
                            $event_params['actions'][$action_name]['count'] = 1;
                        } else {
                            $event_params['actions'][$action_name]['count']++;
                        }

                        if ($action['action_id'] == 1) {
                            $event_params['actions'][$action_name]['autodetect_enabled'] = isset($action['autodetect_enabled']) ? $action['autodetect_enabled'] : false;
                            $event_params['actions'][$action_name]['enable_duplication_prevention'] = isset($action['enable_duplication_prevention']) ? $action['enable_duplication_prevention'] : false;
                            $event_params['actions'][$action_name]['enable_submission_limit'] = isset($action['enable_submission_limit']) ? $action['enable_submission_limit'] : false;
                        }
                    }
                }
            }

            return $event_params;
        }

        /* Replacement for create_or_update_table() */
        public function save_table_rest($request)
        {
            $params = $request->get_params();
            $params = $this->get_params($params);
            return $this->save_table($params);
        }

        public function save_table($params)
        {
            $table_id = $params['table_id'];
            if (!$table_id || (!isset($params['sheet_schema']) && !Datatable::is_sheet_table($table_id))) {
                return $this->save_table_data($params);
            }

            $access = new \Tablesome\Components\TablesomeDB\Access_Controller();
            if (!$access->can_manage_table($table_id)) {
                return $this->get_rest_error('UNAUTHORIZED');
            }
            $pending_telemetry = array();
            $response = $this->datatable->with_published_sheet($table_id, function () use ($params, $table_id, &$pending_telemetry) {
                if (!Datatable::is_sheet_table($table_id) || !$this->matches_sheet_publication($params, $table_id)) {
                    return Datatable::sheet_changed();
                }
                return $this->save_table_data($params, $pending_telemetry);
            });
            $this->flush_pending_mixpanel_events($pending_telemetry);
            return $response;
        }

        private function matches_sheet_publication(array $body, $table_id)
        {
            $data = \get_tablesome_data($table_id);
            return ($body['sheet_generation'] ?? null) === ($data['meta']['sheet_generation'] ?? '')
                && ($body['sheet_schema'] ?? null) === Datatable::sheet_schema((array) ($data['columns'] ?? []));
        }

        private function save_table_data($params, ?array &$pending_telemetry = null)
        {
            // Debug logging - only enable with TABLESOME_DEBUG_LARGE_TABLES constant
            if (defined('TABLESOME_DEBUG_LARGE_TABLES') && TABLESOME_DEBUG_LARGE_TABLES === true) {
                error_log('=== save_table() called ===');
                error_log('Current user ID: ' . \get_current_user_id());
                error_log('Mode: ' . (isset($params['mode']) ? $params['mode'] : 'N/A'));
                error_log('Origin location: ' . (isset($params['origin_location']) ? $params['origin_location'] : 'N/A'));
                error_log('Table ID: ' . (isset($params['table_id']) ? $params['table_id'] : 'N/A'));
            }

            $is_rest_backend = (defined('REST_REQUEST') && REST_REQUEST);
            $should_create_table = ($params['mode'] == 'editor' || \is_admin()) && ($params['origin_location'] == 'backend');

            if ($params['origin_location'] == 'import') {
                $should_create_table = true;
            }

            // Can user create a table
            // $access_info = $this->check_table_access($post);

            // if (!$this->is_admin_user()) {
            //     // $error_code = "UNAUTHORIZED";
            //     // return new \WP_Error($error_code, $this->get_error_message($error_code));

            //     $this->response = array(
            //         'status' => 'failed',
            //         'message' => $this->get_error_message('UNAUTHORIZED'),
            //     );
            //     return $this->send_response($params);

            // }

            // error_log('save_table() $should_create_table : ' . $should_create_table);
            // error_log('save_table() $is_admin : ' . is_admin());
            // error_log('save_table() $mode : ' . $params['mode']);
            // error_log('save_table() $is_rest_backend : ' . $is_rest_backend);

            if (isset($params['origin_location']) && !isset($params['recordsData']['origin_location'])) {
                $params['recordsData']['origin_location'] = $params['origin_location'];
            }
            $params['recordsData']['table_id'] = $params['table_id'];

            $settings = null;
            // Backend / Admin Area only
            if ($should_create_table) {
                // Creating/importing tables requires admin permission; saving an existing table requires managing it
                $is_new_table = empty($params['table_id']);
                $access_controller = new \Tablesome\Components\TablesomeDB\Access_Controller();
                $can_save_table = $is_new_table ? $this->is_admin_user() : $access_controller->can_manage_table($params['table_id']);
                if (!$can_save_table) {
                    $this->response = array(
                        'status' => 'failed',
                        'error_code' => 'UNAUTHORIZED',
                        'message' => $this->get_error_message('UNAUTHORIZED'),
                    );
                    return $this->send_response($params, $pending_telemetry);
                }

                // Table access is verified above, so the CPT page and imports get backend record authority.
                if (empty($params['recordsData']['mode'])) {
                    $params['recordsData']['mode'] = 'editor';
                }

                // A denied recordsData must not leave a new or renamed post or saved settings behind.
                $records_authorization = $this->authorize_records_data($params['recordsData'], $is_new_table);
                if (\is_wp_error($records_authorization)) {
                    return $records_authorization;
                }

                $can_save_settings = $is_new_table || $this->can_change_table_settings();
                if ($can_save_settings && !empty($params['columns']) && is_array($params['columns'])) {
                    $helpers = new \Tablesome\Includes\Helpers();
                    $pending = $helpers->get_IDed_columns(\get_tablesome_data($params['table_id']), [
                        'columns' => $params['columns'],
                        'meta' => ['last_column_id' => $params['last_column_id'] ?? 0],
                    ]);
                    $valid_links = $this->validate_record_links($params['recordsData'], $pending['columns']);
                    if (\is_wp_error($valid_links)) {
                        return $valid_links;
                    }
                }

                // A table owner without edit_others_posts changes only the records of the table.
                if ($can_save_settings) {
                    // Create a WordPress post of tablesome's post_type (if not update)
                    $params = $this->create_cpt_post($params);
                    $params['update_type'] = 'create';

                    if ($params['table_id'] == 0 || empty($params['table_id'])) {
                        return $this->send_response($params, $pending_telemetry);
                    }

                    // Prepare settings in memory until the schema can support them.
                    $settings = $params;
                } else {
                    $params['update_type'] = 'edit';
                }
            } else {
                // Updating existing table - check ownership and access control
                $params['update_type'] = 'edit';
                
                // Security: Check permissions when updating table structure (columns/settings)
                // For frontend mode: Check access control settings first
                // For backend/editor mode: Check ownership
                // Record-only updates are handled separately in update_table_records()
                $has_columns_update = isset($params['columns']) && !empty($params['columns']);
                $has_settings_update = isset($params['access_control']) || isset($params['display']) || isset($params['style']);
                
                // Only perform authorization check if columns or settings are being modified
                // Note: Frontend always sends these, but we still need to check permissions
                if (($has_columns_update || $has_settings_update) && !empty($params['table_id'])) {
                    $post = \get_post($params['table_id']);
                    if ($post) {
                        $mode = isset($params['mode']) ? $params['mode'] : '';
                        $origin_location = isset($params['origin_location']) ? $params['origin_location'] : '';
                        // Frontend mode: origin_location is 'frontend' (mode can be 'read-only', 'frontend', etc.)
                        $is_frontend_mode = ($origin_location == 'frontend');
                        // Editor/backend mode: mode is 'editor' or origin_location is 'backend'
                        $is_editor_mode = ($mode == 'editor' || $origin_location == 'backend');
                        
                        $current_user_id = \get_current_user_id();
                        $can_edit_others_posts = \current_user_can('edit_others_posts');
                        // Security: Verify user is authenticated before checking ownership (prevent 0 == 0 bypass)
                        $is_table_owner = ($current_user_id > 0 && $post->post_author == $current_user_id);
                        
                        // For backend/editor mode: Require ownership or edit_others_posts capability
                        if ($is_editor_mode) {
                            if (!$can_edit_others_posts && !$is_table_owner) {
                                error_log('Blocked: User ' . $current_user_id . ' cannot modify table structure for table ' . $params['table_id'] . ' (editor mode)');
                                $error_code = "UNAUTHORIZED";
                                return new \WP_Error($error_code, $this->get_error_message($error_code), array('status' => 403));
                            }
                        }
                        // For frontend mode: Check access control settings
                        elseif ($is_frontend_mode) {
                            // For frontend mode, check access control permissions first
                            // Frontend always sends columns, access_control, display, style in requests
                            // So we check if access control allows editing - if yes, permit the request
                            // The actual validation of what can be modified happens in the save logic
                            
                            // Allow if user owns the table or has edit_others_posts capability
                            if ($can_edit_others_posts || $is_table_owner) {
                                // Owner/admin can update - no further checks needed
                            } else {
                                // Non-owner: Check access control permissions
                                $table_meta = \get_tablesome_data($params['table_id']);
                                if (empty($table_meta)) {
                                    error_log('Warning: Could not load table meta for table ' . $params['table_id']);
                                }
                                $access_controller = new \Tablesome\Components\TablesomeDB\Access_Controller();
                                $permissions = $access_controller->get_permissions($table_meta);
                                
                                // If access control allows frontend editing, permit the request
                                // The access control system and record/column save logic will handle
                                // validation of which columns/rows can actually be modified
                                if (!$permissions['can_edit']) {
                                    error_log('Blocked: User ' . $current_user_id . ' does not have frontend editing permission for table ' . $params['table_id'] . '. can_edit: ' . ($permissions['can_edit'] ? 'true' : 'false'));
                                    $error_code = "UNAUTHORIZED";
                                    return new \WP_Error($error_code, $this->get_error_message($error_code), array('status' => 403));
                                }
                                
                                // Note: Settings (access_control, display, style) modifications from frontend
                                // are handled by the settings save logic which respects access control
                                // Column modifications are validated against editable_columns in the save logic
                                // Record modifications are validated in update_table_records()
                            }
                        }
                        // For other modes or if not frontend/editor: Require ownership or edit_others_posts
                        else {
                            if (!$can_edit_others_posts && !$is_table_owner) {
                                error_log('Blocked: User ' . $current_user_id . ' cannot modify table structure for table ' . $params['table_id']);
                                $error_code = "UNAUTHORIZED";
                                return new \WP_Error($error_code, $this->get_error_message($error_code), array('status' => 403));
                            }
                        }
                    }
                }
            }

            // CRUD Records (update table records)
            if ($settings === null) {
                $params = $this->populate_existing_triggers($params, true);
            }
            $params['recordsData']['table_id'] = $params['table_id'];
            $update_result = $this->update_table_records($params['recordsData'], $settings);

            // Handle WP_Error from update_table_records
            if (\is_wp_error($update_result)) {
                if ($this->is_persistence_failure_error($update_result)) {
                    $this->record_or_dispatch_mixpanel_event($params, 'failed', $pending_telemetry);
                }
                return $update_result; // Return WP_Error directly for REST API to handle
            }
            
            $this->response = $update_result;

            // error_log('save_table() $params[recordsData] : ' . print_r($params['recordsData'], true));
            // error_log('save_table() $this->response : ' . print_r($this->response, true));

            return $this->send_response($params, $pending_telemetry);
        }

        /**
         * Authorize save_table()'s nested recordsData before the table post or its settings are written.
         *
         * @return true|\WP_Error
         */
        private function authorize_records_data($records_data, $is_new_table)
        {
            if (!$is_new_table) {
                $prepared = $this->prepare_records_request($records_data);
                return \is_wp_error($prepared) ? $prepared : true;
            }

            // A new table has no rows or settings yet: its records need the creator's backend authority.
            $valid_record_ids = $this->validate_record_ids($records_data);
            if (\is_wp_error($valid_record_ids)) {
                return $valid_record_ids;
            }
            $origin_location = isset($records_data['origin_location']) ? $records_data['origin_location'] : '';
            if ($records_data['mode'] !== 'editor' || $origin_location === 'frontend') {
                return $this->get_rest_error('UNAUTHORIZED');
            }
            return true;
        }

        public function send_response($params, ?array &$pending_telemetry = null)
        {
            // Handle WP_Error
            if (\is_wp_error($this->response)) {
                return $this->response; // Return WP_Error directly for REST API to handle
            }
            
            // Ensure response is an array
            if (!is_array($this->response)) {
                $this->response = array(
                    'status' => 'failed',
                    'error_code' => 'INVALID_RESPONSE',
                    'message' => 'Invalid response format',
                );
            }
            
            if (isset($this->response['status']) && $this->response['status'] == 'success') {
                $this->response['message'] = 'Table saved successfully';
            }

            // error_log('response: ' . print_r($this->response, true));

            // Dispatch to Mixpanel (skip 403 authorization denials)
            $is_unauthorized = isset($this->response['error_code']) && $this->response['error_code'] === 'UNAUTHORIZED';
            if (!$is_unauthorized) {
                $this->record_or_dispatch_mixpanel_event($params, null, $pending_telemetry);
            }
            
            // Return proper HTTP status code based on response status
            $response = \rest_ensure_response($this->response);
            if (isset($this->response['status']) && $this->response['status'] == 'failed') {
                // Check if status code is explicitly provided in response
                $http_status = null;
                if (isset($this->response['http_status'])) {
                    $http_status = intval($this->response['http_status']);
                } elseif (isset($this->response['status_code'])) {
                    $http_status = intval($this->response['status_code']);
                } elseif (isset($this->response['error_code'])) {
                    // Map error code to appropriate HTTP status
                    $http_status = $this->get_http_status_for_error($this->response['error_code']);
                } else {
                    // Default to 400 (Bad Request) for general failures
                    // This is more appropriate than 403, as 403 should be reserved for authorization failures
                    $http_status = 400;
                }
                $response->set_status($http_status);
            }
            return $response;
        }

        public function create_cpt_post($params)
        {
            // error_log('create_cpt_post() $params : ' . print_r($params, true));

            $table_title = 'Untitled Table';
            if (isset($params['table_title']) && !empty($params['table_title'])) {
                $table_title = isset($params['table_title']) ? $params['table_title'] : \get_the_title($params['table_id']);
            }

            $post_data = array(
                'post_title' => $table_title,
                'post_type' => TABLESOME_CPT,
                'post_content' => isset($params['content']) ? $params['content'] : '',
                'post_status' => isset($params['table_status']) ? $params['table_status'] : 'publish',
            );

            // Only users who may publish change the status of a table.
            if (!\current_user_can('publish_posts')) {
                $current_status = !empty($params['table_id']) ? \get_post_status($params['table_id']) : false;
                $post_data['post_status'] = $current_status ? $current_status : 'draft';
            }

            // Retain 'private' status if the table is already private

            // error_log('create_cpt_post table_id: ' . $params['table_id']);
            // if (isset($params['table_id']) && $params['table_id'] > 0) {
            //     // $post_data['post_status'] = 'private';
            //     $post = \get_post($params['table_id']);
            //     // error_log('create_cpt_post post: ' . print_r($post, true));
            //     if ($post->post_status == 'private') {
            //         $post_data['post_status'] = 'private';
            //     }
            // }

            $params['table_id'] = $this->datatable->post->save($params['table_id'], $post_data);

            // error_log('create_cpt_post table_id: ' . $params['table_id']);

            if (empty($params['table_id'])) {
                $this->response = array(
                    'status' => 'failed',
                    'error_code' => 'UNABLE_TO_CREATE',
                    'message' => $this->get_error_message('UNABLE_TO_CREATE'),
                );
                // return rest_ensure_response($response);
            } else {
                $this->response = array(
                    'status' => 'success',
                    'message' => 'Table created successfully',
                    'table_id' => $params['table_id'],
                );
            }

            return $params;
        }

        public function get_tables($request)
        {
            // Defense-in-depth: Require admin-level access for reading table data via REST API
            if (!\current_user_can('manage_options')) {
                $error_code = "UNAUTHORIZED";
                return new \WP_Error(
                    $error_code,
                    $this->get_error_message($error_code),
                    array('status' => $this->get_http_status_for_error($error_code))
                );
            }

            $data = array();
            /** Get all tablesome posts */
            $posts = \get_posts(
                array(
                    'post_type' => TABLESOME_CPT,
                    'numberposts' => -1,
                )
            );
            $response_data = array(
                'data' => $data,
                'message' => 'Get all tablesome tables data',
            );

            if (empty($posts)) {
                return \rest_ensure_response($response_data);
            }
            $tablesome_db = new \Tablesome\Includes\Modules\TablesomeDB\TablesomeDB();

            foreach ($posts as $post) {
                $meta_data = \get_tablesome_data($post->ID);

                $table = $tablesome_db->create_table_instance($post->ID);
                /** Get records count */
                $records_count = $table->count();

                $data[] = array(
                    'ID' => $post->ID,
                    'post_title' => $post->post_title,
                    'post_content' => $post->post_title,
                    'post_status' => $post->post_status,
                    'meta_data' => $meta_data,
                    'records_count' => $records_count,
                );
            }

            $response_data['data'] = $data;
            return \rest_ensure_response($data);
        }

        public function check_table_access($post)
        {
            $result = [
                'has_access' => true,
                'message' => 'You have access to this table',
                'error_code' => null,
            ];

            if (empty($post) || $post->post_type != TABLESOME_CPT) {
                $result['error_code'] = "INVALID_POST";
                $result['has_access'] = false;
                $result['message'] = $this->get_error_message($result['error_code']);
                // return new \WP_Error($error_code, $this->get_error_message($error_code));
            }

            if ($post->post_status == 'private' && !\current_user_can('read_private_posts')) {
                $result['error_code'] = "UNAUTHORIZED";
                $result['has_access'] = false;
                $result['message'] = $this->get_error_message($result['error_code']);
                // return new \WP_Error($error_code, $this->get_error_message($error_code));
            }

            if ($post->post_status != 'publish') {
                $result['error_code'] = "UNAUTHORIZED";
                $result['has_access'] = false;
                $result['message'] = $this->get_error_message($result['error_code']);
                // return new \WP_Error($error_code, $this->get_error_message($error_code));
            }

            return $result;

        }
        public function get_table_data($request)
        {
            // Defense-in-depth: Require admin-level access for reading table data via REST API
            if (!\current_user_can('manage_options')) {
                $error_code = "UNAUTHORIZED";
                return new \WP_Error(
                    $error_code,
                    $this->get_error_message($error_code),
                    array('status' => $this->get_http_status_for_error($error_code))
                );
            }

            $data = array();
            $table_id = $request->get_param('table_id');
            $post = \get_post($table_id);

            $access_info = $this->check_table_access($post);

            if (!$access_info['has_access']) {
                return new \WP_Error($access_info['error_code'], $access_info['message']);
            }

            $tablesome_db = new \Tablesome\Includes\Modules\TablesomeDB\TablesomeDB();
            $table_meta = \get_tablesome_data($post->ID);

            $table = $tablesome_db->create_table_instance($post->ID);
            $records_count = $table->count();

            // $query = $tablesome_db->query(array(
            //     'table_id' => $post->ID,
            //     'table_name' => $table->name,
            //     'orderby' => array('rank_order', 'id'),
            //     'order' => 'asc',
            // ));

            // $records = isset($query->items) ? $query->items : [];
            // $records = $tablesome_db->get_formatted_rows($records, $table_meta, []);

            $args = array(
                'table_id' => $post->ID,
                'table_name' => $table->name,
            );

            $args['table_meta'] = $table_meta;
            $args['collection'] = [];

            $records = $tablesome_db->get_rows($args);

            $data = array(
                'ID' => $post->ID,
                'post_title' => $post->post_title,
                'post_content' => $post->post_content,
                'post_status' => $post->post_status,
                'meta_data' => $table_meta,
                'records' => $records,
                'records_count' => $records_count,
                'status' => 'success',
                'message' => 'Successfully get table with records',
            );

            return \rest_ensure_response($data);
        }

        public function delete($request)
        {
            // Deleting tables requires admin permission
            if (!$this->is_admin_user()) {
                $error_code = "UNAUTHORIZED";
                return new \WP_Error($error_code, $this->get_error_message($error_code));
            }
            
            $table_id = $request->get_param('table_id');

            if (empty($table_id)) {
                $error_code = "REQUIRED_POST_ID";
                return new \WP_Error($error_code, $this->get_error_message($error_code));
            }

            $post = \get_post($table_id);

            $access_info = $this->check_table_access($post);

            if (!$access_info['has_access']) {
                return new \WP_Error($access_info['error_code'], $access_info['message']);
            }

            // Check if user has permission to delete the table
            if (!\current_user_can('delete_post', $table_id)) {
                $error_code = "UNAUTHORIZED";
                return new \WP_Error($error_code, $this->get_error_message($error_code));
            }

            // if (empty($post) || $post->post_type != TABLESOME_CPT) {
            //     $error_code = "INVALID_POST";
            //     return new \WP_Error($error_code, $this->get_error_message($error_code));
            // }
            $table_drop = $this->tablesome_db->delete_table($post->ID);

            $message = 'Table Deleted';
            if (!$table_drop) {
                $message = 'Can\'t delete the table';
            }

            $response_data = array(
                'message' => $message,
            );
            return \rest_ensure_response($response_data);
        }

        public function get_table_records($request)
        {
            $params = $request->get_params();

            $table_id = isset($params['table_id']) ? $params['table_id'] : 0;

            if (empty($table_id)) {
                $error_code = "REQUIRED_POST_ID";
                return new \WP_Error($error_code, $this->get_error_message($error_code));
            }

            $query_args = isset($params['query_args']) && is_array($params['query_args']) ? $params['query_args'] : [];

            // Whitelist allowed query_args keys to prevent parameter injection
            $allowed_query_keys = ['where', 'orderby', 'order', 'limit', 'table_meta', 'collection', 'number'];
            $query_args = array_intersect_key($query_args, array_flip($allowed_query_keys));

            $post = \get_post($table_id);

            $access_info = $this->check_table_access($post);

            if (!$access_info['has_access']) {
                return new \WP_Error($access_info['error_code'], $access_info['message']);
            }

            $table_meta = \get_tablesome_data($post->ID);
            $tablesome_db = new \Tablesome\Includes\Modules\TablesomeDB\TablesomeDB();
            $table = $tablesome_db->create_table_instance($post->ID);

            // Merge with safe defaults — table_id and table_name cannot be overridden
            // since they're not in the allowed query_args keys whitelist
            $args = array_merge(
                $query_args,
                array(
                    'table_id' => $post->ID,
                    'table_name' => $table->name,
                    'table_meta' => $table_meta,
                    'collection' => isset($query_args['collection']) ? $query_args['collection'] : [],
                )
            );

            // Use get_rows which returns already-formatted rows
            $records = $tablesome_db->get_rows($args);

            $response_data = array(
                'records' => $records,
                'message' => 'Get records successfully',
                'status' => 'success',
            );

            return \rest_ensure_response($response_data);
        }

        public function update_table_records_rest($request)
        {
            $params = $request->get_params();
            $params = $this->populate_existing_triggers($params);
            $update_result = $this->update_table_records($params);

            // Handle WP_Error from update_table_records
            if (\is_wp_error($update_result)) {
                if ($this->is_persistence_failure_error($update_result)) {
                    $this->dispatch_mixpanel_event($params, 'failed');
                }
                return $update_result; // Return WP_Error directly for REST API to handle
            }

            $this->response = $update_result;
            return $this->send_response($params);
        }

        public function api_batch_permission($request)
        {
            if (\get_current_user_id() <= 0 || !\wp_verify_nonce($request->get_header('X-WP-Nonce'), 'wp_rest')) {
                return $this->get_rest_error('UNAUTHORIZED');
            }
            return true;
        }

        public function batch_update_table_records($request)
        {
            $body = $request->get_json_params();
            if (!is_array($body) || !in_array($body['mode'] ?? '', ['editor', 'read-only'], true)) {
                return new \WP_Error('INVALID_RECORD_BATCH', __('This record batch is invalid.', 'tablesome'), ['status' => 400]);
            }
            $params = [
                'table_id' => (int) $request->get_url_params()['table_id'],
                'mode' => $body['mode'],
                'origin_location' => $body['mode'] === 'editor' ? 'backend' : 'frontend',
            ];
            if ($params['mode'] === 'editor' && !\current_user_can('edit_post', $params['table_id'])) {
                return $this->get_rest_error('UNAUTHORIZED');
            }
            foreach (['records_updated', 'records_inserted', 'records_deleted'] as $key) {
                $params[$key] = $body[$key] ?? [];
                if (!is_array($params[$key]) || array_values($params[$key]) !== $params[$key] || count($params[$key]) > 500) {
                    return new \WP_Error('INVALID_RECORD_BATCH', __('This record batch is invalid.', 'tablesome'), ['status' => 400]);
                }
            }
            foreach ($params['records_inserted'] as $record) {
                if (!is_array($record) || (isset($record['content']) && !is_array($record['content']))) {
                    return new \WP_Error('INVALID_RECORD_BATCH', __('This record batch is invalid.', 'tablesome'), ['status' => 400]);
                }
            }
            $batch_id = $body['batch_id'] ?? '';
            if (!is_string($batch_id) || !preg_match('/\A([0-9]{10})-[a-f0-9]{32}\z/', $batch_id, $parts)) {
                return new \WP_Error('INVALID_RECORD_BATCH', __('This record batch is invalid.', 'tablesome'), ['status' => 400]);
            }
            $now = time();
            $oldest = $now - DAY_IN_SECONDS;
            $created = (int) $parts[1];
            if ($created < $oldest || $created > $now + 5 * MINUTE_IN_SECONDS) {
                return new \WP_Error('EXPIRED_RECORD_BATCH', __('This save request has expired. Reload the table to check its status.', 'tablesome'), ['status' => 409]);
            }

            $params = $this->populate_existing_triggers($params);

            $pending_telemetry = array();
            $save = function ($sheet_changed = false) use ($params, $request, $batch_id, $created, $oldest, &$pending_telemetry) {
                $prepared = $this->prepare_records_request($params, true);
                if (\is_wp_error($prepared)) {
                    return $prepared;
                }

                return $this->apply_window_batch($prepared, $request->get_body(), $batch_id, $created, $oldest, $sheet_changed, $pending_telemetry);
            };
            $table_id = $params['table_id'];
            if (!isset($body['sheet_schema']) && !Datatable::is_sheet_table($table_id)) {
                $response = $save();
            } else {
                $response = $this->datatable->with_published_sheet($table_id, function () use ($table_id, $body, $save) {
                    return $save(!Datatable::is_sheet_table($table_id) || !$this->matches_sheet_publication($body, $table_id));
                });
            }
            $this->flush_pending_mixpanel_events($pending_telemetry);
            return $response;
        }

        private function apply_window_batch($params, $body, $batch_id, $created, $oldest, $sheet_changed, ?array &$pending_telemetry = null)
        {
            global $wpdb;

            $prefix = 'tablesome_batch_receipt_';
            $scope = implode(':', [$params['table_id'], \get_current_user_id(), \wp_get_session_token(), $batch_id]);
            $key = $prefix . $created . '_' . hash('sha256', $scope);
            $fingerprint = hash('sha256', $body);

            // Use the unique option name to claim the batch atomically. Direct queries keep
            // claims and receipts out of the WordPress object cache and autoloaded options.
            $claimed = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $key,
                $fingerprint
            ));
            if ($claimed === 0) {
                $saved = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key));
                $receipt = is_string($saved) ? json_decode($saved, true) : null;
                if (is_array($receipt) && hash_equals($receipt['fingerprint'], $fingerprint)) {
                    return new \WP_REST_Response($receipt['data'], $receipt['status'], ['Cache-Control' => 'private, no-store']);
                }
                if (is_string($saved) && !hash_equals($receipt['fingerprint'] ?? $saved, $fingerprint)) {
                    return new \WP_Error('REUSED_RECORD_BATCH', __('This save request ID is already in use.', 'tablesome'), ['status' => 409]);
                }
            }
            if ($claimed !== 1) {
                return $this->unconfirmed_window_batch();
            }

            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name >= %s AND option_name < %s ORDER BY option_name LIMIT 20",
                $prefix . '0000000000_',
                $prefix . $oldest . '_'
            ));

            // A repeated request still receives its earlier receipt after a new publication.
            $result = $sheet_changed ? Datatable::sheet_changed() : $this->apply_record_changes($params);
            $response = \is_wp_error($result) ? \rest_convert_error_to_response($result) : \rest_ensure_response($result);
            $data = $response->get_data();
            $data['batch_id'] = $batch_id;
            $receipt = \wp_json_encode(['fingerprint' => $fingerprint, 'data' => $data, 'status' => $response->get_status()]);
            if ($receipt === false || $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                $receipt,
                $key,
                $fingerprint
            )) !== 1) {
                return $this->unconfirmed_window_batch();
            }

            if (!\is_wp_error($result)) {
                $this->record_or_dispatch_mixpanel_event($params, isset($result['status']) ? (string) $result['status'] : 'success', $pending_telemetry);
            } elseif ($this->is_persistence_failure_error($result)) {
                $this->record_or_dispatch_mixpanel_event($params, 'failed', $pending_telemetry);
            }

            $response->set_data($data);
            $response->header('Cache-Control', 'private, no-store');
            return $response;
        }

        private function unconfirmed_window_batch()
        {
            return new \WP_Error('UNCONFIRMED_RECORD_BATCH', __('The save is still unconfirmed. Retry to check its status.', 'tablesome'), ['status' => 503]);
        }

        public function update_table_records($params, $settings = null)
        {
            $params = $this->prepare_records_request($params);
            if (\is_wp_error($params)) {
                return $params;
            }

            return $this->apply_record_changes($params, $settings);
        }

        private function apply_record_changes($params, $settings = null)
        {
            if ($settings !== null) {
                $params['meta_data'] = $this->datatable->settings->prepare($settings);
            }

            $table = $this->init_table($params);
            if (\is_wp_error($table)) {
                return $table;
            }
            $params['table_name'] = $table->name;
            $params['finish_schema_save'] = $settings !== null || !empty($params['columns_deleted']);

            if ($settings !== null) {
                if (!\tablesome_save_prepared_data($params['table_id'], $params['meta_data'])) {
                    return new \WP_Error(
                        'TABLE_METADATA_SAVE_FAILED',
                        __('Could not save the table metadata.', 'tablesome'),
                        ['status' => 500, 'table_id' => (int) $params['table_id']]
                    );
                }
                if (!$this->datatable->settings->save_triggers($settings)) {
                    return new \WP_Error(
                        'TABLE_TRIGGERS_SAVE_FAILED',
                        __('Could not save the table triggers.', 'tablesome'),
                        ['status' => 500, 'table_id' => (int) $params['table_id']]
                    );
                }
                $params['meta_data'] = \get_tablesome_data($params['table_id']);

                // Explicit record-only column additions still use run_crud(). A full
                // save already created any columns represented in its table settings.
                $prepared_ids = array_column($params['meta_data']['columns'] ?? [], 'id');
                $params['columns_inserted'] = array_filter((array) ($params['columns_inserted'] ?? []), function ($column) use ($prepared_ids) {
                    return isset($column['id']) && !in_array($column['id'], $prepared_ids);
                });
            }

            $response_data = $this->datatable->run_crud($params);
            if (\is_wp_error($response_data)) {
                return $response_data;
            }

            $response_data = array_merge($response_data, array(
                'message' => 'Records modified successfully',
                'status' => 'success',
                'table_id' => $params['table_id'],
            ));

            // error_log("update_table_records() final response_data : " . print_r($response_data, true));

            return $response_data;
        }

        /**
         * Validate and authorize a records request. Nothing is written.
         *
         * @return array|\WP_Error The request ready for run_crud(), or an error.
         */
        private function prepare_records_request($params, $partial_record_updates = false)
        {
            // error_log('update_table_records : ' . print_r($params, true));
            /* Input Validation */
            $params['mode'] = isset($params['mode']) ? $params['mode'] : '';
            $params['table_id'] = isset($params['table_id']) ? $params['table_id'] : 0;
            $params['partial_record_updates'] = $partial_record_updates;
            $params['meta_data'] = \get_tablesome_data($params['table_id']);

            /* Early Return */
            if (empty($params['table_id'])) {
                $error_code = "REQUIRED_POST_ID";
                $this->response = array(
                    'status' => 'failed',
                    'message' => $this->get_error_message($error_code),
                );
                return new \WP_Error($error_code, $this->get_error_message($error_code));
            }

            $post = \get_post($params['table_id']);

            $access_controller = new \Tablesome\Components\TablesomeDB\Access_Controller();
            $access_info = $this->check_table_access($post);

            // Draft, pending and private tables are saved by the users who manage them.
            if (!$access_info['has_access'] && !$access_controller->can_manage_table($params['table_id'])) {
                return new \WP_Error($access_info['error_code'], $access_info['message']);
            }

            // Client mode is a rendering hint, never proof of backend authority.
            if ($params['mode'] === 'editor' && !$access_controller->has_backend_edit_access($params)) {
                return $this->get_rest_error('UNAUTHORIZED');
            }

            // Security: Authorize record CRUD regardless of caller-supplied mode.
            // Owners and edit_others_posts pass. Non-owners are only allowed when
            // the request is explicitly frontend mode AND the table's Access
            // Controller settings enable_frontend_editing (can_edit=true).
            if ($post) {
                $current_user_id = \get_current_user_id();
                $can_edit_others_posts = \current_user_can('edit_others_posts');
                // Require authenticated user before treating ownership as valid (prevent 0 == 0 bypass)
                $is_table_owner = ($current_user_id > 0 && $post->post_author == $current_user_id);

                if (!$access_controller->can_manage_table($params['table_id'])) {
                    $mode = isset($params['mode']) ? $params['mode'] : '';
                    $origin_location = isset($params['origin_location']) ? $params['origin_location'] : '';
                    $is_frontend_mode = ($mode === 'frontend' || $origin_location === 'frontend');

                    $allowed_via_access_controller = false;
                    if ($is_frontend_mode) {
                        $access_controller = new \Tablesome\Components\TablesomeDB\Access_Controller();
                        $permissions = $access_controller->get_permissions($params['meta_data']);
                        $allowed_via_access_controller = !empty($permissions['can_edit']);
                    }

                    if (!$allowed_via_access_controller) {
                        $error_code = "UNAUTHORIZED";
                        return $this->get_rest_error($error_code);
                    }
                }
            }

            // if (empty($post) || $post->post_type != TABLESOME_CPT) {
            //     $error_code = "INVALID_POST";
            //     return new \WP_Error($error_code, $this->get_error_message($error_code));
            // }

            $valid_record_ids = $this->validate_record_ids($params);
            if (\is_wp_error($valid_record_ids)) {
                return $valid_record_ids;
            }
            $valid_links = $this->validate_record_links($params, $params['meta_data']['columns'] ?? []);
            if (\is_wp_error($valid_links)) {
                return $valid_links;
            }

            // Authorize the whole request before any schema or record writes.
            return $this->authorize_record_changes($params, $access_controller);
        }

        private function validate_record_links(array $params, array $columns)
        {
            return (new \Tablesome\Includes\Modules\Myque\Helper())->validate_record_links($columns, [
                $params['records_updated'] ?? [], $params['records_inserted'] ?? [],
            ]);
        }

        /**
         * Authorize column changes, inserts, updates of changed rows and deletes before any of them is applied.
         *
         * @return array|\WP_Error The request with only changed updated records and existing delete ids, or a 403 error.
         */
        private function authorize_record_changes($params, $access_controller)
        {
            $is_backend = $access_controller->has_backend_edit_access($params);
            $has_column_changes = !empty($params['columns_deleted']) || !empty($params['columns_duplicated']) || !empty($params['columns_inserted']);
            // Column ops change the table structure: owners without edit_others_posts change only records.
            if ($has_column_changes && (!$is_backend || !$this->can_change_table_settings())) {
                return $this->get_rest_error('UNAUTHORIZED');
            }

            if (!$is_backend && $this->datatable->records->has_new_records($params)) {
                $permissions = $access_controller->get_permissions($params['meta_data']);
                if (empty($permissions['can_add_records'])) {
                    return $this->get_rest_error('UNAUTHORIZED');
                }
            }

            // Updates of changed rows the actor may not edit are skipped and reported, not denied.
            // Backend authority may edit every row: run_crud() filters its updates after the column changes.
            $params['records_updated_filtered'] = false;
            $params['skipped_records'] = [];
            $params['unchanged_record_ids'] = [];
            if (!$is_backend && !empty($params['records_updated'])) {
                if ($params['partial_record_updates'] && (!$access_controller->can_update_table($params)
                    || !$this->can_submit_window_updates($params))) {
                    return $this->get_rest_error('UNAUTHORIZED');
                }
                $db_records = $this->datatable->get_db_records_for_updates($params['table_id'], $params['records_updated']);
                if (\is_wp_error($db_records)) {
                    return $db_records;
                }
                $submitted = $params['records_updated'];
                // Compare only editable rows so a receipt cannot reveal the stored value of a skipped row.
                if ($params['partial_record_updates']) {
                    $updates = $this->datatable->records->filter_record_updates($params, $submitted, $db_records);
                    $submitted = $updates['records'];
                }
                $changed_records = $this->datatable->get_changed_records($params['table_id'], $submitted, $db_records, $params['meta_data'], true, $params['partial_record_updates']);
                if ($params['partial_record_updates']) {
                    $params['unchanged_record_ids'] = $this->datatable->get_unchanged_record_ids($submitted, $changed_records);
                    $updates['records'] = $changed_records;
                } else {
                    $updates = $this->datatable->records->filter_record_updates($params, $changed_records);
                }
                // Changed rows from an actor who cannot update this table at all (no frontend editing for them).
                if ($updates['denied']) {
                    return $this->get_rest_error('UNAUTHORIZED');
                }
                $params['records_updated'] = $updates['records'];
                $params['skipped_records'] = $updates['skipped'];
                $params['records_updated_filtered'] = true;
            }

            $record_ids = isset($params['records_deleted']) ? $params['records_deleted'] : [];
            $deletable_record_ids = $this->datatable->records->get_deletable_record_ids($params, $record_ids);
            if (\is_wp_error($deletable_record_ids)) {
                return $deletable_record_ids;
            }
            $params['records_deleted'] = $deletable_record_ids;
            $params['already_deleted_record_ids'] = array_values(array_diff(\wp_parse_id_list($record_ids), $deletable_record_ids));
            return $params;
        }

        /** Check the batch shape and column permissions. Row policy is applied by filter_record_updates(). */
        private function can_submit_window_updates($params)
        {
            $records = $this->datatable->records;
            $bypass = $records->has_column_bypass($params);
            $columns = $records->get_editable_columns($params['meta_data'], $bypass);
            foreach ($params['records_updated'] as $update) {
                if ((int) ($update['record_id'] ?? 0) <= 0) {
                    return false;
                }
                $fields = $records->get_user_record($params, $update);
                if (!$bypass && array_diff_key($fields, $records->record->get_editable_cells($fields, $columns))) {
                    return false;
                }
            }
            return true;
        }

        /**
         * @return true|\WP_Error A 400 error if records_deleted or a records_updated record_id holds a malformed id.
         */
        private function validate_record_ids($params)
        {
            $record_ids = !empty($params['records_deleted']) ? $params['records_deleted'] : [];
            $records = !empty($params['records_updated']) ? $params['records_updated'] : [];
            if (!is_array($record_ids) || !is_array($records)) {
                return $this->get_rest_error('INVALID_RECORD_IDS');
            }
            foreach ($records as $record) {
                if (!is_array($record)) {
                    return $this->get_rest_error('INVALID_RECORD_IDS');
                }
                if (isset($record['record_id'])) {
                    $record_ids[] = $record['record_id'];
                }
            }
            foreach ($record_ids as $record_id) {
                if (!$this->is_valid_record_id($record_id)) {
                    return $this->get_rest_error('INVALID_RECORD_IDS');
                }
            }
            return true;
        }

        private function is_valid_record_id($record_id)
        {
            return (is_int($record_id) && $record_id >= 0) || (is_string($record_id) && ctype_digit($record_id));
        }

        public function init_table($params)
        {
            $tablesome_db = new \Tablesome\Includes\Modules\TablesomeDB\TablesomeDB();
            $table_meta = isset($params['meta_data']) && is_array($params['meta_data']) ? $params['meta_data'] : [];
            $table = $tablesome_db->create_table_instance($params['table_id'], $table_meta, ['defer_drops' => true]);
            if (!$table->ok) {
                return new \WP_Error(
                    'SCHEMA_ENSURE_FAILED',
                    $this->get_error_message('SCHEMA_ENSURE_FAILED'),
                    array('status' => 500, 'table_id' => (int) $params['table_id'])
                );
            }
            return $table;
        }

        public function delete_records($request)
        {
            $params = $request->get_params();
            $table_id = $request->get_param('table_id');
            $mode = isset($params['mode']) ? $params['mode'] : '';
            if (empty($table_id)) {
                return $this->get_rest_error('REQUIRED_POST_ID');
            }

            $record_ids = $request->get_param("record_ids");

            $post = \get_post($table_id);

            $access_info = $this->check_table_access($post);

            if (!$access_info['has_access']) {
                return $this->get_rest_error($access_info['error_code']);
            }

            // Security: Check if user has permission to delete records from this table
            // Users must either own the table or have edit_others_posts capability
            $current_user_id = \get_current_user_id();
            $can_edit_others_posts = \current_user_can('edit_others_posts');
            // Security: Verify user is authenticated before checking ownership (prevent 0 == 0 bypass)
            $is_table_owner = ($current_user_id > 0 && $post && $post->post_author == $current_user_id);
            
            $access_controller = new \Tablesome\Components\TablesomeDB\Access_Controller();
            if (!$access_controller->can_manage_table($table_id)) {
                return $this->get_rest_error('UNAUTHORIZED');
            }

            if (empty($record_ids) || !is_array($record_ids)) {
                return $this->get_rest_error('REQUIRED_RECORD_IDS');
            }
            $valid_delete_ids = $this->validate_record_ids(['records_deleted' => $record_ids]);
            if (\is_wp_error($valid_delete_ids)) {
                return $valid_delete_ids;
            }

            $message = 'Records removed successfully';

            $tablesome_db = new \Tablesome\Includes\Modules\TablesomeDB\TablesomeDB();
            $tablesome_db->create_table_instance($post->ID);
            $table_meta = \get_tablesome_data($post->ID);

            $args['table_id'] = $post->ID;
            // This endpoint has already verified backend table-management access.
            $args['mode'] = 'editor';
            $args['origin_location'] = 'backend';
            $args['meta_data'] = $table_meta;
            $delete_records = $this->datatable->records->delete_records($args, $record_ids);
            if (\is_wp_error($delete_records)) {
                return $delete_records;
            }

            $response_data = array(
                'message' => $message,
                // Errors returned above. Ids without a row are skipped, so a repeated delete is an idempotent success.
                'status' => 'success',
                'deleted_records_count' => $delete_records,
            );
            return \rest_ensure_response($response_data);
        }

    }
}
