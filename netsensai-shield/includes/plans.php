<?php
/** The build copies this single catalog into each distribution; no paid code is unlocked in Free. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
function ns_shield_plan_catalog() {
    static $catalog;
    if ( null === $catalog ) { $catalog = json_decode( file_get_contents( __DIR__ . '/plans.json' ), true ); }
    return $catalog;
}
function ns_shield_plan( $id ) { return ns_shield_plan_catalog()['plans'][ $id ] ?? null; }

/** Active presentation only. Legacy records remain available through ns_shield_plan(). */
function ns_shield_offered_plans() {
    return array_filter( ns_shield_plan_catalog()['plans'], static function ( $plan ) { return ! empty( $plan['offered'] ); } );
}
function ns_shield_feature( $id ) { return ns_shield_plan_catalog()['features'][ $id ] ?? null; }
function ns_shield_plan_has_feature( $plan, $id ) {
    $feature = ns_shield_feature( $id );
    return $feature && in_array( $plan, $feature['editions'], true );
}

/** The single source of the store address; prices live on the server and in the store, never in the plugin. */
function ns_shield_store_url( $placement = 'panel' ) {
    // Polish panel: store in PLN; any other language: the English store (EUR, GBP).
    // shortcut: the domain stays netsensai.pl until the store domain is decided (U18), then change it here.
    $path = function_exists( 'ns_shield_ui_locale_active' ) && 'pl_PL' !== ns_shield_ui_locale_active() ? '/en/store/' : '/store/';
    $base = defined( 'NS_SHIELD_STORE_URL' ) && is_string( NS_SHIELD_STORE_URL ) ? NS_SHIELD_STORE_URL : 'https://netsensai.pl' . $path;
    $placement = sanitize_key( (string) $placement );
    if ( 'cloud' === $placement && defined( 'NS_SHIELD_CLOUD_URL' ) && is_string( NS_SHIELD_CLOUD_URL ) ) { $base = NS_SHIELD_CLOUD_URL; } // Page explaining Cloud; without the constant Cloud links go to the store.
    $base = (string) apply_filters( 'ns_shield_store_url', $base, $placement );
    if ( 0 !== strpos( $base, 'https://' ) ) { return ''; }
    return add_query_arg( array( 'utm_source' => defined( 'NETSENSAI_SHIELD_PRO_BOOTED' ) ? 'shield-pro' : 'shield-free', 'utm_medium' => 'plugin', 'utm_campaign' => '' !== $placement ? $placement : 'panel' ), $base );
}
