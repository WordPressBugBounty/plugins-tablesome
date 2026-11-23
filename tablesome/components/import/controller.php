<?php

namespace Tablesome\Components\Import;

if (!class_exists('\Tablesome\Components\Import\Controller')) {
    class Controller
    {
        public $view;
        public $model;

        public function __construct()
        {
            $this->view = new \Tablesome\Components\Import\View();

        }

        public function render()
        {
            $html = $this->view->get_import_page_content();

            $allowed_html = tablesome_allowed_html();
            $allowed_form_attrs = tablesome_form_attrs();
            $allowed_html['form'] = $allowed_form_attrs;
            echo wp_kses($html, $allowed_html);

            // echo $html;
        }

        // public function get_sanitized_props()
        // {
        //     $props = [
        //         'read_first_row_as_column' => false,
        //         'table_title' => 'Untitled Table',
        //     ];

        //     if (isset($_REQUEST['read_first_row_as_column']) && !empty($_REQUEST['read_first_row_as_column'])) {
        //         $props['read_first_row_as_column'] = sanitize_text_field(wp_unslash($_REQUEST['read_first_row_as_column']));
        //     }

        //     if (isset($_REQUEST['table_title']) && !empty($_REQUEST['table_title'])) {
        //         $props['table_title'] = sanitize_text_field(wp_unslash($_REQUEST['table_title']));
        //     }

        //     return $props;
        // }

    } // end of class
}
