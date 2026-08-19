<?php
// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Synchronize the directory-indexing marker section after an option save.
 *
 * @param mixed $value New option value.
 * @return array
 */
function ns_shield_sync_directory_indexing_htaccess( $value ) {
    $lines = ns_shield_htaccess_option_is_enabled( $value )
        ? array( 'Options -Indexes' )
        : array();

    return ns_shield_sync_htaccess_marker(
        'NETSENSAI SHIELD DIRECTORY INDEXING',
        $lines,
        'ns_shield_directory_indexing_htaccess_sync_result'
    );
}

/**
 * Synchronize after the option is first added.
 *
 * @param string $option Option name.
 * @param mixed  $value  New option value.
 * @return void
 */
function ns_shield_directory_indexing_option_added( $option, $value ) {
    ns_shield_sync_directory_indexing_htaccess( $value );
}
add_action( 'add_option_ns_shield_directory_indexing', 'ns_shield_directory_indexing_option_added', 10, 2 );

/**
 * Synchronize only after the option value actually changes.
 *
 * @param mixed  $old_value Previous option value.
 * @param mixed  $value     New option value.
 * @param string $option    Option name.
 * @return void
 */
function ns_shield_directory_indexing_option_updated( $old_value, $value, $option ) {
    if ( ns_shield_htaccess_option_is_enabled( $old_value ) === ns_shield_htaccess_option_is_enabled( $value ) ) {
        return;
    }

    ns_shield_sync_directory_indexing_htaccess( $value );
}
add_action( 'update_option_ns_shield_directory_indexing', 'ns_shield_directory_indexing_option_updated', 10, 3 );
