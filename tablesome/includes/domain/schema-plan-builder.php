<?php

namespace Tablesome\Includes\Domain;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('\Tablesome\Includes\Domain\Schema_Plan_Builder')) {
    /**
     * Pure, stateless schema planner for auto-creating/extending Tablesome columns.
     * Prevents cross-table last_column_id bleed, blocks undeclared POST keys, and enforces <= 60 column cap.
     */
    class Schema_Plan_Builder
    {
        const DEFAULT_MAX_COLUMNS = Field_Schema_Config::DEFAULT_MAX_COLUMNS;
        const FORMAT_GROUPS = Field_Schema_Config::FORMAT_GROUPS;

        /**
         * Compute an immutable column-allocation plan without mutating any instance state.
         *
         * @param array<int, array<string, mixed>>      $existing_columns
         * @param int                                   $last_column_id
         * @param array<int|string, mixed>|null         $declared_fields   Null = legacy unscoped mode; array = strict whitelist.
         * @param array<int|string, mixed>              $submitted_fields
         * @param array<int|string, mixed>              $smart_fields
         * @param int                                   $max_columns
         * @return array<string, mixed>
         */
        public static function plan(
            array $existing_columns,
            $last_column_id,
            $declared_fields,
            array $submitted_fields,
            array $smart_fields = array(),
            $max_columns = self::DEFAULT_MAX_COLUMNS
        ) {
            $cap = max(0, (int) $max_columns);
            $columns = array();
            $existing_ids = array();
            $existing_by_field = array();
            $max_seen_id = max(0, (int) $last_column_id);

            foreach ($existing_columns as $col) {
                if (!is_array($col)) {
                    continue;
                }
                $columns[] = $col;
                $col_id = isset($col['id']) && is_numeric($col['id']) ? (int) $col['id'] : 0;
                if ($col_id > 0) {
                    $existing_ids[$col_id] = true;
                    if ($col_id > $max_seen_id) {
                        $max_seen_id = $col_id;
                    }
                    if (isset($col['field_name']) && is_scalar($col['field_name'])) {
                        $fname = trim((string) $col['field_name']);
                        if ($fname !== '') {
                            $existing_by_field[$fname] = $col_id;
                        }
                    }
                }
            }

            $declared_map = is_array($declared_fields) ? self::normalize_field_descriptors($declared_fields) : null;
            $submitted_map = self::normalize_field_descriptors($submitted_fields);
            $smart_map = self::normalize_smart_fields($smart_fields);

            $current_last_id = $max_seen_id;
            $new_columns = array();
            $skipped_undeclared = array();
            $skipped_cap = array();
            $field_column_map = $existing_by_field;

            foreach ($submitted_map as $field_key => $field_info) {
                $field_name = (string) $field_key;
                if (isset($field_info['detection_mode']) && $field_info['detection_mode'] === 'disabled') {
                    continue;
                }
                $is_smart = isset($smart_map[$field_name]);

                // Preserve pre-existing valid column mappings before filtering undeclared fields for new-column allocation.
                $explicit_col_id = isset($field_info['column_id']) ? (int) $field_info['column_id'] : 0;
                if ($explicit_col_id > 0 && isset($existing_ids[$explicit_col_id])) {
                    $field_column_map[$field_name] = $explicit_col_id;
                    continue;
                }
                if (isset($existing_by_field[$field_name])) {
                    $field_column_map[$field_name] = $existing_by_field[$field_name];
                    continue;
                }

                if ($declared_map !== null && !isset($declared_map[$field_name]) && !$is_smart) {
                    $skipped_undeclared[] = $field_name;
                    continue;
                }

                if (count($columns) >= $cap) {
                    $skipped_cap[] = $field_name;
                    continue;
                }

                $declared_info = ($declared_map !== null && isset($declared_map[$field_name])) ? $declared_map[$field_name] : array();
                $smart_info = $is_smart ? $smart_map[$field_name] : array();

                $label = self::resolve_label($field_name, $field_info, $declared_info, $smart_info);
                $format = self::resolve_format($field_info, $declared_info, $smart_info);

                $current_last_id++;
                $new_col = array(
                    'id' => $current_last_id,
                    'name' => $label,
                    'format' => $format,
                );
                $columns[] = $new_col;
                $new_columns[] = $new_col;
                $existing_ids[$current_last_id] = true;
                $field_column_map[$field_name] = $current_last_id;
            }

            foreach ($smart_map as $smart_key => $smart_info) {
                $smart_name = (string) $smart_key;
                if (isset($field_column_map[$smart_name])) {
                    continue;
                }
                $explicit_col_id = isset($smart_info['column_id']) ? (int) $smart_info['column_id'] : 0;
                if ($explicit_col_id > 0 && isset($existing_ids[$explicit_col_id])) {
                    $field_column_map[$smart_name] = $explicit_col_id;
                    continue;
                }

                if (count($columns) >= $cap) {
                    $skipped_cap[] = $smart_name;
                    continue;
                }

                $current_last_id++;
                $new_col = array(
                    'id' => $current_last_id,
                    'name' => $smart_info['label'],
                    'format' => $smart_info['format'],
                );
                $columns[] = $new_col;
                $new_columns[] = $new_col;
                $existing_ids[$current_last_id] = true;
                $field_column_map[$smart_name] = $current_last_id;
            }

            return array(
                'columns' => $columns,
                'new_columns' => $new_columns,
                'last_column_id' => $current_last_id,
                'skipped_undeclared' => $skipped_undeclared,
                'skipped_cap' => $skipped_cap,
                'field_column_map' => $field_column_map,
                'needs_update' => !empty($new_columns),
            );
        }

        /**
         * Map a form-builder field type to a Tablesome column format.
         *
         * @param string $field_type
         * @param string $ts_data_type
         * @return string
         */
        public static function cell_format_for_field_type($field_type, $ts_data_type = '')
        {
            return Field_Schema_Config::cell_format_for_field_type($field_type, $ts_data_type);
        }

        /**
         * @param array<int|string, mixed> $fields
         * @return array<string, array<string, mixed>>
         */
        private static function normalize_field_descriptors(array $fields)
        {
            $normalized = array();

            foreach ($fields as $key => $item) {
                if (is_scalar($item)) {
                    $field_id = Domain_Values::str($item);
                    if ($field_id !== '') {
                        $normalized[$field_id] = array('id' => $field_id, 'label' => $field_id);
                    }
                    continue;
                }

                if (!is_array($item)) {
                    continue;
                }

                $field_id = Field_Schema_Config::extract_field_id($key, $item, array('id', 'field_name'));
                if ($field_id !== '') {
                    $normalized[$field_id] = $item;
                }
            }

            return $normalized;
        }

        /**
         * @param array<int|string, mixed> $smart_fields
         * @return array<string, array<string, mixed>>
         */
        private static function normalize_smart_fields(array $smart_fields)
        {
            $normalized = array();

            foreach ($smart_fields as $key => $item) {
                if (is_scalar($item)) {
                    $name = Domain_Values::str($item);
                    if ($name !== '') {
                        $normalized[$name] = self::default_smart_field_info($name, array());
                    }
                    continue;
                }

                if (!is_array($item) || (isset($item['detection_mode']) && $item['detection_mode'] === 'disabled')) {
                    continue;
                }

                $name = Field_Schema_Config::extract_field_id($key, $item, array('field_name', 'id'));
                if ($name !== '') {
                    $normalized[$name] = self::default_smart_field_info($name, $item);
                }
            }

            return $normalized;
        }

        /**
         * @param string               $name
         * @param array<string, mixed> $item
         * @return array<string, mixed>
         */
        private static function default_smart_field_info($name, array $item)
        {
            $default = Field_Schema_Config::smart_field_default($name);
            $label = Domain_Values::first_str($item, array('column_label', 'field_label', 'label', 'name'), $default['label']);
            $format = strtolower(Domain_Values::first_str($item, array('column_format', 'format', 'type'), $default['format']));

            return array(
                'label' => $label,
                'format' => $format,
                'column_id' => Domain_Values::array_non_neg_int($item, 'column_id'),
            );
        }

        /**
         * @param string               $field_name
         * @param array<string, mixed> $field_info
         * @param array<string, mixed> $declared_info
         * @param array<string, mixed> $smart_info
         * @return string
         */
        private static function resolve_label($field_name, array $field_info, array $declared_info, array $smart_info)
        {
            foreach (array($field_info, $declared_info, $smart_info) as $source) {
                foreach (array('label', 'column_label', 'field_label', 'name') as $key) {
                    if (isset($source[$key]) && is_scalar($source[$key]) && trim((string) $source[$key]) !== '') {
                        return trim((string) $source[$key]);
                    }
                }
            }
            return $field_name;
        }

        /**
         * @param array<string, mixed> $field_info
         * @param array<string, mixed> $declared_info
         * @param array<string, mixed> $smart_info
         * @return string
         */
        private static function resolve_format(array $field_info, array $declared_info, array $smart_info)
        {
            if (isset($smart_info['format']) && is_string($smart_info['format']) && $smart_info['format'] !== '') {
                return $smart_info['format'];
            }

            $ts_data_type = isset($field_info['ts_data_type']) && is_scalar($field_info['ts_data_type'])
                ? (string) $field_info['ts_data_type']
                : '';

            foreach (array($field_info, $declared_info) as $source) {
                if (isset($source['format']) && is_scalar($source['format']) && trim((string) $source['format']) !== '') {
                    return self::cell_format_for_field_type((string) $source['format'], $ts_data_type);
                }
                foreach (array('type', 'field_type') as $type_key) {
                    if (isset($source[$type_key]) && is_scalar($source[$type_key]) && trim((string) $source[$type_key]) !== '') {
                        return self::cell_format_for_field_type((string) $source[$type_key], $ts_data_type);
                    }
                }
            }

            return 'text';
        }
    }
}
