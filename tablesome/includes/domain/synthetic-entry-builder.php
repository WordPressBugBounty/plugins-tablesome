<?php

namespace Tablesome\Includes\Domain;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('\Tablesome\Includes\Domain\Synthetic_Entry_Builder')) {
    /**
     * Pure builder for safe, clearly marked [TEST] table columns and a single synthetic row.
     * Supports all 6 form integrations and falls back to Notes + smart columns for 0-field forms.
     */
    class Synthetic_Entry_Builder
    {
        const MAX_FORM_COLUMNS = Field_Schema_Config::MAX_FORM_COLUMNS;
        const UNSUPPORTED_FIELD_TYPES = Field_Schema_Config::UNSUPPORTED_FIELD_TYPES;

        /**
         * Build columns, synthetic [TEST] row, and trigger match_columns for a Form_Ref.
         *
         * @param Form_Ref                 $form_ref
         * @param array<int|string, mixed> $declared_fields
         * @param string                   $page_url
         * @param int|null                 $timestamp
         * @return array<string, mixed>
         */
        public static function build(Form_Ref $form_ref, array $declared_fields, $page_url = '', $timestamp = null)
        {
            $ts_seconds = ($timestamp !== null && is_numeric($timestamp)) ? (int) $timestamp : time();
            $ts_ms = $ts_seconds * 1000;
            $date_display = gmdate('Y-m-d H:i:s', $ts_seconds);

            $safe_page_url = self::resolve_safe_page_url($page_url);
            $supported_fields = self::filter_supported_fields($declared_fields);

            $columns = array();
            $content = array();
            $db_row = array();
            $match_columns = array();
            $column_id = 0;
            $is_fallback_only = empty($supported_fields);

            if ($is_fallback_only) {
                $column_id++;
                $fallback_value = sprintf('[TEST] Sample entry for %s', $form_ref->title);
                $columns[] = array(
                    'id' => $column_id,
                    'name' => 'Notes',
                    'format' => 'text',
                );
                $content[] = array(
                    'column_id' => $column_id,
                    'type' => 'text',
                    'value' => $fallback_value,
                    'html' => $fallback_value,
                );
                $db_row['column_' . $column_id] = $fallback_value;
            } else {
                foreach (array_slice($supported_fields, 0, self::MAX_FORM_COLUMNS) as $field) {
                    $column_id++;
                    $format = Schema_Plan_Builder::cell_format_for_field_type($field['field_type']);
                    $columns[] = array(
                        'id' => $column_id,
                        'name' => $field['label'],
                        'format' => $format,
                    );

                    $cell = self::build_cell($column_id, $format, $field, $ts_seconds);
                    $content[] = $cell;
                    $db_row['column_' . $column_id] = $cell['value'];
                    if (in_array($format, array('url', 'button', 'file'), true)) {
                        $db_row['column_' . $column_id . '_meta'] = self::build_cell_meta($format, $cell);
                    }

                    $match_columns[] = array(
                        'column_id' => $column_id,
                        'column_status' => 'published',
                        'field_name' => $field['id'],
                        'field_type' => 'trigger_source',
                        'detection_mode' => 'manual',
                    );
                }
            }

            // Append Submission Date smart column
            $date_smart = Field_Schema_Config::smart_field_default('created_at');
            $column_id++;
            $columns[] = array(
                'id' => $column_id,
                'name' => $date_smart['label'],
                'format' => $date_smart['format'],
            );
            $content[] = self::make_cell($column_id, $date_smart['format'], $ts_ms, $date_display);
            $db_row['column_' . $column_id] = (string) $ts_ms;
            $match_columns[] = array(
                'column_id' => $column_id,
                'column_label' => $date_smart['label'],
                'column_format' => $date_smart['format'],
                'column_status' => 'published',
                'field_name' => 'created_at',
                'field_type' => 'tablesome_smart_fields',
                'detection_mode' => 'enabled',
            );

            // Append Page Source URL smart column
            $url_smart = Field_Schema_Config::smart_field_default('page_source_url');
            $column_id++;
            $columns[] = array(
                'id' => $column_id,
                'name' => $url_smart['label'],
                'format' => $url_smart['format'],
            );
            $url_cell = self::make_cell($column_id, $url_smart['format'], $safe_page_url, $safe_page_url, array(
                'link' => $safe_page_url,
                'linkText' => '[TEST] View Page',
            ));
            $content[] = $url_cell;
            $db_row['column_' . $column_id] = $safe_page_url;
            $db_row['column_' . $column_id . '_meta'] = self::build_cell_meta('url', $url_cell);
            $match_columns[] = array(
                'column_id' => $column_id,
                'column_label' => $url_smart['label'],
                'column_format' => $url_smart['format'],
                'column_status' => 'published',
                'field_name' => 'page_source_url',
                'field_type' => 'tablesome_smart_fields',
                'detection_mode' => 'enabled',
            );

            return array(
                'form_ref' => $form_ref->to_array(),
                'is_fallback_only' => $is_fallback_only,
                'columns' => $columns,
                'last_column_id' => $column_id,
                'table_meta' => array(
                    'columns' => $columns,
                    'meta' => array(
                        'last_column_id' => $column_id,
                    ),
                ),
                'row' => array(
                    'record_id' => 0,
                    'content' => $content,
                    'rank_order' => '0|100000:',
                ),
                'db_row' => $db_row,
                'match_columns' => $match_columns,
            );
        }

        /**
         * @param array<int|string, mixed> $declared_fields
         * @return array<int, array<string, mixed>>
         */
        private static function filter_supported_fields(array $declared_fields)
        {
            $supported = array();

            foreach ($declared_fields as $key => $field) {
                if (!is_array($field)) {
                    continue;
                }

                $field_type = strtolower(Domain_Values::first_str($field, array('field_type', 'type'), 'text'));
                if (Field_Schema_Config::is_unsupported_field_type($field_type)) {
                    continue;
                }

                $field_id = Field_Schema_Config::extract_field_id($key, $field, array('id', 'field_name'));
                if ($field_id === '') {
                    continue;
                }

                $supported[] = array(
                    'id' => $field_id,
                    'label' => Domain_Values::array_str($field, 'label', $field_id),
                    'field_type' => $field_type,
                    'options' => isset($field['options']) && is_array($field['options']) ? $field['options'] : array(),
                );
            }

            return $supported;
        }

        /**
         * @param int                  $column_id
         * @param string               $type
         * @param mixed                $value
         * @param string               $html
         * @param array<string, mixed> $extra
         * @return array<string, mixed>
         */
        private static function make_cell($column_id, $type, $value, $html, array $extra = array())
        {
            return array_merge(
                array(
                    'column_id' => $column_id,
                    'type' => $type,
                    'value' => $value,
                    'html' => $html,
                ),
                $extra
            );
        }

        /**
         * @param int                  $column_id
         * @param string               $format
         * @param array<string, mixed> $field
         * @param int                  $ts_seconds
         * @return array<string, mixed>
         */
        private static function build_cell($column_id, $format, array $field, $ts_seconds)
        {
            $field_type = $field['field_type'];
            $label = $field['label'];

            if ($format === 'email') {
                return self::make_cell($column_id, 'email', 'test-entry@example.invalid', 'test-entry@example.invalid');
            }
            if ($format === 'url') {
                $url = 'https://example.invalid/test-entry';
                return self::make_cell($column_id, 'url', $url, $url, array('link' => $url, 'linkText' => '[TEST] Sample Link'));
            }
            if ($format === 'number') {
                return self::make_cell($column_id, 'number', 42, '42');
            }
            if ($format === 'date') {
                return self::make_cell($column_id, 'date', $ts_seconds * 1000, gmdate('Y-m-d', $ts_seconds));
            }
            if ($format === 'textarea') {
                $text = sprintf('[TEST] Sample multi-line entry for %s', $label);
                return self::make_cell($column_id, 'textarea', $text, $text);
            }
            if ($format === 'file') {
                $file_url = 'https://example.invalid/test-file.txt';
                return self::make_cell($column_id, 'file', '', '', array(
                    'file_url' => $file_url,
                    'file_type' => 'text/plain',
                    'link' => $file_url,
                    'linkText' => '[TEST] Sample File',
                ));
            }
            if (in_array($field_type, array('tel', 'phone'), true)) {
                return self::make_cell($column_id, 'text', '[TEST] +1-555-0100', '[TEST] +1-555-0100');
            }
            if (!empty($field['options']) && isset($field['options'][0]) && is_array($field['options'][0])) {
                $first_option = Domain_Values::array_str($field['options'][0], 'label', 'Sample Selection');
                $val = '[TEST] ' . $first_option;
                return self::make_cell($column_id, 'text', $val, $val);
            }

            $sample_text = sprintf('[TEST] Sample %s', $label);
            return self::make_cell($column_id, 'text', $sample_text, $sample_text);
        }

        /**
         * @param string               $format
         * @param array<string, mixed> $cell
         * @return string
         */
        private static function build_cell_meta($format, array $cell)
        {
            if ($format === 'file') {
                $encoded = json_encode(array(
                    'file_url' => isset($cell['file_url']) ? $cell['file_url'] : '',
                    'type' => 'file',
                    'file_type' => isset($cell['file_type']) ? $cell['file_type'] : '',
                    'link' => isset($cell['link']) ? $cell['link'] : '',
                    'linkText' => isset($cell['linkText']) ? $cell['linkText'] : '',
                ), JSON_UNESCAPED_UNICODE);
                return $encoded === false ? '{}' : $encoded;
            }

            $encoded = json_encode(array(
                'linkText' => isset($cell['linkText']) ? $cell['linkText'] : '',
                'value' => isset($cell['value']) ? $cell['value'] : '',
            ), JSON_UNESCAPED_UNICODE);
            return $encoded === false ? '{}' : $encoded;
        }

        /**
         * @param string $page_url
         * @return string
         */
        private static function resolve_safe_page_url($page_url)
        {
            $candidate = is_scalar($page_url) ? trim((string) $page_url) : '';
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_URL)) {
                $scheme = strtolower((string) parse_url($candidate, PHP_URL_SCHEME));
                if ($scheme === 'http' || $scheme === 'https') {
                    return $candidate;
                }
            }
            return 'https://example.invalid/tablesome-test';
        }
    }
}
