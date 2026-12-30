<?php
/**
 * "First steps" tab: a guide through the settings and the protection map.
 * The guide has no settings form of its own. Its switches mirror the fields of the Protection form and saving submits that form, so every
 * check, confirmation and message stays in one place and a step can change only what the administrator changed. The map only reads.
 * Stored here: that the guide was finished, what the administrator ticked by hand (services the plugin cannot see) and the last DNSSEC answer.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function ns_shield_start_state() {
    $state = get_option( 'ns_shield_start', array() ); $state = is_array( $state ) ? $state : array();
    return array( 'done' => ! empty( $state['done'] ), 'declared' => array_values( array_intersect( (array) ( $state['declared'] ?? array() ), ns_shield_start_declarable() ) ), 'dnssec' => is_array( $state['dnssec'] ?? null ) ? $state['dnssec'] : array() );
}

/** Items the plugin cannot check by itself. */
function ns_shield_start_declarable() { return array( 'rate', 'waf', 'bot', 'access', 'leak', 'rules', 'origin', 'strict', 'backup' ); }

/** The name DNSSEC is asked about, or '' when public DNS cannot know it (an address, a local name). */
function ns_shield_start_dns_name() {
    $host = strtolower( rtrim( (string) wp_parse_url( home_url(), PHP_URL_HOST ), '.' ) );
    if ( 0 === strpos( $host, 'www.' ) ) { $host = substr( $host, 4 ); }
    if ( filter_var( $host, FILTER_VALIDATE_IP ) || ! preg_match( '/^(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\.)+[a-z][a-z0-9-]*[a-z0-9]$/', $host ) || preg_match( '/\.(?:local|localhost|test|example|invalid|internal|lan)$/', $host ) ) { return ''; }
    return $host;
}

/** Asks a validating public resolver. "AD" in its answer means the chain of signatures was checked up to the root. Null: no clear answer. */
function ns_shield_start_dnssec() {
    $host = ns_shield_start_dns_name(); if ( '' === $host ) { return null; }
    $reply = wp_remote_get( 'https://cloudflare-dns.com/dns-query?type=SOA&name=' . rawurlencode( $host ), array( 'timeout' => 6, 'redirection' => 0, 'limit_response_size' => 16384, 'user-agent' => 'Netsensai Shield', 'headers' => array( 'Accept' => 'application/dns-json' ) ) );
    if ( is_wp_error( $reply ) || 200 !== (int) wp_remote_retrieve_response_code( $reply ) ) { return null; }
    $data = json_decode( (string) wp_remote_retrieve_body( $reply ), true );
    if ( ! is_array( $data ) || 0 !== ( $data['Status'] ?? null ) || ! is_bool( $data['AD'] ?? null ) ) { return null; }
    return array( 'host' => $host, 'on' => $data['AD'], 'time' => time() );
}

/** Opens by itself until it is finished. A page that comes back from saving the settings stays on the settings; the script returns to the guide when the guide did the saving. */
function ns_shield_start_first() {
    return ! ns_shield_start_state()['done'] && ! isset( $_GET['settings-updated'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only: which tab is shown first.
}

function ns_shield_start_ajax() {
    if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( null, 403 ); }
    if ( ! check_ajax_referer( 'ns_shield_start', 'nonce', false ) ) { wp_send_json_error( null, 403 ); }
    $op = isset( $_POST['op'] ) && is_string( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
    $item = isset( $_POST['item'] ) && is_string( $_POST['item'] ) ? sanitize_key( wp_unslash( $_POST['item'] ) ) : '';
    $state = ns_shield_start_state();
    if ( 'dnssec' === $op ) {
        $found = ns_shield_start_dnssec();
        if ( null === $found ) { wp_send_json_error( null, 502 ); }
        $state = ns_shield_start_state(); $state['dnssec'] = $found; // Read again: the question may have taken seconds.
        update_option( 'ns_shield_start', $state, false );
        wp_send_json_success( ns_shield_start_dnssec_item() );
    }
    if ( 'done' === $op ) { $state['done'] = true; }
    elseif ( 'declare' === $op && in_array( $item, ns_shield_start_declarable(), true ) ) {
        $state['declared'] = array_values( array_diff( $state['declared'], array( $item ) ) );
        if ( isset( $_POST['on'] ) && '1' === $_POST['on'] ) { $state['declared'][] = $item; }
    } else { wp_send_json_error( null, 400 ); }
    update_option( 'ns_shield_start', $state, false );
    wp_send_json_success();
}
add_action( 'wp_ajax_ns_shield_start', 'ns_shield_start_ajax' );

/** Advice for one setting: true = recommended for every site, false = check something first; then what to check. */
function ns_shield_start_advice() {
    return array(
        'ns_shield_login_limit'        => array( true, '' ),
        'ns_shield_login_url_enabled'  => array( false, __( 'Write the new address down before you leave the dashboard. The old one stops working.', 'netsensai-shield' ) ),
        'ns_shield_default_admin'      => array( false, __( 'From then on you sign in with the new name. The password stays the same.', 'netsensai-shield' ) ),
        'ns_shield_xml_rpc'            => array( true, __( 'Leave it off if you use Jetpack or the WordPress mobile app.', 'netsensai-shield' ) ),
        'ns_shield_wp_api_json'        => array( false, __( 'After saving, test your forms, store and integrations while signed out.', 'netsensai-shield' ) ),
        'ns_shield_file_editor'        => array( true, '' ),
        'ns_shield_app_passwords'      => array( false, __( 'Integrations that sign in with an application password will stop working.', 'netsensai-shield' ) ),
        'ns_shield_attack_sources'     => array( false, __( 'First add recording IP addresses to your privacy policy.', 'netsensai-shield' ) ),
        'ns_shield_directory_indexing' => array( true, '' ),
        'ns_shield_security_headers'   => array( true, __( 'After saving, check embedded videos, maps and payments.', 'netsensai-shield' ) ),
        'ns_shield_hsts'               => array( false, __( 'Every subdomain must work over HTTPS. Browsers remember this for a long time.', 'netsensai-shield' ) ),
        'ns_shield_legacy_hsts_active' => array( false, __( 'Every subdomain must work over HTTPS. Browsers remember this for a long time.', 'netsensai-shield' ) ),
        'ns_shield_preload_domain'     => array( false, __( 'For advanced users. Undoing it can take months.', 'netsensai-shield' ) ),
        'ns_shield_csp_header_light'   => array( false, __( 'After saving, open the most important pages and check that nothing disappeared.', 'netsensai-shield' ) ),
        'ns_shield_username_protection' => array( true, __( 'Leave it off if your site uses author pages.', 'netsensai-shield' ) ),
        'ns_shield_reg_enabled'        => array( true, '' ),
        'ns_shield_reg_ts'             => array( false, __( 'Prepare both keys and add Turnstile to your privacy policy.', 'netsensai-shield' ) ),
    );
}

/** What each option protects against, in plain words. Used in the guide and on the map. */
function ns_shield_start_about() {
    return array(
        '2fa'     => __( 'A stolen password is not enough to sign in. You also confirm with a code from your phone.', 'netsensai-shield' ),
        'limit'   => __( 'Stops password guessing: after a series of mistakes the address is blocked for 15 minutes.', 'netsensai-shield' ),
        'url'     => __( 'Hides the default sign-in page from simple bots. It does not limit password guessing.', 'netsensai-shield' ),
        'admin'   => __( 'Attackers try obvious names first, such as admin or the name of the site. Another name makes guessing harder.', 'netsensai-shield' ),
        'rest'    => __( 'Refuses anonymous questions to the WordPress interface, such as collecting user names.', 'netsensai-shield' ),
        'xmlrpc'  => __( 'Closes an old interface that is often used to guess passwords.', 'netsensai-shield' ),
        'app'     => __( 'Application passwords skip 2FA. Without them nobody signs in around it.', 'netsensai-shield' ),
        'author'  => __( 'Makes it harder to read user names from author pages.', 'netsensai-shield' ),
        'reg'     => __( 'Stops bots that create fake accounts in bulk.', 'netsensai-shield' ),
        'dir'     => __( 'Visitors cannot browse the folders on your server.', 'netsensai-shield' ),
        'editor'  => __( 'Someone who takes over an account cannot change plugin and theme code in the dashboard.', 'netsensai-shield' ),
        'src'     => __( 'Shows where the attempts come from. It does not block anything.', 'netsensai-shield' ),
        'head'    => __( 'Tells the browser what to refuse, for example showing your site inside a foreign page.', 'netsensai-shield' ),
        'hsts'    => __( 'The browser connects only over HTTPS, also to subdomains.', 'netsensai-shield' ),
        'preload' => __( 'Prepares the domain for the HTTPS list built into browsers.', 'netsensai-shield' ),
        'csp'     => __( 'Loads page elements over HTTPS and blocks outdated objects and a swapped base address of links.', 'netsensai-shield' ),
        'ts'      => __( 'Checks whether a person or a bot sends the registration form. It also works when the site does not go through Cloudflare.', 'netsensai-shield' ),
    );
}

/** Map id => option. */
function ns_shield_start_options() {
    return array( 'limit' => 'ns_shield_login_limit', 'url' => 'ns_shield_login_url_enabled', 'admin' => 'ns_shield_default_admin', 'rest' => 'ns_shield_wp_api_json', 'xmlrpc' => 'ns_shield_xml_rpc', 'app' => 'ns_shield_app_passwords', 'author' => 'ns_shield_username_protection',
        'reg' => 'ns_shield_reg_enabled', 'dir' => 'ns_shield_directory_indexing', 'editor' => 'ns_shield_file_editor', 'src' => 'ns_shield_attack_sources', 'head' => 'ns_shield_security_headers', 'hsts' => 'ns_shield_hsts', 'preload' => 'ns_shield_preload_domain', 'csp' => 'ns_shield_csp_header_light' );
}

function ns_shield_start_pro_only() { return array( 'reg', 'src', 'hsts', 'preload', 'csp', 'ts' ); }

/** Ids of the options that really work now. PRO without a licence keeps only the inherited ones. */
function ns_shield_start_enabled() {
    $on = array(); $pro = ns_shield_panel_pro(); $locked = ns_shield_panel_locked(); $kept = $locked ? ns_shield_inherited_protection() : array();
    foreach ( ns_shield_start_options() as $id => $option ) {
        if ( ! $pro && in_array( $id, ns_shield_start_pro_only(), true ) ) { continue; }
        if ( $locked ) { $set = in_array( $option, $kept, true ) || ( 'hsts' === $id && in_array( 'ns_shield_legacy_hsts_active', $kept, true ) ); }
        elseif ( 'csp' === $id && function_exists( 'ns_shield_csp_is_enabled' ) ) { $set = ns_shield_csp_is_enabled(); }
        elseif ( 'hsts' === $id ) { $set = get_option( $option, 0 ) || get_option( 'ns_shield_legacy_hsts_active', 0 ); }
        else { $set = get_option( $option, 0 ); }
        if ( $set ) { $on[] = $id; }
    }
    if ( function_exists( 'ns_shield_2fa_user_enabled' ) && ns_shield_2fa_user_enabled( get_current_user_id() ) ) { $on[] = '2fa'; }
    if ( $pro && ! $locked && in_array( 'reg', $on, true ) && function_exists( 'ns_shield_reg_ts_active' ) && ns_shield_reg_ts_active() ) { $on[] = 'ts'; }
    return $on;
}

/** The site level: only what WordPress already knows locally. Nothing is requested from outside. Value: on, off or ask (not known), and its words. */
function ns_shield_start_site() {
    $fine = __( 'Fine', 'netsensai-shield' ); $check = __( 'Check', 'netsensai-shield' );
    $core = get_site_transient( 'update_core' ); $first = is_object( $core ) && ! empty( $core->updates[0] ) ? (string) ( $core->updates[0]->response ?? '' ) : '';
    $wp = '' === $first ? 'ask' : ( 'upgrade' === $first ? 'off' : 'on' );
    $plugins = get_site_transient( 'update_plugins' ); $themes = get_site_transient( 'update_themes' );
    $waiting = count( (array) ( is_object( $plugins ) ? $plugins->response ?? array() : array() ) ) + count( (array) ( is_object( $themes ) ? $themes->response ?? array() : array() ) );
    $left = function_exists( 'ns_shield_plugins_allowed' ) && ns_shield_plugins_allowed() ? ns_shield_plugins_abandoned() : 0; // Withdrawn or no longer developed.
    $plug = $left ? 'off' : ( ! is_object( $plugins ) ? 'ask' : ( $waiting ? 'off' : 'on' ) );
    $php = get_site_transient( 'php_check_' . md5( PHP_VERSION ) ); // Written by the WordPress dashboard. Never fetched here: that would be a request to WordPress.org.
    $php = ! is_array( $php ) || ! isset( $php['is_secure'] ) ? 'ask' : ( $php['is_secure'] ? 'on' : 'off' );
    $shown = strtolower( (string) ini_get( 'display_errors' ) ); $hidden = in_array( $shown, array( '', '0', 'off', 'no', 'false', 'stderr' ), true );
    $https = 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );
    /* translators: %d: number of plugins that are withdrawn or no longer developed */
    $abandoned = sprintf( __( 'To replace: %d', 'netsensai-shield' ), $left );
    return array(
        'wp'    => array( $wp, 'on' === $wp ? $fine : ( 'off' === $wp ? __( 'Update available', 'netsensai-shield' ) : $check ) ),
        /* translators: %d: number of plugin and theme updates waiting */
        'plug'  => array( $plug, 'on' === $plug ? $fine : ( 'off' === $plug ? ( $waiting ? sprintf( __( 'Updates waiting: %d', 'netsensai-shield' ), $waiting ) : $abandoned ) : $check ) ),
        'php'   => array( $php, 'on' === $php ? $fine : ( 'off' === $php ? __( 'Outdated version', 'netsensai-shield' ) : $check ) ),
        'err'   => array( $hidden ? 'on' : 'off', $hidden ? $fine : __( 'Visible', 'netsensai-shield' ) ),
        'https' => array( $https ? 'on' : 'off', $https ? $fine : __( 'Missing', 'netsensai-shield' ) ),
    );
}

/** Words of the scenes in assets/option-scenes.js: without the option, with the option. Only what the option really does. */
function ns_shield_start_scenes() {
    return array(
        '2fa' => array( __( 'A stolen password is enough to enter the dashboard.', 'netsensai-shield' ), __( 'After the password the site asks for a code from your phone. The thief does not have it.', 'netsensai-shield' ) ),
        'limit' => array( __( 'A bot tries password after password until one fits.', 'netsensai-shield' ), __( 'After a series of mistakes the address is blocked for 15 minutes.', 'netsensai-shield' ) ),
        'url' => array( __( 'Every bot knows where the sign-in page is.', 'netsensai-shield' ), __( 'The old address answers 404 and you use your own. The option hides the page; it does not limit password guessing.', 'netsensai-shield' ) ),
        'admin' => array( __( 'The name admin exists, so only the password is left to guess.', 'netsensai-shield' ), __( 'There is no account named admin. The attacker has to guess the name as well.', 'netsensai-shield' ) ),
        'rest' => array( __( 'Anyone can ask the site for a list of its authors.', 'netsensai-shield' ), __( 'The anonymous question is refused. Signed-in users work as before.', 'netsensai-shield' ) ),
        'xmlrpc' => array( __( 'Bots send hundreds of passwords through the old interface.', 'netsensai-shield' ), __( 'The interface is closed, so the attempts end with a refusal.', 'netsensai-shield' ) ),
        'app' => array( __( '2FA stops the usual sign-in, but an application password goes around it.', 'netsensai-shield' ), __( 'The way around is closed too.', 'netsensai-shield' ) ),
        'author' => array( __( 'A simple address reveals the name of the author, often the same as the sign-in name.', 'netsensai-shield' ), __( 'A visitor who is not signed in gets a 404 page instead of the name.', 'netsensai-shield' ) ),
        'reg' => array( __( 'Bots create one account after another.', 'netsensai-shield' ), __( 'Attempt limits and a hidden trap field stop the bots. A person signs up as usual.', 'netsensai-shield' ) ),
        'ts' => array( __( 'Bots and people send the same form.', 'netsensai-shield' ), __( 'Turnstile checks who sends the form. Bots drop out, a person goes through.', 'netsensai-shield' ) ),
        'dir' => array( __( 'A bot opens the folder and sees all the files.', 'netsensai-shield' ), __( 'The server refuses to show the list. A file whose exact address is known can still be opened.', 'netsensai-shield' ) ),
        'editor' => array( __( 'Someone who took over an account adds their own code in the dashboard.', 'netsensai-shield' ), __( 'The editor in the dashboard is off, so code cannot be changed there.', 'netsensai-shield' ) ),
        'src' => array( __( 'You see that someone is trying, but not from where.', 'netsensai-shield' ), __( 'The Diagnostics tab shows the addresses and the number of attempts. The option records; it does not block.', 'netsensai-shield' ) ),
        'head' => array( __( 'A foreign page shows yours inside and tricks the visitor into a click.', 'netsensai-shield' ), __( 'The browser does not show your site inside a foreign page.', 'netsensai-shield' ) ),
        'hsts' => array( __( 'An old http link goes without encryption, and someone on the same network can read it.', 'netsensai-shield' ), __( 'After the first visit the browser chooses HTTPS by itself, also for subdomains.', 'netsensai-shield' ) ),
        'preload' => array( __( 'The very first visit may still start with http.', 'netsensai-shield' ), __( 'When the domain is on the browser list, even the first visit is encrypted. The option prepares the domain; you submit it yourself.', 'netsensai-shield' ) ),
        'csp' => array( __( 'A page may load images over http, outdated objects and a swapped base address of links.', 'netsensai-shield' ), __( 'The browser changes http to HTTPS and refuses the outdated objects and the swapped address.', 'netsensai-shield' ) ),
    );
}

/** Button that opens the scene of a setting. Accepts a map id or an option name. */
function ns_shield_start_scene_button( $key ) {
    $ids = array_flip( ns_shield_start_options() ) + array( 'ns_shield_legacy_hsts_active' => 'hsts', 'ns_shield_reg_ts' => 'ts' ); $id = $ids[ $key ] ?? $key;
    if ( ! isset( ns_shield_start_scenes()[ $id ] ) ) { return; }
    echo '<button type="button" class="nss-scene-open" data-nss-scene="' . esc_attr( $id ) . '" title="' . esc_attr__( 'See how it works', 'netsensai-shield' ) . '"><span aria-hidden="true"></span><b>' . esc_html__( 'See how it works', 'netsensai-shield' ) . '</b></button>';
}

/** DNSSEC tile: the last answer, as long as the domain is the same. */
function ns_shield_start_dnssec_item() {
    $about = __( 'Makes it harder to forge the address of your domain.', 'netsensai-shield' ); $last = ns_shield_start_state()['dnssec']; $host = ns_shield_start_dns_name();
    if ( '' === $host || ( $last['host'] ?? '' ) !== $host ) { return array( 'state' => 'ask', 'label' => __( 'Check', 'netsensai-shield' ), 'about' => $about . ' ' . __( 'The check sends only the name of your domain to the public Cloudflare DNS service.', 'netsensai-shield' ) ); }
    if ( empty( $last['on'] ) ) { $about .= ' ' . __( 'Turn it on in Cloudflare under DNS, then add the DS record at the company where you bought the domain.', 'netsensai-shield' ); }
    /* translators: %s: date and time */
    $about .= ' ' . sprintf( __( 'Checked: %s.', 'netsensai-shield' ), wp_date( 'd.m.Y H:i', (int) ( $last['time'] ?? 0 ) ) );
    return array( 'state' => empty( $last['on'] ) ? 'off' : 'on', 'label' => empty( $last['on'] ) ? __( 'Not detected', 'netsensai-shield' ) : __( 'Detected', 'netsensai-shield' ), 'about' => $about );
}

/** Everything on the map: id => name, words about it, state, state in words, where its button leads. */
function ns_shield_start_items() {
    $on = ns_shield_start_enabled(); $about = ns_shield_start_about(); $site = ns_shield_start_site(); $mine = ns_shield_start_state()['declared']; $pro = ns_shield_panel_pro();
    $proxy = ! empty( $_SERVER['HTTP_CF_RAY'] ); // Only whether it is there. It decides a word on this page and nothing else.
    $cloud = array( __( 'Open Cloudflare', 'netsensai-shield' ), 'https://dash.cloudflare.com/' ); // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- A link the administrator may click; nothing is loaded from there.
    $updates = array( __( 'Open updates', 'netsensai-shield' ), admin_url( 'update-core.php' ) ); $health = array( __( 'Open Site Health', 'netsensai-shield' ), admin_url( 'site-health.php' ) );
    $steps = array( '2fa' => 'access', 'limit' => 'access', 'url' => 'access', 'admin' => 'access', 'xmlrpc' => 'access', 'rest' => 'wordpress', 'app' => 'wordpress', 'editor' => 'wordpress', 'src' => 'wordpress', 'author' => 'server', 'dir' => 'server', 'head' => 'server', 'hsts' => 'server', 'preload' => 'server', 'csp' => 'server', 'reg' => 'registration', 'ts' => 'registration' );
    $names = array(
        '2fa' => __( 'Two-step sign-in', 'netsensai-shield' ), 'limit' => __( 'Failed sign-in limit', 'netsensai-shield' ), 'url' => __( 'Changed login address', 'netsensai-shield' ), 'admin' => __( 'Renamed admin account', 'netsensai-shield' ),
        'rest' => __( 'REST API filter', 'netsensai-shield' ), 'xmlrpc' => __( 'XML-RPC blocked', 'netsensai-shield' ), 'app' => __( 'Application passwords off', 'netsensai-shield' ), 'author' => __( 'Author names protected', 'netsensai-shield' ),
        'reg' => __( 'Registration protection', 'netsensai-shield' ), 'dir' => __( 'Hidden folder lists', 'netsensai-shield' ), 'editor' => __( 'File editor off', 'netsensai-shield' ), 'src' => __( 'Attack addresses recorded', 'netsensai-shield' ),
        'head' => __( 'Security headers', 'netsensai-shield' ), 'hsts' => __( 'HSTS for subdomains', 'netsensai-shield' ), 'preload' => 'HSTS preload', 'csp' => __( 'Content policy (CSP)', 'netsensai-shield' ), 'ts' => 'Turnstile',
    );
    $items = array();
    foreach ( $names as $id => $name ) {
        $paid = ! $pro && in_array( $id, ns_shield_start_pro_only(), true ); $set = in_array( $id, $on, true );
        $items[ $id ] = array( 'name' => $name, 'about' => $about[ $id ], 'state' => $set ? 'on' : 'off', 'label' => $set ? __( 'On', 'netsensai-shield' ) : ( $paid ? __( 'Available in PRO', 'netsensai-shield' ) : __( 'Off', 'netsensai-shield' ) ), 'pro' => $paid, 'step' => $paid ? '' : $steps[ $id ] );
    }
    $items['proxy'] = array( 'name' => __( 'Traffic through Cloudflare', 'netsensai-shield' ), 'about' => __( 'Visitors connect to Cloudflare, and only Cloudflare connects to your server.', 'netsensai-shield' ), 'state' => $proxy ? 'on' : 'off', 'label' => $proxy ? __( 'Detected', 'netsensai-shield' ) : __( 'Not detected', 'netsensai-shield' ), 'link' => $cloud );
    $items['ddos'] = array( 'name' => __( 'DDoS protection', 'netsensai-shield' ), 'about' => __( 'Stops floods of traffic before they reach your server. It works when the traffic goes through Cloudflare.', 'netsensai-shield' ), 'state' => $proxy ? 'on' : 'off', 'label' => $proxy ? __( 'Works with Cloudflare', 'netsensai-shield' ) : __( 'Not detected', 'netsensai-shield' ), 'link' => $cloud );
    $manual = array(
        'rate'   => array( __( 'Request limit', 'netsensai-shield' ), __( 'Limits how many requests one address may send, for example to the sign-in page.', 'netsensai-shield' ) ),
        'waf'    => array( __( 'WAF firewall', 'netsensai-shield' ), __( 'Refuses requests that match known attacks on websites.', 'netsensai-shield' ) ),
        'bot'    => array( 'Bot Fight Mode', __( 'Makes life harder for simple bots that Cloudflare recognises.', 'netsensai-shield' ) ),
        'access' => array( __( 'Access for the dashboard', 'netsensai-shield' ), __( 'An additional Cloudflare sign-in before wp-admin.', 'netsensai-shield' ) ),
        'leak'   => array( __( 'Leaked password detection', 'netsensai-shield' ), __( 'Recognises sign-ins with a password known from leaks. It only detects; a rule you add does the blocking.', 'netsensai-shield' ) ),
        'rules'  => array( __( 'Custom rules', 'netsensai-shield' ), __( 'Block or check chosen traffic, for example requests to wp-login.php.', 'netsensai-shield' ) ),
        'origin' => array( __( 'Hidden server', 'netsensai-shield' ), __( 'Tunnel or Authenticated Origin Pulls. Nobody gets around Cloudflare by connecting straight to the server.', 'netsensai-shield' ) ),
        'strict' => array( 'SSL Full (strict)', __( 'Encrypts and verifies the connection between Cloudflare and your server as well.', 'netsensai-shield' ) ),
        'backup' => array( __( 'Backup', 'netsensai-shield' ), __( 'Lets you restore the site after a failure or a break-in. The plugin cannot detect it.', 'netsensai-shield' ) ),
    );
    foreach ( $manual as $id => $text ) {
        $set = in_array( $id, $mine, true );
        $items[ $id ] = array( 'name' => $text[0], 'about' => $text[1], 'state' => $set ? 'on' : 'ask', 'label' => $set ? __( 'According to you', 'netsensai-shield' ) : __( 'Check', 'netsensai-shield' ), 'declare' => true, 'link' => 'backup' === $id ? null : $cloud );
    }
    // Cloudflare adds this header to every request that passed Access. Only whether it is there; it decides words on this page and never lets anybody in.
    if ( $proxy && ! empty( $_SERVER['HTTP_CF_ACCESS_JWT_ASSERTION'] ) ) {
        $items['access'] = array( 'state' => 'on', 'label' => __( 'Detected', 'netsensai-shield' ), 'declare' => false, 'about' => $manual['access'][1] . ' ' . __( 'You came to this page through it. Check separately that it also covers wp-login.php.', 'netsensai-shield' ) ) + $items['access'];
    } elseif ( 'on' !== $items['access']['state'] ) { $items['access']['label'] = __( 'Not detected', 'netsensai-shield' ); }
    $items['dnssec'] = array( 'name' => 'DNSSEC', 'check' => '' !== ns_shield_start_dns_name(), 'link' => $cloud ) + ns_shield_start_dnssec_item();
    $own = array(
        'wp'    => array( __( 'WordPress up to date', 'netsensai-shield' ), __( 'Updates close known holes.', 'netsensai-shield' ), $updates ),
        'plug'  => array( __( 'Plugins up to date', 'netsensai-shield' ), __( 'Old plugins and themes are a common way into a WordPress site.', 'netsensai-shield' ), function_exists( 'ns_shield_plugins_allowed' ) && ns_shield_plugins_allowed() ? array( __( 'Open plugin control', 'netsensai-shield' ), '#nss-plugins' ) : $updates ),
        'php'   => array( __( 'Supported PHP', 'netsensai-shield' ), __( 'Whether this PHP version still gets security fixes. Your hosting provider can change the version.', 'netsensai-shield' ), $health ),
        'err'   => array( __( 'Hidden errors', 'netsensai-shield' ), __( 'Visitors do not see technical messages of the server.', 'netsensai-shield' ), $health ),
        'https' => array( 'HTTPS', __( 'Encrypts the connection with your site.', 'netsensai-shield' ), $health ),
    );
    foreach ( $own as $id => $text ) { $items[ $id ] = array( 'name' => $text[0], 'about' => $text[1], 'state' => $site[ $id ][0], 'label' => $site[ $id ][1], 'link' => $text[2] ); }
    return $items;
}

function ns_shield_start_assets( $hook ) {
    if ( 'settings_page_secure-options' !== $hook || ! current_user_can( 'manage_options' ) ) { return; }
    $url = plugin_dir_url( ns_shield_panel_file() ) . 'assets/';
    wp_enqueue_style( 'nss-start', $url . 'start.css', array( 'nss-panel' ), ns_shield_panel_asset_version( 'start.css' ) );
    wp_enqueue_script( 'nss-map', $url . 'protection-map.js', array(), ns_shield_panel_asset_version( 'protection-map.js' ), true );
    wp_enqueue_script( 'nss-start', $url . 'start.js', array( 'nss-panel', 'nss-map' ), ns_shield_panel_asset_version( 'start.js' ), true );
    wp_enqueue_script( 'nss-scenes', $url . 'option-scenes.js', array( 'nss-panel' ), ns_shield_panel_asset_version( 'option-scenes.js' ), true );
    $names = ns_shield_start_items(); $scenes = array(); foreach ( ns_shield_start_scenes() as $id => $words ) { $scenes[ $id ] = array( $names[ $id ]['name'], $words[0], $words[1] ); }
    wp_localize_script( 'nss-scenes', 'nssScenes', array( 'text' => array( 'without' => __( 'Without this option', 'netsensai-shield' ), 'with' => __( 'With this option', 'netsensai-shield' ), 'close' => __( 'Close', 'netsensai-shield' ) ), 'list' => $scenes ) );
    $attack = static function ( $name, $from, $to, $by, $help ) { return array( 'name' => $name, 'from' => $from, 'to' => $to, 'by' => $by, 'help' => $help ); };
    wp_localize_script( 'nss-start', 'nssStart', array(
        'ajax' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'ns_shield_start' ),
        'text' => array(
            'next' => __( 'Next', 'netsensai-shield' ), 'save' => __( 'Save and continue', 'netsensai-shield' ), 'saving' => __( 'Saving…', 'netsensai-shield' ), 'on' => __( 'On', 'netsensai-shield' ), 'off' => __( 'Off', 'netsensai-shield' ),
            'none' => __( 'No changes in this step.', 'netsensai-shield' ), 'changes' => __( 'Will be saved:', 'netsensai-shield' ), 'changed' => __( 'changed', 'netsensai-shield' ),
            'confirm' => __( 'Turning this off needs your password. Do it on the Protection tab.', 'netsensai-shield' ), 'invalid' => __( 'One of the fields on the Protection tab has a wrong value. Correct it there and save again.', 'netsensai-shield' ),
            'error' => __( 'The operation could not be confirmed. Refresh the page and try again.', 'netsensai-shield' ),
            'have' => __( 'I have this on', 'netsensai-shield' ), 'havenot' => __( 'I do not have it', 'netsensai-shield' ), 'mine' => __( 'According to you', 'netsensai-shield' ), 'check' => __( 'Check', 'netsensai-shield' ), 'missing' => __( 'Not detected', 'netsensai-shield' ), 'test' => __( 'Check now', 'netsensai-shield' ), 'testing' => __( 'Checking…', 'netsensai-shield' ), 'unclear' => __( 'The DNS service gave no clear answer. Try again later.', 'netsensai-shield' ),
            'go' => __( 'Go to this option', 'netsensai-shield' ), 'idle' => __( 'Choose any option to see what it protects against and where to turn it on.', 'netsensai-shield' ),
            'pause' => __( 'Stop the animation', 'netsensai-shield' ), 'play' => __( 'Resume the animation', 'netsensai-shield' ),
        ),
        'map' => array(
            'links' => array( 'top' => array( array( 'rate', 0, 'access' ), array( 'ddos', 0, 'leak' ), array( 'waf', 1, 'rules' ), array( 'bot', 2, 'origin' ), array( 'ts', 2, 'dnssec' ), array( 'proxy', 3, 'strict' ) ), 'bottom' => array( array( 0, 'backup' ), array( 0, 'wp' ), array( 1, 'plug' ), array( 2, 'php' ), array( 2, 'err' ), array( 3, 'https' ) ) ),
            'text' => array(
                /* translators: 1: kind of attack, 2: option that stops it */
                'stopped' => __( '%1$s. Stopped by: %2$s.', 'netsensai-shield' ),
                /* translators: 1: kind of attack, 2: option that would help */
                'through' => __( '%1$s. Nothing stopped it. This would help: %2$s.', 'netsensai-shield' ),
            ),
            'attacks' => array(
                $attack( __( 'Password guessing', 'netsensai-shield' ), 'rate', 'wp', array( 'rate', '2fa', 'limit' ), 'limit' ), $attack( __( 'Fake accounts', 'netsensai-shield' ), 'ts', 'php', array( 'ts', 'reg' ), 'reg' ),
                $attack( __( 'Flood of traffic', 'netsensai-shield' ), 'ddos', 'wp', array( 'ddos' ), 'ddos' ), $attack( __( 'Dashboard sign-in with a stolen password', 'netsensai-shield' ), 'rate', 'wp', array( 'access', '2fa' ), '2fa' ),
                $attack( __( 'Attack through XML-RPC', 'netsensai-shield' ), 'waf', 'plug', array( 'xmlrpc' ), 'xmlrpc' ), $attack( __( 'Your site shown inside a foreign page', 'netsensai-shield' ), 'proxy', 'https', array( 'head' ), 'head' ),
                $attack( __( 'Browsing folders', 'netsensai-shield' ), 'bot', 'err', array( 'dir' ), 'dir' ), $attack( __( 'Attack on a known hole', 'netsensai-shield' ), 'waf', 'plug', array( 'waf', 'plug' ), 'plug' ),
                $attack( __( 'Collecting user names', 'netsensai-shield' ), 'waf', 'plug', array( 'rest' ), 'rest' ),
            ),
            'visits' => array( array( 'from' => 'proxy', 'to' => 'https' ), array( 'from' => 'waf', 'to' => 'plug' ), array( 'from' => 'rate', 'to' => 'wp' ), array( 'from' => 'bot', 'to' => 'php' ), array( 'from' => 'ts', 'to' => 'err' ) ),
        ),
    ) );
}
add_action( 'admin_enqueue_scripts', 'ns_shield_start_assets', 20 );

/** One option on the map: a plain button, so its state is readable without the drawing. */
function ns_shield_start_chip( $id, array $item, $small, &$index ) {
    printf(
        '<button type="button" class="nss-map-chip" style="--i:%1$d" aria-pressed="false" data-map-id="%2$s" data-state="%3$s" data-label="%4$s" data-about="%5$s" data-step="%6$s" data-declare="%7$s" data-check="%13$s" data-link="%8$s" data-link-text="%9$s"><span class="nss-map-dot" aria-hidden="true"></span><span><b>%10$s</b><small%11$s>%4$s</small></span>%12$s</button>',
        (int) $index++, esc_attr( $id ), esc_attr( $item['state'] ), esc_html( $item['label'] ), esc_attr( $item['about'] ), esc_attr( $item['step'] ?? '' ), empty( $item['declare'] ) ? '' : '1',
        esc_url( $item['link'][1] ?? '' ), esc_attr( $item['link'][0] ?? '' ), esc_html( $item['name'] ), $small ? '' : ' class="screen-reader-text"', empty( $item['pro'] ) ? '' : '<span class="nss-map-pro">PRO</span>', empty( $item['check'] ) ? '' : '1'
    );
}

function ns_shield_start_map() {
    $items = ns_shield_start_items(); $index = 0; $shop = class_exists( 'WooCommerce' ); $mine = array( '2fa', 'limit', 'url', 'admin', 'rest', 'xmlrpc', 'app', 'author', 'reg', 'dir', 'editor', 'src', 'head', 'hsts', 'preload', 'csp' );
    $on = count( array_filter( $mine, static function ( $id ) use ( $items ) { return 'on' === $items[ $id ]['state']; } ) );
    $columns = array( __( 'Signing in', 'netsensai-shield' ) => array( '2fa', 'limit', 'url', 'admin' ), __( 'Access from outside', 'netsensai-shield' ) => array( 'rest', 'xmlrpc', 'app', 'author' ), __( 'Registration and files', 'netsensai-shield' ) => array( 'reg', 'dir', 'editor', 'src' ), __( 'Browser', 'netsensai-shield' ) => array( 'head', 'hsts', 'preload', 'csp' ) );
    ?>
    <div class="nss-map-wrap"><div class="nss-map" data-kind="<?php echo $shop ? 'shop' : 'site'; ?>">
        <ul class="nss-map-legend">
            <li data-state="on"><span class="nss-map-dot" aria-hidden="true"></span><?php esc_html_e( 'on', 'netsensai-shield' ); ?></li><li data-state="off"><span class="nss-map-dot" aria-hidden="true"></span><?php esc_html_e( 'off', 'netsensai-shield' ); ?></li><li data-state="ask"><span class="nss-map-dot" aria-hidden="true"></span><?php esc_html_e( 'not known', 'netsensai-shield' ); ?></li>
            <li><svg width="12" height="12" aria-hidden="true" focusable="false"><circle class="good" cx="6" cy="6" r="4.5"/></svg><?php esc_html_e( 'visitors', 'netsensai-shield' ); ?></li><li><svg width="12" height="12" aria-hidden="true" focusable="false"><rect class="bad" x="2" y="2" width="8" height="8" transform="rotate(45 6 6)"/></svg><?php esc_html_e( 'attack (example)', 'netsensai-shield' ); ?></li>
        </ul>
        <div class="nss-map-stage"><svg aria-hidden="true" focusable="false"></svg><div class="nss-map-net"><?php esc_html_e( 'Internet: customers and attacks', 'netsensai-shield' ); ?></div>
            <div class="nss-map-level nss-map-cf" style="--l:0"><header><h4><?php esc_html_e( 'Cloudflare® services', 'netsensai-shield' ); ?></h4></header>
                <div class="nss-map-row"><?php foreach ( array( 'rate', 'ddos', 'waf', 'bot', 'ts', 'proxy', 'access', 'leak', 'rules', 'origin', 'dnssec', 'strict' ) as $id ) { ns_shield_start_chip( $id, $items[ $id ], true, $index ); } ?></div></div>
            <div class="nss-map-level nss-map-shield" style="--l:1"><header><img src="<?php echo esc_url( plugin_dir_url( ns_shield_panel_file() ) . 'assets/ns_logo.png' ); ?>" width="26" height="26" alt=""><h4>Netsensai Shield</h4><span><?php /* translators: 1: number of options turned on, 2: number of all options */ echo esc_html( sprintf( __( '%1$d of %2$d options on', 'netsensai-shield' ), $on, count( $mine ) ) ); ?></span></header>
                <div class="nss-map-cols"><?php foreach ( $columns as $title => $ids ) : ?><div class="nss-map-col"><h5><?php echo esc_html( $title ); ?></h5><?php foreach ( $ids as $id ) { ns_shield_start_chip( $id, $items[ $id ], false, $index ); } ?></div><?php endforeach; ?></div></div>
            <div class="nss-map-level nss-map-site" style="--l:2"><header><?php if ( $shop ) : ?><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3 4h2.5l2.2 11h10l2.3-8H6.3"/><circle cx="9" cy="19.5" r="1"/><circle cx="16.5" cy="19.5" r="1"/></svg><?php endif; ?><h4><?php echo esc_html( $shop ? __( 'Your store', 'netsensai-shield' ) : __( 'Your site', 'netsensai-shield' ) ); ?></h4><span><?php echo esc_html( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ); ?></span></header>
                <div class="nss-map-row"><?php foreach ( array( 'backup', 'wp', 'plug', 'php', 'err', 'https' ) as $id ) { ns_shield_start_chip( $id, $items[ $id ], true, $index ); } ?></div></div>
        </div>
        <div class="nss-map-strip"><p data-map-text></p><button type="button" class="button button-primary" data-map-act hidden></button><button type="button" class="button" data-map-scene data-nss-scene="2fa" hidden><?php esc_html_e( 'See how it works', 'netsensai-shield' ); ?></button><a class="button" data-map-link href="#" hidden></a><button type="button" class="button" data-map-close hidden><?php esc_html_e( 'Close', 'netsensai-shield' ); ?></button><button type="button" class="button" data-map-pause aria-pressed="false"></button></div>
        <p class="nss-map-note"><?php esc_html_e( 'The map shows settings, not the result of a test. The moving points are examples, not your traffic.', 'netsensai-shield' ); ?> <?php esc_html_e( 'Cloudflare is a trademark and/or registered trademark of Cloudflare, Inc. in the United States and other jurisdictions. Netsensai Shield is an independent product; Cloudflare does not make, recommend or support it.', 'netsensai-shield' ); ?></p>
    </div></div>
    <?php
}

/** What Turnstile is, for someone who has never heard of it. Shown in the guide and above its switch on the Protection tab. */
function ns_shield_start_turnstile_text() {
    ?>
    <div class="nss-ts-what"><p><strong><?php esc_html_e( 'Turnstile is a free Cloudflare tool that checks whether a form is sent by a person or a bot.', 'netsensai-shield' ); ?></strong> <?php esc_html_e( 'It usually works by itself, without retyping letters or choosing pictures. In Shield it protects the registration form against fake accounts created in bulk.', 'netsensai-shield' ); ?></p>
    <p><?php esc_html_e( 'You need a free Cloudflare account and two keys. Your site does not have to go through Cloudflare. Turnstile sends visitor data to Cloudflare, so add it to your privacy policy.', 'netsensai-shield' ); ?></p></div>
    <?php
}

/** One switch of the guide. It has no name, so it is never sent; the script copies it to the real field on the Protection tab. */
function ns_shield_start_row( $option, $title, $about, $fields = array() ) {
    $advice = ns_shield_start_advice()[ $option ] ?? array( false, '' ); $id = 'nss-start-' . $option;
    ?>
    <div class="nss-start-row"><div class="nss-start-line"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $title ); ?></label><span class="nss-start-tag<?php echo $advice[0] ? ' is-good' : ''; ?>"><?php echo esc_html( $advice[0] ? __( 'Worth turning on', 'netsensai-shield' ) : __( 'Check first', 'netsensai-shield' ) ); ?></span>
        <span class="nss-toggle-control"><input class="nss-switch" type="checkbox" role="switch" id="<?php echo esc_attr( $id ); ?>" data-nss-mirror="<?php echo esc_attr( $option ); ?>"<?php echo $advice[0] ? ' data-nss-advised' : ''; ?> aria-describedby="<?php echo esc_attr( $id . '-about' ); ?>"><span class="nss-slider" aria-hidden="true"></span></span></div>
        <p id="<?php echo esc_attr( $id . '-about' ); ?>"><?php echo esc_html( $about ); ?><?php if ( '' !== $advice[1] ) : ?> <em><?php echo esc_html( $advice[1] ); ?></em><?php endif; ?></p>
        <?php ns_shield_start_scene_button( $option ); ?>
        <?php foreach ( $fields as $name => $field ) : ?><p class="nss-start-field" data-nss-with="<?php echo esc_attr( $option ); ?>"><label for="<?php echo esc_attr( 'nss-start-' . $name ); ?>"><?php echo esc_html( $field[0] ); ?></label><input type="<?php echo esc_attr( $field[1] ); ?>" id="<?php echo esc_attr( 'nss-start-' . $name ); ?>" data-nss-mirror="<?php echo esc_attr( $name ); ?>" maxlength="<?php echo (int) $field[2]; ?>" autocomplete="<?php echo 'password' === $field[1] ? 'new-password' : 'off'; ?>" spellcheck="false"></p><?php endforeach; ?>
        <p class="nss-start-warn" data-nss-warn role="alert" hidden></p>
    </div>
    <?php
}

function ns_shield_start_two_factor() {
    if ( ! function_exists( 'ns_shield_2fa_user_enabled' ) || ! function_exists( 'ns_shield_2fa_account_url' ) ) { return; }
    $on = ns_shield_2fa_user_enabled( get_current_user_id() ); $ready = ns_shield_2fa_engine_active() && 'none' !== ns_shield_2fa_key_source();
    ?>
    <div class="nss-start-row"><div class="nss-start-line"><strong><?php esc_html_e( 'Two-factor sign-in (2FA)', 'netsensai-shield' ); ?></strong><span class="nss-start-tag is-good"><?php echo esc_html( $on ? __( 'On', 'netsensai-shield' ) : __( 'Worth turning on', 'netsensai-shield' ) ); ?></span>
        <a class="button<?php echo $on ? '' : ' button-primary'; ?>" href="<?php echo esc_url( ns_shield_2fa_account_url() ); ?>"<?php echo $ready && ! $on ? ' data-nss-2fa-open aria-haspopup="dialog"' : ''; ?>><?php echo esc_html( $on ? __( 'Manage my 2FA', 'netsensai-shield' ) : __( 'Set up 2FA', 'netsensai-shield' ) ); ?></a></div>
        <p><?php echo esc_html( ns_shield_start_about()['2fa'] ); ?> <em><?php esc_html_e( 'Keep the backup codes in a safe place. This applies to your account.', 'netsensai-shield' ); ?></em></p><?php ns_shield_start_scene_button( '2fa' ); ?></div>
    <?php
}

/** The steps this edition has: id => name, heading, introduction. */
function ns_shield_start_steps() {
    $steps = array(); $pro = ns_shield_panel_pro();
    if ( $pro ) { $steps['license'] = array( __( 'License', 'netsensai-shield' ), __( 'Start with the license', 'netsensai-shield' ), __( 'The license opens the PRO settings and updates. You will find the key in the message sent after the purchase.', 'netsensai-shield' ) ); }
    $steps['access'] = array( __( 'Signing in', 'netsensai-shield' ), __( 'Protect signing in', 'netsensai-shield' ), __( 'Most attacks begin with guessing the password. Two-factor sign-in and the limit of failed attempts help the most.', 'netsensai-shield' ) );
    $steps['wordpress'] = array( 'WordPress', __( 'Close unnecessary entrances to WordPress', 'netsensai-shield' ), __( 'WordPress has interfaces that many sites do not need. Leave on only what you use.', 'netsensai-shield' ) );
    $steps['server'] = array( __( 'Server and browser', 'netsensai-shield' ), __( 'Set rules for the server and the browser', 'netsensai-shield' ), __( 'These options do not change the look of the site, but some need a check after saving.', 'netsensai-shield' ) );
    if ( $pro && function_exists( 'ns_shield_reg_defaults' ) ) { $steps['registration'] = array( __( 'Registration', 'netsensai-shield' ), __( 'Stop fake accounts', 'netsensai-shield' ), __( 'Useful when customers can create accounts on the site or in the store. Otherwise skip this step.', 'netsensai-shield' ) ); }
    $steps['map'] = array( __( 'Protection map', 'netsensai-shield' ), '', '' );
    return $steps;
}

function ns_shield_start_step_body( $step ) {
    $locked = ns_shield_panel_locked();
    if ( 'license' === $step ) { if ( function_exists( 'ns_shield_license_start_step' ) ) { ns_shield_license_start_step(); } return; }
    if ( $locked ) { echo '<div class="nss-start-locked"><p>' . esc_html__( 'This step opens after the license is activated. Protection that already works stays on.', 'netsensai-shield' ) . '</p><button type="button" class="button button-primary" data-nss-goto="license">' . esc_html__( 'Activate license', 'netsensai-shield' ) . '</button></div>'; return; }
    $about = ns_shield_start_about(); $ids = array_flip( ns_shield_start_options() ); $ids['ns_shield_legacy_hsts_active'] = 'hsts';
    $extra = array( 'ns_shield_login_url_enabled' => array( 'ns_shield_login_url' => array( __( 'Login address suffix', 'netsensai-shield' ), 'text', 64 ) ), 'ns_shield_default_admin' => array( 'ns_shield_new_admin_login' => array( /* translators: %s: current username */ sprintf( __( 'New username for the account %s', 'netsensai-shield' ), ns_shield_admin_target()->user_login ), 'text', 60 ) ) );
    echo '<div class="nss-start-rows">';
    if ( 'access' === $step ) { ns_shield_start_two_factor(); }
    $group = ns_shield_panel_groups()[ array( 'access' => 0, 'wordpress' => 1, 'server' => 2, 'registration' => 0 )[ $step ] ][1];
    if ( 'access' === $step ) { usort( $group, static function ( $a, $b ) { return ( 'ns_shield_login_limit' === $b[0] ) <=> ( 'ns_shield_login_limit' === $a[0] ); } ); }
    foreach ( $group as $item ) {
        if ( ( 'ns_shield_reg_enabled' === $item[0] ) !== ( 'registration' === $step ) ) { continue; }
        ns_shield_start_row( $item[0], $item[1], isset( $ids[ $item[0] ] ) ? $about[ $ids[ $item[0] ] ] : $item[2], $extra[ $item[0] ] ?? array() );
    }
    if ( 'registration' === $step ) {
        ns_shield_start_row( 'ns_shield_reg_ts', __( 'Cloudflare Turnstile', 'netsensai-shield' ), __( 'An additional check for the registration form. It works only together with registration protection.', 'netsensai-shield' ), array( 'ns_shield_reg_ts_site' => array( __( 'Turnstile site key', 'netsensai-shield' ), 'text', 100 ), 'ns_shield_reg_ts_secret' => array( __( 'Turnstile secret key', 'netsensai-shield' ), 'password', 100 ) ) );
        echo '<div class="nss-start-wide">'; ns_shield_start_turnstile_text(); echo '<p><button type="button" class="button" data-nss-tsg-open aria-haspopup="dialog" hidden>' . esc_html__( 'How to get the Turnstile keys', 'netsensai-shield' ) . '</button></p></div>';
    }
    echo '</div>';
}

function ns_shield_start_render() {
    $steps = ns_shield_start_steps(); $names = array_keys( $steps ); $licensed = ns_shield_panel_pro() && ! ns_shield_panel_locked();
    $first = ns_shield_start_state()['done'] ? 'map' : ( $licensed ? 'access' : $names[0] );
    ?>
    <section id="nss-start" class="nss-card nss-section nss-tabpanel<?php echo ns_shield_start_first() ? ' nss-tab-active' : ''; ?>" role="tabpanel" aria-labelledby="nss-tab-start" data-step="<?php echo esc_attr( $first ); ?>" data-licensed="<?php echo $licensed ? '1' : ''; ?>">
        <h2 class="screen-reader-text"><?php esc_html_e( 'First steps', 'netsensai-shield' ); ?></h2>
        <ol class="nss-start-steps"><?php foreach ( $names as $n => $id ) : ?><li><button type="button" data-nss-goto="<?php echo esc_attr( $id ); ?>"<?php echo $id === $first ? ' aria-current="step"' : ''; ?>><span aria-hidden="true"><?php echo 'license' === $id && $licensed ? '&#10003;' : (int) $n + 1; ?></span><?php echo esc_html( $steps[ $id ][0] ); ?></button></li><?php endforeach; ?></ol>
        <div class="nss-start-body">
        <?php foreach ( $steps as $id => $step ) : ?>
            <div class="nss-start-step<?php echo $id === $first ? ' is-current' : ''; ?>" data-nss-step-id="<?php echo esc_attr( $id ); ?>"<?php echo 'license' === $id ? ' data-nss-license' : ''; ?>>
            <?php if ( 'map' === $id ) { ns_shield_start_map(); } else { ?>
                <h3 tabindex="-1"><?php echo esc_html( $step[1] ); ?></h3><p class="nss-muted"><?php echo esc_html( $step[2] ); ?></p>
                <?php ns_shield_start_step_body( $id ); ?>
            <?php } ?>
            </div>
        <?php endforeach; ?>
        </div>
        <div class="nss-start-foot"><button type="button" class="button" data-nss-back><?php esc_html_e( 'Back', 'netsensai-shield' ); ?></button><p data-nss-changes role="status" aria-live="polite"></p><button type="button" class="nss-start-link" data-nss-goto="map"><?php esc_html_e( 'Skip to the map', 'netsensai-shield' ); ?></button><button type="button" class="button" data-nss-advise><?php esc_html_e( 'Select recommended', 'netsensai-shield' ); ?></button><button type="button" class="button button-primary" data-nss-next><?php esc_html_e( 'Next', 'netsensai-shield' ); ?></button></div>
    </section>
    <?php
}
