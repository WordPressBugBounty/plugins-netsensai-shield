<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Return whether an option value represents a checked WordPress checkbox.
 *
 * @param mixed $value Option value.
 * @return bool
 */
function ns_shield_htaccess_option_is_enabled( $value ) {
    return true === $value || 1 === $value || '1' === $value;
}

/**
 * Store and return a .htaccess synchronization result for later admin feedback.
 *
 * @param string $option Result option name.
 * @param bool   $success Whether the operation succeeded.
 * @param string $code    Machine-readable result code.
 * @return array
 */
function ns_shield_htaccess_sync_result( $option, $success, $code ) {
    $result = array(
        'success' => (bool) $success,
        'code'    => sanitize_key( $code ),
        'time'    => time(),
    );

    update_option( $option, $result, false );

    return $result;
}

/**
 * Synchronize one WordPress-managed .htaccess marker section.
 *
 * insert_with_markers() locks the file while updating its own marker section,
 * leaving WordPress, administrator, and other-plugin rules untouched.
 *
 * @param string   $marker        Marker name without BEGIN or END.
 * @param string[] $lines         Lines to insert, or an empty array to clear them.
 * @param string   $result_option Option used to store the diagnostic result.
 * @return array
 */
function ns_shield_sync_htaccess_marker( $marker, $lines, $result_option ) {
    $htaccess_file = ABSPATH . '.htaccess';

    if ( ! file_exists( $htaccess_file ) ) {
        return ns_shield_htaccess_sync_result( $result_option, false, 'htaccess_missing' );
    }

    if ( ! wp_is_writable( $htaccess_file ) ) {
        return ns_shield_htaccess_sync_result( $result_option, false, 'htaccess_not_writable' );
    }

    if ( ! function_exists( 'insert_with_markers' ) ) {
        require_once ABSPATH . 'wp-admin/includes/misc.php';
    }

    if ( ! function_exists( 'insert_with_markers' ) ) {
        return ns_shield_htaccess_sync_result( $result_option, false, 'markers_unavailable' );
    }

    if ( ! insert_with_markers( $htaccess_file, $marker, $lines ) ) {
        return ns_shield_htaccess_sync_result( $result_option, false, 'htaccess_write_failed' );
    }

    return ns_shield_htaccess_sync_result( $result_option, true, 'updated' );
}

/**
 * Disable XML-RPC at runtime without touching .htaccess.
 *
 * @return void
 */
function ns_shield_disable_xml_rpc() {
    if ( ! ns_shield_htaccess_option_is_enabled( get_option( 'ns_shield_xml_rpc', false ) ) ) {
        return;
    }

    add_filter( 'xmlrpc_enabled', '__return_false' );

    if ( isset( $_SERVER['REQUEST_URI'] ) && false !== strpos( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), 'xmlrpc.php' ) ) {
        header( 'HTTP/1.1 403 Forbidden' );
        $user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
        if ( false !== stripos( $user_agent, 'curl' ) ) {
            exit( 'Protected by Netsensai Shield' );
        }

        exit( 'XML-RPC is disabled on this site.' );
    }
}
add_action( 'init', 'ns_shield_disable_xml_rpc' );

/**
 * Synchronize the XML-RPC marker section after an option save.
 *
 * @param mixed $value New option value.
 * @return array
 */
function ns_shield_sync_xml_rpc_htaccess( $value ) {
    $lines = ns_shield_htaccess_option_is_enabled( $value )
        ? array(
            '<Files xmlrpc.php>',
            '    order deny,allow',
            '    deny from all',
            '</Files>',
        )
        : array();

    return ns_shield_sync_htaccess_marker(
        'NETSENSAI SHIELD XML-RPC',
        $lines,
        'ns_shield_xml_rpc_htaccess_sync_result'
    );
}

/**
 * Synchronize after the option is first added.
 *
 * @param string $option Option name.
 * @param mixed  $value  New option value.
 * @return void
 */
function ns_shield_xml_rpc_option_added( $option, $value ) {
    ns_shield_sync_xml_rpc_htaccess( $value );
}
add_action( 'add_option_ns_shield_xml_rpc', 'ns_shield_xml_rpc_option_added', 10, 2 );

/**
 * Synchronize only after the option value actually changes.
 *
 * @param mixed  $old_value Previous option value.
 * @param mixed  $value     New option value.
 * @param string $option    Option name.
 * @return void
 */
function ns_shield_xml_rpc_option_updated( $old_value, $value, $option ) {
    if ( ns_shield_htaccess_option_is_enabled( $old_value ) === ns_shield_htaccess_option_is_enabled( $value ) ) {
        return;
    }

    ns_shield_sync_xml_rpc_htaccess( $value );
}
add_action( 'update_option_ns_shield_xml_rpc', 'ns_shield_xml_rpc_option_updated', 10, 3 );
