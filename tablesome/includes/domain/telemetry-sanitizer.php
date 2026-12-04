<?php

namespace Tablesome\Includes\Domain;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('\Tablesome\Includes\Domain\Telemetry_Sanitizer')) {
    /**
     * Pure telemetry classification, internal CI suppression, PII scrubbing, and schema v2 allowlisting.
     */
    class Telemetry_Sanitizer
    {
        const INTERNAL_DOMAINS = Telemetry_Schema::INTERNAL_DOMAINS;
        const INTERNAL_ENV_VALUES = Telemetry_Schema::INTERNAL_ENV_VALUES;
        const PII_KEYS = Telemetry_Schema::PII_KEYS;
        const EVENT_ALLOWLISTS = Telemetry_Schema::EVENT_ALLOWLISTS;

        /**
         * Suppress ONLY Pauple's internal CI/dev/testing runners and Pauple domains.
         * Never suppresses customer local/staging environments.
         *
         * @param array<string, mixed> $env_vars
         * @param string               $host
         * @param array<string, mixed> $constants
         * @return bool
         */
        public static function is_suppressed_internal(array $env_vars = array(), $host = '', array $constants = array())
        {
            $disable_raw = self::read_config_value('TABLESOME_DISABLE_TELEMETRY', $constants, $env_vars);
            if ($disable_raw !== null && Domain_Values::to_bool($disable_raw)) {
                return true;
            }

            $tablesome_env = self::read_config_value('TABLESOME_ENV', $constants, $env_vars);
            $normalized_env = Domain_Values::lower($tablesome_env);
            if ($normalized_env !== '' && in_array($normalized_env, Telemetry_Schema::INTERNAL_ENV_VALUES, true)) {
                return true;
            }

            $normalized_host = self::normalize_host($host);
            if ($normalized_host !== '') {
                foreach (Telemetry_Schema::INTERNAL_DOMAINS as $domain) {
                    if ($normalized_host === $domain || Domain_Values::ends_with($normalized_host, '.' . $domain)) {
                        return true;
                    }
                }
            }

            return false;
        }

        /**
         * Classify customer site into 'local' | 'staging' | 'production'.
         *
         * @param string $host
         * @param string $wp_env_type
         * @return string
         */
        public static function get_env_type($host = '', $wp_env_type = '')
        {
            $env_hint = Domain_Values::lower($wp_env_type);
            if ($env_hint === 'local' || $env_hint === 'development') {
                return 'local';
            }
            if ($env_hint === 'staging') {
                return 'staging';
            }

            $normalized_host = self::normalize_host($host);
            if ($normalized_host === '') {
                return 'production';
            }

            if (self::is_local_host($normalized_host)) {
                return 'local';
            }

            if (self::is_staging_host($normalized_host)) {
                return 'staging';
            }

            return 'production';
        }

        /**
         * Sanitize an event payload: strip PII recursively, apply per-event schema_version 2 allowlist,
         * and attach envelope metadata (schema_version => 2, env_type, non-PII site metadata).
         *
         * @param string                    $event_name
         * @param array<string, mixed>      $props
         * @param Telemetry_Envelope|array<string, mixed>|null|false $envelope
         * @return array<string, mixed>
         */
        public static function sanitize_event($event_name, array $props = array(), $envelope = null)
        {
            $normalized_event = Domain_Values::str($event_name);
            $resolved_envelope = self::resolve_envelope($envelope);

            $scrubbed_props = self::strip_pii_recursive($props);
            $allowlist = Telemetry_Schema::allowlist_for($normalized_event);

            $filtered_props = array();
            if (!empty($allowlist)) {
                foreach ($scrubbed_props as $key => $value) {
                    if (in_array((string) $key, $allowlist, true)) {
                        $filtered_props[$key] = $value;
                    }
                }
            }

            $base = $resolved_envelope->to_array();
            $merged = array_merge($base, $filtered_props);

            if (isset($merged['first_clicks']) && is_array($merged['first_clicks'])) {
                $safe_clicks = array();
                foreach ($merged['first_clicks'] as $click) {
                    $clean_click = Domain_Values::sanitize_breadcrumb_code($click);
                    if ($clean_click !== null && !in_array($clean_click, $safe_clicks, true)
                        && count($safe_clicks) < Telemetry_Schema::MAX_BREADCRUMBS) {
                        $safe_clicks[] = $clean_click;
                    }
                }
                $merged['first_clicks'] = $safe_clicks;
            } elseif (array_key_exists('first_clicks', $merged)) {
                $merged['first_clicks'] = array();
            }

            foreach (array('attempt_id', 'error_code') as $identifier_key) {
                if (array_key_exists($identifier_key, $merged)) {
                    $merged[$identifier_key] = Domain_Values::sanitize_identifier($merged[$identifier_key]);
                }
            }

            if ($normalized_event === 'tablesome_table_save') {
                foreach (array('triggers', 'actions', 'columns') as $count_map_key) {
                    if (array_key_exists($count_map_key, $merged)) {
                        $merged[$count_map_key] = self::sanitize_count_map($merged[$count_map_key]);
                    }
                }
                foreach (Telemetry_Schema::TABLE_SAVE_ENUMS as $enum_key => $allowed_values) {
                    if (array_key_exists($enum_key, $merged)) {
                        $candidate = Domain_Values::lower($merged[$enum_key]);
                        $merged[$enum_key] = in_array($candidate, $allowed_values, true) ? $candidate : '';
                    }
                }
                foreach (Telemetry_Schema::TABLE_SAVE_INT_KEYS as $int_key) {
                    if (array_key_exists($int_key, $merged)) {
                        $merged[$int_key] = Domain_Values::non_neg_int($merged[$int_key], 0);
                    }
                }
                foreach (Telemetry_Schema::TABLE_SAVE_BOOL_KEYS as $bool_key) {
                    if (array_key_exists($bool_key, $merged)) {
                        $merged[$bool_key] = Domain_Values::to_bool($merged[$bool_key]);
                    }
                }
            }

            if ($normalized_event === 'plan_change') {
                foreach (array('change', 'plan_name') as $plan_key) {
                    if (array_key_exists($plan_key, $merged)) {
                        $merged[$plan_key] = Domain_Values::sanitize_identifier($merged[$plan_key]);
                    }
                }
            }

            // Enforce authoritative schema_version and env_type from the envelope.
            $merged['schema_version'] = Telemetry_Envelope::SCHEMA_VERSION;
            $merged['env_type'] = $resolved_envelope->env_type;

            return $merged;
        }

        /**
         * Restrict nested telemetry summary fields to flat string => non-negative int count maps.
         *
         * @param mixed $raw_map
         * @return array<string, int>
         */
        private static function sanitize_count_map($raw_map)
        {
            if (!is_array($raw_map)) {
                return array();
            }

            $safe = array();
            foreach ($raw_map as $key => $value) {
                if (!is_string($key)) {
                    continue;
                }

                $clean_key = Domain_Values::sanitize_identifier($key);
                if ($clean_key === '' || ctype_digit($clean_key)) {
                    continue;
                }

                if (is_int($value)) {
                    if ($value >= 0) {
                        $safe[$clean_key] = $value;
                    }
                    continue;
                }

                if (is_string($value) && ctype_digit(trim($value))) {
                    $safe[$clean_key] = (int) trim($value);
                }
            }

            return $safe;
        }

        /**
         * @param mixed $envelope
         * @return Telemetry_Envelope
         */
        private static function resolve_envelope($envelope)
        {
            if ($envelope instanceof Telemetry_Envelope) {
                return $envelope;
            }
            if (is_array($envelope)) {
                return new Telemetry_Envelope(self::strip_pii_recursive($envelope));
            }
            return new Telemetry_Envelope();
        }

        /**
         * @param array<mixed, mixed> $data
         * @return array<mixed, mixed>
         */
        private static function strip_pii_recursive(array $data)
        {
            $clean = array();
            foreach ($data as $key => $value) {
                if (is_string($key) && self::is_pii_key($key)) {
                    continue;
                }
                if (is_array($value)) {
                    $clean[$key] = self::strip_pii_recursive($value);
                } elseif (is_object($value)) {
                    // Never pass arbitrary objects or SDK entities directly into telemetry.
                    continue;
                } else {
                    $clean[$key] = $value;
                }
            }
            return $clean;
        }

        /**
         * @param string $key
         * @return bool
         */
        private static function is_pii_key($key)
        {
            $normalized = strtolower(trim($key));
            if (in_array($normalized, Telemetry_Schema::PII_KEYS, true)) {
                return true;
            }
            foreach (Telemetry_Schema::PII_SUFFIXES as $suffix) {
                if (Domain_Values::ends_with($normalized, $suffix)) {
                    return true;
                }
            }
            return false;
        }

        /**
         * @param string               $key
         * @param array<string, mixed> $constants
         * @param array<string, mixed> $env_vars
         * @return mixed
         */
        private static function read_config_value($key, array $constants, array $env_vars)
        {
            if (array_key_exists($key, $constants) && $constants[$key] !== null) {
                return $constants[$key];
            }
            if (array_key_exists($key, $env_vars) && $env_vars[$key] !== null) {
                return $env_vars[$key];
            }
            return null;
        }

        /**
         * @param string $raw_host
         * @return string
         */
        private static function normalize_host($raw_host)
        {
            $text = Domain_Values::lower($raw_host);
            if ($text === '') {
                return '';
            }

            if (strpos($text, '://') !== false) {
                $parsed = parse_url($text, PHP_URL_HOST);
                $text = is_string($parsed) ? $parsed : '';
            } else {
                // Strip path or port if a bare host:port/path string was supplied.
                $slash_pos = strpos($text, '/');
                if ($slash_pos !== false) {
                    $text = substr($text, 0, $slash_pos);
                }
                if (strpos($text, '[') === 0) {
                    $end_bracket = strpos($text, ']');
                    $text = $end_bracket !== false ? substr($text, 1, $end_bracket - 1) : $text;
                } elseif (substr_count($text, ':') === 1) {
                    $colon_pos = strpos($text, ':');
                    if ($colon_pos !== false) {
                        $text = substr($text, 0, $colon_pos);
                    }
                }
            }

            return rtrim(trim($text), '.');
        }

        /**
         * @param string $host
         * @return bool
         */
        private static function is_local_host($host)
        {
            if (
                $host === 'localhost'
                || $host === '127.0.0.1'
                || $host === '::1'
                || $host === '0.0.0.0'
                || Domain_Values::ends_with($host, '.localhost')
            ) {
                return true;
            }

            foreach (Telemetry_Schema::LOCAL_TLDS as $suffix) {
                if (Domain_Values::ends_with($host, $suffix)) {
                    return true;
                }
            }

            if (strpos($host, 'local.') === 0) {
                return true;
            }

            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                if (strpos($host, '10.') === 0 || strpos($host, '192.168.') === 0) {
                    return true;
                }
                if (preg_match('/^172\.(1[6-9]|2[0-9]|3[0-1])\./', $host) === 1) {
                    return true;
                }
            }

            return false;
        }

        /**
         * @param string $host
         * @return bool
         */
        private static function is_staging_host($host)
        {
            foreach (Telemetry_Schema::STAGING_SUFFIXES as $suffix) {
                if (Domain_Values::ends_with($host, $suffix)) {
                    return true;
                }
            }

            $labels = explode('.', $host);
            $subdomain_limit = count($labels) - 2;
            foreach ($labels as $index => $label) {
                // Only examine subdomain labels, never a 2-label registrable domain like dev.to.
                if ($index >= $subdomain_limit) {
                    break;
                }
                if (in_array($label, Telemetry_Schema::STAGING_SUBDOMAIN_LABELS, true)) {
                    return true;
                }
                if (Domain_Values::ends_with($label, '-staging') || Domain_Values::ends_with($label, '-stage')) {
                    return true;
                }
            }

            return false;
        }
    }
}
