<?php
/** Bounded, atomic writes of allowlisted Netsensai-owned Apache sections. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

// phpcs:disable WordPress.WP.AlternativeFunctions,PluginCheck.CodeAnalysis.WriteFile -- Atomic same-directory replacement of the Apache file needs native flock/fopen/rename/chgrp; WP_Filesystem cannot lock or atomically replace it.
function ns_shield_sync_htaccess_section( $marker, $lines ) {
    $markers = array( 'NETSENSAI SHIELD DIRECTORY INDEXING', 'NETSENSAI SHIELD XML-RPC', 'NS_SHIELD_SECURITY_HEADERS' );
    if ( ! in_array( $marker, $markers, true ) || ! is_array( $lines ) || count( $lines ) > 30 ) {
        return new WP_Error( 'ns_shield_invalid_section', 'Invalid section.' );
    }
    foreach ( $lines as $line ) {
        if ( ! is_string( $line ) || strlen( $line ) > 2048 || preg_match( '/[\r\n\x00]/', $line ) || preg_match( '/^# (BEGIN|END) /', $line ) ) {
            return new WP_Error( 'ns_shield_invalid_section', 'Invalid section.' );
        }
    }
    // A site's options cannot impose Apache policy on every site sharing ABSPATH.
    if ( is_multisite() ) { return new WP_Error( 'ns_shield_network_server_policy', 'Shared Apache rules require network server configuration; per-site PHP controls remain active.' ); }
    if ( ! function_exists( 'WP_Filesystem' ) ) { require_once ABSPATH . 'wp-admin/includes/file.php'; }
    global $wp_filesystem;
    if ( ! WP_Filesystem() || ! ( $wp_filesystem instanceof WP_Filesystem_Base ) ) {
        return new WP_Error( 'ns_shield_filesystem_unavailable', 'Filesystem unavailable.' );
    }
    if ( ! ( $wp_filesystem instanceof WP_Filesystem_Direct ) ) {
        return new WP_Error( 'ns_shield_filesystem_transport', 'A local filesystem is required.' );
    }
    $path = ABSPATH . '.htaccess';
    if ( ! $wp_filesystem->exists( $path ) ) { return new WP_Error( 'ns_shield_file_missing', 'Apache configuration is missing.' ); }
    if ( is_link( $path ) || ! $wp_filesystem->is_readable( $path ) || ! $wp_filesystem->is_writable( $path ) || ! $wp_filesystem->is_writable( dirname( $path ) ) ) {
        return new WP_Error( 'ns_shield_file_permissions', 'Apache configuration is not accessible.' );
    }
    if ( function_exists( 'posix_geteuid' ) && fileowner( $path ) !== posix_geteuid() ) { return new WP_Error( 'ns_shield_file_owner', 'The server owner must update this file.' ); }
    if ( filesize( $path ) > 1024 * 1024 ) { return new WP_Error( 'ns_shield_file_size', 'Apache configuration exceeds the safe update limit.' ); }
    // Stable lock survives atomic file replacement. Also honor Core's current-file advisory lock.
    $lock_path = $path . '.ns-shield.lock';
    if ( is_link( $lock_path ) ) { return new WP_Error( 'ns_shield_file_permissions', 'Unsafe lock file.' ); }
    $lock = @fopen( $lock_path, 'c' );
    if ( ! $lock ) { return new WP_Error( 'ns_shield_file_open', 'Cannot lock Apache configuration.' ); }
    $handle = false; $temp = null;
    try {
        if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) { return new WP_Error( 'ns_shield_file_busy', 'Apache configuration is busy. Please retry.' ); }
        $handle = @fopen( $path, 'r+' );
        if ( ! $handle || ! flock( $handle, LOCK_EX | LOCK_NB ) ) { return new WP_Error( 'ns_shield_file_busy', 'Apache configuration is busy. Please retry.' ); }
        $contents = $wp_filesystem->get_contents( $path );
        if ( ! is_string( $contents ) ) { return new WP_Error( 'ns_shield_file_read', 'Apache configuration could not be read.' ); }
        $begin = '# BEGIN ' . $marker; $end = '# END ' . $marker;
        $pattern = '~^' . preg_quote( $begin, '~' ) . '\r?$\n(.*?)^' . preg_quote( $end, '~' ) . '\r?$(?:\n)?~ms';
        $count = preg_match_all( $pattern, $contents, $sections );
        $begins = preg_match_all( '~^' . preg_quote( $begin, '~' ) . '\r?$~m', $contents );
        $ends = preg_match_all( '~^' . preg_quote( $end, '~' ) . '\r?$~m', $contents );
        if ( false === $count || $count > 1 || $begins !== $count || $ends !== $count || ( $count && preg_match( '~^# (?:BEGIN|END) ~m', $sections[1][0] ) ) ) {
            return new WP_Error( 'ns_shield_invalid_markers', 'Apache configuration contains ambiguous sections.' );
        }
        $eol = false !== strpos( $contents, "\r\n" ) ? "\r\n" : "\n";
        $flag = '# NSS-SHIELD: preceding-newline-owned';
        $gap = $count ? 0 === strpos( $sections[1][0], $flag ) : ( '' !== $contents && "\n" !== substr( $contents, -1 ) );
        $block = empty( $lines ) ? '' : $begin . $eol . ( $gap ? $flag . $eol : '' ) . implode( $eol, $lines ) . $eol . $end . $eol;
        if ( $count ) {
            $offset = strpos( $contents, $sections[0][0] );
            $before = substr( $contents, 0, $offset );
            $after = substr( $contents, $offset + strlen( $sections[0][0] ) );
            if ( '' === $block && $gap ) {
                if ( '' === $after ) { $before = preg_replace( '/\r?\n$/', '', $before, 1 ); }
                else {
                    $next = '~^# BEGIN (' . implode( '|', array_map( static function( $m ) { return preg_quote( $m, '~' ); }, $markers ) ) . ')\r?\n~';
                    if ( preg_match( $next, $after, $match ) && substr( $after, strlen( $match[0] ), strlen( $flag ) ) !== $flag ) {
                        $after = $match[0] . $flag . $eol . substr( $after, strlen( $match[0] ) );
                    }
                }
            }
            $updated = $before . $block . $after;
        } else { $updated = $contents . ( '' !== $block && $gap ? $eol : '' ) . $block; }
        if ( $updated === $contents ) { return 'unchanged'; }
        // Write and verify a same-directory temporary file before touching the live configuration.
        $temp = $path . '.ns-' . wp_generate_uuid4() . '.tmp';
        $created = @fopen( $temp, 'x' );
        if ( ! $created ) { $temp = null; return new WP_Error( 'ns_shield_file_write', 'Cannot prepare Apache configuration.' ); }
        fclose( $created );
        $mode = fileperms( $path ) & 0777;
        if ( ! $wp_filesystem->put_contents( $temp, $updated, $mode ) || $wp_filesystem->get_contents( $temp ) !== $updated ) {
            return new WP_Error( 'ns_shield_file_write', 'Apache configuration was not changed: temporary write failed.' );
        }
        if ( function_exists( 'posix_geteuid' ) && filegroup( $temp ) !== filegroup( $path ) && ! @chgrp( $temp, filegroup( $path ) ) ) { return new WP_Error( 'ns_shield_file_group', 'File group could not be preserved.' ); }
        if ( $wp_filesystem->get_contents( $path ) !== $contents ) { return new WP_Error( 'ns_shield_file_busy', 'Apache configuration changed. Please retry.' ); }
        // Native rename is atomic on the supported local filesystem; no delete/copy fallback.
        if ( ! @rename( $temp, $path ) ) { return new WP_Error( 'ns_shield_file_write', 'Apache configuration could not be replaced.' ); }
        $temp = null; clearstatcache( true, $path );
        return 'updated';
    } finally {
        if ( $temp && $wp_filesystem->exists( $temp ) ) { $wp_filesystem->delete( $temp ); }
        if ( $handle ) { flock( $handle, LOCK_UN ); fclose( $handle ); }
        flock( $lock, LOCK_UN ); fclose( $lock );
    }
}
// phpcs:enable WordPress.WP.AlternativeFunctions,PluginCheck.CodeAnalysis.WriteFile

function ns_shield_record_htaccess_result( $module, $result ) {
    update_option( 'ns_shield_htaccess_result_' . $module, is_wp_error( $result ) ? $result->get_error_code() : $result, false );
    return $result;
}

function ns_shield_remove_apache_sections() {
    if ( isset( $GLOBALS['ns_shield_cache_integrator'] ) ) { remove_action( 'shutdown', array( $GLOBALS['ns_shield_cache_integrator'], 'on_settings_updated' ) ); }
    foreach ( array( 'NETSENSAI SHIELD DIRECTORY INDEXING', 'NETSENSAI SHIELD XML-RPC', 'NS_SHIELD_SECURITY_HEADERS' ) as $marker ) {
        $result = ns_shield_sync_htaccess_section( $marker, array() );
        if ( is_wp_error( $result ) ) { ns_shield_record_htaccess_result( 'deactivation', $result ); return false; }
    }
    return true;
}
function ns_shield_restore_apache_sections() {
    if ( isset( $GLOBALS['ns_shield_cache_integrator'] ) ) { $GLOBALS['ns_shield_cache_integrator']->maybe_update_htaccess_headers(); }
    ns_shield_sync_xml_rpc_htaccess( get_option( 'ns_shield_xml_rpc', 0 ) );
    if ( function_exists( 'ns_shield_sync_directory_indexing_htaccess' ) ) { ns_shield_sync_directory_indexing_htaccess( get_option( 'ns_shield_directory_indexing', 0 ) ); }
    elseif ( function_exists( 'ns_shield_disable_directory_indexing' ) ) { ns_shield_disable_directory_indexing(); }
}
