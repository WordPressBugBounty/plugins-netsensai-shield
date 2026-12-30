<?php
/**
 * PRO and Cloud promotion on the Shield settings screen only (Free edition).
 * Content ships with the plugin: no remote ads, images, scripts or tracking.
 * Store links (ns_shield_store_url, plans.php) carry UTM parameters for the shop's own statistics; the plugin records nothing.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Promotion is shown only without PRO or Cloud rights and only to administrators. */
function ns_shield_promo_enabled() {
    if ( ! current_user_can( 'manage_options' ) ) { return false; }
    if ( function_exists( 'ns_shield_entitlements' ) ) {
        $rights = ns_shield_entitlements();
        if ( ! empty( $rights['pro_active'] ) || ! empty( $rights['services'] ) ) { return false; }
    }
    return defined( 'NETSENSAI_SHIELD_FREE_FILE' ) && ! defined( 'NETSENSAI_SHIELD_PRO_BOOTED' ) && '' !== ns_shield_store_url();
}

/** What PRO really adds (plans.json), in plain words: scene => name, who needs it, what happens in Free, what happens in PRO. */
function ns_shield_promo_differences() {
    $names = ns_shield_start_items(); $words = ns_shield_start_scenes();
    $rows = array(
        'reg'   => array( $names['reg']['name'], __( 'For shops and sites where people create accounts.', 'netsensai-shield' ), $words['reg'][0], $words['reg'][1] ),
        'ts'    => array( $names['ts']['name'], __( 'When bots still fill in the registration form.', 'netsensai-shield' ), $words['ts'][0], $words['ts'][1] ),
        'chart' => array( __( 'Attack charts', 'netsensai-shield' ), __( 'When you want to see whether attacks are growing.', 'netsensai-shield' ), __( 'Free protects the site, but does not show how many attempts there were.', 'netsensai-shield' ), __( 'Daily charts show how many attempts there were and when.', 'netsensai-shield' ) ),
        'src'   => array( __( 'List of attacking addresses', 'netsensai-shield' ), __( 'When you want to know where the attempts come from.', 'netsensai-shield' ), __( 'Free does not record where the attempts come from.', 'netsensai-shield' ), $words['src'][1] ),
        'role'  => array( __( '2FA required for chosen roles', 'netsensai-shield' ), __( 'When several people work on the site.', 'netsensai-shield' ), __( 'Everyone turns 2FA on for themselves. One account without it is enough for a thief.', 'netsensai-shield' ), __( 'You choose the roles that must use 2FA and give people time to set it up.', 'netsensai-shield' ) ),
        'csp'   => array( $names['csp']['name'], __( 'When older content still uses http addresses.', 'netsensai-shield' ), $words['csp'][0], $words['csp'][1] ),
        'hsts'  => array( $names['hsts']['name'], __( 'When you also have subdomains, for example a shop.', 'netsensai-shield' ), __( 'Free covers only the domain of this site. An old http link to a subdomain goes without encryption.', 'netsensai-shield' ), $words['hsts'][1] ),
    );
    // Sites that kept the HSTS of an older Free version already cover their subdomains.
    if ( function_exists( 'ns_shield_legacy_hsts_is_enabled' ) && ns_shield_legacy_hsts_is_enabled() ) { unset( $rows['hsts'] ); }
    return $rows;
}

/** The "Free and PRO" tab: what the site already has, what PRO adds, and one animated stage for the difference. */
function ns_shield_promo_compare() {
    $names = ns_shield_start_items();
    ?>
    <div data-nss-compare>
        <p class="nss-muted"><?php esc_html_e( 'Free closes the most common weak points and is complete on its own. PRO is for sites that need more. Choose a line to see the difference.', 'netsensai-shield' ); ?></p>
        <div class="nss-cmp-have"><h3><?php esc_html_e( 'You already have in Free', 'netsensai-shield' ); ?></h3>
            <ul><?php foreach ( array_diff( array_keys( ns_shield_start_scenes() ), ns_shield_start_pro_only() ) as $id ) : ?><li><button type="button" data-nss-scene="<?php echo esc_attr( $id ); ?>"><?php ns_shield_panel_icon( 'check' ); echo esc_html( $names[ $id ]['name'] ); ?></button></li><?php endforeach; ?></ul></div>
        <div class="nss-cmp-grid">
            <div class="nss-cmp-list"><h3><?php esc_html_e( 'PRO adds', 'netsensai-shield' ); ?></h3>
                <?php foreach ( ns_shield_promo_differences() as $id => $row ) : ?><button type="button" aria-pressed="false" data-cmp="<?php echo esc_attr( $id ); ?>" data-free="<?php echo esc_attr( $row[2] ); ?>" data-pro="<?php echo esc_attr( $row[3] ); ?>"><b><?php echo esc_html( $row[0] ); ?></b><span><?php echo esc_html( $row[1] ); ?></span></button><?php endforeach; ?></div>
            <div class="nss-scene nss-cmp-stage"><strong></strong><div data-nss-drawing></div>
                <div class="nss-scene-tabs"><button type="button"><span></span><?php esc_html_e( 'In Free', 'netsensai-shield' ); ?></button><button type="button"><span></span><?php esc_html_e( 'In PRO', 'netsensai-shield' ); ?></button></div>
                <p aria-live="polite"></p></div>
        </div>
        <div class="nss-cmp-foot"><p><?php esc_html_e( 'Free has no time limit and needs no license. PRO is a separate plugin with a subscription; when it ends, the Free protections and settings stay.', 'netsensai-shield' ); ?></p>
            <?php if ( ns_shield_promo_enabled() ) { ns_shield_promo_buy_link( 'license-tab', __( 'Get Shield PRO', 'netsensai-shield' ) ); } ?></div>
    </div>
    <?php
}

/** The yellow purchase button; the wrapper carries the glow, which the clipped button itself cannot. */
function ns_shield_promo_buy_link( $placement, $label ) {
    echo '<div class="nss-buy-wrap">';
    ns_shield_panel_plan_link( $placement, $label, 'nss-buy' );
    echo '</div>';
}

/** Under the window: one Cloud card. The style sheet hides it on the "Free and PRO" tab, which describes PRO. */
function ns_shield_promo_sidebar() {
    if ( ns_shield_promo_enabled() ) { ns_shield_panel_cloud_card(); }
}

function ns_shield_promo_assets( $hook ) {
    if ( 'settings_page_secure-options' !== $hook || ! ns_shield_promo_enabled() ) { return; }
    $url = plugin_dir_url( NETSENSAI_SHIELD_FREE_FILE );
    wp_enqueue_style( 'nss-promo', $url . 'assets/promo.css', array( 'nss-panel', 'nss-start' ), ns_shield_panel_asset_version( 'promo.css' ) );
    wp_enqueue_script( 'nss-compare', $url . 'assets/compare.js', array( 'nss-scenes' ), ns_shield_panel_asset_version( 'compare.js' ), true );
}
add_action( 'admin_enqueue_scripts', 'ns_shield_promo_assets', 20 );
