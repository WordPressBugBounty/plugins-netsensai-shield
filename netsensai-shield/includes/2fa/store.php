<?php
/**
 * Shield 2FA: storage. Network-wide tables (users are shared in multisite).
 * Every security decision is one conditional statement whose affected-row count is the verdict.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'NS_SHIELD_2FA_MAX_FAILURES', 5 );
define( 'NS_SHIELD_2FA_LOCK_SECONDS', 300 );
define( 'NS_SHIELD_2FA_RESERVE_STALE', 60 ); // Longer than any request that checks one code; see ns_shield_2fa_recover_stale_attempts().

define( 'NS_SHIELD_2FA_DB_VERSION', 2 );
define( 'NS_SHIELD_2FA_DB_MIN', 1 ); // The oldest schema the engine runs on. Version 2 only adds log columns, so a failed migration must not stop sign-in.

function ns_shield_2fa_table( $name ) {
    global $wpdb;
    return $wpdb->base_prefix . 'nss_2fa_' . $name;
}

function ns_shield_2fa_install_schema() {
    global $wpdb;
    $have = (int) get_site_option( 'ns_shield_2fa_db', 0 );
    if ( $have >= NS_SHIELD_2FA_DB_VERSION ) { return true; }
    return ( $have >= NS_SHIELD_2FA_DB_MIN || ns_shield_2fa_create_tables() ) && ns_shield_2fa_migrate_log();
}
add_action( 'plugins_loaded', 'ns_shield_2fa_install_schema', 5 );

/** Log columns that are not there yet. Failure is not silent: it keeps version 1, waits an hour and warns the administrator. */
function ns_shield_2fa_log_columns_missing() {
    global $wpdb;
    $have = (array) $wpdb->get_col( 'SHOW COLUMNS FROM ' . ns_shield_2fa_table( 'log' ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table, fixed name; schema check.
    return array_diff( array( 'actor_id', 'detail' ), $have );
}

function ns_shield_2fa_migrate_log() {
    global $wpdb;
    if ( get_site_transient( 'ns_shield_2fa_migrate_wait' ) ) { return false; }
    $columns = array( 'actor_id' => 'ADD actor_id BIGINT UNSIGNED NOT NULL DEFAULT 0', 'detail' => "ADD detail VARCHAR(120) NOT NULL DEFAULT ''" );
    $missing = array_intersect_key( $columns, array_flip( ns_shield_2fa_log_columns_missing() ) );
    if ( $missing ) { $wpdb->query( 'ALTER TABLE ' . ns_shield_2fa_table( 'log' ) . ' ' . implode( ', ', $missing ) ); } // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseSchema, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table, fixed schema.
    if ( ns_shield_2fa_log_columns_missing() ) { // Asked again: a parallel request may have added them first.
        set_site_transient( 'ns_shield_2fa_migrate_wait', 1, HOUR_IN_SECONDS );
        return false;
    }
    update_site_option( 'ns_shield_2fa_db', NS_SHIELD_2FA_DB_VERSION );
    return true;
}

function ns_shield_2fa_log_extended() {
    return (int) get_site_option( 'ns_shield_2fa_db', 0 ) >= NS_SHIELD_2FA_DB_VERSION;
}

function ns_shield_2fa_schema_notice() {
    if ( ns_shield_2fa_log_extended() || ! ns_shield_2fa_engine_active() || ! ns_shield_2fa_admin_cap() ) { return; }
    echo '<div id="nss-2fa-schema-notice" class="notice notice-warning"><p>' . esc_html__( 'Shield 2FA keeps working, but its security log could not be upgraded, so administrator operations are logged without the acting user. The upgrade is retried every hour; check the database permissions.', 'netsensai-shield' ) . '</p></div>';
}
add_action( 'admin_notices', 'ns_shield_2fa_schema_notice' );

/** The version 1 schema. Later versions are added by migration, so an update and a new install take the same path. */
function ns_shield_2fa_create_tables() {
    global $wpdb;
    $c = $wpdb->get_charset_collate();
    $sql = array(
        'CREATE TABLE IF NOT EXISTS ' . ns_shield_2fa_table( 'users' ) . " (
            user_id BIGINT UNSIGNED NOT NULL,
            secret VARCHAR(255) NULL,
            pending_secret VARCHAR(255) NULL,
            pending_at BIGINT NOT NULL DEFAULT 0,
            last_step BIGINT NOT NULL DEFAULT 0,
            methods VARCHAR(64) NOT NULL DEFAULT '',
            failures INT NOT NULL DEFAULT 0,
            locked_until BIGINT NOT NULL DEFAULT 0,
            enrolled_at BIGINT NOT NULL DEFAULT 0,
            updated_at BIGINT NOT NULL DEFAULT 0,
            PRIMARY KEY  (user_id)
        ) $c",
        'CREATE TABLE IF NOT EXISTS ' . ns_shield_2fa_table( 'tokens' ) . " (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            kind VARCHAR(16) NOT NULL,
            lookup CHAR(64) NULL,
            hash VARCHAR(255) NULL,
            data TEXT NULL,
            attempts INT NOT NULL DEFAULT 0,
            created_at BIGINT NOT NULL DEFAULT 0,
            expires_at BIGINT NOT NULL DEFAULT 0,
            used_at BIGINT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY lookup (lookup),
            KEY user_kind (user_id, kind)
        ) $c",
        'CREATE TABLE IF NOT EXISTS ' . ns_shield_2fa_table( 'log' ) . " (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            event VARCHAR(32) NOT NULL,
            ip_hash CHAR(16) NOT NULL DEFAULT '',
            created_at BIGINT NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY user_time (user_id, created_at)
        ) $c",
    );
    foreach ( $sql as $statement ) {
        if ( false === $wpdb->query( $statement ) ) { return false; } // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed schema with internal table names.
    }
    update_site_option( 'ns_shield_2fa_db', NS_SHIELD_2FA_DB_MIN );
    return true;
}

/** Fresh row from the database (no object cache), or null. False on database error. */
function ns_shield_2fa_user_row( $user_id ) {
    global $wpdb;
    $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ns_shield_2fa_table( 'users' ) . ' WHERE user_id=%d', $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
    return $wpdb->last_error ? false : $row;
}

function ns_shield_2fa_methods( $row ) {
    return $row && '' !== $row->methods ? explode( ',', $row->methods ) : array();
}

function ns_shield_2fa_user_enabled( $user_id ) {
    $row = ns_shield_2fa_user_row( $user_id );
    if ( false === $row ) { return true; } // Fail closed: unknown state still asks for a second factor.
    return $row && in_array( 'totp', ns_shield_2fa_methods( $row ), true ) && ! empty( $row->secret );
}

/** Creates the user row if missing (primary key makes this atomic). */
function ns_shield_2fa_ensure_user( $user_id ) {
    global $wpdb;
    $done = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . ns_shield_2fa_table( 'users' ) . ' (user_id, updated_at) VALUES (%d, %d)', $user_id, time() ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
    return false !== $done;
}

function ns_shield_2fa_update_user( $user_id, array $fields ) {
    global $wpdb;
    if ( ! ns_shield_2fa_ensure_user( $user_id ) ) { return false; }
    $fields['updated_at'] = time();
    return false !== $wpdb->update( ns_shield_2fa_table( 'users' ), $fields, array( 'user_id' => (int) $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin-owned 2FA table, always fresh (no object cache for security state).
}

/** Accepts TOTP time step $step only if no equal or newer step was accepted before. */
function ns_shield_2fa_claim_step( $user_id, $step ) {
    global $wpdb;
    $n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . ns_shield_2fa_table( 'users' ) . ' SET last_step=%d, updated_at=%d WHERE user_id=%d AND last_step < %d', $step, time(), $user_id, $step ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
    return 1 === $n;
}

function ns_shield_2fa_add_token( $user_id, $kind, array $fields ) {
    global $wpdb;
    $row = array_merge( array( 'user_id' => (int) $user_id, 'kind' => $kind, 'created_at' => time(), 'expires_at' => 0 ), $fields );
    if ( isset( $row['data'] ) && is_array( $row['data'] ) ) { $row['data'] = wp_json_encode( $row['data'] ); }
    return $wpdb->insert( ns_shield_2fa_table( 'tokens' ), $row ) ? (int) $wpdb->insert_id : false; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin-owned 2FA table, always fresh (no object cache for security state).
}

/** Marks a token used. True only for the single request that performed the change. */
function ns_shield_2fa_consume_token( $id ) {
    global $wpdb;
    $now = time();
    $n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . ns_shield_2fa_table( 'tokens' ) . ' SET used_at=%d WHERE id=%d AND used_at IS NULL AND (expires_at=0 OR expires_at>%d)', $now, $id, $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
    return 1 === $n;
}

/** Unused, unexpired tokens of a kind (hash-verified kinds: backup, email). */
function ns_shield_2fa_live_tokens( $user_id, $kind ) {
    global $wpdb;
    return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, hash, data, attempts, created_at, expires_at FROM ' . ns_shield_2fa_table( 'tokens' ) . ' WHERE user_id=%d AND kind=%s AND used_at IS NULL AND (expires_at=0 OR expires_at>%d) ORDER BY id', $user_id, $kind, time() ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
}

/** High-entropy token lookup by SHA-256. */
function ns_shield_2fa_token_by_secret( $kind, $secret ) {
    global $wpdb;
    if ( ! is_string( $secret ) || ! preg_match( '/^[A-Za-z0-9_-]{32,128}$/D', $secret ) ) { return null; }
    return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ns_shield_2fa_table( 'tokens' ) . ' WHERE lookup=%s AND kind=%s AND used_at IS NULL AND expires_at>%d', hash( 'sha256', $secret ), $kind, time() ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
}

function ns_shield_2fa_new_secret_token() {
    return rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );
}

/** Invalidates every unused token of the given kinds (null = all) for a user. */
function ns_shield_2fa_revoke_tokens( $user_id, $kinds = null ) {
    global $wpdb;
    $sql = 'UPDATE ' . ns_shield_2fa_table( 'tokens' ) . ' SET used_at=%d WHERE user_id=%d AND used_at IS NULL';
    $args = array( time(), $user_id );
    if ( $kinds ) { $sql .= ' AND kind IN (' . implode( ',', array_fill( 0, count( $kinds ), '%s' ) ) . ')'; $args = array_merge( $args, $kinds ); }
    return false !== $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
}

/** Invalidates one trusted device of this user. True only when that live row existed. */
function ns_shield_2fa_revoke_device_token( $user_id, $id ) {
    global $wpdb;
    $n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . ns_shield_2fa_table( 'tokens' ) . " SET used_at=%d WHERE id=%d AND user_id=%d AND kind='device' AND used_at IS NULL", time(), $id, $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
    return 1 === $n;
}

function ns_shield_2fa_update_token_data( $id, array $data ) {
    global $wpdb;
    return false !== $wpdb->update( ns_shield_2fa_table( 'tokens' ), array( 'data' => wp_json_encode( $data ) ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin-owned 2FA table, always fresh (no object cache for security state).
}

/** Bounded attempt counter on a challenge row. */
function ns_shield_2fa_count_attempt( $token_id, $max ) {
    global $wpdb;
    $n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . ns_shield_2fa_table( 'tokens' ) . ' SET attempts=attempts+1 WHERE id=%d AND used_at IS NULL AND attempts < %d', $token_id, $max ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
    return 1 === $n;
}

/** Account lock: the fifth failed code in a row locks the account for 5 minutes, then the count starts again. Never permanent. */
function ns_shield_2fa_register_failure( $user_id ) {
    global $wpdb;
    ns_shield_2fa_ensure_user( $user_id );
    $now = time();
    $wpdb->query( $wpdb->prepare( 'UPDATE ' . ns_shield_2fa_table( 'users' ) . ' SET locked_until=IF(failures+1>=%d, %d, locked_until), failures=IF(failures+1>=%d, 0, failures+1), updated_at=%d WHERE user_id=%d', NS_SHIELD_2FA_MAX_FAILURES, $now + NS_SHIELD_2FA_LOCK_SECONDS, NS_SHIELD_2FA_MAX_FAILURES, $now, $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
    ns_shield_2fa_log( $user_id, 'failure' );
    if ( ns_shield_2fa_locked_until( $user_id ) ) { ns_shield_2fa_log( $user_id, 'locked' ); }
}

/**
 * K10C (C4): takes one of the NS_SHIELD_2FA_MAX_FAILURES attempts before a sign-in code is checked, in one conditional write.
 * Parallel requests cannot all pass a lock that was read earlier: the count already holds the attempts in flight.
 */
function ns_shield_2fa_reserve_attempt( $user_id ) {
    global $wpdb;
    if ( ! ns_shield_2fa_ensure_user( $user_id ) ) { return false; }
    $now = time();
    $n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . ns_shield_2fa_table( 'users' ) . ' SET failures=failures+1, updated_at=%d WHERE user_id=%d AND locked_until<=%d AND failures<%d', $now, $user_id, $now, NS_SHIELD_2FA_MAX_FAILURES ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
    return 1 === $n;
}

/**
 * K10C 3b: a request that died after its reservation (fatal error, time limit, killed worker) leaves the count raised. Five such leave
 * failures=MAX with no lock: every reservation refuses and nothing would ever reset it. When the count is full and nobody reserved for
 * NS_SHIELD_2FA_RESERVE_STALE seconds, it is treated as five failures: the ordinary 5-minute lock, set by one conditional write. True when this request set it.
 */
function ns_shield_2fa_recover_stale_attempts( $user_id ) {
    global $wpdb;
    $now = time();
    $n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . ns_shield_2fa_table( 'users' ) . ' SET locked_until=%d, failures=0, updated_at=%d WHERE user_id=%d AND failures>=%d AND locked_until<=%d AND updated_at<%d', $now + NS_SHIELD_2FA_LOCK_SECONDS, $now, $user_id, NS_SHIELD_2FA_MAX_FAILURES, $now, $now - NS_SHIELD_2FA_RESERVE_STALE ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
    if ( 1 !== $n ) { return false; }
    ns_shield_2fa_log( $user_id, 'locked' );
    return true;
}

/** Reserve one attempt, or say why not: ok | locked | busy. Shared by the sign-in challenge and the account page (K10E, D1). */
function ns_shield_2fa_take_attempt( $user_id ) {
    if ( ns_shield_2fa_reserve_attempt( $user_id ) ) { return 'ok'; }
    ns_shield_2fa_recover_stale_attempts( $user_id );
    return ns_shield_2fa_locked_until( $user_id ) ? 'locked' : 'busy';
}

/** A reserved attempt failed. The attempt that filled the count starts the 5-minute lock, as ns_shield_2fa_register_failure() does. */
function ns_shield_2fa_reserved_failure( $user_id ) {
    global $wpdb;
    $now = time();
    $wpdb->query( $wpdb->prepare( 'UPDATE ' . ns_shield_2fa_table( 'users' ) . ' SET locked_until=IF(failures>=%d, %d, locked_until), failures=IF(failures>=%d, 0, failures), updated_at=%d WHERE user_id=%d', NS_SHIELD_2FA_MAX_FAILURES, $now + NS_SHIELD_2FA_LOCK_SECONDS, NS_SHIELD_2FA_MAX_FAILURES, $now, $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
    ns_shield_2fa_log( $user_id, 'failure' );
    if ( ns_shield_2fa_locked_until( $user_id ) ) { ns_shield_2fa_log( $user_id, 'locked' ); }
}

/** K10C (C10): runs $fn under a MySQL named lock, so a count and the write after it cannot interleave between requests. Null when the lock stays busy. */
function ns_shield_2fa_with_lock( $name, callable $fn ) {
    global $wpdb;
    $lock = 'nss2fa-' . md5( $wpdb->base_prefix . $name );
    if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) { return null; } // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named lock, nothing to cache.
    try {
        return $fn();
    } finally {
        $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Named lock, nothing to cache.
    }
}

/** Failed codes left before the lock. */
function ns_shield_2fa_attempts_left( $user_id ) {
    $row = ns_shield_2fa_user_row( $user_id );
    return max( 1, NS_SHIELD_2FA_MAX_FAILURES - ( $row ? (int) $row->failures : 0 ) );
}

function ns_shield_2fa_clear_failures( $user_id ) {
    global $wpdb;
    $wpdb->query( $wpdb->prepare( 'UPDATE ' . ns_shield_2fa_table( 'users' ) . ' SET failures=0, locked_until=0 WHERE user_id=%d', $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
}

function ns_shield_2fa_locked_until( $user_id ) {
    $row = ns_shield_2fa_user_row( $user_id );
    if ( false === $row ) { return time() + 60; }
    return $row && (int) $row->locked_until > time() ? (int) $row->locked_until : 0;
}

/** $actor: who did it when that is not the account itself. $detail: a reason typed by an administrator; never a password, code or secret. */
function ns_shield_2fa_log( $user_id, $event, $actor = 0, $detail = '' ) {
    global $wpdb;
    $row = array( 'user_id' => (int) $user_id, 'event' => substr( (string) $event, 0, 32 ), 'ip_hash' => ns_shield_2fa_ip_hash(), 'created_at' => time() );
    if ( ns_shield_2fa_log_extended() ) { $row['actor_id'] = (int) $actor; $row['detail'] = mb_substr( (string) $detail, 0, 120 ); }
    $wpdb->insert( ns_shield_2fa_table( 'log' ), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin-owned 2FA table, always fresh (no object cache for security state).
    do_action( 'ns_shield_2fa_event', (int) $user_id, (string) $event, (int) $actor );
}

/** Removes all 2FA state of a user (admin reset, user deletion). */
function ns_shield_2fa_delete_user_data( $user_id ) {
    global $wpdb;
    $ok = false !== $wpdb->delete( ns_shield_2fa_table( 'tokens' ), array( 'user_id' => (int) $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin-owned 2FA table, always fresh (no object cache for security state).
    return false !== $wpdb->delete( ns_shield_2fa_table( 'users' ), array( 'user_id' => (int) $user_id ) ) && $ok; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin-owned 2FA table, always fresh (no object cache for security state).
}
add_action( 'deleted_user', 'ns_shield_2fa_delete_user_data' );

/** Hourly cleanup piggybacks on Shield's existing data cleanup event. */
function ns_shield_2fa_cleanup() {
    global $wpdb;
    $now = time();
    $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . ns_shield_2fa_table( 'tokens' ) . " WHERE kind IN ('challenge','email','device') AND ((used_at IS NOT NULL AND used_at < %d) OR (expires_at > 0 AND expires_at < %d)) LIMIT 500", $now - DAY_IN_SECONDS, $now - DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
    $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . ns_shield_2fa_table( 'log' ) . ' WHERE created_at < %d LIMIT 500', $now - 90 * DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table (ns_shield_2fa_table: $wpdb->base_prefix + fixed name); values only via prepare(); direct and uncached on purpose (atomic single use).
}
add_action( 'ns_shield_data_cleanup', 'ns_shield_2fa_cleanup' );
