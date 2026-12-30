<?php
/**
 * Notification centre of the Shield screen: one history per user in user meta. The toast is a short view of an entry (30 or 60 seconds);
 * the entry stays in the bell until sign-out. Entries store an event name and option names, never rendered text or option values,
 * so they follow the interface language. This is a convenience view: the security log (ns_shield_2fa_log) is separate and is not touched here.
 * Generated into each edition with its text domain.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'NS_SHIELD_NOTIFY_META', 'ns_shield_notifications' );
define( 'NS_SHIELD_NOTIFY_MAX', 50 );
define( 'NS_SHIELD_NOTIFY_KEEP', 14 * DAY_IN_SECONDS ); // The longest WordPress session: a session can end without a sign-out.
define( 'NS_SHIELD_NOTIFY_TOASTS', 3 );

function ns_shield_notify_items( $user_id = 0 ) {
    $items = get_user_meta( $user_id ? $user_id : get_current_user_id(), NS_SHIELD_NOTIFY_META, true );
    $since = time() - NS_SHIELD_NOTIFY_KEEP;
    return array_values( array_filter( is_array( $items ) ? $items : array(), static function( $item ) use ( $since ) { return is_array( $item ) && (int) ( $item['time'] ?? 0 ) > $since && ! ns_shield_notify_retired( (string) ( $item['event'] ?? '' ) ); } ) );
}

function ns_shield_notify_save( $items, $user_id = 0 ) {
    update_user_meta( $user_id ? $user_id : get_current_user_id(), NS_SHIELD_NOTIFY_META, array_values( array_slice( $items, 0, NS_SHIELD_NOTIFY_MAX ) ) );
}

/** Events of the removed identity confirmation: entries left in a history are skipped when read, so they neither show nor count. */
function ns_shield_notify_retired( $event ) {
    return in_array( $event, array( 'settings_refused', 'sudo_granted', 'sudo_ended' ), true );
}

/** Adds an entry for one administrator. The same unread event comes back to the top with a counter instead of repeating. */
function ns_shield_notify_add( $event, $args = array(), $user_id = 0 ) {
    $user_id = $user_id ? (int) $user_id : get_current_user_id();
    if ( $user_id < 1 || ! user_can( $user_id, 'manage_options' ) ) { return; }
    $key = md5( $event . wp_json_encode( $args ) );
    $items = ns_shield_notify_items( $user_id );
    $count = 1; $id = wp_generate_password( 12, false );
    foreach ( $items as $index => $item ) {
        if ( empty( $item['read'] ) && ( $item['key'] ?? '' ) === $key ) {
            $count += (int) ( $item['count'] ?? 1 ); $id = $item['id'];
            unset( $items[ $index ] );
            break;
        }
    }
    array_unshift( $items, array( 'id' => $id, 'key' => $key, 'event' => (string) $event, 'args' => (array) $args, 'time' => time(), 'count' => $count, 'read' => 0, 'shown' => 0 ) );
    ns_shield_notify_save( $items, $user_id );
}

/** Event => type, title, text, area, link. Types: success, info, warning, error, security. */
function ns_shield_notify_catalog() {
    $protection = __( 'Protection settings', 'netsensai-shield' );
    $two_factor = __( 'Two-factor sign-in', 'netsensai-shield' );
    $license = __( 'License', 'netsensai-shield' );
    $registration = __( 'Registration protection', 'netsensai-shield' );
    return array(
        'settings_saved'      => array( 'success', __( 'Protection settings saved', 'netsensai-shield' ), '', $protection, 'protection' ),
        'settings_unchanged'  => array( 'info', __( 'No changes to save', 'netsensai-shield' ), __( 'All protection settings stay as they were.', 'netsensai-shield' ), $protection, 'protection' ),
        'enrolled'            => array( 'success', __( 'Two-factor sign-in turned on', 'netsensai-shield' ), __( 'Your account now needs a code at every sign-in.', 'netsensai-shield' ), $two_factor, '2fa' ),
        'disabled'            => array( 'security', __( 'Two-factor sign-in turned off', 'netsensai-shield' ), __( 'Your account is now protected by its password only.', 'netsensai-shield' ), $two_factor, '2fa' ),
        'backup_regenerated'  => array( 'security', __( 'New backup codes created', 'netsensai-shield' ), __( 'The previous backup codes no longer work.', 'netsensai-shield' ), $two_factor, '2fa' ),
        'replaced'            => array( 'security', __( 'Authenticator phone changed', 'netsensai-shield' ), __( 'The previous app and backup codes no longer work.', 'netsensai-shield' ), $two_factor, '2fa' ),
        'admin_reset'         => array( 'security', __( 'Two-factor sign-in was reset', 'netsensai-shield' ), __( 'An administrator reset your 2FA. Set it up again.', 'netsensai-shield' ), $two_factor, '2fa' ),
        'admin_disable'       => array( 'security', __( 'Two-factor sign-in turned off', 'netsensai-shield' ), __( 'An administrator turned off 2FA for your account.', 'netsensai-shield' ), $two_factor, '2fa' ),
        'admin_devices_revoked' => array( 'security', __( 'Trusted devices removed', 'netsensai-shield' ), __( 'An administrator removed the trusted devices of your account.', 'netsensai-shield' ), $two_factor, '2fa' ),
        'devices_revoked_password' => array( 'info', __( 'Trusted devices removed', 'netsensai-shield' ), __( 'Your password changed, so every device needs a code again.', 'netsensai-shield' ), $two_factor, '2fa' ),
        'app_password_created' => array( 'security', __( 'New application password', 'netsensai-shield' ), __( 'It signs in without a 2FA code. If this was not you, revoke it in your profile.', 'netsensai-shield' ), $two_factor, '' ),
        'login_foreign'       => array( 'security', __( 'Sign-in without Shield', 'netsensai-shield' ), __( 'Another plugin signed in to your account without the 2FA code. If you do not recognise this, change your password.', 'netsensai-shield' ), $two_factor, '2fa' ),
        'locked'              => array( 'security', __( '5 failed sign-in codes detected', 'netsensai-shield' ), __( 'Your account was locked for 5 minutes. If this was not you, change your password.', 'netsensai-shield' ), $two_factor, '2fa' ),
        'policy_saved'        => array( 'success', __( '2FA policy saved', 'netsensai-shield' ), __( 'The new rules for user roles now apply.', 'netsensai-shield' ), $two_factor, '' ),
        'license_activated'   => array( 'success', __( 'License activated', 'netsensai-shield' ), __( 'Shield PRO is now licensed on this site.', 'netsensai-shield' ), $license, 'service' ),
        'license_deactivated' => array( 'info', __( 'License deactivated', 'netsensai-shield' ), __( 'This site no longer uses the license.', 'netsensai-shield' ), $license, 'service' ),
        'plugins_attention'   => array( 'warning', __( 'Plugins need attention', 'netsensai-shield' ), '', __( 'Plugin control', 'netsensai-shield' ), 'plugins' ),
        'access_mail'         => array( 'success', __( 'Sign-in details sent', 'netsensai-shield' ), __( 'Your new sign-in details are on their way to your e-mail address.', 'netsensai-shield' ), $protection, 'help' ),
        'access_mail_failed'  => array( 'warning', __( 'Sign-in details were not sent', 'netsensai-shield' ), __( 'Your sign-in details have changed, but WordPress could not send the message. Save them to a file on the Help tab.', 'netsensai-shield' ), $protection, 'help' ),
        'registration_surge'  => array( 'security', __( 'Many registration attempts', 'netsensai-shield' ), __( 'Registration protection now allows each address only one attempt for a while. Check the attempts in Diagnostics.', 'netsensai-shield' ), $registration, 'protection' ),
    );
}

function ns_shield_notify_types() {
    return array(
        'success'  => __( 'Success', 'netsensai-shield' ),
        'info'     => __( 'Information', 'netsensai-shield' ),
        'warning'  => __( 'Warning', 'netsensai-shield' ),
        'error'    => __( 'Error', 'netsensai-shield' ),
        'security' => __( 'Security', 'netsensai-shield' ),
    );
}

/** Names of changed options in the current language; the entry stores option names only. */
function ns_shield_notify_option_names( $options ) {
    $labels = ns_shield_panel_setting_labels(); $names = array();
    foreach ( (array) $options as $option ) { $names[] = $labels[ $option ] ?? (string) $option; }
    return implode( ', ', $names );
}

/** Link key => address, short label for the row, full label for screen readers. */
function ns_shield_notify_link( $key ) {
    $open = __( 'Open', 'netsensai-shield' );
    $links = array(
        'protection' => array( '#nss-protection', $open, __( 'Open protection settings', 'netsensai-shield' ) ),
        'service'    => array( '#nss-service', $open, __( 'Open license settings', 'netsensai-shield' ) ),
        'plugins'    => array( '#nss-plugins', $open, __( 'Open plugin control', 'netsensai-shield' ) ),
        'help'       => array( '#nss-help', $open, __( 'Open help and access', 'netsensai-shield' ) ),
        '2fa'        => array( ns_shield_2fa_account_url(), $open, __( 'Open 2FA settings', 'netsensai-shield' ) ),
    );
    return $links[ $key ] ?? array( '', '', '' );
}

/** One entry as it is shown now, in the current language. */
function ns_shield_notify_view( $item ) {
    $catalog = ns_shield_notify_catalog();
    $args = isset( $item['args'] ) && is_array( $item['args'] ) ? $item['args'] : array();
    $event = (string) ( $item['event'] ?? '' );
    if ( isset( $catalog[ $event ] ) ) {
        list( $type, $title, $text, $area, $link ) = $catalog[ $event ];
    } else { // A message of the Settings API, already in the language of its moment.
        $type = isset( ns_shield_notify_types()[ $args['type'] ?? '' ] ) ? $args['type'] : 'info';
        $title = __( 'Protection settings', 'netsensai-shield' );
        $text = (string) ( $args['text'] ?? ( $item['text'] ?? '' ) );
        $area = ''; $link = 'protection';
    }
    if ( 'settings_saved' === $event ) {
        $parts = array();
        /* translators: %s: names of settings */
        if ( ! empty( $args['on'] ) ) { $parts[] = sprintf( __( 'Turned on: %s.', 'netsensai-shield' ), ns_shield_notify_option_names( $args['on'] ) ); }
        /* translators: %s: names of settings */
        if ( ! empty( $args['off'] ) ) { $parts[] = sprintf( __( 'Turned off: %s.', 'netsensai-shield' ), ns_shield_notify_option_names( $args['off'] ) ); }
        /* translators: %s: names of settings */
        if ( ! empty( $args['changed'] ) ) { $parts[] = sprintf( __( 'Changed: %s.', 'netsensai-shield' ), ns_shield_notify_option_names( $args['changed'] ) ); }
        $text = implode( ' ', $parts );
    }
    if ( 'plugins_attention' === $event ) {
        $names = array_filter( (array) ( $args['plugins'] ?? array() ), 'is_string' ); $more = (int) ( $args['count'] ?? 0 ) - count( $names );
        /* translators: %s: names of plugins */
        $text = sprintf( __( 'Check these plugins: %s.', 'netsensai-shield' ), implode( ', ', $names ) . ( $more > 0 ? ' +' . $more : '' ) );
    }
    if ( 'access_mail_failed' === $event && isset( $args['reason'] ) ) { $text .= ' ' . ns_shield_access_advice( (string) $args['reason'] ); }
    list( $url, $link_short, $link_label ) = ns_shield_notify_link( $link );
    return array( 'type' => $type, 'title' => $title, 'text' => $text, 'area' => $area, 'url' => $url, 'link_short' => $link_short, 'link_label' => $link_label );
}

/** Events of the 2FA engine worth telling the account owner about. */
function ns_shield_notify_2fa_event( $user_id, $event ) {
    if ( in_array( $event, array( 'enrolled', 'disabled', 'backup_regenerated', 'replaced', 'locked', 'policy_saved', 'admin_reset', 'admin_disable', 'admin_devices_revoked', 'devices_revoked_password', 'app_password_created', 'login_foreign' ), true ) ) { ns_shield_notify_add( $event, array(), $user_id ); }
}
add_action( 'ns_shield_2fa_event', 'ns_shield_notify_2fa_event', 10, 2 );

/** True while options.php saves the Shield form; its own nonce and capability checks have passed by the time options change. */
function ns_shield_notify_is_panel_save() {
    return isset( $_POST['option_page'] ) && 'ns_shield_options_group' === $_POST['option_page']; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Compared only; options.php verifies the request.
}

/** What one save of the form did. Collected per option, reported once. */
function ns_shield_notify_save_log( $kind = '', $option = '' ) {
    static $log = array( 'on' => array(), 'off' => array(), 'changed' => array() );
    if ( '' !== $kind ) { $log[ $kind ][] = $option; }
    return $log;
}

function ns_shield_notify_note_option( $option, $value ) {
    if ( 0 !== strpos( $option, 'ns_shield_' ) || ! ns_shield_notify_is_panel_save() ) { return; }
    if ( 'ns_shield_reg_enabled' !== $option && 0 === strpos( $option, 'ns_shield_reg_' ) && function_exists( 'ns_shield_reg_defaults' ) && array_key_exists( substr( $option, 14 ), ns_shield_reg_defaults() ) ) { // Registration protection: one name for all of its fields.
        if ( ! in_array( 'ns_shield_reg', ns_shield_notify_save_log()['changed'], true ) ) { ns_shield_notify_save_log( 'changed', 'ns_shield_reg' ); }
        return;
    }
    if ( ! isset( ns_shield_panel_setting_labels()[ $option ] ) ) { return; }
    $text_field = in_array( $option, array( 'ns_shield_login_url', 'ns_shield_new_admin_login' ), true );
    ns_shield_notify_save_log( $text_field ? 'changed' : ( $value ? 'on' : 'off' ), $option );
}
add_action( 'updated_option', static function( $option, $old, $value ) { ns_shield_notify_note_option( $option, $value ); }, 10, 3 );
add_action( 'added_option', 'ns_shield_notify_note_option', 10, 2 );

/** options.php redirects only after a save that passed its checks: that is the moment to report it. */
function ns_shield_notify_report_save( $location ) {
    if ( ! is_string( $location ) || false === strpos( $location, 'settings-updated=' ) || ! ns_shield_notify_is_panel_save() ) { return $location; }
    $log = ns_shield_notify_save_log();
    if ( $log['on'] || $log['off'] || $log['changed'] ) {
        ns_shield_notify_add( 'settings_saved', array( 'on' => $log['on'], 'off' => $log['off'], 'changed' => $log['changed'] ) );
    } elseif ( ! in_array( 'error', array_column( get_settings_errors(), 'type' ), true ) ) { // An error is reported on its own.
        ns_shield_notify_add( 'settings_unchanged' );
    }
    return $location;
}
add_filter( 'wp_redirect', 'ns_shield_notify_report_save' );

/** Other Settings API messages of the Shield screen go to the bell too; the save itself is already reported above. */
function ns_shield_notify_capture_settings() {
    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    if ( ! $screen || 'settings_page_secure-options' !== $screen->id ) { return; }
    foreach ( get_settings_errors() as $error ) {
        if ( 'settings_updated' === $error['code'] ) { continue; }
        ns_shield_notify_add( 'message', array( 'text' => wp_strip_all_tags( $error['message'] ), 'type' => 'updated' === $error['type'] ? 'success' : $error['type'] ) );
    }
    $GLOBALS['wp_settings_errors'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intended: these messages are shown by the bell.
}
add_action( 'admin_notices', 'ns_shield_notify_capture_settings', 1 );

/** History lasts for the session: signing out removes what was read. Unread entries stay, so a lock that happens meanwhile is not lost. */
function ns_shield_notify_sign_out( $user_id ) {
    $user_id = (int) $user_id;
    if ( $user_id < 1 ) { return; }
    $unread = array_filter( ns_shield_notify_items( $user_id ), static function( $item ) { return empty( $item['read'] ); } );
    if ( $unread ) { ns_shield_notify_save( $unread, $user_id ); } else { delete_user_meta( $user_id, NS_SHIELD_NOTIFY_META ); }
}
add_action( 'wp_logout', 'ns_shield_notify_sign_out' );

/** New entries are shown once as a toast; the screen shows a few, the bell keeps them all. */
function ns_shield_notify_take_fresh() {
    $items = ns_shield_notify_items(); $fresh = array();
    foreach ( $items as $key => $item ) {
        if ( empty( $item['shown'] ) ) { $fresh[] = $item; $items[ $key ]['shown'] = 1; }
    }
    if ( $fresh ) { ns_shield_notify_save( $items ); }
    return array_slice( $fresh, 0, NS_SHIELD_NOTIFY_TOASTS );
}

/** Icon of an entry type: fixed markup. */
function ns_shield_notify_icon( $type ) {
    $paths = array(
        'success'  => 'M9.2 16.6 4.8 12.2l1.5-1.5 2.9 2.9 8.5-8.5 1.5 1.5z',
        'info'     => 'M11 10h2v8h-2zm0-4h2v2h-2z',
        'warning'  => 'M12 4 2.5 20h19zm-1 6h2v5h-2zm0 6.2h2v2h-2z',
        'error'    => 'M17.3 5.3 12 10.6 6.7 5.3 5.3 6.7l5.3 5.3-5.3 5.3 1.4 1.4 5.3-5.3 5.3 5.3 1.4-1.4-5.3-5.3 5.3-5.3z',
        'security' => 'M12 2.5 4.5 5.4v6.2c0 4.5 3.1 8.3 7.5 9.9 4.4-1.6 7.5-5.4 7.5-9.9V5.4zm0 2.1 5.5 2.1v4.9c0 3.5-2.3 6.5-5.5 7.8z',
    );
    return '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path fill="currentColor" d="' . esc_attr( $paths[ $type ] ?? $paths['info'] ) . '"/></svg>';
}

function ns_shield_notify_time( $time ) {
    return wp_date( wp_date( 'Ymd' ) === wp_date( 'Ymd', $time ) ? 'H:i' : 'd.m H:i', $time );
}

/** One row of the history. */
function ns_shield_notify_row( $item ) {
    $view = ns_shield_notify_view( $item ); $time = (int) $item['time']; $count = (int) ( $item['count'] ?? 1 ); $types = ns_shield_notify_types();
    ?>
    <li class="nss-note nss-type-<?php echo esc_attr( $view['type'] ); ?><?php echo empty( $item['read'] ) ? ' is-unread' : ''; ?>">
        <span class="nss-note-icon"><?php echo ns_shield_notify_icon( $view['type'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed internally escaped helper. ?></span>
        <div class="nss-note-body">
            <p class="nss-note-title"><?php echo esc_html( $view['title'] ); ?><?php if ( $count > 1 ) : ?> <span class="nss-note-repeat"><?php /* translators: %d: how many times the same event happened */ echo esc_html( sprintf( __( '%d times', 'netsensai-shield' ), $count ) ); ?></span><?php endif; ?></p>
            <?php if ( '' !== $view['text'] ) : ?>
            <p class="nss-note-text"><?php echo esc_html( $view['text'] ); ?></p>
            <button type="button" class="nss-note-more" aria-expanded="false" hidden><?php esc_html_e( 'Show more', 'netsensai-shield' ); ?></button>
            <?php endif; ?>
            <p class="nss-note-meta"><span class="nss-note-status"><?php echo esc_html( $types[ $view['type'] ] ); ?></span><?php if ( '' !== $view['area'] && $view['area'] !== $view['title'] ) : ?><span><?php echo esc_html( $view['area'] ); ?></span><?php endif; ?><time datetime="<?php echo esc_attr( gmdate( 'c', $time ) ); ?>"><?php echo esc_html( ns_shield_notify_time( $time ) ); ?></time></p>
            <div class="nss-note-actions">
                <?php if ( '' !== $view['url'] ) : ?><a href="<?php echo esc_url( $view['url'] ); ?>" aria-label="<?php echo esc_attr( $view['link_label'] ); ?>"><?php echo esc_html( $view['link_short'] ); ?></a><?php endif; ?>
                <?php if ( empty( $item['read'] ) ) : ?><button type="submit" name="read" value="<?php echo esc_attr( $item['id'] ); ?>"><?php esc_html_e( 'Mark as read', 'netsensai-shield' ); ?></button><?php endif; ?>
            </div>
        </div>
    </li>
    <?php
}

/** The bell, the history and the toasts. Reading works as a plain form; panel.js saves it without a reload. */
function ns_shield_notify_render() {
    $fresh = ns_shield_notify_take_fresh();
    $items = ns_shield_notify_items();
    $new = array_filter( $items, static function( $item ) { return empty( $item['read'] ); } );
    $old = array_filter( $items, static function( $item ) { return ! empty( $item['read'] ); } );
    $unread = count( $new ); $types = ns_shield_notify_types();
    ?>
    <div id="nss-notify" class="nss-notify">
        <details class="nss-bell">
            <?php /* translators: %d: number of unread notifications */ ?>
            <summary aria-label="<?php echo esc_attr( sprintf( __( 'Notifications, unread: %d', 'netsensai-shield' ), $unread ) ); ?>">
                <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12 22a2.5 2.5 0 0 0 2.45-2h-4.9A2.5 2.5 0 0 0 12 22zm7-6v-5a7 7 0 0 0-5.5-6.84V3.5a1.5 1.5 0 0 0-3 0v.66A7 7 0 0 0 5 11v5l-2 2v1h18v-1z"/></svg>
                <span class="nss-bell-count"<?php echo $unread ? '' : ' hidden'; ?>><?php echo (int) $unread; ?></span>
            </summary>
            <form class="nss-bell-panel" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="ns_shield_notify_read">
                <?php wp_nonce_field( 'ns_shield_notify', 'nonce', false ); ?>
                <div class="nss-bell-head">
                    <div class="nss-bell-title">
                        <h3><?php esc_html_e( 'Notifications', 'netsensai-shield' ); ?></h3>
                        <?php /* translators: %d: number of unread notifications */ ?>
                        <span class="nss-bell-unread"><?php echo esc_html( sprintf( __( 'Unread: %d', 'netsensai-shield' ), $unread ) ); ?></span>
                    </div>
                    <button type="submit" class="nss-read-all" name="read" value="all"<?php echo $unread ? '' : ' hidden'; ?>><?php esc_html_e( 'Mark all as read', 'netsensai-shield' ); ?></button>
                </div>
                <div class="nss-note-scroll" tabindex="0" aria-label="<?php esc_attr_e( 'Notification history', 'netsensai-shield' ); ?>">
                    <?php if ( ! $items ) : ?><p class="nss-bell-empty"><?php esc_html_e( 'No notifications yet. Completed actions and security events will appear here.', 'netsensai-shield' ); ?></p><?php endif; ?>
                    <section class="nss-note-group" data-nss-group="new"<?php echo $new ? '' : ' hidden'; ?>>
                        <h4><?php esc_html_e( 'New', 'netsensai-shield' ); ?></h4>
                        <ul><?php foreach ( $new as $item ) { ns_shield_notify_row( $item ); } ?></ul>
                    </section>
                    <section class="nss-note-group" data-nss-group="read"<?php echo $old ? '' : ' hidden'; ?>>
                        <h4><?php esc_html_e( 'Read', 'netsensai-shield' ); ?></h4>
                        <ul><?php foreach ( $old as $item ) { ns_shield_notify_row( $item ); } ?></ul>
                    </section>
                </div>
            </form>
        </details>
        <div class="nss-toasts" role="status" aria-live="polite">
            <?php foreach ( $fresh as $item ) : $view = ns_shield_notify_view( $item ); ?>
            <div class="nss-toast nss-type-<?php echo esc_attr( $view['type'] ); ?>" data-ms="<?php echo in_array( $view['type'], array( 'warning', 'error', 'security' ), true ) ? 60000 : 30000; ?>">
                <span class="nss-note-icon"><?php echo ns_shield_notify_icon( $view['type'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed internally escaped helper. ?></span>
                <div class="nss-note-body">
                    <p class="nss-note-title"><span class="screen-reader-text"><?php echo esc_html( $types[ $view['type'] ] ); ?>: </span><?php echo esc_html( $view['title'] ); ?></p>
                    <?php if ( '' !== $view['text'] ) : ?><p class="nss-toast-text"><?php echo esc_html( $view['text'] ); ?></p><?php endif; ?>
                </div>
                <button type="button" class="nss-toast-close" aria-label="<?php esc_attr_e( 'Move to notifications', 'netsensai-shield' ); ?>">&times;</button>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php
}

/** Marks one entry or all as read, only in the signed-in user's own history. admin-post (no JS) and AJAX share this handler. */
function ns_shield_notify_read() {
    if ( ! is_user_logged_in() ) { wp_die( 'Forbidden', '', array( 'response' => 403 ) ); }
    $nonce = isset( $_POST['nonce'] ) && is_string( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
    if ( ! wp_verify_nonce( $nonce, 'ns_shield_notify' ) ) { wp_die( esc_html__( 'Please refresh the page and try again.', 'netsensai-shield' ), '', array( 'response' => 403 ) ); }
    $which = isset( $_POST['read'] ) && is_string( $_POST['read'] ) ? sanitize_text_field( wp_unslash( $_POST['read'] ) ) : '';
    $items = ns_shield_notify_items(); $unread = 0;
    foreach ( $items as $key => $item ) {
        if ( 'all' === $which || $item['id'] === $which ) { $items[ $key ]['read'] = 1; }
        $unread += empty( $items[ $key ]['read'] ) ? 1 : 0;
    }
    ns_shield_notify_save( $items );
    if ( wp_doing_ajax() ) { wp_send_json_success( array( 'unread' => $unread ) ); }
    $back = wp_get_referer();
    wp_safe_redirect( $back ? $back : admin_url( 'options-general.php?page=secure-options' ) );
    exit;
}
add_action( 'wp_ajax_ns_shield_notify_read', 'ns_shield_notify_read' );
add_action( 'admin_post_ns_shield_notify_read', 'ns_shield_notify_read' );
