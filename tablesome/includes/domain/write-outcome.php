<?php

namespace Tablesome\Includes\Domain;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('\Tablesome\Includes\Domain\Write_Outcome')) {
    /**
     * Explicit write-result value object separating persisted writes from no-ops, policy skips, and failures.
     *
     * @property-read string $status
     * @property-read int    $record_id
     * @property-read int    $rows_affected
     * @property-read string $error_message
     * @property-read string $reason
     */
    class Write_Outcome
    {
        use Immutable_Struct_Trait;

        const STATUS_INSERTED = 'inserted';
        const STATUS_UPDATED = 'updated';
        const STATUS_UNCHANGED = 'unchanged';
        const STATUS_SKIPPED_POLICY = 'skipped_policy';
        const STATUS_FAILED = 'failed';
        const STATUS_UNKNOWN = 'unknown';

        /** @var string */
        private $status;

        /** @var int */
        private $record_id;

        /** @var int */
        private $rows_affected;

        /** @var string */
        private $error_message;

        /** @var string */
        private $reason;

        /**
         * @param string $status
         * @param int    $record_id
         * @param int    $rows_affected
         * @param string $error_message
         * @param string $reason
         */
        public function __construct(
            $status,
            $record_id = 0,
            $rows_affected = 0,
            $error_message = '',
            $reason = ''
        ) {
            $normalized_status = is_scalar($status) ? (string) $status : '';
            if (!in_array($normalized_status, self::valid_statuses(), true)) {
                throw new \InvalidArgumentException(sprintf('Invalid Write_Outcome status: "%s".', $normalized_status));
            }

            $this->status = $normalized_status;
            $this->record_id = max(0, (int) $record_id);
            $this->rows_affected = max(0, (int) $rows_affected);
            $this->error_message = is_scalar($error_message) ? (string) $error_message : '';
            $this->reason = is_scalar($reason) ? (string) $reason : '';
        }

        /**
         * @return array<int, string>
         */
        public static function valid_statuses()
        {
            return array(
                self::STATUS_INSERTED,
                self::STATUS_UPDATED,
                self::STATUS_UNCHANGED,
                self::STATUS_SKIPPED_POLICY,
                self::STATUS_FAILED,
                self::STATUS_UNKNOWN,
            );
        }

        /**
         * @param int $record_id
         * @param int $rows_affected
         * @return self
         */
        public static function inserted($record_id, $rows_affected = 1)
        {
            return new self(self::STATUS_INSERTED, (int) $record_id, (int) $rows_affected);
        }

        /**
         * @param int    $record_id
         * @param int    $rows_affected
         * @param string $reason
         * @return self
         */
        public static function updated($record_id, $rows_affected = 1, $reason = '')
        {
            return new self(self::STATUS_UPDATED, (int) $record_id, (int) $rows_affected, '', (string) $reason);
        }

        /**
         * @param int    $record_id
         * @param string $reason
         * @return self
         */
        public static function unchanged($record_id = 0, $reason = '')
        {
            return new self(self::STATUS_UNCHANGED, (int) $record_id, 0, '', (string) $reason);
        }

        /**
         * @param string $reason
         * @param int    $record_id
         * @return self
         */
        public static function skipped_policy($reason = '', $record_id = 0)
        {
            return new self(self::STATUS_SKIPPED_POLICY, (int) $record_id, 0, '', (string) $reason);
        }

        /**
         * @param string $error_message
         * @param string $reason
         * @param int    $record_id
         * @return self
         */
        public static function failed($error_message = '', $reason = '', $record_id = 0)
        {
            return new self(self::STATUS_FAILED, (int) $record_id, 0, (string) $error_message, (string) $reason);
        }

        /**
         * @param string $reason
         * @param string $error_message
         * @param int    $record_id
         * @return self
         */
        public static function unknown($reason = '', $error_message = '', $record_id = 0)
        {
            return new self(self::STATUS_UNKNOWN, (int) $record_id, 0, (string) $error_message, (string) $reason);
        }

        /**
         * True ONLY when a row write actually persisted (inserted/updated with positive record_id).
         *
         * @return bool
         */
        public function is_persisted()
        {
            return in_array($this->status, array(self::STATUS_INSERTED, self::STATUS_UPDATED), true)
                && $this->record_id > 0;
        }

        /**
         * @return bool
         */
        public function is_failed()
        {
            return $this->status === self::STATUS_FAILED;
        }

        /**
         * @return bool
         */
        public function is_skipped()
        {
            return $this->status === self::STATUS_SKIPPED_POLICY;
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
        public function get_record_id()
        {
            return $this->record_id;
        }

        /**
         * @return int
         */
        public function get_rows_affected()
        {
            return $this->rows_affected;
        }

        /**
         * @return string
         */
        public function get_error_message()
        {
            return $this->error_message;
        }

        /**
         * @return string
         */
        public function get_reason()
        {
            return $this->reason;
        }

        /**
         * @return array<string, mixed>
         */
        public function to_array()
        {
            return array(
                'status' => $this->status,
                'record_id' => $this->record_id,
                'rows_affected' => $this->rows_affected,
                'error_message' => $this->error_message,
                'reason' => $this->reason,
                'is_persisted' => $this->is_persisted(),
            );
        }
    }
}
