<?php
/**
 * Shield 2FA: who must use a second factor, per-account requirement, trusted devices, and PRO-only role policy (role enforcement, grace period).
 * Users opt in for their own account; an administrator can require it per account. Enforcement never removes access to the 2FA setup page itself.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'NS_SHIELD_2FA_REQUIRED_META', '_ns_shield_2fa_required' );

function ns_shield_2fa_pro() {
    return defined( 'NETSENSAI_SHIELD_PRO_BOOTED' ) && ns_shield_pro_active();
}

/** PRO installed without an active licence. Sign-in with 2FA keeps working; nothing new starts here. */
function ns_shield_2fa_pro_locked() {
    return defined( 'NETSENSAI_SHIELD_PRO_BOOTED' ) && ! ns_shield_pro_active();
}

/** Anyone on this site with 2FA or a requirement for it? They keep their pages; a clean site has nothing to keep. */
function ns_shield_2fa_site_in_use() {
    global $wpdb;
    static $used = null;
    if ( null === $used ) {
        $used = (int) get_site_option( 'ns_shield_2fa_db', 0 ) >= NS_SHIELD_2FA_DB_MIN && ( $wpdb->get_var( 'SELECT 1 FROM ' . ns_shield_2fa_table( 'users' ) . ' WHERE secret IS NOT NULL LIMIT 1' ) || $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->usermeta} WHERE meta_key=%s LIMIT 1", NS_SHIELD_2FA_REQUIRED_META ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table, fixed query; no secret is read.
    }
    return $used;
}

/** PRO without a licence refuses what would start something new. Turning 2FA off for an account, recovery and sign-in stay open. */
function ns_shield_2fa_base_guard() {
    global $pagenow;
    if ( ! ns_shield_2fa_pro_locked() || ! ( wp_doing_ajax() || 'admin-post.php' === $pagenow ) ) { return; }
    $action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing only.
    $setup = in_array( $action, array( 'nss_2fa_setup_start', 'nss_2fa_setup_confirm' ), true ) && ! ns_shield_2fa_site_in_use();
    if ( $setup || in_array( $action, array( 'nss_2fa_policy', 'nss_2fa_import', 'nss_2fa_require', 'nss_2fa_invite' ), true ) ) {
        wp_die( esc_html__( 'Activate Shield PRO to change this.', 'netsensai-shield' ), '', array( 'response' => 403, 'back_link' => true ) );
    }
}
add_action( 'admin_init', 'ns_shield_2fa_base_guard', 0 );

/** A clean PRO site without a licence shows no 2FA pages. */
function ns_shield_2fa_base_menu() {
    if ( ! ns_shield_2fa_pro_locked() || ns_shield_2fa_site_in_use() ) { return; }
    remove_submenu_page( 'users.php', 'nss-2fa' );
    remove_submenu_page( 'profile.php', 'nss-2fa' );
}
add_action( 'admin_menu', 'ns_shield_2fa_base_menu', 30 );

/** The Two-Factor plugin still owns sign-in until its data is imported and it is deactivated. */
function ns_shield_2fa_two_factor_active() {
    return class_exists( 'Two_Factor_Core', false );
}

/** Any schema from NS_SHIELD_2FA_DB_MIN up runs the engine: a failed log migration must never switch 2FA off. */
function ns_shield_2fa_engine_active() {
    return ! ns_shield_2fa_two_factor_active() && (int) get_site_option( 'ns_shield_2fa_db', 0 ) >= NS_SHIELD_2FA_DB_MIN;
}

function ns_shield_2fa_policy() {
    $p = get_site_option( 'ns_shield_2fa_policy', array() );
    $p = is_array( $p ) ? $p : array();
    $out = array(
        'roles'         => array_values( array_filter( (array) ( $p['roles'] ?? array() ), 'is_string' ) ),
        'grace_days'    => max( 0, min( 90, (int) ( $p['grace_days'] ?? 7 ) ) ),
        'device_days'   => max( 0, min( 30, (int) ( $p['device_days'] ?? 30 ) ) ), // No saved value: 30 days. A saved 0 stays off.
        'app_passwords' => 'block' === ( $p['app_passwords'] ?? 'allow' ) ? 'block' : 'allow',
    );
    if ( ! ns_shield_2fa_pro() ) { $out['roles'] = array(); }
    return apply_filters( 'ns_shield_2fa_cloud_policy', $out );
}

/** PRO: is this user in a role that must use 2FA? (In multisite: any role on the current site.) */
function ns_shield_2fa_enforced( $user ) {
    $roles = ns_shield_2fa_policy()['roles'];
    return $roles && $user instanceof WP_User && array_intersect( $roles, (array) $user->roles );
}

/** Seconds left in the grace period; starts at the first sign-in after the policy applies. */
function ns_shield_2fa_grace_left( $user ) {
    $start = (int) get_user_meta( $user->ID, '_ns_shield_2fa_grace_start', true );
    if ( ! $start ) { $start = time(); update_user_meta( $user->ID, '_ns_shield_2fa_grace_start', $start ); }
    return max( 0, $start + ns_shield_2fa_policy()['grace_days'] * DAY_IN_SECONDS - time() );
}

/** The administrator's requirement on this account: array( 'by' => user id, 'at' => time ), or false. It survives a reset; activation clears it. */
function ns_shield_2fa_required( $user_id ) {
    $flag = get_user_meta( $user_id, NS_SHIELD_2FA_REQUIRED_META, true );
    return is_array( $flag ) ? $flag : false;
}

function ns_shield_2fa_set_required( $user_id, $actor ) {
    return false !== update_user_meta( $user_id, NS_SHIELD_2FA_REQUIRED_META, array( 'by' => (int) $actor, 'at' => time() ) );
}

function ns_shield_2fa_clear_required( $user_id ) {
    return delete_user_meta( $user_id, NS_SHIELD_2FA_REQUIRED_META );
}

/** A requirement on the account applies at once; the grace period belongs to the role policy only. Without an encryption key nobody can set up 2FA, so nobody is held at the setup page. */
function ns_shield_2fa_must_enroll_now( $user ) {
    if ( ! ns_shield_2fa_engine_active() || 'none' === ns_shield_2fa_key_source() || ns_shield_2fa_user_enabled( $user->ID ) ) { return false; }
    return ns_shield_2fa_required( $user->ID ) || ( ns_shield_2fa_enforced( $user ) && 0 === ns_shield_2fa_grace_left( $user ) );
}

/** What an account that must set up 2FA may still call. The setup page itself posts to its own screen. */
function ns_shield_2fa_enroll_actions() {
    return array( 'heartbeat', 'nss_2fa_setup_start', 'nss_2fa_setup_confirm', 'ns_shield_ui_locale' );
}

/** An unenrolled user who must use 2FA only reaches the 2FA setup page. */
function ns_shield_2fa_restrict_admin() {
    $user = wp_get_current_user();
    if ( ! $user->exists() || ! ns_shield_2fa_must_enroll_now( $user ) ) { return; }
    global $pagenow;
    if ( wp_doing_ajax() || 'admin-post.php' === $pagenow ) {
        $action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing only.
        if ( in_array( $action, ns_shield_2fa_enroll_actions(), true ) ) { return; }
        wp_die( esc_html__( 'Two-factor setup is required for this account.', 'netsensai-shield' ), '', array( 'response' => 403 ) );
    }
    $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing only.
    if ( 'nss-2fa' === $page && in_array( $pagenow, array( 'users.php', 'profile.php' ), true ) ) { return; }
    wp_safe_redirect( ns_shield_2fa_account_url() );
    exit;
}
add_action( 'admin_init', 'ns_shield_2fa_restrict_admin', 1 );

/** After the password an account that must set up 2FA goes straight to the setup page, also from a front-end address. */
function ns_shield_2fa_enroll_redirect( $redirect, $requested, $user ) {
    return $user instanceof WP_User && ns_shield_2fa_must_enroll_now( $user ) ? ns_shield_2fa_account_url( $user ) : $redirect;
}
add_filter( 'login_redirect', 'ns_shield_2fa_enroll_redirect', 100, 3 );

/** Core answers true for an application password at priority 90, so only an existing error ends the check here. */
function ns_shield_2fa_restrict_rest( $result ) {
    if ( is_wp_error( $result ) || ! is_user_logged_in() ) { return $result; }
    return ns_shield_2fa_must_enroll_now( wp_get_current_user() ) ? new WP_Error( 'nss_2fa_setup_required', __( 'Two-factor setup is required for this account.', 'netsensai-shield' ), array( 'status' => 403 ) ) : $result;
}
add_filter( 'rest_authentication_errors', 'ns_shield_2fa_restrict_rest', 99 );

function ns_shield_2fa_grace_notice() {
    $user = wp_get_current_user();
    if ( ! $user->exists() || ! ns_shield_2fa_engine_active() || ns_shield_2fa_user_enabled( $user->ID ) ) { return; }
    if ( 'none' === ns_shield_2fa_key_source() ) {
        if ( ns_shield_2fa_required( $user->ID ) || ns_shield_2fa_enforced( $user ) ) { echo '<div id="nss-2fa-no-key-notice" class="notice notice-error"><p>' . esc_html__( 'Two-factor setup is required for this account, but it cannot start: this site has no usable encryption key. An administrator must define NETSENSAI_SHIELD_2FA_KEYS in wp-config.php.', 'netsensai-shield' ) . '</p></div>'; }
        return;
    }
    $link = ' <a href="' . esc_url( ns_shield_2fa_account_url() ) . '">' . esc_html__( 'Set up 2FA', 'netsensai-shield' ) . '</a>';
    if ( ns_shield_2fa_required( $user->ID ) ) {
        echo '<div class="notice notice-warning"><p>' . esc_html__( 'An administrator requires two-factor sign-in for this account.', 'netsensai-shield' ) . wp_kses_post( $link ) . '</p></div>';
        return;
    }
    if ( ! ns_shield_2fa_enforced( $user ) ) { return; }
    $days = (int) ceil( ns_shield_2fa_grace_left( $user ) / DAY_IN_SECONDS );
    /* translators: %d: days left */
    echo '<div class="notice notice-warning"><p>' . esc_html( sprintf( _n( 'Your role requires two-factor sign-in. Set it up within %d day.', 'Your role requires two-factor sign-in. Set it up within %d days.', $days, 'netsensai-shield' ), $days ) ) . wp_kses_post( $link ) . '</p></div>';
}
add_action( 'admin_notices', 'ns_shield_2fa_grace_notice' );

/** Managing another account's 2FA: edit_users on that account, never yourself, and only an administrator may touch an administrator. Separate from plugin settings. */
function ns_shield_2fa_map_meta_cap( $caps, $cap, $user_id, $args ) {
    if ( 'nss_manage_user_2fa' !== $cap ) { return $caps; }
    $target = isset( $args[0] ) ? (int) $args[0] : 0;
    if ( ! $target || $target === (int) $user_id ) { return array( 'do_not_allow' ); }
    if ( is_multisite() ) { return is_super_admin( $user_id ) ? array( 'exist' ) : array( 'do_not_allow' ); }
    if ( ! user_can( $user_id, 'edit_users' ) || ! user_can( $user_id, 'edit_user', $target ) ) { return array( 'do_not_allow' ); }
    if ( user_can( $target, 'manage_options' ) && ! user_can( $user_id, 'manage_options' ) ) { return array( 'do_not_allow' ); }
    return array( 'edit_users' );
}
add_filter( 'map_meta_cap', 'ns_shield_2fa_map_meta_cap', 10, 4 );

/** Application Passwords are separate integration credentials; PRO/Free policy may block them for 2FA users. */
function ns_shield_2fa_app_passwords_for_user( $available, $user ) {
    if ( $available && 'block' === ns_shield_2fa_policy()['app_passwords'] && $user instanceof WP_User && ns_shield_2fa_engine_active() && ns_shield_2fa_user_enabled( $user->ID ) ) { return false; }
    return $available;
}
add_filter( 'wp_is_application_passwords_available_for_user', 'ns_shield_2fa_app_passwords_for_user', 10, 2 );

function ns_shield_2fa_log_app_password( $user_id ) {
    if ( ns_shield_2fa_engine_active() ) { ns_shield_2fa_log( $user_id, 'app_password_created', get_current_user_id() ); }
}
add_action( 'wp_create_application_password', 'ns_shield_2fa_log_app_password' );

// --- Trusted devices ---

/**
 * Whether this site can offer trusted devices. Decision D1: Free and PRO; to keep them in PRO add ns_shield_2fa_pro() here.
 * The cookie must be Secure, so plain HTTP has no trusted devices (a local environment is the exception for testing).
 */
function ns_shield_2fa_devices_allowed() {
    return is_ssl() || 'local' === wp_get_environment_type();
}

/** Days a new trust lasts and an existing one still counts; 0 = no trusted devices here. */
function ns_shield_2fa_device_days() {
    return ns_shield_2fa_devices_allowed() ? ns_shield_2fa_policy()['device_days'] : 0;
}

function ns_shield_2fa_device_cookie( $user_id ) {
    return 'nss_2fa_dev_' . substr( hash_hmac( 'sha256', (string) $user_id, wp_salt( 'auth' ) ), 0, 12 );
}

/** Only ever called after a correct password. The token decides; IP and browser play no part. */
function ns_shield_2fa_device_trusted( $user ) {
    $days = ns_shield_2fa_device_days();
    $name = ns_shield_2fa_device_cookie( $user->ID );
    if ( ! $days || empty( $_COOKIE[ $name ] ) ) { return false; }
    $row = ns_shield_2fa_token_by_secret( 'device', sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) );
    if ( ! $row || (int) $row->user_id !== (int) $user->ID || (int) $row->created_at <= time() - $days * DAY_IN_SECONDS ) { return false; }
    $data = json_decode( (string) $row->data, true );
    ns_shield_2fa_update_token_data( $row->id, array_merge( is_array( $data ) ? $data : array(), array( 'last_used_at' => time() ) ) ); // For display only: expires_at never moves.
    return true;
}

/** Browser and system for the device list. For display only, never part of a trust decision. */
function ns_shield_2fa_device_label() {
    $agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 512 ) : '';
    $browsers = array( 'Edg' => 'Edge', 'OPR' => 'Opera', 'Firefox' => 'Firefox', 'Chrome' => 'Chrome', 'Safari' => 'Safari' );
    $systems = array( 'Windows' => 'Windows', 'Android' => 'Android', 'iPhone' => 'iOS', 'iPad' => 'iOS', 'Mac OS X' => 'macOS', 'Linux' => 'Linux' );
    $parts = array();
    foreach ( array( $browsers, $systems ) as $names ) {
        foreach ( $names as $needle => $name ) {
            if ( false !== strpos( $agent, $needle ) ) { $parts[] = $name; break; }
        }
    }
    return implode( ', ', $parts );
}

function ns_shield_2fa_trust_device( $user ) {
    $days = ns_shield_2fa_device_days();
    if ( ! $days ) { return; }
    $secret = ns_shield_2fa_new_secret_token();
    $data = array( 'label' => ns_shield_2fa_device_label(), 'created_ip_hash' => ns_shield_2fa_ip_hash(), 'last_used_at' => 0 );
    if ( ns_shield_2fa_add_token( $user->ID, 'device', array( 'lookup' => hash( 'sha256', $secret ), 'expires_at' => time() + $days * DAY_IN_SECONDS, 'data' => $data ) ) ) {
        // K10E (D5): at most 10 trusted devices per account; the oldest go (the newest is this one).
        foreach ( array_slice( array_reverse( ns_shield_2fa_live_tokens( $user->ID, 'device' ) ), 10 ) as $old ) { ns_shield_2fa_revoke_device_token( $user->ID, $old->id ); }
        setcookie( ns_shield_2fa_device_cookie( $user->ID ), $secret, array( 'expires' => time() + $days * DAY_IN_SECONDS, 'path' => COOKIEPATH ? COOKIEPATH : '/', 'domain' => COOKIE_DOMAIN, 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
        ns_shield_2fa_log( $user->ID, 'device_trusted' );
    }
}

/** Devices that would skip the code today: array of ( id, label, created_at, expires_at, last_used_at ). Never tokens. */
function ns_shield_2fa_devices( $user_id ) {
    $days = ns_shield_2fa_device_days(); $devices = array();
    if ( ! $days ) { return $devices; }
    foreach ( ns_shield_2fa_live_tokens( $user_id, 'device' ) as $row ) {
        if ( (int) $row->created_at <= time() - $days * DAY_IN_SECONDS ) { continue; }
        $data = json_decode( (string) $row->data, true );
        $devices[] = array( 'id' => (int) $row->id, 'label' => (string) ( $data['label'] ?? '' ), 'created_at' => (int) $row->created_at, 'expires_at' => (int) $row->expires_at, 'last_used_at' => (int) ( $data['last_used_at'] ?? 0 ) );
    }
    return $devices;
}

/** Removes one device of this user. The user id in the condition keeps one account from touching another's list. */
function ns_shield_2fa_remove_device( $user_id, $device_id ) {
    if ( ! ns_shield_2fa_revoke_device_token( $user_id, $device_id ) ) { return false; }
    ns_shield_2fa_log( $user_id, 'device_removed' );
    return true;
}

/** A password change or reset forgets every trusted device of that user. */
function ns_shield_2fa_forget_devices_on_password( $password, $user_id ) {
    if ( (int) get_site_option( 'ns_shield_2fa_db', 0 ) < NS_SHIELD_2FA_DB_MIN || ! ns_shield_2fa_live_tokens( $user_id, 'device' ) ) { return; }
    ns_shield_2fa_revoke_tokens( $user_id, array( 'device' ) );
    ns_shield_2fa_log( $user_id, 'devices_revoked_password' );
}
add_action( 'wp_set_password', 'ns_shield_2fa_forget_devices_on_password', 10, 2 );

/** The wp_set_password action exists from WordPress 6.2; older versions report a password reset only here. */
function ns_shield_2fa_forget_devices_on_reset( $user ) {
    if ( $user instanceof WP_User ) { ns_shield_2fa_forget_devices_on_password( '', $user->ID ); }
}
add_action( 'after_password_reset', 'ns_shield_2fa_forget_devices_on_reset' );

/** The profile screen changes the password through wp_update_user, which does not fire wp_set_password. */
function ns_shield_2fa_forget_devices_on_profile( $user_id, $old_user_data ) {
    $user = get_userdata( $user_id );
    if ( $user && $old_user_data instanceof WP_User && $user->user_pass !== $old_user_data->user_pass ) { ns_shield_2fa_forget_devices_on_password( '', $user_id ); }
}
add_action( 'profile_update', 'ns_shield_2fa_forget_devices_on_profile', 10, 2 );
