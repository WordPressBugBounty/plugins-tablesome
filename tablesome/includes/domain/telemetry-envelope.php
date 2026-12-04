<?php

namespace Tablesome\Includes\Domain;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('\Tablesome\Includes\Domain\Telemetry_Envelope')) {
    /**
     * Zero-PII runtime metadata envelope attached to schema_version 2 telemetry events.
     *
     * @property-read int    $schema_version
     * @property-read string $env_type
     * @property-read string $plugin_version
     * @property-read string $wp_version
     * @property-read string $php_version
     * @property-read string $language
     * @property-read bool   $is_multisite
     * @property-read int    $site_id
     * @property-read int    $user_id
     * @property-read string $plan
     * @property-read bool   $is_trial
     * @property-read bool   $is_free_plan
     */
    class Telemetry_Envelope
    {
        use Immutable_Struct_Trait;

        const SCHEMA_VERSION = 2;

        /** @var int */
        private $schema_version;

        /** @var string */
        private $env_type;

        /** @var string */
        private $plugin_version;

        /** @var string */
        private $wp_version;

        /** @var string */
        private $php_version;

        /** @var string */
        private $language;

        /** @var bool */
        private $is_multisite;

        /** @var int */
        private $site_id;

        /** @var int */
        private $user_id;

        /** @var string */
        private $plan;

        /** @var bool */
        private $is_trial;

        /** @var bool */
        private $is_free_plan;

        /**
         * @param array<string, mixed> $props
         */
        public function __construct(array $props = array())
        {
            $env_type = isset($props['env_type']) && is_scalar($props['env_type'])
                ? strtolower(trim((string) $props['env_type']))
                : '';
            if (!in_array($env_type, array('local', 'staging', 'production'), true)) {
                $host = isset($props['host']) && is_scalar($props['host']) ? (string) $props['host'] : '';
                $wp_env = isset($props['wp_env_type']) && is_scalar($props['wp_env_type']) ? (string) $props['wp_env_type'] : '';
                $env_type = Telemetry_Sanitizer::get_env_type($host, $wp_env);
            }

            $this->schema_version = self::SCHEMA_VERSION;
            $this->env_type = $env_type;
            $this->plugin_version = Domain_Values::array_str($props, 'plugin_version');
            $this->wp_version = Domain_Values::array_str($props, 'wp_version');
            $this->php_version = Domain_Values::array_str($props, 'php_version');
            $this->language = Domain_Values::array_str($props, 'language');
            $this->is_multisite = !empty($props['is_multisite']);
            $this->site_id = Domain_Values::array_non_neg_int($props, 'site_id');
            $this->user_id = Domain_Values::array_non_neg_int($props, 'user_id');
            $this->plan = Domain_Values::array_str($props, 'plan', 'free');
            $this->is_trial = !empty($props['is_trial']);
            $this->is_free_plan = array_key_exists('is_free_plan', $props) ? (bool) $props['is_free_plan'] : true;
        }

        /**
         * Build an envelope safely when Freemius objects ($tablesome_fs, get_site(), get_user()) may be null/false.
         *
         * @param mixed                $fs
         * @param array<string, mixed> $context
         * @return self
         */
        public static function from_freemius($fs = null, array $context = array())
        {
            $site = null;
            $user = null;
            $plan = 'free';
            $is_trial = false;
            $is_free_plan = true;

            if (is_object($fs)) {
                if (method_exists($fs, 'get_site')) {
                    $candidate_site = $fs->get_site();
                    if (is_object($candidate_site)) {
                        $site = $candidate_site;
                    }
                }
                if (method_exists($fs, 'get_user')) {
                    $candidate_user = $fs->get_user();
                    if (is_object($candidate_user)) {
                        $user = $candidate_user;
                    }
                }
                if (method_exists($fs, 'get_plan_name')) {
                    $raw_plan = $fs->get_plan_name();
                    if (is_scalar($raw_plan) && trim((string) $raw_plan) !== '') {
                        $plan = (string) $raw_plan;
                    }
                }
                if (method_exists($fs, 'is_trial')) {
                    $is_trial = (bool) $fs->is_trial();
                }
                if (method_exists($fs, 'is_free_plan')) {
                    $is_free_plan = (bool) $fs->is_free_plan();
                }
            }

            $site_id = 0;
            if ($site !== null) {
                if (isset($site->id) && is_numeric($site->id)) {
                    $site_id = max(0, (int) $site->id);
                } elseif (isset($site->site_id) && is_numeric($site->site_id)) {
                    $site_id = max(0, (int) $site->site_id);
                }
            } elseif (isset($context['site_id']) && is_numeric($context['site_id'])) {
                $site_id = max(0, (int) $context['site_id']);
            }

            $user_id = 0;
            if ($user !== null && isset($user->id) && is_numeric($user->id)) {
                $user_id = max(0, (int) $user->id);
            } elseif (isset($context['user_id']) && is_numeric($context['user_id'])) {
                $user_id = max(0, (int) $context['user_id']);
            }

            $wp_version = Domain_Values::array_str($context, 'wp_version');
            if ($wp_version === '' && $site !== null && isset($site->platform_version) && is_scalar($site->platform_version)) {
                $wp_version = (string) $site->platform_version;
            }

            $php_version = Domain_Values::array_str($context, 'php_version');
            if ($php_version === '' && $site !== null && isset($site->programming_language_version) && is_scalar($site->programming_language_version)) {
                $php_version = (string) $site->programming_language_version;
            }

            $language = Domain_Values::array_str($context, 'language');
            if ($language === '' && $site !== null && isset($site->language) && is_scalar($site->language)) {
                $language = (string) $site->language;
            }

            return new self(array(
                'env_type' => isset($context['env_type']) ? $context['env_type'] : '',
                'host' => isset($context['host']) ? $context['host'] : '',
                'wp_env_type' => isset($context['wp_env_type']) ? $context['wp_env_type'] : '',
                'plugin_version' => isset($context['plugin_version']) ? $context['plugin_version'] : '',
                'wp_version' => $wp_version,
                'php_version' => $php_version,
                'language' => $language,
                'is_multisite' => !empty($context['is_multisite']),
                'site_id' => $site_id,
                'user_id' => $user_id,
                'plan' => isset($context['plan']) && is_scalar($context['plan']) && trim((string) $context['plan']) !== ''
                    ? (string) $context['plan']
                    : $plan,
                'is_trial' => array_key_exists('is_trial', $context) ? (bool) $context['is_trial'] : $is_trial,
                'is_free_plan' => array_key_exists('is_free_plan', $context) ? (bool) $context['is_free_plan'] : $is_free_plan,
            ));
        }

        /**
         * @return array<string, mixed>
         */
        public function to_array()
        {
            return array(
                'schema_version' => $this->schema_version,
                'env_type' => $this->env_type,
                'plugin_version' => $this->plugin_version,
                'wp_version' => $this->wp_version,
                'php_version' => $this->php_version,
                'language' => $this->language,
                'is_multisite' => $this->is_multisite,
                'site_id' => $this->site_id,
                'user_id' => $this->user_id,
                'plan' => $this->plan,
                'is_trial' => $this->is_trial,
                'is_free_plan' => $this->is_free_plan,
            );
        }
    }
}
