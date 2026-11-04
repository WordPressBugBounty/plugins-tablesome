<?php

namespace Tablesome\Includes;

use \Tablesome\Includes\Settings\Tablesome_Getter;

if (!defined('ABSPATH')) {
    exit;
} // Exit if accessed directly

if (!class_exists('\Tablesome\Includes\Cpt')) {
    class Cpt
    {

        public $utils;

        public function __construct()
        {
            $this->utils = new \Tablesome\Includes\Utils();
        }
        /* Register post type in init Hook */
        public function register()
        {
            add_action('init', array($this, 'register_post_type_with_taxonomy'));
            add_filter('map_meta_cap', array($this, 'map_table_post_caps'), 10, 4);
        }

        /**
         * A table owner without edit_others_posts changes only the records of the table (through the
         * plugin's REST routes, which use Access_Controller::can_manage_table()). Editing or deleting
         * the table post itself (core REST, Quick Edit, post.php, trash) needs edit_others_posts.
         */
        public function map_table_post_caps($caps, $cap, $user_id, $args)
        {
            if (!in_array($cap, array('edit_post', 'delete_post'), true) || empty($args[0])) {
                return $caps;
            }
            $post = get_post($args[0]);
            if (!$post || $post->post_type !== TABLESOME_CPT) {
                return $caps;
            }
            if (!user_can($user_id, 'edit_others_posts') && !user_can($user_id, 'manage_options')) {
                $caps[] = 'do_not_allow';
            }
            return $caps;
        }

        /* Register post type on activation hook cause can't call other filter and actions */
        public function register_tablesome_cpt()
        {
            $this->register_post_type_with_taxonomy();
        }

        private function get_cpt_labels()
        {
            return array(
                'name' => _x('Tables', 'post type general name', 'tablesome'),
                'singular_name' => _x('Table', 'post type singular name', 'tablesome'),
                'menu_name' => _x('Tablesome', 'admin menu', 'tablesome'),
                'name_admin_bar' => _x('Table', 'add new on admin bar', 'tablesome'),
                'add_new' => _x('Add New', 'Table', 'tablesome'),
                'add_new_item' => __('Add New Table', 'tablesome'),
                'new_item' => __('New Table', 'tablesome'),
                'edit_item' => __('Edit Table', 'tablesome'),
                'update_item' => __('Update Table', 'tablesome'),
                'view_item' => __('View Table', 'tablesome'),
                'all_items' => __('All Tables', 'tablesome'),
                'search_items' => __('Search Tables', 'tablesome'),
                'parent_item_colon' => __('Parent Tables:', 'tablesome'),
                'not_found' => __('No Tables found.', 'tablesome'),
                'not_found_in_trash' => __('No Tables found in Trash.', 'tablesome'),
                'items_list' => __('Table Items list', 'tablesome'),
                'items_list_navigation' => __('Table Items list Navigation', 'tablesome'),
                'filter_items_list' => __('Filter Table Items list', 'tablesome'),
            );
        }

        public function register_post_type_with_taxonomy()
        {
            $labels = $this->get_cpt_labels();

            $cpt_slug = 'tablesome';

            $publicly_queryable = current_user_can('edit_posts') ? true : false;

            $wp_site_search = $this->utils->get_bool(Tablesome_Getter::get('wp_site_search'));

            $exclude_from_search = false;
            if ($wp_site_search == 0 || $wp_site_search == '0') {
                $exclude_from_search = true;
            }

            // error_log('wp_site_search: ' . $wp_site_search);
            // error_log('exclude_from_search: ' . $exclude_from_search);

            $args = array(
                'labels' => $labels,
                'public' => true,
                'publicly_queryable' => $publicly_queryable,
                'show_ui' => true,
                'menu_position' => 26,
                'menu_icon' => 'dashicons-editor-table',
                'show_in_nav_menus' => false,
                'show_in_rest' => true,
                'map_meta_cap' => true,
                // Only admins create tables (as POST /tablesome/v1/tables). Without this, create_posts is
                // edit_posts, and Contributors/Authors could create tables through /wp/v2/tablesome_cpt.
                'capabilities' => array('create_posts' => 'manage_options'),
                'can_export' => true,
                'has_archive' => true,
                'exclude_from_search' => isset($exclude_from_search) ? $exclude_from_search : false,
                'supports' => array('title', 'editor', 'excerpt', 'custom-fields', 'comments', 'revisions', 'page-attributes', 'post-formats', 'thumbnail', 'author'),
                'rewrite' => array('slug' => $cpt_slug, 'with_front' => false),
            );

            register_post_type(TABLESOME_CPT, $args);
            // $this->register_category();
            // $this->register_tag();

            flush_rewrite_rules();
        }

        public function register_category()
        {
            $labels = array(
                'name' => _x('Table Categories', 'taxonomy general name', 'tablesome'),
                'singular_name' => _x('Table Category', 'taxonomy singular name', 'tablesome'),
                'search_items' => __('Search Table Categories', 'tablesome'),
                'all_items' => __('All Table Categories', 'tablesome'),
                'parent_item' => __('Parent Table Category', 'tablesome'),
                'parent_item_colon' => __('Parent Table Category:', 'tablesome'),
                'edit_item' => __('Edit Table Category', 'tablesome'),
                'update_item' => __('Update Table Category', 'tablesome'),
                'add_new_item' => __('Add New Table Category', 'tablesome'),
                'new_item_name' => __('New Table Category Name', 'tablesome'),
                'menu_name' => __('Table Category', 'tablesome'),
            );

            $args = array(
                'hierarchical' => true,
                'labels' => $labels,
                'show_ui' => true,
                'show_in_rest' => true,
                'show_admin_column' => true,
                'query_var' => true,
                'rewrite' => array('slug' => 'tablesome_category', 'with_front' => false),
            );

            register_taxonomy('tablesome_category', array(TABLESOME_CPT), $args);
        }

        public function register_tag()
        {
            $labels = array(
                'name' => _x('Table Tags', 'taxonomy general name', 'tablesome'),
                'singular_name' => _x('Table Tag', 'taxonomy singular name', 'tablesome'),
                'search_items' => __('Search Table Tags', 'tablesome'),
                'all_items' => __('All Table Tags', 'tablesome'),
                'parent_item' => __('Parent Table Tag', 'tablesome'),
                'parent_item_colon' => __('Parent Table Tag:', 'tablesome'),
                'edit_item' => __('Edit Table Tag', 'tablesome'),
                'update_item' => __('Update Table Tag', 'tablesome'),
                'add_new_item' => __('Add New Table Tag', 'tablesome'),
                'new_item_name' => __('New Table Tag Name', 'tablesome'),
                'menu_name' => __('Table Tag', 'tablesome'),
            );

            $args = array(
                'hierarchical' => true,
                'labels' => $labels,
                'show_ui' => true,
                'show_in_rest' => true,
                'show_admin_column' => true,
                'query_var' => true,
                'rewrite' => array('slug' => 'tablesome_tag', 'with_front' => false),
            );

            register_taxonomy('tablesome_tag', array(TABLESOME_CPT), $args);
        }

        public function show_other_cpt_and_tax()
        {
            if (taxonomy_exists('tablesome_category')) {
                register_taxonomy_for_object_type('tablesome_category', TABLESOME_CPT);
            }
        }
    } // END CLASS
}
