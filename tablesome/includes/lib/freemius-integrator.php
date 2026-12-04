<?php

if ( !function_exists( 'tablesome_fs' ) ) {
    // Create a helper function for easy SDK access.
    function tablesome_fs() {
        global $tablesome_fs;
        if ( !isset( $tablesome_fs ) ) {
            tablesome_bind_freemius_main_file( 7163 );
            // The SDK is loaded by vendor/autoload.php during plugin bootstrap.
            $tablesome_fs = fs_dynamic_init( array(
                'id'               => '7163',
                'slug'             => 'tablesome',
                'type'             => 'plugin',
                'public_key'       => 'pk_12b7206bfde98e6b6646e8714b8f2',
                'is_premium'       => false,
                'premium_suffix'   => '',
                'has_addons'       => false,
                'has_paid_plans'   => true,
                'trial'            => array(
                    'days'               => 7,
                    'is_require_payment' => true,
                ),
                'menu'             => array(
                    'slug'       => 'edit.php?post_type=' . TABLESOME_CPT,
                    'first-path' => 'edit.php?post_type=' . TABLESOME_CPT . '&page=tablesome-onboarding',
                    'contact'    => false,
                    'support'    => true,
                ),
                'is_live'          => true,
                'is_org_compliant' => true,
            ) );
            if ( !$tablesome_fs->is_premium() ) {
                tablesome_keep_wordpress_free_updates( $tablesome_fs );
            }
        }
        return $tablesome_fs;
    }

    function tablesome_bind_freemius_main_file(  $product_id  ) {
        $basename = plugin_basename( TABLESOME__FILE__ );
        add_filter( "fs_{$product_id}_caller_main_file_and_type", static function () use($basename) {
            return (object) array(
                'module_type' => 'plugin',
                'path'        => $basename,
            );
        } );
        if ( !class_exists( 'FS_Options' ) || !class_exists( 'FS_Storage' ) || !defined( 'WP_FS__ACCOUNTS_OPTION_NAME' ) ) {
            return;
        }
        // Freemius can reuse the other edition's saved path while that file still exists.
        $accounts = FS_Options::instance( WP_FS__ACCOUNTS_OPTION_NAME, true );
        $paths = $accounts->get_option( 'id_slug_type_path_map', array() );
        if ( isset( $paths[$product_id]['path'] ) && $paths[$product_id]['path'] !== $basename ) {
            unset($paths[$product_id]['path']);
            $accounts->set_option( 'id_slug_type_path_map', $paths, true );
        }
        $storage = FS_Storage::instance( 'plugin', 'tablesome' );
        $main_file = $storage->get( 'plugin_main_file' );
        if ( isset( $main_file->path ) && $main_file->path !== $basename ) {
            $main_file = clone $main_file;
            unset($main_file->path);
            $storage->store( 'plugin_main_file', $main_file );
        }
    }

    function tablesome_keep_wordpress_free_updates(  $freemius  ) {
        $basename = $freemius->get_plugin_basename();
        if ( $freemius->premium_plugin_basename() === $basename ) {
            // The SDK constructor can cache the basename before reading the current edition.
            $premium_file = WP_PLUGIN_DIR . '/' . $freemius->get_premium_slug() . '/' . basename( $basename );
            $freemius->set_basename( true, $premium_file );
        }
        if ( !class_exists( 'FS_Plugin_Updater' ) ) {
            return;
        }
        // The SDK may handle an installed Premium copy's details. Leave the Free update row to WordPress.
        global $wp_filter;
        $hook = 'after_plugin_row_' . $basename;
        foreach ( $wp_filter[$hook]->callbacks ?? array() as $priority => $callbacks ) {
            foreach ( $callbacks as $registered ) {
                $callback = $registered['function'];
                if ( is_array( $callback ) && $callback[0] instanceof FS_Plugin_Updater && in_array( $callback[1], array('catch_plugin_update_row', 'edit_and_echo_plugin_update_row'), true ) ) {
                    remove_action( $hook, $callback, $priority );
                }
            }
        }
    }

    if ( function_exists( 'fs_dynamic_init' ) && did_action( 'init' ) ) {
        // WordPress includes an inactive plugin after init, just before firing its activation hook.
        // The SDK must initialize now to register its activation callback.
        tablesome_fs();
    } else {
        add_action( 'init', 'tablesome_init_freemius' );
    }
    function tablesome_init_freemius() {
        // Unsupported PHP or WordPress versions load the admin notice without the SDK.
        if ( !function_exists( 'fs_dynamic_init' ) ) {
            return;
        }
        $freemius = tablesome_fs();
        if ( $freemius->is_user_in_admin() && current_user_can( 'activate_plugins' ) && $freemius->is_plugin_activation() && !$freemius->is_registered() && $freemius->is_activation_mode() && tablesome_is_local_freemius_site() ) {
            // Skip the initial local redirect only, so administrators can opt in later.
            $freemius->skip_connection();
        }
        $freemius->add_filter( 'permission_list', function ( $permissions ) use($freemius) {
            $permissions['tablesome-feature-tracking'] = array(
                'icon-class' => 'dashicons dashicons-admin-generic',
                'label'      => $freemius->get_text_inline( 'Tablesome Features', 'tablesome' ),
                'desc'       => $freemius->get_text_inline( 'Anonymously track which Tablesome features are being used to allow us to prioritize development.', 'tablesome' ),
                'priority'   => 50,
                'optional'   => true,
            );
            return $permissions;
        } );
        $freemius->add_filter( 'support_forum_url', 'tablesome_fs_support_forum_url' );
        $freemius->override_i18n( array(
            'support-forum' => __( 'Help & Feature Request', TABLESOME_DOMAIN ),
        ) );
        do_action( 'tablesome_fs_loaded' );
    }

    function tablesome_is_local_freemius_site() : bool {
        if ( function_exists( 'wp_get_environment_type' ) && wp_get_environment_type() === 'local' ) {
            return true;
        }
        // Use the configured site URL so a proxy's request address cannot mark a public site as local.
        $host = strtolower( rtrim( (string) wp_parse_url( get_site_url(), PHP_URL_HOST ), '.' ) );
        return in_array( $host, array('localhost', '127.0.0.1', '[::1]'), true ) || preg_match( '/\\.(?:localhost|local|test|ddev\\.site|invalid)$/D', $host ) === 1;
    }

    function tablesome_fs_support_forum_url(  $wp_support_url  ) {
        return 'https://wordpress.org/support/plugin/tablesome/';
    }

}