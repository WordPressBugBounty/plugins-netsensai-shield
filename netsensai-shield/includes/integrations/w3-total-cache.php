<?php
/** W3TC owns its settings and rules. Purge once only after Shield settings change. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
function ns_shield_w3tc_full_flush() {
    if ( function_exists( 'w3tc_flush_all' ) ) { w3tc_flush_all(); }
}
