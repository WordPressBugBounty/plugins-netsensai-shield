<?php
/**
 * Shield 2FA: sign-in. A correct password for a 2FA account never produces an auth cookie by itself:
 * the interactive login is redirected to a one-time challenge; every other channel gets an error.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'NS_SHIELD_2FA_CHALLENGE_TTL', 600 );
define( 'NS_SHIELD_2FA_CHALLENGE_TRIES', 5 );
define( 'NS_SHIELD_2FA_CHALLENGE_COOKIE', 'nss_2fa_ch' );
define( 'NS_SHIELD_2FA_CHALLENGE_OPEN', 3 );

/** Browser form on wp-login.php (also served under Shield's custom login address). */
function ns_shield_2fa_interactive_login() {
    return did_action( 'login_init' ) && isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD']
        && ! wp_doing_ajax() && ! ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST );
}

/** The account that passed an Application Password in this request. One XML-RPC multicall can try several accounts, so an action count says nothing. */
function ns_shield_2fa_app_password_user( $user = null ) {
    static $id = 0;
    if ( $user instanceof WP_User ) { $id = (int) $user->ID; }
    return $id;
}
add_action( 'application_password_did_authenticate', 'ns_shield_2fa_app_password_user' );

/** One-shot flag: Shield itself accepted this sign-in. wp_login without it came from another plugin (SSO, magic link). */
function ns_shield_2fa_login_proof( $set = null ) {
    static $proof = false;
    if ( null !== $set ) { $proof = (bool) $set; }
    return $proof;
}

function ns_shield_2fa_authenticate( $user, $username = '', $password = '' ) {
    if ( ! $user instanceof WP_User ) { return $user; }
    if ( ! ns_shield_2fa_engine_active() || ! ns_shield_2fa_user_enabled( $user->ID ) ) {
        if ( ! ns_shield_2fa_interactive_login() && ns_shield_2fa_must_enroll_now( $user ) ) {
            ns_shield_2fa_log( $user->ID, 'password_only_refused' );
            return new WP_Error( 'nss_2fa_setup_required', __( 'Two-factor setup is required for this account. Sign in through the login page to set it up.', 'netsensai-shield' ) );
        }
        return $user;
    }
    if ( ns_shield_2fa_app_password_user() === (int) $user->ID ) {
        // Separate integration credential; the policy filter already decided whether it is available.
        ns_shield_2fa_login_proof( true );
        return $user;
    }
    if ( ! ns_shield_2fa_interactive_login() ) {
        ns_shield_2fa_log( $user->ID, 'password_only_refused' );
        return new WP_Error( 'nss_2fa_required', __( 'This account uses two-factor sign-in. Sign in through the login page or use an Application Password for integrations.', 'netsensai-shield' ) );
    }
    if ( ns_shield_2fa_device_trusted( $user ) ) {
        ns_shield_2fa_log( $user->ID, 'login_trusted_device' );
        ns_shield_2fa_login_proof( true );
        return $user;
    }
    $locked = ns_shield_2fa_locked_until( $user->ID );
    if ( $locked ) { return ns_shield_2fa_locked_error( $locked ); }
    ns_shield_2fa_start_challenge( $user );
    return new WP_Error( 'nss_2fa_challenge', __( 'The second sign-in step could not be started. Try again.', 'netsensai-shield' ) );
}
add_filter( 'authenticate', 'ns_shield_2fa_authenticate', 100, 3 );

/** A sign-in that skipped Shield on an account with 2FA is recorded and reported, not blocked: blocking would break existing SSO (D5). */
function ns_shield_2fa_foreign_login( $user_login, $user ) {
    if ( ns_shield_2fa_login_proof() || ! $user instanceof WP_User || ! ns_shield_2fa_engine_active() || ! ns_shield_2fa_user_enabled( $user->ID ) ) { return; }
    ns_shield_2fa_log( $user->ID, 'login_foreign' );
}
add_action( 'wp_login', 'ns_shield_2fa_foreign_login', 5, 2 );

function ns_shield_2fa_locked_error( $until ) {
    /* translators: 1: number of failed attempts, 2: human readable time */
    return new WP_Error( 'nss_2fa_locked', sprintf( __( 'Too many failed codes (%1$d). Sign-in is locked. Try again in %2$s.', 'netsensai-shield' ), NS_SHIELD_2FA_MAX_FAILURES, human_time_diff( time(), $until ) ) );
}

function ns_shield_2fa_challenge_url( $args = array() ) {
    return add_query_arg( array_merge( array( 'action' => 'nss2fa' ), $args ), wp_login_url() );
}

/** Creates the one-time challenge and leaves wp-login.php before any session is created. */
function ns_shield_2fa_start_challenge( $user ) {
    $secret = ns_shield_2fa_new_secret_token();
    $redirect = isset( $_REQUEST['redirect_to'] ) ? wp_validate_redirect( esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ), admin_url() ) : admin_url(); // phpcs:ignore WordPress.Security.NonceVerification -- Core login form; validated redirect only.
    $data = array( 'redirect_to' => $redirect, 'remember' => ! empty( $_POST['rememberme'] ), 'interim' => isset( $_REQUEST['interim-login'] ) ); // phpcs:ignore WordPress.Security.NonceVerification -- Core login form.
    if ( ! ns_shield_2fa_add_token( $user->ID, 'challenge', array( 'lookup' => hash( 'sha256', $secret ), 'expires_at' => time() + NS_SHIELD_2FA_CHALLENGE_TTL, 'data' => $data ) ) ) { return; }
    // K10C (C4): at most NS_SHIELD_2FA_CHALLENGE_OPEN live challenges per account; the oldest go, so the newest sign-in always works.
    foreach ( array_slice( array_reverse( ns_shield_2fa_live_tokens( $user->ID, 'challenge' ) ), NS_SHIELD_2FA_CHALLENGE_OPEN ) as $old ) { ns_shield_2fa_revoke_challenge( $old->id ); }
    ns_shield_2fa_set_challenge_cookie( $secret, time() + NS_SHIELD_2FA_CHALLENGE_TTL );
    ns_shield_2fa_log( $user->ID, 'challenge' );
    wp_safe_redirect( ns_shield_2fa_challenge_url() );
    exit;
}

function ns_shield_2fa_set_challenge_cookie( $value, $expires ) {
    setcookie( NS_SHIELD_2FA_CHALLENGE_COOKIE, $value, array( 'expires' => $expires, 'path' => COOKIEPATH ? COOKIEPATH : '/', 'domain' => COOKIE_DOMAIN, 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
}

function ns_shield_2fa_challenge_page() {
    nocache_headers();
    header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
    $secret = isset( $_COOKIE[ NS_SHIELD_2FA_CHALLENGE_COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ NS_SHIELD_2FA_CHALLENGE_COOKIE ] ) ) : '';
    $row = ns_shield_2fa_engine_active() ? ns_shield_2fa_token_by_secret( 'challenge', $secret ) : null;
    $user = $row ? get_userdata( (int) $row->user_id ) : false;
    if ( ! $user ) {
        ns_shield_2fa_render_expired();
        exit;
    }
    $GLOBALS['interim_login'] = ns_shield_2fa_challenge_interim( $row ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core's flag: login_header() reads it, also when wp-login.php runs inside the custom login address.
    $methods = ns_shield_2fa_available_methods( $user->ID );
    $method = isset( $_REQUEST['method'] ) ? sanitize_key( wp_unslash( $_REQUEST['method'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Display choice; POST is checked below.
    $method = in_array( $method, $methods, true ) ? $method : ( $methods[0] ?? 'totp' );
    $errors = new WP_Error(); $notice = '';
    if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
        // Double submit: the hidden field must equal the HttpOnly cookie (blocks cross-site posts).
        $posted = isset( $_POST['nss2fa_token'] ) ? sanitize_text_field( wp_unslash( $_POST['nss2fa_token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Double-submit token checked here.
        if ( ! hash_equals( $secret, $posted ) ) {
            $errors->add( 'nss_2fa_token', __( 'The sign-in form expired. Sign in again.', 'netsensai-shield' ) );
        } elseif ( isset( $_POST['nss2fa_send_email'] ) && in_array( 'email', $methods, true ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Double-submit token checked above.
            $sent = NS_Shield_2FA_Email::send( $user );
            if ( is_wp_error( $sent ) ) { $errors->add( $sent->get_error_code(), $sent->get_error_message() ); } else { $notice = __( 'A code was sent to the email address of this account.', 'netsensai-shield' ); }
            $method = 'email';
        } else {
            $result = ns_shield_2fa_verify_challenge( $row, $user, $method, isset( $_POST['nss2fa_code'] ) ? sanitize_text_field( wp_unslash( $_POST['nss2fa_code'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Double-submit token checked above.
            if ( is_wp_error( $result ) ) {
                $errors = $result;
                if ( 'nss_2fa_restart' === $result->get_error_code() ) { ns_shield_2fa_set_challenge_cookie( '', time() - YEAR_IN_SECONDS ); ns_shield_2fa_render_expired( $result ); exit; }
            } else {
                ns_shield_2fa_finish_login( $row, $user );
            }
        }
    }
    ns_shield_2fa_render_challenge( $user, $secret, $method, $methods, $errors, $notice );
    exit;
}
add_action( 'login_form_nss2fa', 'ns_shield_2fa_challenge_page' );

/** The sign-in started in the "session expired" dialog of wp-admin. */
function ns_shield_2fa_challenge_interim( $row ) {
    $data = json_decode( (string) $row->data, true );
    return is_array( $data ) && ! empty( $data['interim'] );
}

/** True on success; WP_Error otherwise. Every step is an atomic database transition. */
function ns_shield_2fa_verify_challenge( $row, $user, $method, $code ) {
    $locked = ns_shield_2fa_locked_until( $user->ID );
    if ( $locked ) { return ns_shield_2fa_locked_error( $locked ); }
    if ( ! ns_shield_2fa_count_attempt( $row->id, NS_SHIELD_2FA_CHALLENGE_TRIES ) ) {
        ns_shield_2fa_revoke_challenge( $row->id );
        return new WP_Error( 'nss_2fa_restart', __( 'Too many attempts for this sign-in. Sign in again.', 'netsensai-shield' ) );
    }
    $take = ns_shield_2fa_take_attempt( $user->ID );
    if ( 'ok' !== $take ) {
        return 'locked' === $take ? ns_shield_2fa_locked_error( ns_shield_2fa_locked_until( $user->ID ) ) : new WP_Error( 'nss_2fa_busy', __( 'Too many codes are being checked at the same time. Wait a moment and try again.', 'netsensai-shield' ) );
    }
    $providers = ns_shield_2fa_providers();
    if ( ! isset( $providers[ $method ] ) || ! $providers[ $method ]->verify( $user, $code ) ) {
        ns_shield_2fa_reserved_failure( $user->ID );
        $locked = ns_shield_2fa_locked_until( $user->ID );
        if ( $locked ) { return ns_shield_2fa_locked_error( $locked ); }
        /* translators: %d: attempts left before the temporary lock */
        return new WP_Error( 'nss_2fa_invalid', sprintf( __( 'Invalid or already used code. Attempts left: %d.', 'netsensai-shield' ), ns_shield_2fa_attempts_left( $user->ID ) ) );
    }
    if ( ! ns_shield_2fa_consume_token( $row->id ) ) {
        return new WP_Error( 'nss_2fa_restart', __( 'This sign-in was already completed or expired. Sign in again.', 'netsensai-shield' ) );
    }
    ns_shield_2fa_clear_failures( $user->ID );
    ns_shield_2fa_log( $user->ID, 'login_' . $method );
    return true;
}

function ns_shield_2fa_revoke_challenge( $id ) {
    global $wpdb;
    $wpdb->query( $wpdb->prepare( 'UPDATE ' . ns_shield_2fa_table( 'tokens' ) . ' SET used_at=%d WHERE id=%d AND used_at IS NULL', time(), $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
}

function ns_shield_2fa_finish_login( $row, $user ) {
    $data = json_decode( (string) $row->data, true );
    $data = is_array( $data ) ? $data : array();
    ns_shield_2fa_set_challenge_cookie( '', time() - YEAR_IN_SECONDS );
    if ( ! empty( $_POST['nss2fa_trust'] ) ) { ns_shield_2fa_trust_device( $user ); } // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Inside the verified challenge.
    ns_shield_2fa_login_proof( true );
    wp_set_auth_cookie( $user->ID, ! empty( $data['remember'] ) );
    do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core hook.
    if ( ! empty( $data['interim'] ) ) { ns_shield_2fa_interim_success(); }
    $requested = isset( $data['redirect_to'] ) ? (string) $data['redirect_to'] : admin_url();
    $redirect = apply_filters( 'login_redirect', wp_validate_redirect( $requested, admin_url() ), $requested, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core hook.
    if ( ( empty( $redirect ) || admin_url() === $redirect ) && ! $user->has_cap( 'edit_posts' ) ) {
        $redirect = $user->has_cap( 'read' ) ? admin_url( 'profile.php' ) : home_url();
    }
    wp_safe_redirect( $redirect );
    exit;
}

/** The page wp-login.php shows after a sign-in in the dialog: the class interim-login-success tells wp-admin to close it. */
function ns_shield_2fa_interim_success() {
    $GLOBALS['interim_login'] = 'success'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core's flag, read by login_header().
    login_header( '', '<p class="message">' . esc_html__( 'You have signed in. You can continue your work.', 'netsensai-shield' ) . '</p>' );
    echo '</div>';
    do_action( 'login_footer' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core hook.
    echo '</body></html>';
    exit;
}

function ns_shield_2fa_render_expired( $error = null ) {
    $errors = $error instanceof WP_Error ? $error : new WP_Error( 'nss_2fa_expired', __( 'This sign-in step has expired. Sign in again.', 'netsensai-shield' ) );
    login_header( __( 'Two-factor sign-in', 'netsensai-shield' ), '', $errors );
    echo '<p id="nav"><a href="' . esc_url( wp_login_url() ) . '">' . esc_html__( 'Back to sign in', 'netsensai-shield' ) . '</a></p>';
    login_footer();
}

function ns_shield_2fa_render_challenge( $user, $secret, $method, $methods, $errors, $notice ) {
    $labels = array(
        'totp'   => __( 'Enter the 6-digit code from your authenticator app.', 'netsensai-shield' ),
        'backup' => __( 'Enter one of your backup codes. Each code works once.', 'netsensai-shield' ),
        'email'  => __( 'Enter the 6-digit code from the email. Email is a weaker method than an authenticator app.', 'netsensai-shield' ),
    );
    login_header( __( 'Two-factor sign-in', 'netsensai-shield' ), $notice ? '<p class="message">' . esc_html( $notice ) . '</p>' : '', $errors );
    ?>
    <form name="nss2fa" id="loginform" action="<?php echo esc_url( ns_shield_2fa_challenge_url( array( 'method' => $method ) ) ); ?>" method="post" autocomplete="off">
        <input type="hidden" name="nss2fa_token" value="<?php echo esc_attr( $secret ); ?>">
        <p><label for="nss2fa_code"><?php echo esc_html( $labels[ $method ] ?? $labels['totp'] ); ?></label>
        <input type="text" name="nss2fa_code" id="nss2fa_code" class="input" value="" size="20" autocomplete="one-time-code" <?php echo 'backup' === $method ? '' : 'inputmode="numeric" pattern="[0-9 ]*"'; ?> spellcheck="false" autofocus required></p>
        <?php $device_days = ns_shield_2fa_device_days(); if ( $device_days ) : ?>
        <p class="forgetmenot"><input name="nss2fa_trust" type="checkbox" id="nss2fa_trust" value="1"> <label for="nss2fa_trust"><?php /* translators: %d: days */ echo esc_html( 30 === $device_days ? __( 'Trust this device for 30 days', 'netsensai-shield' ) : sprintf( _n( 'Trust this device for %d day', 'Trust this device for %d days', $device_days, 'netsensai-shield' ), $device_days ) ); ?></label></p>
        <?php endif; ?>
        <p class="submit"><input type="submit" class="button button-primary button-large" value="<?php esc_attr_e( 'Verify', 'netsensai-shield' ); ?>"></p>
    </form>
    <?php if ( 'email' === $method ) : ?>
    <form action="<?php echo esc_url( ns_shield_2fa_challenge_url( array( 'method' => 'email' ) ) ); ?>" method="post" style="margin-top:8px">
        <input type="hidden" name="nss2fa_token" value="<?php echo esc_attr( $secret ); ?>">
        <p><button type="submit" name="nss2fa_send_email" value="1" class="button"><?php esc_html_e( 'Send a code by email', 'netsensai-shield' ); ?></button></p>
    </form>
    <?php endif; ?>
    <p id="nav">
        <?php foreach ( $methods as $other ) { if ( $other === $method ) { continue; } ?>
        <a href="<?php echo esc_url( ns_shield_2fa_challenge_url( array( 'method' => $other ) ) ); ?>"><?php echo esc_html( 'totp' === $other ? __( 'Use the authenticator app', 'netsensai-shield' ) : ( 'backup' === $other ? __( 'Use a backup code', 'netsensai-shield' ) : __( 'Use a code sent by email', 'netsensai-shield' ) ) ); ?></a><br>
        <?php } ?>
        <a href="<?php echo esc_url( wp_login_url() ); ?>"><?php esc_html_e( 'Cancel and sign in again', 'netsensai-shield' ); ?></a>
    </p>
    <?php
    login_footer( 'nss2fa_code' );
}
