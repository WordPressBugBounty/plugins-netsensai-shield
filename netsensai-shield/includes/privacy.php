<?php
/** Core privacy tools own confirmation and authorization; these callbacks expose only one subject. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
function ns_shield_privacy_meta_keys() {
    $suffix = is_multisite() && get_current_blog_id() > 1 ? '_blog_' . get_current_blog_id() : '';
    return array( 'ns_shield_promo_dismissed', 'ns_shield_promo_dismissed_sessions', 'ns_shield_notifications', '_ns_shield_access_details_pending' . $suffix, '_ns_shield_access_details_sending' . $suffix );
}
function ns_shield_privacy_export( $email, $page = 1 ) {
    $user = is_string( $email ) ? get_user_by( 'email', $email ) : false; $data = array();
    if ( ! $user || (int) $page !== 1 ) { return array( 'data' => array(), 'done' => true ); }
    foreach ( ns_shield_privacy_meta_keys() as $key ) {
        $value = get_user_meta( $user->ID, $key, true );
        if ( '' !== $value ) { $data[] = array( 'name' => $key, 'value' => is_scalar( $value ) ? (string) $value : wp_json_encode( $value ) ); }
    }
    if ( (int) get_option( 'ns_shield_admin_user_id' ) === (int) $user->ID ) {
        foreach ( array( 'ns_shield_admin_original_login', 'ns_shield_admin_renamed_login' ) as $name ) { $data[] = array( 'name' => $name, 'value' => (string) get_option( $name ) ); }
    }
    $consent = get_option( 'ns_shield_cloud_consent_record', array() );
    if ( is_array( $consent ) && (int) ( $consent['user_id'] ?? 0 ) === (int) $user->ID ) { $data[] = array( 'name' => __( 'Service connection consent', 'netsensai-shield' ), 'value' => wp_json_encode( array_intersect_key( $consent, array_flip( array( 'version', 'time', 'scope' ) ) ) ) ); }
    global $wpdb; $table = $wpdb->prefix . 'ns_shield_modal_state';
    if ( preg_match( '/^[A-Za-z0-9_]+$/D', $table ) && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Personal data must be read and erased in the database itself, not in a cache.
        $shown = $wpdb->get_var( $wpdb->prepare( "SELECT modal_shown FROM `$table` WHERE user_id=%d", $user->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB -- Personal data must be read and erased in the database itself, not in a cache. Own validated table name.
        if ( null !== $shown ) { $data[] = array( 'name' => 'modal_shown', 'value' => (string) $shown ); }
    }
    if ( function_exists( 'ns_shield_2fa_user_row' ) ) {
        $row = ns_shield_2fa_user_row( $user->ID ); // Method names and dates only; secrets and codes are never exported.
        if ( $row ) { $data[] = array( 'name' => __( 'Two-factor sign-in', 'netsensai-shield' ), 'value' => wp_json_encode( array( 'methods' => ns_shield_2fa_methods( $row ), 'enabled_at' => (int) $row->enrolled_at ) ) ); }
    }
    return array( 'data' => $data ? array( array( 'group_id' => 'netsensai-shield', 'group_label' => 'NETSENSAI SHIELD', 'item_id' => 'netsensai-shield-user-' . $user->ID, 'data' => $data ) ) : array(), 'done' => true );
}
function ns_shield_privacy_erase( $email, $page = 1 ) {
    global $wpdb; $failed = false;
    $user = is_string( $email ) ? get_user_by( 'email', $email ) : false;
    $result = array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true );
    if ( ! $user || (int) $page !== 1 ) { return $result; }
    foreach ( ns_shield_privacy_meta_keys() as $key ) {
        $wpdb->last_error = ''; $removed = delete_user_meta( $user->ID, $key );
        $failed = $failed || '' !== $wpdb->last_error; $result['items_removed'] = $removed || $result['items_removed'];
    }
    $consent = get_option( 'ns_shield_cloud_consent_record', array() );
    if ( is_array( $consent ) && (int) ( $consent['user_id'] ?? 0 ) === (int) $user->ID ) { unset( $consent['user_id'] ); $removed = update_option( 'ns_shield_cloud_consent_record', $consent, false ); $failed = $failed || ! $removed; $result['items_removed'] = $removed || $result['items_removed']; }
    $table = $wpdb->prefix . 'ns_shield_modal_state';
    if ( preg_match( '/^[A-Za-z0-9_]+$/D', $table ) && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { $removed = $wpdb->delete( $table, array( 'user_id' => $user->ID ), array( '%d' ) ); $failed = $failed || false === $removed; $result['items_removed'] = ( $removed > 0 ) || $result['items_removed']; } // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Personal data must be read and erased in the database itself, not in a cache.
    if ( function_exists( 'ns_shield_2fa_user_row' ) && ns_shield_2fa_user_row( $user->ID ) ) {
        $removed = $wpdb->delete( ns_shield_2fa_table( 'log' ), array( 'user_id' => $user->ID ), array( '%d' ) ); $failed = $failed || false === $removed; $result['items_removed'] = ( $removed > 0 ) || $result['items_removed']; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Personal data must be read and erased in the database itself, not in a cache.
        $result['items_retained'] = true; $result['messages'][] = __( 'Two-factor sign-in settings were retained so the account stays protected. The user or an administrator can turn them off.', 'netsensai-shield' );
    }
    if ( (int) get_option( 'ns_shield_admin_user_id' ) === (int) $user->ID ) {
        $result['items_retained'] = true; $result['messages'][] = __( 'Account rename tracking was retained to keep access recovery safe. An administrator must resolve that account change before removing its tracking.', 'netsensai-shield' );
    }
    if ( $failed || $wpdb->last_error ) { $result['items_retained'] = true; $result['messages'][] = __( 'A database operation failed. Please retry the erasure.', 'netsensai-shield' ); }
    return $result;
}
add_filter( 'wp_privacy_personal_data_exporters', static function( $items ) { $items['netsensai-shield'] = array( 'exporter_friendly_name' => 'NETSENSAI SHIELD', 'callback' => 'ns_shield_privacy_export' ); return $items; } );
add_filter( 'wp_privacy_personal_data_erasers', static function( $items ) { $items['netsensai-shield'] = array( 'eraser_friendly_name' => 'NETSENSAI SHIELD', 'callback' => 'ns_shield_privacy_erase' ); return $items; } );
function ns_shield_privacy_setup() {
    if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
        wp_add_privacy_policy_content( 'NETSENSAI SHIELD', '<p>' . esc_html__( 'Local protection does not send security events to NETSENSAI by default. Settings, account rename tracking and dismissed notices are stored in WordPress. When the sign-in address or username of an administrator changes, or when they ask for it, WordPress e-mails their sign-in details without the password to the address of their account. PRO keeps cumulative aggregate counters until explicit data removal, daily counters for up to 120 days and pseudonymous detection windows for up to 10 minutes; these are not proof that attacks were blocked. Optional Cloud transmission requires an explicit connection and sends event type, time, count and installation/client identifiers, without request contents, passwords, cookies or card details. The local queue is limited to 100 events and a 24-hour age limit, cleaned hourly when WordPress cron runs. Hosting logs, server keys, service-side retention and backups are administered separately. The operator must add the actual service provider, purpose and retention terms before enabling a real service. Uninstall keeps settings and rights unless explicit erasure is selected. WordPress privacy tools export/remove associated preferences; necessary access recovery tracking is reported as retained.', 'netsensai-shield' ) . '</p>'
            // Registration protection exists only in PRO; Free shows nothing about it.
            . ( function_exists( 'ns_shield_reg_defaults' ) ? '<p>' . esc_html__( 'Registration protection, when turned on, keeps a short history of blocked registration attempts for 30 days: the time, a masked IP address and only the domain of the e-mail address. Attempt limits are stored for up to 24 hours as keyed hashes (HMAC), never as plain addresses. If the optional Cloudflare Turnstile check is turned on, the registration form loads a script from Cloudflare, and the visitor\'s check result and IP address are sent to Cloudflare for verification.', 'netsensai-shield' ) . '</p>' : '' )
            . ( function_exists( 'ns_shield_sources_record' ) ? '<p>' . esc_html__( 'Recording of attacking addresses, when turned on, keeps the full IP address (IPv6 as a /64 network), the kind of event, the number of events and the time of the first and last one for 30 days, to recognise and stop attacks on this site. User names and request contents are not kept, and the list is not sent anywhere. An administrator can delete it at any time.', 'netsensai-shield' ) . '</p>' : '' ) );
    }
    if ( ! wp_next_scheduled( 'ns_shield_data_cleanup' ) ) { wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'ns_shield_data_cleanup' ); }
}
add_action( 'admin_init', 'ns_shield_privacy_setup' );
function ns_shield_data_cleanup() {
    if ( function_exists( 'ns_shield_telemetry_ensure_option' ) && get_option( 'ns_shield_stats_v2', false ) ) { ns_shield_telemetry_ensure_option(); }
    if ( function_exists( 'ns_shield_service_mutate' ) && get_option( 'ns_shield_cloud_v1', false ) ) { ns_shield_service_mutate( 'ns_shield_cloud_v1', 'ns_shield_cloud_prune' ); }
    global $wpdb;
    $keys = array_slice( ns_shield_privacy_meta_keys(), -2 ); // Only the markers of the earlier access-details prompt.
    $rows = $wpdb->get_col( $wpdb->prepare( "SELECT umeta_id FROM {$wpdb->usermeta} WHERE meta_key IN (%s,%s) AND CAST(meta_value AS UNSIGNED)<%d LIMIT 100", $keys[0], $keys[1], time() - DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded hourly cleanup reads the current rows.
    foreach ( $rows as $id ) { if ( ! delete_metadata_by_mid( 'user', $id ) ) { break; } }
}
add_action( 'ns_shield_data_cleanup', 'ns_shield_data_cleanup' );
