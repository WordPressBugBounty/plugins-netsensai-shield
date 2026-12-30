<?php
/** Small native settings view. Generated into each edition with its text domain. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function ns_shield_panel_pro() { return defined( 'NETSENSAI_SHIELD_PRO_BOOTED' ); }
/** PRO installed without a working licence: the settings form is gone and the tabs say why. Free is never locked. */
function ns_shield_panel_locked() { return ns_shield_panel_pro() && ! ns_shield_pro_active(); }
function ns_shield_panel_file() { return ns_shield_panel_pro() ? NETSENSAI_SHIELD_PRO_FILE : NETSENSAI_SHIELD_FREE_FILE; }

/** Version of an asset: changes with the file, so a browser never keeps an old stylesheet or script after an update. */
function ns_shield_panel_asset_version( $name ) {
    $path = plugin_dir_path( ns_shield_panel_file() ) . 'assets/' . $name;
    return is_readable( $path ) ? NS_SHIELD_VERSION . '.' . filemtime( $path ) : NS_SHIELD_VERSION;
}

function ns_shield_panel_assets( $hook ) {
    if ( 'settings_page_secure-options' !== $hook || ! current_user_can( 'manage_options' ) ) { return; }
    $url = plugin_dir_url( ns_shield_panel_file() );
    wp_enqueue_style( 'nss-panel', $url . 'assets/panel.css', array(), ns_shield_panel_asset_version( 'panel.css' ) );
    wp_enqueue_script( 'nss-panel', $url . 'assets/panel.js', array(), ns_shield_panel_asset_version( 'panel.js' ), true );
    wp_localize_script( 'nss-panel', 'nssPanel', array(
        'ajax' => admin_url( 'admin-ajax.php' ),
        'dirty' => __( 'You have unsaved changes.', 'netsensai-shield' ),
        'unchanged' => __( 'No unsaved changes.', 'netsensai-shield' ),
        'saving' => __( 'Saving…', 'netsensai-shield' ),
        'error' => __( 'The operation could not be confirmed. Refresh the page and try again.', 'netsensai-shield' ),
        'on' => __( 'On', 'netsensai-shield' ), 'off' => __( 'Off', 'netsensai-shield' ),
        /* translators: %d: number of unread notifications */
        'notifications' => __( 'Notifications, unread: %d', 'netsensai-shield' ),
        /* translators: %d: number of unread notifications */
        'unread' => __( 'Unread: %d', 'netsensai-shield' ),
        'more' => __( 'Show more', 'netsensai-shield' ), 'less' => __( 'Show less', 'netsensai-shield' ),
    ) );
}
add_action( 'admin_enqueue_scripts', 'ns_shield_panel_assets' );

function ns_shield_panel_switch( $key, $title, $description ) {
    $enabled = 'ns_shield_csp_header_light' === $key && function_exists( 'ns_shield_csp_is_enabled' ) ? ns_shield_csp_is_enabled() : (bool) get_option( $key, 0 );
    ?>
    <div class="nss-option">
        <input type="hidden" name="<?php echo esc_attr( $key ); ?>" value="0">
        <label class="nss-toggle" for="<?php echo esc_attr( $key ); ?>">
            <span><?php echo esc_html( $title ); ?></span>
            <span class="nss-toggle-control"><input class="nss-switch" type="checkbox" role="switch" id="<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>" value="1" aria-describedby="<?php echo esc_attr( $key . '-help' ); ?>" <?php checked( $enabled ); ?>><span class="nss-slider" aria-hidden="true"></span><span data-nss-state><?php echo esc_html( $enabled ? __( 'On', 'netsensai-shield' ) : __( 'Off', 'netsensai-shield' ) ); ?></span><span class="nss-tooltip" aria-hidden="true"><?php echo esc_html( $description ); ?></span></span>
        </label>
        <?php ns_shield_start_scene_button( $key ); ?>
        <details class="nss-option-help"><summary><?php esc_html_e( 'Learn more', 'netsensai-shield' ); ?></summary><p id="<?php echo esc_attr( $key . '-help' ); ?>" class="nss-muted"><?php echo esc_html( $description ); ?></p></details>
        <?php if ( 'ns_shield_login_url_enabled' === $key ) : ?>
            <div class="nss-dependent">
            <label for="ns_shield_login_url"><?php esc_html_e( 'Login address suffix', 'netsensai-shield' ); ?></label>
            <input type="text" class="regular-text" id="ns_shield_login_url" name="ns_shield_login_url" maxlength="64" value="<?php echo esc_attr( ns_shield_get_custom_slug() ); ?>" autocomplete="off" spellcheck="false">
            </div>
        <?php elseif ( 'ns_shield_default_admin' === $key ) : ?>
            <div class="nss-dependent">
            <label for="ns_shield_new_admin_login"><?php echo esc_html( /* translators: %s: current username */ sprintf( __( 'New username for the account %s', 'netsensai-shield' ), ns_shield_admin_target()->user_login ) ); ?></label>
            <input type="text" class="regular-text" id="ns_shield_new_admin_login" name="ns_shield_new_admin_login" maxlength="60" value="<?php echo esc_attr( get_option( 'ns_shield_new_admin_login', '' ) ); ?>" autocomplete="off" spellcheck="false">
            </div>
        <?php endif; ?>
        <?php if ( has_action( 'ns_shield_panel_dependent_' . $key ) ) : ?>
            <div class="nss-dependent"><?php do_action( 'ns_shield_panel_dependent_' . $key ); ?></div>
        <?php endif; ?>
    </div>
    <?php
}

/** Built-in Shield 2FA (includes/2fa). The block links to the account and settings pages; it holds no form of its own. */
function ns_shield_panel_two_factor() {
    if ( function_exists( 'ns_shield_2fa_panel_block' ) ) { ns_shield_2fa_panel_block(); }
}

/** Preserve registered non-visible settings instead of clearing them through options.php. */
function ns_shield_panel_preserve_fields( $visible ) {
    foreach ( get_registered_settings() as $key => $setting ) {
        if ( 'ns_shield_options_group' !== ( $setting['group'] ?? '' ) || in_array( $key, $visible, true ) || 0 === strpos( $key, 'ns_shield_reg_' ) ) { continue; } // ns_shield_reg_*: the advanced settings of the registration switch render all of their own fields (the secret key must never be written into the page).
        $value = get_option( $key, 0 );
        if ( is_scalar( $value ) ) { printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $key ), esc_attr( (string) $value ) ); }
    }
}

/** Turning the switch off needs a proof in the same save (ns_shield_2fa_guard_app_passwords). The script shows the fields only then; every other save asks for nothing. */
function ns_shield_panel_app_passwords_confirm() {
    if ( ! get_option( 'ns_shield_app_passwords', 0 ) ) { return; }
    ?>
    <div class="nss-confirm-box" data-nss-confirm="ns_shield_app_passwords">
        <p class="nss-muted"><?php esc_html_e( 'Application passwords sign in without a 2FA code. To allow them again, confirm with your password. Other settings do not need this.', 'netsensai-shield' ); ?></p>
        <?php ns_shield_2fa_confirm_fields( false ); ?>
    </div>
    <?php
}

/** Shown instead of a feature that needs an active licence: says why and leads to the activation. */
function ns_shield_panel_lock_card( $text, $list = array() ) {
    ?>
    <div class="nss-locked">
        <span class="nss-locked-icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" focusable="false"><path fill="currentColor" d="M12 2a5 5 0 0 0-5 5v3H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8a2 2 0 0 0-2-2h-1V7a5 5 0 0 0-5-5zm-3 8V7a3 3 0 1 1 6 0v3z"/></svg></span>
        <div class="nss-locked-body"><p><strong><?php esc_html_e( 'PRO is not active.', 'netsensai-shield' ); ?></strong> <?php echo esc_html( $text ); ?></p>
        <?php if ( $list ) : ?><ul class="nss-chips"><?php foreach ( $list as $item ) { echo '<li>' . esc_html( $item ) . '</li>'; } ?></ul><?php endif; ?></div>
        <a class="button button-primary" href="#nss-service"><?php esc_html_e( 'Activate license', 'netsensai-shield' ); ?></a>
    </div>
    <?php
}

/** Protection tab before activation: what still runs, read-only. Without a licence the settings group is not registered, so a form could only fail. */
function ns_shield_panel_locked_protection() {
    $labels = ns_shield_panel_setting_labels(); $names = array();
    foreach ( ns_shield_inherited_protection() as $option ) { $names[] = $labels[ $option ] ?? 'HSTS'; }
    if ( $names ) { ns_shield_panel_lock_card( __( 'The existing protection keeps working. Changes will be possible after activation.', 'netsensai-shield' ), $names ); }
    else { ns_shield_panel_lock_card( __( 'Nothing is switched on yet. Protection settings open after activation.', 'netsensai-shield' ) ); }
    if ( ns_shield_2fa_site_in_use() ) { echo '<section class="nss-card nss-locked-2fa">'; ns_shield_panel_two_factor(); echo '</section>'; }
}

/** The panel's switches: group title and rows of option, title, description. */
function ns_shield_panel_groups() {
    $pro = ns_shield_panel_pro();
    $groups = array(
        array( __( '1. Sign-in and accounts', 'netsensai-shield' ), array(
            array( 'ns_shield_login_url_enabled', __( 'Change login address', 'netsensai-shield' ), __( 'Hides the default login paths. This does not limit password attempts. Keep your recovery address.', 'netsensai-shield' ) ),
            array( 'ns_shield_default_admin', __( 'Change the administrator username', 'netsensai-shield' ), __( 'Changes the username of the account named admin or, if there is none, of your own account. The password stays the same. Turning this off restores the previous name. In a network, only the super administrator can change it.', 'netsensai-shield' ) ),
            array( 'ns_shield_xml_rpc', __( 'Block XML-RPC', 'netsensai-shield' ), __( 'Disables this remote interface. Check any publishing tools that depend on it.', 'netsensai-shield' ) ),
            array( 'ns_shield_login_limit', __( 'Limit failed sign-ins', 'netsensai-shield' ), __( 'Blocks an address for 15 minutes after 20 failed sign-ins, and one username from one address after 5. Covers the login page, XML-RPC and Application Passwords. Nothing is blocked for good, and an attacker cannot lock out a username for others.', 'netsensai-shield' ) ),
        ) ),
        array( __( '2. WordPress access', 'netsensai-shield' ), array(
            array( 'ns_shield_wp_api_json', __( 'Filter anonymous REST access', 'netsensai-shield' ), __( 'Keeps WordPress permissions for signed-in users. Check your forms, store and public integrations after changing this setting.', 'netsensai-shield' ) ),
            array( 'ns_shield_file_editor', __( 'Disable the file editor', 'netsensai-shield' ), __( 'Disables theme and plugin editing in the WordPress dashboard.', 'netsensai-shield' ) ),
            array( 'ns_shield_app_passwords', __( 'Disable Application Passwords', 'netsensai-shield' ), __( 'Prevents authentication with WordPress Application Passwords. Integrations using them will need another supported method.', 'netsensai-shield' ) ),
        ) ),
        array( __( '3. Server and browser', 'netsensai-shield' ), array(
            array( 'ns_shield_directory_indexing', __( 'Disable directory listing', 'netsensai-shield' ), __( 'Writes an Apache rule where supported. The server must allow .htaccess overrides; verify the response separately.', 'netsensai-shield' ) ),
            array( 'ns_shield_security_headers', __( 'Security headers', 'netsensai-shield' ), __( 'Adds browser security headers. Test embedded content and scripts after saving. Server and cache settings can affect the final response.', 'netsensai-shield' ) ),
        ) ),
    );
    if ( $pro ) {
        if ( function_exists( 'ns_shield_reg_defaults' ) ) {
            $groups[0][1][] = array( 'ns_shield_reg_enabled', __( 'Protect registration from bots', 'netsensai-shield' ), __( 'Checks new account sign-ups on the WordPress form and in WooCommerce with attempt limits and a hidden trap field. Turning it on uses the recommended settings; you can adjust them under Advanced settings. Orders without an account are never checked.', 'netsensai-shield' ) );
        }
        if ( function_exists( 'ns_shield_sources_record' ) ) {
            $groups[1][1][] = array( 'ns_shield_attack_sources', __( 'Record attacking addresses', 'netsensai-shield' ), __( 'Keeps the full IP address of failed sign-ins and refused requests for 30 days and lists them on the Diagnostics tab. An IP address is personal data: describe this in your privacy policy before you turn it on.', 'netsensai-shield' ) );
        }
        $groups[2][1][] = array( 'ns_shield_hsts', __( 'Additional HSTS for all subdomains', 'netsensai-shield' ), __( 'Enable only with HTTPS working on the domain and every subdomain. Existing Free HSTS is retained separately; its basic policy follows Security headers.', 'netsensai-shield' ) );
        if ( null !== get_option( 'ns_shield_legacy_hsts_active', null ) ) {
            $groups[2][1][] = array( 'ns_shield_legacy_hsts_active', __( 'Retain legacy Free HSTS', 'netsensai-shield' ), __( 'Preserves the previous Free policy with includeSubDomains and preload. Turn it off only after reviewing the inherited HTTPS configuration; browsers can remember an earlier policy.', 'netsensai-shield' ) );
        }
        $groups[2][1][] = array( 'ns_shield_preload_domain', __( 'HSTS preload directive', 'netsensai-shield' ), __( 'Requires valid HTTPS for the domain and all subdomains. This only configures the header; it does not submit or confirm inclusion in a browser preload list.', 'netsensai-shield' ) );
        $groups[2][1][] = array( 'ns_shield_csp_header_light', __( 'Content Security Policy (CSP)', 'netsensai-shield' ), __( 'Controls the additional browser content policy. Test embedded content after saving. An explicit server policy can still apply.', 'netsensai-shield' ) );
    }
    $groups[2][1][] = array( 'ns_shield_username_protection', __( 'Protect author usernames', 'netsensai-shield' ), __( 'Blocks public author archive enumeration. Author links may become unavailable while enabled.', 'netsensai-shield' ) );
    return $groups;
}

/** Option => name in the current language, for messages about changed settings. */
function ns_shield_panel_setting_labels() {
    $labels = array( 'ns_shield_login_url' => __( 'Login address', 'netsensai-shield' ), 'ns_shield_new_admin_login' => __( 'New administrator username', 'netsensai-shield' ) );
    foreach ( ns_shield_panel_groups() as $group ) { foreach ( $group[1] as $item ) { $labels[ $item[0] ] = $item[1]; } }
    return apply_filters( 'ns_shield_panel_setting_labels', $labels );
}

function ns_shield_render_panel() {
    if ( ! current_user_can( 'manage_options' ) ) { return; }
    $pro = ns_shield_panel_pro();
    $groups = ns_shield_panel_groups();
    $visible = array( 'ns_shield_login_url', 'ns_shield_new_admin_login' ); $enabled = 0;
    foreach ( $groups as $group ) { foreach ( $group[1] as $item ) { $visible[] = $item[0]; $enabled += (bool) get_option( $item[0], 0 ) ? 1 : 0; } }
    ?>
    <?php $aside = function_exists( 'ns_shield_promo_enabled' ) && ns_shield_promo_enabled(); ?>
    <div id="netsensai-shield-plugin" class="wrap nss-panel" data-theme="light">
        <hr class="wp-header-end">
        <div class="nss-layout"><div class="nss-main">
        <header class="nss-header">
            <div class="nss-header-row">
                <img src="<?php echo esc_url( plugin_dir_url( ns_shield_panel_file() ) . 'assets/ns_logo.png' ); ?>" width="40" height="40" alt="">
                <div class="nss-title"><h1>NETSENSAI Shield <span class="nss-edition"><?php echo $pro ? 'PRO' : 'Free'; ?></span><?php if ( ns_shield_panel_locked() ) : ?> <span class="nss-edition nss-edition-off"><?php esc_html_e( 'Not active', 'netsensai-shield' ); ?></span><?php endif; ?></h1><p><?php esc_html_e( 'Local WordPress protection, under your control.', 'netsensai-shield' ); ?></p></div>
                <div class="nss-header-tools">
                    <span class="nss-badge"><?php /* translators: %d: number of enabled protection settings. */ echo esc_html( sprintf( __( '%d settings enabled', 'netsensai-shield' ), $enabled ) ); ?></span>
                    <?php ns_shield_ui_locale_control(); ?>
                    <button type="button" id="nss-theme" class="nss-theme-toggle" aria-pressed="false" aria-label="<?php esc_attr_e( 'Dark', 'netsensai-shield' ); ?>" title="<?php esc_attr_e( 'Appearance', 'netsensai-shield' ); ?>">
                        <svg class="nss-moon" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path fill="currentColor" d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>
                        <svg class="nss-sun" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><circle fill="currentColor" cx="12" cy="12" r="4.5"/><path stroke="currentColor" stroke-width="2" stroke-linecap="round" d="M12 2.5v2.5M12 19v2.5M2.5 12H5M19 12h2.5M5.3 5.3 7 7M17 17l1.7 1.7M5.3 18.7 7 17M17 7l1.7-1.7"/></svg>
                    </button>
                    <button type="button" id="nss-full" class="nss-theme-toggle" hidden aria-pressed="false" aria-label="<?php esc_attr_e( 'Full screen', 'netsensai-shield' ); ?>" title="<?php esc_attr_e( 'Full screen', 'netsensai-shield' ); ?>" data-exit="<?php esc_attr_e( 'Exit full screen', 'netsensai-shield' ); ?>">
                        <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path class="nss-full-in" d="M4 9V4h5M15 4h5v5M20 15v5h-5M9 20H4v-5"/><path class="nss-full-out" d="M9 4v5H4M20 9h-5V4M15 20v-5h5M4 15h5v5"/></svg>
                    </button>
                    <?php ns_shield_notify_render(); ?>
                </div>
            </div>
        </header>
        <nav class="nss-nav" aria-label="<?php esc_attr_e( 'Shield sections', 'netsensai-shield' ); ?>"><div class="nss-tabs" role="tablist"><?php $start = ns_shield_start_first(); ?><a id="nss-tab-start" class="nss-tab<?php echo $start ? ' nss-tab-active' : ''; ?>" role="tab" href="#nss-start" aria-controls="nss-start" aria-selected="<?php echo $start ? 'true' : 'false'; ?>" tabindex="<?php echo $start ? '0' : '-1'; ?>"><?php esc_html_e( 'First steps', 'netsensai-shield' ); ?></a><a id="nss-tab-protection" class="nss-tab<?php echo $start ? '' : ' nss-tab-active'; ?>" role="tab" href="#nss-protection" aria-controls="nss-protection" aria-selected="<?php echo $start ? 'false' : 'true'; ?>" tabindex="<?php echo $start ? '-1' : '0'; ?>"><?php esc_html_e( 'Protection', 'netsensai-shield' ); ?></a><?php if ( $pro ) : ?><a id="nss-tab-diagnostics" class="nss-tab" role="tab" href="#nss-diagnostics" aria-controls="nss-diagnostics" aria-selected="false" tabindex="-1"><?php esc_html_e( 'Diagnostics', 'netsensai-shield' ); ?></a><?php endif; ?><?php if ( ns_shield_plugins_allowed() ) : ?><a id="nss-tab-plugins" class="nss-tab" role="tab" href="#nss-plugins" aria-controls="nss-plugins" aria-selected="false" tabindex="-1"><?php esc_html_e( 'Plugins', 'netsensai-shield' ); ?></a><?php endif; ?><a id="nss-tab-service" class="nss-tab" role="tab" href="#nss-service" aria-controls="nss-service" aria-selected="false" tabindex="-1"><?php $pro ? esc_html_e( 'Plan and license', 'netsensai-shield' ) : esc_html_e( 'Free and PRO', 'netsensai-shield' ); ?></a><a id="nss-tab-help" class="nss-tab" role="tab" href="#nss-help" aria-controls="nss-help" aria-selected="false" tabindex="-1"><?php esc_html_e( 'Help and access', 'netsensai-shield' ); ?></a></div><p id="nss-tab-notice" class="nss-tab-notice" role="status" hidden></p></nav>
        <div class="nss-panels">
        <?php ns_shield_start_render(); ?>
        <section id="nss-protection" class="nss-tabpanel<?php echo $start ? '' : ' nss-tab-active'; ?>" role="tabpanel" aria-labelledby="nss-tab-protection">
            <h2 id="nss-protection-title"><?php esc_html_e( 'Protection settings', 'netsensai-shield' ); ?></h2>
            <?php if ( ns_shield_panel_locked() ) : ns_shield_panel_locked_protection(); else : ?>
            <p class="nss-muted"><?php esc_html_e( 'An enabled setting is configuration, not proof that every request is protected. Save changes, then verify the affected feature.', 'netsensai-shield' ); ?></p>
            <form id="nss-settings-form" method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
                <?php settings_fields( 'ns_shield_options_group' ); ns_shield_panel_preserve_fields( $visible ); ?>
                <div class="nss-groups">
                    <?php foreach ( $groups as $index => $group ) : ?>
                    <section class="nss-card"><h3><?php echo esc_html( $group[0] ); ?></h3><?php if ( 0 === $index ) { ns_shield_panel_two_factor(); } foreach ( $group[1] as $item ) { ns_shield_panel_switch( $item[0], $item[1], $item[2] ); if ( 'ns_shield_app_passwords' === $item[0] ) { ns_shield_panel_app_passwords_confirm(); } } ?></section>
                    <?php endforeach; ?>
                </div>
                <div class="nss-actions"><button type="submit" class="button button-primary"><?php esc_html_e( 'Save settings', 'netsensai-shield' ); ?></button><span id="nss-save-state" role="status" aria-live="polite"><?php esc_html_e( 'No unsaved changes.', 'netsensai-shield' ); ?></span></div>
            </form>
            <?php endif; ?>
        </section>
        <?php if ( $pro ) : ?>
        <section id="nss-diagnostics" class="nss-card nss-section nss-tabpanel" role="tabpanel" aria-labelledby="nss-tab-diagnostics"><h2 class="nss-panel-title"><?php esc_html_e( 'Diagnostics and local events', 'netsensai-shield' ); ?></h2>
            <p class="nss-muted"><?php esc_html_e( 'This page does not run an external security scan. Header effectiveness, Apache rules and preload membership are not verified here.', 'netsensai-shield' ); ?> <a href="<?php echo esc_url( admin_url( 'site-health.php' ) ); ?>"><?php esc_html_e( 'Open WordPress Site Health', 'netsensai-shield' ); ?></a></p>
            <?php if ( function_exists( 'ns_shield_panel_events' ) ) { ns_shield_panel_events(); } ?>
            <?php do_action( 'ns_shield_panel_diagnostics_cards' ); ?>
        </section>
        <?php endif; ?>
        <?php ns_shield_plugins_render(); ?>
        <?php if ( $pro ) : ?>
        <section id="nss-service" class="nss-section nss-tabpanel nss-lic-tab" role="tabpanel" aria-labelledby="nss-tab-service">
            <?php ns_shield_render_service_panel(); ?>
            <div class="nss-card nss-lic-more"><?php ns_shield_render_service_more(); ns_shield_panel_plan_comparison(); ?></div>
        </section>
        <?php else : ?>
        <section id="nss-service" class="nss-card nss-section nss-tabpanel" role="tabpanel" aria-labelledby="nss-tab-service"><h2 class="nss-panel-title"><?php esc_html_e( 'What does PRO add?', 'netsensai-shield' ); ?></h2>
            <?php ns_shield_promo_compare(); ?>
        </section>
        <?php endif; ?>
        <section id="nss-help" class="nss-card nss-section nss-tabpanel" role="tabpanel" aria-labelledby="nss-tab-help"><h2 class="nss-panel-title"><?php esc_html_e( 'Help and access', 'netsensai-shield' ); ?></h2>
            <?php ns_shield_access_section(); ?>
        </section>
        </div>
        <?php if ( ! $pro && ! $aside && function_exists( 'ns_shield_admin_promo_banner' ) ) { ns_shield_admin_promo_banner(); } ?>
        </div><?php if ( $aside ) : ?><aside class="nss-aside" aria-label="<?php esc_attr_e( 'Offers', 'netsensai-shield' ); ?>"><?php ns_shield_promo_sidebar(); ?></aside><?php endif; ?></div>
    </div>
    <?php
}

/** Link from the plans table: new tab, announced to assistive technology. */
function ns_shield_panel_plan_link( $placement, $label, $class = 'nss-plan-link' ) {
    $url = ns_shield_store_url( $placement );
    if ( '' === $url ) { return; }
    printf(
        '<a class="%4$s" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s<span aria-hidden="true" class="nss-ext"> ↗</span><span class="screen-reader-text"> %3$s</span></a>',
        esc_url( $url ), esc_html( $label ), esc_html__( '(opens in a new tab)', 'netsensai-shield' ), esc_attr( $class )
    );
}

/** The plan this site really runs: free, pro, cloud, or '' for PRO installed without a working licence. */
function ns_shield_panel_current_plan() {
    if ( ! ns_shield_panel_pro() ) { return 'free'; }
    if ( ns_shield_panel_locked() ) { return ''; }
    return 0 === strpos( (string) ns_shield_license_ui_state()['plan'], 'cloud' ) ? 'cloud' : 'pro';
}

/** Is PRO offered for sale here? Free, and PRO without a working licence. Not after a revocation or suspension: the licence card sends that customer to Netsensai, not to the store. */
function ns_shield_panel_offer_pro() {
    $current = ns_shield_panel_current_plan();
    if ( '' !== $current ) { return 'free' === $current; }
    $license = ns_shield_license_status();
    return ! ( $license['linked'] && in_array( $license['status'], array( 'revoked', 'suspended' ), true ) );
}

/** Local promotion art from assets/. Decorative: the text beside it carries the message. The real logo (the header's file, so already cached) sits on the art as its own image; an SVG loaded through <img> could not load it. promo.css places it in the art's coordinates. */
function ns_shield_panel_art( $name, $width = 600, $height = 300 ) {
    $dir = plugin_dir_url( ns_shield_panel_file() ) . 'assets/';
    printf(
        '<span class="nss-art nss-art-%5$s"><span class="nss-art-stage"><img class="nss-art-bg" src="%1$s" width="%2$d" height="%3$d" alt=""><img class="nss-art-logo" src="%4$s" width="250" height="250" alt=""></span></span>',
        esc_url( add_query_arg( 'ver', ns_shield_panel_asset_version( $name ), $dir . $name ) ), (int) $width, (int) $height, esc_url( $dir . 'ns_logo.png' ), esc_attr( sanitize_html_class( basename( $name, '.svg' ) ) )
    );
}

/** Small fixed line icons for the promotion cards. */
function ns_shield_panel_icon( $name ) {
    $icons = array(
        'check' => 'M5 12.5l4.5 4.5L19 7',
        'lock' => 'M8 11V8a4 4 0 0 1 8 0v3M6 11h12v9H6z',
        'soon' => 'M12 7v5l3 2M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18z',
        'monitor' => 'M3 13h4l2.5-6 4 11 2.5-5H21',
        'analysis' => 'M11 18a7 7 0 1 1 0-14 7 7 0 0 1 0 14zM20 20l-4-4',
        'alert' => 'M6 17v-6a6 6 0 0 1 12 0v6l1.5 2h-15zM10 21.5h4',
        'report' => 'M7 3h8l4 4v14H7zM15 3v4h4M10 12h6M10 16h6',
    );
    printf( '<svg class="nss-icon" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path d="%s" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>', esc_attr( $icons[ $name ] ) );
}

/** Planned Cloud services from plans.json: short name and one honest sentence. Nothing here runs yet. */
function ns_shield_panel_cloud_features() {
    return array(
        'monitor' => array( __( 'Monitoring', 'netsensai-shield' ), __( 'Security events from your sites go to one monitoring system.', 'netsensai-shield' ) ),
        'analysis' => array( __( 'Event analysis', 'netsensai-shield' ), __( 'Events are sorted so you can see what needs attention.', 'netsensai-shield' ) ),
        'alert' => array( __( 'Alerts', 'netsensai-shield' ), __( 'You learn about a threat without opening the panel.', 'netsensai-shield' ) ),
        'report' => array( __( 'Monthly reports', 'netsensai-shield' ), __( 'A regular summary of what happened on your sites.', 'netsensai-shield' ) ),
    );
}

/** The Cloud page, only when one is configured. The store is never a stand-in for it. */
function ns_shield_panel_cloud_url() {
    if ( ! defined( 'NS_SHIELD_CLOUD_URL' ) || ! is_string( NS_SHIELD_CLOUD_URL ) || 0 !== strpos( NS_SHIELD_CLOUD_URL, 'https://' ) ) { return ''; }
    return ns_shield_store_url( 'cloud' );
}

/** One label either way. With a Cloud page: a link to it. Without one: the planned services, right here in the panel. */
function ns_shield_panel_cloud_action() {
    if ( '' !== ns_shield_panel_cloud_url() ) {
        ns_shield_panel_plan_link( 'cloud', __( 'Explore Cloud', 'netsensai-shield' ), 'button nss-promo-cta' );
        return;
    }
    ?>
    <details class="nss-cloud-more"><summary class="button nss-promo-cta"><?php esc_html_e( 'Explore Cloud', 'netsensai-shield' ); ?></summary>
        <dl class="nss-cloud-list">
            <?php foreach ( ns_shield_panel_cloud_features() as $icon => $feature ) : ?>
            <div><dt><?php ns_shield_panel_icon( $icon ); echo esc_html( $feature[0] ); ?></dt><dd><?php echo esc_html( $feature[1] ); ?></dd></div>
            <?php endforeach; ?>
        </dl>
        <p class="nss-muted"><?php esc_html_e( 'Not active yet. Scope, prices and terms will be confirmed before launch.', 'netsensai-shield' ); ?></p>
    </details>
    <?php
}

/** Cloud as an infographic under the window, in both editions: this site, the link, the central service, the planned services. */
function ns_shield_panel_cloud_card() {
    ?>
    <section class="nss-card nss-offer nss-offer-cloud" aria-labelledby="nss-offer-cloud-title">
        <div class="nss-offer-art"><?php ns_shield_panel_art( 'promo-cloud.svg' ); ?>
            <span class="nss-planned"><?php esc_html_e( 'In preparation', 'netsensai-shield' ); ?></span>
            <i class="nss-art-pulse" aria-hidden="true"></i>
            <p class="nss-art-labels"><span><?php esc_html_e( 'Your site', 'netsensai-shield' ); ?></span><span><?php esc_html_e( 'Central service', 'netsensai-shield' ); ?></span></p>
        </div>
        <div class="nss-offer-body">
            <h3 id="nss-offer-cloud-title">Netsensai Shield Cloud</h3>
            <ul class="nss-tiles"><?php foreach ( ns_shield_panel_cloud_features() as $icon => $feature ) { echo '<li>'; ns_shield_panel_icon( $icon ); echo '<span>' . esc_html( $feature[0] ) . '</span></li>'; } ?></ul>
            <?php ns_shield_panel_cloud_action(); ?>
        </div>
    </section>
    <?php
}

function ns_shield_panel_plan_comparison() {
    $current = ns_shield_panel_current_plan();
    $catalog = ns_shield_plan_catalog();
    $catalog['plans'] = ns_shield_offered_plans();
    $features = array(
        'local_protection' => __( 'Local protection', 'netsensai-shield' ),
        'local_diagnostics' => __( 'Local diagnostics', 'netsensai-shield' ),
        'two_factor_account' => __( 'Two-factor sign-in (2FA): user table, invitations, trusted devices', 'netsensai-shield' ),
        'two_factor_policy' => __( '2FA required by role, with a grace period', 'netsensai-shield' ),
        'wazuh_monitoring' => __( 'Wazuh monitoring', 'netsensai-shield' ),
        'event_analysis' => __( 'Automatic event analysis', 'netsensai-shield' ),
        'alerts' => __( 'Threat notifications', 'netsensai-shield' ),
        'monthly_reports' => __( 'Monthly security reports', 'netsensai-shield' ),
        'specialist_review' => __( 'Selected alerts reviewed by a specialist', 'netsensai-shield' ),
        'periodic_review' => __( 'Periodic security review', 'netsensai-shield' ),
        'priority_support' => __( 'Priority support', 'netsensai-shield' ),
    );
    ?>
    <details class="nss-comparison"><summary><?php esc_html_e( 'Compare plans', 'netsensai-shield' ); ?></summary>
    <div class="nss-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Plan comparison', 'netsensai-shield' ); ?>"><table class="widefat"><caption><?php esc_html_e( 'Planned offer. Service availability and terms must be confirmed before purchase.', 'netsensai-shield' ); ?></caption><thead><tr><th scope="col"><?php esc_html_e( 'Feature', 'netsensai-shield' ); ?></th><?php foreach ( $catalog['plans'] as $plan ) { echo '<th scope="col">' . esc_html( $plan['name'] ) . '</th>'; } ?></tr></thead><tbody>
    <tr><th scope="row"><?php esc_html_e( 'Price', 'netsensai-shield' ); ?></th><td><?php esc_html_e( 'Free', 'netsensai-shield' ); ?></td><td><?php if ( ! ns_shield_panel_offer_pro() ) { echo '—'; } else { ns_shield_panel_plan_link( 'pricing', __( 'See current prices in the Netsensai store', 'netsensai-shield' ) ); } ?></td><td colspan="1"><?php esc_html_e( 'In development', 'netsensai-shield' ); ?></td></tr>
    <tr><th scope="row"><?php esc_html_e( 'Usage rights', 'netsensai-shield' ); ?></th><td><?php esc_html_e( 'Free edition', 'netsensai-shield' ); ?></td><td><?php esc_html_e( 'For the subscription period; Free protections and settings stay afterwards.', 'netsensai-shield' ); ?></td><td colspan="1"><?php esc_html_e( 'For the subscription period; purchased PRO rights remain.', 'netsensai-shield' ); ?></td></tr>
    <tr><th scope="row"><?php esc_html_e( 'Updates', 'netsensai-shield' ); ?></th><td>WordPress.org</td><td><?php esc_html_e( 'During the subscription; security releases always', 'netsensai-shield' ); ?></td><td colspan="1"><?php esc_html_e( 'During the subscription', 'netsensai-shield' ); ?></td></tr>
    <?php foreach ( $features as $key => $label ) : ?><tr><th scope="row"><?php echo esc_html( $label ); ?></th><?php foreach ( $catalog['plans'] as $id => $plan ) : ?><td><?php echo esc_html( ns_shield_plan_has_feature( $id, $key ) ? ( 'service' === ns_shield_feature( $key )['kind'] ? __( 'Planned — not an active service', 'netsensai-shield' ) : ( 'free' === $id && 'local_protection' === $key ? __( 'Existing Free protections', 'netsensai-shield' ) : __( 'Included', 'netsensai-shield' ) ) ) : __( 'Not included', 'netsensai-shield' ) ); ?></td><?php endforeach; ?></tr><?php endforeach; ?>
    <tr><th scope="row"><?php esc_html_e( 'Paid IT interventions', 'netsensai-shield' ); ?></th><td>—</td><td><?php esc_html_e( 'Separate quote', 'netsensai-shield' ); ?></td><td colspan="1"><?php esc_html_e( 'Scope and price require confirmation', 'netsensai-shield' ); ?></td></tr>
    <tr class="nss-plan-status"><th scope="row"><?php esc_html_e( 'Status', 'netsensai-shield' ); ?></th><?php foreach ( array_keys( $catalog['plans'] ) as $id ) : ?><td><?php
    if ( $current === $id ) { echo '<strong>' . esc_html__( 'Your current plan', 'netsensai-shield' ) . '</strong>'; }
    elseif ( 'pro' === $id ) { echo '' === $current ? esc_html__( 'Installed, not active', 'netsensai-shield' ) : ( 'free' === $current ? esc_html__( 'Recommended plan', 'netsensai-shield' ) : '—' ); } // A site with PRO or Cloud is never offered PRO.
    elseif ( 'free' === $id ) { echo '—'; }
    else { esc_html_e( 'Planned service, not active yet', 'netsensai-shield' ); }
    ?></td><?php endforeach; ?></tr>
    </tbody></table></div><p class="nss-muted"><?php esc_html_e( 'PRO update and support periods, site limits, service retention, review schedule, SLA and intervention scope require confirmation from the provider. Existing purchased rights are preserved.', 'netsensai-shield' ); ?></p></details>
    <?php
}

/** Languages with short-word rules (listed in ns_shield_ui_locales()): short words never end a line. Bound to the next word in translated text only, so names and users' data stay as they are, and in PHP, so nothing moves after the page loads. */
function ns_shield_panel_short_words() {
    if ( ! did_action( 'init' ) ) { return ''; }
    return ns_shield_ui_locale_short_words();
}

function ns_shield_panel_keep_short_words( $translation, $text ) {
    if ( $translation === $text || false === strpos( $translation, ' ' ) ) { return $translation; }
    $words = ns_shield_panel_short_words();
    if ( '' === $words ) { return $translation; }
    return preg_replace( '~(?<![\p{L}\p{N}<>/%$&_-])(' . $words . ') (?=\S)~iu', "$1\u{00A0}", $translation ) ?? $translation;
}
add_filter( 'gettext_netsensai-shield', 'ns_shield_panel_keep_short_words', 10, 2 );
add_filter( 'ngettext_netsensai-shield', 'ns_shield_panel_keep_short_words', 10, 2 );
