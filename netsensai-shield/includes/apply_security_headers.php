<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Apply security headers.
 *
 * This function applies several HTTP security headers to enhance site protection if the
 * 'ns_shield_security_headers' option is enabled. The following headers are applied:
 * - X-Frame-Options: SAMEORIGIN
 * - X-Content-Type-Options: nosniff
 * - Referrer-Policy: strict-origin-when-cross-origin
 * - Permissions-Policy: geolocation=(self), microphone=()
 * - Strict-Transport-Security: max-age=31536000 (HTTPS only)
 *
 * @return void
 */
function ns_shield_security_headers_are_enabled() {
    $security_headers_value = get_option( 'ns_shield_security_headers' );

    return true === $security_headers_value || 1 === $security_headers_value || '1' === $security_headers_value;
}

/**
 * Apply the Referrer-Policy header once per request.
 *
 * @return void
 */
function ns_shield_apply_referrer_policy() {
    static $referrer_policy_sent = false;

    if ( $referrer_policy_sent || ! ns_shield_security_headers_are_enabled() ) {
        return;
    }

    header( 'Referrer-Policy: strict-origin-when-cross-origin' );
    $referrer_policy_sent = true;
}

function ns_shield_apply_security_headers() {
    if ( ns_shield_security_headers_are_enabled() ) {
        header( "X-Frame-Options: SAMEORIGIN" );
        header( "X-Content-Type-Options: nosniff" );
        ns_shield_apply_referrer_policy();
        header( "Permissions-Policy: geolocation=(self), microphone=()" );

        // Legacy HSTS is more restrictive and must remain the only HSTS header when active.
        if ( is_ssl() && ! ns_shield_legacy_hsts_is_enabled() ) {
            header( 'Strict-Transport-Security: max-age=31536000' );
        }
    }
}
add_action( 'send_headers', 'ns_shield_apply_security_headers' );
add_action( 'rest_pre_serve_request', 'ns_shield_apply_referrer_policy', 0 );
?>
