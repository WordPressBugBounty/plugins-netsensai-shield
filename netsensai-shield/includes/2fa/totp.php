<?php
/**
 * Shield 2FA: RFC 6238 TOTP (HMAC-SHA1, 6 digits, 30 s, ±1 step) and RFC 4648 base32.
 * Interoperable profile for Google/Microsoft Authenticator, Authy and 1Password.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'NS_SHIELD_2FA_PERIOD', 30 );
define( 'NS_SHIELD_2FA_DIGITS', 6 );
define( 'NS_SHIELD_2FA_WINDOW', 1 );

function ns_shield_2fa_base32_encode( $raw ) {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits = ''; $out = '';
    foreach ( str_split( $raw ) as $c ) { $bits .= str_pad( decbin( ord( $c ) ), 8, '0', STR_PAD_LEFT ); }
    foreach ( str_split( $bits, 5 ) as $chunk ) { $out .= $alphabet[ bindec( str_pad( $chunk, 5, '0' ) ) ]; }
    return $out;
}

/** Strict decoder: false on any character outside the alphabet (spaces, dashes and padding are ignored). */
function ns_shield_2fa_base32_decode( $text ) {
    $text = strtoupper( preg_replace( '/[\s=-]/', '', (string) $text ) );
    if ( '' === $text || ! preg_match( '/^[A-Z2-7]+$/D', $text ) ) { return false; }
    $bits = '';
    foreach ( str_split( $text ) as $c ) { $bits .= str_pad( decbin( strpos( 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $c ) ), 5, '0', STR_PAD_LEFT ); }
    $out = '';
    foreach ( str_split( $bits, 8 ) as $byte ) { if ( 8 === strlen( $byte ) ) { $out .= chr( bindec( $byte ) ); } }
    return $out;
}

function ns_shield_2fa_new_totp_secret() {
    return ns_shield_2fa_base32_encode( random_bytes( 20 ) );
}

/** HOTP value for counter $step (RFC 4226 dynamic truncation). */
function ns_shield_2fa_hotp( $key, $step, $digits = NS_SHIELD_2FA_DIGITS ) {
    $counter = pack( 'N2', ( $step >> 32 ) & 0xFFFFFFFF, $step & 0xFFFFFFFF );
    $h = hash_hmac( 'sha1', $counter, $key, true );
    $o = ord( $h[19] ) & 0x0F;
    $bin = ( ( ord( $h[ $o ] ) & 0x7F ) << 24 ) | ( ord( $h[ $o + 1 ] ) << 16 ) | ( ord( $h[ $o + 2 ] ) << 8 ) | ord( $h[ $o + 3 ] );
    return str_pad( (string) ( $bin % ( 10 ** $digits ) ), $digits, '0', STR_PAD_LEFT );
}

function ns_shield_2fa_totp_at( $secret_b32, $time, $digits = NS_SHIELD_2FA_DIGITS ) {
    $key = ns_shield_2fa_base32_decode( $secret_b32 );
    return false === $key ? false : ns_shield_2fa_hotp( $key, intdiv( (int) $time, NS_SHIELD_2FA_PERIOD ), $digits );
}

/** Matching time step within ±window, or false. Constant-time comparison per candidate. */
function ns_shield_2fa_totp_match( $secret_b32, $code, $time = null ) {
    $code = preg_replace( '/\s+/', '', (string) $code );
    $key = ns_shield_2fa_base32_decode( $secret_b32 );
    if ( false === $key || ! preg_match( '/^\d{' . NS_SHIELD_2FA_DIGITS . '}$/D', $code ) ) { return false; }
    $now = intdiv( null === $time ? time() : (int) $time, NS_SHIELD_2FA_PERIOD );
    $found = false;
    for ( $d = -NS_SHIELD_2FA_WINDOW; $d <= NS_SHIELD_2FA_WINDOW; $d++ ) {
        if ( hash_equals( ns_shield_2fa_hotp( $key, $now + $d ), $code ) && false === $found ) { $found = $now + $d; }
    }
    return $found;
}

function ns_shield_2fa_otpauth_uri( $user, $secret_b32 ) {
    $issuer = wp_strip_all_tags( html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
    $issuer = '' !== trim( $issuer ) ? trim( $issuer ) : (string) wp_parse_url( home_url(), PHP_URL_HOST );
    $label = rawurlencode( str_replace( ':', '', $issuer ) ) . ':' . rawurlencode( $user->user_login );
    return 'otpauth://totp/' . $label . '?secret=' . $secret_b32 . '&issuer=' . rawurlencode( $issuer ) . '&algorithm=SHA1&digits=' . NS_SHIELD_2FA_DIGITS . '&period=' . NS_SHIELD_2FA_PERIOD;
}
