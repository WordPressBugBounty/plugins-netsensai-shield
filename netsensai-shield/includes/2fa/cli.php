<?php
/**
 * Shield 2FA: WP-CLI for server administrators (emergency reset, import, keys). Never prints secrets or codes.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'WP_CLI' ) ) { return; }

/**
 * Two-factor sign-in managed by NETSENSAI Shield.
 */
class NS_Shield_2FA_Command {
    private function user( $id_or_login ) {
        $user = is_numeric( $id_or_login ) ? get_userdata( (int) $id_or_login ) : get_user_by( 'login', $id_or_login );
        if ( ! $user ) { $user = get_user_by( 'email', $id_or_login ); }
        if ( ! $user ) { WP_CLI::error( 'User not found.' ); }
        return $user;
    }

    /**
     * Shows engine, key and per-user state.
     *
     * [<user>]
     * : User ID, login or email.
     */
    public function status( $args ) {
        global $wpdb;
        $out = array( 'engine_active' => ns_shield_2fa_engine_active(), 'two_factor_plugin_active' => ns_shield_2fa_two_factor_active(), 'key_source' => ns_shield_2fa_key_source(), 'pro' => ns_shield_2fa_pro(),
            'users_with_2fa' => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ns_shield_2fa_table( 'users' ) . " WHERE secret IS NOT NULL AND FIND_IN_SET('totp', methods)" ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
        if ( $args ) {
            $user = $this->user( $args[0] ); $row = ns_shield_2fa_user_row( $user->ID );
            $out['user'] = array( 'id' => $user->ID, 'enabled' => ns_shield_2fa_user_enabled( $user->ID ), 'methods' => ns_shield_2fa_methods( $row ), 'backup_codes_left' => count( ns_shield_2fa_live_tokens( $user->ID, 'backup' ) ), 'locked_until' => ns_shield_2fa_locked_until( $user->ID ), 'secret_readable' => $row && $row->secret ? false !== ns_shield_2fa_open( $user->ID, $row->secret ) : null );
        }
        WP_CLI::line( wp_json_encode( $out, JSON_PRETTY_PRINT ) );
    }

    /**
     * Emergency reset: removes the user's 2FA, ends their sessions and trusted devices, and requires a new setup.
     *
     * <user>
     * : User ID, login or email.
     *
     * [--yes]
     * : Skip the confirmation.
     */
    public function reset( $args, $assoc ) {
        $user = $this->user( $args[0] );
        WP_CLI::confirm( sprintf( 'Reset two-factor sign-in for user %d?', $user->ID ), $assoc );
        ns_shield_2fa_reset_user( $user->ID, 'cli' );
        WP_CLI::success( 'Two-factor sign-in reset. At the next sign-in the password opens only the 2FA setup page until the user sets it up again.' );
    }

    /**
     * Imports authenticator keys and backup codes from the Two-Factor plugin.
     *
     * @subcommand import-two-factor
     *
     * [--dry-run]
     * : Only report what would be imported.
     */
    public function import_two_factor( $args, $assoc ) {
        $r = ns_shield_2fa_import_two_factor( ! empty( $assoc['dry-run'] ) );
        WP_CLI::line( wp_json_encode( array( 'total' => $r['total'], 'imported' => $r['imported'], 'skipped' => $r['skipped'] ) ) );
        WP_CLI::success( empty( $assoc['dry-run'] ) ? 'Import finished. Deactivate the Two-Factor plugin to let Shield handle sign-in.' : 'Dry run only.' );
    }

    /** Prints a new installation key line for wp-config.php. Nothing is written. */
    public function keygen() {
        WP_CLI::line( "define( 'NETSENSAI_SHIELD_2FA_KEYS', 'k" . gmdate( 'ymd' ) . ':' . base64_encode( random_bytes( 32 ) ) . "' );" );
        WP_CLI::line( 'Add it to wp-config.php and keep a copy off this server. To rotate, put the new key first and keep the old one after a comma, then run: wp shield 2fa rekey' );
    }

    /** Re-encrypts every stored secret with the current (first) key. */
    public function rekey() {
        global $wpdb;
        if ( 'none' === ns_shield_2fa_key_source() ) { WP_CLI::error( 'No usable key.' ); }
        $changed = 0; $failed = 0;
        foreach ( (array) $wpdb->get_results( 'SELECT user_id, secret, pending_secret FROM ' . ns_shield_2fa_table( 'users' ) . ' WHERE secret IS NOT NULL OR pending_secret IS NOT NULL' ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
            foreach ( array( 'secret', 'pending_secret' ) as $field ) {
                if ( ! $row->$field || ns_shield_2fa_sealed_with_current_key( $row->$field ) ) { continue; }
                $plain = ns_shield_2fa_open( $row->user_id, $row->$field ); $new = false === $plain ? false : ns_shield_2fa_seal( $row->user_id, $plain );
                $done = $new ? $wpdb->query( $wpdb->prepare( 'UPDATE ' . ns_shield_2fa_table( 'users' ) . " SET $field=%s WHERE user_id=%d AND $field=%s", $new, $row->user_id, $row->$field ) ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
                1 === $done ? $changed++ : $failed++;
            }
        }
        WP_CLI::line( wp_json_encode( array( 'changed' => $changed, 'failed' => $failed ) ) );
        $failed ? WP_CLI::error( 'Some secrets could not be opened with the configured keys.' ) : WP_CLI::success( 'Done.' );
    }
}
WP_CLI::add_command( 'shield 2fa', 'NS_Shield_2FA_Command' );
