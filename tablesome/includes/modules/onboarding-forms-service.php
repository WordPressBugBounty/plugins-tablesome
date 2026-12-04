<?php

namespace Tablesome\Includes\Modules;

use Tablesome\Includes\Domain\Form_Binding_Snapshot;
use Tablesome\Includes\Domain\Form_Ref;
use Tablesome\Includes\Domain\Synthetic_Entry_Builder;
use Tablesome\Includes\Domain\Trigger_Binding_Parser;
use Tablesome\Includes\Domain\Write_Outcome;
use Tablesome\Includes\Modules\Datatable\Record;
use Tablesome\Includes\Modules\Myque\TableCatalog;
use Tablesome\Includes\Modules\TablesomeDB\TablesomeDB;
use Tablesome\Includes\Modules\Workflow\Form_Table_Lock;
use Tablesome\Includes\Tracking\Breadcrumbs;
use Tablesome\Includes\Tracking\Controller as Tracking_Controller;
use Tablesome\Workflow_Library\Triggers\Cf7;
use Tablesome\Workflow_Library\Triggers\Elementor;
use Tablesome\Workflow_Library\Triggers\Fluent;
use Tablesome\Workflow_Library\Triggers\Forminator;
use Tablesome\Workflow_Library\Triggers\Gravity;
use Tablesome\Workflow_Library\Triggers\WP_Forms;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('\Tablesome\Includes\Modules\Onboarding_Forms_Service')) {
    /**
     * Detects forms across all 6 supported builders, classifies table bindings,
     * executes lock-guarded 1-click [TEST] row verification without side effects,
     * idempotently removes test entries, and loads on-demand sample tables.
     */
    class Onboarding_Forms_Service
    {
        const ELEMENTOR_FORMS_TRANSIENT = 'tablesome_onboarding_elementor_forms_v2';
        const ELEMENTOR_TRANSIENT_TTL = 300;
        const ELEMENTOR_SCAN_LIMIT = 50;
        const TEST_RECORD_META_KEY = '_tablesome_test_record_id';
        const TEST_ATTEMPT_META_KEY = '_tablesome_test_attempt_meta';

        /** @var array<string, array<string, mixed>> */
        private static $supported_builders = array(
            'cf7' => array(
                'class' => Cf7::class,
                'trigger_id' => 1,
                'label' => 'Contact Form 7',
            ),
            'wpforms' => array(
                'class' => WP_Forms::class,
                'trigger_id' => 2,
                'label' => 'WPForms',
            ),
            'elementor' => array(
                'class' => Elementor::class,
                'trigger_id' => 3,
                'label' => 'Elementor',
            ),
            'fluent' => array(
                'class' => Fluent::class,
                'trigger_id' => 7,
                'label' => 'Fluent Forms',
            ),
            'forminator' => array(
                'class' => Forminator::class,
                'trigger_id' => 4,
                'label' => 'Forminator',
            ),
            'gravity' => array(
                'class' => Gravity::class,
                'trigger_id' => 6,
                'label' => 'Gravity Forms',
            ),
        );

        public static function is_store_all_forms_enabled()
        {
            return (bool) \Tablesome\Includes\Settings\Tablesome_Getter::get('enabled_all_forms_entries');
        }

        public function __construct()
        {
            self::register_cache_hooks();
        }

        /**
         * @return bool
         */
        private function is_premium_binding_enabled()
        {
            return (bool) apply_filters(
                'tablesome/form_binding_is_premium',
                function_exists('can_use_tablesome_premium') ? can_use_tablesome_premium() : false
            );
        }

        /**
         * Handle postmeta mutations for Elementor data.
         *
         * @param int    $meta_id
         * @param int    $object_id
         * @param string $meta_key
         * @return void
         */
        public static function handle_meta_cache_invalidation($meta_id, $object_id, $meta_key)
        {
            if ($meta_key === '_elementor_data') {
                delete_transient(self::ELEMENTOR_FORMS_TRANSIENT);
            }
        }

        /**
         * Handle post lifecycle transitions for pages containing Elementor data.
         *
         * @param int $post_id
         * @return void
         */
        public static function handle_post_cache_invalidation($post_id)
        {
            if (get_post_type($post_id) === TABLESOME_CPT) {
                return;
            }
            if (get_post_meta((int) $post_id, '_elementor_data', true) !== '') {
                delete_transient(self::ELEMENTOR_FORMS_TRANSIENT);
            }
        }

        /**
         * Invalidate cached Elementor Pro form metadata immediately when Elementor postmeta changes.
         *
         * @return void
         */
        public static function register_cache_hooks()
        {
            if (!function_exists('add_action') || !function_exists('has_action')) {
                return;
            }

            if (!has_action('added_post_meta', array(self::class, 'handle_meta_cache_invalidation'))) {
                add_action('added_post_meta', array(self::class, 'handle_meta_cache_invalidation'), 10, 3);
            }
            if (!has_action('updated_post_meta', array(self::class, 'handle_meta_cache_invalidation'))) {
                add_action('updated_post_meta', array(self::class, 'handle_meta_cache_invalidation'), 10, 3);
            }
            if (!has_action('deleted_post_meta', array(self::class, 'handle_meta_cache_invalidation'))) {
                add_action('deleted_post_meta', array(self::class, 'handle_meta_cache_invalidation'), 10, 3);
            }
            if (!has_action('trashed_post', array(self::class, 'handle_post_cache_invalidation'))) {
                add_action('trashed_post', array(self::class, 'handle_post_cache_invalidation'), 10, 1);
            }
            if (!has_action('untrashed_post', array(self::class, 'handle_post_cache_invalidation'))) {
                add_action('untrashed_post', array(self::class, 'handle_post_cache_invalidation'), 10, 1);
            }
            if (!has_action('before_delete_post', array(self::class, 'handle_post_cache_invalidation'))) {
                add_action('before_delete_post', array(self::class, 'handle_post_cache_invalidation'), 10, 1);
            }
        }

        /**
         * Detect forms across all 6 supported builders and classify each against existing tables.
         *
         * @param bool $force_refresh
         * @return array<string, mixed>
         */
        public function get_detected_forms($force_refresh = false)
        {
            $active_builders = array();
            $raw_detected = $this->collect_all_forms((bool) $force_refresh, $active_builders);
            $table_meta_rows = $this->load_published_tables_context();
            $is_premium = $this->is_premium_binding_enabled();
            if (!empty($table_meta_rows)) {
                update_meta_cache('post', array_unique(array_column($table_meta_rows, 'table_id')));
            }

            $forms = array();
            $detected_builders = array();
            $unlinked_forms_count = 0;

            $test_record_ids = array();
            foreach ($raw_detected as $entry) {
                /** @var Form_Ref $ref */
                $ref = $entry['form_ref'];
                $snapshot = Trigger_Binding_Parser::inspect_many($table_meta_rows, $ref, $is_premium);
                $table_id = (int) $snapshot->table_id;
                $row_count = (int) $snapshot->row_count;
                $edit_url = $table_id > 0 ? $this->build_edit_url($table_id) : '';
                if ($table_id > 0 && !isset($test_record_ids[$table_id])) {
                    $test_record_ids[$table_id] = $this->resolve_active_test_record_id($table_id);
                }
                $has_test_entry = !empty($test_record_ids[$table_id]);

                if (!in_array($ref->integration, $detected_builders, true)) {
                    $detected_builders[] = $ref->integration;
                }

                if ($snapshot->needs_setup()) {
                    $unlinked_forms_count++;
                }

                $forms[] = array(
                    'integration' => $ref->integration,
                    'integration_label' => $ref->integration_label,
                    'form_id' => $ref->form_id,
                    'title' => $ref->title,
                    'status' => $snapshot->status,
                    'table_id' => $table_id,
                    'row_count' => $row_count,
                    'real_row_count' => max(0, $row_count - (int) $has_test_entry),
                    'edit_url' => $edit_url,
                    'has_test_entry' => $has_test_entry,
                );
            }

            return array(
                'forms' => $forms,
                'detected_forms_count' => count($forms),
                'supported_forms_count' => count($forms),
                // Historical field name. Counts both unlinked forms and workflows that need saving set up.
                'unlinked_forms_count' => $unlinked_forms_count,
                'detected_builders' => $detected_builders,
                'active_builders' => $active_builders,
                'store_all_forms_enabled' => self::is_store_all_forms_enabled(),
                'unmatched_builders' => Breadcrumbs::detect_unsupported_builders(),
                'first_clicks' => Breadcrumbs::get(),
            );
        }

        /**
         * Lock-guarded 1-Click Test & Open Table: creates or reuses an active add_row table,
         * writes one synthetic [TEST] row directly via Record without wp_mail/webhooks,
         * verifies record_id > 0, and records breadcrumb + form_table_verified telemetry.
         *
         * @param string     $integration
         * @param int|string $form_id
         * @param string     $title
         * @return array<string, mixed>|\WP_Error
         */
        public function test_form_table($integration, $form_id, $title = '')
        {
            $normalized_integration = is_scalar($integration) ? strtolower(trim((string) $integration)) : '';
            $normalized_form_id = is_scalar($form_id) ? trim((string) $form_id) : '';

            if (!isset(self::$supported_builders[$normalized_integration])) {
                return new \WP_Error(
                    'INVALID_INTEGRATION',
                    __('Unsupported form integration.', 'tablesome'),
                    array('status' => 400)
                );
            }

            if ($normalized_form_id === '' || $normalized_form_id === '0') {
                return new \WP_Error(
                    'INVALID_FORM_ID',
                    __('A valid form ID is required.', 'tablesome'),
                    array('status' => 400)
                );
            }

            $detected_entry = $this->find_detected_form($normalized_integration, $normalized_form_id);
            if ($detected_entry !== null) {
                $form_ref = $detected_entry['form_ref'];
                $declared_fields = $detected_entry['fields'];
            } else {
                $raw_title = is_scalar($title) ? trim((string) $title) : '';
                if ($raw_title === '') {
                    $raw_title = $this->resolve_raw_form_title($normalized_integration, $normalized_form_id);
                }
                $form_ref = new Form_Ref($normalized_integration, $normalized_form_id, $raw_title);
                $declared_fields = $this->get_declared_fields($normalized_integration, $normalized_form_id);
            }

            $timeout = (int) apply_filters('tablesome/form_table_lock_timeout', 5, $form_ref);
            $lock = new Form_Table_Lock();
            $attempt_id = $this->generate_attempt_id();
            $table_id = 0;

            $lock_outcome = $lock->with_lock($form_ref, function () use ($form_ref, $declared_fields, $attempt_id, &$table_id) {
                return $this->execute_locked_test_form_table($form_ref, $declared_fields, $attempt_id, $table_id);
            }, $timeout);

            if (empty($lock_outcome['acquired'])) {
                $this->emit_failed_verification_attempt($form_ref, $attempt_id, 'LOCK_BUSY', 0);
                return new \WP_Error(
                    'FORM_TABLE_LOCK_TIMEOUT',
                    __('Another request is currently setting up this form table. Please try again in a moment.', 'tablesome'),
                    array('status' => 409)
                );
            }

            $result = isset($lock_outcome['result']) ? $lock_outcome['result'] : null;
            if (\is_wp_error($result)) {
                $this->emit_failed_verification_attempt($form_ref, $attempt_id, $result->get_error_code(), $table_id);
                return $result;
            }
            if (!is_array($result) || empty($result['ok']) || empty($result['record_id']) || (int) $result['record_id'] <= 0) {
                return new \WP_Error(
                    'TEST_ENTRY_FAILED',
                    __('Could not persist the synthetic test entry.', 'tablesome'),
                    array('status' => 500)
                );
            }

            if ($result['attempt_id'] === $attempt_id) {
                Breadcrumbs::record('click:test_form:' . $form_ref->integration);
                $this->emit_verification_attempt($form_ref->integration, $attempt_id, $table_id, (int) $result['record_id'], false);
            }

            return $result;
        }

        /**
         * Idempotently remove the stored [TEST] entry row and clear postmeta.
         *
         * @param int $table_id
         * @param int $record_id
         * @return array<string, mixed>|\WP_Error
         */
        public function remove_test_entry($table_id, $record_id = 0)
        {
            $table_id = absint($table_id);
            $requested_record_id = absint($record_id);

            if ($table_id <= 0) {
                return new \WP_Error(
                    'INVALID_TABLE_ID',
                    __('A valid table ID is required.', 'tablesome'),
                    array('status' => 400)
                );
            }

            $post = get_post($table_id);
            if (!$post || $post->post_type !== TABLESOME_CPT || $post->post_status === 'trash') {
                return new \WP_Error(
                    'TABLE_NOT_FOUND',
                    __('The requested table was not found.', 'tablesome'),
                    array('status' => 404)
                );
            }

            $stored_record_id = (int) get_post_meta($table_id, self::TEST_RECORD_META_KEY, true);
            if ($stored_record_id > 0 && $requested_record_id > 0 && $requested_record_id !== $stored_record_id) {
                return new \WP_Error(
                    'TEST_RECORD_MISMATCH',
                    __('Only the generated test entry can be removed with this action.', 'tablesome'),
                    array('status' => 400)
                );
            }

            $target_record_id = $stored_record_id;
            if ($target_record_id <= 0) {
                delete_post_meta($table_id, self::TEST_RECORD_META_KEY);
                delete_post_meta($table_id, self::TEST_ATTEMPT_META_KEY);
                Breadcrumbs::record('click:remove_test');
                return array(
                    'ok' => true,
                    'table_id' => $table_id,
                    'record_id' => 0,
                    'already_removed' => true,
                );
            }

            $catalog = new TableCatalog();
            $myque = new \Tablesome\Includes\Modules\Myque\Myque();
            $table_name = $catalog->get_table_name($table_id, 0);

            $already_removed = true;
            if ($table_name !== '' && $this->records_table_exists($table_id, $catalog)) {
                $existing = $myque->get_row($target_record_id, array('table_name' => $table_name));
                if (!empty($existing)) {
                    global $wpdb;
                    $prev_error = $wpdb->last_error;
                    $wpdb->last_error = '';
                    $deleted = $myque->delete_record($table_name, $target_record_id);
                    $delete_error = $wpdb->last_error;
                    $wpdb->last_error = $prev_error;

                    if ($deleted === false && $delete_error !== '') {
                        return new \WP_Error(
                            'DELETE_TEST_ENTRY_FAILED',
                            __('Failed to delete the test entry from the database.', 'tablesome'),
                            array('status' => 500)
                        );
                    }
                    $already_removed = ($deleted === false || (int) $deleted === 0);
                }
            }

            delete_post_meta($table_id, self::TEST_RECORD_META_KEY);
            delete_post_meta($table_id, self::TEST_ATTEMPT_META_KEY);
            Breadcrumbs::record('click:remove_test');

            return array(
                'ok' => true,
                'table_id' => $table_id,
                'record_id' => $target_record_id,
                'already_removed' => $already_removed,
            );
        }

        /**
         * Confirm browser-side table open once the editor has rendered the persisted [TEST] row.
         *
         * @param int $table_id
         * @param int $record_id
         * @return array<string, mixed>|\WP_Error
         */
        public function confirm_table_open($table_id, $record_id)
        {
            $table_id = absint($table_id);
            $record_id = absint($record_id);

            if ($table_id <= 0 || $record_id <= 0) {
                return new \WP_Error(
                    'INVALID_CONFIRM_OPEN_PARAMS',
                    __('Valid table_id and record_id are required.', 'tablesome'),
                    array('status' => 400)
                );
            }

            $post = get_post($table_id);
            if (!$post || $post->post_type !== TABLESOME_CPT || $post->post_status === 'trash') {
                return new \WP_Error(
                    'TABLE_NOT_FOUND',
                    __('The requested table was not found.', 'tablesome'),
                    array('status' => 404)
                );
            }

            if (!current_user_can('edit_post', $table_id)) {
                return new \WP_Error(
                    'rest_forbidden',
                    __('You do not have permission to edit this table.', 'tablesome'),
                    array('status' => 403)
                );
            }

            $stored_record_id = (int) get_post_meta($table_id, self::TEST_RECORD_META_KEY, true);
            if ($stored_record_id <= 0 || $stored_record_id !== $record_id || !$this->record_exists_in_db($table_id, $record_id)) {
                return new \WP_Error(
                    'TEST_ENTRY_NOT_FOUND',
                    __('The synthetic test entry could not be verified in the database.', 'tablesome'),
                    array('status' => 404)
                );
            }

            $raw_attempt_meta = get_post_meta($table_id, self::TEST_ATTEMPT_META_KEY, true);
            $attempt_meta = is_array($raw_attempt_meta) ? $raw_attempt_meta : array();
            $attempt_id = isset($attempt_meta['attempt_id']) && is_scalar($attempt_meta['attempt_id'])
                ? trim((string) $attempt_meta['attempt_id'])
                : '';
            if ($attempt_id === '') {
                $attempt_id = $this->generate_attempt_id();
            }

            $integration = isset($attempt_meta['integration']) && is_scalar($attempt_meta['integration'])
                ? strtolower(trim((string) $attempt_meta['integration']))
                : '';
            if ($integration === '') {
                $triggers = get_tablesome_table_triggers($table_id);
                if (is_array($triggers) && isset($triggers[0]['integration']) && is_scalar($triggers[0]['integration'])) {
                    $integration = strtolower(trim((string) $triggers[0]['integration']));
                }
            }

            $already_confirmed = !empty($attempt_meta['open_confirmed'])
                && (!isset($attempt_meta['record_id']) || (int) $attempt_meta['record_id'] === $record_id);

            if ($already_confirmed) {
                return array(
                    'ok' => true,
                    'table_id' => $table_id,
                    'record_id' => $record_id,
                    'confirmed' => true,
                    'already_confirmed' => true,
                    'attempt_id' => $attempt_id,
                );
            }

            $attempt_meta['attempt_id'] = $attempt_id;
            $attempt_meta['record_id'] = $record_id;
            $attempt_meta['integration'] = $integration;
            $attempt_meta['open_confirmed'] = true;
            if (empty($attempt_meta['created_at'])) {
                $attempt_meta['created_at'] = time();
            }
            $attempt_meta['confirmed_at'] = time();
            update_post_meta($table_id, self::TEST_ATTEMPT_META_KEY, $attempt_meta);

            Breadcrumbs::record('open:table');
            $this->emit_verification_attempt($integration, $attempt_id, $table_id, $record_id, true);

            return array(
                'ok' => true,
                'table_id' => $table_id,
                'record_id' => $record_id,
                'confirmed' => true,
                'already_confirmed' => false,
                'attempt_id' => $attempt_id,
            );
        }

        /**
         * Create or open the static-asset Sample Table on demand (zero Media Library sideloading).
         *
         * @return array<string, mixed>|\WP_Error
         */
        public function load_sample_table()
        {
            $existing_id = (int) get_option(TABLESOME_SAMPLE_TABLE_OPTION, 0);
            $reused = false;
            if ($existing_id > 0) {
                $existing_post = get_post($existing_id);
                if ($existing_post && $existing_post->post_type === TABLESOME_CPT && $existing_post->post_status !== 'trash') {
                    $reused = true;
                }
            }

            $onboarding = new Onboarding();
            $table_id = (int) $onboarding->create_sample_table();
            if ($table_id <= 0) {
                return new \WP_Error(
                    'SAMPLE_TABLE_FAILED',
                    __('Unable to create sample table.', 'tablesome'),
                    array('status' => 500)
                );
            }

            Breadcrumbs::record('click:sample_table');

            return array(
                'ok' => true,
                'table_id' => $table_id,
                'edit_url' => $this->build_edit_url($table_id),
                'reused_table' => $reused,
            );
        }

        /**
         * Record an onboarding breadcrumb code via Tracking\Breadcrumbs.
         *
         * @param mixed $code
         * @return array<string, mixed>|\WP_Error
         */
        public function record_breadcrumb($code)
        {
            $code = \Tablesome\Includes\Domain\Domain_Values::sanitize_breadcrumb_code($code);
            if ($code === null) {
                return new \WP_Error(
                    'INVALID_BREADCRUMB',
                    __('A valid breadcrumb code is required.', 'tablesome'),
                    array('status' => 400)
                );
            }

            if (!(new Tracking_Controller())->can_track()) {
                return array('ok' => true, 'recorded' => false, 'first_clicks' => array(), 'outcome' => 'unavailable');
            }

            $before = Breadcrumbs::get();
            $stored = Breadcrumbs::record($code, $outcome);

            return array(
                'ok' => $outcome !== 'storage_failed',
                'recorded' => $outcome === 'recorded' && !in_array($code, $before, true),
                'first_clicks' => $stored,
                'outcome' => $outcome,
            );
        }

        /**
         * @param Form_Ref                 $form_ref
         * @param array<int, mixed>        $declared_fields
         * @param string                   $attempt_id
         * @param int                      $table_id
         * @return array<string, mixed>|\WP_Error
         */
        private function execute_locked_test_form_table(Form_Ref $form_ref, array $declared_fields, $attempt_id, &$table_id)
        {
            $table_meta_rows = $this->load_published_tables_context();
            $is_premium = $this->is_premium_binding_enabled();
            $snapshot = Trigger_Binding_Parser::inspect_many($table_meta_rows, $form_ref, $is_premium);

            $tablesome_db = new TablesomeDB();
            $synthetic = Synthetic_Entry_Builder::build($form_ref, $declared_fields, home_url('/'));
            $trigger_id = isset(self::$supported_builders[$form_ref->integration]['trigger_id'])
                ? (int) self::$supported_builders[$form_ref->integration]['trigger_id']
                : 0;

            $table_id = 0;
            $reused_table = false;
            $insert_row = array();
            $rank_order = '0|100000:';

            if ($snapshot->is_linked() && $snapshot->table_id > 0) {
                $candidate_post = get_post((int) $snapshot->table_id);
                if ($candidate_post && $candidate_post->post_type === TABLESOME_CPT && in_array($candidate_post->post_status, array('publish', 'private'), true)) {
                    $table_id = (int) $candidate_post->ID;
                    $reused_table = true;
                }
            }

            if ($reused_table) {
                $existing_meta = get_tablesome_data($table_id);
                $existing_cols = is_array($existing_meta) && isset($existing_meta['columns']) && is_array($existing_meta['columns'])
                    ? $existing_meta['columns']
                    : array();

                if (empty($existing_cols)) {
                    $existing_meta = set_tablesome_data($table_id, $synthetic['table_meta']);
                    $this->update_table_match_columns($table_id, $form_ref, $synthetic['match_columns']);
                    $instance = $tablesome_db->create_table_instance($table_id, $existing_meta);
                    if (empty($instance) || empty($instance->ok)) {
                        return new \WP_Error(
                            'TABLE_STORAGE_FAILED',
                            __('Could not prepare the table storage schema.', 'tablesome'),
                            array('status' => 500)
                        );
                    }
                    $insert_row = $synthetic['db_row'];
                    $rank_order = isset($synthetic['row']['rank_order']) ? (string) $synthetic['row']['rank_order'] : '0|100000:';
                } else {
                    $instance = $tablesome_db->create_table_instance($table_id, $existing_meta);
                    if (empty($instance) || empty($instance->ok)) {
                        return new \WP_Error(
                            'TABLE_STORAGE_FAILED',
                            __('Could not prepare the table storage schema.', 'tablesome'),
                            array('status' => 500)
                        );
                    }

                    $existing_test_record_id = $this->resolve_active_test_record_id($table_id);
                    if ($existing_test_record_id > 0) {
                        return $this->build_reused_test_entry_response(
                            $form_ref,
                            $table_id,
                            $existing_test_record_id,
                            $attempt_id,
                            !empty($synthetic['is_fallback_only'])
                        );
                    }

                    $insert_row = $this->map_synthetic_row_to_existing_columns($existing_cols, $synthetic, $form_ref, $table_id);
                    $rank_order = ($snapshot->row_count > 0) ? '' : (isset($synthetic['row']['rank_order']) ? (string) $synthetic['row']['rank_order'] : '0|100000:');
                }
            } else {
                $post_slug = sanitize_title($form_ref->title);
                if ($post_slug === '') {
                    $post_slug = 'form-' . sanitize_key($form_ref->integration) . '-' . sanitize_title($form_ref->form_id);
                }

                $inserted_post = wp_insert_post(wp_slash(array(
                    'post_title' => $form_ref->title,
                    'post_name' => $post_slug,
                    'post_type' => TABLESOME_CPT,
                    'post_content' => 'Tablesome Table',
                    'post_status' => 'publish',
                )), true);

                if (\is_wp_error($inserted_post) || empty($inserted_post)) {
                    return new \WP_Error(
                        'TABLE_POST_CREATE_FAILED',
                        __('Unable to create table post.', 'tablesome'),
                        array('status' => 500)
                    );
                }

                $table_id = (int) $inserted_post;
                $saved_meta = set_tablesome_data($table_id, $synthetic['table_meta']);

                $stored_form_id = ($form_ref->integration !== 'elementor' && ctype_digit($form_ref->form_id))
                    ? (int) $form_ref->form_id
                    : $form_ref->form_id;

                $triggers_meta = array(
                    array(
                        'integration' => $form_ref->integration,
                        'status' => 1,
                        'trigger_id' => $trigger_id,
                        'form_id' => $stored_form_id,
                        'actions' => array(
                            array(
                                'integration' => 'tablesome',
                                'action_id' => 1,
                                'status' => 1,
                                'autodetect_enabled' => 1,
                                'match_columns' => $synthetic['match_columns'],
                            ),
                        ),
                    ),
                );
                $trigger_write_result = set_tablesome_table_triggers($table_id, $triggers_meta);
                $saved_triggers = get_tablesome_table_triggers($table_id);
                $binding = Trigger_Binding_Parser::inspect($saved_triggers, $form_ref, $table_id, 0, $is_premium);

                if (
                    !is_array($trigger_write_result) ||
                    empty($trigger_write_result) ||
                    !is_array($saved_triggers) ||
                    empty($saved_triggers) ||
                    $binding->has_active_add_row !== true
                ) {
                    $this->rollback_created_table($table_id, $tablesome_db, false);
                    return new \WP_Error(
                        'TABLE_TRIGGER_SAVE_FAILED',
                        __('Could not save the form trigger configuration for this table.', 'tablesome'),
                        array('status' => 500)
                    );
                }

                $instance = $tablesome_db->create_table_instance($table_id, $saved_meta);
                if (empty($instance) || empty($instance->ok)) {
                    $this->rollback_created_table($table_id, $tablesome_db, true);
                    return new \WP_Error(
                        'TABLE_STORAGE_FAILED',
                        __('Could not create the physical table schema.', 'tablesome'),
                        array('status' => 500)
                    );
                }

                $insert_row = $synthetic['db_row'];
                $rank_order = isset($synthetic['row']['rank_order']) ? (string) $synthetic['row']['rank_order'] : '0|100000:';
            }

            $record = new Record();
            $insert_payload = array_merge($insert_row, array(
                'post_id' => $table_id,
                'rank_order' => $rank_order,
            ));

            $write_result = $record->insert_with_outcome($insert_payload);
            $outcome = isset($write_result['outcome']) && $write_result['outcome'] instanceof Write_Outcome
                ? $write_result['outcome']
                : Write_Outcome::failed('Write outcome missing.', 'missing_outcome');
            $record_id = $outcome->is_persisted() ? (int) $outcome->record_id : 0;

            if (!$outcome->is_persisted() || $record_id <= 0) {
                if (!$reused_table && $table_id > 0) {
                    $this->rollback_created_table($table_id, $tablesome_db, true);
                }
                return new \WP_Error(
                    'TEST_ENTRY_INSERT_FAILED',
                    $outcome->error_message !== '' ? $outcome->error_message : __('Failed to persist synthetic test entry.', 'tablesome'),
                    array('status' => 500)
                );
            }

            update_post_meta($table_id, self::TEST_RECORD_META_KEY, $record_id);
            update_post_meta($table_id, self::TEST_ATTEMPT_META_KEY, array(
                'attempt_id' => $attempt_id,
                'record_id' => $record_id,
                'integration' => $form_ref->integration,
                'open_confirmed' => false,
                'created_at' => time(),
            ));

            return array(
                'ok' => true,
                'table_id' => $table_id,
                'record_id' => $record_id,
                'edit_url' => $this->build_edit_url($table_id),
                'reused_table' => $reused_table,
                'reused_test_entry' => false,
                'is_fallback_only' => !empty($synthetic['is_fallback_only']),
                'attempt_id' => $attempt_id,
            );
        }

        /**
         * Reuse an outstanding synthetic [TEST] row without inserting duplicates or emitting duplicate attempts.
         *
         * @param Form_Ref $form_ref
         * @param int      $table_id
         * @param int      $existing_record_id
         * @param string   $fallback_attempt_id
         * @param bool     $is_fallback_only
         * @return array<string, mixed>
         */
        private function build_reused_test_entry_response(
            Form_Ref $form_ref,
            $table_id,
            $existing_record_id,
            $fallback_attempt_id,
            $is_fallback_only
        ) {
            $raw_meta = get_post_meta($table_id, self::TEST_ATTEMPT_META_KEY, true);
            $has_recorded_attempt = is_array($raw_meta)
                && !empty($raw_meta['attempt_id'])
                && is_scalar($raw_meta['attempt_id'])
                && (!isset($raw_meta['record_id']) || (int) $raw_meta['record_id'] === $existing_record_id);

            if ($has_recorded_attempt) {
                $attempt_id = trim((string) $raw_meta['attempt_id']);
            } else {
                $attempt_id = $fallback_attempt_id;
                update_post_meta($table_id, self::TEST_ATTEMPT_META_KEY, array(
                    'attempt_id' => $attempt_id,
                    'record_id' => $existing_record_id,
                    'integration' => $form_ref->integration,
                    'open_confirmed' => false,
                    'created_at' => time(),
                ));
            }

            return array(
                'ok' => true,
                'table_id' => $table_id,
                'record_id' => $existing_record_id,
                'edit_url' => $this->build_edit_url($table_id),
                'reused_table' => true,
                'reused_test_entry' => true,
                'is_fallback_only' => $is_fallback_only,
                'attempt_id' => $attempt_id,
            );
        }

        /**
         * @return string
         */
        private function generate_attempt_id()
        {
            if (function_exists('wp_generate_uuid4')) {
                return 'att_' . str_replace('-', '', (string) wp_generate_uuid4());
            }
            return 'att_' . bin2hex(random_bytes(8));
        }

        /**
         * @param string $integration
         * @param string $attempt_id
         * @param int    $table_id
         * @param int    $record_id
         * @param bool   $table_opened
         * @return void
         */
        private function emit_verification_attempt($integration, $attempt_id, $table_id, $record_id, $table_opened)
        {
            $tracking = new Tracking_Controller();
            $tracking->track_form_table_verified(array(
                'status' => 'success',
                'response_status' => 'success',
                'success' => true,
                'table_id' => (int) $table_id,
                'record_id' => (int) $record_id,
                'integration' => $integration,
                'verification_mode' => 'one_click_test',
                'table_opened' => (bool) $table_opened,
                'attempt_id' => $attempt_id,
            ));
        }

        /**
         * @param Form_Ref $form_ref
         * @param string   $attempt_id
         * @param string   $error_code
         * @param int      $table_id
         * @return void
         */
        private function emit_failed_verification_attempt(Form_Ref $form_ref, $attempt_id, $error_code, $table_id = 0)
        {
            $tracking = new Tracking_Controller();
            $tracking->track_form_table_verified(array(
                'status' => 'failed',
                'response_status' => 'failed',
                'success' => false,
                'table_id' => max(0, (int) $table_id),
                'record_id' => 0,
                'integration' => $form_ref->integration,
                'verification_mode' => 'one_click_test',
                'table_opened' => false,
                'attempt_id' => $attempt_id,
                'error_code' => $error_code,
            ));
        }

        /**
         * @param int         $table_id
         * @param TablesomeDB $tablesome_db
         * @param bool        $force_drop_storage
         * @return void
         */
        private function rollback_created_table($table_id, TablesomeDB $tablesome_db, $force_drop_storage = false)
        {
            $table_id = absint($table_id);
            if ($table_id <= 0) {
                return;
            }

            if ($force_drop_storage || $this->records_table_exists($table_id, new TableCatalog())) {
                $tablesome_db->delete_table($table_id);
            }
            wp_delete_post($table_id, true);
        }

        /**
         * Clear metadata for a removed record without touching a newer test entry.
         */
        public static function clear_test_entry_metadata($table_id, $record_id)
        {
            if ($record_id <= 0) {
                return;
            }
            $attempt = get_post_meta($table_id, self::TEST_ATTEMPT_META_KEY, true);
            if (delete_post_meta($table_id, self::TEST_RECORD_META_KEY, $record_id)
                && is_array($attempt)
                && (!isset($attempt['record_id']) || (int) $attempt['record_id'] === $record_id)) {
                delete_post_meta($table_id, self::TEST_ATTEMPT_META_KEY, $attempt);
            }
        }

        public function resolve_active_test_record_id($table_id)
        {
            $record_id = (int) get_post_meta($table_id, self::TEST_RECORD_META_KEY, true);
            if ($record_id <= 0) {
                return 0;
            }
            if ($this->record_exists_in_db($table_id, $record_id)) {
                return $record_id;
            }

            self::clear_test_entry_metadata($table_id, $record_id);
            return 0;
        }

        /**
         * Verify a record row actually exists in the physical DB table.
         *
         * @param int $table_id
         * @param int $record_id
         * @return bool
         */
        private function record_exists_in_db($table_id, $record_id)
        {
            $table_id = absint($table_id);
            $record_id = absint($record_id);
            if ($table_id <= 0 || $record_id <= 0) {
                return false;
            }

            $catalog = new TableCatalog();
            if (!$this->records_table_exists($table_id, $catalog)) {
                return false;
            }

            $table_name = $catalog->get_table_name($table_id);
            if ($table_name === '') {
                return false;
            }

            global $wpdb;
            $sql = $wpdb->prepare('SELECT id FROM %1s WHERE id = %d LIMIT 1', esc_sql($table_name), $record_id);
            if (!is_string($sql) || $sql === '') {
                return false;
            }

            $found = $wpdb->get_var($sql);
            return is_numeric($found) && (int) $found === $record_id;
        }

        /**
         * @param int $table_id
         * @return string
         */
        public function build_edit_url($table_id)
        {
            return admin_url(
                'edit.php?post_type=' . TABLESOME_CPT . '&action=edit&post=' . absint($table_id) . '&page=tablesome_admin_page'
            );
        }

        /**
         * Summarize the same bounded form discovery used by the onboarding screen.
         *
         * @return array<string, mixed>
         */
        public function get_supported_forms_summary()
        {
            $active_builders = array();
            $detected = $this->collect_all_forms(false, $active_builders);
            $forms = array();
            foreach ($detected as $entry) {
                $ref = $entry['form_ref'];
                $forms[] = array(
                    'integration' => $ref->integration,
                    'id' => $ref->form_id,
                    'title' => $ref->title,
                );
            }

            return array(
                'supported_forms_count' => count($forms),
                'detected_builders' => array_values(array_unique(array_column($forms, 'integration'))),
                'forms' => $forms,
            );
        }

        /**
         * @param bool $force_refresh
         * @param array<int, string> $active_builders
         * @return array<int, array<string, mixed>>
         */
        private function collect_all_forms($force_refresh, array &$active_builders)
        {
            $all = array();
            foreach (self::$supported_builders as $integration => $meta) {
                $class_name = $meta['class'];
                if (!class_exists($class_name)) {
                    continue;
                }
                $trigger = new $class_name();
                if (!$this->is_builder_active($integration, $trigger)) {
                    continue;
                }
                $active_builders[] = $integration;
                $forms = $this->detect_forms_for_integration($integration, $trigger, $force_refresh);
                foreach ($forms as $form) {
                    $all[] = $form;
                }
            }
            return $all;
        }

        /**
         * @param string $integration
         * @param object $trigger
         * @return bool
         */
        private function is_builder_active($integration, $trigger)
        {
            $config = method_exists($trigger, 'get_config') ? $trigger->get_config() : array();
            $is_active = !empty($config['is_active']);

            if ($integration === 'elementor' && !$is_active) {
                $is_active = defined('ELEMENTOR_PRO_PATH') || class_exists('\ElementorPro\Plugin');
            }

            if ($integration === 'cf7' && !$is_active && post_type_exists('wpcf7_contact_form')) {
                $is_active = class_exists('WPCF7');
            }

            return (bool) apply_filters('tablesome/onboarding_builder_active', $is_active, $integration, $trigger);
        }

        /**
         * @param string $integration
         * @param object $trigger
         * @param bool   $force_refresh
         * @return array<int, array<string, mixed>>
         */
        private function detect_forms_for_integration($integration, $trigger, $force_refresh = false)
        {
            $raw_items = array();

            if ($integration === 'cf7') {
                if (post_type_exists('wpcf7_contact_form')) {
                    $posts = get_posts(array(
                        'post_type' => 'wpcf7_contact_form',
                        'post_status' => 'publish',
                        'numberposts' => -1,
                    ));
                    if (is_array($posts)) {
                        foreach ($posts as $post) {
                            $raw_items[] = array(
                                'id' => (string) $post->ID,
                                'title' => (string) $post->post_title,
                                'fields' => null,
                            );
                        }
                    }
                }
            } elseif ($integration === 'wpforms') {
                if (function_exists('wpforms') && is_object(wpforms()) && !empty(wpforms()->form) && method_exists(wpforms()->form, 'get')) {
                    $forms = wpforms()->form->get('');
                    if (is_array($forms)) {
                        foreach ($forms as $post) {
                            $raw_items[] = array(
                                'id' => (string) $post->ID,
                                'title' => isset($post->post_title) ? (string) $post->post_title : '',
                                'fields' => null,
                            );
                        }
                    }
                }
            } elseif ($integration === 'fluent') {
                if (Fluent::is_active() && method_exists(wpFluent()->table('fluentform_forms'), 'get')) {
                    $forms = wpFluent()->table('fluentform_forms')
                        ->select(array('id', 'title'))
                        ->orderBy('id', 'DESC')
                        ->get();
                    if (is_array($forms)) {
                        foreach ($forms as $form) {
                            $raw_items[] = array(
                                'id' => (string) $form->id,
                                'title' => isset($form->title) ? (string) $form->title : '',
                                'fields' => null,
                            );
                        }
                    }
                }
            } elseif ($integration === 'forminator') {
                if (class_exists('Forminator') && class_exists('Forminator_API')) {
                    $forms = \Forminator_API::get_forms(null, 1, -1, '');
                    if (!is_wp_error($forms) && is_array($forms)) {
                        foreach ($forms as $form) {
                            $raw_items[] = array(
                                'id' => (string) $form->id,
                                'title' => isset($form->settings['formName']) ? (string) $form->settings['formName'] : '',
                                'fields' => null,
                            );
                        }
                    }
                }
            } elseif ($integration === 'gravity') {
                if (class_exists('GFForms') && class_exists('GFAPI')) {
                    $forms = \GFAPI::get_forms();
                    if (is_array($forms)) {
                        foreach ($forms as $form) {
                            $raw_items[] = array(
                                'id' => isset($form['id']) ? (string) $form['id'] : '',
                                'title' => isset($form['title']) ? (string) $form['title'] : '',
                                'fields' => null,
                            );
                        }
                    }
                }
            } elseif ($integration === 'elementor') {
                $raw_items = $this->get_elementor_forms($trigger, $force_refresh);
            }

            $filtered = apply_filters('tablesome/onboarding_builder_forms', $raw_items, $integration);
            if (!is_array($filtered)) {
                $filtered = $raw_items;
            }

            $out = array();
            $seen = array();
            foreach ($filtered as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $id = '';
                if (isset($item['id']) && is_scalar($item['id'])) {
                    $id = trim((string) $item['id']);
                } elseif (isset($item['form_id']) && is_scalar($item['form_id'])) {
                    $id = trim((string) $item['form_id']);
                }
                if ($id === '' || $id === '0') {
                    continue;
                }

                $raw_title = '';
                if (isset($item['title']) && is_scalar($item['title'])) {
                    $raw_title = (string) $item['title'];
                } elseif (isset($item['label']) && is_scalar($item['label'])) {
                    $raw_title = (string) preg_replace('/\s*\(ID:\s*[^)]+\)\s*$/', '', (string) $item['label']);
                }

                $form_ref = new Form_Ref($integration, $id, $raw_title);
                $dedupe_key = $form_ref->key();
                if (isset($seen[$dedupe_key])) {
                    continue;
                }
                $seen[$dedupe_key] = true;

                $out[] = array(
                    'form_ref' => $form_ref,
                    'fields' => isset($item['fields']) && is_array($item['fields']) ? $item['fields'] : null,
                );
            }

            return $out;
        }

        /**
         * Bounded LIMIT 50 query + 5-minute transient for Elementor Pro form widgets.
         *
         * @param object $trigger
         * @param bool   $force_refresh
         * @return array<int, array<string, mixed>>
         */
        private function get_elementor_forms($trigger, $force_refresh = false)
        {
            if (!$force_refresh) {
                $cached = get_transient(self::ELEMENTOR_FORMS_TRANSIENT);
                if (is_array($cached)) {
                    return $cached;
                }
            }

            global $wpdb;
            $like_pattern = '%' . $wpdb->esc_like('form_fields') . '%';
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT p.ID AS post_id, pm.meta_value
                     FROM {$wpdb->postmeta} pm
                     INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                     WHERE p.post_type <> %s
                     AND p.post_status = %s
                     AND pm.meta_key = %s
                     AND pm.meta_value LIKE %s
                     ORDER BY p.ID DESC
                     LIMIT %d",
                    'revision',
                    'publish',
                    '_elementor_data',
                    $like_pattern,
                    self::ELEMENTOR_SCAN_LIMIT
                )
            );

            $unsupported = property_exists($trigger, 'unsupported_formats') && is_array($trigger->unsupported_formats)
                ? $trigger->unsupported_formats
                : array('hidden', 'password', 'acceptance', 'step', 'recaptcha', 'recaptcha_v3', 'honeypot', 'time', 'html');

            $forms = array();
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    $decoded = json_decode(isset($row->meta_value) ? (string) $row->meta_value : '');
                    if (!is_array($decoded)) {
                        continue;
                    }
                    $widgets = $this->extract_elementor_form_widgets($decoded);
                    foreach ($widgets as $widget) {
                        $form_id = isset($widget->id) && is_scalar($widget->id) ? trim((string) $widget->id) : '';
                        if ($form_id === '') {
                            continue;
                        }
                        $form_name = (isset($widget->settings) && is_object($widget->settings) && isset($widget->settings->form_name) && is_scalar($widget->settings->form_name))
                            ? (string) $widget->settings->form_name
                            : '';
                        $fields = $this->extract_elementor_widget_fields($widget, $unsupported);
                        $forms[] = array(
                            'id' => $form_id,
                            'title' => $form_name,
                            'fields' => $fields,
                        );
                    }
                }
            }

            set_transient(self::ELEMENTOR_FORMS_TRANSIENT, $forms, self::ELEMENTOR_TRANSIENT_TTL);
            return $forms;
        }

        /**
         * @param array<int, mixed> $elements
         * @return array<int, object>
         */
        private function extract_elementor_form_widgets(array $elements)
        {
            $found = array();
            foreach ($elements as $element) {
                if (!is_object($element)) {
                    continue;
                }
                if (
                    isset($element->elType, $element->widgetType)
                    && $element->elType === 'widget'
                    && $element->widgetType === 'form'
                ) {
                    $found[] = $element;
                }
                if (isset($element->elements) && is_array($element->elements) && !empty($element->elements)) {
                    $found = array_merge($found, $this->extract_elementor_form_widgets($element->elements));
                }
            }
            return $found;
        }

        /**
         * @param object            $widget
         * @param array<int,string> $unsupported
         * @return array<int, array<string, mixed>>
         */
        private function extract_elementor_widget_fields($widget, array $unsupported)
        {
            $fields = array();
            if (!isset($widget->settings->form_fields) || !is_array($widget->settings->form_fields)) {
                return $fields;
            }

            foreach ($widget->settings->form_fields as $field) {
                if (!is_object($field)) {
                    continue;
                }
                $type = isset($field->field_type) && is_scalar($field->field_type) && trim((string) $field->field_type) !== ''
                    ? trim((string) $field->field_type)
                    : 'text';
                if (in_array($type, $unsupported, true)) {
                    continue;
                }
                $field_id = isset($field->custom_id) && is_scalar($field->custom_id) ? trim((string) $field->custom_id) : '';
                if ($field_id === '') {
                    continue;
                }
                $label = isset($field->field_label) && is_scalar($field->field_label) && trim((string) $field->field_label) !== ''
                    ? trim((string) $field->field_label)
                    : $field_id;

                $descriptor = array(
                    'id' => $field_id,
                    'label' => $label,
                    'field_type' => $type,
                );
                if (class_exists(Elementor::class) && method_exists(Elementor::class, 'get_options')) {
                    $options = Elementor::get_options($field);
                    if (!empty($options)) {
                        $descriptor['options'] = $options;
                    }
                }
                $fields[] = $descriptor;
            }

            return $fields;
        }

        /**
         * @param string $integration
         * @param string $form_id
         * @return array<string, mixed>|null
         */
        private function find_detected_form($integration, $form_id)
        {
            if (!isset(self::$supported_builders[$integration])) {
                return null;
            }
            $class_name = self::$supported_builders[$integration]['class'];
            if (!class_exists($class_name)) {
                return null;
            }
            $trigger = new $class_name();
            if (!$this->is_builder_active($integration, $trigger)) {
                return null;
            }

            $forms = $this->detect_forms_for_integration($integration, $trigger, false);
            foreach ($forms as $entry) {
                if ($entry['form_ref']->form_id === $form_id) {
                    $entry['fields'] = $entry['fields'] ?? $this->get_declared_fields($integration, $form_id, $trigger);
                    return $entry;
                }
            }
            return null;
        }

        /**
         * @param string $integration
         * @param string $form_id
         * @return string
         */
        private function resolve_raw_form_title($integration, $form_id)
        {
            if ($integration === 'cf7' && is_numeric($form_id)) {
                $post = get_post((int) $form_id);
                if ($post && $post->post_type === 'wpcf7_contact_form') {
                    return (string) $post->post_title;
                }
            }
            return '';
        }

        /**
         * @param string      $integration
         * @param string      $form_id
         * @param object|null $trigger
         * @return array<int, array<string, mixed>>
         */
        private function get_declared_fields($integration, $form_id, $trigger = null)
        {
            $fields = array();

            if ($integration === 'elementor') {
                if ($trigger === null && class_exists(Elementor::class)) {
                    $trigger = new Elementor();
                }
                if ($trigger !== null) {
                    $cached_or_live = $this->get_elementor_forms($trigger, false);
                    foreach ($cached_or_live as $form) {
                        if (isset($form['id']) && (string) $form['id'] === (string) $form_id) {
                            $fields = isset($form['fields']) && is_array($form['fields']) ? $form['fields'] : array();
                            break;
                        }
                    }
                }
            } else {
                if ($trigger === null && isset(self::$supported_builders[$integration])) {
                    $class_name = self::$supported_builders[$integration]['class'];
                    if (class_exists($class_name)) {
                        $trigger = new $class_name();
                    }
                }
                if ($trigger !== null && method_exists($trigger, 'get_post_fields')) {
                    $lookup_id = ctype_digit((string) $form_id) ? (int) $form_id : $form_id;
                    $raw = $trigger->get_post_fields($lookup_id);
                    $fields = is_array($raw) ? $raw : array();
                }
            }

            $filtered = apply_filters('tablesome/onboarding_builder_fields', $fields, $integration, $form_id);
            return is_array($filtered) ? $filtered : $fields;
        }

        /**
         * Load all non-trashed (publish/private) Tablesome tables with trigger postmeta and row counts.
         *
         * @return array<int, array<string, mixed>>
         */
        private function load_published_tables_context()
        {
            global $wpdb;

            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT p.ID AS table_id, pm.meta_value
                     FROM {$wpdb->postmeta} pm
                     INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                     WHERE p.post_type = %s
                     AND (p.post_status = %s OR p.post_status = %s)
                     AND pm.meta_key = %s
                     ORDER BY p.ID ASC",
                    TABLESOME_CPT,
                    'publish',
                    'private',
                    'tablesome_table_triggers'
                )
            );

            if (!is_array($rows) || empty($rows)) {
                return array();
            }

            $catalog = new TableCatalog();
            $myque = new \Tablesome\Includes\Modules\Myque\Myque();
            $row_counts = array();
            $out = array();

            foreach ($rows as $row) {
                $table_id = isset($row->table_id) ? (int) $row->table_id : 0;
                if ($table_id <= 0) {
                    continue;
                }

                if (!isset($row_counts[$table_id])) {
                    $row_counts[$table_id] = $this->records_table_exists($table_id, $catalog)
                        ? max(0, (int) $myque->get_row_count($table_id))
                        : 0;
                }

                $out[] = array(
                    'table_id' => $table_id,
                    'row_count' => $row_counts[$table_id],
                    'meta_value' => isset($row->meta_value) ? $row->meta_value : '',
                );
            }

            return $out;
        }

        /**
         * Probe physical/temporary records table safely without emitting SQL errors.
         *
         * @param int          $table_id
         * @param TableCatalog $catalog
         * @return bool
         */
        private function records_table_exists($table_id, TableCatalog $catalog)
        {
            global $wpdb;
            $table_name = $catalog->get_table_name($table_id);
            if ($table_name === '') {
                return false;
            }

            $table_name_escaped = esc_sql($table_name);
            $sql = $wpdb->prepare('SELECT 1 FROM %1s LIMIT 0', $table_name_escaped);
            if (!is_string($sql) || $sql === '') {
                return false;
            }

            $suppress = $wpdb->suppress_errors(true);
            $prev_error = $wpdb->last_error;
            $wpdb->last_error = '';
            $wpdb->query($sql);
            $exists = ($wpdb->last_error === '');
            $wpdb->last_error = $prev_error;
            $wpdb->suppress_errors($suppress);

            return $exists;
        }

        /**
         * @param int                    $table_id
         * @param Form_Ref               $form_ref
         * @param array<int, mixed>      $match_columns
         * @return void
         */
        private function update_table_match_columns($table_id, Form_Ref $form_ref, array $match_columns)
        {
            $triggers = get_tablesome_table_triggers($table_id);
            if (!is_array($triggers) || empty($triggers)) {
                return;
            }

            $updated = false;
            foreach ($triggers as $t_idx => $trigger) {
                if (!is_array($trigger)) {
                    continue;
                }
                $t_integration = isset($trigger['integration']) ? strtolower(trim((string) $trigger['integration'])) : '';
                $t_form_id = isset($trigger['form_id']) ? trim((string) $trigger['form_id']) : '';
                if ($t_integration !== $form_ref->integration || $t_form_id !== $form_ref->form_id) {
                    continue;
                }
                if (!isset($trigger['actions']) || !is_array($trigger['actions'])) {
                    continue;
                }
                foreach ($trigger['actions'] as $a_idx => $action) {
                    if (is_array($action) && isset($action['action_id']) && (int) $action['action_id'] === 1) {
                        $triggers[$t_idx]['actions'][$a_idx]['match_columns'] = $match_columns;
                        $updated = true;
                        break 2;
                    }
                }
            }

            if ($updated) {
                set_tablesome_table_triggers($table_id, $triggers);
            }
        }

        /**
         * Build a DB row matching an existing table's physical columns when reusing a linked table.
         *
         * @param array<int, array<string, mixed>> $existing_columns
         * @param array<string, mixed>             $synthetic
         * @param Form_Ref                         $form_ref
         * @param int                              $table_id
         * @return array<string, mixed>
         */
        private function map_synthetic_row_to_existing_columns(array $existing_columns, array $synthetic, Form_Ref $form_ref, $table_id)
        {
            $triggers = get_tablesome_table_triggers($table_id);
            $mapped_by_col = array();

            if (is_array($triggers)) {
                foreach ($triggers as $trigger) {
                    if (!is_array($trigger)) {
                        continue;
                    }
                    $t_int = isset($trigger['integration']) ? strtolower(trim((string) $trigger['integration'])) : '';
                    $t_fid = isset($trigger['form_id']) ? trim((string) $trigger['form_id']) : '';
                    if ($t_int !== $form_ref->integration || $t_fid !== $form_ref->form_id) {
                        continue;
                    }
                    $actions = isset($trigger['actions']) && is_array($trigger['actions']) ? $trigger['actions'] : array();
                    foreach ($actions as $action) {
                        if (!is_array($action) || (int) ($action['action_id'] ?? 0) !== 1) {
                            continue;
                        }
                        $mcs = isset($action['match_columns']) && is_array($action['match_columns']) ? $action['match_columns'] : array();
                        foreach ($mcs as $mc) {
                            if (is_array($mc) && !empty($mc['column_id']) && !empty($mc['field_name'])) {
                                $mapped_by_col[(int) $mc['column_id']] = (string) $mc['field_name'];
                            }
                        }
                    }
                }
            }

            $synthetic_by_field = array();
            $synthetic_cells = isset($synthetic['row']['content']) && is_array($synthetic['row']['content']) ? $synthetic['row']['content'] : array();
            $synthetic_mcs = isset($synthetic['match_columns']) && is_array($synthetic['match_columns']) ? $synthetic['match_columns'] : array();
            $syn_mc_by_col = array();
            foreach ($synthetic_mcs as $mc) {
                if (is_array($mc) && !empty($mc['column_id']) && !empty($mc['field_name'])) {
                    $syn_mc_by_col[(int) $mc['column_id']] = (string) $mc['field_name'];
                }
            }
            foreach ($synthetic_cells as $cell) {
                if (is_array($cell) && !empty($cell['column_id'])) {
                    $cid = (int) $cell['column_id'];
                    if (isset($syn_mc_by_col[$cid])) {
                        $synthetic_by_field[$syn_mc_by_col[$cid]] = $cell;
                    }
                }
            }

            $now_ms = (string) (time() * 1000);
            $safe_url = 'https://example.invalid/tablesome-test';
            $db_row = array();

            foreach ($existing_columns as $col) {
                if (!is_array($col) || empty($col['id'])) {
                    continue;
                }
                $col_id = (int) $col['id'];
                $col_key = 'column_' . $col_id;
                $format = isset($col['format']) && is_scalar($col['format']) ? strtolower(trim((string) $col['format'])) : 'text';
                $label = isset($col['name']) && is_scalar($col['name']) ? trim((string) $col['name']) : 'Column ' . $col_id;

                if (isset($mapped_by_col[$col_id]) && isset($synthetic_by_field[$mapped_by_col[$col_id]])) {
                    $cell = $synthetic_by_field[$mapped_by_col[$col_id]];
                    $db_row[$col_key] = isset($cell['value']) ? $cell['value'] : '';
                    if ($format === 'url' || $format === 'button') {
                        $db_row[$col_key . '_meta'] = wp_json_encode(array(
                            'linkText' => isset($cell['linkText']) ? $cell['linkText'] : '[TEST] View Page',
                            'value' => isset($cell['value']) ? $cell['value'] : $safe_url,
                        ), JSON_UNESCAPED_UNICODE);
                    } elseif ($format === 'file') {
                        $db_row[$col_key . '_meta'] = wp_json_encode(array(
                            'file_url' => isset($cell['file_url']) ? $cell['file_url'] : 'https://example.invalid/test-file.txt',
                            'type' => 'file',
                            'file_type' => isset($cell['file_type']) ? $cell['file_type'] : 'text/plain',
                            'link' => isset($cell['link']) ? $cell['link'] : 'https://example.invalid/test-file.txt',
                        ), JSON_UNESCAPED_UNICODE);
                    }
                    continue;
                }

                if ($format === 'email') {
                    $db_row[$col_key] = 'test-entry@example.invalid';
                } elseif ($format === 'url' || $format === 'button') {
                    $db_row[$col_key] = $safe_url;
                    $db_row[$col_key . '_meta'] = wp_json_encode(array(
                        'linkText' => '[TEST] View Page',
                        'value' => $safe_url,
                    ), JSON_UNESCAPED_UNICODE);
                } elseif ($format === 'number') {
                    $db_row[$col_key] = 42;
                } elseif ($format === 'date' || $format === 'datetime') {
                    $db_row[$col_key] = $now_ms;
                } elseif ($format === 'file') {
                    $db_row[$col_key] = '';
                    $db_row[$col_key . '_meta'] = wp_json_encode(array(
                        'file_url' => 'https://example.invalid/test-file.txt',
                        'type' => 'file',
                        'file_type' => 'text/plain',
                        'link' => 'https://example.invalid/test-file.txt',
                    ), JSON_UNESCAPED_UNICODE);
                } else {
                    $db_row[$col_key] = sprintf('[TEST] Sample %s', $label);
                }
            }

            return $db_row;
        }
    }
}
