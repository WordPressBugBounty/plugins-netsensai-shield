<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Normalize the username-enumeration protection option without enabling it by default.
 *
 * @param mixed $value Setting value.
 * @return bool
 */
function ns_shield_sanitize_username_protection( $value ) {
    return true === $value || 1 === $value || '1' === $value;
}

/**
 * Check whether the username-enumeration protection option is explicitly enabled.
 *
 * @return bool
 */
function ns_shield_username_protection_is_enabled() {
    $value = get_option( 'ns_shield_username_protection', false );

    return true === $value || 1 === $value || '1' === $value;
}

/**
 * Check whether an anonymous request is protected by this module.
 *
 * @return bool
 */
function ns_shield_username_protection_applies_to_request() {
    return ns_shield_username_protection_is_enabled() && ! is_user_logged_in();
}

/**
 * Detect author archive requests, including numeric author query parameters.
 *
 * @return bool
 */
function ns_shield_username_protection_is_author_request() {
    if ( is_author() ) {
        return true;
    }

    if ( '' !== (string) get_query_var( 'author', '' ) || '' !== (string) get_query_var( 'author_name', '' ) ) {
        return true;
    }

    return false;
}

/**
 * Mark anonymous author-enumeration requests as indistinguishable 404 responses.
 *
 * @return void
 */
function ns_shield_username_protection_block_author_request() {
    if ( ! ns_shield_username_protection_applies_to_request() || ! ns_shield_username_protection_is_author_request() ) {
        return;
    }

    global $wp_query;

    if ( $wp_query instanceof WP_Query ) {
        $wp_query->set_404();

        // WP_Query preserves is_feed in set_404(); clear it so the theme's 404 template is used.
        $wp_query->is_feed = false;
    }

    status_header( 404 );
    nocache_headers();
}
add_action( 'template_redirect', 'ns_shield_username_protection_block_author_request', 0 );

/**
 * Suppress only canonical redirects for requests covered by this module.
 *
 * @param string|false $redirect_url Redirect URL.
 * @param string       $requested_url Requested URL.
 * @return string|false
 */
function ns_shield_username_protection_block_author_canonical_redirect( $redirect_url, $requested_url ) {
    if ( ns_shield_username_protection_applies_to_request() && ns_shield_username_protection_is_author_request() ) {
        return false;
    }

    return $redirect_url;
}
add_filter( 'redirect_canonical', 'ns_shield_username_protection_block_author_canonical_redirect', 0, 2 );

/**
 * Get the normalized REST route from either REST URL format.
 *
 * @return string
 */
function ns_shield_username_protection_get_rest_route() {
    global $wp;

    $route = isset( $wp->query_vars['rest_route'] ) ? $wp->query_vars['rest_route'] : '';

    return is_string( $route ) ? '/' . ltrim( $route, '/' ) : '';
}

/**
 * Block only anonymous WordPress REST user-list and numeric user-detail routes.
 *
 * @param WP_Error|bool|null $result Authentication result.
 * @return WP_Error|bool|null
 */
function ns_shield_username_protection_rest_users_not_found( $result ) {
    if ( ! ns_shield_username_protection_applies_to_request() ) {
        return $result;
    }

    $route = ns_shield_username_protection_get_rest_route();

    if ( 1 === preg_match( '#^/wp/v2/users(?:/[0-9]+)?/?$#', $route ) ) {
        return new WP_Error(
            'ns_shield_username_protection_not_found',
            __( 'Not found.', 'netsensai-shield' ),
            array( 'status' => 404 )
        );
    }

    return $result;
}
add_filter( 'rest_authentication_errors', 'ns_shield_username_protection_rest_users_not_found', 20 );
