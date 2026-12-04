<?php

namespace Tablesome\Includes\Settings;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Owns capture-setting writes from onboarding and Settings under one site lock.
 * The revision fences older onboarding requests, including after a same-value Settings save.
 */
class Auto_Save_Store
{
    private const LEGACY_REVISION_OPTION = 'tablesome_onboarding_auto_save_revision';
    private const REVISION_KEY = 'auto_save_revision';
    private const CAPTURE_KEY = 'enabled_all_forms_entries';

    /** @return array<string, mixed>|\WP_Error */
    public function read()
    {
        $stored = $this->read_options();
        return \is_wp_error($stored) ? $stored : $this->snapshot($stored);
    }

    /**
     * A null enabled value settles the expected revision without changing the setting.
     * A stale request returns the current snapshot without making either write.
     *
     * @param bool|null $enabled
     * @param string|null $expected_revision Null for callers of the original endpoint.
     * @return array<string, mixed>|\WP_Error
     */
    public function write($enabled, $expected_revision)
    {
        $prepare_setting = $enabled === null ? null : static function (array $settings) use ($enabled) {
            $settings[self::CAPTURE_KEY] = $enabled;
            return $settings;
        };
        return $this->save($expected_revision, $prepare_setting);
    }

    /**
     * Persist the complete, validated Settings form and fence earlier requests.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>|\WP_Error
     */
    public function save_settings(array $settings)
    {
        $settings[self::CAPTURE_KEY] = $this->capture_enabled($settings);
        return $this->save(null, static function () use ($settings) {
            return $settings;
        });
    }

    /**
     * @param string|null $expected_revision
     * @param (callable(array<string, mixed>): array<string, mixed>)|null $prepare_settings
     * @return array<string, mixed>|\WP_Error
     */
    private function save($expected_revision, ?callable $prepare_settings)
    {
        global $wpdb;
        $lock = 'tablesome_auto_save_' . md5(DB_NAME . '|' . $wpdb->options);
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, 5)) !== '1') {
            return $this->unavailable();
        }

        try {
            $stored = $this->read_options();
            if (\is_wp_error($stored)) {
                return $stored;
            }
            if ($expected_revision !== null && $expected_revision !== $stored['revision']) {
                return $this->snapshot($stored) + array('accepted' => false);
            }

            // One option write publishes the settings and the revision together.
            // Even a same-value save changes the revision and must persist.
            $settings = $prepare_settings === null ? $stored['settings'] : $prepare_settings($stored['settings']);
            $revision = \wp_generate_uuid4();
            $settings[self::REVISION_KEY] = $revision;
            $this->refresh_settings_cache();
            if (!\update_option(TABLESOME_OPTIONS, $settings)) {
                return $this->unavailable();
            }

            return $this->snapshot(array('settings' => $settings, 'revision' => $revision)) + array('accepted' => true);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /** @return array{settings: array<string, mixed>, revision: string}|\WP_Error */
    private function read_options()
    {
        global $wpdb;
        // Read storage directly because request-local option caches may predate
        // a competing write. Use the old revision until the first combined save.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN (%s, %s)",
            TABLESOME_OPTIONS,
            self::LEGACY_REVISION_OPTION
        ), ARRAY_A);
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            return $this->unavailable();
        }
        $options = array_column($rows, 'option_value', 'option_name');
        $settings = \maybe_unserialize($options[TABLESOME_OPTIONS] ?? null);
        $settings = is_array($settings) ? $settings : array();
        return array(
            'settings' => $settings,
            'revision' => (string) ($settings[self::REVISION_KEY] ?? $options[self::LEGACY_REVISION_OPTION] ?? ''),
        );
    }

    /** @param array{settings: array<string, mixed>, revision: string} $stored */
    private function snapshot(array $stored)
    {
        return array(
            'store_all_forms_enabled' => $this->capture_enabled($stored['settings']),
            'auto_save_revision' => $stored['revision'],
        );
    }

    /** @param array<string, mixed> $settings */
    private function capture_enabled(array $settings): bool
    {
        $defaults = Tablesome_Getter::default_settings();
        return (bool) ($settings[self::CAPTURE_KEY] ?? $defaults[self::CAPTURE_KEY]);
    }

    private function refresh_settings_cache()
    {
        \wp_cache_delete('alloptions', 'options');
        \wp_cache_delete('notoptions', 'options');
        \wp_cache_delete(TABLESOME_OPTIONS, 'options');
    }

    private function unavailable()
    {
        return new \WP_Error('auto_save_unavailable', __('Could not verify the Auto-save setting.', 'tablesome'), array('status' => 503));
    }
}
