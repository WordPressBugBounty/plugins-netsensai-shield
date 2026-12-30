<?php
/**
 * Per-user interface language of Shield screens: automatic (WordPress language) or one of the languages below.
 * Generated into each edition with its text domain. Only this plugin's text domain is switched; WordPress core keeps its own language.
 * The choice is a display preference, not a security setting.
 * Dictionaries: languages/netsensai-shield-<locale>.mo, built by work/docker/v3_build_translations.py from shared/panel-<locale>.json.
 * A language without a dictionary shows the English source texts.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'NS_SHIELD_UI_LOCALE_META', 'ns_shield_ui_locale' );

/**
 * The one list of Shield interface languages: WordPress locale => name in its own language, plus the short words
 * (prepositions, conjunctions) that must not end a line in that language. The generator and the coverage tool read this list.
 * A dictionary is shipped for a language only when work/shared/panel-<locale>.json exists.
 */
function ns_shield_ui_locales() {
    return array(
        'pl_PL' => array( 'name' => 'Polski', 'words' => 'a|i|o|u|w|z|aż|bo|by|co|do|ku|na|ni|no|od|po|to|we|za|ze|że|ale|ani|bez|czy|dla|lub|nad|nie|pod|oraz|przy' ),
        'en_US' => array( 'name' => 'English' ),
        'de_DE' => array( 'name' => 'Deutsch' ),
        'fr_FR' => array( 'name' => 'Français' ),
        'es_ES' => array( 'name' => 'Español' ),
        'it_IT' => array( 'name' => 'Italiano' ),
        'pt_PT' => array( 'name' => 'Português' ),
        'nl_NL' => array( 'name' => 'Nederlands' ),
        'cs_CZ' => array( 'name' => 'Čeština', 'words' => 'a|i|k|o|s|u|v|z|ať|by|co|do|ke|ku|na|ne|od|po|se|si|ta|to|už|ve|za|ze|že|ale|ani|bez|což|dle|kde|lze|nad|pod|pro|při' ),
        'ro_RO' => array( 'name' => 'Română' ),
        'sv_SE' => array( 'name' => 'Svenska' ),
        'el'    => array( 'name' => 'Ελληνικά' ),
        'uk'    => array( 'name' => 'Українська' ),
        'ru_RU' => array( 'name' => 'Русский' ),
        'tr_TR' => array( 'name' => 'Türkçe' ),
    );
}

/**
 * Map any WordPress locale to a supported Shield language, or '' when there is none.
 * Regional variants share the language: en_GB, en_AU -> en_US; de_CH, de_AT, de_DE_formal -> de_DE; pt_BR -> pt_PT; fr_CA -> fr_FR.
 */
function ns_shield_ui_locale_match( $locale ) {
    $locale = is_string( $locale ) ? trim( $locale ) : '';
    $locales = ns_shield_ui_locales();
    if ( isset( $locales[ $locale ] ) ) { return $locale; }
    $language = strtolower( strtok( str_replace( '-', '_', $locale ), '_' ) );
    foreach ( array_keys( $locales ) as $supported ) {
        if ( strtolower( strtok( $supported, '_' ) ) === $language ) { return $supported; }
    }
    return '';
}

/** Language choices: value => label. Language names are shown in their own language on purpose. */
function ns_shield_ui_locale_choices() {
    $choices = array( 'auto' => __( 'Automatic (WordPress profile language)', 'netsensai-shield' ) );
    foreach ( ns_shield_ui_locales() as $locale => $data ) { $choices[ $locale ] = $data['name']; }
    return $choices;
}

/** Stored choice of a user: 'auto' or a supported locale. */
function ns_shield_ui_locale_pref( $user_id = 0 ) {
    $user_id = $user_id ? (int) $user_id : get_current_user_id();
    if ( $user_id < 1 ) { return 'auto'; }
    $value = get_user_meta( $user_id, NS_SHIELD_UI_LOCALE_META, true );
    return is_string( $value ) && isset( ns_shield_ui_locales()[ $value ] ) ? $value : 'auto';
}

/** Language that automatic mode gives now: the signed-in user's language, then the site language (determine_locale() does both). No match: English. */
function ns_shield_ui_locale_auto() {
    $match = ns_shield_ui_locale_match( determine_locale() );
    return '' !== $match ? $match : 'en_US';
}

/** Language of the signed-in user's Shield screens. */
function ns_shield_ui_locale_resolve( $user_id = 0 ) {
    $pref = ns_shield_ui_locale_pref( $user_id );
    return 'auto' === $pref ? ns_shield_ui_locale_auto() : $pref;
}

/** Language for a message to a given user: their Shield choice, else their WordPress language, else the site language. No match: English. */
function ns_shield_ui_locale_for_user( $user ) {
    $user = is_numeric( $user ) ? get_userdata( (int) $user ) : $user;
    if ( ! $user instanceof WP_User ) { return ns_shield_ui_locale_match( get_locale() ) ?: 'en_US'; }
    $pref = ns_shield_ui_locale_pref( $user->ID );
    if ( 'auto' !== $pref ) { return $pref; }
    return ns_shield_ui_locale_match( get_user_locale( $user ) ) ?: 'en_US';
}

/** The language Shield texts are in right now. */
function ns_shield_ui_locale_active( $set = null ) {
    static $active = 'en_US';
    if ( null !== $set ) { $active = $set; }
    return $active;
}

/** Path of the dictionary of a language, or '' when none is shipped. */
function ns_shield_ui_locale_file( $locale ) {
    $file = dirname( __DIR__ ) . '/languages/netsensai-shield-' . $locale . '.mo';
    return 'en_US' !== $locale && is_readable( $file ) ? $file : '';
}

/** Refuse every attempt to load this plugin's translations (loaders and just-in-time loading alike): the source texts are English. */
function ns_shield_ui_locale_block( $override, $domain ) {
    return 'netsensai-shield' === $domain ? true : $override;
}

/** Whichever loader asks for this domain gets the catalogue of the active language shipped with the plugin. */
function ns_shield_ui_locale_mofile( $mofile, $domain ) {
    if ( 'netsensai-shield' !== $domain ) { return $mofile; }
    $own = ns_shield_ui_locale_file( ns_shield_ui_locale_active() );
    return '' !== $own ? $own : $mofile;
}

/**
 * Make this plugin's texts follow a language. unload_textdomain() alone is not enough: it does nothing when the domain is not
 * loaded yet, and a later loader (Free loads on init) or WordPress 6.7+ just-in-time loading would bring the profile language back.
 * So the choice is enforced with filters as well. A language without a dictionary, and English, only need the loading to be refused.
 * Shipped dictionaries are used on purpose even when WordPress.org has a language pack: an older pack would leave newer texts in English.
 */
function ns_shield_ui_locale_load( $locale ) {
    remove_filter( 'override_load_textdomain', 'ns_shield_ui_locale_block', 10 );
    remove_filter( 'load_textdomain_mofile', 'ns_shield_ui_locale_mofile', 10 );
    ns_shield_ui_locale_active( $locale );
    $domain = 'netsensai-shield';
    unload_textdomain( $domain );
    $mofile = ns_shield_ui_locale_file( $locale );
    if ( '' === $mofile ) {
        add_filter( 'override_load_textdomain', 'ns_shield_ui_locale_block', 10, 2 );
        return;
    }
    add_filter( 'load_textdomain_mofile', 'ns_shield_ui_locale_mofile', 10, 2 );
    load_textdomain( $domain, $mofile );
}

/** Is this language already in place: the dictionary loaded (or loading refused) with the filters that ns_shield_ui_locale_load() sets? */
function ns_shield_ui_locale_applied( $locale ) {
    if ( $locale !== ns_shield_ui_locale_active() ) { return false; }
    if ( '' === ns_shield_ui_locale_file( $locale ) ) { return false !== has_filter( 'override_load_textdomain', 'ns_shield_ui_locale_block' ); }
    return is_textdomain_loaded( 'netsensai-shield' ) && false !== has_filter( 'load_textdomain_mofile', 'ns_shield_ui_locale_mofile' );
}

/** Switch this plugin's translations to the signed-in user's choice. The repeat on init does nothing when the language is the same. */
function ns_shield_ui_locale_apply() {
    $locale = ns_shield_ui_locale_resolve();
    if ( ns_shield_ui_locale_applied( $locale ) ) { return; }
    ns_shield_ui_locale_load( $locale );
}
// After both editions' own loaders (Free: init 0, PRO: plugins_loaded 0); repeated on init because some hosts resolve the user later.
add_action( 'plugins_loaded', 'ns_shield_ui_locale_apply', 5 );
add_action( 'init', 'ns_shield_ui_locale_apply', 1 );

/** Run a callback with Shield texts in another language (e-mails to another person), then go back. */
function ns_shield_ui_locale_run( $locale, $callback ) {
    $before = ns_shield_ui_locale_active();
    if ( $locale === $before ) { return $callback(); }
    ns_shield_ui_locale_load( $locale );
    try { return $callback(); }
    finally { ns_shield_ui_locale_load( $before ); }
}

/** Short words of the language of Shield texts that must not end a line ('' when the language has none). */
function ns_shield_ui_locale_short_words() {
    return ns_shield_ui_locales()[ ns_shield_ui_locale_active() ]['words'] ?? '';
}

/**
 * A date in the language of Shield texts. Only the names of months and weekdays follow the interface; the site time zone and the
 * numbers stay as WordPress gives them. $format is a PHP date format, as for wp_date().
 */
function ns_shield_date( $format, $timestamp = null ) {
    $months = array(
        1 => _x( 'January', 'month name', 'netsensai-shield' ), 2 => _x( 'February', 'month name', 'netsensai-shield' ), 3 => _x( 'March', 'month name', 'netsensai-shield' ),
        4 => _x( 'April', 'month name', 'netsensai-shield' ), 5 => _x( 'May', 'month name', 'netsensai-shield' ), 6 => _x( 'June', 'month name', 'netsensai-shield' ),
        7 => _x( 'July', 'month name', 'netsensai-shield' ), 8 => _x( 'August', 'month name', 'netsensai-shield' ), 9 => _x( 'September', 'month name', 'netsensai-shield' ),
        10 => _x( 'October', 'month name', 'netsensai-shield' ), 11 => _x( 'November', 'month name', 'netsensai-shield' ), 12 => _x( 'December', 'month name', 'netsensai-shield' ),
    );
    $months_short = array(
        1 => _x( 'Jan', 'month abbreviation', 'netsensai-shield' ), 2 => _x( 'Feb', 'month abbreviation', 'netsensai-shield' ), 3 => _x( 'Mar', 'month abbreviation', 'netsensai-shield' ),
        4 => _x( 'Apr', 'month abbreviation', 'netsensai-shield' ), 5 => _x( 'May', 'month abbreviation', 'netsensai-shield' ), 6 => _x( 'Jun', 'month abbreviation', 'netsensai-shield' ),
        7 => _x( 'Jul', 'month abbreviation', 'netsensai-shield' ), 8 => _x( 'Aug', 'month abbreviation', 'netsensai-shield' ), 9 => _x( 'Sep', 'month abbreviation', 'netsensai-shield' ),
        10 => _x( 'Oct', 'month abbreviation', 'netsensai-shield' ), 11 => _x( 'Nov', 'month abbreviation', 'netsensai-shield' ), 12 => _x( 'Dec', 'month abbreviation', 'netsensai-shield' ),
    );
    $days = array(
        0 => _x( 'Sunday', 'weekday name', 'netsensai-shield' ), 1 => _x( 'Monday', 'weekday name', 'netsensai-shield' ), 2 => _x( 'Tuesday', 'weekday name', 'netsensai-shield' ),
        3 => _x( 'Wednesday', 'weekday name', 'netsensai-shield' ), 4 => _x( 'Thursday', 'weekday name', 'netsensai-shield' ), 5 => _x( 'Friday', 'weekday name', 'netsensai-shield' ),
        6 => _x( 'Saturday', 'weekday name', 'netsensai-shield' ),
    );
    $days_short = array(
        0 => _x( 'Sun', 'weekday abbreviation', 'netsensai-shield' ), 1 => _x( 'Mon', 'weekday abbreviation', 'netsensai-shield' ), 2 => _x( 'Tue', 'weekday abbreviation', 'netsensai-shield' ),
        3 => _x( 'Wed', 'weekday abbreviation', 'netsensai-shield' ), 4 => _x( 'Thu', 'weekday abbreviation', 'netsensai-shield' ), 5 => _x( 'Fri', 'weekday abbreviation', 'netsensai-shield' ),
        6 => _x( 'Sat', 'weekday abbreviation', 'netsensai-shield' ),
    );
    $timestamp = null === $timestamp ? time() : (int) $timestamp;
    $month = (int) wp_date( 'n', $timestamp );
    $day = (int) wp_date( 'w', $timestamp );
    $names = array( 'F' => $months[ $month ], 'M' => $months_short[ $month ], 'l' => $days[ $day ], 'D' => $days_short[ $day ] );
    $out = '';
    $length = strlen( $format );
    for ( $i = 0; $i < $length; $i++ ) {
        $char = $format[ $i ];
        if ( '\\' === $char ) { $out .= $char . ( $format[ ++$i ] ?? '' ); continue; }
        $out .= isset( $names[ $char ] ) ? preg_replace( '/./us', '\\\\$0', $names[ $char ] ) : $char;
    }
    return wp_date( $out, $timestamp );
}

/** Name of a role in the language of Shield texts. The role identifier is never changed; renamed roles keep their own name. */
function ns_shield_role_name( $role, $name ) {
    $known = array(
        'administrator' => array( 'Administrator', __( 'Administrator', 'netsensai-shield' ) ),
        'editor'        => array( 'Editor', __( 'Editor', 'netsensai-shield' ) ),
        'author'        => array( 'Author', __( 'Author', 'netsensai-shield' ) ),
        'contributor'   => array( 'Contributor', __( 'Contributor', 'netsensai-shield' ) ),
        'subscriber'    => array( 'Subscriber', __( 'Subscriber', 'netsensai-shield' ) ),
    );
    if ( isset( $known[ $role ] ) && $known[ $role ][0] === $name ) { return $known[ $role ][1]; }
    return translate_user_role( $name );
}

/**
 * The language menu: "Language: Automatically — Polski". Choosing an entry saves it for this user and reloads the screen.
 * With unsaved settings the user is asked first. Without scripts the OK button submits. Own <form>: use it outside other forms (Shield panel header, Shield 2FA pages).
 */
function ns_shield_ui_locale_control() {
    if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) { return; }
    $pref = ns_shield_ui_locale_pref();
    $locales = ns_shield_ui_locales();
    $id = wp_unique_id( 'nss-lang-' );
    ?>
    <form class="nss-lang-control" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
        <input type="hidden" name="action" value="ns_shield_ui_locale">
        <?php wp_nonce_field( 'ns_shield_ui_locale', 'ns_shield_ui_locale_nonce', true, true ); ?>
        <label class="nss-lang-label" for="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Language', 'netsensai-shield' ); ?></label>
        <select id="<?php echo esc_attr( $id ); ?>" name="ns_shield_ui_locale" data-current="<?php echo esc_attr( $pref ); ?>" data-confirm="<?php esc_attr_e( 'You have unsaved changes. Change the language and discard them?', 'netsensai-shield' ); ?>">
            <option value="auto"<?php selected( $pref, 'auto' ); ?>><?php /* translators: %s: language name */ echo esc_html( sprintf( __( 'Automatically — %s', 'netsensai-shield' ), $locales[ ns_shield_ui_locale_auto() ]['name'] ) ); ?></option>
            <?php foreach ( $locales as $value => $data ) : ?>
                <option value="<?php echo esc_attr( $value ); ?>" lang="<?php echo esc_attr( strtolower( strtok( $value, '_' ) ) ); ?>"<?php selected( $pref, $value ); ?>><?php echo esc_html( $data['name'] ); ?></option>
            <?php endforeach; ?>
        </select>
        <noscript><button type="submit" class="button button-small"><?php esc_html_e( 'OK', 'netsensai-shield' ); ?></button></noscript>
    </form>
    <?php
    static $script = false;
    if ( $script ) { return; }
    $script = true;
    wp_print_inline_script_tag( "document.querySelectorAll('.nss-lang-control select').forEach(function(s){s.addEventListener('change',function(){var d=window.nssPanelUnsaved&&window.nssPanelUnsaved();if(d&&!window.confirm(s.dataset.confirm)){s.value=s.dataset.current;return;}if(d&&window.nssPanelDiscard){window.nssPanelDiscard();}s.form.submit();});});" );
}

/** admin-post handler: signed-in users only, nonce required, own preference only. */
function ns_shield_ui_locale_save() {
    if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
        wp_die( esc_html__( 'You are not allowed to perform this action.', 'netsensai-shield' ), '', array( 'response' => 403 ) );
    }
    if ( ! isset( $_POST['ns_shield_ui_locale_nonce'] ) || ! is_string( $_POST['ns_shield_ui_locale_nonce'] )
        || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ns_shield_ui_locale_nonce'] ) ), 'ns_shield_ui_locale' ) ) {
        wp_die( esc_html__( 'Please refresh the page and try again.', 'netsensai-shield' ), '', array( 'response' => 403 ) );
    }
    $value = isset( $_POST['ns_shield_ui_locale'] ) && is_string( $_POST['ns_shield_ui_locale'] ) ? sanitize_text_field( wp_unslash( $_POST['ns_shield_ui_locale'] ) ) : '';
    if ( ! array_key_exists( $value, ns_shield_ui_locale_choices() ) ) {
        wp_die( esc_html__( 'Unknown language choice.', 'netsensai-shield' ), '', array( 'response' => 400 ) );
    }
    if ( 'auto' === $value ) { delete_user_meta( get_current_user_id(), NS_SHIELD_UI_LOCALE_META ); }
    else { update_user_meta( get_current_user_id(), NS_SHIELD_UI_LOCALE_META, $value ); }
    $back = wp_get_referer();
    wp_safe_redirect( $back ? $back : admin_url( 'options-general.php?page=secure-options' ) );
    exit;
}
add_action( 'admin_post_ns_shield_ui_locale', 'ns_shield_ui_locale_save' );
