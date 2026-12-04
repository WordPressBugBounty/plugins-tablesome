<?php

namespace Tablesome\Workflow_Library\Actions;

if (!defined('ABSPATH')) {
    exit;
} // Exit if accessed directly

use Tablesome\Includes\Domain\Form_Binding_SM;
use Tablesome\Includes\Domain\Form_Binding_Snapshot;
use Tablesome\Includes\Domain\Form_Ref;
use Tablesome\Includes\Domain\Trigger_Binding_Parser;
use Tablesome\Includes\Modules\Workflow\Form_Table_Lock;
use Tablesome\Includes\Settings\Tablesome_Getter;

if (!class_exists('\Tablesome\Workflow_Library\Actions\Store_All_Forms_Entries')) {

    class Store_All_Forms_Entries
    {
        public $form_id = 0;

        public $integration = '';

        public $form_title = '';

        public $trigger_class;

        public $datatable;

        /** @var Form_Table_Lock */
        private $lock;

        /** @var Form_Binding_Snapshot|null */
        private $last_binding_snapshot = null;

        /** @var array<string, mixed>|null */
        private $last_transition = null;

        /**
         * @param Form_Table_Lock|null $lock
         */
        public function __construct(?Form_Table_Lock $lock = null)
        {
            $this->datatable = new \Tablesome\Includes\Modules\Datatable\Datatable();
            $this->lock = $lock !== null ? $lock : new Form_Table_Lock();
        }

        /**
         * @param Form_Table_Lock $lock
         * @return void
         */
        public function set_lock(Form_Table_Lock $lock)
        {
            $this->lock = $lock;
        }

        /**
         * @return Form_Table_Lock
         */
        public function get_lock()
        {
            return $this->lock;
        }

        /**
         * @return Form_Binding_Snapshot|null
         */
        public function get_last_binding_snapshot()
        {
            return $this->last_binding_snapshot;
        }

        /**
         * @return array<string, mixed>|null
         */
        public function get_last_transition()
        {
            return $this->last_transition;
        }

        public function init($trigger_class, $trigger_data = array())
        {
            $this->trigger_class = $trigger_class;

            $trigger_config = is_object($this->trigger_class) && method_exists($this->trigger_class, 'get_config')
                ? $this->trigger_class->get_config()
                : array();

            $raw_form_id = isset($this->trigger_class->trigger_source_id)
                ? $this->trigger_class->trigger_source_id
                : (isset($trigger_data['form_id']) ? $trigger_data['form_id'] : '');
            $raw_form_title = isset($this->trigger_class->trigger_source_data['form_title'])
                ? $this->trigger_class->trigger_source_data['form_title']
                : (isset($trigger_data['form_title']) ? $trigger_data['form_title'] : '');
            $raw_integration = isset($trigger_config['integration']) ? $trigger_config['integration'] : '';
            $trigger_type = isset($trigger_config['trigger_type']) ? $trigger_config['trigger_type'] : '';

            $form_ref = new Form_Ref(
                is_scalar($raw_integration) ? (string) $raw_integration : '',
                is_scalar($raw_form_id) ? $raw_form_id : '',
                is_scalar($raw_form_title) ? (string) $raw_form_title : ''
            );

            $this->form_id = $form_ref->form_id;
            $this->form_title = $form_ref->title;
            $this->integration = $form_ref->integration;
            $this->last_binding_snapshot = null;
            $this->last_transition = null;

            $enabled_all_forms_entries = Tablesome_Getter::get('enabled_all_forms_entries');
            $is_empty_form_id = ($form_ref->form_id === '' || $form_ref->form_id === '0');

            if (!$enabled_all_forms_entries || $is_empty_form_id || $trigger_type !== 'forms') {
                return;
            }

            $pre_snapshot = $this->get_form_binding_snapshot($form_ref);
            $this->last_binding_snapshot = $pre_snapshot;

            if ($pre_snapshot->is_linked()) {
                return;
            }

            $timeout = (int) apply_filters('tablesome/form_table_lock_timeout', 5, $form_ref);
            $lock_outcome = $this->lock->with_lock($form_ref, function () use ($form_ref) {
                $rechecked = $this->get_form_binding_snapshot($form_ref);
                $this->last_binding_snapshot = $rechecked;

                // Disabled or non-add_row triggers ('trigger_without_save') do not block automatic
                // table creation when Store All Forms Entries is enabled; active add_row bindings do.
                $sm_base_state = $rechecked->is_linked() ? $rechecked : Form_Binding_Snapshot::unlinked();
                $decision = Form_Binding_SM::transition(
                    $sm_base_state,
                    Form_Binding_SM::EVENT_CREATE_TABLE_LOCKED,
                    array('lock_acquired' => true)
                );
                $this->last_transition = $decision;

                if (empty($decision['should_create_table'])) {
                    return 0;
                }

                $table_id = (int) $this->create_table_with_default_form_triggers();
                $this->last_transition = Form_Binding_SM::transition(
                    $sm_base_state,
                    $table_id > 0 ? Form_Binding_SM::EVENT_TABLE_CREATED : Form_Binding_SM::EVENT_CREATE_TABLE_FAILED,
                    array('table_id' => $table_id)
                );
                $this->last_binding_snapshot = $this->last_transition['snapshot'];

                return $table_id;
            }, $timeout);

            if (empty($lock_outcome['acquired'])) {
                $sm_base_state = $pre_snapshot->is_linked() ? $pre_snapshot : Form_Binding_Snapshot::unlinked();
                $this->last_transition = Form_Binding_SM::transition(
                    $sm_base_state,
                    Form_Binding_SM::EVENT_CREATE_TABLE_LOCKED,
                    array('lock_acquired' => false)
                );
            }
        }

        /**
         * Inspect all Tablesome table trigger metadata rows for a given form.
         *
         * @param Form_Ref|null $form_ref
         * @return Form_Binding_Snapshot
         */
        public function get_form_binding_snapshot(?Form_Ref $form_ref = null)
        {
            if ($form_ref === null) {
                $form_ref = new Form_Ref(
                    is_scalar($this->integration) ? (string) $this->integration : '',
                    is_scalar($this->form_id) ? $this->form_id : '',
                    is_scalar($this->form_title) ? (string) $this->form_title : ''
                );
            }

            $table_triggers_post_metas = $this->get_table_trigger_metas();
            if (!is_array($table_triggers_post_metas) || empty($table_triggers_post_metas)) {
                return Form_Binding_Snapshot::unlinked();
            }

            return Trigger_Binding_Parser::inspect_many($table_triggers_post_metas, $form_ref, $this->is_premium_binding_enabled());
        }

        public function is_form_already_configured($post_meta)
        {
            $form_ref = new Form_Ref(
                is_scalar($this->integration) ? (string) $this->integration : '',
                is_scalar($this->form_id) ? $this->form_id : '',
                is_scalar($this->form_title) ? (string) $this->form_title : ''
            );
            if ($form_ref->integration === '' || $form_ref->form_id === '') {
                return false;
            }

            $table_id = 0;
            $raw_meta = $post_meta;
            if (is_object($post_meta)) {
                $table_id = isset($post_meta->ID) ? (int) $post_meta->ID : (isset($post_meta->post_id) ? (int) $post_meta->post_id : 0);
                $raw_meta = isset($post_meta->meta_value) ? $post_meta->meta_value : null;
            } elseif (is_array($post_meta) && array_key_exists('meta_value', $post_meta)) {
                $table_id = isset($post_meta['ID']) ? (int) $post_meta['ID'] : (isset($post_meta['post_id']) ? (int) $post_meta['post_id'] : 0);
                $raw_meta = $post_meta['meta_value'];
            }

            $snapshot = Trigger_Binding_Parser::inspect($raw_meta, $form_ref, $table_id, 0, $this->is_premium_binding_enabled());
            return $snapshot->has_active_add_row;
        }

        /**
         * @return bool
         */
        private function is_premium_binding_enabled()
        {
            return (bool) apply_filters(
                'tablesome/form_binding_is_premium',
                function_exists('can_use_tablesome_premium') ? can_use_tablesome_premium() : false
            );
        }

        public function get_table_trigger_metas()
        {
            global $wpdb;
            $table_triggers_post_metas = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT p.ID,pm.meta_value
                        FROM $wpdb->postmeta pm
                            LEFT JOIN $wpdb->posts p
                                ON p.ID = pm.post_id
                        WHERE p.post_type = %s
                        AND (p.post_status = %s OR p.post_status = %s)
                        AND pm.meta_key = %s",
                    TABLESOME_CPT,
                    'publish',
                    'private',
                    'tablesome_table_triggers'
                )
            );

            return is_array($table_triggers_post_metas) ? $table_triggers_post_metas : array();
        }

        public function create_table()
        {
            $post_data = array(
                'post_title' => $this->form_title,
                'post_type' => TABLESOME_CPT,
                'post_content' => '',
                'post_status' => 'draft',
            );

            return $this->datatable->post->save(0, $post_data);
        }

        public function get_default_form_triggers($table_id)
        {
            $default_smart_fields_data = get_default_tablesome_smart_fields();
            $form_id = ($this->integration !== 'elementor' && ctype_digit((string) $this->form_id))
                ? (int) $this->form_id
                : (string) $this->form_id;
            $trigger_id = isset($this->trigger_class->get_config()['trigger_id']) ? $this->trigger_class->get_config()['trigger_id'] : 0;

            $triggers = array(
                array(
                    'integration' => $this->integration,
                    'status' => 1,
                    'trigger_id' => $trigger_id,
                    'form_id' => $form_id,
                    'actions' => array(
                        array(
                            'integration' => 'tablesome',
                            'match_columns' => $default_smart_fields_data,
                            'autodetect_enabled' => 1,
                            'action_id' => 1,
                        ),
                    ),
                ),
            );
            return $triggers;
        }

        public function create_table_with_default_form_triggers()
        {
            $table_id = $this->create_table();
            if (empty($table_id) || is_wp_error($table_id)) {
                return 0;
            }
            $table_id = (int) $table_id;
            $ready = false;
            try {
                $table_meta = set_tablesome_data($table_id, array(
                    'columns' => array(),
                    'meta' => array(
                        'last_column_id' => 0,
                    ),
                ));
                if (!is_array($table_meta) || !$table_meta || get_tablesome_data($table_id) !== wp_unslash($table_meta)) {
                    return 0;
                }

                $tablesome_db = new \Tablesome\Includes\Modules\TablesomeDB\TablesomeDB();
                if (!$tablesome_db->create_table_instance($table_id, $table_meta)->ok) {
                    return 0;
                }

                $form_triggers = $this->get_default_form_triggers($table_id);
                if (set_tablesome_table_triggers($table_id, $form_triggers) !== wp_unslash($form_triggers)) {
                    return 0;
                }

                // Publish only after the records schema and binding are ready for submissions.
                $published = wp_update_post(array('ID' => $table_id, 'post_status' => 'publish'), true);
                $ready = $published === $table_id && get_post_status($table_id) === 'publish';
                return $ready ? $table_id : 0;
            } finally {
                if (!$ready) {
                    wp_delete_post($table_id, true);
                }
            }
        }
    }
}
