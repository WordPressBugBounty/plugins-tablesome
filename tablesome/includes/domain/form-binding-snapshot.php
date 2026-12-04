<?php

namespace Tablesome\Includes\Domain;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('\Tablesome\Includes\Domain\Form_Binding_Snapshot')) {
    /**
     * Immutable snapshot of how a Form_Ref is currently bound to Tablesome tables/triggers.
     *
     * @property-read string $status
     * @property-read int    $table_id
     * @property-read int    $row_count
     * @property-read bool   $has_active_add_row
     * @property-read bool   $has_any_trigger
     */
    class Form_Binding_Snapshot
    {
        use Immutable_Struct_Trait;

        const STATUS_UNLINKED = 'unlinked';
        const STATUS_TRIGGER_WITHOUT_SAVE = 'trigger_without_save';
        const STATUS_LINKED_EMPTY = 'linked_empty';
        const STATUS_LINKED_POPULATED = 'linked_populated';

        /** @var string */
        private $status;

        /** @var int */
        private $table_id;

        /** @var int */
        private $row_count;

        /** @var bool */
        private $has_active_add_row;

        /** @var bool */
        private $has_any_trigger;

        /**
         * @param string $status
         * @param int    $table_id
         * @param int    $row_count
         * @param bool   $has_active_add_row
         * @param bool   $has_any_trigger
         */
        public function __construct(
            $status = self::STATUS_UNLINKED,
            $table_id = 0,
            $row_count = 0,
            $has_active_add_row = false,
            $has_any_trigger = false
        ) {
            $normalized_status = is_scalar($status) ? (string) $status : '';
            if (!in_array($normalized_status, self::valid_statuses(), true)) {
                throw new \InvalidArgumentException(sprintf('Invalid Form_Binding_Snapshot status: "%s".', $normalized_status));
            }

            $this->status = $normalized_status;
            $this->table_id = max(0, (int) $table_id);
            $this->row_count = max(0, (int) $row_count);
            $this->has_active_add_row = (bool) $has_active_add_row;
            $this->has_any_trigger = (bool) $has_any_trigger;
        }

        /**
         * @return array<int, string>
         */
        public static function valid_statuses()
        {
            return array(
                self::STATUS_UNLINKED,
                self::STATUS_TRIGGER_WITHOUT_SAVE,
                self::STATUS_LINKED_EMPTY,
                self::STATUS_LINKED_POPULATED,
            );
        }

        /**
         * @return self
         */
        public static function unlinked()
        {
            return new self(self::STATUS_UNLINKED, 0, 0, false, false);
        }

        /**
         * @param int $table_id
         * @param int $row_count
         * @return self
         */
        public static function trigger_without_save($table_id = 0, $row_count = 0)
        {
            return new self(self::STATUS_TRIGGER_WITHOUT_SAVE, $table_id, $row_count, false, true);
        }

        /**
         * @param int $table_id
         * @param int $row_count
         * @return self
         */
        public static function linked_empty($table_id = 0, $row_count = 0)
        {
            return new self(self::STATUS_LINKED_EMPTY, $table_id, $row_count, true, true);
        }

        /**
         * @param int $table_id
         * @param int $row_count
         * @return self
         */
        public static function linked_populated($table_id = 0, $row_count = 1)
        {
            return new self(self::STATUS_LINKED_POPULATED, $table_id, max(1, (int) $row_count), true, true);
        }

        /**
         * Build the canonical snapshot from binding presence flags and table metadata.
         *
         * @param bool $has_any_trigger
         * @param bool $has_active_add_row
         * @param int  $table_id
         * @param int  $row_count
         * @return self
         */
        public static function from_flags($has_any_trigger, $has_active_add_row, $table_id = 0, $row_count = 0)
        {
            $normalized_table_id = max(0, (int) $table_id);
            $normalized_row_count = max(0, (int) $row_count);

            if (!$has_any_trigger && !$has_active_add_row) {
                return self::unlinked();
            }
            if (!$has_active_add_row) {
                return self::trigger_without_save($normalized_table_id, $normalized_row_count);
            }
            return $normalized_row_count > 0
                ? self::linked_populated($normalized_table_id, $normalized_row_count)
                : self::linked_empty($normalized_table_id, 0);
        }

        /**
         * @return string
         */
        public function get_status()
        {
            return $this->status;
        }

        /**
         * @return int
         */
        public function get_table_id()
        {
            return $this->table_id;
        }

        /**
         * @return int
         */
        public function get_row_count()
        {
            return $this->row_count;
        }

        /**
         * @return bool
         */
        public function has_active_add_row()
        {
            return $this->has_active_add_row;
        }

        /**
         * @return bool
         */
        public function has_any_trigger()
        {
            return $this->has_any_trigger;
        }

        /**
         * @return bool
         */
        public function is_linked()
        {
            return $this->status === self::STATUS_LINKED_EMPTY || $this->status === self::STATUS_LINKED_POPULATED;
        }

        /**
         * @return bool
         */
        public function is_populated()
        {
            return $this->status === self::STATUS_LINKED_POPULATED;
        }

        /**
         * @return bool
         */
        public function needs_setup()
        {
            return !$this->is_linked();
        }

        /**
         * @return array<string, mixed>
         */
        public function to_array()
        {
            return array(
                'status' => $this->status,
                'table_id' => $this->table_id,
                'row_count' => $this->row_count,
                'has_active_add_row' => $this->has_active_add_row,
                'has_any_trigger' => $this->has_any_trigger,
            );
        }
    }
}
