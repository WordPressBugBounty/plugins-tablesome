<?php

namespace Tablesome\Includes;

use Tablesome\Includes\Domain\Telemetry_Envelope;

if (!defined('ABSPATH')) {
    exit;
} // Exit if accessed directly

if (!class_exists('\Tablesome\Includes\Freemius_Utils')) {
    class Freemius_Utils
    {
        /**
         * Return null-safe, zero-PII Freemius collection properties.
         *
         * @param mixed $fs
         * @param bool  $use_global_when_null
         * @return array<string, mixed>
         */
        public function get_collection_props($fs = null, $use_global_when_null = true)
        {
            $resolved_fs = $this->resolve_fs($fs, $use_global_when_null);

            $envelope = Telemetry_Envelope::from_freemius(
                $resolved_fs,
                array(
                    'plugin_version' => defined('TABLESOME_VERSION') ? TABLESOME_VERSION : '',
                    'wp_version' => function_exists('get_bloginfo') ? get_bloginfo('version') : '',
                    'php_version' => phpversion(),
                    'language' => function_exists('get_locale') ? get_locale() : '',
                    'is_multisite' => function_exists('is_multisite') ? is_multisite() : false,
                )
            );

            return array(
                'plan' => $envelope->plan,
                'wp_version' => $envelope->wp_version,
                'php_version' => $envelope->php_version,
                'user_id' => $envelope->user_id,
                'site_id' => $envelope->site_id,
                'language' => $envelope->language,
                'is_trial' => $envelope->is_trial,
                'is_free_plan' => $envelope->is_free_plan,
            );
        }

        /**
         * @param mixed $fs
         * @param bool  $use_global_when_null
         * @return bool
         */
        public function is_registered_and_allowed_tracking($fs = null, $use_global_when_null = true)
        {
            $resolved_fs = $this->resolve_fs($fs, $use_global_when_null);
            if (!is_object($resolved_fs)) {
                return false;
            }
            if (!method_exists($resolved_fs, 'is_registered') || !method_exists($resolved_fs, 'is_tracking_allowed')) {
                return false;
            }

            return (bool) ($resolved_fs->is_registered() && $resolved_fs->is_tracking_allowed());
        }

        /**
         * @param mixed $fs
         * @param bool  $use_global_when_null
         * @return bool
         */
        public function can_track($fs = null, $use_global_when_null = true)
        {
            $allowed_tracking = $this->is_registered_and_allowed_tracking($fs, $use_global_when_null);

            /** Compatible with the tablesome below version 0.4.1 */
            $can_track_below_v041 = $this->can_track_below_v041();
            return ($allowed_tracking && $can_track_below_v041);
        }

        public function can_track_below_v041()
        {
            $can_track_events = get_option('tablesome_can_track_events');

            if ($can_track_events == 'disabled') {
                return false;
            }

            return true;
        }

        /**
         * @param mixed $fs
         * @param bool  $use_global_when_null
         * @return mixed
         */
        private function resolve_fs($fs = null, $use_global_when_null = true)
        {
            if ($fs !== null || !$use_global_when_null) {
                return $fs;
            }

            global $tablesome_fs;
            return isset($tablesome_fs) ? $tablesome_fs : null;
        }
    }
}
