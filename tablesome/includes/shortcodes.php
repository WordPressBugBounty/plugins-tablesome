<?php

namespace Tablesome\Includes;

use \Tablesome\Includes\Actions;

if (!defined('ABSPATH')) {
    exit;
} // Exit if accessed directly

if (!class_exists('\Tablesome\Includes\Shortcodes')) {
    class Shortcodes
    {
        public function __construct()
        {
            add_shortcode('tablesome', array($this, 'basic'));
            add_shortcode('tablesome_get_params', array($this, 'show_param_values'));
        }

        public function basic($atts, $content = null)
        {
            $defaults = $this->default_args();
            $args = array_merge($defaults, $atts);
            // $args = shortcode_atts($defaults, $atts);

            $args = $this->sanitize_args($args);

            $is_valid_table = $this->validate($args);

            if (!$is_valid_table) {
                return;
            }

            $Actions = new Actions();
            $Actions->handle_frontend_assets($args['table_id'], 'tablesome_shortcode');
            $table = new \Tablesome\Components\Table\Controller();
            return $table->get_view($args);
        }

        /**
         * Sanitize every shortcode attribute at the boundary, before it reaches the table
         * controller, the DB layer or the rendered HTML.
         *
         * - table_id / post_id are post ids: cast to a non-negative integer. post_id overrides
         *   the table id that is loaded, so it must reference a published Tablesome table; if it
         *   does not, it is dropped and the render falls back to table_id. This blocks a
         *   non-numeric post_id from ever reaching get_table_name()/the SQL identifier.
         * - exclude_column_ids is a comma-separated list of column ids: keep integers only.
         * - exclude_columns_from_search is a comma list handled as text.
         */
        private function sanitize_args($args)
        {
            if (isset($args['table_id'])) {
                $args['table_id'] = absint($args['table_id']);
            }

            if (isset($args['post_id'])) {
                $post_id = absint($args['post_id']);
                if ($post_id > 0 && $this->is_published_table($post_id)) {
                    $args['post_id'] = $post_id;
                } else {
                    unset($args['post_id']);
                }
            }

            if (isset($args['exclude_column_ids'])) {
                $args['exclude_column_ids'] = $this->sanitize_id_list($args['exclude_column_ids']);
            }

            if (isset($args['exclude_columns_from_search'])) {
                $args['exclude_columns_from_search'] = sanitize_text_field($args['exclude_columns_from_search']);
            }

            return $args;
        }

        /** Keep only integers from a comma-separated list, re-joined with commas. */
        private function sanitize_id_list($value)
        {
            if (is_array($value)) {
                $value = implode(',', $value);
            }
            $ids = array_filter(array_map('absint', explode(',', (string) $value)));
            return implode(',', $ids);
        }

        /** True when $post_id is a published Tablesome table. */
        private function is_published_table($post_id)
        {
            $post = get_post($post_id);
            return $post && $post->post_type === TABLESOME_CPT && $post->post_status === 'publish';
        }

        private function default_args()
        {
            $args = [
                'table_id' => get_the_ID(),
                'pagination' => true,
                // 'page_limit' => Tablesome_Getter::get('num_of_records_per_page'),
                // 'exclude_column_ids' => '',
                'exclude_columns_from_search' => '',
                // 'search' => Tablesome_Getter::get('search'),
                // 'hide_table_header' => Tablesome_Getter::get('hide_table_header'),
                // 'show_serial_number_column' => Tablesome_Getter::get('show_serial_number_column'),
                // 'sorting' => Tablesome_Getter::get('sorting'),
                // 'filters' => Tablesome_Getter::get('filters'),
            ];
            return $args;
        }

        private function validate($args)
        {
            $post = get_post($args['table_id']);
            if (empty($post)) {
                return false;
            }

            if (isset($post) && $post->post_type != TABLESOME_CPT) {
                return false;
            }

            if (isset($post) && $post->post_status != 'publish') {
                return false;
            }
            return true;
        }

        public function show_param_values($atts, $content = null)
        {

            // get shortcode params
            $params = isset($atts['params']) && !empty($atts['params']) ? explode(",", $atts['params']) : [];
            $data = array();

            // show all the params values if shortcode doesn't have 'params' attribute (or) the params has empty values
            $list_all_values = isset($params) && !empty($params) ? false : true;

            // sanitize the url params values
            $request = [];
            foreach ($_GET as $param_name => $param_value) {
                $value = sanitize_text_field(urldecode($param_value));
                if ($value) {
                    $request[$param_name] = $value;
                }
            }

            if (empty($request)) {
                return;
            }

            if (!$list_all_values && is_array($params)) {
                // collect the values from URL based on shortcode params attribute
                foreach ($params as $param_name) {
                    $param_name = $this->add_tablesome_prefix($param_name);
                    if (!isset($request[$param_name])) {
                        continue;
                    }
                    $value = isset($request[$param_name]) ? $request[$param_name] : '';
                    $data[$param_name] = $value;
                }
            } else {
                $data = $request;
            }

            if (empty($data)) {
                return;
            }

            $content = '';

            if ($list_all_values) {
                $content .= '<ul>';
                foreach ($data as $key => $value) {
                    $content .= '<li>' . $value . '</li>';
                }
                $content .= '</ul>';
            } else {
                $content = implode(',', $data);
            }

            return $content;
        }

        public function add_tablesome_prefix($param_name)
        {
            return str_starts_with($param_name, TABLESOME_ALIAS_PREFIX) ? $param_name : TABLESOME_ALIAS_PREFIX . $param_name;
        }
    }
}
