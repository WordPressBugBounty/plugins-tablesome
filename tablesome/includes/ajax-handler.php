<?php

namespace Tablesome\Includes;

if (!class_exists('\Tablesome\Includes\Ajax_Handler')) {
    class Ajax_Handler
    {

        public $datatable;

        public function __construct()
        {
            $this->datatable = new \Tablesome\Includes\Modules\Datatable\Datatable();

            add_action('wp_ajax_store_tablesome_data', array($this, 'save_table'));

            // data import - ajax handler
            // add_action('wp_ajax_importing_data', array($this, 'import_table'));
            // add_action('wp_ajax_nopriv_importing_data', array($this, 'import_table'));

            /*** Get the table Props  */
            add_action('wp_ajax_get_tables_data', array($this, 'load_tables'));

            /*** Get the table Props  */
            add_action('wp_ajax_get_table_columns', array($this, 'get_table_columns_by_table_id'));

            add_action('wp_ajax_update_feature_notice_dismissal_data_via_ajax', array(new \Tablesome\Includes\Modules\Feature_Notice(), 'update_feature_notice_dismissal_data_via_ajax'));

            add_action("wp_ajax_get_redirection_data", array($this, 'get_redirection_data'));
            add_action("wp_ajax_nopriv_get_redirection_data", array($this, 'get_redirection_data'));

        }

        private function verify_nonce()
        {
            // Check both _wpnonce and nonce fields for backwards compatibility
            if (check_ajax_referer('tablesome_nonce', '_wpnonce', false)) {
                return true;
            }
            if (check_ajax_referer('tablesome_nonce', 'nonce', false)) {
                return true;
            }
            return false;
        }

        public function save_table()
        {
            if (!$this->verify_nonce()) {
                wp_send_json_error(array(
                    'message' => 'Security check failed. Please refresh the page and try again.',
                    'code' => 'invalid_nonce'
                ), 403);
                wp_die();
            }

            if (!current_user_can('manage_options')) {
                wp_send_json_error(array(
                    'message' => 'Unauthorized access. You do not have permission to perform this action.',
                    'code' => 'unauthorized'
                ), 403);
                wp_die();
            }

            /** Get table table-data from ajax request. And decode the table-data.*/
            $data = isset($_REQUEST['table_data']) ? json_decode(stripslashes($_REQUEST['table_data']), true) : [];

            $getter = new \Tablesome\Includes\Ajax\Getter();
            $props = $getter->get_tablesome_storing_data_props_from_ajax($data);
            $valid_links = (new \Tablesome\Includes\Modules\Myque\Helper())->validate_record_links($props['columns'], [
                $props['records_updated'], $props['records_inserted'],
            ], false);
            if (is_wp_error($valid_links)) {
                wp_send_json_error(['message' => $valid_links->get_error_message(), 'code' => $valid_links->get_error_code()], 400);
                return;
            }
            $post_title = isset($props['post_title']) && !empty($props['post_title']) ? $props['post_title'] : '';
            $post_data = array(
                'post_title' => $post_title,
                'post_type' => TABLESOME_CPT,
                'post_content' => '',
                'post_status' => 'publish',
            );

            $post_id = $this->datatable->post->save($props['post_id'], $post_data);
            if (empty($post_id)) {
                wp_send_json_error(array(
                    'message' => 'Could not save the table post.',
                    'code' => 'table_post_save_failed',
                ), 500);
                wp_die();
            }

            $table_meta = tablesome_prepare_data($post_id, $props);
            $tablesome_db = new \Tablesome\Includes\Modules\TablesomeDB\TablesomeDB();
            $table = $tablesome_db->create_table_instance($post_id, $table_meta, ['defer_drops' => true]);
            if (!$table->ok) {
                wp_send_json_error(array(
                    'message' => 'Could not prepare the table storage schema.',
                    'code' => 'schema_ensure_failed',
                    'data' => ['table_id' => (int) $post_id],
                ), 500);
                wp_die();
            }

            if (!tablesome_save_prepared_data($post_id, $table_meta)) {
                wp_send_json_error([
                    'message' => 'Could not save the table metadata.',
                    'code' => 'table_metadata_save_failed',
                    'data' => ['table_id' => (int) $post_id],
                ], 500);
            }

            // Canonical row pipeline (same as REST): Datatable::run_crud via Myque.
            $crud_params = array(
                'table_id' => $post_id,
                'table_name' => $table->name,
                'meta_data' => $table_meta,
                'mode' => 'editor',
                'origin_location' => 'backend',
                'records_inserted' => isset($props['records_inserted']) ? $props['records_inserted'] : array(),
                'records_updated' => isset($props['records_updated']) ? $props['records_updated'] : array(),
                'records_deleted' => isset($props['records_deleted']) ? $props['records_deleted'] : array(),
                'finish_schema_save' => true,
                'columns_deleted' => $props['columns_deleted'] ?? [],
                'columns_duplicated' => isset($props['columns_duplicated']) ? $props['columns_duplicated'] : array(),
            );
            $crud_result = $this->datatable->run_crud($crud_params);
            if (\is_wp_error($crud_result)) {
                wp_send_json_error(array(
                    'message' => $crud_result->get_error_message(),
                    'code' => $crud_result->get_error_code(),
                    'data' => $crud_result->get_error_data(),
                ), 500);
                wp_die();
            }

            $edit_page_url = get_tablesome_table_edit_url($post_id);

            $response_message = isset($props["post_action"]) && !empty($props["post_action"]) && $props['post_action'] == 'add' ? 'Table Created' : 'Table Updated';

            $reponse = array(
                'message' => $response_message,
                'type' => 'UPDATED',
                'edit_page_url' => $edit_page_url,
            );

            wp_send_json($reponse);
            wp_die();
        }

        public function get_table_columns_by_table_id()
        {
            if (!$this->verify_nonce()) {
                wp_send_json_error(array(
                    'message' => 'Security check failed. Please refresh the page and try again.',
                    'code' => 'invalid_nonce'
                ), 403);
                wp_die();
            }

            if (!current_user_can('edit_posts')) {
                wp_send_json_error(array(
                    'message' => 'Unauthorized access. You do not have permission to view table columns.',
                    'code' => 'unauthorized'
                ), 403);
                wp_die();
            }

            $table_id = isset($_REQUEST['table_id']) && !empty($_REQUEST['table_id']) && intval($_REQUEST['table_id']) ? $_REQUEST['table_id'] : 0;
            
            // Security: Check table ownership - Contributors can only view their own tables
            // Editors and Admins (with edit_others_posts) can view any table
            $post = get_post($table_id);
            if ($post) {
                $current_user_id = get_current_user_id();
                $can_edit_others_posts = current_user_can('edit_others_posts');
                // Security: Verify user is authenticated before checking ownership (prevent 0 == 0 bypass)
                $is_table_owner = ($current_user_id > 0 && $post->post_author == $current_user_id);
                
                if (!$can_edit_others_posts && !$is_table_owner) {
                    wp_send_json_error(array(
                        'message' => 'Unauthorized access. You do not have permission to view table columns.',
                        'code' => 'unauthorized'
                    ), 403);
                    wp_die();
                }
            }
            
            $shortcode_builder_handler = new \Tablesome\Includes\Shortcode_Builder\Handler();
            $validate_the_post_id = $shortcode_builder_handler->validate($table_id);
            $columns = [];

            $status = 'failed';
            $message = 'validation failed';
            if ($validate_the_post_id) {
                $status = 'success';
                $message = 'Successfully get the table columns';
                $columns = $shortcode_builder_handler->get_columns($table_id);
            }

            $response = array(
                'status' => $status,
                'message' => $message,
                'data' => $columns,
            );

            wp_send_json($response);
            wp_die();
        }

        public function get_redirection_data()
        {
            if (!$this->verify_nonce()) {
                wp_send_json_error(array(
                    'message' => 'Security check failed. Please refresh the page and try again.',
                    'code' => 'invalid_nonce'
                ), 403);
                wp_die();
            }

            $redirection_data = [];

            // Read only a valid browser-generated submission token. Reject arrays
            // and malformed values before hashing; never fall back to shared data.
            $redirect_token = $_REQUEST['redirect_token'] ?? '';
            $redirect_token = is_string($redirect_token) ? wp_unslash($redirect_token) : '';

            if (preg_match('/\A[a-f0-9]{32}\z/', $redirect_token)) {
                $transient_key = 'tablesome_redir_' . substr(md5($redirect_token), 0, 20);
                $transient_data = get_transient($transient_key);
                if (!empty($transient_data)) {
                    $redirection_data = $transient_data;
                    delete_transient($transient_key);
                }
            }

            $response = array(
                'status' => 'success',
                'message' => 'Successfully get the redirection data',
                'data' => $redirection_data,
            );

            wp_send_json($response);
            wp_die();
        }

    }
}
