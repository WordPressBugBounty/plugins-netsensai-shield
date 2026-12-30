<?php
/**
 * Shield 2FA: the Users → Shield 2FA page (tabs; "My 2FA" is the user's own setup and works for every role), the setup dialog endpoints of the panel and the links to other accounts.
 * Plain backup codes exist only in the response that shows them; nothing is kept server-side.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'NS_SHIELD_2FA_PENDING_TTL', 1800 );

/** $user: pass it where no user is signed in for this request yet (right after the password). */
function ns_shield_2fa_account_url( $user = null ) {
    $editor = $user instanceof WP_User ? user_can( $user, 'edit_users' ) : current_user_can( 'edit_users' );
    return admin_url( ( $editor ? 'users.php' : 'profile.php' ) . '?page=nss-2fa' );
}

/** Address of a tab of the Shield 2FA page: me (default), users, settings, history. */
function ns_shield_2fa_tab_url( $tab = 'me', array $args = array() ) {
    $args = array_filter( $args, static function ( $v ) { return '' !== $v && null !== $v; } );
    return add_query_arg( 'me' === $tab ? $args : array_merge( array( 'tab' => $tab ), $args ), ns_shield_2fa_account_url() );
}

function ns_shield_2fa_account_menu() {
    $hook = add_users_page( __( 'Two-factor sign-in', 'netsensai-shield' ), __( 'Shield 2FA', 'netsensai-shield' ), 'read', 'nss-2fa', 'ns_shield_2fa_account_page' );
    if ( $hook ) { add_action( 'load-' . $hook, 'ns_shield_2fa_account_load' ); }
}
add_action( 'admin_menu', 'ns_shield_2fa_account_menu' );

/** Result of a POST handled before rendering (shown once by the page). */
function ns_shield_2fa_account_state( $set = null ) {
    static $state = array();
    if ( null !== $set ) { $state = $set; }
    return $state;
}

/**
 * Proof inside the same POST as the operation: no state, no time window, no session. Password, plus a current second factor on an account with 2FA.
 * Shares the sign-in lock, and a code spent here cannot serve a second operation. Reads nss2fa_password and nss2fa_confirm_code; the nonce is the caller's.
 */
function ns_shield_2fa_fresh_confirmation( $user ) {
    $password = isset( $_POST['nss2fa_password'] ) ? (string) wp_unslash( $_POST['nss2fa_password'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Nonce checked by caller; password is compared, never stored.
    $code = isset( $_POST['nss2fa_confirm_code'] ) ? sanitize_text_field( wp_unslash( $_POST['nss2fa_confirm_code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked by caller.
    // K10E (D1): the attempt is reserved before the check, as at sign-in, so parallel requests cannot all pass a lock read earlier.
    $take = ns_shield_2fa_take_attempt( $user->ID );
    if ( 'ok' !== $take ) { return ns_shield_2fa_account_refusal( $take ); }
    if ( '' === $password || ! wp_check_password( $password, $user->user_pass, $user->ID ) ) { ns_shield_2fa_reserved_failure( $user->ID ); return new WP_Error( 'nss_2fa_password', __( 'The current password is not correct.', 'netsensai-shield' ) ); }
    if ( ns_shield_2fa_user_enabled( $user->ID ) ) {
        $providers = ns_shield_2fa_providers();
        if ( ! $providers['totp']->verify( $user, $code ) && ! $providers['backup']->verify( $user, $code ) ) {
            ns_shield_2fa_reserved_failure( $user->ID );
            return new WP_Error( 'nss_2fa_code', __( 'Enter a current code from your authenticator app or an unused backup code. A code already used to sign in works again only after the next 30-second step.', 'netsensai-shield' ) );
        }
    }
    ns_shield_2fa_clear_failures( $user->ID ); // Password (and code) proven, as at sign-in.
    return true;
}

/** The account page's answer when no attempt could be reserved. */
function ns_shield_2fa_account_refusal( $take ) {
    return 'locked' === $take
        ? new WP_Error( 'nss_2fa_locked', __( 'Too many incorrect attempts. Wait a few minutes and try again.', 'netsensai-shield' ) )
        : new WP_Error( 'nss_2fa_busy', __( 'Too many codes are being checked at the same time. Wait a moment and try again.', 'netsensai-shield' ) );
}

/** The fields ns_shield_2fa_fresh_confirmation() reads, for the account that is signed in. $required: false inside a form where they matter only for some changes. */
function ns_shield_2fa_confirm_fields( $required = true ) {
    $attr = $required ? ' required' : '';
    ?>
    <p><label><?php esc_html_e( 'Current password', 'netsensai-shield' ); ?><br><input type="password" name="nss2fa_password" autocomplete="current-password"<?php echo $attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed attribute. ?>></label></p>
    <?php if ( ns_shield_2fa_user_enabled( get_current_user_id() ) ) : ?>
    <p><label><?php esc_html_e( 'Current code or backup code', 'netsensai-shield' ); ?><br><input type="text" name="nss2fa_confirm_code" autocomplete="one-time-code"<?php echo $attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed attribute. ?>></label></p>
    <?php endif;
}

function ns_shield_2fa_pending_live( $row ) {
    return $row && $row->pending_secret && (int) $row->pending_at > time() - NS_SHIELD_2FA_PENDING_TTL;
}

/** A new key waiting for its first code. Plain text only for the response that shows it; false on failure. */
function ns_shield_2fa_new_pending( $user_id ) {
    $secret = ns_shield_2fa_new_totp_secret(); $sealed = ns_shield_2fa_seal( $user_id, $secret );
    return $sealed && ns_shield_2fa_update_user( $user_id, array( 'pending_secret' => $sealed, 'pending_at' => time() ) ) ? $secret : false;
}

/** First-time setup of the signed-in user: the key to show, kept while it is valid. Refused once 2FA is on, or a stolen session could swap the key without the password. */
function ns_shield_2fa_setup_begin( $user ) {
    if ( ns_shield_2fa_user_enabled( $user->ID ) ) { return new WP_Error( 'nss_2fa_active', __( 'Two-factor sign-in is already on for this account.', 'netsensai-shield' ) ); }
    $row = ns_shield_2fa_user_row( $user->ID );
    $secret = ns_shield_2fa_pending_live( $row ) ? ns_shield_2fa_open( $user->ID, $row->pending_secret ) : false;
    if ( ! $secret ) { $secret = ns_shield_2fa_new_pending( $user->ID ); }
    return $secret ? $secret : new WP_Error( 'nss_2fa_setup', __( 'Setup could not be started. Try again.', 'netsensai-shield' ) );
}

/** Turns 2FA on only after a code from the user's app. Returns the plain backup codes, or WP_Error. */
function ns_shield_2fa_setup_finish( $user, $code ) {
    if ( ns_shield_2fa_user_enabled( $user->ID ) ) { return new WP_Error( 'nss_2fa_active', __( 'Two-factor sign-in is already on for this account.', 'netsensai-shield' ) ); }
    $row = ns_shield_2fa_user_row( $user->ID );
    $pending = ns_shield_2fa_pending_live( $row ) ? ns_shield_2fa_open( $user->ID, $row->pending_secret ) : false;
    $step = $pending ? ns_shield_2fa_totp_match( $pending, $code ) : false;
    if ( ! $pending || false === $step ) { return new WP_Error( 'nss_2fa_code', __( 'The code does not match. Check the time on your phone and enter the current code.', 'netsensai-shield' ) ); }
    $ok = ns_shield_2fa_update_user( $user->ID, array( 'secret' => $row->pending_secret, 'pending_secret' => null, 'pending_at' => 0, 'last_step' => $step, 'methods' => 'totp,backup', 'enrolled_at' => time(), 'failures' => 0, 'locked_until' => 0 ) );
    $codes = $ok ? NS_Shield_2FA_Backup::regenerate( $user->ID ) : false;
    if ( ! $codes ) { return new WP_Error( 'nss_2fa_setup', __( 'Setup could not be saved. Try again.', 'netsensai-shield' ) ); }
    ns_shield_2fa_clear_required( $user->ID );
    // K10C (C7): someone who turns 2FA on after a suspected break-in must not leave the intruder's session running.
    WP_Session_Tokens::get_instance( $user->ID )->destroy_others( wp_get_session_token() );
    ns_shield_2fa_log( $user->ID, 'enrolled' );
    return $codes;
}

/** New phone: swaps the key in one write once the new app gives a code, with new backup codes. Starting it needed the password and a code. The old phone may be in the wrong hands, so trusted devices and the other sessions end too. */
function ns_shield_2fa_replace_finish( $user, $code ) {
    $take = ns_shield_2fa_take_attempt( $user->ID ); // K10E (D1): reserved before the check.
    if ( 'ok' !== $take ) { return ns_shield_2fa_account_refusal( $take ); }
    $row = ns_shield_2fa_user_row( $user->ID );
    $pending = ns_shield_2fa_pending_live( $row ) ? ns_shield_2fa_open( $user->ID, $row->pending_secret ) : false;
    $step = $pending ? ns_shield_2fa_totp_match( $pending, $code ) : false;
    if ( ! $pending || false === $step ) {
        ns_shield_2fa_reserved_failure( $user->ID );
        return new WP_Error( 'nss_2fa_code', __( 'The code does not match. Check the time on your phone and enter the current code.', 'netsensai-shield' ) );
    }
    $ok = ns_shield_2fa_update_user( $user->ID, array( 'secret' => $row->pending_secret, 'pending_secret' => null, 'pending_at' => 0, 'last_step' => $step, 'failures' => 0, 'locked_until' => 0 ) );
    $codes = $ok ? NS_Shield_2FA_Backup::regenerate( $user->ID ) : false;
    if ( ! $codes ) { return new WP_Error( 'nss_2fa_setup', __( 'Setup could not be saved. Try again.', 'netsensai-shield' ) ); }
    ns_shield_2fa_revoke_tokens( $user->ID, array( 'device' ) );
    WP_Session_Tokens::get_instance( $user->ID )->destroy_others( wp_get_session_token() );
    ns_shield_2fa_log( $user->ID, 'replaced' );
    return $codes;
}

function ns_shield_2fa_account_load() {
    // Runs before any output: the setup page shows a secret, so it must never be cached.
    nocache_headers();
    header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
    if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || empty( $_POST['nss2fa_do'] ) ) { return; }
    check_admin_referer( 'nss_2fa_account' );
    $user = wp_get_current_user(); $do = sanitize_key( wp_unslash( $_POST['nss2fa_do'] ) );
    if ( ! ns_shield_2fa_engine_active() ) { ns_shield_2fa_account_state( array( 'error' => __( '2FA is managed by the Two-Factor plugin until its data is imported and it is deactivated.', 'netsensai-shield' ) ) ); return; }
    if ( 'enroll' === $do || 'replace_finish' === $do ) {
        $code = sanitize_text_field( wp_unslash( $_POST['nss2fa_code'] ?? '' ) );
        $codes = 'enroll' === $do ? ns_shield_2fa_setup_finish( $user, $code ) : ns_shield_2fa_replace_finish( $user, $code );
        ns_shield_2fa_account_state( is_wp_error( $codes ) ? array( 'error' => $codes->get_error_message() ) : array( 'codes' => $codes, 'notice' => 'enroll' === $do ? __( 'Two-factor sign-in is on. Save your backup codes now — they are shown only once.', 'netsensai-shield' ) . ' ' . __( 'Your other sessions were ended.', 'netsensai-shield' ) : __( 'The new phone is active and the old one no longer works. Trusted devices and your other sessions were ended. Save your new backup codes now — they are shown only once.', 'netsensai-shield' ) ) );
        return;
    }
    if ( ! ns_shield_2fa_user_enabled( $user->ID ) ) { return; } // Everything below changes an enabled 2FA.
    // These only lower what this account trusts, so they need no password.
    if ( 'replace_cancel' === $do ) {
        ns_shield_2fa_update_user( $user->ID, array( 'pending_secret' => null, 'pending_at' => 0 ) );
        ns_shield_2fa_account_state( array( 'notice' => __( 'The phone change was cancelled. Your current app keeps working.', 'netsensai-shield' ) ) );
        return;
    }
    if ( 'device_remove' === $do ) {
        $removed = ns_shield_2fa_remove_device( $user->ID, absint( $_POST['nss2fa_device'] ?? 0 ) );
        ns_shield_2fa_account_state( $removed ? array( 'notice' => __( 'The device was removed. It will need a code at the next sign-in.', 'netsensai-shield' ) ) : array( 'error' => __( 'This device is no longer on the list.', 'netsensai-shield' ) ) );
        return;
    }
    if ( 'devices' === $do ) {
        ns_shield_2fa_revoke_tokens( $user->ID, array( 'device' ) );
        ns_shield_2fa_log( $user->ID, 'device_removed' );
        ns_shield_2fa_account_state( array( 'notice' => __( 'Trusted devices were forgotten.', 'netsensai-shield' ) ) );
        return;
    }
    $confirmed = ns_shield_2fa_fresh_confirmation( $user );
    if ( is_wp_error( $confirmed ) ) { ns_shield_2fa_account_state( array( 'error' => $confirmed->get_error_message() ) ); return; }
    $row = ns_shield_2fa_user_row( $user->ID ); $methods = ns_shield_2fa_methods( $row );
    if ( 'codes' === $do ) {
        $codes = NS_Shield_2FA_Backup::regenerate( $user->ID );
        ns_shield_2fa_account_state( $codes ? array( 'codes' => $codes, 'notice' => __( 'New backup codes were created. Previous codes no longer work.', 'netsensai-shield' ) ) : array( 'error' => __( 'Codes could not be created.', 'netsensai-shield' ) ) );
    } elseif ( 'email_on' === $do || 'email_off' === $do ) {
        $methods = array_values( array_diff( $methods, array( 'email' ) ) );
        if ( 'email_on' === $do ) { $methods[] = 'email'; }
        ns_shield_2fa_update_user( $user->ID, array( 'methods' => implode( ',', $methods ) ) );
        ns_shield_2fa_log( $user->ID, $do );
        ns_shield_2fa_account_state( array( 'notice' => 'email_on' === $do ? __( 'Email codes are enabled as a backup method.', 'netsensai-shield' ) : __( 'Email codes are disabled.', 'netsensai-shield' ) ) );
    } elseif ( 'replace' === $do ) {
        $secret = ns_shield_2fa_new_pending( $user->ID );
        ns_shield_2fa_account_state( $secret ? array( 'replace' => $secret ) : array( 'error' => __( 'Setup could not be started. Try again.', 'netsensai-shield' ) ) );
    } elseif ( 'disable' === $do ) {
        if ( ns_shield_2fa_enforced( $user ) || ns_shield_2fa_required( $user->ID ) ) { ns_shield_2fa_account_state( array( 'error' => __( 'Two-factor sign-in is required for your account. Use “Change phone”, or ask an administrator to reset it.', 'netsensai-shield' ) ) ); return; }
        ns_shield_2fa_delete_user_data( $user->ID );
        ns_shield_2fa_log( $user->ID, 'disabled' );
        ns_shield_2fa_account_state( array( 'notice' => __( 'Two-factor sign-in is off for your account.', 'netsensai-shield' ) ) );
    }
}

/** Tabs this account may open. An account that must set up 2FA sees only its own page. */
function ns_shield_2fa_tabs( $user ) {
    $tabs = array( 'me' => __( 'My 2FA', 'netsensai-shield' ) );
    if ( ns_shield_2fa_must_enroll_now( $user ) ) { return $tabs; }
    if ( current_user_can( 'edit_users' ) ) { $tabs['users'] = __( 'Users', 'netsensai-shield' ); }
    if ( ns_shield_2fa_admin_cap() ) { $tabs['settings'] = __( 'Settings', 'netsensai-shield' ); $tabs['history'] = __( 'History', 'netsensai-shield' ); }
    return $tabs;
}

function ns_shield_2fa_render_tabs( array $tabs, $current ) {
    if ( count( $tabs ) < 2 ) { return; }
    echo '<nav class="nav-tab-wrapper nss-2fa-tabs" aria-label="' . esc_attr__( 'Shield 2FA sections', 'netsensai-shield' ) . '">';
    foreach ( $tabs as $key => $label ) { echo '<a class="nav-tab' . ( $key === $current ? ' nav-tab-active' : '' ) . '" href="' . esc_url( ns_shield_2fa_tab_url( $key ) ) . '"' . ( $key === $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>'; }
    echo '</nav>';
}

function ns_shield_2fa_account_page() {
    $user = wp_get_current_user(); $state = ns_shield_2fa_account_state();
    ns_shield_2fa_enqueue_style();
    echo '<div class="wrap nss-2fa"><h1>' . esc_html__( 'Two-factor sign-in', 'netsensai-shield' ) . '</h1>';
    if ( function_exists( 'ns_shield_ui_locale_control' ) ) { ns_shield_ui_locale_control(); }
    if ( ! empty( $state['error'] ) ) { echo '<div class="notice notice-error"><p>' . esc_html( $state['error'] ) . '</p></div>'; }
    if ( ! empty( $state['notice'] ) ) { echo '<div class="notice notice-success"><p>' . esc_html( $state['notice'] ) . '</p></div>'; }
    if ( ns_shield_2fa_two_factor_active() ) {
        echo '<div class="notice notice-warning"><p>' . esc_html__( 'The Two-Factor plugin is active and still handles sign-in. An administrator can import its settings into Shield and then deactivate it.', 'netsensai-shield' ) . '</p></div></div>';
        return;
    }
    $tabs = ns_shield_2fa_tabs( $user );
    $tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'me'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display choice; every operation has its own nonce.
    if ( ! isset( $tabs[ $tab ] ) ) { $tab = 'me'; }
    ns_shield_2fa_render_tabs( $tabs, $tab );
    if ( 'users' === $tab ) {
        $manage = isset( $_GET['manage'] ) ? absint( $_GET['manage'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display choice; the operations have their own nonces.
        if ( $manage && current_user_can( 'nss_manage_user_2fa', $manage ) ) { ns_shield_2fa_render_manage_user( $manage ); } else { ns_shield_2fa_render_users(); }
    } elseif ( 'settings' === $tab ) {
        ns_shield_2fa_render_settings();
    } elseif ( 'history' === $tab ) {
        ns_shield_2fa_render_history();
    } else {
        ns_shield_2fa_render_mine( $user, $state );
    }
    echo '</div>';
}

/** Tab "My 2FA": works for every role and grants nothing beyond the account's own 2FA. */
function ns_shield_2fa_render_mine( $user, array $state ) {
    if ( ! empty( $state['codes'] ) ) { ns_shield_2fa_render_codes( $state['codes'] ); return; }
    if ( ! empty( $state['replace'] ) ) {
        ns_shield_2fa_render_setup( $user, $state['replace'], 'replace_finish', __( 'Switch to the new phone', 'netsensai-shield' ) );
    } elseif ( ns_shield_2fa_user_enabled( $user->ID ) ) {
        ns_shield_2fa_render_manage( $user );
    } else {
        ns_shield_2fa_render_wizard( $user );
    }
}

function ns_shield_2fa_render_wizard( $user ) {
    if ( 'none' === ns_shield_2fa_key_source() ) {
        echo '<div class="notice notice-error"><p>' . esc_html__( 'Secrets cannot be encrypted on this site: define NETSENSAI_SHIELD_2FA_KEYS in wp-config.php (wp shield 2fa keygen) or configure unique WordPress salts.', 'netsensai-shield' ) . '</p></div>';
        return;
    }
    $secret = ns_shield_2fa_setup_begin( $user );
    if ( is_wp_error( $secret ) ) { echo '<div class="notice notice-error"><p>' . esc_html( $secret->get_error_message() ) . '</p></div>'; return; }
    ns_shield_2fa_render_setup( $user, $secret, 'enroll', __( 'Turn on two-factor sign-in', 'netsensai-shield' ) );
}

/** QR code, manual key and code field. $do is the operation that the code completes. */
function ns_shield_2fa_render_setup( $user, $secret, $do, $button ) {
    ns_shield_2fa_enqueue_assets();
    ?>
    <p><?php esc_html_e( 'Two-factor sign-in asks for a code from your phone after your password. It works with Google Authenticator, Microsoft Authenticator, Authy, 1Password and other TOTP apps.', 'netsensai-shield' ); ?></p>
    <h2><?php esc_html_e( '1. Scan the QR code', 'netsensai-shield' ); ?></h2>
    <div id="nss-2fa-qr" data-label="<?php esc_attr_e( 'QR code for the authenticator app', 'netsensai-shield' ); ?>" data-uri="<?php echo esc_attr( ns_shield_2fa_otpauth_uri( $user, $secret ) ); ?>" style="background:#fff;display:inline-block;padding:12px"></div>
    <p><?php esc_html_e( 'Cannot scan? Enter this key manually (time-based):', 'netsensai-shield' ); ?><br><code style="font-size:1.2em;letter-spacing:1px"><?php echo esc_html( trim( chunk_split( $secret, 4, ' ' ) ) ); ?></code></p>
    <p class="description"><?php esc_html_e( 'The QR code is created in your browser. The key is not sent to any external service.', 'netsensai-shield' ); ?></p>
    <h2><?php esc_html_e( '2. Confirm with a code', 'netsensai-shield' ); ?></h2>
    <form method="post" autocomplete="off">
        <?php wp_nonce_field( 'nss_2fa_account' ); ?>
        <input type="hidden" name="nss2fa_do" value="<?php echo esc_attr( $do ); ?>">
        <label for="nss2fa_code"><?php esc_html_e( 'Code from the app', 'netsensai-shield' ); ?></label>
        <input type="text" id="nss2fa_code" name="nss2fa_code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]*" maxlength="7" required>
        <?php submit_button( $button, 'primary', 'submit', false ); ?>
    </form>
    <p class="description"><?php esc_html_e( '3. You will then receive backup codes for when your phone is unavailable.', 'netsensai-shield' ); ?></p>
    <?php
}

function ns_shield_2fa_render_codes( array $codes ) {
    ns_shield_2fa_enqueue_assets();
    $text = get_bloginfo( 'name' ) . ' — ' . __( 'backup codes', 'netsensai-shield' ) . "\n" . wp_date( 'Y-m-d H:i' ) . "\n\n" . implode( "\n", $codes ) . "\n";
    ?>
    <h2><?php esc_html_e( 'Your backup codes', 'netsensai-shield' ); ?></h2>
    <p><?php esc_html_e( 'Each code works once. Store them somewhere safe, away from your phone. They will not be shown again.', 'netsensai-shield' ); ?></p>
    <pre id="nss-2fa-codes" style="font-size:1.2em;background:#fff;padding:12px;display:inline-block"><?php echo esc_html( implode( "\n", $codes ) ); ?></pre>
    <p><button type="button" class="button" data-nss-download="<?php echo esc_attr( $text ); ?>" data-nss-filename="backup-codes.txt"><?php esc_html_e( 'Download as text file', 'netsensai-shield' ); ?></button>
    <button type="button" class="button" data-nss-print><?php esc_html_e( 'Print', 'netsensai-shield' ); ?></button>
    <a class="button button-primary" href="<?php echo esc_url( ns_shield_2fa_account_url() ); ?>"><?php esc_html_e( 'I have saved the codes', 'netsensai-shield' ); ?></a></p>
    <?php
}

function ns_shield_2fa_render_manage( $user ) {
    $row = ns_shield_2fa_user_row( $user->ID ); $methods = ns_shield_2fa_methods( $row );
    $left = count( ns_shield_2fa_live_tokens( $user->ID, 'backup' ) );
    if ( ns_shield_2fa_pending_live( $row ) ) { ns_shield_2fa_render_replace_pending(); }
    ?>
    <p><strong><?php esc_html_e( 'Two-factor sign-in is on.', 'netsensai-shield' ); ?></strong> <?php /* translators: %s: date */ echo esc_html( sprintf( __( 'Enabled on %s.', 'netsensai-shield' ), ns_shield_date( get_option( 'date_format' ), (int) $row->enrolled_at ) ) ); ?></p>
    <ul>
        <li><?php esc_html_e( 'Authenticator app: on', 'netsensai-shield' ); ?></li>
        <li><?php /* translators: %d: number of codes */ echo esc_html( sprintf( _n( 'Backup codes: %d unused', 'Backup codes: %d unused', $left, 'netsensai-shield' ), $left ) ); ?><?php if ( $left < 3 ) { echo ' — <strong>' . esc_html__( 'create new codes soon', 'netsensai-shield' ) . '</strong>'; } ?></li>
        <li><?php echo esc_html( in_array( 'email', $methods, true ) ? __( 'Email code (weaker backup): on', 'netsensai-shield' ) : __( 'Email code (weaker backup): off', 'netsensai-shield' ) ); ?></li>
    </ul>
    <?php ns_shield_2fa_render_devices( $user ); ?>
    <h2><?php esc_html_e( 'Change settings', 'netsensai-shield' ); ?></h2>
    <p class="description"><?php esc_html_e( 'Every change needs your current password and a current code (or an unused backup code).', 'netsensai-shield' ); ?></p>
    <form method="post" autocomplete="off">
        <?php wp_nonce_field( 'nss_2fa_account' ); ?>
        <?php ns_shield_2fa_confirm_fields(); ?>
        <p>
            <button class="button" name="nss2fa_do" value="replace"><?php esc_html_e( 'Change phone', 'netsensai-shield' ); ?></button>
            <button class="button" name="nss2fa_do" value="codes"><?php esc_html_e( 'Create new backup codes', 'netsensai-shield' ); ?></button>
            <button class="button" name="nss2fa_do" value="<?php echo in_array( 'email', $methods, true ) ? 'email_off' : 'email_on'; ?>"><?php echo esc_html( in_array( 'email', $methods, true ) ? __( 'Turn off email codes', 'netsensai-shield' ) : __( 'Turn on email codes', 'netsensai-shield' ) ); ?></button>
            <button class="button button-link-delete" name="nss2fa_do" value="disable"><?php esc_html_e( 'Turn off two-factor sign-in', 'netsensai-shield' ); ?></button>
        </p>
    </form>
    <?php
}

/** A phone change was started but not finished. The key is shown only once, in the answer to the confirmed start, so a stolen session cannot read it here. */
function ns_shield_2fa_render_replace_pending() {
    ?>
    <div class="notice notice-warning inline"><form method="post" autocomplete="off">
        <?php wp_nonce_field( 'nss_2fa_account' ); ?>
        <p><?php esc_html_e( 'A phone change is waiting. Enter the code from the new app to finish it, or cancel and keep the current app.', 'netsensai-shield' ); ?></p>
        <p><label><?php esc_html_e( 'Code from the app', 'netsensai-shield' ); ?> <input type="text" name="nss2fa_code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]*" maxlength="7"></label>
        <button class="button button-primary" name="nss2fa_do" value="replace_finish"><?php esc_html_e( 'Switch to the new phone', 'netsensai-shield' ); ?></button>
        <button class="button" name="nss2fa_do" value="replace_cancel"><?php esc_html_e( 'Cancel', 'netsensai-shield' ); ?></button></p>
    </form></div>
    <?php
}

/** The account's own trusted devices. Removing one needs no password: it only lowers trust. */
function ns_shield_2fa_render_devices( $user ) {
    if ( ! ns_shield_2fa_device_days() ) { return; }
    $devices = ns_shield_2fa_devices( $user->ID );
    echo '<h2>' . esc_html__( 'Trusted devices', 'netsensai-shield' ) . '</h2>';
    if ( ! $devices ) { echo '<p>' . esc_html__( 'No trusted devices. You can trust a device on the code screen at sign-in.', 'netsensai-shield' ) . '</p>'; return; }
    $format = get_option( 'date_format' );
    ?>
    <form method="post">
        <?php wp_nonce_field( 'nss_2fa_account' ); ?>
        <input type="hidden" name="nss2fa_do" value="device_remove">
        <table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Device', 'netsensai-shield' ); ?></th><th><?php esc_html_e( 'Trusted since', 'netsensai-shield' ); ?></th><th><?php esc_html_e( 'Expires', 'netsensai-shield' ); ?></th><th><?php esc_html_e( 'Last used', 'netsensai-shield' ); ?></th><th><span class="screen-reader-text"><?php esc_html_e( 'Remove', 'netsensai-shield' ); ?></span></th></tr></thead><tbody>
        <?php foreach ( $devices as $device ) : ?>
            <tr><td><?php echo esc_html( '' !== $device['label'] ? $device['label'] : __( 'Unknown device', 'netsensai-shield' ) ); ?></td><td><?php echo esc_html( ns_shield_date( $format, $device['created_at'] ) ); ?></td><td><?php echo esc_html( ns_shield_date( $format, $device['expires_at'] ) ); ?></td><td><?php echo esc_html( $device['last_used_at'] ? ns_shield_date( $format, $device['last_used_at'] ) : '—' ); ?></td><td><button class="button button-small" name="nss2fa_device" value="<?php echo (int) $device['id']; ?>"><?php esc_html_e( 'Remove', 'netsensai-shield' ); ?></button></td></tr>
        <?php endforeach; ?>
        </tbody></table>
    </form>
    <form method="post">
        <?php wp_nonce_field( 'nss_2fa_account' ); ?>
        <p><button class="button" name="nss2fa_do" value="devices"><?php esc_html_e( 'Forget trusted devices', 'netsensai-shield' ); ?></button></p>
    </form>
    <?php
}

function ns_shield_2fa_asset_url( $name ) {
    $file = function_exists( 'ns_shield_panel_file' ) ? ns_shield_panel_file() : __FILE__;
    return plugin_dir_url( $file ) . 'assets/' . $name;
}

/** Changes with the file, so a browser never keeps an old copy after an update. */
function ns_shield_2fa_asset_version( $name ) {
    return function_exists( 'ns_shield_panel_asset_version' ) ? ns_shield_panel_asset_version( $name ) : NS_SHIELD_VERSION;
}

function ns_shield_2fa_enqueue_style() {
    wp_enqueue_style( 'nss-2fa', ns_shield_2fa_asset_url( '2fa.css' ), array(), ns_shield_2fa_asset_version( '2fa.css' ) );
}

/** $lazy_qr: the QR library is no dependency of the script; the script fetches it (url in "qr") when the setup dialog opens. For pages that draw no QR code on load. */
function ns_shield_2fa_enqueue_assets( $lazy_qr = false ) {
    ns_shield_2fa_enqueue_style();
    $qr_version = '2009-kazuhikoarase-two-factor-0.17.0';
    if ( ! $lazy_qr ) { wp_enqueue_script( 'nss-qrcode', ns_shield_2fa_asset_url( 'qrcode.js' ), array(), $qr_version, true ); }
    wp_enqueue_script( 'nss-2fa', ns_shield_2fa_asset_url( '2fa.js' ), $lazy_qr ? array() : array( 'nss-qrcode' ), ns_shield_2fa_asset_version( '2fa.js' ), true );
    $config = array(
        'ajax'   => admin_url( 'admin-ajax.php' ),
        'nonce'  => wp_create_nonce( 'nss_2fa_modal' ),
        'error'  => __( 'The request failed. Refresh the page and try again.', 'netsensai-shield' ),
        'copied' => __( 'Copied.', 'netsensai-shield' ),
    );
    if ( $lazy_qr ) { $config['qr'] = add_query_arg( 'ver', $qr_version, ns_shield_2fa_asset_url( 'qrcode.js' ) ); }
    wp_localize_script( 'nss-2fa', 'nssTwoFactor', $config );
}

// --- Setup in a modal (panel button): the same server functions as the setup page, answered as JSON ---

/** Both endpoints act on the signed-in account only: they take no user id. No nopriv variant, nonce required, never cached, POST only. */
function ns_shield_2fa_ajax_guard() {
    nocache_headers();
    header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
    if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) { wp_send_json_error( array( 'message' => __( 'The request failed. Refresh the page and try again.', 'netsensai-shield' ) ), 405 ); }
    check_ajax_referer( 'nss_2fa_modal', 'nonce' );
    $user = wp_get_current_user();
    if ( ! $user->exists() ) { wp_send_json_error( array( 'message' => __( 'The request failed. Refresh the page and try again.', 'netsensai-shield' ) ), 403 ); }
    if ( ! ns_shield_2fa_engine_active() ) { wp_send_json_error( array( 'message' => __( '2FA is managed by the Two-Factor plugin until its data is imported and it is deactivated.', 'netsensai-shield' ) ), 409 ); }
    if ( 'none' === ns_shield_2fa_key_source() ) { wp_send_json_error( array( 'message' => __( 'Secrets cannot be encrypted on this site. See the 2FA settings.', 'netsensai-shield' ) ), 409 ); }
    return $user;
}

function ns_shield_2fa_ajax_setup_start() {
    $user = ns_shield_2fa_ajax_guard();
    $secret = ns_shield_2fa_setup_begin( $user );
    if ( is_wp_error( $secret ) ) { wp_send_json_error( array( 'message' => $secret->get_error_message(), 'code' => $secret->get_error_code() ), 409 ); }
    wp_send_json_success( array( 'uri' => ns_shield_2fa_otpauth_uri( $user, $secret ), 'key' => trim( chunk_split( $secret, 4, ' ' ) ) ) );
}
add_action( 'wp_ajax_nss_2fa_setup_start', 'ns_shield_2fa_ajax_setup_start' );

function ns_shield_2fa_ajax_setup_confirm() {
    $user = ns_shield_2fa_ajax_guard();
    $codes = ns_shield_2fa_setup_finish( $user, sanitize_text_field( wp_unslash( $_POST['nss2fa_code'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- ns_shield_2fa_ajax_guard() checked the nonce.
    if ( is_wp_error( $codes ) ) { wp_send_json_error( array( 'message' => $codes->get_error_message(), 'code' => $codes->get_error_code() ), 'nss_2fa_code' === $codes->get_error_code() ? 422 : 409 ); }
    $text = get_bloginfo( 'name' ) . ' — ' . __( 'backup codes', 'netsensai-shield' ) . "\n" . wp_date( 'Y-m-d H:i' ) . "\n\n" . implode( "\n", $codes ) . "\n";
    wp_send_json_success( array( 'codes' => array_values( $codes ), 'text' => $text ) );
}
add_action( 'wp_ajax_nss_2fa_setup_confirm', 'ns_shield_2fa_ajax_setup_confirm' );

/** Markup of the dialog, printed once in the admin footer, outside the settings form. Texts only: the key and QR code are filled in by the script after the nonce-checked request. */
function ns_shield_2fa_modal() {
    ?>
    <div id="nss-2fa-modal" class="nss-2fa-modal" hidden>
        <div class="nss-2fa-backdrop" data-nss-close></div>
        <div class="nss-2fa-dialog" role="dialog" aria-modal="true" aria-labelledby="nss-2fa-modal-title" tabindex="-1">
            <button type="button" class="nss-2fa-x" data-nss-close aria-label="<?php esc_attr_e( 'Close', 'netsensai-shield' ); ?>"><span aria-hidden="true">×</span></button>
            <h2 id="nss-2fa-modal-title"><?php esc_html_e( 'Set up 2FA', 'netsensai-shield' ); ?></h2>
            <div class="nss-2fa-alert" role="alert" hidden></div>
            <div data-nss-step="loading"><p><?php esc_html_e( 'Preparing your key…', 'netsensai-shield' ); ?></p></div>
            <div data-nss-step="setup" hidden>
                <p><?php esc_html_e( 'Two-factor sign-in asks for a code from your phone after your password. It works with Microsoft Authenticator, Google Authenticator, 2FAS and other TOTP apps.', 'netsensai-shield' ); ?></p>
                <ol class="nss-2fa-steps">
                    <li><?php esc_html_e( 'Open the authenticator app and add an account by scanning this QR code.', 'netsensai-shield' ); ?></li>
                    <li><?php esc_html_e( 'Enter the six-digit code the app shows and press “Activate 2FA”.', 'netsensai-shield' ); ?></li>
                    <li><?php esc_html_e( 'Save your backup codes: they are shown only once.', 'netsensai-shield' ); ?></li>
                </ol>
                <div class="nss-2fa-qrbox"><div id="nss-2fa-modal-qr" data-label="<?php esc_attr_e( 'QR code for the authenticator app', 'netsensai-shield' ); ?>"></div></div>
                <p><?php esc_html_e( 'Cannot scan? Enter this key manually (time-based):', 'netsensai-shield' ); ?><br><code id="nss-2fa-modal-key" class="nss-2fa-key"></code> <button type="button" class="nss-2fa-secondary nss-2fa-small" data-nss-copy="#nss-2fa-modal-key"><?php esc_html_e( 'Copy key', 'netsensai-shield' ); ?></button> <span class="nss-2fa-copied" role="status"></span></p>
                <p class="nss-2fa-muted"><?php esc_html_e( 'The QR code is created in your browser. The key is not sent to any external service.', 'netsensai-shield' ); ?></p>
                <form class="nss-2fa-form" autocomplete="off">
                    <label for="nss-2fa-modal-code"><?php esc_html_e( 'Code from the app', 'netsensai-shield' ); ?></label>
                    <input type="text" id="nss-2fa-modal-code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]*" maxlength="7" required>
                    <button type="submit" class="nss-2fa-primary"><?php esc_html_e( 'Activate 2FA', 'netsensai-shield' ); ?></button>
                    <button type="button" class="nss-2fa-secondary" data-nss-close><?php esc_html_e( 'Cancel', 'netsensai-shield' ); ?></button>
                </form>
            </div>
            <div data-nss-step="done" hidden>
                <p><strong><?php esc_html_e( 'Two-factor sign-in is on. Save your backup codes now — they are shown only once.', 'netsensai-shield' ); ?></strong></p>
                <p><?php esc_html_e( 'Each code works once. Store them somewhere safe, away from your phone.', 'netsensai-shield' ); ?></p>
                <pre id="nss-2fa-modal-codes" class="nss-2fa-codes"></pre>
                <p><button type="button" class="nss-2fa-secondary" data-nss-download="" data-nss-filename="backup-codes.txt"><?php esc_html_e( 'Download as text file', 'netsensai-shield' ); ?></button> <button type="button" class="nss-2fa-secondary" data-nss-print><?php esc_html_e( 'Print', 'netsensai-shield' ); ?></button> <button type="button" class="nss-2fa-primary" data-nss-finish><?php esc_html_e( 'I have saved the codes', 'netsensai-shield' ); ?></button></p>
            </div>
        </div>
    </div>
    <?php
}

// --- Administrator reset of another user's 2FA ---

function ns_shield_2fa_manage_url( $target ) {
    return add_query_arg( array( 'tab' => 'users', 'manage' => (int) $target ), ns_shield_2fa_account_url() );
}

function ns_shield_2fa_profile_section( $profile_user ) {
    if ( ! ns_shield_2fa_engine_active() ) { return; }
    $own = get_current_user_id() === $profile_user->ID; $on = ns_shield_2fa_user_enabled( $profile_user->ID );
    echo '<h2>' . esc_html__( 'Two-factor sign-in (Shield)', 'netsensai-shield' ) . '</h2><table class="form-table" role="presentation"><tr><th>' . esc_html__( 'Status', 'netsensai-shield' ) . '</th><td>';
    echo esc_html( $on ? __( 'On', 'netsensai-shield' ) : ( ns_shield_2fa_required( $profile_user->ID ) ? __( 'Setup required', 'netsensai-shield' ) : __( 'Off', 'netsensai-shield' ) ) ) . ' ';
    if ( $own ) {
        echo '<a class="button" href="' . esc_url( ns_shield_2fa_account_url() ) . '">' . esc_html__( 'Manage two-factor sign-in', 'netsensai-shield' ) . '</a>';
    } elseif ( current_user_can( 'nss_manage_user_2fa', $profile_user->ID ) ) {
        echo '<a class="button" href="' . esc_url( ns_shield_2fa_manage_url( $profile_user->ID ) ) . '">' . esc_html__( 'Manage 2FA of this user', 'netsensai-shield' ) . '</a>';
    }
    echo '</td></tr>';
    if ( $on ) { // K10C C6: the proof that ns_shield_2fa_email_change_guard() asks for.
        echo '<tr><th>' . esc_html__( 'Change of e-mail address', 'netsensai-shield' ) . '</th><td><p class="description">' . esc_html__( 'Changing the e-mail address of an account with two-factor sign-in needs your current password and a current code. Leave these fields empty for other changes.', 'netsensai-shield' ) . '</p>';
        ns_shield_2fa_confirm_fields( false );
        echo '</td></tr>';
    }
    echo '</table>';
}
add_action( 'show_user_profile', 'ns_shield_2fa_profile_section' );
add_action( 'edit_user_profile', 'ns_shield_2fa_profile_section' );

// --- K10C C6: a stolen session must not take over an account with 2FA by moving its e-mail address ---

/** User id whose new address was proven in this request (true), or the error of a refused proof (WP_Error). */
function ns_shield_2fa_email_proof( $user_id = null, $set = null ) {
    static $proof = array();
    if ( null !== $set ) { $proof[ (int) $user_id ] = $set; }
    return null === $user_id ? $proof : ( $proof[ (int) $user_id ] ?? null );
}

/** Does this change move the e-mail address of an account with 2FA? $new: the address being saved. */
function ns_shield_2fa_email_change_needs_proof( $user_id, $new ) {
    $user = get_userdata( (int) $user_id );
    return $user && ns_shield_2fa_engine_active() && '' !== (string) $new && 0 !== strcasecmp( (string) $new, $user->user_email ) && ns_shield_2fa_user_enabled( $user->ID );
}

/**
 * Profile screens: runs before core sends the confirmation of a new address (personal_options_update, priority 10) and before
 * edit_user() saves another user's. Without the proof of the person making the change, the address in the request is put back.
 */
function ns_shield_2fa_email_change_guard( $user_id ) {
    $new = isset( $_POST['email'] ) && is_string( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Core checked the profile nonce before this action.
    if ( ! ns_shield_2fa_email_change_needs_proof( $user_id, $new ) ) { return; }
    $confirmed = ns_shield_2fa_fresh_confirmation( wp_get_current_user() );
    ns_shield_2fa_email_proof( $user_id, $confirmed );
    if ( true === $confirmed ) { return; }
    $_POST['email'] = wp_slash( get_userdata( $user_id )->user_email ); // Core reads $_POST['email'] in both paths.
    ns_shield_2fa_log( $user_id, 'email_change_refused', get_current_user_id() === (int) $user_id ? 0 : get_current_user_id() );
}
add_action( 'personal_options_update', 'ns_shield_2fa_email_change_guard', 1 );
add_action( 'edit_user_profile_update', 'ns_shield_2fa_email_change_guard', 1 );

function ns_shield_2fa_email_change_errors( $errors ) {
    foreach ( ns_shield_2fa_email_proof() as $proof ) {
        if ( is_wp_error( $proof ) ) { $errors->add( 'nss_2fa_email', __( 'The e-mail address was not changed.', 'netsensai-shield' ) . ' ' . $proof->get_error_message() ); return; }
    }
}
add_action( 'user_profile_update_errors', 'ns_shield_2fa_email_change_errors' );

/**
 * Every other way to save a user (REST /wp/v2/users/me, WooCommerce account details, other plugins) keeps the old address of an account
 * with 2FA unless this request proved it. A confirmation link of core passes: its request was proven when it was sent. WP-CLI passes.
 */
function ns_shield_2fa_email_change_backstop( $data, $update = false, $user_id = null ) {
    if ( ! $update || ! $user_id || ! isset( $data['user_email'] ) || ( defined( 'WP_CLI' ) && WP_CLI ) || ! ns_shield_2fa_email_change_needs_proof( $user_id, $data['user_email'] ) ) { return $data; }
    if ( true === ns_shield_2fa_email_proof( $user_id ) ) { return $data; }
    $pending = get_user_meta( (int) $user_id, '_new_email', true );
    if ( is_array( $pending ) && isset( $pending['newemail'] ) && 0 === strcasecmp( (string) $pending['newemail'], (string) $data['user_email'] ) ) { return $data; }
    $data['user_email'] = get_userdata( (int) $user_id )->user_email;
    ns_shield_2fa_log( (int) $user_id, 'email_change_refused', get_current_user_id() === (int) $user_id ? 0 : get_current_user_id() );
    return $data;
}
add_filter( 'wp_pre_insert_user_data', 'ns_shield_2fa_email_change_backstop', 10, 3 );

/** After a change of address: codes by e-mail would go to the new mailbox, so that method is turned off and the old address is told. */
function ns_shield_2fa_email_changed( $user_id, $old_user_data ) {
    $user = get_userdata( $user_id );
    if ( ! $user || ! $old_user_data instanceof WP_User || 0 === strcasecmp( $user->user_email, $old_user_data->user_email ) || ! ns_shield_2fa_engine_active() ) { return; }
    $methods = ns_shield_2fa_methods( ns_shield_2fa_user_row( $user_id ) );
    if ( ! in_array( 'email', $methods, true ) ) { return; }
    ns_shield_2fa_update_user( $user_id, array( 'methods' => implode( ',', array_values( array_diff( $methods, array( 'email' ) ) ) ) ) );
    ns_shield_2fa_revoke_tokens( $user_id, array( 'email' ) );
    ns_shield_2fa_log( $user_id, 'email_off_address_changed' );
    $site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
    list( $subject, $body ) = ns_shield_ui_locale_run( ns_shield_ui_locale_for_user( $user ), static function () use ( $site ) {
        /* translators: %s: site name */
        return array( sprintf( __( '[%s] Sign-in codes by e-mail turned off', 'netsensai-shield' ), $site ), __( "The e-mail address of your account was changed, so sign-in codes are no longer sent by e-mail. Use your authenticator app or a backup code.\n\nIf you did not make this change, contact the site administrator now.", 'netsensai-shield' ) );
    } );
    wp_mail( $old_user_data->user_email, $subject, $body );
}
add_action( 'profile_update', 'ns_shield_2fa_email_changed', 20, 2 );

/** Ends every session and device of the user and requires a new setup at the next sign-in. $actor: a user id, or 'cli'. */
function ns_shield_2fa_reset_user( $user_id, $actor, $detail = '' ) {
    ns_shield_2fa_delete_user_data( $user_id );
    ns_shield_2fa_set_required( $user_id, (int) $actor );
    WP_Session_Tokens::get_instance( $user_id )->destroy_all();
    if ( 'cli' === $actor ) { ns_shield_2fa_log( $user_id, 'reset_by_cli' ); } else { ns_shield_2fa_log( $user_id, 'admin_reset', (int) $actor, $detail ); }
}
