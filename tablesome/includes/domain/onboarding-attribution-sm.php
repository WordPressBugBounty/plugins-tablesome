<?php

namespace Tablesome\Includes\Domain;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('\Tablesome\Includes\Domain\Onboarding_Attribution_SM')) {
    /**
     * Pure ONBOARD-01 state machine for boot deduplication, first-click breadcrumbs (cap 5),
     * verified form-table tracking, and deactivation attribution.
     */
    class Onboarding_Attribution_SM
    {
        const MAX_BREADCRUMBS = Telemetry_Schema::MAX_BREADCRUMBS;
        const MAX_CODE_LENGTH = Telemetry_Schema::MAX_CODE_LENGTH;

        /**
         * @param array<string, mixed> $seed
         * @return array<string, mixed>
         */
        public static function create_initial_state(array $seed = array())
        {
            $booted_versions = isset($seed['booted_versions']) && is_array($seed['booted_versions']) ? $seed['booted_versions'] : array();
            $seen_versions = isset($seed['onboarding_seen_versions']) && is_array($seed['onboarding_seen_versions']) ? $seed['onboarding_seen_versions'] : array();
            $verified_tables = isset($seed['verified_tables']) && is_array($seed['verified_tables']) ? $seed['verified_tables'] : array();
            $clicks = isset($seed['first_clicks']) && is_array($seed['first_clicks']) ? self::sanitize_click_list($seed['first_clicks']) : array();

            return array(
                'booted_versions' => $booted_versions,
                'current_version' => isset($seed['current_version']) && is_scalar($seed['current_version']) ? trim((string) $seed['current_version']) : '',
                'version_booted_at' => isset($seed['version_booted_at']) ? max(0, (int) $seed['version_booted_at']) : 0,
                'previous_version' => isset($seed['previous_version']) && is_scalar($seed['previous_version']) ? trim((string) $seed['previous_version']) : '',
                'install_type' => isset($seed['install_type']) && $seed['install_type'] === 'upgrade' ? 'upgrade' : 'fresh',
                'onboarding_seen_versions' => $seen_versions,
                'first_clicks' => $clicks,
                'verified_tables' => $verified_tables,
                'verified_form_tables_count' => count($verified_tables),
                'first_verified_at' => isset($seed['first_verified_at']) ? max(0, (int) $seed['first_verified_at']) : 0,
                'last_captured_rows_count' => isset($seed['last_captured_rows_count']) ? max(0, (int) $seed['last_captured_rows_count']) : 0,
            );
        }

        /**
         * Pure ONBOARD-01 transition function. Never mutates input state.
         *
         * @param array<string, mixed> $state
         * @param string               $event
         * @param array<string, mixed> $context
         * @return array<string, mixed>
         */
        public static function transition(array $state, $event, array $context = array())
        {
            $next = self::create_initial_state($state);
            $event_name = is_scalar($event) ? strtolower(trim((string) $event)) : '';
            $ts = isset($context['timestamp']) && is_numeric($context['timestamp']) ? max(0, (int) $context['timestamp']) : time();

            $emit_event = null;
            $emit_payload = array();

            switch ($event_name) {
                case 'plugin_version_booted':
                    $version = isset($context['version']) && is_scalar($context['version']) ? trim((string) $context['version']) : '';
                    if ($version === '' || isset($next['booted_versions'][$version])) {
                        break;
                    }

                    $prev = isset($context['previous_version']) && is_scalar($context['previous_version'])
                        ? trim((string) $context['previous_version'])
                        : $next['current_version'];
                    $preexisting_tables = isset($context['preexisting_tables_count']) ? max(0, (int) $context['preexisting_tables_count']) : 0;
                    $prev_linked = isset($context['previously_linked_form_tables_count']) ? max(0, (int) $context['previously_linked_form_tables_count']) : 0;
                    $is_upgrader = !empty($context['is_upgrader'])
                        || ($prev !== '' && $prev !== $version)
                        || $preexisting_tables > 0
                        || $prev_linked > 0;
                    $install_type = $is_upgrader ? 'upgrade' : 'fresh';

                    $next['booted_versions'][$version] = $ts;
                    $next['current_version'] = $version;
                    $next['version_booted_at'] = $ts;
                    $next['previous_version'] = $prev;
                    $next['install_type'] = $install_type;

                    $emit_event = 'plugin_version_booted';
                    $emit_payload = array(
                        'plugin_version' => $version,
                        'previous_version' => $prev,
                        'install_type' => $install_type,
                        'is_upgrader' => $is_upgrader,
                        'is_fresh_install' => !$is_upgrader,
                        'supported_forms_count' => isset($context['supported_forms_count']) ? max(0, (int) $context['supported_forms_count']) : 0,
                        'previously_linked_form_tables_count' => $prev_linked,
                        'preexisting_tables_count' => $preexisting_tables,
                        'unmatched_builders' => self::normalize_string_list($context, 'unmatched_builders'),
                    );
                    break;

                case 'append_breadcrumb':
                case 'record_breadcrumb':
                case 'first_click':
                    if (count($next['first_clicks']) >= self::MAX_BREADCRUMBS) {
                        break;
                    }
                    $raw_code = isset($context['code'])
                        ? $context['code']
                        : (isset($context['click']) ? $context['click'] : (isset($context['breadcrumb']) ? $context['breadcrumb'] : ''));
                    $sanitized = self::sanitize_breadcrumb_code($raw_code);
                    if ($sanitized !== null && !in_array($sanitized, $next['first_clicks'], true)) {
                        $next['first_clicks'][] = $sanitized;
                    }
                    break;

                case 'onboarding_forms_seen':
                    $version = isset($context['version']) && is_scalar($context['version']) && trim((string) $context['version']) !== ''
                        ? trim((string) $context['version'])
                        : $next['current_version'];
                    if ($version === '' || isset($next['onboarding_seen_versions'][$version])) {
                        break;
                    }
                    $next['onboarding_seen_versions'][$version] = $ts;

                    $is_upgrader = $next['install_type'] === 'upgrade';
                    $emit_event = 'onboarding_forms_seen';
                    $emit_payload = array(
                        'supported_forms_count' => isset($context['supported_forms_count']) ? max(0, (int) $context['supported_forms_count']) : 0,
                        'previously_linked_form_tables_count' => isset($context['previously_linked_form_tables_count'])
                            ? max(0, (int) $context['previously_linked_form_tables_count'])
                            : 0,
                        'verified_form_tables_count' => $next['verified_form_tables_count'],
                        'unmatched_builders' => self::normalize_string_list($context, 'unmatched_builders'),
                        'detected_builders' => self::normalize_string_list($context, 'detected_builders'),
                        'first_clicks' => $next['first_clicks'],
                        'active_tab' => isset($context['active_tab']) && is_scalar($context['active_tab']) ? trim((string) $context['active_tab']) : '',
                        'install_type' => $next['install_type'],
                        'is_upgrader' => $is_upgrader,
                        'is_fresh_install' => !$is_upgrader,
                        'previous_version' => $next['previous_version'],
                    );
                    break;

                case 'form_table_verified':
                    $record_id = isset($context['record_id']) && is_numeric($context['record_id']) ? max(0, (int) $context['record_id']) : 0;
                    $table_id = isset($context['table_id']) && is_numeric($context['table_id']) ? max(0, (int) $context['table_id']) : 0;

                    $raw_status = isset($context['status']) && is_scalar($context['status'])
                        ? strtolower(trim((string) $context['status']))
                        : '';
                    $raw_response_status = isset($context['response_status']) && is_scalar($context['response_status'])
                        ? strtolower(trim((string) $context['response_status']))
                        : '';
                    $has_success = array_key_exists('success', $context);
                    $success_input = $has_success ? self::normalize_bool($context['success']) : true;

                    $is_failed = ($record_id <= 0)
                        || in_array($raw_status, array('failed', 'error'), true)
                        || in_array($raw_response_status, array('failed', 'error'), true)
                        || ($has_success && $success_input === false);

                    if (array_key_exists('table_opened', $context)) {
                        $table_opened = self::normalize_bool($context['table_opened']);
                    } elseif (array_key_exists('opened_table', $context)) {
                        $table_opened = self::normalize_bool($context['opened_table']);
                    } elseif (array_key_exists('is_table_opened', $context)) {
                        $table_opened = self::normalize_bool($context['is_table_opened']);
                    } else {
                        $table_opened = false;
                    }

                    $is_verified = ($table_id > 0 && $record_id > 0 && !$is_failed && $table_opened === true);

                    if ($is_verified) {
                        if (!isset($next['verified_tables'][$table_id])) {
                            $next['verified_tables'][$table_id] = $ts;
                        }
                        $next['verified_form_tables_count'] = count($next['verified_tables']);
                        if ($next['first_verified_at'] === 0) {
                            $next['first_verified_at'] = $ts;
                        }
                        if ($next['last_captured_rows_count'] < 1) {
                            $next['last_captured_rows_count'] = 1;
                        }
                    }

                    $setup_seconds = null;
                    $seen_anchor = 0;
                    $cur_ver = $next['current_version'];
                    if ($cur_ver !== '' && isset($next['onboarding_seen_versions'][$cur_ver]) && is_numeric($next['onboarding_seen_versions'][$cur_ver])) {
                        $seen_anchor = max(0, (int) $next['onboarding_seen_versions'][$cur_ver]);
                    }
                    if (isset($context['setup_seconds']) && is_numeric($context['setup_seconds'])) {
                        $setup_seconds = max(0.0, (float) $context['setup_seconds']);
                    } elseif ($seen_anchor > 0 && $ts >= $seen_anchor) {
                        $setup_seconds = (float) ($ts - $seen_anchor);
                    } elseif ($next['version_booted_at'] > 0 && $ts >= $next['version_booted_at']) {
                        $setup_seconds = (float) ($ts - $next['version_booted_at']);
                    }

                    $attempt_id = array_key_exists('attempt_id', $context)
                        ? self::sanitize_identifier($context['attempt_id'])
                        : '';
                    $error_code = array_key_exists('error_code', $context)
                        ? self::sanitize_identifier($context['error_code'])
                        : '';

                    $status = $raw_status !== '' ? $raw_status : ($is_failed ? 'failed' : 'success');
                    $response_status = $raw_response_status !== '' ? $raw_response_status : ($is_failed ? 'failed' : 'success');
                    $success = $has_success ? $success_input : !$is_failed;
                    $rows_affected = isset($context['rows_affected']) && is_numeric($context['rows_affected'])
                        ? max(0, (int) $context['rows_affected'])
                        : ($is_failed ? 0 : 1);

                    $emit_event = 'form_table_verified';
                    $emit_payload = array(
                        'integration' => isset($context['integration']) && is_scalar($context['integration']) ? strtolower(trim((string) $context['integration'])) : '',
                        'table_id' => $table_id,
                        'record_id' => $record_id,
                        'rows_affected' => $rows_affected,
                        'table_opened' => $table_opened,
                        'setup_seconds' => $setup_seconds,
                        'verification_mode' => isset($context['verification_mode']) && is_scalar($context['verification_mode'])
                            ? trim((string) $context['verification_mode'])
                            : 'one_click_test',
                        'attempt_id' => $attempt_id,
                        'error_code' => $error_code,
                        'status' => $status,
                        'response_status' => $response_status,
                        'success' => $success,
                        'first_clicks' => $next['first_clicks'],
                        'verified_form_tables_count' => $next['verified_form_tables_count'],
                    );
                    break;

                case 'deactivate':
                    $captured_rows = isset($context['captured_rows_count'])
                        ? max(0, (int) $context['captured_rows_count'])
                        : $next['last_captured_rows_count'];
                    $next['last_captured_rows_count'] = $captured_rows;

                    $verified_count = max(
                        $next['verified_form_tables_count'],
                        isset($context['verified_form_tables_count']) ? max(0, (int) $context['verified_form_tables_count']) : 0
                    );

                    $hours_since_boot = null;
                    if ($next['version_booted_at'] > 0 && $ts >= $next['version_booted_at']) {
                        $hours_since_boot = round(($ts - $next['version_booted_at']) / 3600.0, 2);
                    }

                    $is_upgrader = $next['install_type'] === 'upgrade';
                    $emit_event = 'deactivate';
                    $emit_payload = array(
                        'hours_since_version_boot' => $hours_since_boot,
                        'captured_rows_bucket' => self::bucket_captured_rows($captured_rows),
                        'verified_form_tables_count' => $verified_count,
                        'previously_linked_form_tables_count' => isset($context['previously_linked_form_tables_count'])
                            ? max(0, (int) $context['previously_linked_form_tables_count'])
                            : 0,
                        'tables_count' => isset($context['tables_count']) ? max(0, (int) $context['tables_count']) : $verified_count,
                        'supported_forms_count' => isset($context['supported_forms_count']) ? max(0, (int) $context['supported_forms_count']) : 0,
                        'unmatched_builders' => self::normalize_string_list($context, 'unmatched_builders'),
                        'first_clicks' => $next['first_clicks'],
                        'install_type' => $next['install_type'],
                        'is_upgrader' => $is_upgrader,
                        'is_fresh_install' => !$is_upgrader,
                        'previous_version' => $next['previous_version'],
                    );
                    break;
            }

            return array(
                'state' => $next,
                'emit_event' => $emit_event,
                'emit_payload' => $emit_payload,
            );
        }

        /**
         * Sanitize a single short click code, rejecting email/URL-like PII payloads.
         *
         * @param mixed $raw_code
         * @return string|null
         */
        public static function sanitize_breadcrumb_code($raw_code)
        {
            return Domain_Values::sanitize_breadcrumb_code($raw_code);
        }

        /**
         * Sanitize a short non-PII scalar identifier such as attempt_id or error_code.
         *
         * @param mixed $raw_value
         * @return string
         */
        public static function sanitize_identifier($raw_value)
        {
            return Domain_Values::sanitize_identifier($raw_value);
        }

        /**
         * @param mixed $value
         * @return bool
         */
        private static function normalize_bool($value)
        {
            return Domain_Values::to_bool($value, array('1', 'true', 'yes', 'on'), true);
        }

        /**
         * Bucket captured row counts for zero-PII deactivation telemetry.
         *
         * @param int $count
         * @return string
         */
        public static function bucket_captured_rows($count)
        {
            $n = max(0, (int) $count);
            if ($n === 0) {
                return '0';
            }
            if ($n <= 5) {
                return '1-5';
            }
            if ($n <= 25) {
                return '6-25';
            }
            if ($n <= 100) {
                return '26-100';
            }
            return '100+';
        }

        /**
         * @param array<int|string, mixed> $clicks
         * @return array<int, string>
         */
        private static function sanitize_click_list(array $clicks)
        {
            $out = array();
            foreach ($clicks as $item) {
                if (count($out) >= self::MAX_BREADCRUMBS) {
                    break;
                }
                $sanitized = self::sanitize_breadcrumb_code($item);
                if ($sanitized !== null && !in_array($sanitized, $out, true)) {
                    $out[] = $sanitized;
                }
            }
            return $out;
        }

        /**
         * @param array<string, mixed> $context
         * @param string               $key
         * @return array<int, string>
         */
        private static function normalize_string_list(array $context, $key)
        {
            if (!isset($context[$key]) || !is_array($context[$key])) {
                return array();
            }
            $out = array();
            foreach ($context[$key] as $item) {
                if (is_scalar($item)) {
                    $trimmed = strtolower(trim((string) $item));
                    if ($trimmed !== '') {
                        $out[] = $trimmed;
                    }
                }
            }
            return array_values(array_unique($out));
        }
    }
}
