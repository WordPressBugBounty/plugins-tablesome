<?php

namespace Tablesome\Workflow_Library\Triggers;

use Tablesome\Includes\Modules\Workflow\Abstract_Trigger;

if (!defined('ABSPATH')) {
    exit;
} // Exit if accessed directly

if (!class_exists('\Tablesome\Workflow_Library\Triggers\On_Send_Email')) {
    class On_Send_Email extends Abstract_Trigger
    {
        public $trigger_source_data;

        public function get_config()
        {
            // $is_active = class_exists('WPCF7') ? true : false;

            return array(
                'integration' => 'email',
                'integration_label' => __('Email', 'tablesome'),
                'trigger' => 'tablesome_on_send_email',
                'trigger_id' => 8,
                'trigger_label' => __('On Email Send', 'tablesome'),
                'trigger_type' => 'email',
                'is_active' => true,
                'is_premium' => "no",
                'hooks' => array(
                    array(
                        "hook_type" => "filter",
                        'priority' => 10,
                        'accepted_args' => 1,
                        'name' => 'wp_mail',
                        'callback_name' => 'trigger_callback',
                    ),
                ),
                'supported_actions' => [1],
                'unsupported_actions' => []
            );
        }

        public function trigger_callback($posted_data)
        {
            // error_log('send_mail callback $posted_data : ' . print_r($posted_data, true));

            $is_trigger_configured = $this->workflows->is_trigger_configured_somewhere($this);

            // error_log('send_mail callback $is_trigger_configured : ' . $is_trigger_configured);
            // error_log('send_mail callback $posted_data : ' . print_r($posted_data, true));

            if (false == $is_trigger_configured) {
                return $posted_data;
            }

            $data = array();
            foreach ($posted_data as $key => $value) {
                // $post_fields = $this->get_post_fields();

                // `embeds` (WordPress 6.9+) lists files embedded in the mail. Like `headers`, it is
                // delivery data, not a value to log.
                if ('embeds' === $key) {
                    continue;
                }

                if ($key != 'headers') {
                    $field = $this->get_field_by_id($key);
                    $field_type = isset($field['field_type']) ? $field['field_type'] : 'text';
                    $label = isset($field['label']) ? $field['label'] : $key;
                    if ("message" == $key) {

                        // remove script tags
                        $value = preg_replace('/<script\b[^>]*>(.*?)<\/script>/is', "", $value);
                        // remove style tags
                        $value = preg_replace('/<style\b[^>]*>(.*?)<\/style>/is', "", $value);
                        // remove html comments
                        $value = preg_replace('/<!--(.|\s)*?-->/', '', $value);
                        // remove html tags
                        $value = strip_tags($value, '<p><a>');
                        // remove multiple spaces
                        $value = preg_replace('/\s+/', ' ', $value);

                        $value = trim($value);
                    }

                    if ("attachments" === $key) {
                        $value = $this->get_attachment_summary($value);
                    }

                    if ("to" === $key && is_array($value)) {
                        $value = implode(", ", $value);
                    }

                    // A cell holds one value. Skip other array or object arguments so that
                    // auto-detect does not add a column that stores "Array".
                    if (!is_scalar($value) && null !== $value) {
                        continue;
                    }

                    $data[$key] = array(
                        'label' => $label,
                        'value' => $value,
                        'type' => $field_type,
                    );
                }

            }

            $this->trigger_source_data = array(
                'integration' => $this->get_config()['integration'],
                'data' => $data,
            );

            $this->run_triggers($this, $this->trigger_source_data);

            return $posted_data;
        }

        /**
         * Summarise mail attachments for the Email Logs row.
         *
         * Security (#2520): mail attachments are often private files, such as form uploads kept
         * in a deny-all folder or generated invoices. Never copy them into the uploads directory
         * or the media library. The log records each file's name, MIME type and size as text.
         */
        private function get_attachment_summary($attachments)
        {
            if (empty($attachments)) {
                return "";
            }

            if (!is_array($attachments)) {
                // wp_mail also accepts a newline-separated string of paths.
                $attachments = explode("\n", str_replace("\r\n", "\n", (string) $attachments));
            }

            $summary = "";
            foreach ($attachments as $key => $path) {
                if (!is_string($path) || '' === trim($path)) {
                    continue;
                }
                $path = trim($path);
                // A string key is the attachment name that wp_mail shows to the recipient.
                $filename = is_string($key) && '' !== $key ? $key : basename($path);

                $details = array();
                $filetype = wp_check_filetype($filename);
                if (!empty($filetype['type'])) {
                    $details[] = $filetype['type'];
                }
                $size = is_file($path) ? @filesize($path) : false;
                if (false !== $size) {
                    $details[] = size_format($size);
                }

                $label = empty($details) ? $filename : $filename . ' (' . implode(', ', $details) . ')';
                $summary .= '<p>' . esc_html($label) . '</p>';
            }
            return $summary;
        }

        public function get_field_by_id($id)
        {
            $fields = $this->get_post_fields();
            $field = [];
            foreach ($fields as $element) {
                if ($id == $element['id']) {
                    $field = $element;
                    break;
                }
            }

            return $field;
        }

        public function get_post_fields($document_id = 0, array $args = array())
        {

            $fields = [
                [
                    "id" => 'to',
                    "label" => 'To',
                    "field_type" => 'email',
                ],
                [
                    "id" => 'subject',
                    "label" => 'Subject',
                    "field_type" => 'text',
                ],
                [
                    "id" => 'message',
                    "label" => 'Message',
                    "field_type" => 'textarea',
                ],
                [
                    "id" => 'attachments',
                    "label" => 'Attachments',
                    "field_type" => 'textarea',
                ],
            ];

            return $fields;
        }

        public function conditions($trigger_meta, $trigger_data)
        {

            return true;
        }

    } // END class
}
