<?php

namespace Tablesome\Includes\Modules\TablesomeDB_Rest_Api;

use Tablesome\Includes\Modules\Onboarding_Forms_Service;
use Tablesome\Includes\Settings\Auto_Save_Store;
use Tablesome\Includes\Modules\Onboarding;
use Tablesome\Includes\Tracking\Controller as Tracking_Controller;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('\Tablesome\Includes\Modules\TablesomeDB_Rest_Api\Onboarding_Rest_Api')) {
    /**
     * REST controller for Loop 1 form detection, 1-click test-entry verification,
     * test-entry cleanup, breadcrumb tracking, and on-demand sample table loading.
     */
    class Onboarding_Rest_Api
    {
        /** @var Onboarding_Forms_Service */
        private $service;

        /**
         * @param Onboarding_Forms_Service|null $service
         */
        public function __construct(?Onboarding_Forms_Service $service = null)
        {
            $this->service = $service !== null ? $service : new Onboarding_Forms_Service();
        }

        /**
         * Enforces both administrator capability (manage_options) and WordPress REST nonce verification.
         *
         * @param \WP_REST_Request $request
         * @return bool|\WP_Error
         */
        public function permission_check(\WP_REST_Request $request)
        {
            if (!\is_user_logged_in() || !\current_user_can('manage_options')) {
                return new \WP_Error(
                    'rest_forbidden',
                    __('You do not have permission to access onboarding endpoints.', 'tablesome'),
                    array('status' => 403)
                );
            }

            $nonce = $request->get_header('X-WP-Nonce');
            if (!is_string($nonce) || $nonce === '') {
                $param_nonce = $request->get_param('_wpnonce');
                $nonce = is_scalar($param_nonce) ? (string) $param_nonce : '';
            }

            if ($nonce === '' || !\wp_verify_nonce($nonce, 'wp_rest')) {
                return new \WP_Error(
                    'rest_forbidden',
                    __('Missing or invalid WordPress REST security nonce.', 'tablesome'),
                    array('status' => 403)
                );
            }

            return true;
        }

        /**
         * GET /wp-json/tablesome/v1/onboarding/detected-forms
         *
         * @param \WP_REST_Request $request
         * @return \WP_REST_Response|\WP_Error
         */
        public function get_detected_forms(\WP_REST_Request $request)
        {
            $force_refresh = \rest_sanitize_boolean($request->get_param('refresh'));
            $payload = $this->service->get_detected_forms($force_refresh);
            $auto_save = (new Auto_Save_Store())->read();
            if (\is_wp_error($auto_save)) {
                return $auto_save;
            }
            $payload = $auto_save + $payload;
            if (\rest_sanitize_boolean($request->get_param('include_email_logs'))) {
                $ids = Onboarding::email_logs_table_ids();
                $payload['email_logs'] = $this->email_logs_status($ids['publish']);
            }

            if (!$force_refresh) {
                $linked_table_ids = array();
                foreach ($payload['forms'] as $form) {
                    if ($form['table_id'] > 0 && in_array($form['status'], array('linked_empty', 'linked_populated'), true)) {
                        $linked_table_ids[$form['table_id']] = true;
                    }
                }
                $show_forms_tab = $payload['detected_forms_count'] > 0
                    || !empty($payload['active_builders']) || !empty($payload['unmatched_builders']);

                (new Tracking_Controller())->track_onboarding_forms_seen(array(
                    'supported_forms_count' => $payload['supported_forms_count'],
                    'detected_builders' => $payload['detected_builders'],
                    'unmatched_builders' => $payload['unmatched_builders'],
                    'previously_linked_form_tables_count' => count($linked_table_ids),
                    'active_tab' => $show_forms_tab ? 'forms' : 'tables',
                ));
            }

            return \rest_ensure_response($payload);
        }

        /**
         * POST /wp-json/tablesome/v1/onboarding/record-breadcrumb
         *
         * @param \WP_REST_Request $request
         * @return \WP_REST_Response|\WP_Error
         */
        public function record_breadcrumb(\WP_REST_Request $request)
        {
            $code = $request->get_param('code');
            $result = $this->service->record_breadcrumb($code);
            if (\is_wp_error($result)) {
                return $result;
            }
            if ($result['outcome'] === 'storage_failed') {
                return new \WP_REST_Response($result, 500);
            }
            return \rest_ensure_response($result);
        }

        public function set_auto_save(\WP_REST_Request $request)
        {
            $enabled = $request->get_param('enabled');
            $keep_saved = $request->get_param('keep_saved');
            $revision = $request->get_param('expected_revision');
            if ($revision !== null && (!is_string($revision) || ($revision !== '' && !\wp_is_uuid($revision, 4)))) {
                return new \WP_Error('invalid_auto_save_revision', __('Auto-save requires a valid revision.', 'tablesome'), array('status' => 400));
            }
            if ($keep_saved === true ? ($revision === null || $enabled !== null) : ($keep_saved !== null || !is_bool($enabled))) {
                return new \WP_Error('invalid_auto_save', __('Auto-save requires a boolean value.', 'tablesome'), array('status' => 400));
            }

            $result = (new Auto_Save_Store())->write($enabled, $revision);
            if (\is_wp_error($result)) {
                return $result;
            }
            if ($enabled !== null && $result['accepted']) {
                $this->service->record_breadcrumb($enabled ? 'autosave:on' : 'autosave:off');
            }
            unset($result['accepted']);
            if ($revision === null) {
                unset($result['auto_save_revision']);
            }
            return \rest_ensure_response(array('ok' => true) + $result);
        }

        public function enable_email_logs(\WP_REST_Request $request)
        {
            $source = $request->get_param('source') ?? 'discover';
            if (!in_array($source, array('discover', 'fallback'), true)) {
                return new \WP_Error('invalid_email_logs_source', __('Invalid Email Logs source.', 'tablesome'), array('status' => 400));
            }
            $table_id = (new Onboarding())->enable_email_logs();
            if (\is_wp_error($table_id)) {
                return $table_id;
            }

            $this->service->record_breadcrumb($source === 'fallback' ? 'click:email_log_fallback' : 'discover:email_logs');
            return \rest_ensure_response(array('ok' => true) + $this->email_logs_status($table_id));
        }

        private function email_logs_status($table_id)
        {
            return array(
                'enabled' => $table_id > 0,
                'table_id' => $table_id,
                'edit_url' => $table_id > 0 ? $this->service->build_edit_url($table_id) : '',
            );
        }

        /**
         * POST /wp-json/tablesome/v1/onboarding/test-form-table
         *
         * @param \WP_REST_Request $request
         * @return \WP_REST_Response|\WP_Error
         */
        public function test_form_table(\WP_REST_Request $request)
        {
            $integration = $request->get_param('integration');
            $form_id = $request->get_param('form_id');
            $title = $request->get_param('title');

            $result = $this->service->test_form_table(
                is_scalar($integration) ? (string) $integration : '',
                is_scalar($form_id) ? (string) $form_id : '',
                is_scalar($title) ? (string) $title : ''
            );

            if (\is_wp_error($result)) {
                return $result;
            }
            return \rest_ensure_response($result);
        }

        /**
         * POST /wp-json/tablesome/v1/onboarding/confirm-table-open
         *
         * @param \WP_REST_Request $request
         * @return \WP_REST_Response|\WP_Error
         */
        public function confirm_table_open(\WP_REST_Request $request)
        {
            $table_id = $request->get_param('table_id');
            $record_id = $request->get_param('record_id');

            $result = $this->service->confirm_table_open(
                is_numeric($table_id) ? (int) $table_id : 0,
                is_numeric($record_id) ? (int) $record_id : 0
            );

            if (\is_wp_error($result)) {
                return $result;
            }
            return \rest_ensure_response($result);
        }

        /**
         * POST /wp-json/tablesome/v1/onboarding/remove-test-entry
         *
         * @param \WP_REST_Request $request
         * @return \WP_REST_Response|\WP_Error
         */
        public function remove_test_entry(\WP_REST_Request $request)
        {
            $table_id = $request->get_param('table_id');
            $record_id = $request->get_param('record_id');

            $result = $this->service->remove_test_entry(
                is_numeric($table_id) ? (int) $table_id : 0,
                is_numeric($record_id) ? (int) $record_id : 0
            );

            if (\is_wp_error($result)) {
                return $result;
            }
            return \rest_ensure_response($result);
        }

        /**
         * POST /wp-json/tablesome/v1/onboarding/load-sample-table
         *
         * @param \WP_REST_Request $request
         * @return \WP_REST_Response|\WP_Error
         */
        public function load_sample_table(\WP_REST_Request $request)
        {
            $result = $this->service->load_sample_table();
            if (\is_wp_error($result)) {
                return $result;
            }
            return \rest_ensure_response($result);
        }
    }
}
