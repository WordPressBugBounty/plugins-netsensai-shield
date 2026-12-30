<?php
/**
 * NETSENSAI Shield
 *
 * Plugin Name: NETSENSAI Shield
 * Plugin URI: https://www.netsensai.pl/store/
 * Description: NETSENSAI Shield is a security plugin designed to enhance WordPress site protection by offering essential security features based on best practice principles.
 * Version: 1.8.2
 * Requires at least: 5.7
 * Requires PHP: 7.4
 * Author: Rafał Gierlicki
 * Author URI: https://www.netsensai.pl
 * Netsensai Edition Guard: 1
 * Network: true
 * Text Domain: netsensai-shield
 * Domain Path: /languages
 * Contributors: netsensai
 * License: GPLv2 or later
 * License URI: http://www.gnu.org/licenses/gpl-2.0.html
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'NETSENSAI_SHIELD_FREE_FILE', __FILE__ ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- NETSENSAI_SHIELD is the plugin prefix, shared by both editions.
define( 'NETSENSAI_SHIELD_FREE_EDITION', 'free' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- NETSENSAI_SHIELD is the plugin prefix, shared by both editions.

$ns_shield_free_startup_error = static function ( $abort = false ) {
    $message = static function () {
        return __( 'Netsensai Shield could not start because its installation is incomplete. Reinstall this edition before activating it. No settings have been removed.', 'netsensai-shield' );
    };
    if ( defined( 'WP_CLI' ) && WP_CLI ) {
        if ( $abort || ( defined( 'WP_SANDBOX_SCRAPING' ) && WP_SANDBOX_SCRAPING ) ) {
            WP_CLI::error( $message() );
        } else {
            WP_CLI::add_hook( 'after_wp_load', static function () use ( $message ) {
                WP_CLI::warning( $message() );
            } );
        }
    } elseif ( $abort || ( defined( 'WP_SANDBOX_SCRAPING' ) && WP_SANDBOX_SCRAPING ) ) {
        if ( ! headers_sent() ) {
            header_remove( 'Location' );
        }
        wp_die( esc_html( $message() ), esc_html__( 'Plugin unavailable', 'netsensai-shield' ), array( 'response' => $abort ? 503 : 409, 'back_link' => true ) );
    } else {
        $notice = static function () use ( $message ) {
            if ( current_user_can( 'manage_options' ) || current_user_can( 'manage_network_plugins' ) ) {
                echo '<div class="notice notice-error"><p>' . esc_html( $message() ) . '</p></div>';
            }
        };
        add_action( 'admin_notices', $notice );
        add_action( 'network_admin_notices', $notice );
    }
};

if ( ! is_readable( __DIR__ . '/includes/edition-guard.php' ) || ! is_readable( __DIR__ . '/bootstrap.php' ) ) {
    $ns_shield_free_startup_error();
    return;
}

try {
    require_once __DIR__ . '/includes/edition-guard.php';
    if ( ns_shield_free_edition_bootstrap_allowed() ) {
        if ( ! ns_shield_free_edition_files_complete() ) {
            $ns_shield_free_startup_error();
            return;
        }
        define( 'NETSENSAI_SHIELD_FREE_BOOTED', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- NETSENSAI_SHIELD is the plugin prefix, shared by both editions.
        require_once __DIR__ . '/bootstrap.php';
    }
} catch ( Throwable $ns_shield_free_startup_exception ) {
    // Never expose installation paths or continue a partially loaded bootstrap.
    $ns_shield_free_startup_error( true );
}
unset( $ns_shield_free_startup_error, $ns_shield_free_startup_exception );
