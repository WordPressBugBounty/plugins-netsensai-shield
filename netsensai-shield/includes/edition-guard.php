<?php
/**
 * Free edition pre-bootstrap arbitration. No functional modules are loaded here.
 *
 * @package NetsensaiShield
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/edition-lock.php';

/** Collect only product activation entries, paging through this network. */
function ns_shield_free_edition_state( $fresh = false ) {
    global $wpdb;
    if ( ! function_exists( 'get_plugins' ) ) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $catalog = array();
    foreach ( get_plugins() as $file => $headers ) {
        if ( 'netsensai-shield' === $headers['TextDomain'] ) {
            $catalog[ $file ] = 'free';
        } elseif ( 'netsensai-shield-pro' === $headers['TextDomain'] ) {
            $catalog[ $file ] = 'pro';
        }
    }
    $catalog[ plugin_basename( NETSENSAI_SHIELD_FREE_FILE ) ] = 'free';
    $state = array( 'network' => array(), 'sites' => array(), 'winner' => '', 'conflict' => false );
    $network = is_multisite() ? (array) get_site_option( 'active_sitewide_plugins', array() ) : array();
    if ( $fresh && is_multisite() ) {
        $network = (array) maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key = 'active_sitewide_plugins'", get_current_network_id() ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reviewed (K1): fresh read past caches for the activation fence.
        if ( $wpdb->last_error ) { throw new RuntimeException( 'Activation state unavailable' ); }
    }
    foreach ( $network as $file => $timestamp ) {
        if ( isset( $catalog[ $file ] ) ) {
            $state['network'][ $file ] = $catalog[ $file ];
        }
    }
    $offset = 0;
    do {
        $ids = is_multisite() ? get_sites( array( 'network_id' => get_current_network_id(), 'fields' => 'ids', 'number' => 100, 'offset' => $offset ) ) : array( get_current_blog_id() );
        if ( $fresh && is_multisite() ) {
            $ids = $wpdb->get_col( $wpdb->prepare( "SELECT blog_id FROM {$wpdb->blogs} WHERE site_id = %d ORDER BY blog_id LIMIT 100 OFFSET %d", get_current_network_id(), $offset ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reviewed (K1): fresh read past caches for the activation fence.
            if ( $wpdb->last_error ) { throw new RuntimeException( 'Network state unavailable' ); }
        }
        foreach ( $ids as $id ) {
            $active = is_multisite() ? get_blog_option( $id, 'active_plugins', array() ) : get_option( 'active_plugins', array() );
            if ( $fresh ) {
                $table = $wpdb->get_blog_prefix( $id ) . 'options';
                $active = maybe_unserialize( $wpdb->get_var( "SELECT option_value FROM $table WHERE option_name = 'active_plugins'" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Reviewed (K1): fresh read past caches; $table is the $wpdb prefix of a site id from the blogs table.
                if ( $wpdb->last_error ) { throw new RuntimeException( 'Site state unavailable' ); }
            }
            foreach ( (array) $active as $file ) {
                if ( isset( $catalog[ $file ] ) && ! isset( $network[ $file ] ) ) {
                    $state['sites'][ $id ][ $file ] = $catalog[ $file ];
                }
            }
        }
        $offset += 100;
    } while ( is_multisite() && 100 === count( $ids ) );
    $present = array_values( $state['network'] );
    foreach ( $state['sites'] as $entries ) {
        $present = array_merge( $present, array_values( $entries ) );
    }
    $state['conflict'] = in_array( 'free', $present, true ) && in_array( 'pro', $present, true );
    $priority = $state['network'] ? array_values( $state['network'] ) : $present;
    $state['winner'] = in_array( 'pro', $priority, true ) ? 'pro' : ( in_array( 'free', $priority, true ) ? 'free' : '' );
    return $state;
}

/** Check the edition's fixed runtime files before any shared code is parsed. */
function ns_shield_free_edition_files_complete() {
    $files = array(
        'includes/2fa/account.php',
        'includes/2fa/admin.php',
        'includes/2fa/cli.php',
        'includes/2fa/crypto.php',
        'includes/2fa/import.php',
        'includes/2fa/loader.php',
        'includes/2fa/login.php',
        'includes/2fa/policy.php',
        'includes/2fa/providers.php',
        'includes/2fa/store.php',
        'includes/2fa/totp.php',
        'includes/2fa/users.php',
        'includes/apply_hsts_header.php',
        'includes/apply_security_headers.php',
        'includes/disable_app_passwords.php',
        'includes/disable_default_admin.php',
        'includes/disable_directory_indexing.php',
        'includes/disable_file_editor.php',
        'includes/disable_username_enumeration.php',
        'includes/disable_wp_api_json.php',
        'includes/disable_xml_rpc.php',
        'includes/integrations/class-ns-shield-cache-integrator.php',
        'includes/integrations/login-url-email.php',
        'includes/integrations/login-url-guard.php',
        'includes/integrations/override-plugin-modal.php',
        'includes/integrations/promo-banner.php',
        'includes/integrations/promo.php',
        'includes/integrations/suppress_site_health_error.php',
        'includes/integrations/w3-total-cache.php',
        'includes/login_url_functions.php',
    );
    foreach ( $files as $file ) {
        if ( ! is_readable( dirname( NETSENSAI_SHIELD_FREE_FILE ) . '/' . $file ) ) {
            return false;
        }
    }
    return true;
}

/** A normal activation must fail before Core persists the second edition. */
function ns_shield_free_edition_refuse( $reason = 'conflict' ) {
    $message = 'database' === $reason
        ? __( 'Netsensai Shield requires a MySQL or MariaDB database. This database does not support the named locks (GET_LOCK) Shield uses to protect its settings, so the plugin was not activated.', 'netsensai-shield' )
        : __( 'Netsensai Shield Free and PRO cannot be active together. Deactivate the currently active edition before activating this edition.', 'netsensai-shield' );
    if ( defined( 'WP_CLI' ) && WP_CLI ) {
        WP_CLI::error( $message );
    }
    if ( ! headers_sent() ) {
        header_remove( 'Location' );
    }
    wp_die( esc_html( $message ), esc_html__( 'Plugin activation blocked', 'netsensai-shield' ), array( 'response' => 409, 'back_link' => true ) );
}

/** Recheck the authoritative network-wide activation argument as well. */
function ns_shield_free_edition_activation_preflight( $network_wide ) {
    Netsensai_Shield_Edition_Lock::acquire();
    $state = ns_shield_free_edition_state( true );
    $entries = array_values( $state['network'] );
    foreach ( $state['sites'] as $site ) {
        $entries = array_merge( $entries, array_values( $site ) );
    }
    if ( in_array( 'pro', $entries, true ) || defined( 'NETSENSAI_SHIELD_PRO_BOOTED' ) ) {
        ns_shield_free_edition_refuse();
    }
}

/** Defer CLI translations until Core has completed its bootstrap. */
function ns_shield_free_edition_skip() {
    if ( defined( 'WP_CLI' ) && WP_CLI ) {
        WP_CLI::add_hook( 'after_wp_load', static function () {
            WP_CLI::warning( __( 'Netsensai Shield Free was not loaded to prevent an edition conflict. Resolve the conflict in the plugin administration screen.', 'netsensai-shield' ) );
        } );
    }
    return false;
}

/** Choose an edition before parsing any shared declarations. */
function ns_shield_free_edition_bootstrap_allowed() {
    Netsensai_Shield_Edition_Lock::register( 'ns_shield_free_edition_state', 'ns_shield_free_edition_refuse' );
    add_action( 'admin_notices', 'ns_shield_free_edition_notice' );
    add_action( 'network_admin_notices', 'ns_shield_free_edition_notice' );
    add_action( 'admin_init', 'ns_shield_free_edition_repair' );
    add_action( 'activate_' . plugin_basename( NETSENSAI_SHIELD_FREE_FILE ), 'ns_shield_free_edition_activation_preflight', 0, 1 );
    if ( defined( 'WP_SANDBOX_SCRAPING' ) && WP_SANDBOX_SCRAPING ) {
        // All sites are checked for local activations too: isolation is not supported.
        ns_shield_free_edition_activation_preflight( false );
    }
    $state = ns_shield_free_edition_state();
    if ( defined( 'NETSENSAI_SHIELD_PRO_BOOTED' ) ) {
        return ns_shield_free_edition_skip();
    }
    if ( $state['conflict'] ) {
        // A historical main cannot be made safe by a guard in the other product.
        // Yield to it regardless of load order, rather than trigger redeclaration.
        $other_files = array();
        foreach ( $state['network'] as $file => $edition ) {
            if ( 'pro' === $edition ) {
                $other_files[] = $file;
            }
        }
        foreach ( $state['sites'] as $entries ) {
            foreach ( $entries as $file => $edition ) {
                if ( 'pro' === $edition ) {
                    $other_files[] = $file;
                }
            }
        }
        foreach ( array_unique( $other_files ) as $file ) {
            $main = WP_PLUGIN_DIR . '/' . $file;
            if ( ! is_readable( $main ) ) {
                return ns_shield_free_edition_skip();
            }
            $headers = get_file_data( $main, array( 'guard' => 'Netsensai Edition Guard' ) );
            if ( '1' !== $headers['guard'] ) {
                return ns_shield_free_edition_skip();
            }
        }
        if ( 'free' !== $state['winner'] ) {
            return ns_shield_free_edition_skip();
        }
    }
    // Also tolerate already-loaded legacy code without a marker.
    if ( function_exists( 'ns_shield_fix_admin_title' ) ) {
        return ns_shield_free_edition_skip();
    }
    return true;
}

/** Only one of the two unique helpers owns the administration controls. */
function ns_shield_free_edition_ui_owner() {
    $state = ns_shield_free_edition_state();
    return 'free' === $state['winner'] || ! function_exists( 'ns_shield_pro_edition_state' );
}

/** A remote site's helper need not be loaded to verify a coordinated install. */
function ns_shield_free_edition_repair_safe( $state ) {
    $files = array_keys( $state['network'] );
    foreach ( $state['sites'] as $entries ) {
        $files = array_merge( $files, array_keys( $entries ) );
    }
    foreach ( array_unique( $files ) as $file ) {
        $main = WP_PLUGIN_DIR . '/' . $file;
        if ( ! is_readable( $main ) || ! is_readable( dirname( $main ) . '/includes/edition-guard.php' ) || ! is_readable( dirname( $main ) . '/bootstrap.php' ) ) {
            return false;
        }
        $headers = get_file_data( $main, array( 'guard' => 'Netsensai Edition Guard' ) );
        if ( '1' !== $headers['guard'] ) {
            return false;
        }
    }
    return true;
}

/** Explicit, nonce-protected, one-time repair; never runs on the frontend. */
function ns_shield_free_edition_repair() {
    if ( ! is_admin() || ! ns_shield_free_edition_ui_owner() ) {
        return;
    }
    $capability = is_multisite() ? 'manage_network_plugins' : 'activate_plugins';
    if ( ! current_user_can( $capability ) || ( is_multisite() && ! is_network_admin() ) ) {
        return;
    }
    if ( ! isset( $_GET['ns_shield_free_repair'] ) ) {
        return;
    }
    if ( ! isset( $_REQUEST['_wpnonce'] ) || ! is_string( $_REQUEST['_wpnonce'] ) ) {
        wp_die( esc_html__( 'Invalid edition conflict request. Refresh this page and try again.', 'netsensai-shield' ), '', array( 'response' => 403 ) );
    }
    check_admin_referer( 'ns_shield_free_edition_repair' );
    Netsensai_Shield_Edition_Lock::acquire();
    $state = ns_shield_free_edition_state( true );
    if ( ! $state['conflict'] ) {
        return;
    }
    // Do not guess a repair scope when a historical product has no guard.
    if ( ! ns_shield_free_edition_repair_safe( $state ) ) {
        return;
    }
    $key = 'netsensai_shield_edition_guard_repair_v1';
    $fingerprint = hash( 'sha256', wp_json_encode( $state ) );
    $record = array( 'fingerprint' => $fingerprint, 'status' => 'started', 'winner' => $state['winner'] );
    // The connection lock serializes repair; interrupted work can be retried.
    if ( is_multisite() ) {
        update_site_option( $key, $record );
    } else {
        update_option( $key, $record, false );
    }
    $stored = is_multisite() ? get_site_option( $key ) : get_option( $key );
    if ( $record !== $stored ) {
        return;
    }
    foreach ( $state['network'] as $file => $edition ) {
        if ( $edition !== $state['winner'] ) {
            // Silent skips callbacks from code which deliberately never booted.
            deactivate_plugins( $file, true, true );
        }
    }
    foreach ( $state['sites'] as $id => $entries ) {
        if ( is_multisite() ) {
            switch_to_blog( $id );
        }
        foreach ( $entries as $file => $edition ) {
            if ( $edition !== $state['winner'] ) {
                deactivate_plugins( $file, true, false );
            }
        }
        if ( is_multisite() ) {
            restore_current_blog();
        }
    }
    $after = ns_shield_free_edition_state( true );
    $record['status'] = $after['conflict'] ? 'incomplete' : 'completed';
    if ( is_multisite() ) {
        update_site_option( $key, $record );
    } else {
        update_option( $key, $record, false );
    }
}

/** Safe diagnostics with an explicit repair action, not a deactivation loop. */
function ns_shield_free_edition_notice() {
    if ( ! ns_shield_free_edition_ui_owner() ) {
        return;
    }
    $capability = is_multisite() ? 'manage_network_plugins' : 'activate_plugins';
    if ( ! current_user_can( $capability ) || ( is_multisite() && ! is_network_admin() ) ) {
        return;
    }
    $state = ns_shield_free_edition_state();
    if ( $state['conflict'] ) {
        echo '<div class="notice notice-error"><p>' . esc_html__( 'Netsensai Shield Free and PRO are both marked active. Only one edition can run. Resolve this conflict before switching editions. No settings have been removed.', 'netsensai-shield' ) . '</p>';
        echo '<p>' . esc_html__( 'If the conflict remains, manually deactivate the edition without priority on the Plugins screen.', 'netsensai-shield' ) . '</p>';
        if ( ns_shield_free_edition_repair_safe( $state ) ) {
            $priority = 'pro' === $state['winner'] ? __( 'PRO has priority in this configuration. Resolving the conflict will deactivate Free without removing its settings.', 'netsensai-shield' ) : __( 'Free is active network-wide and has priority. Resolving the conflict will deactivate PRO without removing its settings.', 'netsensai-shield' );
            echo '<p>' . esc_html( $priority ) . '</p>';
            $url = is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' );
            $url = wp_nonce_url( add_query_arg( 'ns_shield_free_repair', '1', $url ), 'ns_shield_free_edition_repair' );
            echo '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Deactivate the edition without priority', 'netsensai-shield' ) . '</a></p>';
        } else {
            echo '<p>' . esc_html__( 'A historical or incomplete edition is installed. Deactivate the unwanted edition manually, then reinstall or update both editions before switching between them.', 'netsensai-shield' ) . '</p>';
        }
        echo '</div>';
        return;
    }
    $record = is_multisite() ? get_site_option( 'netsensai_shield_edition_guard_repair_v1' ) : get_option( 'netsensai_shield_edition_guard_repair_v1' );
    if ( is_array( $record ) && isset( $record['status'], $record['winner'] ) && 'completed' === $record['status'] ) {
        $message = 'pro' === $record['winner'] ? __( 'Netsensai Shield Free was deactivated to resolve an edition conflict. PRO remains active. All settings were preserved.', 'netsensai-shield' ) : __( 'Netsensai Shield PRO was deactivated to resolve an edition conflict. Free remains active. All settings were preserved.', 'netsensai-shield' );
        echo '<div class="notice notice-warning"><p>' . esc_html( $message ) . '</p></div>';
    }
}
