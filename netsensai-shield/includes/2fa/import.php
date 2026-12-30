<?php
/**
 * Shield 2FA: one-time import from the WordPress Two-Factor plugin (tested with 0.17.0).
 * Reads its user meta directly (the plugin need not be active), keeps users' existing app entries and backup codes,
 * never deletes Two-Factor data, and skips users already configured in Shield (idempotent).
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Set once per account: a later import must not bring back a key that an administrator reset. */
define( 'NS_SHIELD_2FA_IMPORTED_META', '_ns_shield_2fa_imported' );

function ns_shield_2fa_import_candidates() {
    global $wpdb;
    return array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key IN ('_two_factor_enabled_providers','_two_factor_totp_key','_two_factor_backup_codes') ORDER BY user_id" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One-time import scan of fixed Two-Factor meta keys; no input.
}

/** @return array{imported:int, skipped:array<int,string>, total:int} Reasons are short codes, no secrets. */
function ns_shield_2fa_import_two_factor( $dry_run = false ) {
    $report = array( 'imported' => 0, 'skipped' => array(), 'total' => 0, 'users' => array() );
    if ( ! ns_shield_2fa_install_schema() ) { $report['skipped'][0] = 'schema_unavailable'; return $report; }
    foreach ( ns_shield_2fa_import_candidates() as $uid ) {
        $report['total']++;
        $user = get_userdata( $uid );
        if ( ! $user ) { $report['skipped'][ $uid ] = 'user_missing'; continue; }
        if ( ns_shield_2fa_user_enabled( $uid ) ) { $report['skipped'][ $uid ] = 'already_in_shield'; continue; }
        if ( get_user_meta( $uid, NS_SHIELD_2FA_IMPORTED_META, true ) ) { $report['skipped'][ $uid ] = 'already_imported'; continue; }
        $enabled = get_user_meta( $uid, '_two_factor_enabled_providers', true );
        $enabled = is_array( $enabled ) ? $enabled : array();
        $secret = strtoupper( preg_replace( '/[\s=]/', '', (string) get_user_meta( $uid, '_two_factor_totp_key', true ) ) );
        $hashes = get_user_meta( $uid, '_two_factor_backup_codes', true );
        $hashes = is_array( $hashes ) ? array_values( array_filter( $hashes, 'is_string' ) ) : array();
        $totp = in_array( 'Two_Factor_Totp', $enabled, true ) && '' !== $secret;
        if ( ! $totp ) {
            $report['skipped'][ $uid ] = '' !== $secret ? 'totp_not_enabled' : 'no_authenticator';
            if ( $enabled && ! $dry_run ) { ns_shield_2fa_import_require( $uid ); }
            continue;
        }
        if ( false === ns_shield_2fa_base32_decode( $secret ) || strlen( $secret ) < 16 ) { $report['skipped'][ $uid ] = 'invalid_secret'; continue; }
        if ( 'none' === ns_shield_2fa_key_source() ) { $report['skipped'][ $uid ] = 'no_encryption_key'; continue; }
        if ( $dry_run ) { $report['imported']++; $report['users'][] = $uid; continue; }
        $sealed = ns_shield_2fa_seal( $uid, $secret );
        $last = (int) get_user_meta( $uid, '_two_factor_totp_last_successful_login', true );
        $methods = array( 'totp' );
        if ( $hashes && in_array( 'Two_Factor_Backup_Codes', $enabled, true ) ) { $methods[] = 'backup'; }
        if ( in_array( 'Two_Factor_Email', $enabled, true ) ) { $methods[] = 'email'; }
        $ok = $sealed && ns_shield_2fa_update_user( $uid, array( 'secret' => $sealed, 'pending_secret' => null, 'pending_at' => 0, 'last_step' => $last > 0 ? intdiv( $last, NS_SHIELD_2FA_PERIOD ) : 0, 'methods' => implode( ',', $methods ), 'enrolled_at' => time(), 'failures' => 0, 'locked_until' => 0 ) );
        if ( $ok && in_array( 'backup', $methods, true ) ) {
            ns_shield_2fa_revoke_tokens( $uid, array( 'backup' ) );
            foreach ( $hashes as $hash ) { $ok = $ok && ns_shield_2fa_add_token( $uid, 'backup', array( 'hash' => $hash ) ); }
        }
        if ( ! $ok ) { ns_shield_2fa_delete_user_data( $uid ); $report['skipped'][ $uid ] = 'write_failed'; continue; }
        update_user_meta( $uid, NS_SHIELD_2FA_IMPORTED_META, time() );
        ns_shield_2fa_log( $uid, 'imported_two_factor' );
        $report['imported']++; $report['users'][] = $uid;
    }
    if ( ! $dry_run ) { update_site_option( 'ns_shield_2fa_last_import', array( 'time' => time(), 'imported' => $report['imported'], 'skipped' => count( $report['skipped'] ), 'total' => $report['total'] ) ); }
    return $report;
}

/** The account used Two-Factor with email or backup codes only. They do not move, so it must set up an app, or it would keep only its password. */
function ns_shield_2fa_import_require( $user_id ) {
    update_user_meta( $user_id, NS_SHIELD_2FA_IMPORTED_META, time() );
    ns_shield_2fa_set_required( $user_id, get_current_user_id() );
    ns_shield_2fa_log( $user_id, 'admin_require', get_current_user_id(), 'import' );
}

function ns_shield_2fa_import_reason_label( $code ) {
    $labels = array(
        'user_missing'      => __( 'user no longer exists', 'netsensai-shield' ),
        'already_in_shield' => __( 'already configured in Shield', 'netsensai-shield' ),
        'already_imported'  => __( 'imported before; a later reset stays in force', 'netsensai-shield' ),
        'totp_not_enabled'  => __( 'authenticator app not enabled in Two-Factor', 'netsensai-shield' ),
        'no_authenticator'  => __( 'no authenticator app (only email or backup codes) — must set up 2FA in Shield', 'netsensai-shield' ),
        'invalid_secret'    => __( 'invalid authenticator key', 'netsensai-shield' ),
        'no_encryption_key' => __( 'no encryption key configured', 'netsensai-shield' ),
        'write_failed'      => __( 'database write failed', 'netsensai-shield' ),
        'schema_unavailable'=> __( 'Shield 2FA tables unavailable', 'netsensai-shield' ),
    );
    return $labels[ $code ] ?? $code;
}
