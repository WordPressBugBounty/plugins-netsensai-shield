<?php
/**
 * Shield 2FA: second-factor methods. A registry keeps room for WebAuthn/passkeys later.
 * verify() returns true only for the single request that consumed the factor.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

interface NS_Shield_2FA_Method {
    public function id();
    public function label();
    public function is_configured( $user_id );
    public function verify( $user, $input );
}

class NS_Shield_2FA_Totp implements NS_Shield_2FA_Method {
    public function id() { return 'totp'; }
    public function label() { return __( 'Authenticator app', 'netsensai-shield' ); }
    public function is_configured( $user_id ) { return ns_shield_2fa_user_enabled( $user_id ); }
    public function verify( $user, $input ) {
        $row = ns_shield_2fa_user_row( $user->ID );
        if ( ! $row || empty( $row->secret ) ) { return false; }
        $secret = ns_shield_2fa_open( $user->ID, $row->secret );
        if ( false === $secret ) { ns_shield_2fa_log( $user->ID, 'secret_unreadable' ); return false; }
        $step = ns_shield_2fa_totp_match( $secret, $input );
        if ( false === $step || ! ns_shield_2fa_claim_step( $user->ID, $step ) ) { return false; }
        // Secrets under an older key (or the salts fallback) move to the current key after a successful use.
        if ( ! ns_shield_2fa_sealed_with_current_key( $row->secret ) ) {
            $resealed = ns_shield_2fa_seal( $user->ID, $secret );
            if ( $resealed ) { ns_shield_2fa_update_user( $user->ID, array( 'secret' => $resealed ) ); }
        }
        return true;
    }
}

class NS_Shield_2FA_Backup implements NS_Shield_2FA_Method {
    const COUNT = 10;
    public function id() { return 'backup'; }
    public function label() { return __( 'Backup code', 'netsensai-shield' ); }
    public function is_configured( $user_id ) { return (bool) ns_shield_2fa_live_tokens( $user_id, 'backup' ); }
    public function verify( $user, $input ) {
        $code = strtoupper( preg_replace( '/[\s-]/', '', (string) $input ) );
        if ( ! preg_match( '/^[A-Z0-9]{8,16}$/D', $code ) ) { return false; }
        foreach ( ns_shield_2fa_live_tokens( $user->ID, 'backup' ) as $token ) {
            // Imported Two-Factor codes were hashed in lowercase/as typed; check both spellings.
            if ( wp_check_password( $code, $token->hash, $user->ID ) || wp_check_password( strtolower( $code ), $token->hash, $user->ID ) ) {
                return ns_shield_2fa_consume_token( $token->id );
            }
        }
        return false;
    }
    /** Replaces the whole set. Returns the plain codes once; only hashes are stored. */
    public static function regenerate( $user_id ) {
        ns_shield_2fa_revoke_tokens( $user_id, array( 'backup' ) );
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; $codes = array();
        for ( $i = 0; $i < self::COUNT; $i++ ) {
            $code = '';
            for ( $j = 0; $j < 10; $j++ ) { $code .= $alphabet[ random_int( 0, strlen( $alphabet ) - 1 ) ]; }
            if ( ! ns_shield_2fa_add_token( $user_id, 'backup', array( 'hash' => wp_hash_password( $code ) ) ) ) { return false; }
            $codes[] = substr( $code, 0, 5 ) . '-' . substr( $code, 5 );
        }
        ns_shield_2fa_log( $user_id, 'backup_regenerated' );
        return $codes;
    }
}

class NS_Shield_2FA_Email implements NS_Shield_2FA_Method {
    const TTL = 600;
    const SENDS_PER_WINDOW = 3;
    const WINDOW = 900;
    public function id() { return 'email'; }
    public function label() { return __( 'Code sent by email (weaker)', 'netsensai-shield' ); }
    public function is_configured( $user_id ) {
        $row = ns_shield_2fa_user_row( $user_id );
        return $row && in_array( 'email', ns_shield_2fa_methods( $row ), true );
    }
    /** Sends a fresh code to the account address on the server side; earlier codes stop working. */
    public static function send( $user ) {
        // K10C (C10): the count and the new code are one step, or parallel requests all see room under the limit.
        $code = ns_shield_2fa_with_lock( 'mail-' . (int) $user->ID, static function () use ( $user ) { return self::prepare_code( $user ); } );
        if ( null === $code ) { return new WP_Error( 'nss_2fa_email_limit', __( 'Too many codes were sent. Wait a few minutes or use another method.', 'netsensai-shield' ) ); }
        if ( is_wp_error( $code ) ) { return $code; }
        $site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
        // The message is in the language of the person who receives it.
        list( $subject, $body ) = ns_shield_ui_locale_run( ns_shield_ui_locale_for_user( $user ), static function () use ( $site, $code ) {
            /* translators: %s: site name */
            $subject = sprintf( __( '[%s] Sign-in code', 'netsensai-shield' ), $site );
            /* translators: 1: code, 2: minutes */
            $body = sprintf( __( "Your sign-in code is: %1\$s\n\nIt is valid for %2\$d minutes and can be used once. If you did not try to sign in, change your password.", 'netsensai-shield' ), $code, self::TTL / 60 );
            return array( $subject, $body );
        } );
        $sent = wp_mail( $user->user_email, $subject, $body );
        ns_shield_2fa_log( $user->ID, $sent ? 'email_sent' : 'email_failed' );
        return $sent ? true : new WP_Error( 'nss_2fa_mail', __( 'The email could not be sent. Use your authenticator app or a backup code.', 'netsensai-shield' ) );
    }
    /** Counts the recent codes and stores a new one; runs under the account's lock. The plain code, or WP_Error. */
    private static function prepare_code( $user ) {
        global $wpdb;
        $recent = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . ns_shield_2fa_table( 'tokens' ) . " WHERE user_id=%d AND kind='email' AND created_at>%d", $user->ID, time() - self::WINDOW ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
        if ( $recent >= self::SENDS_PER_WINDOW ) { return new WP_Error( 'nss_2fa_email_limit', __( 'Too many codes were sent. Wait a few minutes or use another method.', 'netsensai-shield' ) ); }
        ns_shield_2fa_revoke_tokens( $user->ID, array( 'email' ) );
        $code = str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
        if ( ! ns_shield_2fa_add_token( $user->ID, 'email', array( 'hash' => wp_hash_password( $code ), 'expires_at' => time() + self::TTL ) ) ) { return new WP_Error( 'nss_2fa_store', __( 'The code could not be prepared. Try again.', 'netsensai-shield' ) ); }
        return $code;
    }
    public function verify( $user, $input ) {
        $code = preg_replace( '/\s+/', '', (string) $input );
        if ( ! preg_match( '/^\d{6}$/D', $code ) ) { return false; }
        foreach ( ns_shield_2fa_live_tokens( $user->ID, 'email' ) as $token ) {
            if ( wp_check_password( $code, $token->hash, $user->ID ) ) { return ns_shield_2fa_consume_token( $token->id ); }
        }
        return false;
    }
}

/** @return NS_Shield_2FA_Method[] keyed by id. */
function ns_shield_2fa_providers() {
    static $list = null;
    if ( null === $list ) {
        $list = array();
        foreach ( array( new NS_Shield_2FA_Totp(), new NS_Shield_2FA_Backup(), new NS_Shield_2FA_Email() ) as $m ) { $list[ $m->id() ] = $m; }
    }
    return $list;
}

/** Methods the user can use at the challenge, in display order. */
function ns_shield_2fa_available_methods( $user_id ) {
    $out = array();
    foreach ( ns_shield_2fa_providers() as $id => $m ) { if ( $m->is_configured( $user_id ) ) { $out[] = $id; } }
    return $out;
}
