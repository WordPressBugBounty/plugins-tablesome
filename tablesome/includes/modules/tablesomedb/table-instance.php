<?php

namespace Tablesome\Includes\Modules\TablesomeDB;

if (!defined('ABSPATH')) {
    exit;
} // Exit if accessed directly

if (!class_exists('\Tablesome\Includes\Modules\TablesomeDB\TableInstance')) {
    /**
     * A handle to the records table of one Tablesome table.
     * It holds no connection or state; storage operations live in Myque.
     */
    class TableInstance
    {
        /** @var string Table name without the table prefix ('' for an invalid table id). */
        public $name = '';

        /** @var integer */
        public $table_id = 0;

        /**
         * True when the records table was ensured successfully.
         * False for an invalid table id or when CREATE/ALTER failed.
         *
         * @var bool
         */
        public $ok = true;

        public function __construct($table_id, $name, $ok = true)
        {
            $this->table_id = (int) $table_id;
            $this->name = (string) $name;
            $this->ok = (bool) $ok;
        }

        /** @return integer Number of records; 0 when the table is missing or the count fails. */
        public function count()
        {
            if (empty($this->name)) {
                return 0;
            }
            $myque = new \Tablesome\Includes\Modules\Myque\Myque();
            return (int) $myque->get_row_count($this->table_id);
        }
    }
}
