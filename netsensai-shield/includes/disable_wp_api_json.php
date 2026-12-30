<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** Restrict anonymous REST access while preserving Core/plugin authorization. */
function ns_shield_disable_wp_api_json() {
    if ( ! in_array( get_option( 'ns_shield_wp_api_json', false ), array( true, 1, '1' ), true ) ) { return; }
    add_filter( 'rest_authentication_errors', 'ns_shield_rest_restriction', 99 );
}
function ns_shield_rest_restriction( $result ) {
    if ( null !== $result || is_user_logged_in() ) { return $result; }
    $path = (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Reviewed (K1): only the parsed path/query is compared, in the same form WordPress routes it; sanitizing would change matching.
    $prefix = (string) wp_parse_url( rest_url(), PHP_URL_PATH );
    $prefix = rtrim( $prefix, '/' );
    if ( isset( $_GET['rest_route'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reviewed (K1): public REST routing, no state change.
        if ( ! is_string( $_GET['rest_route'] ) ) { return new WP_Error( 'rest_invalid_route', 'Invalid REST route.', array( 'status' => 400 ) ); } // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reviewed (K1): public REST routing, no state change.
        $path = $prefix . '/' . ltrim( wp_unslash( $_GET['rest_route'] ), '/' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reviewed (K1): route compared against the allow-list exactly as WordPress resolves it.
    }
    // K10C (C1): core routes by the rest_route query var, where a POST field wins over the URL, and matches routes case-insensitively.
    $route = ns_shield_rest_dispatched_route();
    if ( null !== $route ) { $path = $prefix . '/' . ltrim( $route, '/' ); }
    $path = strtolower( $path );
    // Existing EDD integration plus registered storefront/form namespaces; their permissions still apply.
    $namespaces = apply_filters( 'ns_shield_public_rest_namespaces', array( 'edd', 'wc/store', 'contact-form-7', 'wp-site-health' ) );
    foreach ( $namespaces as $namespace ) {
        $allowed = strtolower( $prefix . '/' . trim( (string) $namespace, '/' ) );
        if ( $path === $allowed || 0 === strpos( $path, $allowed . '/' ) ) { return $result; }
    }
    return new WP_Error( 'rest_not_logged_in', __( 'You must be logged in to access this endpoint.', 'netsensai-shield' ), array( 'status' => 401 ) );
}
/** The route WP_REST_Server is about to serve (rest_api_loaded passes this query var), or null outside a REST request. */
function ns_shield_rest_dispatched_route() {
    $route = isset( $GLOBALS['wp'] ) && is_object( $GLOBALS['wp'] ) ? ( $GLOBALS['wp']->query_vars['rest_route'] ?? null ) : null;
    return is_string( $route ) ? untrailingslashit( $route ) : null;
}
add_action( 'rest_api_init', 'ns_shield_disable_wp_api_json' );
