<?php

namespace Tablesome\Includes\Tracking;

use Tablesome\Includes\Domain\Telemetry_Envelope;
use Tablesome\Includes\Domain\Telemetry_Sanitizer;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

if (!class_exists('\Tablesome\Includes\Tracking\Event')) {
    class Event
    {
        /**
         * Build a zero-PII, null-safe Telemetry_Envelope for the current request/context.
         *
         * @param array<string, mixed> $context
         * @return Telemetry_Envelope
         */
        public function get_envelope(array $context = array())
        {
            global $tablesome_fs;
            $fs = array_key_exists('fs', $context) ? $context['fs'] : (isset($tablesome_fs) ? $tablesome_fs : null);

            $host = '';
            if (isset($context['host']) && is_scalar($context['host'])) {
                $host = (string) $context['host'];
            } elseif (function_exists('get_site_url')) {
                $host = (string) get_site_url();
            }

            $wp_env_type = '';
            if (isset($context['wp_env_type']) && is_scalar($context['wp_env_type'])) {
                $wp_env_type = (string) $context['wp_env_type'];
            } elseif (function_exists('wp_get_environment_type')) {
                $wp_env_type = (string) wp_get_environment_type();
            }

            return Telemetry_Envelope::from_freemius($fs, array(
                'env_type' => isset($context['env_type']) ? $context['env_type'] : '',
                'host' => $host,
                'wp_env_type' => $wp_env_type,
                'plugin_version' => isset($context['plugin_version']) ? $context['plugin_version'] : (defined('TABLESOME_VERSION') ? TABLESOME_VERSION : ''),
                'wp_version' => isset($context['wp_version']) ? $context['wp_version'] : (function_exists('get_bloginfo') ? get_bloginfo('version') : ''),
                'php_version' => isset($context['php_version']) ? $context['php_version'] : phpversion(),
                'language' => isset($context['language']) ? $context['language'] : (function_exists('get_locale') ? get_locale() : ''),
                'is_multisite' => array_key_exists('is_multisite', $context) ? (bool) $context['is_multisite'] : (function_exists('is_multisite') ? is_multisite() : false),
            ));
        }

        /**
         * @param array<string, mixed> $context
         * @return array<string, mixed>
         */
        public function get_general_properties(array $context = array())
        {
            return $this->get_envelope($context)->to_array();
        }

        /**
         * @param mixed $fs
         * @param bool  $use_global_when_null
         * @return array<string, mixed>
         */
        public function get_fs_properties($fs = null, $use_global_when_null = true)
        {
            global $tablesome_fs;
            $resolved_fs = ($fs !== null || !$use_global_when_null) ? $fs : (isset($tablesome_fs) ? $tablesome_fs : null);
            $envelope = Telemetry_Envelope::from_freemius($resolved_fs);

            return array(
                'user_id' => $envelope->user_id,
                'site_id' => $envelope->site_id,
                'plan' => $envelope->plan,
                'is_trial' => $envelope->is_trial,
                'is_free_plan' => $envelope->is_free_plan,
            );
        }

        /**
         * Sanitize an event payload against schema_version 2 allowlists and zero-PII rules.
         *
         * @param string               $event_name
         * @param mixed                $props
         * @param array<string, mixed> $context
         * @return array<string, mixed>
         */
        public function sanitize_event_payload($event_name, $props = array(), array $context = array())
        {
            $envelope = $this->get_envelope($context);
            $props_array = is_array($props) ? $props : array();

            return Telemetry_Sanitizer::sanitize_event((string) $event_name, $props_array, $envelope);
        }

        public function get_properties($event, $value)
        {
            return array(
                'data' => $this->sanitize_event_payload($event, $value),
                'label' => $this->get_event_title($event),
            );
        }

        public function get_event_title($type)
        {
            $events_titles = $this->get_events_titles();
            return isset($events_titles[$type]) ? $events_titles[$type] : 'Undefined-Event';
        }

        public function get_events_titles()
        {
            return [
                /*** Options fields from Settings */
                'num_of_records_per_page' => 'Total no. of records per page',
                'search' => 'Enable/Disable the Search',
                'hide_table_header' => 'Hide Table Header',
                'sorting' => 'Enable/Disable the Tablesome Sorting',
                'filters' => 'Enable/Disable the Tablesome Filters',
                'mobile_layout_mode' => 'Mobile Layout Mode',
                'style_disable' => 'Enable/Disable the Style',
                'min_column_width' => 'Min column width',

                /** Schema v2 Loop 1 Events */
                'plugin_version_booted' => 'Tablesome plugin version booted',
                'onboarding_forms_seen' => 'Onboarding forms viewed',
                'form_table_verified' => 'Form to table verified',
                'tablesome_table_save' => 'Tablesome table saved',
                'save_settings' => 'Tablesome settings saved',

                /** Extras */
                'deactivate' => 'Tablesome plugin deactivated',
                'tables_count' => 'Total No of tables Count',
                'tables_column_format_collection' => 'Tables Columns format collection',
                'tables_records_count' => 'Total tables records count',

                'triggers_and_actions_used' => 'Triggers and Actions used Or not',
                'triggers_collection' => 'Total triggers collection',
                'actions_collection' => 'Total actions collection',
                'plugins_info' => 'Plugins info',
                'themes_info' => 'Themes info',

                // features
                'frontend_editing_tables_count' => 'Frontend Editing Tables Count',
                'add_row_action_auto_mapping_off_count' => 'Add Row Action Auto Mapping Off Count',
                'view_email_logs' => 'View Email Logs',
                'enable_email_logs' => 'Enable Email Logs',
            ];
        }
    }
}
