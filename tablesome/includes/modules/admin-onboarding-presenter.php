<?php

namespace Tablesome\Includes\Modules;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('\Tablesome\Includes\Modules\Admin_Onboarding_Presenter')) {
    /**
     * Renders manage_options-gated Loop 1 onboarding surfaces inside WordPress admin:
     * 1. Dismissible All Tables banner mounting shared <DetectedFormsPanel compact={true} />
     * 2. Idempotent [Remove Test Entry] editor chip when _tablesome_test_record_id > 0
     */
    class Admin_Onboarding_Presenter
    {
        const DISMISSED_BANNER_USER_META = 'tablesome_unlinked_forms_banner_dismissed';

        /** @var Onboarding_Forms_Service|null */
        private $service = null;

        /** @var array<string, mixed>|null */
        private $cached_summary = null;

        /** @var bool */
        private $hooks_initialized = false;

        /**
         * @return void
         */
        public function init()
        {
            if ($this->hooks_initialized) {
                return;
            }
            $this->hooks_initialized = true;

            add_action('admin_notices', array($this, 'render_admin_notices'));
            add_action('wp_ajax_tablesome_dismiss_unlinked_forms_banner', array($this, 'dismiss_unlinked_forms_banner_ajax'));
            Onboarding_Forms_Service::register_cache_hooks();
        }

        /**
         * @return void
         */
        public function render_admin_notices()
        {
            if (!current_user_can('manage_options')) {
                return;
            }

            $banner = $this->get_all_tables_banner_html();
            if ($banner !== '') {
                echo $banner; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped internally
                return;
            }

            $chip = $this->get_editor_test_entry_chip_html();
            if ($chip !== '') {
                echo $chip; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped internally
            }
        }

        /**
         * @return bool
         */
        public function should_show_all_tables_banner()
        {
            if (!is_user_logged_in() || !current_user_can('manage_options')) {
                return false;
            }

            if (!$this->is_all_tables_screen()) {
                return false;
            }

            if ((string) get_user_meta(get_current_user_id(), self::DISMISSED_BANNER_USER_META, true) === '1') {
                return false;
            }

            if (Onboarding_Forms_Service::is_store_all_forms_enabled()) {
                $counts = wp_count_posts(TABLESOME_CPT, 'readable');
                if (!empty($counts->publish) || !empty($counts->private)) {
                    return false;
                }
            }

            $summary = $this->get_forms_summary();
            return isset($summary['unlinked_forms_count']) && (int) $summary['unlinked_forms_count'] > 0;
        }

        /**
         * @return string
         */
        public function get_all_tables_banner_html()
        {
            if (!$this->should_show_all_tables_banner()) {
                return '';
            }

            $summary = $this->get_forms_summary();
            $forms = isset($summary['forms']) && is_array($summary['forms']) ? $summary['forms'] : array();
            $unlinked_forms = array();
            foreach ($forms as $form) {
                if (is_array($form) && in_array($form['status'] ?? '', array('unlinked', 'trigger_without_save'), true)) {
                    $unlinked_forms[] = $form;
                }
            }

            $props = array(
                'compact' => true,
                'initialPayload' => $summary,
                'dismissAction' => 'tablesome_dismiss_unlinked_forms_banner',
            );

            $props_json = wp_json_encode($props, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            if ($props_json === false) {
                $props_json = '{}';
            }

            $dismiss_nonce = wp_create_nonce('tablesome_nonce');
            $ajax_url = admin_url('admin-ajax.php');

            $fallback_items = '';
            foreach (array_slice($unlinked_forms, 0, 2) as $form) {
                $form_title = isset($form['title']) ? (string) $form['title'] : '';
                $builder = isset($form['integration_label']) ? (string) $form['integration_label'] : '';
                $fallback_items .= '<li class="tablesome-all-tables-banner__fallback-item">';
                $fallback_items .= '<span>' . esc_html($form_title) . '</span>';
                if ($builder !== '') {
                    $fallback_items .= ' <span class="tablesome-all-tables-banner__builder">(' . esc_html($builder) . ')</span>';
                }
                $fallback_items .= '</li>';
            }

            $html = '<div id="tablesome-all-tables-forms-banner" class="tablesome-all-tables-banner notice"';
            $html .= ' data-props="' . esc_attr($props_json) . '"';
            $html .= ' data-ajax-url="' . esc_url($ajax_url) . '"';
            $html .= ' data-dismiss-nonce="' . esc_attr($dismiss_nonce) . '">';
            $html .= '<div id="tablesome-all-tables-forms-panel">';
            $html .= '<div class="tablesome-all-tables-banner__fallback">';
            $html .= '<strong>' . esc_html__('Unlinked WordPress forms detected', 'tablesome') . '</strong>';
            $html .= '<ul>' . $fallback_items . '</ul>';
            $html .= '</div>';
            $html .= '</div>';
            $html .= '</div>';

            return $html;
        }

        /**
         * @param int $table_id
         * @return bool
         */
        public function should_show_editor_test_entry_chip($table_id = 0)
        {
            if (!is_user_logged_in() || !current_user_can('manage_options')) {
                return false;
            }

            $resolved_id = $this->resolve_editor_table_id($table_id);
            if ($resolved_id <= 0 || !current_user_can('edit_post', $resolved_id)) {
                return false;
            }

            $post = get_post($resolved_id);
            if (!$post || $post->post_type !== TABLESOME_CPT || $post->post_status === 'trash') {
                return false;
            }

            return (new Onboarding_Forms_Service())->resolve_active_test_record_id($resolved_id) > 0;
        }

        /**
         * @param int $table_id
         * @return string
         */
        public function get_editor_test_entry_chip_html($table_id = 0)
        {
            $resolved_id = $this->resolve_editor_table_id($table_id);
            if (!$this->should_show_editor_test_entry_chip($resolved_id)) {
                return '';
            }

            $test_record_id = (int) get_post_meta($resolved_id, Onboarding_Forms_Service::TEST_RECORD_META_KEY, true);
            $attempt_meta = get_post_meta($resolved_id, Onboarding_Forms_Service::TEST_ATTEMPT_META_KEY, true);
            $open_confirmed = is_array($attempt_meta)
                && !empty($attempt_meta['open_confirmed'])
                && (!isset($attempt_meta['record_id']) || (int) $attempt_meta['record_id'] === $test_record_id);
            $remove_url = get_rest_url(null, 'tablesome/v1/onboarding/remove-test-entry');
            $confirm_open_url = get_rest_url(null, 'tablesome/v1/onboarding/confirm-table-open');

            $html = '<div id="tablesome-test-entry-banner" class="tablesome-test-entry-chip notice notice-info"';
            $html .= ' data-table-id="' . esc_attr((string) $resolved_id) . '"';
            $html .= ' data-record-id="' . esc_attr((string) $test_record_id) . '"';
            $html .= ' data-remove-url="' . esc_url($remove_url) . '"';
            $html .= ' data-confirm-open-url="' . esc_url($confirm_open_url) . '"';
            $html .= ' data-open-confirmed="' . ($open_confirmed ? '1' : '0') . '">';
            $html .= '<div class="tablesome-test-entry-chip__body">';
            $html .= '<span class="tablesome-test-entry-chip__badge">' . esc_html__('TEST ENTRY', 'tablesome') . '</span>';
            $html .= '<span class="tablesome-test-entry-chip__text">' . esc_html__('This table includes a sample [TEST] submission so you can verify your columns cleanly.', 'tablesome') . '</span>';
            $html .= '<button type="button" id="tablesome-remove-test-entry-btn" class="button button-secondary tablesome-test-entry-chip__button">' . esc_html__('Remove Test Entry', 'tablesome') . '</button>';
            $html .= '</div>';
            $html .= '<div id="tablesome-test-entry-status" class="tablesome-test-entry-chip__status" role="status" aria-live="polite"></div>';
            $html .= '</div>';
            $html .= '<div id="tablesome-test-entry-live-region" class="screen-reader-text" role="status" aria-live="polite"></div>';

            return $html;
        }

        /**
         * AJAX handler for dismissing the All Tables unlinked-forms banner per user.
         *
         * @return void
         */
        public function dismiss_unlinked_forms_banner_ajax()
        {
            if (!check_ajax_referer('tablesome_nonce', '_wpnonce', false) &&
                !check_ajax_referer('tablesome_nonce', 'nonce', false)) {
                wp_send_json_error(array(
                    'message' => 'Security check failed.',
                    'code' => 'invalid_nonce',
                ), 403);
                wp_die();
            }

            if (!current_user_can('manage_options')) {
                wp_send_json_error(array(
                    'message' => 'Insufficient permissions.',
                    'code' => 'forbidden',
                ), 403);
                wp_die();
            }

            update_user_meta(get_current_user_id(), self::DISMISSED_BANNER_USER_META, '1');
            $this->cached_summary = null;

            wp_send_json_success(array('dismissed' => true));
            wp_die();
        }

        /**
         * @return bool
         */
        private function is_all_tables_screen()
        {
            $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
            if ($page !== '') {
                return false;
            }
            if (!empty($_GET['post'])) {
                return false;
            }
            $post_status = isset($_GET['post_status']) ? sanitize_key(wp_unslash($_GET['post_status'])) : '';
            if ($post_status === 'trash') {
                return false;
            }

            $screen = function_exists('get_current_screen') ? get_current_screen() : null;
            if ($screen && isset($screen->id)) {
                return $screen->id === 'edit-' . TABLESOME_CPT;
            }

            $post_type = isset($_GET['post_type']) ? sanitize_key(wp_unslash($_GET['post_type'])) : '';
            return $post_type === TABLESOME_CPT;
        }

        /**
         * @param int $table_id
         * @return int
         */
        private function resolve_editor_table_id($table_id = 0)
        {
            $id = absint($table_id);
            if ($id > 0) {
                return $id;
            }

            $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
            if ($page !== 'tablesome_admin_page') {
                return 0;
            }

            return isset($_GET['post']) ? absint($_GET['post']) : 0;
        }

        /**
         * @return array<string, mixed>
         */
        private function get_forms_summary()
        {
            if ($this->service === null) {
                $this->service = new Onboarding_Forms_Service();
            }
            if ($this->cached_summary === null) {
                $this->cached_summary = $this->service->get_detected_forms();
            }
            return $this->cached_summary;
        }
    }
}
