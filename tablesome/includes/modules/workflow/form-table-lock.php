<?php

namespace Tablesome\Includes\Modules\Workflow;

use Tablesome\Includes\Domain\Form_Ref;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('\Tablesome\Includes\Modules\Workflow\Form_Table_Lock')) {
    /**
     * Atomic MySQL advisory lock scoped per site + (integration, form_id) for auto-table creation.
     */
    class Form_Table_Lock
    {
        /** @var \wpdb */
        private $wpdb;

        /** @var array<string, bool> */
        private static $held_locks = array();

        /**
         * @param \wpdb|null $wpdb
         */
        public function __construct($wpdb = null)
        {
            if ($wpdb === null) {
                global $wpdb;
                $this->wpdb = $wpdb;
            } else {
                $this->wpdb = $wpdb;
            }
        }

        /**
         * Build a site-scoped MySQL advisory lock name (always <= 64 characters).
         *
         * @param Form_Ref $form_ref
         * @return string
         */
        public function lock_name(Form_Ref $form_ref)
        {
            $database = isset($this->wpdb->dbname) && $this->wpdb->dbname
                ? (string) $this->wpdb->dbname
                : (defined('DB_NAME') ? (string) DB_NAME : '');
            $prefix = isset($this->wpdb->prefix) ? (string) $this->wpdb->prefix : '';

            return 'tablesome_form_tbl_' . md5($database . '|' . $prefix . '|' . $form_ref->key());
        }

        /**
         * Acquire the MySQL advisory lock for $form_ref.
         *
         * @param Form_Ref $form_ref
         * @param int      $timeout
         * @return bool
         */
        public function acquire(Form_Ref $form_ref, $timeout = 5)
        {
            $name = $this->lock_name($form_ref);
            if (isset(self::$held_locks[$name])) {
                return false;
            }

            $wait = max(0, (int) $timeout);
            $acquired = $this->wpdb->get_var(
                $this->wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, $wait)
            );

            if ((string) $acquired !== '1') {
                return false;
            }

            self::$held_locks[$name] = true;
            return true;
        }

        /**
         * Release the MySQL advisory lock for $form_ref if held by this instance/process.
         *
         * @param Form_Ref $form_ref
         * @return bool
         */
        public function release(Form_Ref $form_ref)
        {
            $name = $this->lock_name($form_ref);
            if (!isset(self::$held_locks[$name])) {
                return false;
            }

            try {
                $released = $this->wpdb->get_var(
                    $this->wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name)
                );
                return (string) $released === '1';
            } finally {
                unset(self::$held_locks[$name]);
            }
        }

        /**
         * @param Form_Ref $form_ref
         * @return bool
         */
        public function is_locked_in_process(Form_Ref $form_ref)
        {
            return isset(self::$held_locks[$this->lock_name($form_ref)]);
        }

        /**
         * Execute $callback under an atomic lock for $form_ref and release in finally.
         *
         * @param Form_Ref $form_ref
         * @param callable $callback
         * @param int      $timeout
         * @return array<string, mixed>
         */
        public function with_lock(Form_Ref $form_ref, callable $callback, $timeout = 5)
        {
            $name = $this->lock_name($form_ref);
            if (!$this->acquire($form_ref, $timeout)) {
                return array(
                    'acquired' => false,
                    'lock_name' => $name,
                    'result' => null,
                );
            }

            try {
                $result = $callback();
                return array(
                    'acquired' => true,
                    'lock_name' => $name,
                    'result' => $result,
                );
            } finally {
                $this->release($form_ref);
            }
        }
    }
}
