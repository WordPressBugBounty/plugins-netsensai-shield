<?php
/**
 * Limit of failed sign-ins (Free and PRO, on by default). C3 of the K10C audit.
 * An address is blocked for the rest of a 15-minute window after 20 failures; one username from one address after 5.
 * A username alone is never a key, so nobody can lock the administrator out from somewhere else. Nothing is blocked for good.
 * Covered: every wp_authenticate() call (wp-login.php, the custom login address, XML-RPC including system.multicall) and
 * Application Passwords. Wrong 2FA codes are counted only by the 2FA lock (5/5), never here.
 * Recovery: the switch in the panel, `wp shield login-limit clear`, or define( 'NS_SHIELD_LOGIN_LIMIT_OFF', true ) in wp-config.php.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'NS_SHIELD_LOGIN_LIMIT_WINDOW', 900 );
define( 'NS_SHIELD_LOGIN_LIMIT_SOURCE', 20 );
define( 'NS_SHIELD_LOGIN_LIMIT_PAIR', 5 );

/* =====================================================================
   Pure helpers: no WordPress calls (the unit test loads this file with stubs)
   ===================================================================== */

/** Binary address (an IPv4-mapped IPv6 address becomes IPv4), '' if not an address. */
function ns_shield_ll_ip_bin( $ip ) {
    $bin = is_string( $ip ) && false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? @inet_pton( $ip ) : false;
    if ( false === $bin ) { return ''; }
    return 16 === strlen( $bin ) && 0 === strncmp( $bin, "\0\0\0\0\0\0\0\0\0\0\xff\xff", 12 ) ? substr( $bin, 12 ) : $bin;
}

/** One visitor in a counter: IPv4 as it is, IPv6 as its /64 prefix. '' if not an address. */
function ns_shield_ll_ip_key( $ip ) {
    $bin = ns_shield_ll_ip_bin( $ip );
    if ( '' === $bin ) { return ''; }
    return 4 === strlen( $bin ) ? inet_ntop( $bin ) : 'v6:' . bin2hex( substr( $bin, 0, 8 ) );
}

function ns_shield_ll_is_public( $ip ) {
    $bin = ns_shield_ll_ip_bin( $ip );
    return '' !== $bin && false !== filter_var( inet_ntop( $bin ), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
}

/** Address a proxy or CDN reports for the visitor: CF-Connecting-IP, X-Real-IP, then the last entry of X-Forwarded-For (the one the nearest proxy added). '' if none. */
function ns_shield_ll_forwarded( array $server ) {
    foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' ) as $name ) {
        if ( ! isset( $server[ $name ] ) || ! is_string( $server[ $name ] ) || '' === $server[ $name ] ) { continue; }
        $parts = explode( ',', substr( $server[ $name ], 0, 2000 ) );
        $ip = trim( (string) end( $parts ) );
        return '' !== ns_shield_ll_ip_bin( $ip ) ? $ip : '';
    }
    return '';
}

/**
 * Counter identity of the visitor, '' when there is none (then nothing is counted or blocked).
 * $trusted_ip: the address chosen through PRO's trusted proxy list, or null when no list is configured.
 * - No forwarding header: REMOTE_ADDR.
 * - Header and a private or local REMOTE_ADDR: a reverse proxy on the same network; the address it added.
 * - Header and a public REMOTE_ADDR: possibly a CDN that WordPress does not know. The key joins both addresses, so visitors of one
 *   CDN node are not counted together and nobody can fill someone else's counter. A client that forges a changing header on a site
 *   without a proxy gets a new key each time: the limit then stops only bots that do not do that. A trusted proxy list fixes it.
 */
function ns_shield_ll_source( array $server, $trusted_ip = null ) {
    if ( null !== $trusted_ip ) { return ns_shield_ll_ip_key( $trusted_ip ); }
    $remote = isset( $server['REMOTE_ADDR'] ) && is_string( $server['REMOTE_ADDR'] ) ? $server['REMOTE_ADDR'] : '';
    $remote_key = ns_shield_ll_ip_key( $remote );
    if ( '' === $remote_key ) { return ''; }
    $forwarded = ns_shield_ll_forwarded( $server );
    if ( '' === $forwarded ) { return $remote_key; }
    return ns_shield_ll_is_public( $remote ) ? $remote_key . '>' . ns_shield_ll_ip_key( $forwarded ) : ns_shield_ll_ip_key( $forwarded );
}

/** Counter keys of one attempt: the source alone, and the source with the username as typed (case ignored). */
function ns_shield_ll_keys( $source, $username, $salt ) {
    $mac = static function ( $scope, $value ) use ( $salt ) { return $scope . ':' . substr( hash_hmac( 'sha256', $scope . '|' . $value, (string) $salt ), 0, 32 ); };
    $keys = array( 'source' => $mac( 's', $source ) );
    $user = strtolower( trim( (string) $username ) );
    if ( '' !== $user ) { $keys['pair'] = $mac( 'p', $source . '|' . $user ); }
    return $keys;
}

/** Blocked when either counter reached its limit within the window. $hits: key => failures. */
function ns_shield_ll_blocked( array $keys, array $hits ) {
    return (int) ( $hits[ $keys['source'] ] ?? 0 ) >= NS_SHIELD_LOGIN_LIMIT_SOURCE || ( isset( $keys['pair'] ) && (int) ( $hits[ $keys['pair'] ] ?? 0 ) >= NS_SHIELD_LOGIN_LIMIT_PAIR );
}

/** Failures this module must not count: its own refusal, empty fields, and everything of the 2FA engine (its lock counts codes itself). */
function ns_shield_ll_counts_error( $codes ) {
    foreach ( (array) $codes as $code ) {
        if ( in_array( $code, array( 'nss_login_limited', 'empty_username', 'empty_password' ), true ) || 0 === strpos( (string) $code, 'nss_2fa_' ) ) { return false; }
    }
    return true;
}

/* =====================================================================
   Settings
   ===================================================================== */

/** On unless the panel switch was saved off or the recovery constant is set. On by default, also after an update. */
function ns_shield_ll_enabled() {
    return ! ( defined( 'NS_SHIELD_LOGIN_LIMIT_OFF' ) && NS_SHIELD_LOGIN_LIMIT_OFF ) && (bool) get_option( 'ns_shield_login_limit', 1 );
}
add_filter( 'default_option_ns_shield_login_limit', '__return_true' ); // The panel reads get_option( $key, 0 ).

function ns_shield_ll_register_setting() {
    register_setting( 'ns_shield_options_group', 'ns_shield_login_limit', array( 'sanitize_callback' => static function ( $value ) { return (int) ( is_scalar( $value ) && (int) $value > 0 ); } ) );
}
add_action( 'admin_init', 'ns_shield_ll_register_setting' );

/* =====================================================================
   Counters: table ns_shield_login_hits (only HMACs and numbers, one window), created on first use
   ===================================================================== */

function ns_shield_ll_table() {
    global $wpdb;
    $table = $wpdb->prefix . 'ns_shield_login_hits';
    return preg_match( '/^[A-Za-z0-9_]+$/D', $table ) ? $table : '';
}

function ns_shield_ll_ensure_table() {
    global $wpdb;
    if ( '1' === (string) get_option( 'ns_shield_login_db', '' ) ) { return true; }
    $table = ns_shield_ll_table();
    if ( '' === $table ) { return false; }
    $prev = $wpdb->suppress_errors( true );
    $ok = false !== $wpdb->query( "CREATE TABLE IF NOT EXISTS `$table` ( k CHAR(34) NOT NULL, win INT UNSIGNED NOT NULL, hits SMALLINT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (k), KEY win (win) ) " . $wpdb->get_charset_collate() ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB -- $table is the validated own table name; identifiers cannot be placeholders before WP 6.2.
    $wpdb->suppress_errors( $prev );
    if ( $ok ) { update_option( 'ns_shield_login_db', '1', false ); }
    return $ok;
}

/** Failures in the current window per key. A missing table or a database error reads as none: a broken store never locks anyone out. */
function ns_shield_ll_hits( array $keys ) {
    global $wpdb;
    if ( '1' !== (string) get_option( 'ns_shield_login_db', '' ) ) { return array(); }
    $table = ns_shield_ll_table(); $keys = array_values( $keys );
    $prev = $wpdb->suppress_errors( true );
    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT k, hits FROM `$table` WHERE win > %d AND k IN (" . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')', array_merge( array( time() - NS_SHIELD_LOGIN_LIMIT_WINDOW ), $keys ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB -- Own validated table; values only via prepare().
    $wpdb->suppress_errors( $prev );
    $out = array();
    foreach ( (array) $rows as $row ) { $out[ $row->k ] = (int) $row->hits; }
    return $out;
}

/** One more failure for a key, in a fixed window, in one atomic statement (the same upsert as registration protection). */
function ns_shield_ll_hit( $key ) {
    global $wpdb;
    if ( ! ns_shield_ll_ensure_table() ) { return; }
    $table = ns_shield_ll_table(); $now = time(); $from = $now - NS_SHIELD_LOGIN_LIMIT_WINDOW;
    $prev = $wpdb->suppress_errors( true );
    // hits reads the old win, so it is assigned before win.
    $ok = $wpdb->query( $wpdb->prepare( "INSERT INTO `$table` (k,win,hits) VALUES (%s,%d,1) ON DUPLICATE KEY UPDATE hits = IF(win <= %d, 1, LEAST(hits + 1, 65000)), win = IF(win <= %d, %d, win)", $key, $now, $from, $from, $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB -- Own validated table.
    $wpdb->suppress_errors( $prev );
    if ( false === $ok ) { delete_option( 'ns_shield_login_db' ); } // Re-created on the next failure.
}

function ns_shield_ll_forget( $key ) {
    global $wpdb;
    if ( '1' !== (string) get_option( 'ns_shield_login_db', '' ) ) { return; }
    $table = ns_shield_ll_table();
    $prev = $wpdb->suppress_errors( true );
    $wpdb->query( $wpdb->prepare( "DELETE FROM `$table` WHERE k = %s", $key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB -- Own validated table.
    $wpdb->suppress_errors( $prev );
}

/** Hourly, on the existing ns_shield_data_cleanup event: rows of past windows go, in batches so a flood cannot outgrow it. */
function ns_shield_ll_cleanup() {
    global $wpdb;
    if ( '1' !== (string) get_option( 'ns_shield_login_db', '' ) ) { return; }
    $table = ns_shield_ll_table();
    $prev = $wpdb->suppress_errors( true );
    for ( $i = 0; $i < 20; $i++ ) {
        $n = $wpdb->query( $wpdb->prepare( "DELETE FROM `$table` WHERE win < %d LIMIT 5000", time() - NS_SHIELD_LOGIN_LIMIT_WINDOW ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB -- Own validated table.
        if ( 5000 !== $n ) { break; }
    }
    $wpdb->suppress_errors( $prev );
}
add_action( 'ns_shield_data_cleanup', 'ns_shield_ll_cleanup' );

/* =====================================================================
   The request
   ===================================================================== */

/** Keys of this request for a username, or null when there is no source to count. */
function ns_shield_ll_request_keys( $username ) {
    $trusted = null;
    // PRO with a trusted proxy list in Registration protection: the same choice of address as there.
    if ( function_exists( 'ns_shield_reg_parse_proxies' ) && function_exists( 'ns_shield_reg_opt' ) && function_exists( 'ns_shield_pro_active' ) && ns_shield_pro_active() ) {
        $proxies = ns_shield_reg_parse_proxies( ns_shield_reg_opt( 'proxies' ) );
        if ( $proxies ) { $trusted = ns_shield_reg_pick_ip( $_SERVER['REMOTE_ADDR'] ?? '', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '', $proxies ); } // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Every part is validated as an address.
    }
    $source = ns_shield_ll_source( $_SERVER, $trusted ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only addresses are taken, each validated.
    return '' === $source ? null : ns_shield_ll_keys( $source, $username, wp_salt( 'nonce' ) );
}

function ns_shield_ll_refusal() {
    return new WP_Error( 'nss_login_limited', __( 'Too many failed sign-in attempts. Wait 15 minutes and try again.', 'netsensai-shield' ) );
}

/**
 * After the core checks (priority 20) and before 2FA (100): a blocked source gets the same answer whether or not the account exists
 * and whether or not the password was right, and no 2FA challenge is opened.
 */
function ns_shield_ll_authenticate( $user, $username = '', $password = '' ) {
    if ( '' === (string) $username || ! ns_shield_ll_enabled() ) { return $user; }
    $keys = ns_shield_ll_request_keys( $username );
    return $keys && ns_shield_ll_blocked( $keys, ns_shield_ll_hits( $keys ) ) ? ns_shield_ll_refusal() : $user;
}
add_filter( 'authenticate', 'ns_shield_ll_authenticate', 99, 3 );

/** Counts one failure (wp_login_failed fires once per wp_authenticate() call, so each call of an XML-RPC multicall counts). */
function ns_shield_ll_failed( $username, $error = null ) {
    if ( ! ns_shield_ll_enabled() || ( $error instanceof WP_Error && ! ns_shield_ll_counts_error( $error->get_error_codes() ) ) ) { return; }
    $keys = ns_shield_ll_request_keys( $username );
    if ( $keys ) { foreach ( $keys as $key ) { ns_shield_ll_hit( $key ); } }
}
add_action( 'wp_login_failed', 'ns_shield_ll_failed', 10, 2 );

/** A successful sign-in ends the count for this username from this source; the source counter stays. */
function ns_shield_ll_success( $user_login ) {
    $keys = ns_shield_ll_enabled() ? ns_shield_ll_request_keys( $user_login ) : null;
    if ( isset( $keys['pair'] ) ) { ns_shield_ll_forget( $keys['pair'] ); }
}
add_action( 'wp_login', 'ns_shield_ll_success' );

/**
 * Application Passwords. Basic auth (REST, wp_validate_application_password() through determine_current_user) passes neither the
 * authenticate filter nor wp_login_failed, so it is checked and counted here. Inside wp_authenticate() (XML-RPC, REST with credentials,
 * once Application Passwords are in use) core's own filter fires the same actions; there wp_login_failed already counts the failure.
 */
function ns_shield_ll_app_password_errors( $error, $user ) {
    if ( $user instanceof WP_User && ns_shield_ll_enabled() ) {
        $keys = ns_shield_ll_request_keys( $user->user_login );
        if ( $keys && ns_shield_ll_blocked( $keys, ns_shield_ll_hits( $keys ) ) ) { $error->add( 'nss_login_limited', ns_shield_ll_refusal()->get_error_message() ); }
    }
}
add_action( 'wp_authenticate_application_password_errors', 'ns_shield_ll_app_password_errors', 10, 2 );

function ns_shield_ll_app_password_failed( $error ) {
    if ( doing_filter( 'authenticate' ) ) { return; } // Inside wp_authenticate(): wp_login_failed counts this failure.
    $user = isset( $_SERVER['PHP_AUTH_USER'] ) && is_string( $_SERVER['PHP_AUTH_USER'] ) ? sanitize_user( wp_unslash( $_SERVER['PHP_AUTH_USER'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Sanitized as a user name; only hashed.
    ns_shield_ll_failed( $user, $error );
}
add_action( 'application_password_failed_authentication', 'ns_shield_ll_app_password_failed' );

if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
    /** Empties the counters of the failed sign-in limit: every blocked address and username can sign in again. */
    WP_CLI::add_command( 'shield login-limit clear', static function () {
        global $wpdb;
        $table = ns_shield_ll_table();
        if ( '' !== $table && '1' === (string) get_option( 'ns_shield_login_db', '' ) ) { $wpdb->query( "DELETE FROM `$table`" ); } // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB -- Own validated table, no values.
        WP_CLI::success( 'Failed sign-in counters cleared.' );
    } );
}
