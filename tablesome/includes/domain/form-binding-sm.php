<?php

namespace Tablesome\Includes\Domain;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('\Tablesome\Includes\Domain\Form_Binding_SM')) {
    /**
     * Pure FORM-02 state machine governing form-to-table lifecycle transitions.
     * States: unlinked | trigger_without_save | linked_empty | linked_populated.
     */
    class Form_Binding_SM
    {
        const STATE_UNLINKED = Form_Binding_Snapshot::STATUS_UNLINKED;
        const STATE_TRIGGER_WITHOUT_SAVE = Form_Binding_Snapshot::STATUS_TRIGGER_WITHOUT_SAVE;
        const STATE_LINKED_EMPTY = Form_Binding_Snapshot::STATUS_LINKED_EMPTY;
        const STATE_LINKED_POPULATED = Form_Binding_Snapshot::STATUS_LINKED_POPULATED;

        const EVENT_CREATE_TABLE_LOCKED = 'create_table_locked';
        const EVENT_LOCK_CONTENTION_RECHECK = 'lock_contention_recheck';
        const EVENT_TABLE_CREATED = 'table_created';
        const EVENT_CREATE_TABLE_FAILED = 'create_table_failed';
        const EVENT_INSERT_PERSISTED = 'insert_persisted';
        const EVENT_INSERT_FAILED = 'insert_failed';
        const EVENT_TEST_ENTRY_REMOVED = 'test_entry_removed';
        const EVENT_TRIGGER_DISABLED = 'trigger_disabled';
        const EVENT_ADD_ROW_REMOVED = 'add_row_removed';
        const EVENT_ADD_ROW_ENABLED = 'add_row_enabled';
        const EVENT_TRIGGER_DELETED = 'trigger_deleted';

        /**
         * Pure FORM-02 transition function.
         *
         * @param string|Form_Binding_Snapshot $current_state
         * @param string                       $event
         * @param array<string, mixed>         $context
         * @return array<string, mixed>
         */
        public static function transition($current_state, $event, array $context = array())
        {
            $base_snapshot = $current_state instanceof Form_Binding_Snapshot
                ? $current_state
                : new Form_Binding_Snapshot(
                    (string) $current_state,
                    isset($context['table_id']) ? (int) $context['table_id'] : 0,
                    isset($context['row_count']) ? (int) $context['row_count'] : 0,
                    in_array((string) $current_state, array(self::STATE_LINKED_EMPTY, self::STATE_LINKED_POPULATED), true),
                    (string) $current_state !== self::STATE_UNLINKED
                );

            $from = $base_snapshot->status;
            $event_name = is_scalar($event) ? strtolower(trim((string) $event)) : '';
            $table_id = isset($context['table_id']) ? max(0, (int) $context['table_id']) : $base_snapshot->table_id;
            $row_count = isset($context['row_count']) ? max(0, (int) $context['row_count']) : $base_snapshot->row_count;

            $to = $from;
            $should_create_table = false;
            $should_record_verified = false;
            $reason = 'no_transition';

            switch ($event_name) {
                case self::EVENT_CREATE_TABLE_LOCKED:
                    if ($from === self::STATE_UNLINKED) {
                        $lock_acquired = array_key_exists('lock_acquired', $context) ? (bool) $context['lock_acquired'] : true;
                        if ($lock_acquired) {
                            $to = self::STATE_LINKED_EMPTY;
                            $row_count = 0;
                            $should_create_table = true;
                            $reason = 'lock_acquired_create_table';
                        } else {
                            $reason = 'lock_unavailable';
                        }
                    } else {
                        $reason = 'existing_binding_blocks_duplicate_table';
                    }
                    break;

                case self::EVENT_LOCK_CONTENTION_RECHECK:
                    $rechecked = self::snapshot_from_context($context);
                    if ($rechecked !== null) {
                        $to = $rechecked->status;
                        $table_id = $rechecked->table_id;
                        $row_count = $rechecked->row_count;
                        $reason = $to === self::STATE_UNLINKED ? 'still_unlinked_after_recheck' : 'adopted_concurrent_binding';
                    }
                    break;

                case self::EVENT_TABLE_CREATED:
                    if ($from === self::STATE_UNLINKED && $table_id > 0) {
                        $to = self::STATE_LINKED_EMPTY;
                        $row_count = 0;
                        $reason = 'table_created';
                    } else {
                        $reason = $table_id <= 0 ? 'invalid_table_id' : 'already_bound';
                    }
                    break;

                case self::EVENT_CREATE_TABLE_FAILED:
                    if ($from === self::STATE_UNLINKED || $from === self::STATE_LINKED_EMPTY) {
                        $to = self::STATE_UNLINKED;
                        $table_id = 0;
                        $row_count = 0;
                        $reason = 'create_table_failed';
                    }
                    break;

                case self::EVENT_INSERT_PERSISTED:
                    if (!self::is_write_persisted($context)) {
                        $reason = 'unpersisted_write_blocked';
                        break;
                    }
                    if ($from === self::STATE_LINKED_EMPTY || $from === self::STATE_LINKED_POPULATED) {
                        $to = self::STATE_LINKED_POPULATED;
                        $row_count = max(1, $row_count > 0 ? $row_count : 1);
                        $should_record_verified = true;
                        $reason = 'row_persisted';
                    } elseif (($from === self::STATE_UNLINKED || $from === self::STATE_TRIGGER_WITHOUT_SAVE) && $table_id > 0 && !empty($context['has_active_add_row'])) {
                        $to = self::STATE_LINKED_POPULATED;
                        $row_count = max(1, $row_count);
                        $should_record_verified = true;
                        $reason = 'row_persisted_with_active_binding';
                    } else {
                        $reason = 'no_active_add_row_binding';
                    }
                    break;

                case self::EVENT_INSERT_FAILED:
                    $reason = 'insert_failed_state_preserved';
                    break;

                case self::EVENT_TEST_ENTRY_REMOVED:
                    $remaining = isset($context['remaining_row_count'])
                        ? max(0, (int) $context['remaining_row_count'])
                        : max(0, $row_count - 1);
                    if ($from === self::STATE_LINKED_POPULATED) {
                        $row_count = $remaining;
                        $to = $remaining > 0 ? self::STATE_LINKED_POPULATED : self::STATE_LINKED_EMPTY;
                        $reason = $remaining > 0 ? 'test_entry_removed_rows_remain' : 'test_entry_removed_now_empty';
                    } else {
                        // Idempotent when the test entry was already deleted manually.
                        $reason = 'idempotent_already_removed';
                    }
                    break;

                case self::EVENT_TRIGGER_DISABLED:
                case self::EVENT_ADD_ROW_REMOVED:
                    if ($from === self::STATE_LINKED_EMPTY || $from === self::STATE_LINKED_POPULATED) {
                        $to = self::STATE_TRIGGER_WITHOUT_SAVE;
                        $reason = $event_name;
                    }
                    break;

                case self::EVENT_ADD_ROW_ENABLED:
                    if ($from === self::STATE_TRIGGER_WITHOUT_SAVE && $table_id > 0) {
                        $to = $row_count > 0 ? self::STATE_LINKED_POPULATED : self::STATE_LINKED_EMPTY;
                        $reason = 'add_row_enabled';
                    }
                    break;

                case self::EVENT_TRIGGER_DELETED:
                    $to = self::STATE_UNLINKED;
                    $table_id = 0;
                    $row_count = 0;
                    $reason = 'trigger_deleted';
                    break;
            }

            $snapshot = self::build_snapshot($to, $table_id, $row_count);

            return array(
                'from_state' => $from,
                'to_state' => $to,
                'state' => $to,
                'changed' => $to !== $from,
                'should_create_table' => $should_create_table,
                'should_record_verified' => $should_record_verified,
                'table_id' => $snapshot->table_id,
                'row_count' => $snapshot->row_count,
                'reason' => $reason,
                'snapshot' => $snapshot,
            );
        }

        /**
         * @param array<string, mixed> $context
         * @return Form_Binding_Snapshot|null
         */
        private static function snapshot_from_context(array $context)
        {
            if (isset($context['snapshot']) && $context['snapshot'] instanceof Form_Binding_Snapshot) {
                return $context['snapshot'];
            }
            if (!array_key_exists('has_active_add_row', $context) && !array_key_exists('has_any_trigger', $context)) {
                return null;
            }
            $has_active = !empty($context['has_active_add_row']);
            $has_any = $has_active || !empty($context['has_any_trigger']);
            $table_id = Domain_Values::array_non_neg_int($context, 'table_id');
            $row_count = Domain_Values::array_non_neg_int($context, 'row_count');

            return Form_Binding_Snapshot::from_flags($has_any, $has_active, $table_id, $row_count);
        }

        /**
         * @param array<string, mixed> $context
         * @return bool
         */
        private static function is_write_persisted(array $context)
        {
            if (isset($context['write_outcome']) && $context['write_outcome'] instanceof Write_Outcome) {
                return $context['write_outcome']->is_persisted();
            }
            if (array_key_exists('record_id', $context)) {
                return is_numeric($context['record_id']) && (int) $context['record_id'] > 0;
            }
            return false;
        }

        /**
         * @param string $status
         * @param int    $table_id
         * @param int    $row_count
         * @return Form_Binding_Snapshot
         */
        private static function build_snapshot($status, $table_id, $row_count)
        {
            if ($status === self::STATE_UNLINKED) {
                return Form_Binding_Snapshot::unlinked();
            }
            if ($status === self::STATE_TRIGGER_WITHOUT_SAVE) {
                return Form_Binding_Snapshot::trigger_without_save($table_id, $row_count);
            }
            if ($status === self::STATE_LINKED_POPULATED) {
                return Form_Binding_Snapshot::linked_populated($table_id, $row_count);
            }
            return Form_Binding_Snapshot::linked_empty($table_id, $row_count);
        }
    }
}
