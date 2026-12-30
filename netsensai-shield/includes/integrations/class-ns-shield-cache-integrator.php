<?php
/** Integrate cache invalidation without changing another plugin's configuration. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
if ( ! class_exists( 'NS_Shield_Cache_Integrator' ) ) {
    class NS_Shield_Cache_Integrator {
        private $pending = false;
        public function __construct() {
            add_action( 'updated_option', array( $this, 'option_changed' ), 10, 3 );
            add_action( 'added_option', array( $this, 'option_changed' ), 10, 2 );
            add_action( 'update_option_ns_shield_settings', array( $this, 'on_settings_updated' ) );
        }
        public function option_changed( $option, $old = null, $value = null ) {
            if ( in_array( $option, array( 'ns_shield_login_url', 'ns_shield_login_url_enabled', 'ns_shield_wp_api_json', 'ns_shield_xml_rpc', 'ns_shield_app_passwords', 'ns_shield_security_headers', 'ns_shield_hsts', 'ns_shield_directory_indexing', 'ns_shield_csp_light' ), true ) && ! $this->pending ) {
                $this->pending = true;
                add_action( 'shutdown', array( $this, 'on_settings_updated' ) );
            }
        }
        public function on_settings_updated() {
            $this->maybe_update_htaccess_headers();
            $this->maybe_clear_wpfc_cache();
            if ( function_exists( 'ns_shield_w3tc_full_flush' ) ) { ns_shield_w3tc_full_flush(); }
            $this->pending = false;
        }
        public function maybe_clear_wpfc_cache() {
            if ( isset( $GLOBALS['wp_fastest_cache'] ) && is_callable( array( $GLOBALS['wp_fastest_cache'], 'deleteCache' ) ) ) { $GLOBALS['wp_fastest_cache']->deleteCache(); }
        }
        /** Static headers only. Dynamic CSP/HSTS remain with their runtime handlers. */
        public function maybe_update_htaccess_headers() {
            require_once dirname( __FILE__, 2 ) . '/htaccess.php';
            $enabled = in_array( get_option( 'ns_shield_security_headers', false ), array( true, 1, '1' ), true );
            $lines = $enabled ? array( '<IfModule mod_headers.c>', 'Header always set X-Content-Type-Options "nosniff"', 'Header always set Referrer-Policy "strict-origin-when-cross-origin"', '</IfModule>' ) : array();
            return ns_shield_record_htaccess_result( 'security_headers', ns_shield_sync_htaccess_section( 'NS_SHIELD_SECURITY_HEADERS', $lines ) );
        }
    }
}
if ( ! isset( $GLOBALS['ns_shield_cache_integrator'] ) ) { $GLOBALS['ns_shield_cache_integrator'] = new NS_Shield_Cache_Integrator(); }
