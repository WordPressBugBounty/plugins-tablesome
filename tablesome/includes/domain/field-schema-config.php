<?php

namespace Tablesome\Includes\Domain;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('\Tablesome\Includes\Domain\Field_Schema_Config')) {
    /**
     * Declarative field-type mapping, unsupported form-field catalog, smart-column defaults,
     * and field-descriptor normalization shared across Schema_Plan_Builder and Synthetic_Entry_Builder.
     */
    class Field_Schema_Config
    {
        const DEFAULT_MAX_COLUMNS = 60;
        const MAX_FORM_COLUMNS = 58; // Leaves room for 2 smart columns within the 60-column cap.
        const FREE_MAX_TRIGGERS_PER_TABLE = 1;
        const FREE_MAX_ACTIONS_PER_TRIGGER = 3;
        const FREE_ACTION_IDS = array(1, 2, 3, 4, 6, 7, 16);
        const TRIGGER_IDS_BY_INTEGRATION = array(
            'cf7' => 1,
            'wpforms' => 2,
            'elementor' => 3,
            'forminator' => 4,
            'tablesome' => 5,
            'gravity' => 6,
            'fluent' => 7,
            'email' => 8,
            'woocommerce' => 9,
        );
        const PREMIUM_TRIGGER_INTEGRATIONS = array('tablesome');

        const FORMAT_GROUPS = array(
            'textarea' => array('textarea', 'address', 'post_excerpt', 'rich_text_input', 'input_textarea'),
            'date' => array('date', 'date-time', 'input_date'),
            'email' => array('email', 'input_email'),
            'file' => array('upload', 'file-upload', 'file', 'fileupload', 'post_image', 'input_image', 'input_file', 'signature', 'e_signature', 'esignature', 'pafe_signature'),
            'url' => array('url', 'input_url', 'website'),
            'button' => array('button'),
            'number' => array('number-slider', 'rating', 'number', 'postdata', 'currency', 'calculation', 'quantity', 'input_number'),
        );

        const UNSUPPORTED_FIELD_TYPES = array(
            'submit',
            'custom_submit_button',
            'save_progress_button',
            'html',
            'custom_html',
            'captcha',
            'recaptcha',
            'recaptcha_v3',
            'hcaptcha',
            'turnstile',
            'captcha_recaptcha',
            'honeypot',
            'password',
            'input_password',
            'divider',
            'section',
            'section_break',
            'page',
            'pagebreak',
            'page-break',
            'step',
            'acceptance',
            'consent',
            'layout',
            'content',
            'entry-preview',
            'shortcode',
            'action_hook',
            'net_promoter_score',
            'payment_summary_component',
            'subscription_payment_component',
        );

        const SMART_FIELD_DEFAULTS = array(
            'created_at' => array('label' => 'Submission Date', 'format' => 'date'),
            'created_at_datetime' => array('label' => 'Submission Date', 'format' => 'date'),
            'page_source_url' => array('label' => 'Page Source URL', 'format' => 'url'),
            'ip_address' => array('label' => 'IP Address', 'format' => 'text'),
            'created_by' => array('label' => 'Author ID', 'format' => 'number'),
        );

        /**
         * Map a form-builder field type to a Tablesome column format.
         *
         * @param string $field_type
         * @param string $ts_data_type
         * @return string
         */
        public static function cell_format_for_field_type($field_type, $ts_data_type = '')
        {
            $override = Domain_Values::lower($ts_data_type);
            if ($override !== '') {
                return $override;
            }

            $normalized = Domain_Values::lower($field_type);
            foreach (self::FORMAT_GROUPS as $cell_format => $types) {
                if (in_array($normalized, $types, true)) {
                    return $cell_format;
                }
            }

            return 'text';
        }

        /**
         * @param string $field_type
         * @return bool
         */
        public static function is_unsupported_field_type($field_type)
        {
            return in_array(Domain_Values::lower($field_type), self::UNSUPPORTED_FIELD_TYPES, true);
        }

        /**
         * @param string $name
         * @return array<string, string>
         */
        public static function smart_field_default($name)
        {
            if (isset(self::SMART_FIELD_DEFAULTS[$name])) {
                return self::SMART_FIELD_DEFAULTS[$name];
            }
            return array('label' => $name, 'format' => 'text');
        }

        /**
         * Extract canonical field identifier from a descriptor array or its parent map key.
         *
         * @param int|string               $key
         * @param array<string|int, mixed> $item
         * @param array<int, string>       $preferred_keys
         * @return string
         */
        public static function extract_field_id($key, array $item, array $preferred_keys = array('id', 'field_name'))
        {
            $from_item = Domain_Values::first_str($item, $preferred_keys);
            if ($from_item !== '') {
                return $from_item;
            }
            return Domain_Values::str($key);
        }
    }
}
