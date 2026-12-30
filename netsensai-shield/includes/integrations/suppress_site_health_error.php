<?php
/** Keep WordPress' real REST diagnostic; a configured restriction is not proof of health. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Compatibility for callers of the previous custom test. */
function ns_shield_custom_rest_test() {
    if ( ! class_exists( 'WP_Site_Health' ) ) { require_once ABSPATH . 'wp-admin/includes/class-wp-site-health.php'; }
    return WP_Site_Health::get_instance()->get_test_rest_availability();
}
