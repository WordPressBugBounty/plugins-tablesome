<?php

namespace Tablesome\Includes\Domain;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('\Tablesome\Includes\Domain\Trigger_Binding_Parser')) {
    /**
     * Pure parser for tablesome_table_triggers postmeta.
     * Distinguishes unlinked forms, disabled/non-add_row triggers, empty linked tables, and populated linked tables.
     */
    class Trigger_Binding_Parser
    {
        const ADD_ROW_ACTION_ID = 1;

        /**
         * Inspect a single table's tablesome_table_triggers metadata for a target form.
         *
         * @param mixed           $raw_meta
         * @param Form_Ref        $target
         * @param int             $table_id
         * @param int             $row_count
         * @param bool            $is_premium
         * @param array<int, int>|null $free_action_ids
         * @return Form_Binding_Snapshot
         */
        public static function inspect($raw_meta, Form_Ref $target, $table_id = 0, $row_count = 0, $is_premium = false, ?array $free_action_ids = null)
        {
            if ($target->form_id === '' || $target->integration === '') {
                return Form_Binding_Snapshot::unlinked();
            }

            $triggers = self::decode_triggers_meta($raw_meta);
            if (empty($triggers)) {
                return Form_Binding_Snapshot::unlinked();
            }

            $has_any_trigger = false;
            $has_active_add_row = false;
            $slot_index = 0;

            foreach ($triggers as $trigger) {
                // Count every stored slot before validating its value so Free-plan slot 0
                // consumption matches Workflows::get_workflows_with_trigger() even on null/corrupt entries.
                $current_slot = $slot_index;
                $slot_index++;

                if (!is_array($trigger)) {
                    continue;
                }

                $trigger_integration = Domain_Values::array_lower($trigger, 'integration');
                $trigger_form_id = Domain_Values::array_str($trigger, 'form_id');

                if ($trigger_integration !== $target->integration || $trigger_form_id !== $target->form_id) {
                    continue;
                }

                $has_any_trigger = true;

                // On Free plan, Workflows consumes its single trigger allowance on the first trigger entry.
                if (!$is_premium && $current_slot >= Field_Schema_Config::FREE_MAX_TRIGGERS_PER_TABLE) {
                    continue;
                }

                // Matches Workflows::can_access_trigger() for premium-only triggers.
                if (!$is_premium && in_array($target->integration, Field_Schema_Config::PREMIUM_TRIGGER_INTEGRATIONS, true)) {
                    continue;
                }

                // Matches Workflows::is_trigger_valid() and Trigger::conditions():
                // trigger_id must exist and match the integration's canonical trigger_id.
                if (!self::matches_expected_trigger_id($trigger, $target->integration)) {
                    continue;
                }

                // Matches Workflows::is_trigger_valid(): !isset($trigger_meta['status']) || $trigger_meta['status'] != 1.
                if (!self::is_active_trigger_status($trigger)) {
                    continue;
                }

                if (self::trigger_has_active_add_row($trigger, (bool) $is_premium, $free_action_ids)) {
                    $has_active_add_row = true;
                    break;
                }
            }

            return Form_Binding_Snapshot::from_flags($has_any_trigger, $has_active_add_row, $table_id, $row_count);
        }

        /**
         * Inspect multiple tables' postmeta rows and select the highest-priority binding snapshot.
         * Priority: linked_populated > linked_empty > trigger_without_save > unlinked.
         *
         * @param array<int, mixed>    $table_meta_rows
         * @param Form_Ref             $target
         * @param bool                 $is_premium
         * @param array<int, int>|null $free_action_ids
         * @return Form_Binding_Snapshot
         */
        public static function inspect_many(array $table_meta_rows, Form_Ref $target, $is_premium = false, ?array $free_action_ids = null)
        {
            $best = Form_Binding_Snapshot::unlinked();

            foreach ($table_meta_rows as $row) {
                if (is_object($row)) {
                    $row = get_object_vars($row);
                }
                if (!is_array($row)) {
                    continue;
                }

                $table_id = Domain_Values::non_neg_int(Domain_Values::first_str($row, array('table_id', 'ID', 'post_id'), '0'));
                $row_count = Domain_Values::array_non_neg_int($row, 'row_count');
                $raw_meta = null;
                foreach (array('meta_value', 'triggers', 'raw_meta') as $meta_key) {
                    if (array_key_exists($meta_key, $row)) {
                        $raw_meta = $row[$meta_key];
                        break;
                    }
                }

                $candidate = self::inspect($raw_meta, $target, $table_id, $row_count, (bool) $is_premium, $free_action_ids);
                if (self::is_better_snapshot($candidate, $best)) {
                    $best = $candidate;
                }
            }

            return $best;
        }

        /**
         * Safely decode postmeta into an array without PHP 8 TypeError or object deserialization.
         *
         * @param mixed $raw_meta
         * @return array<int|string, mixed>
         */
        private static function decode_triggers_meta($raw_meta)
        {
            if (is_array($raw_meta)) {
                return $raw_meta;
            }

            if (!is_string($raw_meta)) {
                return array();
            }

            $trimmed = trim($raw_meta);
            if ($trimmed === '' || strpos($trimmed, 'a:') !== 0) {
                return array();
            }

            // Guard against PHP object deserialization and malformed serialized payloads.
            $decoded = @unserialize($trimmed, array('allowed_classes' => false));
            return is_array($decoded) ? $decoded : array();
        }

        /**
         * @param array<string, mixed> $trigger
         * @param bool                 $is_premium
         * @param array<int, int>|null $free_action_ids
         * @return bool
         */
        private static function trigger_has_active_add_row(array $trigger, $is_premium = false, ?array $free_action_ids = null)
        {
            if (!isset($trigger['actions']) || !is_array($trigger['actions'])) {
                return false;
            }

            $resolved_free_ids = $free_action_ids !== null
                ? array_map('intval', $free_action_ids)
                : Field_Schema_Config::FREE_ACTION_IDS;
            $free_slots_used = 0;

            foreach ($trigger['actions'] as $action) {
                if (!is_array($action)) {
                    continue;
                }

                $action_id = isset($action['action_id']) && is_numeric($action['action_id'])
                    ? (int) $action['action_id']
                    : 0;

                // Matches Workflow_Instance::get_configured_free_action_positions():
                // first 3 configured free actions (regardless of status) consume the Free action quota.
                $in_free_window = true;
                if (!$is_premium && in_array($action_id, $resolved_free_ids, true)) {
                    if ($free_slots_used >= Field_Schema_Config::FREE_MAX_ACTIONS_PER_TRIGGER) {
                        $in_free_window = false;
                    }
                    $free_slots_used++;
                }

                if (!$in_free_window || $action_id !== self::ADD_ROW_ACTION_ID) {
                    continue;
                }

                if (isset($action['integration']) && is_scalar($action['integration'])) {
                    $action_integration = strtolower(trim((string) $action['integration']));
                    if ($action_integration !== '' && $action_integration !== 'tablesome') {
                        continue;
                    }
                }

                // Store_All_Forms_Entries and legacy configs omit action status when active;
                // explicit falsy status (0, false, '0', '') disables the action.
                if (!self::is_active_action_status($action)) {
                    continue;
                }

                return true;
            }

            return false;
        }

        /**
         * Matches Workflows::is_trigger_valid() and form Trigger::conditions() trigger_id checks.
         *
         * @param array<string, mixed> $trigger
         * @param string               $integration
         * @return bool
         */
        private static function matches_expected_trigger_id(array $trigger, $integration)
        {
            if (!isset($trigger['trigger_id'])) {
                return false;
            }

            $raw_id = $trigger['trigger_id'];
            if (is_int($raw_id)) {
                $parsed_id = $raw_id;
            } elseif (is_string($raw_id) && preg_match('/^\d+$/', trim($raw_id)) === 1) {
                $parsed_id = (int) trim($raw_id);
            } else {
                return false;
            }

            if ($parsed_id <= 0) {
                return false;
            }

            if (array_key_exists($integration, Field_Schema_Config::TRIGGER_IDS_BY_INTEGRATION)) {
                return $parsed_id === Field_Schema_Config::TRIGGER_IDS_BY_INTEGRATION[$integration];
            }

            return true;
        }

        /**
         * Matches Workflows::is_trigger_valid(): !isset($trigger_meta['status']) || $trigger_meta['status'] != 1.
         *
         * @param array<string, mixed> $trigger
         * @return bool
         */
        private static function is_active_trigger_status(array $trigger)
        {
            if (!isset($trigger['status'])) {
                return false;
            }

            $status = $trigger['status'];
            if (is_bool($status)) {
                return $status === true;
            }
            if (is_int($status)) {
                return $status === 1;
            }
            if (is_float($status)) {
                return $status == 1.0;
            }
            if (is_string($status)) {
                return trim($status) === '1';
            }

            return false;
        }

        /**
         * @param array<string, mixed> $action
         * @return bool
         */
        private static function is_active_action_status(array $action)
        {
            if (!array_key_exists('status', $action)) {
                return true;
            }
            return Domain_Values::to_bool($action['status'], array('1', 'true', 'active', 'enabled'), false);
        }

        /**
         * @param Form_Binding_Snapshot $candidate
         * @param Form_Binding_Snapshot $current
         * @return bool
         */
        private static function is_better_snapshot(Form_Binding_Snapshot $candidate, Form_Binding_Snapshot $current)
        {
            $rank = array(
                Form_Binding_Snapshot::STATUS_UNLINKED => 0,
                Form_Binding_Snapshot::STATUS_TRIGGER_WITHOUT_SAVE => 1,
                Form_Binding_Snapshot::STATUS_LINKED_EMPTY => 2,
                Form_Binding_Snapshot::STATUS_LINKED_POPULATED => 3,
            );

            $cand_rank = $rank[$candidate->status];
            $curr_rank = $rank[$current->status];

            if ($cand_rank !== $curr_rank) {
                return $cand_rank > $curr_rank;
            }

            if ($cand_rank === 3 && $candidate->row_count !== $current->row_count) {
                return $candidate->row_count > $current->row_count;
            }

            if ($candidate->table_id > 0 && ($current->table_id === 0 || $candidate->table_id < $current->table_id)) {
                return true;
            }

            return false;
        }
    }
}
