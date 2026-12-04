<?php

namespace Tablesome\Includes\Tracking;

use Tablesome\Includes\Domain\Onboarding_Attribution_SM;
use Tablesome\Includes\Domain\Domain_Values;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('\Tablesome\Includes\Tracking\Breadcrumbs')) {
    /**
     * Stores up to 5 distinct onboarding click codes in non-autoloaded WP options
     * and detects active unsupported form builders.
     */
    class Breadcrumbs
    {
        const OPTION_NAME = 'tablesome_onboarding_breadcrumbs';

        const UNSUPPORTED_BUILDERS = array(
            'ninja-forms',
            'sureforms',
            'metform',
            'bricks',
            'kadence',
            'formidable',
            'ws-form',
        );

        const PLUGIN_SLUG_MAP = array(
            'ninja-forms' => 'ninja-forms',
            'sureforms' => 'sureforms',
            'sureforms-pro' => 'sureforms',
            'metform' => 'metform',
            'metform-pro' => 'metform',
            'bricks' => 'bricks',
            'bricks-forms' => 'bricks',
            'kadence-blocks' => 'kadence',
            'kadence-blocks-pro' => 'kadence',
            'kadence-forms' => 'kadence',
            'kadence' => 'kadence',
            'formidable' => 'formidable',
            'formidable-pro' => 'formidable',
            'ws-form' => 'ws-form',
            'ws-form-pro' => 'ws-form',
        );

        /**
         * Retrieve stored onboarding breadcrumbs (max 5 distinct codes).
         *
         * @return array<int, string>
         */
        public static function get()
        {
            $raw = get_option(self::OPTION_NAME, array());
            if (!is_array($raw)) {
                return array();
            }

            $state = Onboarding_Attribution_SM::create_initial_state(array(
                'first_clicks' => $raw,
            ));

            return $state['first_clicks'];
        }

        /**
         * Sanitize and append an onboarding breadcrumb code, storing non-autoloaded (cap 5).
         *
         * @param mixed       $code
         * @param string|null $outcome One of 'recorded', 'unavailable', or 'storage_failed'.
         * @return array<int, string>
         */
        public static function record($code, &$outcome = null)
        {
            $current = self::get();
            $code = Domain_Values::sanitize_breadcrumb_code($code);
            $outcome = 'unavailable';
            if ($code === null) {
                return $current;
            }
            $transition = Onboarding_Attribution_SM::transition(
                array('first_clicks' => $current),
                'append_breadcrumb',
                array('code' => $code)
            );
            $updated = $transition['state']['first_clicks'];

            if ($updated !== $current || get_option(self::OPTION_NAME, null) === null) {
                $saved = self::save_non_autoloaded_option(self::OPTION_NAME, $updated);
                $stored = self::get();
                if (!$saved || $stored !== $updated) {
                    $outcome = in_array($code, $stored, true) ? 'recorded' : 'storage_failed';
                    return $stored;
                }
            }

            $outcome = in_array($code, $updated, true) ? 'recorded' : 'unavailable';
            return $updated;
        }

        /**
         * Clear stored onboarding breadcrumbs.
         *
         * @return void
         */
        public static function clear()
        {
            delete_option(self::OPTION_NAME);
        }

        /**
         * Detect active unsupported form-builder canonical slugs from active plugins and active theme (Bricks).
         *
         * @param array<int, string>|null $active_plugins Optional list of active plugin files/slugs.
         * @param mixed                   $active_theme   Optional active theme slug/object.
         * @return array<int, string>
         */
        public static function detect_unsupported_builders($active_plugins = null, $active_theme = null)
        {
            $detected = array();

            if ($active_plugins === null) {
                $plugins = get_option('active_plugins', array());
                $active_plugins = is_array($plugins) ? $plugins : array();

                if (function_exists('is_multisite') && is_multisite()) {
                    $network_plugins = get_site_option('active_sitewide_plugins', array());
                    if (is_array($network_plugins) && !empty($network_plugins)) {
                        $active_plugins = array_merge($active_plugins, array_keys($network_plugins));
                    }
                }
            }

            if (is_array($active_plugins)) {
                foreach ($active_plugins as $plugin_path) {
                    if (!is_scalar($plugin_path)) {
                        continue;
                    }
                    $slug = self::extract_plugin_folder_slug((string) $plugin_path);
                    if ($slug !== '' && isset(self::PLUGIN_SLUG_MAP[$slug])) {
                        $detected[self::PLUGIN_SLUG_MAP[$slug]] = true;
                    }
                }
            }

            if (self::is_bricks_theme_active($active_theme)) {
                $detected['bricks'] = true;
            }

            $ordered = array();
            foreach (self::UNSUPPORTED_BUILDERS as $canonical) {
                if (isset($detected[$canonical])) {
                    $ordered[] = $canonical;
                }
            }

            return $ordered;
        }

        /**
         * @param string $plugin_path
         * @return string
         */
        private static function extract_plugin_folder_slug($plugin_path)
        {
            $normalized = strtolower(trim(str_replace('\\', '/', $plugin_path)));
            if ($normalized === '') {
                return '';
            }

            $slash_pos = strpos($normalized, '/');
            if ($slash_pos !== false) {
                return substr($normalized, 0, $slash_pos);
            }

            return (string) preg_replace('/\.php$/', '', $normalized);
        }

        /**
         * @param mixed $active_theme
         * @return bool
         */
        private static function is_bricks_theme_active($active_theme = null)
        {
            $candidates = array();

            if ($active_theme !== null) {
                if (is_string($active_theme)) {
                    $candidates[] = $active_theme;
                } elseif (is_array($active_theme)) {
                    foreach (array('template', 'stylesheet', 'text_domain', 'TextDomain', 'slug') as $key) {
                        if (isset($active_theme[$key]) && is_scalar($active_theme[$key])) {
                            $candidates[] = (string) $active_theme[$key];
                        }
                    }
                } elseif (is_object($active_theme) && method_exists($active_theme, 'get_template')) {
                    $candidates[] = (string) $active_theme->get_template();
                    if (method_exists($active_theme, 'get_stylesheet')) {
                        $candidates[] = (string) $active_theme->get_stylesheet();
                    }
                    if (method_exists($active_theme, 'get')) {
                        $candidates[] = (string) $active_theme->get('TextDomain');
                    }
                }
            } else {
                if (function_exists('get_template')) {
                    $candidates[] = (string) get_template();
                }
                if (function_exists('get_stylesheet')) {
                    $candidates[] = (string) get_stylesheet();
                }
                if (function_exists('wp_get_theme')) {
                    $theme = wp_get_theme();
                    if (is_object($theme) && method_exists($theme, 'get_template')) {
                        $candidates[] = (string) $theme->get_template();
                        $candidates[] = (string) $theme->get_stylesheet();
                        $candidates[] = (string) $theme->get('TextDomain');
                    }
                }
            }

            foreach ($candidates as $candidate) {
                $normalized = strtolower(trim($candidate));
                if ($normalized === 'bricks' || $normalized === 'bricks-builder') {
                    return true;
                }
            }

            return false;
        }

        /**
         * Store an option with autoload disabled ('no') whether creating or updating.
         *
         * @param string $option_name
         * @param mixed  $value
         * @return bool
         */
        public static function save_non_autoloaded_option($option_name, $value)
        {
            if (get_option($option_name, null) === null) {
                return add_option($option_name, $value, '', 'no');
            }

            return update_option($option_name, $value, false);
        }
    }
}
