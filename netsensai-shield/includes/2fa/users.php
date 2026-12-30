<?php
/**
 * Shield 2FA: the administrator's view of accounts (Users → Shield 2FA → Users, History) and the operations on one account.
 * Nothing here reads, decrypts or shows a key, QR code or code of another person: status comes from columns without secrets.
 * Every operation is a plain admin-post POST with its own nonce (nss_2fa_admin_<op>_<target>), a server-side capability check and a log entry.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'NS_SHIELD_2FA_PAGE_SIZE', 50 );
define( 'NS_SHIELD_2FA_DESTRUCTIVE_PER_HOUR', 5 );
define( 'NS_SHIELD_2FA_INVITES_PER_HOUR', 10 );

// --- Status, one query per page ---

/** active | required | off, from the user row and the flags only. $row: row of the 2FA users table or null. */
function ns_shield_2fa_account_status( $user, $row ) {
    $active = $row && ! empty( $row->has_secret ) && in_array( 'totp', ns_shield_2fa_methods( $row ), true );
    if ( $active ) { return 'active'; }
    return ns_shield_2fa_required( $user->ID ) || ( ns_shield_2fa_enforced( $user ) ) ? 'required' : 'off';
}

function ns_shield_2fa_status_label( $status ) {
    $labels = array( 'active' => __( 'Active', 'netsensai-shield' ), 'required' => __( 'Setup required', 'netsensai-shield' ), 'off' => __( 'Inactive', 'netsensai-shield' ) );
    return $labels[ $status ] ?? $labels['off'];
}

function ns_shield_2fa_status_badge( $status, $locked = false ) {
    return '<span class="nss-2fa-badge is-' . esc_attr( $status ) . '">' . esc_html( ns_shield_2fa_status_label( $status ) ) . '</span>' . ( $locked ? ' <span class="nss-2fa-muted">' . esc_html__( 'temporarily locked', 'netsensai-shield' ) . '</span>' : '' );
}

/** 2FA rows (no secret column is read) and live device counts for the given user ids: two queries for the whole page. */
function ns_shield_2fa_rows_for( array $ids ) {
    global $wpdb;
    $out = array( 'rows' => array(), 'devices' => array() );
    $ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
    if ( ! $ids ) { return $out; }
    $in = implode( ',', $ids ); // Integers only.
    foreach ( (array) $wpdb->get_results( 'SELECT user_id, methods, enrolled_at, locked_until, secret IS NOT NULL AS has_secret FROM ' . ns_shield_2fa_table( 'users' ) . ' WHERE user_id IN (' . $in . ')' ) as $r ) { $out['rows'][ (int) $r->user_id ] = $r; } // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table, integer ids only; the secret column is never selected.
    $days = ns_shield_2fa_device_days();
    if ( $days ) {
        foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, COUNT(*) AS n FROM ' . ns_shield_2fa_table( 'tokens' ) . " WHERE kind='device' AND user_id IN (" . $in . ') AND used_at IS NULL AND expires_at > %d AND created_at > %d GROUP BY user_id', time(), time() - $days * DAY_IN_SECONDS ) ) as $r ) { $out['devices'][ (int) $r->user_id ] = (int) $r->n; } // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table, integer ids only, values via prepare().
    }
    return $out;
}

// --- Rate limit for the operations that lower protection ---

function ns_shield_2fa_rate_hits( $actor, $group ) {
    $hits = get_site_transient( 'nss_2fa_rl_' . $group . '_' . (int) $actor );
    return array_values( array_filter( (array) $hits, static function ( $t ) { return (int) $t > time() - HOUR_IN_SECONDS; } ) );
}

function ns_shield_2fa_rate_left( $actor, $group, $max ) {
    return max( 0, $max - count( ns_shield_2fa_rate_hits( $actor, $group ) ) );
}

function ns_shield_2fa_rate_record( $actor, $group ) {
    $hits = ns_shield_2fa_rate_hits( $actor, $group ); $hits[] = time();
    set_site_transient( 'nss_2fa_rl_' . $group . '_' . (int) $actor, $hits, HOUR_IN_SECONDS );
}

/** K10C (C10): checks and records one use in a single locked step; false when the hour is used up (or the lock stays busy). */
function ns_shield_2fa_rate_take( $actor, $group, $max ) {
    return true === ns_shield_2fa_with_lock( 'rate-' . $group . '-' . (int) $actor, static function () use ( $actor, $group, $max ) {
        // A value cached at the start of this request may be older than the lock; read the stored list again.
        $name = '_site_transient_nss_2fa_rl_' . $group . '_' . (int) $actor;
        $prefix = is_multisite() ? get_current_network_id() . ':' : '';
        foreach ( array( $name, '_site_transient_timeout_nss_2fa_rl_' . $group . '_' . (int) $actor, 'alloptions', 'notoptions' ) as $key ) { wp_cache_delete( $prefix . $key, is_multisite() ? 'site-options' : 'options' ); }
        wp_cache_delete( 'nss_2fa_rl_' . $group . '_' . (int) $actor, 'site-transient' );
        if ( ! ns_shield_2fa_rate_left( $actor, $group, $max ) ) { return false; }
        ns_shield_2fa_rate_record( $actor, $group );
        return true;
    } );
}

// --- Messages shown after an operation (fixed list: nothing from the request is echoed) ---

function ns_shield_2fa_admin_messages() {
    return array(
        'require'        => array( 'success', __( 'Setup is now required for this account. The user must set up 2FA at the next sign-in.', 'netsensai-shield' ) ),
        'invite'         => array( 'success', __( 'Invitation sent. The account must also set up 2FA at the next sign-in. The message holds no key or QR code.', 'netsensai-shield' ) ),
        'invite_failed'  => array( 'warning', __( 'Setup is required for this account, but the invitation email could not be sent. Copy the link and send it yourself.', 'netsensai-shield' ) ),
        'reset'          => array( 'success', __( '2FA of this account was reset. Their sessions and trusted devices ended; they must set up 2FA again at the next sign-in.', 'netsensai-shield' ) ),
        'disable'        => array( 'success', __( '2FA of this account was turned off.', 'netsensai-shield' ) ),
        'devices'        => array( 'success', __( 'Trusted devices of this account were removed. A code is needed at its next sign-in.', 'netsensai-shield' ) ),
        'already_active' => array( 'error', __( 'This account already has 2FA.', 'netsensai-shield' ) ),
        'not_active'     => array( 'error', __( 'This account has no active 2FA to reset.', 'netsensai-shield' ) ),
        'nothing'        => array( 'error', __( 'This account has no 2FA and no requirement to turn off.', 'netsensai-shield' ) ),
        'no_key'         => array( 'error', __( 'Nobody can set up 2FA on this site yet: it has no usable encryption key. See the 2FA settings.', 'netsensai-shield' ) ),
        'also_apps'      => array( 'success', __( 'Application passwords of this account were removed.', 'netsensai-shield' ) ),
        'also_password'  => array( 'success', __( 'The password of this account was changed to a random one and the user received a reset link by email.', 'netsensai-shield' ) ),
        'also_password_failed' => array( 'warning', __( 'The password of this account was changed to a random one, but the reset link could not be sent. Use “Send password reset” on the Users screen.', 'netsensai-shield' ) ),
        'reason'         => array( 'error', __( 'Enter a reason for turning off 2FA (up to 120 characters).', 'netsensai-shield' ) ),
    );
}

/** $also: further fixed messages about the same operation. */
function ns_shield_2fa_manage_done_url( $target, $code, array $also = array() ) {
    return add_query_arg( array_filter( array( 'nss_done' => $code, 'nss_also' => implode( ',', $also ) ) ), ns_shield_2fa_manage_url( $target ) );
}

// --- Operations: admin-post handlers ---

/** Nonce, capability and engine check shared by every operation. Returns the target id. */
function ns_shield_2fa_admin_target( $op ) {
    $target = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The nonce is bound to this value and checked next.
    check_admin_referer( 'nss_2fa_admin_' . $op . '_' . $target );
    if ( ! $target || ! ns_shield_2fa_engine_active() || ! get_userdata( $target ) || ! current_user_can( 'nss_manage_user_2fa', $target ) ) {
        wp_die( esc_html__( 'You are not allowed to manage two-factor sign-in for this user.', 'netsensai-shield' ), '', array( 'response' => 403 ) );
    }
    return $target;
}

function ns_shield_2fa_admin_refuse_rate() {
    wp_die( esc_html__( 'Too many changes of this kind in the last hour. Try again later.', 'netsensai-shield' ), '', array( 'response' => 429, 'back_link' => true ) );
}

/** The proof for operations that lower protection: password plus a current code, in this same request. */
function ns_shield_2fa_admin_confirm() {
    $confirmed = ns_shield_2fa_fresh_confirmation( wp_get_current_user() );
    if ( is_wp_error( $confirmed ) ) { wp_die( esc_html( $confirmed->get_error_message() ), '', array( 'response' => 403, 'back_link' => true ) ); }
}

/** Short free text from the form, for the history. Passwords and codes do not belong here and the form says so. */
function ns_shield_2fa_admin_reason() {
    return mb_substr( trim( sanitize_text_field( wp_unslash( $_POST['nss2fa_reason'] ?? '' ) ) ), 0, 120 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked by the caller.
}

/** A checkbox of the operation form. */
function ns_shield_2fa_admin_flag( $name ) {
    return ! empty( $_POST[ $name ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked by the caller.
}

/** How many application passwords were removed. They sign in without 2FA, so a reset alone would leave them working. */
function ns_shield_2fa_remove_app_passwords( $user_id, $actor ) {
    $removed = WP_Application_Passwords::delete_all_application_passwords( $user_id );
    if ( is_wp_error( $removed ) || ! $removed ) { return 0; }
    ns_shield_2fa_log( $user_id, 'admin_app_passwords_removed', (int) $actor, (string) (int) $removed );
    return (int) $removed;
}

/** The old password stops working and the owner sets a new one through the emailed link. True when the link went out. */
function ns_shield_2fa_force_password_change( $user_id, $actor ) {
    $user = get_userdata( $user_id );
    wp_set_password( wp_generate_password( 64, true, true ), $user_id );
    ns_shield_2fa_log( $user_id, 'admin_password_forced', (int) $actor );
    return function_exists( 'retrieve_password' ) && true === retrieve_password( $user->user_login );
}

/** Setup is impossible without a key, so a requirement would promise something nobody can do. */
function ns_shield_2fa_admin_refuse_no_key( $target ) {
    if ( 'none' === ns_shield_2fa_key_source() ) { wp_safe_redirect( ns_shield_2fa_manage_done_url( $target, 'no_key' ) ); exit; }
}

function ns_shield_2fa_admin_require() {
    $target = ns_shield_2fa_admin_target( 'require' );
    ns_shield_2fa_admin_refuse_no_key( $target );
    if ( ns_shield_2fa_user_enabled( $target ) ) { wp_safe_redirect( ns_shield_2fa_manage_done_url( $target, 'already_active' ) ); exit; }
    ns_shield_2fa_set_required( $target, get_current_user_id() );
    ns_shield_2fa_log( $target, 'admin_require', get_current_user_id() );
    wp_safe_redirect( ns_shield_2fa_manage_done_url( $target, 'require' ) );
    exit;
}
add_action( 'admin_post_nss_2fa_require', 'ns_shield_2fa_admin_require' );

/** The link carries no token, key or QR code: it is the sign-in address. The password is the proof, and the setup page follows it. */
function ns_shield_2fa_invite_link() {
    return wp_login_url();
}

function ns_shield_2fa_admin_invite() {
    $target = ns_shield_2fa_admin_target( 'invite' );
    ns_shield_2fa_admin_refuse_no_key( $target );
    $actor = get_current_user_id();
    if ( ns_shield_2fa_user_enabled( $target ) ) { wp_safe_redirect( ns_shield_2fa_manage_done_url( $target, 'already_active' ) ); exit; }
    if ( ! ns_shield_2fa_rate_take( $actor, 'invite', NS_SHIELD_2FA_INVITES_PER_HOUR ) ) { ns_shield_2fa_admin_refuse_rate(); }
    $user = get_userdata( $target );
    ns_shield_2fa_set_required( $target, $actor );
    // The message is in the language of the person who receives it, not of the administrator who sends it.
    list( $subject, $body ) = ns_shield_ui_locale_run( ns_shield_ui_locale_for_user( $user ), static function () {
        /* translators: %s: site name */
        $subject = sprintf( __( '[%s] Set up two-factor sign-in', 'netsensai-shield' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
        $body = __( 'An administrator asks you to set up two-factor sign-in for your account.', 'netsensai-shield' ) . "\n\n"
            . __( 'Sign in with your username and password. You will be taken straight to the setup page, where your own QR code is shown. Scan it with an authenticator app, for example Microsoft Authenticator, Google Authenticator or 2FAS.', 'netsensai-shield' ) . "\n\n"
            . ns_shield_2fa_invite_link() . "\n\n"
            . __( 'This message contains no key, code or QR code. Nobody, including administrators, can see your key.', 'netsensai-shield' ) . "\n";
        return array( $subject, $body );
    } );
    $sent = wp_mail( $user->user_email, $subject, $body );
    ns_shield_2fa_log( $target, 'admin_invite', $actor, $sent ? '' : 'mail failed' );
    wp_safe_redirect( ns_shield_2fa_manage_done_url( $target, $sent ? 'invite' : 'invite_failed' ) );
    exit;
}
add_action( 'admin_post_nss_2fa_invite', 'ns_shield_2fa_admin_invite' );

function ns_shield_2fa_admin_reset() {
    $target = ns_shield_2fa_admin_target( 'reset' );
    $actor = get_current_user_id();
    if ( ! ns_shield_2fa_rate_left( $actor, 'destroy', NS_SHIELD_2FA_DESTRUCTIVE_PER_HOUR ) ) { ns_shield_2fa_admin_refuse_rate(); }
    ns_shield_2fa_admin_confirm();
    if ( ! ns_shield_2fa_user_enabled( $target ) ) { wp_safe_redirect( ns_shield_2fa_manage_done_url( $target, 'not_active' ) ); exit; }
    if ( ! ns_shield_2fa_rate_take( $actor, 'destroy', NS_SHIELD_2FA_DESTRUCTIVE_PER_HOUR ) ) { ns_shield_2fa_admin_refuse_rate(); }
    ns_shield_2fa_reset_user( $target, $actor, ns_shield_2fa_admin_reason() );
    $also = array();
    if ( ns_shield_2fa_admin_flag( 'nss2fa_remove_apps' ) && ns_shield_2fa_remove_app_passwords( $target, $actor ) ) { $also[] = 'also_apps'; }
    if ( ns_shield_2fa_admin_flag( 'nss2fa_force_password' ) ) { $also[] = ns_shield_2fa_force_password_change( $target, $actor ) ? 'also_password' : 'also_password_failed'; }
    wp_safe_redirect( ns_shield_2fa_manage_done_url( $target, 'reset', $also ) );
    exit;
}
add_action( 'admin_post_nss_2fa_reset', 'ns_shield_2fa_admin_reset' );

/** Removes the 2FA data and the requirement of an account and ends its sessions. $actor: a user id. */
function ns_shield_2fa_disable_user( $user_id, $actor, $reason ) {
    ns_shield_2fa_delete_user_data( $user_id );
    ns_shield_2fa_clear_required( $user_id );
    WP_Session_Tokens::get_instance( $user_id )->destroy_all();
    ns_shield_2fa_log( $user_id, 'admin_disable', (int) $actor, $reason );
}

function ns_shield_2fa_admin_disable() {
    $target = ns_shield_2fa_admin_target( 'disable' );
    $actor = get_current_user_id();
    if ( ! ns_shield_2fa_rate_left( $actor, 'destroy', NS_SHIELD_2FA_DESTRUCTIVE_PER_HOUR ) ) { ns_shield_2fa_admin_refuse_rate(); }
    ns_shield_2fa_admin_confirm();
    $reason = ns_shield_2fa_admin_reason();
    if ( '' === $reason ) { wp_safe_redirect( ns_shield_2fa_manage_done_url( $target, 'reason' ) ); exit; }
    if ( ! ns_shield_2fa_user_enabled( $target ) && ! ns_shield_2fa_required( $target ) ) { wp_safe_redirect( ns_shield_2fa_manage_done_url( $target, 'nothing' ) ); exit; }
    if ( ! ns_shield_2fa_rate_take( $actor, 'destroy', NS_SHIELD_2FA_DESTRUCTIVE_PER_HOUR ) ) { ns_shield_2fa_admin_refuse_rate(); }
    ns_shield_2fa_disable_user( $target, $actor, $reason );
    $also = ns_shield_2fa_admin_flag( 'nss2fa_remove_apps' ) && ns_shield_2fa_remove_app_passwords( $target, $actor ) ? array( 'also_apps' ) : array();
    wp_safe_redirect( ns_shield_2fa_manage_done_url( $target, 'disable', $also ) );
    exit;
}
add_action( 'admin_post_nss_2fa_disable', 'ns_shield_2fa_admin_disable' );

/** Raises protection (every device needs a code again), so no password. */
function ns_shield_2fa_admin_devices() {
    $target = ns_shield_2fa_admin_target( 'devices' );
    ns_shield_2fa_revoke_tokens( $target, array( 'device' ) );
    ns_shield_2fa_log( $target, 'admin_devices_revoked', get_current_user_id() );
    wp_safe_redirect( ns_shield_2fa_manage_done_url( $target, 'devices' ) );
    exit;
}
add_action( 'admin_post_nss_2fa_devices', 'ns_shield_2fa_admin_devices' );

// --- Views ---

function ns_shield_2fa_render_done_notice() {
    $code = isset( $_GET['nss_done'] ) ? sanitize_key( wp_unslash( $_GET['nss_done'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only: picks a fixed message.
    $also = isset( $_GET['nss_also'] ) ? explode( ',', sanitize_text_field( wp_unslash( $_GET['nss_also'] ) ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only: picks fixed messages.
    $messages = ns_shield_2fa_admin_messages();
    foreach ( array_merge( array( $code ), $also ) as $key ) {
        if ( isset( $messages[ $key ] ) ) { echo '<div class="notice notice-' . esc_attr( $messages[ $key ][0] ) . '"><p>' . esc_html( $messages[ $key ][1] ) . '</p></div>'; }
    }
}

/** Tab "Users": table of accounts, 50 per page, with search. */
function ns_shield_2fa_render_users() {
    $search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
    $paged = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging.
    $args = array( 'number' => NS_SHIELD_2FA_PAGE_SIZE, 'paged' => $paged, 'orderby' => 'login', 'order' => 'ASC', 'count_total' => true );
    if ( '' !== $search ) { $args['search'] = '*' . $search . '*'; $args['search_columns'] = array( 'user_login', 'user_nicename', 'user_email', 'display_name' ); }
    $query = new WP_User_Query( $args );
    $users = (array) $query->get_results(); $total = (int) $query->get_total();
    $data = ns_shield_2fa_rows_for( wp_list_pluck( $users, 'ID' ) );
    $devices_on = (bool) ns_shield_2fa_device_days(); $format = get_option( 'date_format' ); $me = get_current_user_id();
    ns_shield_2fa_render_done_notice();
    echo '<p class="description">' . esc_html__( 'Status is read without opening any key. Shield never shows another person’s key or QR code: each user sets up their own.', 'netsensai-shield' ) . '</p>';
    echo '<form method="get" class="nss-2fa-search"><input type="hidden" name="page" value="nss-2fa"><input type="hidden" name="tab" value="users"><label class="screen-reader-text" for="nss-2fa-search">' . esc_html__( 'Search users', 'netsensai-shield' ) . '</label><input type="search" id="nss-2fa-search" name="s" value="' . esc_attr( $search ) . '"> <button class="button">' . esc_html__( 'Search users', 'netsensai-shield' ) . '</button></form>';
    echo '<table class="widefat striped nss-2fa-table"><thead><tr><th scope="col">' . esc_html__( 'User', 'netsensai-shield' ) . '</th><th scope="col">' . esc_html__( 'Role', 'netsensai-shield' ) . '</th><th scope="col">' . esc_html__( '2FA status', 'netsensai-shield' ) . '</th><th scope="col">' . esc_html__( 'Activated', 'netsensai-shield' ) . '</th><th scope="col">' . esc_html__( 'Trusted devices', 'netsensai-shield' ) . '</th><th scope="col">' . esc_html__( 'Manage', 'netsensai-shield' ) . '</th></tr></thead><tbody>';
    if ( ! $users ) { echo '<tr><td colspan="6">' . esc_html__( 'No users found.', 'netsensai-shield' ) . '</td></tr>'; }
    foreach ( $users as $u ) {
        $row = $data['rows'][ $u->ID ] ?? null; $status = ns_shield_2fa_account_status( $u, $row );
        $roles = array_map( static function ( $role ) { $names = wp_roles()->get_names(); return isset( $names[ $role ] ) ? ns_shield_role_name( $role, $names[ $role ] ) : $role; }, (array) $u->roles );
        echo '<tr><td><strong>' . esc_html( $u->user_login ) . '</strong>' . ( $u->display_name && $u->display_name !== $u->user_login ? '<br><span class="nss-2fa-muted">' . esc_html( $u->display_name ) . '</span>' : '' ) . '</td><td>' . esc_html( implode( ', ', $roles ) ) . '</td><td>' . wp_kses_post( ns_shield_2fa_status_badge( $status, $row && (int) $row->locked_until > time() ) ) . '</td><td>' . esc_html( 'active' === $status && $row->enrolled_at ? ns_shield_date( $format, (int) $row->enrolled_at ) : '—' ) . '</td><td>' . esc_html( $devices_on ? (string) ( $data['devices'][ $u->ID ] ?? 0 ) : '—' ) . '</td><td>';
        if ( $u->ID === $me ) { echo '<a href="' . esc_url( ns_shield_2fa_tab_url( 'me' ) ) . '">' . esc_html__( 'My 2FA', 'netsensai-shield' ) . '</a>'; }
        elseif ( current_user_can( 'nss_manage_user_2fa', $u->ID ) ) { echo '<a class="button button-small" href="' . esc_url( ns_shield_2fa_manage_url( $u->ID ) ) . '">' . esc_html__( 'Manage', 'netsensai-shield' ) . '<span class="screen-reader-text"> ' . esc_html( $u->user_login ) . '</span></a>'; }
        else { echo '—'; }
        echo '</td></tr>';
    }
    echo '</tbody></table>';
    $pages = (int) ceil( $total / NS_SHIELD_2FA_PAGE_SIZE );
    if ( $pages > 1 ) {
        $links = paginate_links( array( 'base' => add_query_arg( 'paged', '%#%', ns_shield_2fa_tab_url( 'users', array( 's' => $search ) ) ), 'format' => '', 'current' => $paged, 'total' => $pages, 'type' => 'plain' ) );
        echo '<p class="nss-2fa-pages">' . wp_kses_post( (string) $links ) . '</p>';
    }
}

/** Form: one POST per operation, each with its own nonce. */
function ns_shield_2fa_manage_form_open( $op, $target ) {
    echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" autocomplete="off" class="nss-2fa-op"><input type="hidden" name="action" value="nss_2fa_' . esc_attr( $op ) . '"><input type="hidden" name="user_id" value="' . (int) $target . '">';
    wp_nonce_field( 'nss_2fa_admin_' . $op . '_' . $target );
}

/** Checked by default: after a reset or turn-off an application password would still sign in without a code. */
function ns_shield_2fa_remove_apps_field() {
    echo '<p><label><input type="checkbox" name="nss2fa_remove_apps" value="1" checked> ' . esc_html__( 'Also remove this user’s application passwords', 'netsensai-shield' ) . '</label></p>';
}

/** Account view (Users tab, manage=<id>). Operations that lower protection take the administrator's password and code in the same request. */
function ns_shield_2fa_render_manage_user( $target ) {
    $user = get_userdata( $target );
    if ( ! $user ) { return; }
    $data = ns_shield_2fa_rows_for( array( $target ) ); $row = $data['rows'][ $target ] ?? null; $status = ns_shield_2fa_account_status( $user, $row );
    $flag = ns_shield_2fa_required( $target ); $format = get_option( 'date_format' );
    $left = ns_shield_2fa_rate_left( get_current_user_id(), 'destroy', NS_SHIELD_2FA_DESTRUCTIVE_PER_HOUR );
    ns_shield_2fa_render_done_notice();
    /* translators: %s: user login */
    echo '<h2>' . esc_html( sprintf( __( '2FA of %s', 'netsensai-shield' ), $user->user_login ) ) . '</h2>';
    echo '<p><a href="' . esc_url( ns_shield_2fa_tab_url( 'users' ) ) . '">← ' . esc_html__( 'Back to users', 'netsensai-shield' ) . '</a></p>';
    echo '<table class="form-table nss-2fa-facts" role="presentation"><tr><th scope="row">' . esc_html__( '2FA status', 'netsensai-shield' ) . '</th><td>' . wp_kses_post( ns_shield_2fa_status_badge( $status, $row && (int) $row->locked_until > time() ) ) . '</td></tr>';
    if ( 'active' === $status && $row->enrolled_at ) { echo '<tr><th scope="row">' . esc_html__( 'Activated', 'netsensai-shield' ) . '</th><td>' . esc_html( ns_shield_date( $format, (int) $row->enrolled_at ) ) . '</td></tr>'; }
    if ( $flag ) {
        $by = get_userdata( (int) $flag['by'] );
        /* translators: 1: date, 2: administrator login */
        echo '<tr><th scope="row">' . esc_html__( 'Requirement', 'netsensai-shield' ) . '</th><td>' . esc_html( sprintf( __( 'Required on %1$s by %2$s', 'netsensai-shield' ), ns_shield_date( $format, (int) $flag['at'] ), $by ? $by->user_login : '—' ) ) . '</td></tr>';
    }
    if ( ns_shield_2fa_device_days() ) { echo '<tr><th scope="row">' . esc_html__( 'Trusted devices', 'netsensai-shield' ) . '</th><td>' . (int) ( $data['devices'][ $target ] ?? 0 ) . '</td></tr>'; }
    echo '</table>';
    if ( ! ns_shield_2fa_user_enabled( get_current_user_id() ) ) { echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Your own account has no two-factor sign-in, so only your password protects these operations. Turn on 2FA for your account.', 'netsensai-shield' ) . '</p></div>'; }
    $active = 'active' === $status;

    if ( $active ) {
        ns_shield_2fa_manage_form_open( 'reset', $target );
        echo '<h3>' . esc_html__( 'Reset 2FA', 'netsensai-shield' ) . '</h3><p>' . esc_html__( 'Their sessions and trusted devices will be ended and their app key removed. They must set up 2FA again at the next sign-in.', 'netsensai-shield' ) . '</p>';
        echo '<p><label>' . esc_html__( 'Reason (optional, shown in the history)', 'netsensai-shield' ) . '<br><input type="text" name="nss2fa_reason" maxlength="120" class="regular-text"></label><br><span class="description">' . esc_html__( 'Do not enter passwords or codes.', 'netsensai-shield' ) . '</span></p>';
        ns_shield_2fa_remove_apps_field();
        echo '<p><label><input type="checkbox" name="nss2fa_force_password" value="1"> ' . esc_html__( 'Force a password change', 'netsensai-shield' ) . '</label><br><span class="description">' . esc_html__( 'Recommended if the account may have been taken over: anyone who knows the password could set up 2FA first. The current password stops working and the user receives a reset link by email.', 'netsensai-shield' ) . '</span></p>';
        ns_shield_2fa_confirm_fields();
        echo '<p><button class="button button-link-delete">' . esc_html__( 'Reset 2FA', 'netsensai-shield' ) . '</button></p></form>';
    } else {
        echo '<h3>' . esc_html__( 'Require 2FA', 'netsensai-shield' ) . '</h3><p>' . esc_html__( 'At the next sign-in this user can only open the 2FA setup page until they have set up their own authenticator app. You never see their key.', 'netsensai-shield' ) . '</p>';
        if ( ! $flag ) { ns_shield_2fa_manage_form_open( 'require', $target ); echo '<p><button class="button button-primary">' . esc_html__( 'Require setup at next sign-in', 'netsensai-shield' ) . '</button></p></form>'; }
        ns_shield_2fa_manage_form_open( 'invite', $target );
        echo '<p><button class="button">' . esc_html( $flag ? __( 'Send the invitation again', 'netsensai-shield' ) : __( 'Require and send invitation', 'netsensai-shield' ) ) . '</button></p></form>';
        $link = ns_shield_2fa_invite_link();
        echo '<p><label for="nss-2fa-link">' . esc_html__( 'Link for a messenger (the sign-in address; it contains no key or QR code)', 'netsensai-shield' ) . '</label><br><input type="text" id="nss-2fa-link" class="large-text" readonly value="' . esc_attr( $link ) . '"> <button type="button" class="button" data-nss-copy="#nss-2fa-link">' . esc_html__( 'Copy link', 'netsensai-shield' ) . '</button> <span class="nss-2fa-copied" role="status"></span></p>';
        ns_shield_2fa_enqueue_assets();
    }

    if ( $active && ns_shield_2fa_device_days() ) {
        ns_shield_2fa_manage_form_open( 'devices', $target );
        echo '<h3>' . esc_html__( 'Trusted devices', 'netsensai-shield' ) . '</h3><p>' . esc_html__( 'Every device of this user will ask for a code at the next sign-in.', 'netsensai-shield' ) . '</p><p><button class="button">' . esc_html__( 'Remove all trusted devices', 'netsensai-shield' ) . '</button></p></form>';
    }

    if ( $active || $flag ) {
        ns_shield_2fa_manage_form_open( 'disable', $target );
        echo '<h3>' . esc_html__( 'Turn off 2FA', 'netsensai-shield' ) . '</h3><p>' . esc_html__( 'Removes their 2FA and the requirement, and ends their sessions. Use it only when justified: the account is then protected by its password only.', 'netsensai-shield' ) . '</p>';
        if ( ns_shield_2fa_enforced( $user ) ) { echo '<p class="description">' . esc_html__( 'This user’s role requires 2FA, so the setup will be requested again after the grace period.', 'netsensai-shield' ) . '</p>'; }
        echo '<p><label>' . esc_html__( 'Reason (required, shown in the history)', 'netsensai-shield' ) . '<br><input type="text" name="nss2fa_reason" maxlength="120" class="regular-text" required></label><br><span class="description">' . esc_html__( 'Do not enter passwords or codes.', 'netsensai-shield' ) . '</span></p>';
        ns_shield_2fa_remove_apps_field();
        ns_shield_2fa_confirm_fields();
        echo '<p><button class="button button-link-delete">' . esc_html__( 'Turn off 2FA', 'netsensai-shield' ) . '</button></p></form>';
    }
    /* translators: 1: operations left, 2: limit per hour */
    echo '<p class="description">' . esc_html( sprintf( __( 'Reset and turn-off operations left this hour: %1$d of %2$d.', 'netsensai-shield' ), $left, NS_SHIELD_2FA_DESTRUCTIVE_PER_HOUR ) ) . '</p>';
}

// --- History ---

function ns_shield_2fa_event_labels() {
    return array(
        'enrolled' => __( 'Turned on', 'netsensai-shield' ), 'replaced' => __( 'Phone changed', 'netsensai-shield' ), 'disabled' => __( 'Turned off by the user', 'netsensai-shield' ),
        'backup_regenerated' => __( 'New backup codes', 'netsensai-shield' ), 'email_on' => __( 'Email codes on', 'netsensai-shield' ), 'email_off' => __( 'Email codes off', 'netsensai-shield' ),
        'device_trusted' => __( 'Device trusted', 'netsensai-shield' ), 'device_removed' => __( 'Device removed', 'netsensai-shield' ),
        'devices_revoked_password' => __( 'Devices removed after password change', 'netsensai-shield' ),
        'admin_require' => __( 'Setup required', 'netsensai-shield' ), 'admin_invite' => __( 'Invitation sent', 'netsensai-shield' ), 'admin_reset' => __( '2FA reset', 'netsensai-shield' ),
        'admin_disable' => __( '2FA turned off by an administrator', 'netsensai-shield' ), 'admin_devices_revoked' => __( 'Trusted devices removed by an administrator', 'netsensai-shield' ),
        'reset_by_cli' => __( '2FA reset (WP-CLI)', 'netsensai-shield' ), 'policy_saved' => __( '2FA policy saved', 'netsensai-shield' ), 'imported_two_factor' => __( 'Imported from Two-Factor', 'netsensai-shield' ),
        'admin_app_passwords_removed' => __( 'Application passwords removed by an administrator', 'netsensai-shield' ), 'admin_password_forced' => __( 'Password change forced by an administrator', 'netsensai-shield' ),
        'protection_off' => __( 'Protection turned off', 'netsensai-shield' ), 'protection_changed' => __( 'Protection setting changed', 'netsensai-shield' ),
        'app_password_created' => __( 'Application password created', 'netsensai-shield' ), 'login_foreign' => __( 'Sign-in without Shield', 'netsensai-shield' ), 'locked' => __( 'Account locked after failed codes', 'netsensai-shield' ),
    );
}

/** Tab "History": 2FA events of the last 90 days. Hashes, secrets and codes are not in the log. */
function ns_shield_2fa_render_history() {
    global $wpdb;
    $paged = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging.
    $labels = ns_shield_2fa_event_labels(); $extended = ns_shield_2fa_log_extended();
    $names = array_keys( $labels ); $placeholders = implode( ',', array_fill( 0, count( $names ), '%s' ) );
    $where = 'event IN (' . $placeholders . ") OR event LIKE 'reset\\_by\\_%'";
    $total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . ns_shield_2fa_table( 'log' ) . ' WHERE ' . $where, $names ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table; values via prepare(); placeholders built from a fixed list.
    $cols = $extended ? 'id, user_id, event, created_at, actor_id, detail' : 'id, user_id, event, created_at';
    $rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT ' . $cols . ' FROM ' . ns_shield_2fa_table( 'log' ) . ' WHERE ' . $where . ' ORDER BY id DESC LIMIT %d OFFSET %d', array_merge( $names, array( NS_SHIELD_2FA_PAGE_SIZE, ( $paged - 1 ) * NS_SHIELD_2FA_PAGE_SIZE ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table; values via prepare(); columns from two fixed lists.
    echo '<p class="description">' . esc_html__( 'Operations on two-factor sign-in during the last 90 days. The log holds no keys, codes or passwords.', 'netsensai-shield' ) . '</p>';
    echo '<table class="widefat striped nss-2fa-table"><thead><tr><th scope="col">' . esc_html__( 'When', 'netsensai-shield' ) . '</th><th scope="col">' . esc_html__( 'Account', 'netsensai-shield' ) . '</th><th scope="col">' . esc_html__( 'Event', 'netsensai-shield' ) . '</th><th scope="col">' . esc_html__( 'By', 'netsensai-shield' ) . '</th><th scope="col">' . esc_html__( 'Reason', 'netsensai-shield' ) . '</th></tr></thead><tbody>';
    if ( ! $rows ) { echo '<tr><td colspan="5">' . esc_html__( 'No events yet.', 'netsensai-shield' ) . '</td></tr>'; }
    $cache = array(); $settings = function_exists( 'ns_shield_panel_setting_labels' ) ? ns_shield_panel_setting_labels() : array();
    $login = static function ( $id ) use ( &$cache ) {
        if ( ! $id ) { return '—'; }
        if ( ! isset( $cache[ $id ] ) ) { $u = get_userdata( $id ); $cache[ $id ] = $u ? $u->user_login : '#' . $id; }
        return $cache[ $id ];
    };
    foreach ( $rows as $r ) {
        $actor = $extended ? (int) $r->actor_id : 0; $event = (string) $r->event;
        if ( 0 === strpos( $event, 'reset_by_' ) && 'reset_by_cli' !== $event ) { $actor = (int) substr( $event, 9 ); $event = 'admin_reset'; } // Older rows carried the actor in the name.
        $by = 'reset_by_cli' === $event ? 'WP-CLI' : $login( $actor );
        echo '<tr><td>' . esc_html( wp_date( 'Y-m-d H:i', (int) $r->created_at ) ) . '</td><td>' . esc_html( $login( (int) $r->user_id ) ) . '</td><td>' . esc_html( $labels[ $event ] ?? $event ) . '</td><td>' . esc_html( $by ) . '</td><td>' . esc_html( $extended ? ( $settings[ $r->detail ] ?? (string) $r->detail ) : '' ) . '</td></tr>';
    }
    echo '</tbody></table>';
    $pages = (int) ceil( $total / NS_SHIELD_2FA_PAGE_SIZE );
    if ( $pages > 1 ) { echo '<p class="nss-2fa-pages">' . wp_kses_post( (string) paginate_links( array( 'base' => add_query_arg( 'paged', '%#%', ns_shield_2fa_tab_url( 'history' ) ), 'format' => '', 'current' => $paged, 'total' => $pages, 'type' => 'plain' ) ) ) . '</p>'; }
}
