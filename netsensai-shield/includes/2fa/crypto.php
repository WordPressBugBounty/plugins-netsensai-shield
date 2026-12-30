<?php
/**
 * Shield 2FA: installation key and authenticated encryption of TOTP secrets.
 * Format nss2fa:v1:<kid>:<base64url(nonce24 || ciphertext)>, XChaCha20-Poly1305-IETF, AD bound to user and field.
 * Keys come only from wp-config.php (NETSENSAI_SHIELD_2FA_KEYS), or as a warned fallback from the WordPress salts.
 * The PRO licence/encryption material is never used here (risk S14).
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'NS_SHIELD_2FA_SEAL_PREFIX', 'nss2fa:v1:' );

/** Ordered kid => 32-byte key. The first key seals; the others only open (rotation). */
function ns_shield_2fa_keys() {
    static $keys = null;
    if ( null !== $keys ) { return $keys; }
    $keys = array();
    if ( defined( 'NETSENSAI_SHIELD_2FA_KEYS' ) && is_string( NETSENSAI_SHIELD_2FA_KEYS ) && '' !== NETSENSAI_SHIELD_2FA_KEYS ) {
        foreach ( explode( ',', NETSENSAI_SHIELD_2FA_KEYS ) as $entry ) {
            $parts = explode( ':', trim( $entry ), 2 );
            $raw = 2 === count( $parts ) ? base64_decode( $parts[1], true ) : false;
            if ( ! preg_match( '/^k[a-z0-9]{1,15}$/D', $parts[0] ) || false === $raw || 32 !== strlen( $raw ) || isset( $keys[ $parts[0] ] ) ) { $keys = array(); break; }
            $keys[ $parts[0] ] = $raw;
        }
        if ( ! $keys ) { return $keys; } // A broken constant must not silently fall back to the salts.
    }
    $salt = ns_shield_2fa_salt_key();
    if ( $salt ) { $keys['wp'] = $salt; }
    return $keys;
}

/** Fallback key derived from wp-config salts; unusable when the salts are missing or still the defaults. */
function ns_shield_2fa_salt_key() {
    $material = '';
    foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY' ) as $name ) {
        $value = defined( $name ) ? (string) constant( $name ) : '';
        if ( strlen( $value ) < 32 || false !== strpos( $value, 'put your unique phrase here' ) ) { return false; }
        $material .= $value;
    }
    return hash_hkdf( 'sha256', $material, 32, 'netsensai-shield-2fa-v1' );
}

function ns_shield_2fa_key_source() {
    $keys = ns_shield_2fa_keys();
    if ( ! $keys || ! ns_shield_2fa_crypto_available() ) { return 'none'; }
    return 'wp' === array_key_first( $keys ) ? 'salts' : 'constant';
}

function ns_shield_2fa_crypto_available() {
    return function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) && function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt' );
}

function ns_shield_2fa_ad( $user_id, $kid ) {
    return 'nss2fa|v1|' . $kid . '|' . (int) $user_id . '|totp';
}

function ns_shield_2fa_seal( $user_id, $plain ) {
    $keys = ns_shield_2fa_keys();
    if ( ! $keys || ! ns_shield_2fa_crypto_available() || ! is_string( $plain ) || '' === $plain ) { return false; }
    $kid = (string) array_key_first( $keys );
    $nonce = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
    $box = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $plain, ns_shield_2fa_ad( $user_id, $kid ), $nonce, $keys[ $kid ] );
    return NS_SHIELD_2FA_SEAL_PREFIX . $kid . ':' . rtrim( strtr( base64_encode( $nonce . $box ), '+/', '-_' ), '=' );
}

/** Secret, or false when the value cannot be authenticated with a configured key. */
function ns_shield_2fa_open( $user_id, $sealed ) {
    if ( ! is_string( $sealed ) || 0 !== strpos( $sealed, NS_SHIELD_2FA_SEAL_PREFIX ) || ! ns_shield_2fa_crypto_available() ) { return false; }
    $parts = explode( ':', substr( $sealed, strlen( NS_SHIELD_2FA_SEAL_PREFIX ) ), 2 );
    $keys = ns_shield_2fa_keys();
    if ( 2 !== count( $parts ) || ! isset( $keys[ $parts[0] ] ) ) { return false; }
    $raw = base64_decode( strtr( $parts[1], '-_', '+/' ), true );
    $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
    if ( false === $raw || strlen( $raw ) <= $n + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES ) { return false; }
    try {
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( substr( $raw, $n ), ns_shield_2fa_ad( $user_id, $parts[0] ), substr( $raw, 0, $n ), $keys[ $parts[0] ] );
    } catch ( Throwable $e ) {
        return false;
    }
    return is_string( $plain ) && '' !== $plain ? $plain : false;
}

function ns_shield_2fa_sealed_with_current_key( $sealed ) {
    $keys = ns_shield_2fa_keys();
    return $keys && is_string( $sealed ) && 0 === strpos( $sealed, NS_SHIELD_2FA_SEAL_PREFIX . array_key_first( $keys ) . ':' );
}

/** Keyed, non-reversible IP marker for the audit log (no raw addresses stored). */
function ns_shield_2fa_ip_hash() {
    $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Hashed, never stored or printed.
    return substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 16 );
}
