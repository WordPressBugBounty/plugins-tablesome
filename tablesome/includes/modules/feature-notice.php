<?php

namespace Tablesome\Includes\Modules;

if (!defined('ABSPATH')) {
    exit;
} // Exit if accessed directly

if (!class_exists('\Tablesome\Includes\Modules\Feature_Notice')) {
    class Feature_Notice
    {
        public $dismissed_option_name = 'tablesome_feature_notice_dismissed';

        public $version = '1.3.1';

        public $feature_page_url = '';

        public $content = 'Turn WordPress form submissions into searchable tables in 1 click.';

        public function get_feature_page_url()
        {
            if (!empty($this->feature_page_url)) {
                return $this->feature_page_url;
            }
            return admin_url('edit.php?post_type=' . TABLESOME_CPT . '&page=tablesome-onboarding');
        }

        public function init()
        {
            $this->click_handler();

            if ($this->can_show_the_notice()) {
                add_action('admin_notices', array($this, 'print_feature_notice'));
            }
        }

        public function can_show_the_notice($current_version = null)
        {
            $effective_version = ($current_version !== null && is_scalar($current_version) && trim((string) $current_version) !== '')
                ? (string) $current_version
                : TABLESOME_VERSION;
            $dismissed_version = get_option($this->dismissed_option_name);

            if (!$dismissed_version || (version_compare($effective_version, $this->version, '>=') && version_compare($this->version, $dismissed_version, '>'))) {
                return true;
            }

            return false;
        }

        public function get_feature_notice_dismissal_url()
        {
            global $pluginator_security_agent;
            $url = $pluginator_security_agent->add_query_arg(array('tablesome_feature_notice_dismissed' => 'true'));

            return $url;

        }

        public function print_feature_notice()
        {
            // error_log("print_feature_notice");
            $url = $this->get_feature_notice_dismissal_url();

            $html = '<div class="tablesome__notice tablesome__notice--feature notice is-dismissible tablesome-rounded">';

            $html .= '<img class="tablesome__notice__logo tablesome__notice__logo--small" src="' . esc_url(TABLESOME_URL . 'assets/images/icon-256x256.jpg') . '" alt="Tablesome Logo">';
            // content
            $html .= '<div class="tablesome__notice__content">';
            $html .= '<span class="tablesome-font-bold tablesome-mr-1">Tablesome ' . esc_html($this->version) . ':</span> ' . $this->get_content();
            $html .= '</div>';

            $html .= '<a role="button" class="notice-dismiss tablesome-no-underline" href="' . esc_url($url) . '"></a>';
            $html .= '</div>';
            // echo tablesome_wp_kses($html);

            $allowed_html = tablesome_allowed_html();
            echo wp_kses($html, $allowed_html);
        }

        public function get_content()
        {
            $content = esc_html($this->content);
            $url = $this->get_feature_page_url();
            if (!empty($url)) {
                $content .= ' <a class="tablesome__notice__button tablesome__featureLinkButton" href="' . esc_url($url) . '">' . esc_html__('Try 1-Click Form Setup', 'tablesome') . '</a>';
            }
            return $content;
        }

        public function click_handler()
        {
            $notice_dismissed = isset($_GET['tablesome_feature_notice_dismissed']) ? esc_url($_GET['tablesome_feature_notice_dismissed']) : false;

            if ($notice_dismissed) {
                update_option($this->dismissed_option_name, $this->version);
                global $pluginator_security_agent;
                $escape_uri = $pluginator_security_agent->remove_query_arg(array('tablesome_feature_notice_dismissed'));
                // $escape_uri = esc_url($escape_uri);
                $this->redirect_to($escape_uri);
            }
        }

        public function redirect_to($url)
        {
            echo "<script type='text/javascript'>
                let url = '" . esc_url($url) . "';
                window.location.href = url;
            </script>";
        }

        public function update_feature_notice_dismissal_data_via_ajax()
        {
            if (!check_ajax_referer('tablesome_nonce', '_wpnonce', false) &&
                !check_ajax_referer('tablesome_nonce', 'nonce', false)) {
                wp_send_json_error(array(
                    'message' => 'Security check failed.',
                    'code' => 'invalid_nonce'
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

            update_option($this->dismissed_option_name, $this->version);

            $response = array(
                'status' => 'success',
                'data' => array(
                    'url' => $this->get_feature_page_url(),
                ),
            );

            wp_send_json($response);
            wp_die();
        }
    }
}
