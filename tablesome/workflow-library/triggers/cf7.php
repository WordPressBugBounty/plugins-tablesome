<?php

namespace Tablesome\Workflow_Library\Triggers;

use Tablesome\Includes\Modules\Workflow\Abstract_Trigger;

if (!defined('ABSPATH')) {
    exit;
} // Exit if accessed directly

if (!class_exists('\Tablesome\Workflow_Library\Triggers\Cf7')) {
    class Cf7 extends Abstract_Trigger
    {
        /**
         * Define the un-supported fields in CF7
         *
         */
        public $unsupported_formats = array(
            'submit',
        );

        public $signature_field_types = array(
            'signature',
        );

        public $trigger_source_id = 0;
        public $trigger_source_data = array();
        public $upload_file_validator;

        public function get_config()
        {
            $is_active = class_exists('WPCF7') ? true : false;

            return array(
                'integration' => 'cf7',
                'integration_label' => __('Contact Form 7', 'tablesome'),
                'trigger' => 'tablesome_cf7_form_submit',
                'trigger_id' => 1,
                'trigger_label' => __('On Form Submit', 'tablesome'),
                'trigger_type' => 'forms',
                'is_active' => $is_active,
                'is_premium' => "no",
                'hooks' => array(
                    array(
                        'priority' => 10,
                        'accepted_args' => 1,
                        'name' => 'wpcf7_before_send_mail',
                        'callback_name' => 'trigger_callback',
                    ),
                ),
                'supported_actions' => [],
                'unsupported_actions' => [8, 9]
            );
        }

        public function get_collection()
        {
            $forms = $this->get_posts();
            if (empty($forms)) {
                return [];
            }

            foreach ($forms as $index => $form) {
                // Get form fields
                $forms[$index]['fields'] = $this->get_post_fields($form['id']);
            }

            return $forms;
        }

        public function get_posts()
        {
            $forms = get_posts(array(
                'post_type' => 'wpcf7_contact_form',
                'numberposts' => -1,
            ));

            if (empty($forms)) {
                return [];
            }
            $posts = array();
            foreach ($forms as $post) {
                $posts[] = array(
                    'id' => $post->ID,
                    'label' => $post->post_title . " (ID: " . $post->ID . ")",
                    'integration_type' => 'cf7',
                );
            }

            return $posts;
        }

        public function get_post_fields($form_id, array $args = array())
        {
            if (!is_plugin_active('contact-form-7/wp-contact-form-7.php')) {
                return [];
            }

            if (!class_exists('\WPCF7_ContactForm')) {
                return [];
            }

            $form = \WPCF7_ContactForm::get_instance($form_id);
            if (is_null($form) || empty($form)) {
                return [];
            }

            $fields_object = $form->scan_form_tags();
            $fields = $this->get_formatted_fields($fields_object);
            return $fields;
        }

        public function get_formatted_fields($fields_object)
        {
            $fields = array();
            if (empty($fields_object)) {
                return $fields;
            }
            foreach ($fields_object as $field_object) {
                $basetype = isset($field_object['basetype']) ? $field_object['basetype'] : '';
                $name = isset($field_object['name']) ? $field_object['name'] : '';
                if (!empty($name) && !in_array($basetype, $this->unsupported_formats)) {

                    $field = [
                        "id" => $name,
                        "label" => $name,
                        "field_type" => $basetype,
                    ];

                    $have_options = (isset($field_object['values']) && !empty($field_object['values']));
                    if (in_array($basetype, ['select', 'checkbox', 'radio']) && $have_options) {
                        $field['options'] = $this->get_formatted_options($field_object);
                    }

                    $fields[] = $field;

                }
            }
            return $fields;
        }

        public function trigger_callback($wpcf7)
        {
            if (!class_exists('\WPCF7_Submission')) {
                return $wpcf7;
            }

            $submission = \WPCF7_Submission::get_instance();
            if (!$submission) {
                return $wpcf7;
            }

            // error_log(' submission : ' . print_r($submission, true));

            $form_tags = $wpcf7->scan_form_tags();
            // Get all the fields types
            $fields_types = array_column($form_tags, 'basetype', 'name');

            $upload_files = $submission->uploaded_files();

            $posted_data = $submission->get_posted_data();
            $posted_data = $this->get_modified_posted_data($posted_data, $upload_files);

            $submission_data = $this->get_formatted_posted_data($posted_data, $fields_types);

            // error_log(' submission_data : ' . print_r($submission_data, true));

            $this->trigger_source_id = $wpcf7->id();
            $this->trigger_source_data = array(
                'integration' => $this->get_config()['integration'],
                'form_title' => $wpcf7->title(),
                'form_id' => $wpcf7->id(),
                'data' => $submission_data,
            );

            $this->run_triggers($this, $this->trigger_source_data);
        }

        /**
         * Current: Check the current trigger have a single instance.
         * Later: will add more trigger specific conditions.
         */
        public function conditions($trigger_meta, $trigger_data)
        {

            $integration = isset($trigger_meta['integration']) ? $trigger_meta['integration'] : '';
            $trigger_id = isset($trigger_meta['trigger_id']) ? $trigger_meta['trigger_id'] : '';

            if ($integration != $this->get_config()['integration'] || $trigger_id != $this->get_config()['trigger_id']) {
                return false;
            }

            $trigger_source_id = isset($trigger_meta['form_id']) ? $trigger_meta['form_id'] : 0;
            if (isset($trigger_data['form_id']) && $trigger_data['form_id'] == $trigger_source_id) {
                return true;
            }
            return false;
        }

        public function get_formatted_posted_data($posted_data, $fields_types = array())
        {
            //  error_log('cf7 posted_data : ' . print_r($posted_data, true));

            $posted_data = $this->get_declared_posted_data($posted_data, $fields_types);

            $data = array();
            foreach ($posted_data as $key => $value) {
                $field_type = isset($fields_types[$key]) ? $fields_types[$key] : '';
                $unix_timestamp = 0;

                // Resolve Polylang {string} tags (CF7 + Polylang multilingual forms).
                // Polylang uses {Tag} syntax in CF7 form definitions for translatable
                // strings. The browser posts the raw tag; we resolve it here.
                if (function_exists('pll__')) {
                    if (is_array($value)) {
                        $value = array_map([$this, 'resolve_polylang_string'], $value);
                    } else {
                        $value = $this->resolve_polylang_string($value);
                    }
                }

                if (is_array($value)) {

                    if (empty($value)) {
                        $value = '';
                    } else {
                        $value = implode(',', $value);
                    }

                } else if (is_valid_tablesome_date($value, 'Y-m-d')) {
                    $unix_timestamp = (int) convert_tablesome_date_to_unix_timestamp($value, 'Y-m-d');
                    $unix_timestamp = $unix_timestamp * 1000; // convert to milliseconds
                }

                $data[$key] = array(
                    'label' => $key,
                    'value' => $value,
                    'type' => $field_type,
                    'unix_timestamp' => isset($unix_timestamp) ? $unix_timestamp : '', // use this prop when the column format type is date
                );

                if (in_array($field_type, $this->signature_field_types)) {
                    $sig_url = $value;
                    if (!empty($sig_url)) {
                        $data[$key]['file_type'] = 'image/png';
                        $data[$key]['linkText'] = 'View Signature';
                        $data[$key]['file_url'] = $sig_url;
                        $data[$key]['is_signature'] = true;
                    }
                }
            }

            // error_log('cf7 final_data : ' . print_r($data, true));

            return $data;
        }

        /**
         * Keep only the posted keys that the form declares as form tags.
         *
         * CF7's get_posted_data() also keeps request keys that no form tag declares
         * (any name not starting with "_"). Those come from the visitor, so they must
         * not become workflow data: with auto-detect, Add Row would create a column
         * for each one.
         *
         * @param array $posted_data  CF7 posted data (after upload handling).
         * @param array $fields_types Form tag name => basetype, from scan_form_tags().
         * @return array
         */
        public function get_declared_posted_data($posted_data, $fields_types)
        {
            if (!is_array($posted_data)) {
                return array();
            }

            $declared = is_array($fields_types) ? $fields_types : array();
            unset($declared['']);

            return array_intersect_key($posted_data, $declared);
        }

        public function get_formatted_options($field_object)
        {
            $options = array();
            foreach ($field_object['values'] as $value) {
                $options[] = array(
                    'id' => $value,
                    'label' => $value,
                );
            }
            return $options;
        }

        public function get_modified_posted_data($posted_data, $file_uploads)
        {

            if (isset($file_uploads) && !empty($file_uploads)) {
                $skip_media_upload = apply_filters('tablesome/cf7/skip_media_upload', false);

                foreach ($file_uploads as $field_key => $field) {
                    if (array_key_exists($field_key, $posted_data) && !empty($field)) {
                        if ($skip_media_upload) {
                            $posted_data[$field_key] = $this->get_file_url_from_path($field[0]);
                        } else {
                            $posted_data[$field_key] = $this->upload_file_from_path($field[0]);
                        }
                    }
                }
            }

            return $posted_data;
        }

        /**
         * Convert a local file path to its URL without copying to the media library.
         */
        public function get_file_url_from_path($file)
        {
            if (!file_exists($file) || !is_readable($file)) {
                return '';
            }

            $upload_dir = wp_upload_dir();
            $base_dir = $upload_dir['basedir'];
            $base_url = $upload_dir['baseurl'];

            // If the file is within the uploads directory, convert path to URL
            if (strpos($file, $base_dir) === 0) {
                return str_replace($base_dir, $base_url, $file);
            }

            // For files outside uploads (e.g. CF7 temp dir), copy to uploads first
            $filename = sanitize_file_name(basename($file));
            $dest_file = $upload_dir['path'] . '/' . $filename;

            if (!copy($file, $dest_file)) {
                return '';
            }

            return $upload_dir['url'] . '/' . $filename;
        }

        public function upload_file_from_path($file, $title = null)
        {
            // Security: Validate that source file exists and is readable
            if (!file_exists($file) || !is_readable($file)) {
                error_log('Tablesome CF7: Source file not accessible: ' . $file);
                return 0;
            }

            $filename = basename($file);
            $safe_filename = sanitize_file_name($filename);
            $validation = $this->get_upload_file_validator()->validate($file, $safe_filename, array(
                'context' => 'local_upload',
                'integration' => 'cf7',
            ));

            if (is_wp_error($validation)) {
                error_log('Tablesome CF7: ' . $validation->get_error_message() . ' File: ' . $safe_filename);
                return 0;
            }

            // Deduplication: check if this exact file content was already uploaded
            $file_hash = md5_file($file);
            if ($file_hash !== false) {
                $existing = get_posts([
                    'post_type' => 'attachment',
                    'post_status' => 'inherit',
                    'meta_key' => '_tablesome_file_hash',
                    'meta_value' => $file_hash,
                    'posts_per_page' => 1,
                    'fields' => 'ids',
                ]);
                if (!empty($existing)) {
                    return (int) $existing[0];
                }
            }

            $media_dir = wp_upload_dir();
            $time_now = time();
            $dest_file = $media_dir['path'] . '/' . $time_now . '-' . $safe_filename;
            
            // Copy the file to destination
            if (!copy($file, $dest_file)) {
                error_log('Tablesome CF7: Failed to copy file: ' . $file);
                return 0;
            }
            
            // Security: Validate actual file content after copying
            $post_copy_validation = $this->get_upload_file_validator()->validate($dest_file, $safe_filename, array(
                'context' => 'local_upload',
                'integration' => 'cf7',
            ));
            
            // If validation fails, delete the file immediately
            if (is_wp_error($post_copy_validation)) {
                @unlink($dest_file);
                error_log('Tablesome CF7: ' . $post_copy_validation->get_error_message() . ' File deleted: ' . $safe_filename);
                return 0;
            }
            
            // Create attachment with validated file type
            $attachment = array(
                'post_mime_type' => $post_copy_validation['type'],
                'post_title' => sanitize_file_name(pathinfo($safe_filename, PATHINFO_FILENAME)),
                'post_content' => '',
                'post_status' => 'inherit',
            );
            
            $attachment_id = wp_insert_attachment($attachment, $dest_file);
            
            // If attachment creation fails, clean up the file
            // wp_insert_attachment can return int|WP_Error but PHPStan stubs only show int
            /** @phpstan-ignore-next-line */
            if (is_wp_error($attachment_id)) {
                @unlink($dest_file);
                error_log('Tablesome CF7: Attachment creation error: ' . $attachment_id->get_error_message());
                return 0;
            }
            
            if (!$attachment_id) {
                @unlink($dest_file);
                error_log('Tablesome CF7: Failed to create attachment');
                return 0;
            }
            
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $attachment_metadata = wp_generate_attachment_metadata($attachment_id, $dest_file);
            wp_update_attachment_metadata($attachment_id, $attachment_metadata);

            // Store file hash for deduplication on future submissions
            if (isset($file_hash) && $file_hash !== false) {
                update_post_meta($attachment_id, '_tablesome_file_hash', $file_hash);
            }

            return (int) $attachment_id;
        }

        public function get_upload_file_validator()
        {
            if (empty($this->upload_file_validator)) {
                require_once TABLESOME_PATH . 'includes/modules/upload-file-validator.php';
                $this->upload_file_validator = new \Tablesome\Includes\Modules\Upload_File_Validator();
            }

            return $this->upload_file_validator;
        }

        /**
         * Resolve a Polylang {string} tag to its translated value.
         *
         * Polylang's CF7 integration uses {Tag} syntax in form definitions
         * to mark translatable strings. The option value posted by the browser
         * may still contain the raw tag. This method resolves it using
         * Polylang's translation API.
         *
         * @param mixed $value The field value to check.
         * @return mixed The resolved value, or the original if not a Polylang tag.
         */
        private function resolve_polylang_string($value)
        {
            if (function_exists('pll__') && is_string($value) && preg_match('/^\{([\w\s\-]+)\}$/u', $value, $matches)) {
                return pll__($matches[1]);
            }
            return $value;
        }
    }
}
