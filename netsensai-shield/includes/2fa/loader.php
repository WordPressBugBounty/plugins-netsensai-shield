<?php
/** Shield 2FA engine loader (shared by Free and PRO; generated into each edition with its text domain). */
if ( ! defined( 'ABSPATH' ) ) { exit; }
if ( ! function_exists( 'ns_shield_2fa_keys' ) ) {
    foreach ( array( 'crypto', 'store', 'totp', 'providers', 'policy', 'login', 'account', 'import', 'admin', 'users', 'cli' ) as $ns_shield_2fa_part ) {
        require_once __DIR__ . '/' . $ns_shield_2fa_part . '.php';
    }
    unset( $ns_shield_2fa_part );
}
