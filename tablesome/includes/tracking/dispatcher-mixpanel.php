<?php

namespace Tablesome\Includes\Tracking;

if (!defined('ABSPATH')) {
    exit;
} // Exit if accessed directly

if (!class_exists('\Tablesome\Includes\Tracking\Dispatcher_Mixpanel')) {
    class Dispatcher_Mixpanel
    {
        public $project_token = '4d09d3450b29727118f552a3e715d2e6';
        public $event_properties_handler;
        public $tracker;

        public function __construct()
        {
            $this->event_properties_handler = new \Tablesome\Includes\Tracking\Event();
            $this->tracker = new \Tablesome\Includes\Tracking\Controller();
        }

        /**
         * Dispatch a single zero-PII Mixpanel event with ip=0.
         *
         * @param string               $event_name
         * @param mixed                $value
         * @param array<string, mixed> $context
         * @param int|null             $event_timestamp Original Unix timestamp in seconds, when known.
         * @return bool
         */
        public function send_single_event($event_name = '', $value = null, array $context = array(), ?int $event_timestamp = null)
        {
            $runtime = $this->tracker->get_telemetry_runtime_context($context);
            if (!$this->tracker->can_track($runtime)) {
                return false;
            }

            $event_name = is_scalar($event_name) ? trim((string) $event_name) : '';
            if ($event_name === '') {
                return false;
            }

            $properties = $this->get_properties($event_name, $value, $runtime, $event_timestamp ?? time());

            $event = array(
                'event' => $event_name,
                'properties' => $properties,
            );

            $url = 'https://api.mixpanel.com/track';

            $params = array(
                'ip' => 0,
                'verbose' => 1,
                'test' => 0,
                'track_id' => uniqid('', true),
                'data' => base64_encode(wp_json_encode($event)),
            );

            $url .= '?' . http_build_query($params);

            $timeout = 1.5;
            if (function_exists('apply_filters')) {
                $filtered_timeout = apply_filters('tablesome/mixpanel_http_timeout', $timeout, $event_name);
                if (is_numeric($filtered_timeout) && (float) $filtered_timeout > 0) {
                    $timeout = (float) $filtered_timeout;
                }
            }

            $response = wp_remote_post($url, array(
                'timeout' => $timeout,
                'redirection' => 0,
                'headers' => array(
                    'Content-Type' => 'application/json',
                ),
            ));

            if (is_wp_error($response)) {
                return false;
            }

            $response_code = (int) wp_remote_retrieve_response_code($response);
            if ($response_code !== 200) {
                error_log('Mixpanel API Error');
                return false;
            }

            $body = json_decode(wp_remote_retrieve_body($response), true);
            return ($body['status'] ?? null) === 1;
        }

        /**
         * Build schema v2-lite sanitized Mixpanel properties (zero PII).
         *
         * @param string               $event_name
         * @param mixed                $value
         * @param array<string, mixed> $runtime
         * @param int                  $event_timestamp
         * @return array<string, mixed>
         */
        private function get_properties($event_name, $value, array $runtime, int $event_timestamp)
        {
            $props = is_array($value) ? $value : array();

            if (
                in_array($event_name, array('plugin_version_booted', 'onboarding_forms_seen', 'form_table_verified', 'tablesome_table_save', 'deactivate'), true)
                && !array_key_exists('first_clicks', $props)
            ) {
                $props['first_clicks'] = Breadcrumbs::get();
            }

            if (
                in_array($event_name, array('plugin_version_booted', 'onboarding_forms_seen', 'deactivate'), true)
                && !array_key_exists('unmatched_builders', $props)
            ) {
                $props['unmatched_builders'] = Breadcrumbs::detect_unsupported_builders();
            }

            $sanitized = $this->event_properties_handler->sanitize_event_payload($event_name, $props, $runtime);

            $base = array(
                'token' => $this->project_token,
                'distinct_id' => isset($sanitized['site_id']) ? $sanitized['site_id'] : 0,
                'time' => $event_timestamp,
            );

            return array_merge($base, $sanitized);
        }
    }
}
