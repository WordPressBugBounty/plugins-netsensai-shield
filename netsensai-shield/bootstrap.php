<?php
// Runtime is deliberately parsed only after edition arbitration.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
if ( ! defined( 'NETSENSAI_SHIELD_FREE_BOOTED' ) ) {
    exit;
}

define( 'NS_SHIELD_VERSION', '1.8.2' );

// Private/offline installations also need the bundled translation directory.
function ns_shield_load_local_translations() {
    load_plugin_textdomain( 'netsensai-shield', false, dirname( plugin_basename( NETSENSAI_SHIELD_FREE_FILE ) ) . '/languages' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Installations outside WordPress.org need the bundled translations too.
}
add_action( 'init', 'ns_shield_load_local_translations', 0 );

/**
 * Filter admin title so it's never null.
 *
 * @param string $title Admin page title.
 * @return string Modified title.
 */
function ns_shield_fix_admin_title( $title ) {
    return (string) $title;
}
add_filter( 'admin_title', 'ns_shield_fix_admin_title', 0, 1 );

/**
 * Define tooltip function for login URL explanation.
 */
if ( ! function_exists( 'ns_shield_get_login_url_tooltip' ) ) {
    function ns_shield_get_login_url_tooltip() {
        return __(
            'Changing the login URL helps protect your site from brute-force attacks aimed at the default wp-login.php endpoint. If the default URL remains unchanged, attackers could easily target it to attempt password cracking or credential stuffing attacks.',
            'netsensai-shield'
        );
    }
}

/**
 * Include plugin function files.
 */
require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/plans.php';
require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/privacy.php';
require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/admin-panel.php';
require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/2fa/loader.php';
require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/ui-locale.php';
require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/notify.php';
require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/login-limit.php';
require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/start.php';
require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/plugin-check.php';
require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/settings-validation.php';
require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/login_url_functions.php';
require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/disable_wp_api_json.php';
require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/disable_username_enumeration.php';
require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/disable_xml_rpc.php';
require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/disable_app_passwords.php';
require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/disable_file_editor.php';
require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/apply_security_headers.php';
require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/disable_directory_indexing.php';
require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/disable_default_admin.php';
require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/apply_hsts_header.php';
//require_once plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/integrations/class-ns-shield-cache-integrator.php';
// Wczytaj integracje
function ns_shield_load_integrations() {
    $ns_shield_integration_dir = plugin_dir_path( NETSENSAI_SHIELD_FREE_FILE ) . 'includes/integrations/';

    if ( is_dir( $ns_shield_integration_dir ) ) {
        foreach ( glob( $ns_shield_integration_dir . '*.php' ) as $ns_shield_integration_file ) {
            require_once $ns_shield_integration_file;
        }
    }
}
ns_shield_load_integrations();

// Inicjalizacja integratora cache
function ns_shield_init_cache_integrator() {
    if ( ! isset( $GLOBALS['ns_shield_cache_integrator'] ) ) { $GLOBALS['ns_shield_cache_integrator'] = new NS_Shield_Cache_Integrator(); }
}
add_action( 'plugins_loaded', 'ns_shield_init_cache_integrator' );

/**
 * One query for the options that every request reads, instead of one query for each: an option that is not stored yet, or was saved
 * without autoload, costs a database query of its own on every request. The ones that do not exist are remembered as missing.
 * WordPress 6.4 and later; older versions keep reading them one by one.
 */
function ns_shield_prime_option_caches() {
    if ( ! function_exists( 'wp_prime_option_caches' ) || wp_installing() ) { return; }
    $names = array(
        'ns_shield_xml_rpc', 'ns_shield_file_editor', 'ns_shield_app_passwords', 'ns_shield_security_headers', 'ns_shield_username_protection', 'ns_shield_login_url_enabled',
        'ns_shield_legacy_hsts_active', 'ns_shield_legacy_hsts_migration_completed', 'ns_shield_rewrite_flush_required',
    );
    if ( ! is_multisite() ) { $names[] = 'ns_shield_2fa_db'; } // On a network this one is a network option.
    wp_prime_option_caches( $names );
}
add_action( 'plugins_loaded', 'ns_shield_prime_option_caches', 0 );

/**
 * Add settings link on the plugins page.
 *
 * @param array $links Array of action links.
 * @return array Modified links.
 */
function ns_shield_settings_link( $links ) {
    $settings_link = '<a href="options-general.php?page=secure-options">' . esc_html__( 'Settings', 'netsensai-shield' ) . '</a>';
    array_unshift( $links, $settings_link );
    return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( NETSENSAI_SHIELD_FREE_FILE ), 'ns_shield_settings_link' );

/* =====================
   SETTINGS PAGE
   ===================== */

/**
 * Display the settings page.
 */
function ns_shield_secure_options_page() {
    if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Permission denied.', 'netsensai-shield' ) ); }
    ns_shield_render_panel();
}

/**
 * Add settings menu in the admin.
 */
function ns_shield_secure_options_menu() {
    add_options_page(
        esc_html__( 'Security Options', 'netsensai-shield' ),
        esc_html__( 'Security Options', 'netsensai-shield' ),
        'manage_options',
        'secure-options',
        'ns_shield_secure_options_page'
    );
}
add_action( 'admin_menu', 'ns_shield_secure_options_menu' );

/**
 * Register settings and fields.
 */
function ns_shield_secure_options_settings() {
    register_setting( 'ns_shield_options_group', 'ns_shield_login_url', 'sanitize_text_field' );
    register_setting( 'ns_shield_options_group', 'ns_shield_login_url_enabled', 'sanitize_text_field' );
    register_setting( 'ns_shield_options_group', 'ns_shield_wp_api_json', 'sanitize_text_field' );
    register_setting(
        'ns_shield_options_group',
        'ns_shield_username_protection',
        array(
            'type'              => 'boolean',
            'sanitize_callback' => 'ns_shield_sanitize_username_protection',
            'default'           => false,
        )
    );
    register_setting( 'ns_shield_options_group', 'ns_shield_xml_rpc', 'sanitize_text_field' );
    register_setting( 'ns_shield_options_group', 'ns_shield_file_editor', 'sanitize_text_field' );
    register_setting( 'ns_shield_options_group', 'ns_shield_app_passwords', 'absint' );
    register_setting( 'ns_shield_options_group', 'ns_shield_security_headers', 'sanitize_text_field' );
    register_setting( 'ns_shield_options_group', 'ns_shield_directory_indexing', 'sanitize_text_field' );
    register_setting( 'ns_shield_options_group', 'ns_shield_default_admin', 'absint' );
    register_setting( 'ns_shield_options_group', 'ns_shield_new_admin_login', 'sanitize_text_field' );
    // Register new settings for CSP headers.
    register_setting( 'ns_shield_options_group', 'ns_shield_csp_header_light', 'intval' );
    register_setting( 'ns_shield_options_group', 'ns_shield_csp_header_hard', 'absint' );

    // Level 1: Basic Security (login URL options etc.)
    add_settings_section( 'ns_shield_level_1', esc_html__( 'Level 1: Basic Security', 'netsensai-shield' ), null, 'secure-options' );
    add_settings_field( 'ns_shield_login_url', esc_html__( 'Change Login URL', 'netsensai-shield' ), 'ns_shield_change_login_url', 'secure-options', 'ns_shield_level_1' );
    add_settings_field( 'ns_shield_default_admin', esc_html__( 'Disable Default Admin', 'netsensai-shield' ), 'ns_shield_disable_default_admin', 'secure-options', 'ns_shield_level_1' );
    add_settings_field( 'ns_shield_xml_rpc', esc_html__( 'Disable XML-RPC', 'netsensai-shield' ), 'ns_shield_field_xml_rpc', 'secure-options', 'ns_shield_level_1' );

    // Level 2: Intermediate Security
    add_settings_section( 'ns_shield_level_2', esc_html__( 'Level 2: Intermediate Security', 'netsensai-shield' ), null, 'secure-options' );
    add_settings_field( 'ns_shield_wp_api_json', esc_html__( 'Disable WP API JSON', 'netsensai-shield' ), 'ns_shield_field_wp_api_json', 'secure-options', 'ns_shield_level_2' );
    add_settings_field( 'ns_shield_file_editor', esc_html__( 'Disable File Editor', 'netsensai-shield' ), 'ns_shield_field_file_editor', 'secure-options', 'ns_shield_level_2' );
    add_settings_field( 'ns_shield_app_passwords', esc_html__( 'Disable WordPress Application Passwords', 'netsensai-shield' ), 'ns_shield_field_app_passwords', 'secure-options', 'ns_shield_level_2' );

    // Level 3: Advanced Security
    add_settings_section( 'ns_shield_level_3', esc_html__( 'Level 3: Advanced Security', 'netsensai-shield' ), null, 'secure-options' );
    add_settings_field( 'ns_shield_directory_indexing', esc_html__( 'Disable Directory Indexing', 'netsensai-shield' ), 'ns_shield_field_directory_indexing', 'secure-options', 'ns_shield_level_3' );
    add_settings_field( 'ns_shield_username_protection', esc_html__( 'Protect Usernames', 'netsensai-shield' ), 'ns_shield_field_username_protection', 'secure-options', 'ns_shield_level_3' );
    add_settings_field( 'ns_shield_security_headers', esc_html__( 'Apply Security Headers', 'netsensai-shield' ), 'ns_shield_field_security_headers', 'secure-options', 'ns_shield_level_3' );
}
add_action( 'admin_init', 'ns_shield_secure_options_settings' );

/* =====================
   FIELD CALLBACKS
   ===================== */

function ns_shield_field_xml_rpc() {
    $checked = get_option( 'ns_shield_xml_rpc', 0 ) ? 'checked' : '';
    echo '<label class="switch">';
    echo '<input type="checkbox" name="ns_shield_xml_rpc" value="1" ' . esc_attr( $checked ) . '>';
    echo '<span class="slider round"></span>';
    echo '<div class="tooltip">' .
         esc_html__(
            'Disabling XML-RPC blocks unauthorized remote access attempts, which can enhance security. If XML-RPC remains enabled, hackers might attempt to perform DDoS attacks by sending multiple requests or brute-force password attacks to gain control over your site.',
            'netsensai-shield'
         ) .
         '</div>';
    echo '</label>';
}

function ns_shield_field_wp_api_json() {
    $checked = get_option( 'ns_shield_wp_api_json', 0 ) ? 'checked' : '';
    echo '<label class="switch">';
    echo '<input type="checkbox" name="ns_shield_wp_api_json" value="1" ' . esc_attr( $checked ) . '>';
    echo '<span class="slider round"></span>';
    echo '<div class="tooltip">' .
         esc_html__(
            'Disabling WP API JSON can protect your site from unauthorized access to sensitive data through the API. If left enabled, hackers may exploit WP API JSON to gather information about your site’s structure or perform enumeration attacks on users, which can lead to brute-force attacks.',
            'netsensai-shield'
         ) .
         '</div>';
    echo '</label>';
}

function ns_shield_field_file_editor() {
    $checked = get_option( 'ns_shield_file_editor', 0 ) ? 'checked' : '';
    echo '<label class="switch">';
    echo '<input type="checkbox" name="ns_shield_file_editor" value="1" ' . esc_attr( $checked ) . '>';
    echo '<span class="slider round"></span>';
    echo '<div class="tooltip">' .
         esc_html__(
            'Disabling the file editor in the WP dashboard prevents unauthorized or accidental code changes. If left enabled, attackers who gain access to your admin panel could inject malicious code into your theme or plugin files, leading to a defacement of the site or the deployment of malware.',
            'netsensai-shield'
         ) .
         '</div>';
    echo '</label>';
}

function ns_shield_field_app_passwords() {
    $checked = get_option( 'ns_shield_app_passwords', 0 ) ? 'checked' : '';
    echo '<label class="switch">';
    echo '<input type="checkbox" name="ns_shield_app_passwords" value="1" ' . esc_attr( $checked ) . '>';
    echo '<span class="slider round"></span>';
    echo '<div class="tooltip">' .
         esc_html__(
            'Disabling application passwords secures against creating unauthorized accesses to your site’s API. If left enabled, hackers may exploit application passwords to gain persistent access to your site, enabling them to execute unauthorized API requests or even escalate their privileges.',
            'netsensai-shield'
         ) .
         '</div>';
    echo '</label>';
}

function ns_shield_field_security_headers() {
    $checked = get_option( 'ns_shield_security_headers', 0 ) ? 'checked' : '';
    echo '<label class="switch">';
    echo '<input type="checkbox" name="ns_shield_security_headers" id="ns-shield-preload-checkbox" value="1" ' . esc_attr( $checked ) . '>';
    echo '<span class="slider round"></span>';
    echo '<div class="tooltip">' .
         esc_html__(
            'Security headers stop other sites from showing your pages in a frame (clickjacking), stop browsers from guessing file types and limit the data sent to other sites. On HTTPS pages, this also enables basic HSTS for the current domain only. They do not block cross-site scripting (XSS) on their own.',
            'netsensai-shield'
         ) .
         '</div>';
    echo '</label>';
}

/**
 * FIELD CALLBACK: Directory Indexing.
 */
function ns_shield_field_directory_indexing() {
    $checked = get_option( 'ns_shield_directory_indexing', 0 ) ? 'checked' : '';
    echo '<label class="switch">';
    echo '<input type="checkbox" name="ns_shield_directory_indexing" value="1" ' . esc_attr( $checked ) . '>';
    echo '<span class="slider round"></span>';
    echo '<div class="tooltip">' .
         esc_html__(
            'Directory indexing allows attackers to list and access files in directories that lack an index file, exposing sensitive files and configurations. If directory indexing is not disabled, attackers can execute Directory Traversal attacks, gaining access to configuration files, logs, or even databases.',
            'netsensai-shield'
         ) .
         '</div>';
    echo '</label>';
}

/**
 * FIELD CALLBACK: Username protection.
 *
 * @return void
 */
function ns_shield_field_username_protection() {
    $checked = ns_shield_username_protection_is_enabled() ? 'checked' : '';

    echo '<label class="switch">';
    echo '<input type="checkbox" name="ns_shield_username_protection" value="1" ' . esc_attr( $checked ) . '>';
    echo '<span class="slider round"></span>';
    echo '<div class="tooltip">' . esc_html__( 'Makes it harder for unauthenticated visitors to discover account usernames and IDs through author archives and the REST API. It does not hide author names intentionally published on the website.', 'netsensai-shield' ) . '</div>';
    echo '</label>';
}

/**
 * Flush rewrite rules on plugin activation.
 */
function ns_shield_activation_flush() {
    ns_shield_restore_apache_sections();
    ns_shield_migrate_legacy_hsts();

    if ( function_exists( 'ns_shield_add_rewrite_rule' ) ) {
        ns_shield_add_rewrite_rule();
    }
    flush_rewrite_rules();
}
register_activation_hook( NETSENSAI_SHIELD_FREE_FILE, 'ns_shield_activation_flush' );

/**
 * Flush rewrite rules on plugin deactivation.
 */
function ns_shield_deactivation_flush() {
    wp_clear_scheduled_hook( 'ns_shield_data_cleanup' );
    wp_clear_scheduled_hook( 'ns_shield_plugins_daily' );
    ns_shield_remove_apache_sections();
    global $wp_rewrite;
    foreach ( (array) $wp_rewrite->extra_rules_top as $rule => $target ) { if ( 'index.php?ns_shield_custom_login=1' === $target ) { unset( $wp_rewrite->extra_rules_top[ $rule ] ); } }
    flush_rewrite_rules( false );
}
register_deactivation_hook( NETSENSAI_SHIELD_FREE_FILE, 'ns_shield_deactivation_flush' );
