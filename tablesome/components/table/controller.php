<?php

namespace Tablesome\Components\Table;

use Tablesome\Includes\Modules\Datatable\Datatable;

if (!class_exists('\Tablesome\Components\Table\Controller')) {
    class Controller
    {
        public $model;
        public $other_cpt_model;
        public $filter_table_model;
        public $view;

        public function __construct()
        {
            $this->model = new \Tablesome\Components\Table\Model();
            $this->other_cpt_model = new \Tablesome\Components\Table\Other_CPT_Model();
            $this->filter_table_model = new \Tablesome\Components\Table\Filter_Table_Model();
            $this->view = new \Tablesome\Components\Table\View();

            new \Tablesome\Components\CellTypes\File\Controller();
            new \Tablesome\Components\CellTypes\Text();
            new \Tablesome\Components\CellTypes\Textarea();
            new \Tablesome\Components\CellTypes\Number();
            new \Tablesome\Components\CellTypes\Email();
            new \Tablesome\Components\CellTypes\URL();
            new \Tablesome\Components\CellTypes\Email();
            new \Tablesome\Components\CellTypes\Date();
            new \Tablesome\Components\CellTypes\Button();
        }

        public function get_view($args = [])
        {
            $viewProps = $this->get_table_viewProps($args);
            if (is_wp_error($viewProps)) {
                return '<p role="status">' . esc_html__('This Google Sheets table is updating. Reload the page to try again.', 'tablesome') . '</p>';
            }
            return $this->view->get_table($viewProps);
        }

        public function get_table_level_settings($table_id = 0)
        {
            return [
                "editorState" => $this->model->get_editor_state($table_id),
                "display" => $this->model->get_display_settings($table_id),
                "style" => $this->model->get_style_settings($table_id),
                "access_control" => $this->model->get_access_control_settings($table_id),
            ];
        }

        public static function get_workflow_load_actions($table_id)
        {
            $utils = new \Tablesome\Includes\Utils();
            $access = new \Tablesome\Components\TablesomeDB\Access_Controller();
            $premium = tablesome_fs()->can_use_premium_code__premium_only();
            $frontend = !is_admin();
            $can_apply_filter = $frontend && !$access->is_site_admin();
            $private_filter = $can_apply_filter ? $access->get_private_view_filter($table_id) : [];

            // The saved private view takes precedence over alternate data, even without an active license.
            return [
                'other_cpt' => $premium && $frontend && !$private_filter ? $utils->get_workflow_action_meta($table_id) : [],
                'filter' => $private_filter ?: ($premium && $can_apply_filter ? $utils->get_workflow_action_meta($table_id, 9) : []),
                'google_sheets' => $premium && (bool) $utils->get_workflow_action_meta($table_id, 17),
            ];
        }

        public function get_table_viewProps($args = [])
        {
            $args['post_id'] = isset($args['post_id']) ? $args['post_id'] : $args['table_id'];

            // error_log('get_table_viewProps: ' . print_r($args, true));

            $table_id = $args['post_id'];
            $workflow = self::get_workflow_load_actions($table_id);
            if ($workflow['google_sheets']) {
                do_action('tablesome_before_table_load', $args);
            }

            if (!$workflow['other_cpt'] && Datatable::is_sheet_table($table_id)) {
                return (new Datatable())->with_published_sheet($table_id, function () use ($args, $workflow) {
                    return $this->build_table_view($args, $workflow);
                });
            }
            return $this->build_table_view($args, $workflow);
        }

        private function build_table_view(array $args, array $workflow)
        {
            global $tablesome_tables_collection;
            $table_id = $args['post_id'];

            if ($workflow['other_cpt']) {
                $collectionProps = $this->model->get_collectionProps($args);
                $viewProps = $this->other_cpt_model->get_viewProps($collectionProps);

                $collectionProps["pagination"] = false;
                $tablesome_tables_collection[] = $this->other_cpt_model->get_viewProps($collectionProps);
            } elseif ($workflow['filter']) {
                $collectionProps = $this->model->get_collectionProps($args);
                $collectionProps["table_id"] = $table_id;
                $collectionProps["filter_table_action_meta"] = $workflow['filter'];
                $source_id = $args['shortcode_source_id'] ?? 0;
                $viewProps = $source_id ? (new Shortcode_Window())->get_initial_page($this->model, $collectionProps, $source_id, $workflow) : null;
                $viewProps = $viewProps ?? $this->filter_table_model->get_viewProps($collectionProps);
                $tablesome_tables_collection[] = $viewProps;
            } else {
                $viewProps = $this->model->get_viewProps($args);
                $args["pagination"] = false;
                $tablesome_tables_collection[] = $viewProps;
            }

            // error_log('viewProps: ' . print_r($viewProps, true));
            return $viewProps;
        }
    } // END CLASS
}
