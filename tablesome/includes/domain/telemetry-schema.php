<?php

namespace Tablesome\Includes\Domain;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('\Tablesome\Includes\Domain\Telemetry_Schema')) {
    /**
     * Declarative zero-PII schema_version 2 telemetry policy: internal runner filters,
     * host classification suffixes, PII deny-lists, and per-event property allowlists.
     */
    class Telemetry_Schema
    {
        const MAX_BREADCRUMBS = 5;
        const MAX_CODE_LENGTH = 64;

        const ONBOARDING_BREADCRUMBS = array(
            'tab:forms', 'tab:tables', 'tab:pro', 'open:table', 'fix:saving',
            'click:blank_table', 'click:blank_from_empty', 'click:import_table', 'click:sample_table', 'click:remove_test',
            'autosave:on', 'autosave:off',
            'discover:publish_page', 'discover:apps_sync', 'discover:email_logs', 'discover:frontend_editing',
            'demand:public_page', 'demand:posts_woo', 'demand:pricing_table', 'demand:other_builder', 'demand:other',
            'click:email_log_fallback',
            'click:test_form:cf7', 'click:test_form:wpforms', 'click:test_form:elementor',
            'click:test_form:fluent', 'click:test_form:forminator', 'click:test_form:gravity',
            'req:ninja-forms', 'req:sureforms', 'req:metform', 'req:bricks', 'req:kadence',
            'req:formidable', 'req:ws-form',
        );

        const INTERNAL_DOMAINS = array(
            'pauple.com',
            'tablesomewp.com',
            'helpiewp.com',
        );

        const INTERNAL_ENV_VALUES = array(
            'development',
            'testing',
        );

        const PII_KEYS = array(
            'site_url',
            'home_url',
            'siteurl',
            'home',
            'url',
            'page_url',
            'page_source_url',
            'email',
            'user_email',
            'admin_email',
            'login_name',
            'user_login',
            'username',
            'user_name',
            'display_name',
            'first_name',
            'last_name',
            'ip',
            'user_ip',
            'ip_address',
            'remote_addr',
            'client_ip',
            'x_forwarded_for',
            'http_x_forwarded_for',
            'password',
            'api_key',
            'openai_api_key',
            'mailchimp_api_key',
            'notion_api_key',
            'access_token',
            'refresh_token',
            'secret_key',
            'client_secret',
        );

        const PII_SUFFIXES = array(
            '_email',
            '_ip',
            '_api_key',
            '_secret',
            '_password',
        );

        const LOCAL_TLDS = array(
            '.local',
            '.test',
            '.localdomain',
            '.lan',
            '.home',
            '.internal',
            '.lndo.site',
            '.ddev.site',
        );

        const STAGING_SUFFIXES = array(
            '.flywheelstaging.com',
            '.pantheonsite.io',
            '.instawp.xyz',
            '.tastewp.com',
        );

        const STAGING_SUBDOMAIN_LABELS = array(
            'staging',
            'stage',
            'stg',
            'preprod',
            'uat',
            'sandbox',
            'dev',
        );

        const EVENT_ALLOWLISTS = array(
            'plugin_version_booted' => array(
                'plugin_version',
                'previous_version',
                'prior_version',
                'install_type',
                'is_upgrader',
                'is_fresh_install',
                'cohort',
                'supported_forms_count',
                'detected_forms_count',
                'detected_builders',
                'unmatched_builders',
                'previously_linked_form_tables_count',
                'linked_form_tables_count',
                'verified_form_tables_count',
                'preexisting_tables_count',
                'tables_count',
                'captured_rows_bucket',
            ),
            'onboarding_forms_seen' => array(
                'supported_forms_count',
                'detected_forms_count',
                'detected_builders',
                'unmatched_builders',
                'previously_linked_form_tables_count',
                'linked_form_tables_count',
                'verified_form_tables_count',
                'first_clicks',
                'active_tab',
                'default_tab',
                'install_type',
                'is_upgrader',
                'is_fresh_install',
                'previous_version',
                'cohort',
            ),
            'form_table_verified' => array(
                'integration',
                'table_id',
                'record_id',
                'rows_affected',
                'table_opened',
                'opened_table',
                'is_table_opened',
                'setup_seconds',
                'verification_seconds',
                'elapsed_seconds',
                'verification_mode',
                'source',
                'attempt_id',
                'error_code',
                'first_clicks',
                'response_status',
                'status',
                'success',
                'is_preexisting',
                'source_version',
                'verified_form_tables_count',
                'previously_linked_form_tables_count',
            ),
            'tablesome_table_save' => array(
                'table_id',
                'mode',
                'update_type',
                'origin_location',
                'response_status',
                'status',
                'success',
                'triggers_count',
                'columns_count',
                'records_count',
                'records_inserted_count',
                'records_updated_count',
                'records_deleted_count',
                'triggers',
                'actions',
                'columns',
                'record_id',
                'is_preexisting',
                'first_clicks',
            ),
            'deactivate' => array(
                'hours_since_version_boot',
                'hours_since_boot',
                'captured_rows_bucket',
                'verified_form_tables_count',
                'previously_linked_form_tables_count',
                'preexisting_form_tables_count',
                'preexisting_tables_count',
                'tables_count',
                'supported_forms_count',
                'unmatched_builders',
                'first_clicks',
                'install_type',
                'is_upgrader',
                'is_fresh_install',
                'previous_version',
                'cohort',
                'reason',
            ),
            'save_settings' => array(
                'show_serial_number_column',
                'search',
                'hide_table_header',
                'sorting',
                'export',
                'filters',
                'date_timezone',
                'wp_site_search',
                'num_of_records_per_page',
                'pagination_show_first_and_last_buttons',
                'pagination_show_previous_and_next_buttons',
                'sticky_first_column',
                'enable_min_column_width',
                'min_column_width',
                'enable_max_column_width',
                'max_column_width',
                'table_display_mode',
                'mobile_layout_mode',
                'style_disable',
                'enabled_all_forms_entries',
            ),
            'plan_change' => array(
                'change',
                'plan_name',
            ),
        );

        const TABLE_SAVE_ENUMS = array(
            'mode' => array('editor', 'read-only', 'frontend'),
            'update_type' => array('create', 'edit', 'batch'),
            'origin_location' => array('backend', 'frontend', 'import'),
            'response_status' => array('success', 'failed', 'partial'),
            'status' => array('success', 'failed', 'partial'),
        );

        const TABLE_SAVE_INT_KEYS = array(
            'table_id',
            'record_id',
            'triggers_count',
            'columns_count',
            'records_count',
            'records_inserted_count',
            'records_updated_count',
            'records_deleted_count',
        );

        const TABLE_SAVE_BOOL_KEYS = array(
            'success',
            'is_preexisting',
        );

        /**
         * @param string $event_name
         * @return array<int, string>
         */
        public static function allowlist_for($event_name)
        {
            return isset(self::EVENT_ALLOWLISTS[$event_name]) ? self::EVENT_ALLOWLISTS[$event_name] : array();
        }
    }
}
