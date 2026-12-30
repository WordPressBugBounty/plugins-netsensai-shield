<?php
/** Shared activation fencing, identical in both independent distributions. */
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Reviewed (K1): the activation fence must read and write in single SQL statements guarded by GET_LOCK, bypassing caches. Interpolated parts are only $wpdb table names, fixed column names and fragments already built by $wpdb->prepare(); %i needs WP 6.2 (minimum is 5.7). The update_option*/update_site_option* actions are WordPress core hooks fired on purpose after the fenced write.

if ( ! class_exists( 'Netsensai_Shield_Edition_Lock', false ) ) {
    final class Netsensai_Shield_Edition_Lock { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Netsensai is the vendor prefix, shared by both editions.
        private static $owner = 0;
        private static $token = '';
        private static $name = '';
        private static $table = '';
        private static $state;
        private static $refuse;
        private static $writing = false;

        public static function register( $state, $refuse ) {
            if ( self::$state ) {
                return;
            }
            self::$state = $state;
            self::$refuse = $refuse;
            add_filter( 'pre_update_option_active_plugins', array( __CLASS__, 'local' ), PHP_INT_MAX, 2 );
            add_filter( 'pre_update_site_option_active_sitewide_plugins', array( __CLASS__, 'network' ), PHP_INT_MAX, 4 );
            register_shutdown_function( array( __CLASS__, 'release' ) );
        }

        public static function acquire() {
            global $wpdb;
            if ( self::$owner ) {
                if ( ! self::owns() ) {
                    call_user_func( self::$refuse );
                }
                return;
            }
            self::$table = $wpdb->get_blog_prefix( is_multisite() ? get_main_site_id() : get_current_blog_id() ) . 'options';
            self::$name = 'nss-' . hash( 'sha256', DB_NAME . ':' . $wpdb->base_prefix . ':' . get_current_network_id() );
            // MySQL names are limited to 64 characters. No expiring get/set lease.
            self::$name = substr( self::$name, 0, 64 );
            do_action( 'netsensai_shield_before_edition_lock' );
            $wpdb->last_error = '';
            $lock = $wpdb->get_var( $wpdb->prepare( 'SELECT IF(GET_LOCK(%s, 0) = 1, CONNECTION_ID(), 0)', self::$name ) );
            self::$owner = (int) $lock;
            if ( ! self::$owner ) {
                // No result or an SQL error means the database has no named locks (e.g. SQLite), not a second edition.
                call_user_func( self::$refuse, null === $lock || '' !== $wpdb->last_error ? 'database' : 'conflict' );
            }
            self::$token = bin2hex( random_bytes( 24 ) );
            $claimed = $wpdb->query( $wpdb->prepare(
                "INSERT INTO " . self::$table . " (option_name, option_value, autoload) SELECT 'netsensai_shield_guard_owner_v1', %s, 'no' WHERE IS_USED_LOCK(%s) = %d AND CONNECTION_ID() = %d ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'no'",
                self::$token, self::$name, self::$owner, self::$owner
            ) );
            if ( ! $claimed || ! self::owns() ) {
                call_user_func( self::$refuse );
            }
            do_action( 'netsensai_shield_edition_locked', self::$owner, self::$name );
        }

        private static function fence() {
            global $wpdb;
            return $wpdb->prepare( "g.option_name = 'netsensai_shield_guard_owner_v1' AND g.option_value = %s AND IS_USED_LOCK(%s) = %d AND CONNECTION_ID() = %d", self::$token, self::$name, self::$owner, self::$owner );
        }

        public static function owns() {
            global $wpdb;
            return self::$owner && '1' === (string) $wpdb->get_var( 'SELECT 1 FROM ' . self::$table . ' g WHERE ' . self::fence() );
        }

        public static function release() {
            global $wpdb;
            if ( self::$owner && isset( $wpdb ) ) {
                // The server will never release a different connection's lock.
                $wpdb->get_var( $wpdb->prepare( 'SELECT IF(CONNECTION_ID() = %d, RELEASE_LOCK(%s), 0)', self::$owner, self::$name ) );
            }
            self::$owner = 0;
        }

        public static function local( $value, $old ) {
            return self::persist( $value, $old, false, 0 );
        }

        public static function network( $value, $old, $option, $network_id ) {
            return self::persist( $value, $old, true, $network_id );
        }

        private static function persist( $value, $old, $network, $network_id ) {
            global $wpdb;
            if ( $value === $old ) {
                return $value;
            }
            if ( ! is_array( $value ) || ( $network && (int) $network_id !== (int) get_current_network_id() ) ) {
                call_user_func( self::$refuse );
            }
            self::acquire();
            $table = $network ? $wpdb->sitemeta : $wpdb->options;
            $field = $network ? 'meta_value' : 'option_value';
            $option = $network ? 'active_sitewide_plugins' : 'active_plugins';
            $where = $network ? $wpdb->prepare( 'site_id = %d AND meta_key = %s', $network_id, $option ) : $wpdb->prepare( 'option_name = %s', $option );
            $raw = $wpdb->get_var( "SELECT $field FROM $table WHERE $where" );
            $fresh = (array) maybe_unserialize( $raw );
            $original_old = $old;
            $old = (array) $old;
            if ( $network ) {
                $merged = array_diff_key( $fresh, array_diff_key( $old, $value ) );
                foreach ( $value as $file => $time ) {
                    if ( ! isset( $old[ $file ] ) || $old[ $file ] !== $time ) {
                        $merged[ $file ] = $time;
                    }
                }
            } else {
                $merged = array_values( array_unique( array_merge( array_diff( $fresh, array_diff( $old, $value ) ), array_diff( $value, $old ) ) ) );
                sort( $merged );
            }
            // A direct/silent activation must obey the same policy as the sandbox.
            $state = call_user_func( self::$state, true );
            $present = array_values( $state['network'] );
            foreach ( $state['sites'] as $entries ) {
                $present = array_merge( $present, array_values( $entries ) );
            }
            $added = $network ? array_keys( array_diff_key( $merged, $fresh ) ) : array_diff( $merged, $fresh );
            $catalog = get_plugins();
            foreach ( $added as $file ) {
                $domain = isset( $catalog[ $file ]['TextDomain'] ) ? $catalog[ $file ]['TextDomain'] : '';
                $other = 'netsensai-shield' === $domain ? 'pro' : ( 'netsensai-shield-pro' === $domain ? 'free' : '' );
                if ( $other && in_array( $other, $present, true ) ) {
                    call_user_func( self::$refuse );
                }
            }
            do_action( 'netsensai_shield_before_edition_persist', $option );
            $serialized = maybe_serialize( $merged );
            // Ownership and the write are ONE SQL statement. Reconnects cannot
            // turn an expired/dead owner into a writer after a successor acquired.
            if ( null === $raw ) {
                $columns = $network ? '(site_id, meta_key, meta_value)' : '(option_name, option_value, autoload)';
                $values = $network ? $wpdb->prepare( '%d, %s, %s', $network_id, $option, $serialized ) : $wpdb->prepare( "%s, %s, 'yes'", $option, $serialized );
                $sql = "INSERT INTO $table $columns SELECT $values FROM " . self::$table . ' g WHERE ' . self::fence();
            } else {
                $target = $network ? $wpdb->prepare( 't.site_id = %d AND t.meta_key = %s', $network_id, $option ) : $wpdb->prepare( 't.option_name = %s', $option );
                $sql = "UPDATE $table t JOIN " . self::$table . ' g ON ' . self::fence() . $wpdb->prepare( " SET t.$field = %s WHERE ", $serialized ) . $target;
            }
            $written = $wpdb->query( $sql );
            if ( false === $written || ! self::owns() || $serialized !== $wpdb->get_var( "SELECT $field FROM $table WHERE $where" ) ) {
                call_user_func( self::$refuse );
            }
            if ( $network ) {
                wp_cache_delete( $network_id . ':' . $option, 'site-options' );
                wp_cache_delete( $network_id . ':notoptions', 'site-options' );
            } else {
                wp_cache_delete( $option, 'options' );
                wp_cache_delete( 'alloptions', 'options' );
                wp_cache_delete( 'notoptions', 'options' );
            }
            self::$writing = true;
            try {
                if ( $network ) {
                    do_action( 'update_site_option_' . $option, $option, $merged, $old, $network_id );
                    do_action( 'update_site_option', $option, $merged, $old, $network_id );
                } else {
                    do_action( 'update_option_' . $option, $old, $merged, $option );
                    do_action( 'updated_option', $option, $old, $merged );
                }
            } finally {
                self::$writing = false;
            }
            // Core activate_plugin ignores update_option's boolean. Returning
            // its old value prevents a SECOND, unfenced Core write. Fresh reads
            // see the committed value; do not use update_option's boolean as an
            // activation result. Core's activation hooks still run normally.
            return $original_old;
        }
    }
}
