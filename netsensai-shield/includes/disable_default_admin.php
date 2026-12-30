<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Display the "Disable Default Admin" toggle along with a text field to change the admin login.
 *
 * This function generates the settings UI for the administrator to disable the default "admin" login
 * and specify a new admin username.
 *
 * @return void
 */
function ns_shield_disable_default_admin() {
    // Odczytujemy wartość opcji (0 lub 1) – musi być zapisana przy użyciu absint.
    $status      = get_option( 'ns_shield_default_admin', 0 );
    $admin_login = get_option( 'ns_shield_new_admin_login', '' );
    ?>
    <div class="disable-admin-container">
        <label class="switch">
            <input type="checkbox" name="ns_shield_default_admin" id="ns_shield_default_admin" value="1" <?php checked( 1, $status, true ); ?>>
            <span class="slider round"></span>
        </label>
        <div class="tooltip" id="tooltip-disable-admin">
            <?php echo esc_html__( 'The default "admin" username is a prime target for attackers. Changing this makes it significantly harder for attackers to exploit common login details. Leaving the default admin username active increases vulnerability to brute force attacks.', 'netsensai-shield' ); ?>
        </div>
        <!-- Kontener z inline style – widoczność zależy od opcji -->
        <div id="admin_login_field" style="display:<?php echo $status ? 'block' : 'none'; ?>;">
            <input type="text"
                   name="ns_shield_new_admin_login"
                   id="ns_shield_new_admin_login"
                   value="<?php echo esc_attr( $admin_login ); ?>"
                   placeholder="<?php echo esc_attr__( 'Enter new admin login', 'netsensai-shield' ); ?>"
                   class="login-url-input">
        </div>
    </div>
    <?php
}

/** An identity change is an explicit settings POST, never a frontend/logout side effect. */
function ns_shield_admin_change_authorized() {
    return 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' )
        && isset( $_POST['option_page'], $_POST['_wpnonce'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Reviewed (K1): this is the nonce check itself.
        && 'ns_shield_options_group' === $_POST['option_page'] // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reviewed (K1): strict comparison with a constant; nonce verified in the same expression.
        && is_string( $_POST['_wpnonce'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Reviewed (K1): part of the nonce check.
        && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'ns_shield_options_group-options' )
        && current_user_can( 'manage_options' ) && ( ! is_multisite() || is_super_admin() );
}

/** The account the option renames: the one renamed before, else the account named admin, else the signed-in administrator. */
function ns_shield_admin_target() {
    $tracked = get_userdata( (int) get_option( 'ns_shield_admin_user_id', 0 ) );
    if ( $tracked ) { return $tracked; }
    $admin = get_user_by( 'login', 'admin' );
    return $admin ? $admin : wp_get_current_user();
}

/** Rename only the verified administrator ID, preserving roles, email and author URLs. */
function ns_shield_update_admin_username() {
    if ( ! ns_shield_admin_change_authorized() ) {
        return new WP_Error( 'ns_shield_admin_forbidden', __( 'Save these settings as an authorized administrator.', 'netsensai-shield' ) );
    }
    global $wpdb;
    $enabled = isset( $_POST['ns_shield_default_admin'] ) && '1' === $_POST['ns_shield_default_admin']; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Reviewed (K1): nonce verified in ns_shield_admin_change_authorized() above.
    $requested = isset( $_POST['ns_shield_new_admin_login'] ) && is_string( $_POST['ns_shield_new_admin_login'] ) ? wp_unslash( $_POST['ns_shield_new_admin_login'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reviewed (K1): nonce verified above; the name is validated as a username before use (sanitizing would silently rename).
    $name = 'nss-user-' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->users ), 0, 48 );
    if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $name ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Advisory lock, connection or transaction control: only the database itself can answer, so nothing may be cached.
        return new WP_Error( 'ns_shield_admin_busy', __( 'Another account change is in progress. Please retry.', 'netsensai-shield' ) );
    }
    $owner = (int) $wpdb->get_var( 'SELECT CONNECTION_ID()' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Advisory lock, connection or transaction control: only the database itself can answer, so nothing may be cached.
    $transaction = false;
    try {
        foreach ( array( 'user_id', 'original_login', 'renamed_login' ) as $key ) { wp_cache_delete( 'ns_shield_admin_' . $key, 'options' ); }
        // Read authoritative rows after taking the lock. No lookup by an arbitrary saved new name.
        $id = (int) get_option( 'ns_shield_admin_user_id', 0 );
        $previous = (string) get_option( 'ns_shield_admin_renamed_login', '' );
        if ( $id && ! $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE ID=%d", $id ) ) ) { $id = 0; } // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Authoritative read or write of the stored row; a cached value would be stale here. The renamed account was deleted.
        if ( ! $id && ! $enabled ) { return true; }
        // The form always carries both fields. A save that repeats the stored values, also from versions without tracking, asks for no change.
        $same = $enabled && 1 === (int) get_option( 'ns_shield_default_admin', 0 ) && (string) get_option( 'ns_shield_new_admin_login', '' ) === $requested;
        $first = ! $id;
        if ( $first ) {
            $id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE user_login=%s LIMIT 1", 'admin' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Authoritative read or write of the stored row; a cached value would be stale here.
            if ( ! $id && $same ) { return true; }
            if ( ! $id ) { $id = get_current_user_id(); }
        }
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT ID,user_login FROM {$wpdb->users} WHERE ID=%d", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Authoritative read or write of the stored row; a cached value would be stale here.
        $user = $row ? get_userdata( $id ) : false;
        if ( ! $user || ! in_array( 'administrator', $user->roles, true ) || ! current_user_can( 'edit_user', $id ) ) {
            return new WP_Error( 'ns_shield_admin_identity', __( 'The administrator account could not be verified. No account was changed.', 'netsensai-shield' ) );
        }
        if ( ! $first && $row->user_login !== $previous ) { // Renamed outside Shield since then: that name stays unless a new one is requested.
            if ( $same ) { return true; }
            if ( ! $enabled ) { foreach ( array( 'user_id', 'original_login', 'renamed_login' ) as $key ) { delete_option( 'ns_shield_admin_' . $key ); } return true; }
        }
        $original = $first ? $row->user_login : (string) get_option( 'ns_shield_admin_original_login', 'admin' );
        $next = $enabled ? $requested : $original;
        if ( '' === $next || strlen( $next ) > 60 || ( $enabled && ( $next !== sanitize_user( $next, true ) || ! validate_username( $next ) || 'admin' === strtolower( $next ) ) ) ) {
            return new WP_Error( 'ns_shield_admin_invalid', __( 'Enter a valid, unique username different from admin.', 'netsensai-shield' ) );
        }
        $collision = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE user_login=%s AND ID<>%d LIMIT 1", $next, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Authoritative read or write of the stored row; a cached value would be stale here.
        if ( $collision ) { return new WP_Error( 'ns_shield_admin_duplicate', __( 'This username is already in use. No account was changed.', 'netsensai-shield' ) ); }
        if ( $next === $row->user_login ) { return true; }
        // A short transaction contains only account/tracking DML, never bootstrap or DDL.
        $engines = $wpdb->get_col( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (%s,%s)', $wpdb->users, $wpdb->options ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Authoritative read or write of the stored row; a cached value would be stale here.
        if ( 2 !== count( $engines ) || array_diff( $engines, array( 'InnoDB' ) ) || false === $wpdb->query( 'START TRANSACTION' ) ) { return new WP_Error( 'ns_shield_admin_storage', __( 'The database of this site does not allow a safe change of the username. No account was changed.', 'netsensai-shield' ) ); } // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Advisory lock, connection or transaction control: only the database itself can answer, so nothing may be cached.
        $transaction = true;
        // Fenced, conditional write; duplicate detection uses the database collation.
        $changed = $wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Authoritative read or write of the stored row; a cached value would be stale here.
            "UPDATE {$wpdb->users} AS target LEFT JOIN {$wpdb->users} AS other ON other.user_login=%s AND other.ID<>target.ID SET target.user_login=%s WHERE target.ID=%d AND target.user_login=%s AND other.ID IS NULL AND CONNECTION_ID()=%d AND IS_USED_LOCK(%s)=%d",
            $next, $next, $id, $row->user_login, $owner, $name, $owner
        ) );
        if ( 1 !== $changed ) { return new WP_Error( 'ns_shield_admin_write', __( 'The username could not be changed. Please retry.', 'netsensai-shield' ) ); }
        $tracking = array( 'ns_shield_admin_user_id' => (string) $id, 'ns_shield_admin_original_login' => $original, 'ns_shield_admin_renamed_login' => $next );
        foreach ( $tracking as $key => $value ) {
            if ( $enabled ) {
                $ok = $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name,option_value,autoload) SELECT %s,%s,'off' WHERE CONNECTION_ID()=%d AND IS_USED_LOCK(%s)=%d ON DUPLICATE KEY UPDATE option_value=VALUES(option_value),autoload=VALUES(autoload)", $key, $value, $owner, $name, $owner ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Advisory lock, connection or transaction control: only the database itself can answer, so nothing may be cached.
                $ok = false !== $ok && (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $key ) ) === $value; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Authoritative read or write of the stored row; a cached value would be stale here.
            } else {
                $ok = false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name=%s AND CONNECTION_ID()=%d AND IS_USED_LOCK(%s)=%d", $key, $owner, $name, $owner ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Advisory lock, connection or transaction control: only the database itself can answer, so nothing may be cached.
            }
            if ( ! $ok ) { return new WP_Error( 'ns_shield_admin_tracking', __( 'The username could not be changed. Please retry.', 'netsensai-shield' ) ); }
        }
        if ( $owner !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $name ) ) || false === $wpdb->query( 'COMMIT' ) ) { return new WP_Error( 'ns_shield_admin_commit', __( 'The username could not be changed. Please retry.', 'netsensai-shield' ) ); } // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Advisory lock, connection or transaction control: only the database itself can answer, so nothing may be cached.
        $transaction = false;
        foreach ( array_keys( $tracking ) as $key ) { wp_cache_delete( $key, 'options' ); }
        wp_cache_delete( 'alloptions', 'options' ); wp_cache_delete( 'notoptions', 'options' );
        clean_user_cache( $user ); clean_user_cache( $id );
        delete_option( 'ns_shield_admin_login_change_pending' );
        if ( get_current_user_id() === $id && ! headers_sent() ) {
            $token = wp_get_session_token();
            wp_set_current_user( 0 ); wp_set_current_user( $id );
            wp_set_auth_cookie( $id, false, is_ssl(), $token );
        }
        return true;
    } finally { if ( $transaction ) { $wpdb->query( 'ROLLBACK' ); } $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); } // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Advisory lock, connection or transaction control: only the database itself can answer, so nothing may be cached.
}

/** Validate both submitted fields together, regardless of Settings API field order. */
function ns_shield_admin_setting_sanitize( $value, $option ) {
    if ( ! ns_shield_admin_change_authorized() ) { return $value; }
    $result = ns_shield_update_admin_username();
    if ( is_wp_error( $result ) ) {
        add_settings_error( 'ns_shield_options_group', $result->get_error_code(), $result->get_error_message() );
        return get_option( $option, 'ns_shield_default_admin' === $option ? 0 : '' );
    }
    return $value;
}
add_filter( 'sanitize_option_ns_shield_default_admin', 'ns_shield_admin_setting_sanitize', 20, 2 );
add_filter( 'sanitize_option_ns_shield_new_admin_login', 'ns_shield_admin_setting_sanitize', 20, 2 );
