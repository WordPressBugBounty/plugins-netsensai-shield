<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Apply HSTS Header.
 *
 * Preserve the one-time legacy HSTS migration decision.
 *
 * @return void
 */
function ns_shield_legacy_hsts_value_is_enabled( $value ) {
    return true === $value || 1 === $value || '1' === $value;
}

/**
 * Check whether the one-time legacy HSTS migration has completed.
 *
 * @return bool
 */
function ns_shield_legacy_hsts_migration_is_completed() {
    return ns_shield_legacy_hsts_value_is_enabled( get_option( 'ns_shield_legacy_hsts_migration_completed', false ) );
}

/**
 * Check whether the saved legacy HSTS decision is active.
 *
 * @return bool
 */
function ns_shield_legacy_hsts_is_enabled() {
    $legacy_value = get_option( 'ns_shield_legacy_hsts_active', false );

    return ns_shield_legacy_hsts_value_is_enabled( $legacy_value );
}

/**
 * Migrate former HSTS settings exactly once without re-enabling HSTS later.
 *
 * @return bool Whether this call performed the migration.
 */
function ns_shield_migrate_legacy_hsts() {
    if ( ns_shield_legacy_hsts_migration_is_completed() ) {
        return false;
    }

    $was_hsts_enabled = ns_shield_legacy_hsts_value_is_enabled( get_option( 'ns_shield_hsts', false ) );
    $were_security_headers_enabled = ns_shield_legacy_hsts_value_is_enabled( get_option( 'ns_shield_security_headers', false ) );

    update_option( 'ns_shield_legacy_hsts_active', $was_hsts_enabled || $were_security_headers_enabled, false );
    update_option( 'ns_shield_legacy_hsts_migration_completed', true, false );
    update_option( 'ns_shield_installed_version', NS_SHIELD_VERSION, false );

    return true;
}
add_action( 'plugins_loaded', 'ns_shield_migrate_legacy_hsts', 1 );

/**
 * Preserve HSTS only for legacy configurations during the Free-version migration.
 *
 * @return void
 */
function ns_shield_apply_hsts_header() {
    if ( is_ssl() && ns_shield_legacy_hsts_is_enabled() ) {
        header( 'Strict-Transport-Security: max-age=31536000; includeSubDomains; preload' );
    }
}
add_action( 'send_headers', 'ns_shield_apply_hsts_header' );

/**
 * Warn administrators that their legacy HSTS configuration remains active.
 *
 * @return void
 */
function ns_shield_legacy_hsts_admin_notice() {
    if ( ! current_user_can( 'manage_options' ) || ! ns_shield_legacy_hsts_is_enabled() ) {
        return;
    }

    if ( ! function_exists( 'get_current_screen' ) ) {
        return;
    }

    $screen = get_current_screen();

    if ( ! $screen || 'settings_page_secure-options' !== $screen->id ) {
        return;
    }

    echo '<div class="notice notice-warning"><p>' . esc_html__( 'A legacy HSTS configuration with includeSubDomains and preload is still active. The header is temporarily preserved to avoid disrupting the website. Move this advanced HSTS configuration to the web server, Cloudflare, or a managed solution before disabling it.', 'netsensai-shield' ) . '</p></div>';
}
add_action( 'admin_notices', 'ns_shield_legacy_hsts_admin_notice' );
