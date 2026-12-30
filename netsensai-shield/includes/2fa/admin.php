<?php
/**
 * Shield 2FA: administrator settings (Users → Shield 2FA → Settings): key status, Two-Factor import, policy
 * (Application Passwords and trusted devices in Free and PRO; PRO adds role enforcement with a grace period) and the panel block with its setup modal.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function ns_shield_2fa_admin_cap() {
    return is_multisite() ? is_super_admin() : current_user_can( 'manage_options' );
}

function ns_shield_2fa_settings_url() {
    return ns_shield_2fa_tab_url( 'settings' );
}

/**
 * The old address users.php?page=nss-2fa-settings keeps working: the page stays registered (WordPress refuses unknown pages before any early hook)
 * but has no menu item, and opening it leads to the Settings tab.
 */
function ns_shield_2fa_settings_redirect() {
    wp_safe_redirect( ns_shield_2fa_settings_url() );
    exit;
}

function ns_shield_2fa_legacy_menu() {
    $hook = add_users_page( __( 'Shield 2FA', 'netsensai-shield' ), '', 'read', 'nss-2fa-settings', '__return_null' );
    if ( $hook ) { add_action( 'load-' . $hook, 'ns_shield_2fa_settings_redirect' ); }
    remove_submenu_page( 'users.php', 'nss-2fa-settings' );
}
add_action( 'admin_menu', 'ns_shield_2fa_legacy_menu', 20 );

function ns_shield_2fa_save_policy() {
    check_admin_referer( 'nss_2fa_policy' );
    if ( ! ns_shield_2fa_admin_cap() ) { wp_die( '', '', array( 'response' => 403 ) ); }
    $confirmed = ns_shield_2fa_fresh_confirmation( wp_get_current_user() );
    if ( is_wp_error( $confirmed ) ) { wp_die( esc_html( $confirmed->get_error_message() ), '', array( 'response' => 403, 'back_link' => true ) ); }
    ns_shield_2fa_policy_write( true );
    $roles = array_map( 'sanitize_key', (array) wp_unslash( $_POST['roles'] ?? array() ) );
    $known = array_keys( wp_roles()->get_names() );
    update_site_option( 'ns_shield_2fa_policy', array(
        'roles'         => array_values( array_intersect( $roles, $known ) ),
        'grace_days'    => max( 0, min( 90, absint( $_POST['grace_days'] ?? 7 ) ) ),
        'device_days'   => max( 0, min( 30, absint( $_POST['device_days'] ?? 0 ) ) ),
        'app_passwords' => 'block' === sanitize_key( wp_unslash( $_POST['app_passwords'] ?? '' ) ) ? 'block' : 'allow',
    ) );
    ns_shield_2fa_log( get_current_user_id(), 'policy_saved' );
    wp_safe_redirect( add_query_arg( 'nss_saved', '1', ns_shield_2fa_settings_url() ) );
    exit;
}
add_action( 'admin_post_nss_2fa_policy', 'ns_shield_2fa_save_policy' );

function ns_shield_2fa_run_import() {
    check_admin_referer( 'nss_2fa_import' );
    if ( ! ns_shield_2fa_admin_cap() ) { wp_die( '', '', array( 'response' => 403 ) ); }
    $confirmed = ns_shield_2fa_fresh_confirmation( wp_get_current_user() );
    if ( is_wp_error( $confirmed ) ) { wp_die( esc_html( $confirmed->get_error_message() ), '', array( 'response' => 403, 'back_link' => true ) ); }
    $report = ns_shield_2fa_import_two_factor( false );
    set_transient( 'nss_2fa_import_report_' . get_current_user_id(), array( 'imported' => $report['imported'], 'total' => $report['total'], 'skipped' => $report['skipped'] ), 10 * MINUTE_IN_SECONDS );
    wp_safe_redirect( add_query_arg( 'nss_import', '1', ns_shield_2fa_settings_url() ) );
    exit;
}
add_action( 'admin_post_nss_2fa_import', 'ns_shield_2fa_run_import' );

// --- Changes that need a proof even outside these forms ---

/** A browser request of a signed-in user. WP-CLI and cron have no password to give; shell access is outside the threat model. */
function ns_shield_2fa_guard_applies() {
    return is_user_logged_in() && ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! wp_doing_cron();
}

/** One proof per request: two guarded options in one save must not spend two codes. An empty password is no attempt, so an ordinary form never counts as a failure. */
function ns_shield_2fa_option_confirmation() {
    static $result = null;
    if ( null === $result ) {
        $result = empty( $_POST['nss2fa_password'] ) ? new WP_Error( 'nss_2fa_password', __( 'Enter your current password, and a current code if your account uses 2FA.', 'netsensai-shield' ) ) : ns_shield_2fa_fresh_confirmation( wp_get_current_user() ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Presence only; options.php checked the nonce.
    }
    return $result;
}

/** The new value with a proof in this request; the stored value and a message otherwise. */
function ns_shield_2fa_confirmed_value( $value, $old, $message ) {
    if ( ! ns_shield_2fa_guard_applies() ) { return $value; }
    $confirmed = ns_shield_2fa_option_confirmation();
    if ( true === $confirmed ) { return $value; }
    add_settings_error( 'ns_shield_options_group', 'nss_2fa_confirm', $message . ' ' . $confirmed->get_error_message() );
    return $old;
}

/** Turning this switch off lets application passwords work again: credentials that sign in without 2FA and outlive the session. */
function ns_shield_2fa_guard_app_passwords( $value, $old ) {
    return empty( $old ) || ! empty( $value ) ? $value : ns_shield_2fa_confirmed_value( $value, $old, __( 'Application passwords stay disabled.', 'netsensai-shield' ) );
}
add_filter( 'pre_update_option_ns_shield_app_passwords', 'ns_shield_2fa_guard_app_passwords', 999, 2 );

/** With this flag, deleting the plugin also drops every account's 2FA for good. */
function ns_shield_2fa_guard_delete_data( $value, $old ) {
    return ! empty( $old ) || empty( $value ) ? $value : ns_shield_2fa_confirmed_value( $value, $old, __( 'Removing all data on uninstall stays off.', 'netsensai-shield' ) );
}
add_filter( 'pre_update_option_ns_shield_delete_data_on_uninstall', 'ns_shield_2fa_guard_delete_data', 999, 2 );

/** On a single site the policy is an ordinary option, so options.php could write it. Only the policy form, after its proof, may do that in a browser. */
function ns_shield_2fa_policy_write( $set = null ) {
    static $allowed = false;
    if ( null !== $set ) { $allowed = (bool) $set; }
    return $allowed;
}

function ns_shield_2fa_guard_policy( $value, $old ) {
    return ! ns_shield_2fa_guard_applies() || ns_shield_2fa_policy_write() ? $value : $old;
}
add_filter( 'pre_update_option_ns_shield_2fa_policy', 'ns_shield_2fa_guard_policy', 999, 2 );

/** Options whose loss weakens the site: the security log says who turned them off. The notification bell shows it only to the same person. */
function ns_shield_2fa_watched_off_options() {
    return array( 'ns_shield_wp_api_json', 'ns_shield_xml_rpc', 'ns_shield_file_editor', 'ns_shield_app_passwords', 'ns_shield_security_headers', 'ns_shield_directory_indexing', 'ns_shield_default_admin', 'ns_shield_hsts', 'ns_shield_legacy_hsts_active', 'ns_shield_csp_header_light', 'ns_shield_csp_header_hard', 'ns_shield_csp_light', 'ns_shield_username_protection', 'ns_shield_preload_domain' );
}

function ns_shield_2fa_watched_any_options() {
    return array( 'ns_shield_login_url', 'ns_shield_login_url_enabled', 'ns_shield_new_admin_login', 'ns_shield_delete_data_on_uninstall' );
}

function ns_shield_2fa_watch_option( $old, $value, $option ) {
    $any = in_array( $option, ns_shield_2fa_watched_any_options(), true );
    if ( (int) get_site_option( 'ns_shield_2fa_db', 0 ) < NS_SHIELD_2FA_DB_MIN || ( ! $any && ( empty( $old ) || ! empty( $value ) ) ) ) { return; }
    ns_shield_2fa_log( get_current_user_id(), $any ? 'protection_changed' : 'protection_off', get_current_user_id(), $option );
}

foreach ( array_merge( ns_shield_2fa_watched_off_options(), ns_shield_2fa_watched_any_options() ) as $ns_shield_2fa_watched ) {
    add_action( 'update_option_' . $ns_shield_2fa_watched, 'ns_shield_2fa_watch_option', 10, 3 );
}
unset( $ns_shield_2fa_watched );

// --- Warnings for the states in which an account has less protection than it shows ---

/** While the Two-Factor plugin is active Shield asks nobody for a code, including accounts that have 2FA only in Shield. */
function ns_shield_2fa_conflict_notice() {
    global $wpdb;
    if ( ! ns_shield_2fa_two_factor_active() || ! ns_shield_2fa_admin_cap() || (int) get_site_option( 'ns_shield_2fa_db', 0 ) < NS_SHIELD_2FA_DB_MIN ) { return; }
    $count = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ns_shield_2fa_table( 'users' ) . " WHERE secret IS NOT NULL AND FIND_IN_SET('totp', methods)" ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table, fixed query; no secret is read.
    if ( ! $count ) { return; }
    /* translators: %d: number of accounts */
    $text = _n( 'The Two-Factor plugin is active, so Shield asks nobody for a code. %d account with 2FA in Shield now signs in with its password alone, unless it is also set up in Two-Factor. Deactivate one of the two plugins.', 'The Two-Factor plugin is active, so Shield asks nobody for a code. %d accounts with 2FA in Shield now sign in with their password alone, unless they are also set up in Two-Factor. Deactivate one of the two plugins.', $count, 'netsensai-shield' );
    echo '<div id="nss-2fa-conflict-notice" class="notice notice-error"><p>' . esc_html( sprintf( $text, $count ) ) . '</p></div>';
}
add_action( 'admin_notices', 'ns_shield_2fa_conflict_notice' );
add_action( 'network_admin_notices', 'ns_shield_2fa_conflict_notice' );

/** An installation activated on one site before the plugin became network-only keeps running that way: a sign-in on another site of the network skips the code here. */
function ns_shield_2fa_network_notice() {
    if ( ! is_multisite() || ! is_super_admin() || ! function_exists( 'ns_shield_panel_file' ) || is_plugin_active_for_network( plugin_basename( ns_shield_panel_file() ) ) ) { return; }
    echo '<div id="nss-2fa-network-notice" class="notice notice-error"><p>' . esc_html__( 'Shield runs on this site only. A sign-in on another site of the network skips the 2FA code here, because the session is shared. Activate Shield for the whole network.', 'netsensai-shield' ) . '</p></div>';
}
add_action( 'admin_notices', 'ns_shield_2fa_network_notice' );

/** Tab "Settings" (the page header and tabs come from the Shield 2FA page). */
function ns_shield_2fa_render_settings() {
    if ( ! ns_shield_2fa_admin_cap() ) { return; }
    $policy = ns_shield_2fa_policy(); $source = ns_shield_2fa_key_source();
    if ( isset( $_GET['nss_saved'] ) ) { echo '<div class="notice notice-success"><p>' . esc_html__( 'Settings saved.', 'netsensai-shield' ) . '</p></div>'; } // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.

    echo '<h2>' . esc_html__( 'Encryption key', 'netsensai-shield' ) . '</h2><p>';
    if ( 'constant' === $source ) { esc_html_e( 'Authenticator secrets are encrypted with the installation key from wp-config.php. Keep a copy of that key off this server.', 'netsensai-shield' ); }
    elseif ( 'salts' === $source ) { echo '<strong>' . esc_html__( 'Warning:', 'netsensai-shield' ) . '</strong> ' . esc_html__( 'Secrets are encrypted with a key derived from the WordPress salts. Changing the salts will make every authenticator setup unusable (users then sign in with backup codes and set up 2FA again). Add NETSENSAI_SHIELD_2FA_KEYS to wp-config.php (wp shield 2fa keygen), then run wp shield 2fa rekey.', 'netsensai-shield' ); }
    else { echo '<strong>' . esc_html__( 'Not available:', 'netsensai-shield' ) . '</strong> ' . esc_html__( 'No usable key. Define NETSENSAI_SHIELD_2FA_KEYS in wp-config.php or configure unique WordPress salts; until then nobody can turn on 2FA.', 'netsensai-shield' ); }
    echo '</p>';

    if ( ns_shield_2fa_pro_locked() ) {
        echo '<h2>' . esc_html__( 'Policy', 'netsensai-shield' ) . '</h2><p>' . esc_html__( 'Shield PRO is not active. Accounts with 2FA keep signing in with it. Role requirements and policy changes return after you activate the licence.', 'netsensai-shield' ) . '</p>';
        return;
    }

    ns_shield_2fa_render_import_section();

    echo '<h2>' . esc_html__( 'Policy', 'netsensai-shield' ) . '</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
    wp_nonce_field( 'nss_2fa_policy' );
    echo '<input type="hidden" name="action" value="nss_2fa_policy"><table class="form-table" role="presentation">';
    echo '<tr><th>' . esc_html__( 'Application Passwords', 'netsensai-shield' ) . '</th><td><select name="app_passwords"><option value="allow"' . selected( $policy['app_passwords'], 'allow', false ) . '>' . esc_html__( 'Allowed as separate integration credentials', 'netsensai-shield' ) . '</option><option value="block"' . selected( $policy['app_passwords'], 'block', false ) . '>' . esc_html__( 'Blocked for users with 2FA', 'netsensai-shield' ) . '</option></select><p class="description">' . esc_html__( 'The account password alone never works through XML-RPC or REST for users with 2FA.', 'netsensai-shield' ) . '</p></td></tr>';
    $devices_note = ns_shield_2fa_devices_allowed() ? '' : ' ' . __( 'Trusted devices need HTTPS, so they are off on this site for now.', 'netsensai-shield' );
    $stored = get_site_option( 'ns_shield_2fa_policy', null );
    $off_note = is_array( $stored ) && isset( $stored['device_days'] ) && 0 === (int) $stored['device_days'] ? ' <strong>' . esc_html__( 'A saved value of 0 keeps trusted devices off. Set 30 to offer “Trust this device for 30 days” at sign-in.', 'netsensai-shield' ) . '</strong>' : '';
    echo '<tr><th><label for="device_days">' . esc_html__( 'Trusted devices (days, 0 = off)', 'netsensai-shield' ) . '</label></th><td><input type="number" min="0" max="30" id="device_days" name="device_days" value="' . esc_attr( (string) $policy['device_days'] ) . '"><p class="description">' . esc_html__( 'Lets a user skip the code on a device they chose to trust, for at most this many days. The device never skips the password. Users can remove their devices, and an administrator can remove all of an account’s devices.', 'netsensai-shield' ) . esc_html( $devices_note ) . wp_kses_post( $off_note ) . '</p></td></tr>';
    if ( ns_shield_2fa_pro() ) {
        echo '<tr><th>' . esc_html__( 'Require 2FA for roles', 'netsensai-shield' ) . '</th><td>';
        foreach ( wp_roles()->get_names() as $role => $name ) { echo '<label style="display:block"><input type="checkbox" name="roles[]" value="' . esc_attr( $role ) . '"' . checked( in_array( $role, $policy['roles'], true ), true, false ) . '> ' . esc_html( ns_shield_role_name( $role, $name ) ) . '</label>'; }
        echo '</td></tr><tr><th><label for="grace_days">' . esc_html__( 'Grace period (days)', 'netsensai-shield' ) . '</label></th><td><input type="number" min="0" max="90" id="grace_days" name="grace_days" value="' . esc_attr( (string) $policy['grace_days'] ) . '"><p class="description">' . esc_html__( 'After it ends, users of these roles without 2FA can only open the 2FA setup page.', 'netsensai-shield' ) . '</p></td></tr>';
    } else {
        echo '<tr><th>' . esc_html__( 'PRO', 'netsensai-shield' ) . '</th><td>' . esc_html__( 'Requiring 2FA for whole roles, with a grace period, is available in Shield PRO. In every edition you can require 2FA for a single account on the Users tab.', 'netsensai-shield' ) . '</td></tr>';
    }
    echo '</table><p class="description">' . esc_html__( 'Saving the policy needs your current password, and a current code if your account uses 2FA.', 'netsensai-shield' ) . '</p>';
    ns_shield_2fa_confirm_fields();
    submit_button( __( 'Save 2FA policy', 'netsensai-shield' ) );
    echo '</form>';

}

function ns_shield_2fa_render_import_section() {
    $candidates = ns_shield_2fa_import_candidates();
    $report = get_transient( 'nss_2fa_import_report_' . get_current_user_id() );
    if ( ! $candidates && ! $report && ! ns_shield_2fa_two_factor_active() ) { return; }
    echo '<h2>' . esc_html__( 'Import from the Two-Factor plugin', 'netsensai-shield' ) . '</h2>';
    if ( is_array( $report ) ) {
        delete_transient( 'nss_2fa_import_report_' . get_current_user_id() );
        /* translators: 1: imported, 2: total */
        echo '<div class="notice notice-info inline"><p>' . esc_html( sprintf( __( 'Imported %1$d of %2$d users. Users keep their authenticator app entries and backup codes.', 'netsensai-shield' ), $report['imported'], $report['total'] ) ) . '</p>';
        if ( $report['skipped'] ) {
            echo '<ul>';
            foreach ( $report['skipped'] as $uid => $code ) { $u = get_userdata( (int) $uid ); echo '<li>' . esc_html( ( $u ? $u->user_login : '#' . (int) $uid ) . ': ' . ns_shield_2fa_import_reason_label( $code ) ) . '</li>'; }
            echo '</ul>';
        }
        echo '</div>';
    }
    echo '<p>' . esc_html__( 'Moves authenticator keys and backup codes into Shield (encrypted). Nobody has to scan a new QR code. Two-Factor data is not deleted; running the import again skips users already in Shield.', 'netsensai-shield' ) . '</p>';
    echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
    wp_nonce_field( 'nss_2fa_import' );
    echo '<input type="hidden" name="action" value="nss_2fa_import">';
    ns_shield_2fa_confirm_fields();
    /* translators: %d: users */
    submit_button( sprintf( __( 'Import %d users from Two-Factor', 'netsensai-shield' ), count( $candidates ) ), 'secondary', 'submit', false );
    echo '</form>';
    if ( ns_shield_2fa_two_factor_active() ) { echo '<p><strong>' . esc_html__( 'After the import, deactivate the Two-Factor plugin. Until then it keeps handling sign-in and Shield 2FA stays inactive.', 'netsensai-shield' ) . '</strong></p>'; }
}

/**
 * The panel page loads the modal's style always (the block's buttons use it) and its script only when the dialog is printed (same condition as in
 * ns_shield_2fa_panel_block()). The QR library is not loaded with the page: the script fetches it when the dialog opens.
 */
function ns_shield_2fa_panel_assets( $hook ) {
    if ( 'settings_page_secure-options' !== $hook || ! current_user_can( 'manage_options' ) || ! ns_shield_2fa_engine_active() ) { return; }
    if ( function_exists( 'ns_shield_panel_locked' ) && ns_shield_panel_locked() ) { return; } // PRO without a license shows no settings, so no 2FA block.
    if ( 'none' !== ns_shield_2fa_key_source() && ! ns_shield_2fa_user_enabled( get_current_user_id() ) ) { ns_shield_2fa_enqueue_assets( true ); return; }
    ns_shield_2fa_enqueue_style();
}
add_action( 'admin_enqueue_scripts', 'ns_shield_2fa_panel_assets' );

/** Block inside the main Shield panel (rendered inside its settings form: a button and links, no nested forms). */
function ns_shield_2fa_panel_block() {
    $user = wp_get_current_user(); $on = ns_shield_2fa_user_enabled( $user->ID );
    $can_setup = ns_shield_2fa_engine_active() && 'none' !== ns_shield_2fa_key_source();
    $description = __( 'Adds a second sign-in step with an authenticator app (QR code), backup codes and an optional email code. Built into Shield; no other plugin is needed.', 'netsensai-shield' );
    if ( $can_setup && ! $on ) { add_action( 'admin_footer', 'ns_shield_2fa_modal' ); }
    ?>
    <div class="nss-option nss-two-factor">
        <div class="nss-toggle"><span id="nss-2fa-title"><?php esc_html_e( 'Two-factor sign-in (2FA)', 'netsensai-shield' ); ?></span><span class="nss-toggle-control"><a class="nss-switch-button" role="switch" aria-checked="<?php echo $on ? 'true' : 'false'; ?>" aria-labelledby="nss-2fa-title" aria-describedby="nss-2fa-help" href="<?php echo esc_url( ns_shield_2fa_account_url() ); ?>"><span class="nss-slider" aria-hidden="true"></span><span><?php echo esc_html( $on ? __( 'On', 'netsensai-shield' ) : __( 'Off', 'netsensai-shield' ) ); ?></span></a><span class="nss-tooltip" aria-hidden="true"><?php echo esc_html( $description ); ?></span></span></div>
        <?php if ( function_exists( 'ns_shield_start_scene_button' ) ) { ns_shield_start_scene_button( '2fa' ); } ?>
        <details id="nss-2fa-details" class="nss-option-help"><summary><?php esc_html_e( 'Learn more', 'netsensai-shield' ); ?></summary><p id="nss-2fa-help" class="nss-muted"><?php echo esc_html( $description ); ?></p>
        <?php if ( ns_shield_2fa_two_factor_active() ) : ?><p role="alert"><?php esc_html_e( 'The Two-Factor plugin is active and still handles sign-in. Import its data in Shield 2FA settings, then deactivate it.', 'netsensai-shield' ); ?></p><?php endif; ?>
        <?php if ( 'salts' === ns_shield_2fa_key_source() ) : ?><p role="alert"><?php esc_html_e( 'Secrets use a key derived from the WordPress salts. Add a dedicated key in wp-config.php (see Shield 2FA settings).', 'netsensai-shield' ); ?></p><?php elseif ( 'none' === ns_shield_2fa_key_source() ) : ?><p role="alert"><?php esc_html_e( 'No encryption key is available, so 2FA cannot be turned on. See Shield 2FA settings.', 'netsensai-shield' ); ?></p><?php endif; ?>
        </details>
        <p class="nss-2fa-actions">
        <?php if ( $can_setup && ! $on ) : ?><a class="button button-primary" href="<?php echo esc_url( ns_shield_2fa_account_url() ); ?>" data-nss-2fa-open aria-haspopup="dialog"><?php esc_html_e( 'Set up 2FA', 'netsensai-shield' ); ?></a>
        <?php else : ?><a class="button" href="<?php echo esc_url( ns_shield_2fa_account_url() ); ?>"><?php esc_html_e( 'Manage my 2FA', 'netsensai-shield' ); ?></a><?php endif; ?>
        <?php if ( current_user_can( 'edit_users' ) ) : ?><a class="button" href="<?php echo esc_url( ns_shield_2fa_tab_url( 'users' ) ); ?>"><?php esc_html_e( '2FA of users', 'netsensai-shield' ); ?></a><?php endif; ?>
        <?php if ( ns_shield_2fa_admin_cap() ) : ?><a class="button" href="<?php echo esc_url( ns_shield_2fa_settings_url() ); ?>"><?php esc_html_e( 'Shield 2FA settings', 'netsensai-shield' ); ?></a><?php endif; ?>
        </p>
    </div>
    <?php
}
