<?php

namespace Tablesome\Includes\Tracking;

use Tablesome\Includes\Domain\Onboarding_Attribution_SM;
use Tablesome\Includes\Domain\Telemetry_Envelope;
use Tablesome\Includes\Domain\Telemetry_Sanitizer;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

if (!class_exists('\Tablesome\Includes\Tracking\Controller')) {
    class Controller
    {
        const ATTRIBUTION_STATE_OPTION = 'tablesome_onboarding_attribution_state';
        const LAST_BOOTED_VERSION_OPTION = 'tablesome_last_booted_version';

        public $option_prefix;
        public $model;

        public function __construct()
        {
            $this->option_prefix = TABLESOME_OPTIONS;
            $this->model = new \Tablesome\Includes\Tracking\Model();
        }

        /**
         * Resolve runtime environment, constants, host, and Freemius handle for telemetry checks.
         *
         * @param array<string, mixed> $context
         * @return array<string, mixed>
         */
        public function get_telemetry_runtime_context(array $context = array())
        {
            $env_vars = array();
            foreach (array('TABLESOME_DISABLE_TELEMETRY', 'TABLESOME_ENV') as $key) {
                $val = getenv($key);
                if ($val !== false) {
                    $env_vars[$key] = $val;
                } elseif (isset($_ENV[$key])) {
                    $env_vars[$key] = $_ENV[$key];
                } elseif (isset($_SERVER[$key])) {
                    $env_vars[$key] = $_SERVER[$key];
                }
            }

            $constants = array();
            if (defined('TABLESOME_DISABLE_TELEMETRY')) {
                $constants['TABLESOME_DISABLE_TELEMETRY'] = constant('TABLESOME_DISABLE_TELEMETRY');
            }
            if (defined('TABLESOME_ENV')) {
                $constants['TABLESOME_ENV'] = constant('TABLESOME_ENV');
            }

            $host = '';
            if (function_exists('get_site_url')) {
                $host = (string) get_site_url();
            } elseif (function_exists('home_url')) {
                $host = (string) home_url();
            } elseif (isset($_SERVER['HTTP_HOST']) && is_scalar($_SERVER['HTTP_HOST'])) {
                $host = (string) $_SERVER['HTTP_HOST'];
            }

            $wp_env_type = function_exists('wp_get_environment_type') ? (string) wp_get_environment_type() : '';

            $defaults = array(
                'env_vars' => $env_vars,
                'constants' => $constants,
                'host' => $host,
                'wp_env_type' => $wp_env_type,
            );

            $filtered = function_exists('apply_filters')
                ? apply_filters('tablesome/telemetry_runtime_context', $defaults, $context)
                : $defaults;

            if (!is_array($filtered)) {
                $filtered = $defaults;
            }

            $merged = array_merge($defaults, $filtered, $context);
            if (!isset($merged['env_vars']) || !is_array($merged['env_vars'])) {
                $merged['env_vars'] = array();
            }
            if (!isset($merged['constants']) || !is_array($merged['constants'])) {
                $merged['constants'] = array();
            }
            if (!isset($merged['host']) || !is_scalar($merged['host'])) {
                $merged['host'] = '';
            } else {
                $merged['host'] = (string) $merged['host'];
            }
            if (!isset($merged['wp_env_type']) || !is_scalar($merged['wp_env_type'])) {
                $merged['wp_env_type'] = '';
            } else {
                $merged['wp_env_type'] = (string) $merged['wp_env_type'];
            }

            return $merged;
        }

        /**
         * Build a zero-PII Telemetry_Envelope from runtime context.
         *
         * @param array<string, mixed> $context
         * @return Telemetry_Envelope
         */
        public function get_envelope(array $context = array())
        {
            $runtime = $this->get_telemetry_runtime_context($context);
            $event = new \Tablesome\Includes\Tracking\Event();
            return $event->get_envelope($runtime);
        }

        /**
         * Backward-compatible Amplitude processor (Amplitude is sunset; performs zero Amplitude HTTP calls).
         *
         * @param array<string, mixed> $data
         * @return bool|void
         */
        public function process_data(array $data = array())
        {
            if (count($data) == 0) {
                return;
            }

            $fs_utils = new \Tablesome\Includes\Freemius_Utils();
            $fs_collection_props = $fs_utils->get_collection_props();
            $user_props = $this->model->get_user_props();

            $collections = array();
            $collections['events'] = array();

            $user_agent = isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT'])
                ? $_SERVER['HTTP_USER_AGENT']
                : '';

            $event = new \Tablesome\Includes\Tracking\Event();
            $browser_name = $this->model->get_browser_name($user_agent);

            foreach ($data as $event_type => $value) {
                $event_properties = $event->get_properties($event_type, $value);

                $args = array(
                    'user_id' => isset($fs_collection_props['site_id']) ? $fs_collection_props['site_id'] : 0,
                    'event_type' => $event_type,
                    'event_properties' => $event_properties,
                    'user_properties' => $user_props,
                    'platform' => $browser_name,
                );
                $collections['events'][] = $args;
            }

            $collections['language'] = isset($fs_collection_props['language']) ? $fs_collection_props['language'] : '';
            $collections['app_version'] = defined('TABLESOME_VERSION') ? TABLESOME_VERSION : '';

            $make_request = new \Tablesome\Includes\Tracking\Dispatcher($collections);
            $response = $make_request->send();
            return (false == $response) ? false : true;
        }

        public function send_data($request_type = '')
        {
            if (!$this->can_track()) {
                return false;
            }
            $data = $this->model->get_data();
            if ($request_type == 'deactivate') {
                $data['deactivate'] = 'deactivate';
            }

            return $this->process_data($data);
        }

        /**
         * Enforce Freemius opt-in AND suppress internal Pauple CI/dev/test runners while preserving customer local/staging.
         *
         * @param array<string, mixed> $context
         * @return bool
         */
        public function can_track(array $context = array())
        {
            $runtime = $this->get_telemetry_runtime_context($context);

            $has_fs_key = array_key_exists('fs', $runtime);
            $fs = $has_fs_key ? $runtime['fs'] : null;

            $fs_utils = new \Tablesome\Includes\Freemius_Utils();
            if (!$fs_utils->can_track($fs, !$has_fs_key)) {
                return false;
            }

            if (Telemetry_Sanitizer::is_suppressed_internal($runtime['env_vars'], $runtime['host'], $runtime['constants'])) {
                return false;
            }

            return true;
        }

        /**
         * Track an event safely (routes schema v2 events to Mixpanel; legacy events remain no-op without Amplitude HTTP).
         *
         * @param string               $event_name
         * @param mixed                $value
         * @param array<string, mixed> $context
         * @return bool
         */
        public function track_event($event_name, $value = '', array $context = array())
        {
            if (!$this->can_track($context)) {
                return false;
            }

            $name = is_scalar($event_name) ? trim((string) $event_name) : '';
            $payload = is_array($value) ? $value : array();

            if ($name === 'plugin_version_booted') {
                return $this->maybe_track_version_boot($context);
            }
            if ($name === 'onboarding_forms_seen') {
                return $this->track_onboarding_forms_seen($payload, $context);
            }
            if ($name === 'form_table_verified') {
                return $this->track_form_table_verified($payload, $context);
            }
            if ($name === 'deactivate') {
                return $this->track_deactivate($payload, $context);
            }
            if ($name === 'tablesome_table_save' || $name === 'save_settings') {
                $dispatcher = new \Tablesome\Includes\Tracking\Dispatcher_Mixpanel();
                return (bool) $dispatcher->send_single_event($name, $payload, $context);
            }

            $data = array();
            $data[$name] = $value;
            return (bool) $this->process_data($data);
        }

        /**
         * Fire plugin_version_booted once per version on admin_init, stamping non-autoloaded boot options.
         *
         * @param array<string, mixed> $context
         * @return bool
         */
        public function maybe_track_version_boot(array $context = array())
        {
            $version = defined('TABLESOME_VERSION') ? (string) TABLESOME_VERSION : '';
            if ($version === '') {
                return false;
            }

            if (!$this->can_track($context)) {
                return false;
            }

            $boot_ts_option = 'tablesome_boot_ts_' . $version;
            $boot_sent_option = 'tablesome_boot_sent_' . $version;
            $boot_unverified_option = 'tablesome_boot_unverified_forms_' . $version;

            if (get_option($boot_sent_option, null) !== null) {
                return false;
            }

            $saved_boot_ts = get_option($boot_ts_option, null);
            $is_retry = is_numeric($saved_boot_ts) && (int) $saved_boot_ts > 0;
            $ts = $is_retry
                ? (int) $saved_boot_ts
                : (isset($context['timestamp']) && is_numeric($context['timestamp']) ? max(1, (int) $context['timestamp']) : time());
            $metrics = $this->model->get_loop_metrics();

            $state = $this->load_attribution_state($version, $metrics);
            $previous_version = $this->detect_previous_version($version, $state);
            if ($previous_version === '' && isset($state['previous_version']) && is_scalar($state['previous_version'])) {
                $previous_version = trim((string) $state['previous_version']);
            }
            if (isset($state['booted_versions'][$version])) {
                unset($state['booted_versions'][$version]);
            }

            $preserved_upgrader = $is_retry && isset($state['install_type']) && $state['install_type'] === 'upgrade';
            $preserved_fresh = $is_retry && (!$preserved_upgrader) && $previous_version === '';
            $boot_linked_tables = $preserved_fresh ? 0 : $metrics['linked_form_tables_count'];
            $boot_preexisting_tables = $preserved_fresh ? 0 : $metrics['preexisting_tables_count'];

            $transition = Onboarding_Attribution_SM::transition($state, 'plugin_version_booted', array(
                'version' => $version,
                'previous_version' => $previous_version,
                'is_upgrader' => $preserved_upgrader,
                'supported_forms_count' => $metrics['supported_forms_count'],
                'previously_linked_form_tables_count' => $boot_linked_tables,
                'preexisting_tables_count' => $boot_preexisting_tables,
                'unmatched_builders' => $metrics['unmatched_builders'],
                'timestamp' => $ts,
            ));

            if (!$is_retry) {
                Breadcrumbs::save_non_autoloaded_option($boot_ts_option, $ts);
                Breadcrumbs::save_non_autoloaded_option($boot_unverified_option, $metrics['unverified_forms_count']);
            }
            Breadcrumbs::save_non_autoloaded_option(self::LAST_BOOTED_VERSION_OPTION, $version);
            $this->save_attribution_state($transition['state']);

            if ($transition['emit_event'] !== 'plugin_version_booted') {
                return false;
            }

            $emit_payload = array_merge($transition['emit_payload'], array(
                'detected_builders' => $metrics['detected_builders'],
                'tables_count' => $metrics['tables_count'],
                'captured_rows_bucket' => $metrics['captured_rows_bucket'],
            ));

            $dispatcher = new \Tablesome\Includes\Tracking\Dispatcher_Mixpanel();
            $sent = $dispatcher->send_single_event('plugin_version_booted', $emit_payload, $context, $ts);
            if ($sent) {
                $sent_ts = isset($context['timestamp']) && is_numeric($context['timestamp']) ? max(1, (int) $context['timestamp']) : time();
                Breadcrumbs::save_non_autoloaded_option($boot_sent_option, $sent_ts);
            }

            return $sent;
        }

        /**
         * Track onboarding_forms_seen through ONBOARD-01 and Mixpanel schema v2.
         *
         * @param array<string, mixed> $payload
         * @param array<string, mixed> $context
         * @return bool
         */
        public function track_onboarding_forms_seen(array $payload = array(), array $context = array())
        {
            if (!$this->can_track($context)) {
                return false;
            }

            $version = defined('TABLESOME_VERSION') ? (string) TABLESOME_VERSION : '';
            $raw_state = get_option(self::ATTRIBUTION_STATE_OPTION, array());
            if (isset($raw_state['onboarding_seen_versions'][$version])) {
                return false;
            }
            $is_unbooted = !is_array($raw_state)
                || !isset($raw_state['current_version'])
                || !is_scalar($raw_state['current_version'])
                || trim((string) $raw_state['current_version']) !== $version;

            $needs_metrics = $is_unbooted
                || !isset($payload['supported_forms_count'])
                || !isset($payload['previously_linked_form_tables_count'])
                || !isset($payload['detected_builders']);
            $metrics = $needs_metrics ? $this->model->get_loop_metrics() : array();
            $state = $this->load_attribution_state($version, $metrics);

            $sm_context = array_merge(array(
                'version' => $version,
                'supported_forms_count' => isset($metrics['supported_forms_count']) ? $metrics['supported_forms_count'] : 0,
                'previously_linked_form_tables_count' => isset($metrics['linked_form_tables_count']) ? $metrics['linked_form_tables_count'] : 0,
                'detected_builders' => isset($metrics['detected_builders']) ? $metrics['detected_builders'] : array(),
                'unmatched_builders' => Breadcrumbs::detect_unsupported_builders(),
            ), $payload);

            $transition = Onboarding_Attribution_SM::transition($state, 'onboarding_forms_seen', $sm_context);
            if ($transition['emit_event'] !== 'onboarding_forms_seen') {
                return false;
            }
            $this->save_attribution_state($transition['state']);

            $emit_payload = array_merge($payload, $transition['emit_payload']);
            $dispatcher = new \Tablesome\Includes\Tracking\Dispatcher_Mixpanel();
            return (bool) $dispatcher->send_single_event('onboarding_forms_seen', $emit_payload, $context);
        }

        /**
         * Track form_table_verified through ONBOARD-01 and Mixpanel schema v2.
         *
         * @param array<string, mixed> $payload
         * @param array<string, mixed> $context
         * @return bool
         */
        public function track_form_table_verified(array $payload = array(), array $context = array())
        {
            if (!$this->can_track($context)) {
                return false;
            }

            $version = defined('TABLESOME_VERSION') ? (string) TABLESOME_VERSION : '';
            $state = $this->load_attribution_state($version);

            $transition = Onboarding_Attribution_SM::transition($state, 'form_table_verified', $payload);
            if ($transition['emit_event'] !== 'form_table_verified') {
                return false;
            }

            $this->save_attribution_state($transition['state']);

            $emit_payload = array_merge($payload, $transition['emit_payload']);
            $dispatcher = new \Tablesome\Includes\Tracking\Dispatcher_Mixpanel();
            return (bool) $dispatcher->send_single_event('form_table_verified', $emit_payload, $context);
        }

        /**
         * Track rich deactivate event through ONBOARD-01 and Mixpanel schema v2.
         *
         * @param array<string, mixed> $payload
         * @param array<string, mixed> $context
         * @return bool
         */
        public function track_deactivate(array $payload = array(), array $context = array())
        {
            if (!$this->can_track($context)) {
                return false;
            }

            $version = defined('TABLESOME_VERSION') ? (string) TABLESOME_VERSION : '';
            $metrics = $this->model->get_loop_metrics();
            $state = $this->load_attribution_state($version, $metrics);

            $sm_context = array_merge(array(
                'captured_rows_count' => $metrics['captured_rows_count'],
                'verified_form_tables_count' => $metrics['live_verified_form_tables_count'],
                'previously_linked_form_tables_count' => $metrics['linked_form_tables_count'],
                'tables_count' => $metrics['tables_count'],
                'supported_forms_count' => $metrics['supported_forms_count'],
                'unmatched_builders' => $metrics['unmatched_builders'],
            ), $payload);

            $transition = Onboarding_Attribution_SM::transition($state, 'deactivate', $sm_context);
            $this->save_attribution_state($transition['state']);

            $emit_payload = array_merge($payload, $transition['emit_payload']);
            $dispatcher = new \Tablesome\Includes\Tracking\Dispatcher_Mixpanel();
            return (bool) $dispatcher->send_single_event('deactivate', $emit_payload, $context);
        }

        /**
         * Derive a prior plugin version from persisted boot/version/upgrade options without falsely
         * treating Pluginator\Upgrader's fresh_install_action() snapshot as an upgrade.
         *
         * @param string               $version
         * @param array<string, mixed> $seed
         * @return string
         */
        private function detect_previous_version($version = '', array $seed = array())
        {
            if (isset($seed['current_version']) && is_scalar($seed['current_version'])) {
                $seed_current = trim((string) $seed['current_version']);
                if ($seed_current !== '' && $seed_current !== $version) {
                    return $seed_current;
                }
            }

            $last_booted = get_option(self::LAST_BOOTED_VERSION_OPTION, '');
            if (is_scalar($last_booted)) {
                $last_booted_str = trim((string) $last_booted);
                if ($last_booted_str !== '' && $last_booted_str !== $version) {
                    return $last_booted_str;
                }
            }

            $db_version = get_option('tablesome_version', '');
            $db_version_str = is_scalar($db_version) ? trim((string) $db_version) : '';
            if ($db_version_str !== '' && $db_version_str !== $version) {
                return $db_version_str;
            }

            // Upgrader::fresh_install_action() writes tablesome_version === $version alongside tablesome_upgrades;
            // only inspect tablesome_upgrades when tablesome_version does not already equal the current version.
            if ($db_version_str !== $version) {
                $upgrades = get_option('tablesome_upgrades', array());
                if (is_array($upgrades) && !empty($upgrades)) {
                    $highest = '';
                    foreach (array_keys($upgrades) as $upgrade_ver) {
                        if (!is_scalar($upgrade_ver)) {
                            continue;
                        }
                        $candidate = trim((string) $upgrade_ver);
                        if ($candidate === '' || $candidate === $version) {
                            continue;
                        }
                        if ($highest === '' || version_compare($candidate, $highest, '>')) {
                            $highest = $candidate;
                        }
                    }
                    if ($highest !== '') {
                        return $highest;
                    }
                }
            }

            return '';
        }

        /**
         * @param string               $version
         * @param array<string, mixed> $metrics
         * @return array<string, mixed>
         */
        private function load_attribution_state($version = '', array $metrics = array())
        {
            $raw = get_option(self::ATTRIBUTION_STATE_OPTION, array());
            $seed = is_array($raw) ? $raw : array();
            $seed['first_clicks'] = Breadcrumbs::get();

            if ($version !== '') {
                $boot_ts = get_option('tablesome_boot_ts_' . $version, null);
                if (is_numeric($boot_ts) && (int) $boot_ts > 0) {
                    $seed['version_booted_at'] = (int) $boot_ts;
                    if (!isset($seed['current_version']) || $seed['current_version'] === '') {
                        $seed['current_version'] = $version;
                    }
                }

                $seed_current = isset($seed['current_version']) && is_scalar($seed['current_version'])
                    ? trim((string) $seed['current_version'])
                    : '';
                if ($seed_current !== $version) {
                    $detected_prev = $this->detect_previous_version($version, $seed);
                    $preexisting_tables = isset($metrics['preexisting_tables_count']) && is_numeric($metrics['preexisting_tables_count'])
                        ? (int) $metrics['preexisting_tables_count']
                        : (isset($metrics['tables_count']) && is_numeric($metrics['tables_count']) ? (int) $metrics['tables_count'] : 0);
                    $linked_tables = isset($metrics['linked_form_tables_count']) && is_numeric($metrics['linked_form_tables_count'])
                        ? (int) $metrics['linked_form_tables_count']
                        : 0;

                    if ($detected_prev !== '' || $preexisting_tables > 0 || $linked_tables > 0) {
                        if ($detected_prev !== '' && (!isset($seed['previous_version']) || trim((string) $seed['previous_version']) === '')) {
                            $seed['previous_version'] = $detected_prev;
                        }
                        $seed['install_type'] = 'upgrade';
                    }
                }
            }

            return Onboarding_Attribution_SM::create_initial_state($seed);
        }

        /**
         * @param array<string, mixed> $state
         * @return void
         */
        private function save_attribution_state(array $state)
        {
            Breadcrumbs::save_non_autoloaded_option(self::ATTRIBUTION_STATE_OPTION, $state);
        }
    }
}
