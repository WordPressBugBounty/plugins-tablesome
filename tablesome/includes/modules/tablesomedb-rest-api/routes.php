<?php

namespace Tablesome\Includes\Modules\TablesomeDB_Rest_Api;

if (!defined('ABSPATH')) {
    exit;
} // Exit if accessed directly

/**
 * Ref:
 * https://developer.wordpress.org/rest-api/extending-the-rest-api/adding-custom-endpoints/#arguments
 */

if (!class_exists('\Tablesome\Includes\Modules\TablesomeDB_Rest_Api\Routes')) {
    class Routes
    {

        public function get_routes()
        {
            $tablesome_db = new \Tablesome\Includes\Modules\TablesomeDB_Rest_Api\TablesomeDB_Rest_Api();
            $workflow_api = new \Tablesome\Includes\Modules\TablesomeDB_Rest_Api\Workflow_Rest_Api();
            $gsheet_api = new \Tablesome\Includes\Modules\TablesomeDB_Rest_Api\GSheet_Rest_Api();
            $onboarding_api = new \Tablesome\Includes\Modules\TablesomeDB_Rest_Api\Onboarding_Rest_Api();
            $hubspot = new \Tablesome\Workflow_Library\External_Apis\Hubspot();
            $shortcode_window = new \Tablesome\Components\Table\Shortcode_Window();
            $window_args = [
                'page' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
                'page_size' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200],
                'search' => ['type' => 'string', 'maxLength' => 256],
                'sort' => ['type' => 'string', 'maxLength' => 32],
                'order' => ['type' => 'string', 'enum' => ['asc', 'desc', 'none']],
                'filters' => ['type' => 'string', 'maxLength' => 8192],
            ];
            $has_view = static function ($request) {
                return array_key_exists('view', $request->get_query_params());
            };
            $parse_view_arg = static function ($value, $request, $name) use ($has_view) {
                return $has_view($request) ? \rest_parse_request_arg($value, $request, $name) : $value;
            };
            $records_view_args = array_map(static function ($schema) use ($parse_view_arg) {
                unset($schema['default']);
                $schema['sanitize_callback'] = $parse_view_arg;
                return $schema;
            }, ['view' => ['type' => 'string', 'maxLength' => 4096]] + $window_args);
            return array(

                /** Import Records */
                array(
                    'url' => '/tables/import',
                    'args' => array(
                        'methods' => \WP_REST_Server::EDITABLE,
                        'callback' => array(new \Tablesome\Includes\Modules\TablesomeDB_Rest_Api\Import(), 'import_records'),
                        'permission_callback' => array($tablesome_db, 'api_access_permission'),
                    ),
                ),

                // get export table
                array(
                    'url' => '/tables/(?P<table_id>\d+)/export',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array(new \Tablesome\Components\Export(), 'get_export_table_props'),
                        'args' => array(
                            'table_id' => array(
                                'required' => true,
                                'type' => 'number',
                            ),
                        ),
                        'permission_callback' => array($tablesome_db, 'api_table_export_permission'),
                    ),
                ),

                /** Get all Tables */
                array(
                    'url' => '/tables',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($tablesome_db, 'get_tables'),
                        'permission_callback' => array($tablesome_db, 'api_table_read_permission'),
                    ),
                ),

                /*** Get table by table_id  */
                array(
                    'url' => '/tables/(?P<table_id>\d+)',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($tablesome_db, 'get_table_data'),
                        'args' => array(
                            'table_id' => array(
                                'required' => true,
                                'type' => 'number',
                            ),
                        ),
                        'permission_callback' => array($tablesome_db, 'api_table_read_permission'),
                    ),
                ),

                /** create (or) update the table */
                array(
                    'url' => '/tables',
                    'args' => array(
                        'methods' => \WP_REST_Server::EDITABLE,
                        'callback' => array($tablesome_db, 'save_table_rest'),
                        'permission_callback' => array($tablesome_db, 'api_access_permission'),
                    ),
                ),

                /*** Delete Table */
                array(
                    'url' => '/tables',
                    'args' => array(
                        'methods' => \WP_REST_Server::DELETABLE,
                        'callback' => array($tablesome_db, 'delete'),
                        'permission_callback' => array($tablesome_db, 'api_access_permission'),
                    ),
                ),

                array(
                    'url' => '/tables/(?P<table_id>\d+)/editor-page',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => [$shortcode_window, 'get_editor_page'],
                        'permission_callback' => [$shortcode_window, 'editor_permissions'],
                        'args' => $window_args,
                    ),
                ),

                /** Published shortcode views use a signed query token. Other reads keep the administrator API. */
                array(
                    'url' => '/tables/(?P<table_id>\d+)/records',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => static function ($request) use ($has_view, $shortcode_window, $tablesome_db) {
                            return $has_view($request) ? $shortcode_window->get_page($request) : $tablesome_db->get_table_records($request);
                        },
                        'permission_callback' => static function ($request) use ($has_view, $shortcode_window, $tablesome_db) {
                            return $has_view($request) ? $shortcode_window->permissions($request) : $tablesome_db->api_table_read_permission();
                        },
                        'args' => array(
                            'table_id' => array(
                                'required' => true,
                                'type' => 'number',
                            ),
                        ) + $records_view_args,
                    ),
                ),

                array(
                    'url' => '/tables/(?P<table_id>\d+)/batch-update',
                    'args' => array(
                        'methods' => \WP_REST_Server::CREATABLE,
                        'callback' => [$tablesome_db, 'batch_update_table_records'],
                        'permission_callback' => [$tablesome_db, 'api_batch_permission'],
                    ),
                ),

                /** Save & update records */
                array(
                    'url' => '/tables/(?P<table_id>\d+)/records',
                    'args' => array(
                        'methods' => \WP_REST_Server::EDITABLE,
                        'callback' => array($tablesome_db, 'update_table_records_rest'),
                        'permission_callback' => array($tablesome_db, 'api_access_permission'),
                        'args' => array(
                            'table_id' => array(
                                'required' => true,
                                'type' => 'number',
                            ),
                        ),
                    ),
                ),

                /*** Delete Table Records */
                array(
                    'url' => '/tables/(?P<table_id>\d+)/records',
                    'args' => array(
                        'methods' => \WP_REST_Server::DELETABLE,
                        'callback' => array($tablesome_db, 'delete_records'),
                        'permission_callback' => array($tablesome_db, 'api_access_permission'),
                        'args' => array(
                            'table_id' => array(
                                'required' => true,
                                'type' => 'number',
                            ),
                        ),
                    ),
                ),
                array(
                    'url' => '/tablesome-api-keys',
                    'args' => array(
                        'methods' => \WP_REST_Server::EDITABLE,
                        'callback' => array(new \Tablesome\Workflow_Library\External_Apis\Api_Connect(), 'add_or_update_api_keys'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),

                /** Get Workflow Data */
                array(
                    'url' => '/workflow/posts',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'get_posts'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),

                array(
                    'url' => '/workflow/fields',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'get_fields'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),
                array(
                    'url' => '/workflow/tags',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'get_tags'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),

                array(
                    'url' => '/workflow/get-post-types',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'get_post_types'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),

                array(
                    'url' => '/workflow/taxonomies',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'get_taxonomies_with_terms_by_post_type'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),

                array(
                    'url' => '/workflow/terms',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'get_terms_by_taxonomy_name'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),
                array(
                    'url' => '/workflow/get-user-roles',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'get_user_roles'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),
                array(
                    'url' => '/workflow/get-users',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'get_users'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),
                array(
                    'url' => '/workflow/get-postmeta-keys',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'get_postmeta_keys_by_post_type'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),

                array(
                    'url' => '/workflow/get-oauth-data',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'getOAuthDataByIntegration'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),

                array(
                    'url' => '/workflow/set-oauth-data',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'setOAuthDataByIntegration'),
                        // 'permission_callback' => '__return_true',
                        'permission_callback' => array($tablesome_db, 'api_nonce_check'),
                    ),
                ),

                array(
                    'url' => '/workflow/delete-oauth-data',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'deleteOAuthDataByIntegration'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),
                array(
                    'url' => '/workflow/get-access-token',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'maybe_refresh_access_token'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),

                array(
                    'url' => '/workflow/get-spreadsheets',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'get_spreadsheets'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),
                /** HubSpot deal pipelines + stages for Create Deal action UI */
                array(
                    'url' => '/workflow/get-hubspot-deal-pipelines',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'get_hubspot_deal_pipelines'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),
                /** HubSpot deal properties catalogue for Create Deal action UI */
                array(
                    'url' => '/workflow/get-hubspot-deal-properties',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'get_hubspot_deal_properties'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),
                array(
                    'url' => '/workflow/get-spreadsheet-data',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'get_sheets_by_spreadsheet_id'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),
                array(
                    'url' => '/workflow/get-spreadsheet-records',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'get_spreadsheet_records'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),
                // Test Endpoint for add records to Spreadsheet
                array(
                    'url' => '/workflow/append-records-to-spreadsheet',
                    'args' => array(
                        'methods' => \WP_REST_Server::EDITABLE,
                        'callback' => array($workflow_api, 'add_records_to_spreadsheet'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),
                array(
                    'url' => '/get-spreadsheet-row-count',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($gsheet_api, 'get_row_count'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),
                array(
                    'url' => '/spreadsheet-clear-rows',
                    'args' => array(
                        'methods' => \WP_REST_Server::EDITABLE,
                        'callback' => array($gsheet_api, 'delete_rows'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),

                // OAuth Health Status Endpoints
                array(
                    'url' => '/oauth/status',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'get_oauth_status'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),
                array(
                    'url' => '/oauth/status/(?P<integration>[a-z_]+)',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'get_oauth_status_by_integration'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),
                array(
                    'url' => '/oauth/refresh/(?P<integration>[a-z_]+)',
                    'args' => array(
                        'methods' => \WP_REST_Server::EDITABLE,
                        'callback' => array($workflow_api, 'force_refresh_oauth_token'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),
                array(
                    'url' => '/oauth/health-check',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($workflow_api, 'run_oauth_health_check'),
                        'permission_callback' => array($tablesome_db, 'api_backend_permission'),
                    ),
                ),

                // Onboarding Loop 1 Endpoints
                array(
                    'url' => '/onboarding/detected-forms',
                    'args' => array(
                        'methods' => \WP_REST_Server::READABLE,
                        'callback' => array($onboarding_api, 'get_detected_forms'),
                        'permission_callback' => array($onboarding_api, 'permission_check'),
                    ),
                ),
                array(
                    'url' => '/onboarding/record-breadcrumb',
                    'args' => array(
                        'methods' => \WP_REST_Server::CREATABLE,
                        'callback' => array($onboarding_api, 'record_breadcrumb'),
                        'permission_callback' => array($onboarding_api, 'permission_check'),
                    ),
                ),
                array(
                    'url' => '/onboarding/auto-save',
                    'args' => array(
                        'methods' => \WP_REST_Server::CREATABLE,
                        'callback' => array($onboarding_api, 'set_auto_save'),
                        'permission_callback' => array($onboarding_api, 'permission_check'),
                    ),
                ),
                array(
                    'url' => '/onboarding/enable-email-logs',
                    'args' => array(
                        'methods' => \WP_REST_Server::CREATABLE,
                        'callback' => array($onboarding_api, 'enable_email_logs'),
                        'permission_callback' => array($onboarding_api, 'permission_check'),
                    ),
                ),
                array(
                    'url' => '/onboarding/test-form-table',
                    'args' => array(
                        'methods' => \WP_REST_Server::CREATABLE,
                        'callback' => array($onboarding_api, 'test_form_table'),
                        'permission_callback' => array($onboarding_api, 'permission_check'),
                    ),
                ),
                array(
                    'url' => '/onboarding/confirm-table-open',
                    'args' => array(
                        'methods' => \WP_REST_Server::CREATABLE,
                        'callback' => array($onboarding_api, 'confirm_table_open'),
                        'permission_callback' => array($onboarding_api, 'permission_check'),
                    ),
                ),
                array(
                    'url' => '/onboarding/remove-test-entry',
                    'args' => array(
                        'methods' => \WP_REST_Server::CREATABLE,
                        'callback' => array($onboarding_api, 'remove_test_entry'),
                        'permission_callback' => array($onboarding_api, 'permission_check'),
                    ),
                ),
                array(
                    'url' => '/onboarding/load-sample-table',
                    'args' => array(
                        'methods' => \WP_REST_Server::CREATABLE,
                        'callback' => array($onboarding_api, 'load_sample_table'),
                        'permission_callback' => array($onboarding_api, 'permission_check'),
                    ),
                ),
            );
        }
    }
}
