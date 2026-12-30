<?php
/** Shared input validation; runtime must remain recoverable on plain permalinks. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
function ns_shield_valid_login_slug( $value ) {
    if ( ! is_string( $value ) ) { return false; }
    $slug = trim( $value, '/' ); // Preserve the original /slug/ field format.
    if ( ! preg_match( '/^[a-z0-9][a-z0-9-]{0,79}$/D', $slug ) || in_array( $slug, array( 'admin', 'login', 'wp-login', 'wp-admin', 'wp-json', 'wp-content', 'wp-includes', 'feed', 'search', 'author', 'category', 'tag', 'robots', 'sitemap', 'index' ), true ) ) { return false; }
    if ( file_exists( ABSPATH . $slug ) || get_page_by_path( $slug, OBJECT, get_post_types( array( 'public' => true ) ) ) ) { return false; }
    global $wp_rewrite;
    foreach ( (array) $wp_rewrite->extra_rules_top as $rule => $target ) {
        if ( 'index.php?ns_shield_custom_login=1' !== $target && @preg_match( '~' . str_replace( '~', '\\~', $rule ) . '~', $slug ) ) { return false; }
    }
    return true;
}
function ns_shield_validate_setting( $value, $option ) {
    $slug = 'ns_shield_login_url' === $option;
    $valid = $slug ? ns_shield_valid_login_slug( $value ) : in_array( $value, array( null, false, true, 0, 1, '0', '1', '' ), true );
    if ( ! $valid ) {
        add_settings_error( 'ns_shield_options_group', 'ns_shield_invalid_' . $option, __( 'Invalid value or an occupied login path. The previous setting was kept.', 'netsensai-shield' ) );
        return get_option( $option, $slug ? 'mysecurelogin' : 0 );
    }
    return $slug ? $value : (int) ( true === $value || 1 === $value || '1' === $value );
}
foreach ( array( 'ns_shield_login_url', 'ns_shield_login_url_enabled', 'ns_shield_wp_api_json', 'ns_shield_xml_rpc', 'ns_shield_file_editor', 'ns_shield_app_passwords', 'ns_shield_security_headers', 'ns_shield_directory_indexing', 'ns_shield_default_admin', 'ns_shield_hsts', 'ns_shield_debug', 'ns_shield_csp_header_light', 'ns_shield_csp_header_hard', 'ns_shield_csp_light', 'ns_shield_username_protection', 'ns_shield_preload_domain', 'ns_shield_delete_data_on_uninstall' ) as $ns_shield_option ) {
    add_filter( 'sanitize_option_' . $ns_shield_option, 'ns_shield_validate_setting', 5, 2 );
}
function ns_shield_login_configuration_notice() {
    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    if ( $screen && 'settings_page_secure-options' === $screen->id && current_user_can( 'manage_options' ) && get_option( 'ns_shield_login_url_enabled' ) && ! get_option( 'permalink_structure' ) ) {
        echo '<div class="notice notice-error"><p>' . esc_html__( 'The custom login URL requires pretty permalinks. Until they are configured, the standard WordPress login remains available.', 'netsensai-shield' ) . '</p></div>';
    }
}
add_action( 'admin_notices', 'ns_shield_login_configuration_notice' );
