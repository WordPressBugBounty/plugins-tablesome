<?php

namespace Tablesome\Includes\Domain;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('\Tablesome\Includes\Domain\Domain_Values')) {
    /**
     * Pure PHP 7.4 scalar coercion, string-matching, and zero-PII short-code sanitization helpers.
     */
    class Domain_Values
    {
        /**
         * @param mixed  $value
         * @param string $default
         * @return string
         */
        public static function str($value, $default = '')
        {
            if (!is_scalar($value) || is_bool($value)) {
                return $default;
            }
            $trimmed = trim((string) $value);
            return $trimmed !== '' ? $trimmed : $default;
        }

        /**
         * @param mixed  $value
         * @param string $default
         * @return string
         */
        public static function lower($value, $default = '')
        {
            $str = self::str($value, '');
            return $str !== '' ? strtolower($str) : $default;
        }

        /**
         * @param array<string|int, mixed> $data
         * @param string                   $key
         * @param string                   $default
         * @return string
         */
        public static function array_str(array $data, $key, $default = '')
        {
            return array_key_exists($key, $data) ? self::str($data[$key], $default) : $default;
        }

        /**
         * @param array<string|int, mixed> $data
         * @param string                   $key
         * @param string                   $default
         * @return string
         */
        public static function array_lower(array $data, $key, $default = '')
        {
            return array_key_exists($key, $data) ? self::lower($data[$key], $default) : $default;
        }

        /**
         * @param array<string|int, mixed> $data
         * @param array<int, string>       $keys
         * @param string                   $default
         * @return string
         */
        public static function first_str(array $data, array $keys, $default = '')
        {
            foreach ($keys as $key) {
                $val = self::array_str($data, $key, '');
                if ($val !== '') {
                    return $val;
                }
            }
            return $default;
        }

        /**
         * @param mixed $value
         * @param int   $default
         * @return int
         */
        public static function non_neg_int($value, $default = 0)
        {
            if (!is_numeric($value)) {
                return max(0, (int) $default);
            }
            return max(0, (int) $value);
        }

        /**
         * @param array<string|int, mixed> $data
         * @param string                   $key
         * @param int                      $default
         * @return int
         */
        public static function array_non_neg_int(array $data, $key, $default = 0)
        {
            return array_key_exists($key, $data) ? self::non_neg_int($data[$key], $default) : max(0, (int) $default);
        }

        /**
         * Parse boolean/truthy values consistently across trigger statuses, flags, and telemetry inputs.
         *
         * @param mixed              $value
         * @param array<int, string> $truthy_strings
         * @param bool               $nonzero_int_is_true
         * @return bool
         */
        public static function to_bool(
            $value,
            array $truthy_strings = array('1', 'true', 'yes', 'on'),
            $nonzero_int_is_true = false
        ) {
            if (is_bool($value)) {
                return $value;
            }
            if (is_int($value) || is_float($value)) {
                return $nonzero_int_is_true ? ((int) $value !== 0) : ((int) $value === 1);
            }
            if (is_string($value)) {
                $low = strtolower(trim($value));
                return in_array($low, $truthy_strings, true);
            }
            return false;
        }

        /**
         * PHP 7.4 compatible ends_with helper.
         *
         * @param string $haystack
         * @param string $needle
         * @return bool
         */
        public static function ends_with($haystack, $needle)
        {
            $len = strlen($needle);
            if ($len === 0) {
                return true;
            }
            if (strlen($haystack) < $len) {
                return false;
            }
            return substr($haystack, -$len) === $needle;
        }

        /**
         * Accept only exact breadcrumb codes. Arbitrary text cannot be normalized into a code.
         *
         * @param mixed $raw_code
         * @return string|null
         */
        public static function sanitize_breadcrumb_code($raw_code)
        {
            return in_array($raw_code, Telemetry_Schema::ONBOARDING_BREADCRUMBS, true) ? $raw_code : null;
        }

        /**
         * Sanitize a short non-PII scalar identifier such as attempt_id or error_code.
         *
         * @param mixed $raw_value
         * @return string
         */
        public static function sanitize_identifier($raw_value)
        {
            return self::sanitize_short_code($raw_value, '/[^a-zA-Z0-9._:-]/', true, Telemetry_Schema::MAX_CODE_LENGTH);
        }

        /**
         * @param mixed  $raw_value
         * @param string $strip_pattern
         * @param bool   $reject_whitespace
         * @param int    $max_length
         * @return string
         */
        private static function sanitize_short_code($raw_value, $strip_pattern, $reject_whitespace, $max_length)
        {
            if (!is_scalar($raw_value) || is_bool($raw_value)) {
                return '';
            }

            $text = trim((string) $raw_value);
            if ($text === '' || strpos($text, '@') !== false || strpos($text, '://') !== false) {
                return '';
            }
            if ($reject_whitespace && preg_match('/\s/', $text) === 1) {
                return '';
            }

            $clean = preg_replace($strip_pattern, '', $text);
            if (!is_string($clean) || $clean === '') {
                return '';
            }

            if (strlen($clean) > $max_length) {
                $clean = substr($clean, 0, $max_length);
            }

            return $clean;
        }
    }
}
