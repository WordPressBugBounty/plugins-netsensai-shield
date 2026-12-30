<?php
/** Explicit opt-in erasure. Default uninstall preserves settings and acquired rights. */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) { exit; }
function ns_shield_run_uninstall_cleanup() {
    global $wpdb;
    $other = 'netsensai-shield-pro/netsensai-shield.php' === WP_UNINSTALL_PLUGIN ? 'netsensai-shield/netsensai-shield.php' : 'netsensai-shield-pro/netsensai-shield.php';
    $ids = array( get_current_blog_id() );
    if ( is_multisite() ) {
        $ids = array(); $offset = 0;
        do { $page = get_sites( array( 'fields' => 'ids', 'number' => 100, 'offset' => $offset ) ); $ids = array_merge( $ids, $page ); $offset += 100; } while ( count( $page ) === 100 );
    }
    $erase_shared = true;
    foreach ( $ids as $id ) {
        if ( is_multisite() ) { switch_to_blog( $id ); }
        $network = is_multisite() ? get_network_option( get_site( $id )->network_id, 'active_sitewide_plugins', array() ) : array();
        $active = in_array( $other, (array) get_option( 'active_plugins', array() ), true ) || isset( $network[ $other ] );
        $erase_shared = $erase_shared && 1 === (int) get_option( 'ns_shield_delete_data_on_uninstall', 0 );
        if ( is_multisite() ) { restore_current_blog(); }
        if ( $active ) { return true; }
    }
    if ( ! is_multisite() ) {
        require_once __DIR__ . '/includes/htaccess.php';
        if ( is_file( ABSPATH . '.htaccess' ) && ! ns_shield_remove_apache_sections() ) { return false; }
    }
    // Shared user preferences are erased only if every site opted in.
    if ( $erase_shared ) {
        do {
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT umeta_id,user_id FROM {$wpdb->usermeta} WHERE meta_key LIKE %s OR meta_key LIKE %s LIMIT 100", $wpdb->esc_like( 'ns_shield_' ) . '%', $wpdb->esc_like( '_ns_shield_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall removes only this plugin's own data, once.
            if ( $wpdb->last_error ) { return false; }
            foreach ( $rows as $row ) { if ( ! delete_metadata_by_mid( 'user', $row->umeta_id ) ) { return false; } }
        } while ( count( $rows ) === 100 );
        // Built-in 2FA tables are network-wide; removing them turns 2FA off for every user.
        foreach ( array( 'users', 'tokens', 'log' ) as $table ) { if ( false === $wpdb->query( 'DROP TABLE IF EXISTS `' . $wpdb->base_prefix . 'nss_2fa_' . $table . '`' ) ) { return false; } } // phpcs:ignore PluginCheck.Security.DirectDB,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Table name is built from the fixed prefix and a fixed list; identifiers cannot be placeholders before WP 6.2.
        foreach ( array( 'ns_shield_2fa_db', 'ns_shield_2fa_policy', 'ns_shield_2fa_last_import' ) as $name ) { delete_site_option( $name ); }
        if ( is_multisite() ) { // Network transients of 2FA (rate limits of administrator operations) live in sitemeta (K10E, D3).
            $keys = $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s OR meta_key LIKE %s", $wpdb->esc_like( '_site_transient_nss_2fa_' ) . '%', $wpdb->esc_like( '_site_transient_timeout_nss_2fa_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall removes only this plugin's own data, once.
            if ( $wpdb->last_error ) { return false; }
            foreach ( $keys as $key ) { delete_site_option( $key ); }
        }
    }
    foreach ( $ids as $id ) {
        if ( is_multisite() ) { switch_to_blog( $id ); }
        try {
            foreach ( array( 'puc_cron_check_updates-netsensai-shield-pro/netsensai-shield.php', 'puc_cron_check_updates-netsensai-shield-pro', 'ns_shield_cloud_send', 'ns_shield_data_cleanup', 'ns_shield_plugins_daily' ) as $hook ) { wp_clear_scheduled_hook( $hook ); }
            if ( 1 !== (int) get_option( 'ns_shield_delete_data_on_uninstall', 0 ) ) { continue; }
            foreach ( array( 'ns_shield_modal_state', 'ns_shield_login_hits' ) as $suffix ) {
            $table = $wpdb->prefix . $suffix;
            if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $table ) || false === $wpdb->query( "DROP TABLE IF EXISTS `$table`" ) ) { return false; } // phpcs:ignore PluginCheck.Security.DirectDB,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- $table is the validated own table name (regex above); identifiers cannot be placeholders before WP 6.2.
            }
            // Options, and the plugin's transients: their rows carry a _transient_ / _site_transient_ prefix that 'ns_shield_%' alone misses (K10E, D3).
            $like = array(); foreach ( array( '', '_transient_', '_transient_timeout_', '_site_transient_', '_site_transient_timeout_' ) as $pre ) { foreach ( array( 'ns_shield_', 'nss_2fa_' ) as $own ) { if ( '' !== $pre || 'ns_shield_' === $own ) { $like[] = $wpdb->esc_like( $pre . $own ) . '%'; } } }
            $names = array();
            foreach ( $like as $pattern ) {
                $names = array_merge( $names, $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name<>%s", $pattern, 'ns_shield_delete_data_on_uninstall' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Runs once, during removal of the plugin; there is nothing to cache.
                if ( $wpdb->last_error ) { return false; }
            }
            $names = array_merge( $names, array( 'netsensai_license_status', 'netsensai_license_key', 'netsensai_encryption_key', 'netsensai_shield_guard_owner_v1', 'external_updates-netsensai-shield-pro/netsensai-shield.php' ) );
            foreach ( $names as $name ) {
                delete_option( $name );
                if ( $wpdb->last_error ) { return false; }
            }
            // Keep the retry/consent flag until every owned deletion succeeded.
            delete_option( 'ns_shield_delete_data_on_uninstall' );
            if ( $wpdb->last_error ) { return false; }
        } finally { if ( is_multisite() ) { restore_current_blog(); } }
    }
    return true;
}
if ( ! ns_shield_run_uninstall_cleanup() ) {
    wp_die( esc_html__( 'NETSENSAI SHIELD: cleanup did not complete. Data was retained for a retry; check database and file permissions.', 'netsensai-shield' ), '', array( 'response' => 500 ) );
}
