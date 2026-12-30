<?php
/** One optional local module; no remote content or impression tracking. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
function ns_shield_admin_promo_banner() {
    if ( ! current_user_can( 'manage_options' ) || get_user_meta( get_current_user_id(), 'ns_shield_promo_dismissed', true ) ) { return; }
    $screen = get_current_screen();
    if ( ! $screen || 'settings_page_secure-options' !== $screen->id ) { return; }
    ?>
    <section class="nss-card nss-promo" aria-labelledby="nss-promo-title"><div><h3 id="nss-promo-title"><?php esc_html_e( 'Optional PRO and planned Cloud', 'netsensai-shield' ); ?></h3><p><?php esc_html_e( 'Compare PRO and planned Cloud while keeping your existing Free protections.', 'netsensai-shield' ); ?> <a href="#nss-service"><?php esc_html_e( 'View plans', 'netsensai-shield' ); ?></a></p></div><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="ns_shield_dismiss_promo_banner"><input type="hidden" name="nonce" value="<?php echo esc_attr( wp_create_nonce( 'ns_shield_promo_dismiss' ) ); ?>"><button type="submit" class="button"><?php esc_html_e( 'Hide this offer', 'netsensai-shield' ); ?></button></form></section>
    <?php
}
function ns_shield_dismiss_promo_banner() {
    if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) { wp_die( esc_html__( 'POST required.', 'netsensai-shield' ), '', array( 'response' => 405 ) ); }
    if ( ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'Forbidden', 'netsensai-shield' ), '', array( 'response' => 403 ) ); }
    $nonce = isset( $_POST['nonce'] ) && is_string( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
    if ( ! wp_verify_nonce( $nonce, 'ns_shield_promo_dismiss' ) ) { wp_die( esc_html__( 'Invalid nonce.', 'netsensai-shield' ), '', array( 'response' => 403 ) ); }
    update_user_meta( get_current_user_id(), 'ns_shield_promo_dismissed', '1' );
    wp_cache_delete( get_current_user_id(), 'user_meta' );
    if ( '1' !== (string) get_user_meta( get_current_user_id(), 'ns_shield_promo_dismissed', true ) ) { wp_die( esc_html__( 'The preference could not be saved. Please retry.', 'netsensai-shield' ), '', array( 'response' => 500 ) ); }
    if ( wp_doing_ajax() ) { wp_send_json_success(); }
    wp_safe_redirect( admin_url( 'options-general.php?page=secure-options' ) ); exit;
}
add_action( 'wp_ajax_ns_shield_dismiss_promo_banner', 'ns_shield_dismiss_promo_banner' );
add_action( 'admin_post_ns_shield_dismiss_promo_banner', 'ns_shield_dismiss_promo_banner' );
