<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

function ns_shield_promo_campaign_id() { return 'shield15_september_2026'; }
function ns_shield_promo_session_hash() { return hash_hmac( 'sha256', ns_shield_promo_campaign_id() . '|' . wp_get_session_token(), wp_salt( 'auth' ) ); }
function ns_shield_promo_is_dismissed_for_session() {
    $dismissals = get_user_meta( get_current_user_id(), 'ns_shield_promo_dismissed_sessions', true );
    return is_array( $dismissals ) && isset( $dismissals[ ns_shield_promo_campaign_id() ][ ns_shield_promo_session_hash() ] );
}
function ns_shield_admin_promo_banner() {
    if ( ! current_user_can( 'manage_options' ) ) { return; }
    $screen = get_current_screen();
    if ( ! $screen || 'settings_page_secure-options' !== $screen->id ) { return; }
    $end = new DateTimeImmutable( '2026-09-30 23:59:59', wp_timezone() );
    if ( current_datetime() > $end || ns_shield_promo_is_dismissed_for_session() ) { return; }
    $logo_url = plugins_url( 'assets/ns_logo.png', dirname( __FILE__, 3 ) . '/netsensai-shield.php' );
    ?>
    <style>
    .ns-shield-promo-banner{position:relative;width:auto;max-width:100%;box-sizing:border-box;margin:16px 0;margin-inline-end:20px;padding:14px 54px 14px 18px;border:1px solid #3b4d73;border-left:5px solid #f6cf24;border-radius:8px;background:linear-gradient(135deg,#071a3d,#102b5f 55%,#163a78);box-shadow:0 8px 22px rgba(7,26,61,.2)}.ns-shield-promo-banner *{box-sizing:border-box}.ns-shield-promo-banner__content{display:flex;width:100%;align-items:center;gap:14px;max-width:1060px}.ns-shield-promo-banner__logo{width:66px;height:auto;flex:0 0 auto}.ns-shield-promo-banner__copy{flex:1 1 320px;min-width:210px}.ns-shield-promo-banner__title{margin:0 0 3px!important;color:#fff!important;font-size:18px!important;line-height:1.25}.ns-shield-promo-banner__text{margin:0!important;color:#edf2ff!important;font-size:13px!important;line-height:1.4}.ns-shield-promo-banner__deadline{margin:3px 0 0!important;color:#dbe5ff!important;font-size:12px!important;line-height:1.35}.ns-shield-promo-banner__coupon{flex:0 0 auto;padding:8px 10px;border:1px dashed #f6cf24;border-radius:4px;background:#061431;color:#ffe36b!important;font-family:monospace;font-size:15px;font-weight:700;letter-spacing:.08em}.ns-shield-promo-banner__badge{flex:0 0 auto;padding:9px 11px;border-radius:999px;background:#f6cf24;color:#071a3d!important;font-size:16px;font-weight:800;line-height:1;white-space:nowrap}.ns-shield-promo-banner__cta{flex:0 0 auto;padding:9px 13px;border-radius:4px;background:#f6cf24;color:#071a3d!important;font-size:13px;font-weight:800;text-decoration:none;white-space:nowrap}.ns-shield-promo-banner__cta:hover{background:#ffe36b;color:#061431!important}.ns-shield-promo-banner__cta:focus{outline:3px solid #fff;outline-offset:3px;box-shadow:0 0 0 5px #071a3d}.ns-shield-promo-banner .notice-dismiss{top:10px;right:10px;z-index:2;pointer-events:auto}.ns-shield-promo-banner .notice-dismiss::before{color:#fff!important}.ns-shield-promo-banner .notice-dismiss:hover::before,.ns-shield-promo-banner .notice-dismiss:focus::before{color:#f6cf24!important}.ns-shield-promo-banner .notice-dismiss:focus{outline:2px solid #f6cf24;outline-offset:2px}@media(max-width:782px){.ns-shield-promo-banner{margin-inline-end:10px;padding:14px 42px 14px 14px}.ns-shield-promo-banner__content{align-items:flex-start;gap:10px;flex-wrap:wrap}.ns-shield-promo-banner__logo{width:50px}.ns-shield-promo-banner__copy{flex:1 1 calc(100% - 60px)}.ns-shield-promo-banner__coupon,.ns-shield-promo-banner__badge,.ns-shield-promo-banner__cta{margin-top:2px}.ns-shield-promo-banner__title{font-size:16px!important}}
    </style>
    <section class="notice ns-shield-promo-banner" aria-labelledby="ns-shield-promo-title"><div class="ns-shield-promo-banner__content"><img class="ns-shield-promo-banner__logo" src="<?php echo esc_url( $logo_url ); ?>" alt="<?php echo esc_attr__( 'Netsensai Shield Logo', 'netsensai-shield' ); ?>"><div class="ns-shield-promo-banner__copy"><h2 id="ns-shield-promo-title" class="ns-shield-promo-banner__title"><?php esc_html_e( 'Save 15% on Netsensai Shield PRO', 'netsensai-shield' ); ?></h2><p class="ns-shield-promo-banner__text"><?php esc_html_e( 'Upgrade your website or online store to Netsensai Shield PRO and save 15%. Use coupon code SHIELD15 at checkout.', 'netsensai-shield' ); ?></p><p class="ns-shield-promo-banner__deadline"><?php esc_html_e( 'Offer ends September 30, 2026.', 'netsensai-shield' ); ?></p></div><span class="ns-shield-promo-banner__coupon">SHIELD15</span><div class="ns-shield-promo-banner__badge">15% OFF</div><a class="ns-shield-promo-banner__cta" href="https://netsensai.pl/store" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Get 15% off', 'netsensai-shield' ); ?></a></div><button type="button" class="notice-dismiss ns-shield-promo-dismiss"><span class="screen-reader-text"><?php esc_html_e( 'Dismiss this notice.', 'netsensai-shield' ); ?></span></button></section>
    <script>(function(){var b=document.querySelector('.ns-shield-promo-dismiss');if(!b){return;}b.addEventListener('click',function(){var n=b.closest('.ns-shield-promo-banner');n.remove();fetch(ajaxurl,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({action:'ns_shield_dismiss_promo_banner',nonce:'<?php echo esc_js( wp_create_nonce( 'ns_shield_promo_dismiss' ) ); ?>'})});});}());</script>
    <?php
}
add_action( 'admin_notices', 'ns_shield_admin_promo_banner' );
function ns_shield_dismiss_promo_banner() {
    check_ajax_referer( 'ns_shield_promo_dismiss', 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( array( 'message' => 'Forbidden' ), 403 ); }
    $all = get_user_meta( get_current_user_id(), 'ns_shield_promo_dismissed_sessions', true );
    $all = is_array( $all ) ? $all : array();
    $campaign = ns_shield_promo_campaign_id();
    $all[ $campaign ] = isset( $all[ $campaign ] ) && is_array( $all[ $campaign ] ) ? $all[ $campaign ] : array();
    $all[ $campaign ][ ns_shield_promo_session_hash() ] = time();
    update_user_meta( get_current_user_id(), 'ns_shield_promo_dismissed_sessions', $all );
    wp_send_json_success();
}
add_action( 'wp_ajax_ns_shield_dismiss_promo_banner', 'ns_shield_dismiss_promo_banner' );
