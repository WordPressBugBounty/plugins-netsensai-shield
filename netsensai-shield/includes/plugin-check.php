<?php
/**
 * "Plugins" tab: which plugins are out of date, no longer developed, withdrawn from WordPress.org or without a known source of updates.
 * Two sources. The updates WordPress already found by itself (site transient update_plugins) are read on every view and cost nothing.
 * The date of the last version and a closure come from the public WordPress.org directory: one request per plugin, only after "Check now"
 * or once a day when the administrator turned that on. A view never sends a request. Nothing here updates, turns off or deletes a plugin.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'NS_SHIELD_PLUGINS_OLD', 730 * DAY_IN_SECONDS ); // No new version for two years.
define( 'NS_SHIELD_PLUGINS_BATCH', 5 );

/** On a network the list belongs to the network administrator. Not update_plugins: DISALLOW_FILE_MODS takes that one away, and such a site needs the list as well. */
function ns_shield_plugins_allowed( $user_id = 0 ) {
    $cap = is_multisite() ? 'manage_network_plugins' : 'activate_plugins'; $user_id = $user_id ? (int) $user_id : get_current_user_id();
    return user_can( $user_id, 'manage_options' ) && user_can( $user_id, $cap );
}

/** Stored: answers per plugin file, since when an update waits, daily check on or off, time of the last full check, queue of the check, what was already reported. */
function ns_shield_plugins_state() {
    $state = get_option( 'ns_shield_plugin_check', array() ); $state = is_array( $state ) ? $state : array(); $clean = array();
    foreach ( array( 'known', 'since', 'queue', 'told' ) as $key ) { $clean[ $key ] = isset( $state[ $key ] ) && is_array( $state[ $key ] ) ? $state[ $key ] : array(); }
    return $clean + array( 'daily' => ! empty( $state['daily'] ), 'run' => (int) ( $state['run'] ?? 0 ) );
}
function ns_shield_plugins_save( array $state ) { update_option( 'ns_shield_plugin_check', $state, false ); }

function ns_shield_plugins_installed() {
    if ( ! function_exists( 'get_plugins' ) ) { require_once ABSPATH . 'wp-admin/includes/plugin.php'; }
    return get_plugins();
}

/** What WordPress knows about updates: plugin file => entry, with 'waiting' telling an update from "no update". Null when WordPress has not checked yet. */
function ns_shield_plugins_updates( $found = null ) {
    $found = null === $found ? get_site_transient( 'update_plugins' ) : $found;
    if ( ! is_object( $found ) || ! isset( $found->response ) ) { return null; }
    $list = array(); $installed = ns_shield_plugins_installed();
    foreach ( array( 'no_update' => false, 'response' => true ) as $part => $waiting ) {
        foreach ( (array) ( $found->$part ?? array() ) as $file => $entry ) {
            $entry = (array) $entry;
            // An update this WordPress or PHP is too old for is listed under no_update. The plugin is behind all the same.
            $behind = isset( $installed[ $file ], $entry['new_version'] ) && version_compare( (string) $installed[ $file ]['Version'], (string) $entry['new_version'], '<' );
            $list[ $file ] = array( 'waiting' => $waiting || $behind ) + $entry;
        }
    }
    return $list;
}

/** Folder name in the WordPress.org directory, or '' when the plugin declares or uses another source of updates. */
function ns_shield_plugins_slug( $file, array $plugin, $entry ) {
    $slug = '';
    if ( is_array( $entry ) ) {
        if ( 0 === strpos( (string) ( $entry['id'] ?? '' ), 'w.org/plugins/' ) ) { $slug = substr( (string) $entry['id'], 14 ); }
    } else {
        $host = (string) wp_parse_url( (string) ( $plugin['UpdateURI'] ?? '' ), PHP_URL_HOST );
        if ( '' === trim( (string) ( $plugin['UpdateURI'] ?? '' ) ) || in_array( $host, array( 'wordpress.org', 'w.org' ), true ) ) { $slug = false === strpos( $file, '/' ) ? basename( $file, '.php' ) : dirname( $file ); }
    }
    return preg_match( '/^[A-Za-z0-9._-]{1,200}$/D', $slug ) ? $slug : '';
}

/** A folder name can repeat by chance. A plugin WordPress.org did not report itself counts as the one from the directory only when the names agree. */
function ns_shield_plugins_same_name( $one, $two ) {
    list( $one, $two ) = array_map( static function ( $name ) { return preg_replace( '/[^\p{L}\p{N}]+/u', '', mb_strtolower( html_entity_decode( wp_strip_all_tags( (string) $name ), ENT_QUOTES, 'UTF-8' ), 'UTF-8' ) ); }, array( $one, $two ) );
    if ( strlen( (string) $one ) < 4 || strlen( (string) $two ) < 4 ) { return $one === $two && '' !== (string) $one; }
    return false !== strpos( $one, $two ) || false !== strpos( $two, $one );
}

/** Is it the plugin from the directory? The name, the author or the home page has to agree: a plugin may have been renamed there. */
function ns_shield_plugins_same( array $plugin, array $known ) {
    if ( ns_shield_plugins_same_name( $plugin['Name'], $known['name'] ) ) { return true; }
    if ( ! empty( $known['author'] ) && ns_shield_plugins_same_name( $plugin['Author'] ?? '', $known['author'] ) ) { return true; }
    $host = strtolower( (string) wp_parse_url( (string) ( $plugin['PluginURI'] ?? '' ), PHP_URL_HOST ) );
    return '' !== $host && ! in_array( $host, array( 'wordpress.org', 'github.com' ), true ) && $host === ( $known['home'] ?? '' );
}

/** One question to the directory. Array: found (open, closed, none), name, author, home, updated, closed, security. Null when there is no usable answer. */
function ns_shield_plugins_ask( $slug ) {
    $fields = array_fill_keys( array( 'sections', 'versions', 'reviews', 'contributors', 'tags', 'banners', 'icons', 'screenshots', 'ratings', 'compatibility' ), 0 );
    $url = 'https://api.wordpress.org/plugins/info/1.2/?' . http_build_query( array( 'action' => 'plugin_information', 'request' => array( 'slug' => $slug, 'fields' => $fields ) ), '', '&' );
    // The site address, which WordPress puts into its user agent, is not needed for this question.
    $reply = wp_safe_remote_get( $url, array( 'timeout' => 6, 'redirection' => 2, 'limit_response_size' => 512 * KB_IN_BYTES, 'user-agent' => 'NETSENSAI Shield' ) );
    if ( is_wp_error( $reply ) ) { return null; }
    $code = (int) wp_remote_retrieve_response_code( $reply ); $data = json_decode( wp_remote_retrieve_body( $reply ), true );
    if ( ! is_array( $data ) ) { return null; }
    $name = is_string( $data['name'] ?? null ) ? sanitize_text_field( $data['name'] ) : '';
    if ( 404 === $code && ! empty( $data['closed'] ) ) {
        $date = is_string( $data['closed_date'] ?? null ) ? (int) strtotime( $data['closed_date'] . ' 12:00 UTC' ) : 0;
        return array( 'found' => 'closed', 'name' => $name, 'updated' => 0, 'closed' => $date, 'security' => 'security-issue' === ( $data['reason'] ?? '' ) );
    }
    if ( 404 === $code && 'Plugin not found.' === ( $data['error'] ?? '' ) ) { return array( 'found' => 'none', 'name' => '', 'updated' => 0, 'closed' => 0, 'security' => false ); }
    if ( 200 !== $code || '' === $name || ! is_string( $data['last_updated'] ?? null ) ) { return null; }
    $author = is_string( $data['author'] ?? null ) ? sanitize_text_field( $data['author'] ) : ''; $home = is_string( $data['homepage'] ?? null ) ? strtolower( (string) wp_parse_url( $data['homepage'], PHP_URL_HOST ) ) : '';
    return array( 'found' => 'open', 'name' => $name, 'author' => $author, 'home' => $home, 'updated' => (int) strtotime( $data['last_updated'] ), 'closed' => 0, 'security' => false );
}

/** Verdict for one plugin. Pure: everything it needs comes in. $entry: null = WordPress has no list yet, false = the list does not mention this plugin. */
function ns_shield_plugins_judge( array $plugin, $slug, $entry, $known, $now ) {
    $waiting = is_array( $entry ) && ! empty( $entry['waiting'] ); $listed = is_array( $entry ) && '' !== $slug;
    $known = is_array( $known ) && ( $known['slug'] ?? '' ) === $slug ? $known : null;
    if ( $known && 'none' !== $known['found'] && ! ns_shield_plugins_same( $plugin, $known ) ) {
        if ( $listed ) { return 'clash'; } // WordPress goes by the folder name alone and would replace this plugin with the other one.
        $known = array( 'found' => 'none' ) + $known;
    }
    $found = $known['found'] ?? ''; $old = 'open' === $found && $known['updated'] > 0 && $now - $known['updated'] > NS_SHIELD_PLUGINS_OLD;
    if ( 'closed' === $found ) { return 'closed'; }
    if ( $waiting ) { return $old ? 'update_old' : 'update'; }
    if ( $old ) { return 'old'; }
    if ( '' === $slug ) { return 'own'; }
    if ( '' === $found || null === $entry ) { return 'unknown'; }
    return 'none' === $found ? 'nosource' : 'ok';
}

/** Every installed plugin with its verdict, the worst first. */
function ns_shield_plugins_list() {
    $updates = ns_shield_plugins_updates(); $state = ns_shield_plugins_state(); $rows = array(); $now = time();
    $rank = array_flip( array( 'clash', 'closed', 'update_old', 'update', 'old', 'nosource', 'unknown', 'own', 'ok' ) );
    foreach ( ns_shield_plugins_installed() as $file => $plugin ) {
        $entry = null === $updates ? null : ( $updates[ $file ] ?? false ); $slug = ns_shield_plugins_slug( $file, $plugin, $entry );
        $known = isset( $state['known'][ $file ] ) && is_array( $state['known'][ $file ] ) ? $state['known'][ $file ] : null;
        $rows[ $file ] = array(
            'name' => (string) $plugin['Name'], 'version' => (string) $plugin['Version'], 'slug' => $slug, 'active' => is_plugin_active( $file ),
            'verdict' => ns_shield_plugins_judge( $plugin, $slug, $entry, $known, $now ), 'known' => $known, 'new' => is_array( $entry ) ? (string) ( $entry['new_version'] ?? '' ) : '',
            'wp' => is_array( $entry ) ? (string) ( $entry['requires'] ?? '' ) : '', 'php' => is_array( $entry ) ? (string) ( $entry['requires_php'] ?? '' ) : '', 'since' => (int) ( $state['since'][ $file ] ?? 0 ),
        );
    }
    uasort( $rows, static function ( $a, $b ) use ( $rank ) { return array( $rank[ $a['verdict'] ], $a['active'] ? 0 : 1, strtolower( $a['name'] ) ) <=> array( $rank[ $b['verdict'] ], $b['active'] ? 0 : 1, strtolower( $b['name'] ) ); } );
    return $rows;
}

function ns_shield_plugins_is_bad( $verdict ) { return in_array( $verdict, array( 'clash', 'closed', 'update_old', 'update', 'old' ), true ); }

/** For the map: withdrawn, no longer developed or mistaken for another plugin. Waiting updates are counted there separately. */
function ns_shield_plugins_abandoned() {
    return count( array_filter( ns_shield_plugins_list(), static function ( $row ) { return in_array( $row['verdict'], array( 'clash', 'closed', 'update_old', 'old' ), true ); } ) );
}

/** Runs at every check and when the tab is shown; it only reads what WordPress found. Remembers since when a plugin has been behind. A newer version of the same update does not restart the count. */
function ns_shield_plugins_note_waiting( $found ) {
    if ( ! is_object( $found ) || ! isset( $found->response ) ) { return; }
    $state = ns_shield_plugins_state(); $since = array();
    foreach ( array_keys( array_filter( ns_shield_plugins_updates( $found ), static function ( $entry ) { return $entry['waiting']; } ) ) as $file ) { $since[ $file ] = (int) ( $state['since'][ $file ] ?? 0 ) ? (int) $state['since'][ $file ] : time(); }
    if ( $since !== $state['since'] ) { $state['since'] = $since; ns_shield_plugins_save( $state ); }
}

/** Asks WordPress to look for updates now. When the servers do not answer, the previous result comes back instead of an empty list. */
function ns_shield_plugins_refresh() {
    $before = get_site_transient( 'update_plugins' );
    wp_clean_plugins_cache( true ); wp_update_plugins();
    if ( null !== ns_shield_plugins_updates() ) { return true; }
    if ( is_object( $before ) && isset( $before->response ) ) { set_site_transient( 'update_plugins', $before ); }
    return false;
}

/** Starts a check: forgets removed plugins and queues those the directory may know, the longest unasked first. */
function ns_shield_plugins_begin() {
    ns_shield_plugins_note_waiting( get_site_transient( 'update_plugins' ) );
    $updates = ns_shield_plugins_updates(); $installed = ns_shield_plugins_installed(); $state = ns_shield_plugins_state(); $queue = array();
    $state['known'] = array_intersect_key( $state['known'], $installed );
    foreach ( $installed as $file => $plugin ) {
        if ( '' !== ns_shield_plugins_slug( $file, $plugin, null === $updates ? null : ( $updates[ $file ] ?? false ) ) ) { $queue[ $file ] = (int) ( $state['known'][ $file ]['at'] ?? 0 ); }
    }
    asort( $queue ); $state['queue'] = array_keys( $queue ); ns_shield_plugins_save( $state );
    return count( $state['queue'] );
}

/** Asks about the next plugins of the queue. Returns how many are left and how many got no answer; an earlier answer stays then. */
function ns_shield_plugins_step( $limit, $seconds ) {
    $updates = ns_shield_plugins_updates(); $installed = ns_shield_plugins_installed(); $queue = ns_shield_plugins_state()['queue']; $answers = array(); $taken = 0; $failed = 0; $end = microtime( true ) + $seconds;
    foreach ( $queue as $file ) {
        if ( $taken >= $limit || microtime( true ) > $end ) { break; }
        $taken++;
        if ( ! is_string( $file ) || ! isset( $installed[ $file ] ) ) { continue; }
        $slug = ns_shield_plugins_slug( $file, $installed[ $file ], null === $updates ? null : ( $updates[ $file ] ?? false ) );
        if ( '' === $slug ) { continue; }
        $answer = ns_shield_plugins_ask( $slug );
        if ( null === $answer ) { $failed++; if ( $failed > 1 ) { break; } continue; } // Two silences in a row: the directory is not reachable now.
        $answers[ $file ] = $answer + array( 'slug' => $slug, 'at' => time() );
    }
    $state = ns_shield_plugins_state(); // Read again: the questions took time, and the switch may have been used meanwhile.
    $state['known'] = array_merge( $state['known'], $answers ); $state['queue'] = $failed > 1 ? array() : array_slice( $queue, $taken );
    if ( ! $state['queue'] && ! $failed ) { $state['run'] = time(); }
    ns_shield_plugins_save( $state );
    return array( count( $state['queue'] ), $failed );
}

/** Once a day, only when turned on. WordPress looks for updates by its own schedule, so nothing is forced here. */
function ns_shield_plugins_daily() {
    if ( ! ns_shield_plugins_state()['daily'] ) { wp_clear_scheduled_hook( 'ns_shield_plugins_daily' ); return; }
    ns_shield_plugins_begin(); ns_shield_plugins_step( 60, 25 ); ns_shield_plugins_report();
}
add_action( 'ns_shield_plugins_daily', 'ns_shield_plugins_daily' );

/** A bell entry for the administrators, once per plugin and verdict: withdrawn, no longer developed, or an update waiting for more than a week. */
function ns_shield_plugins_report() {
    $state = ns_shield_plugins_state(); $now = array(); $fresh = array();
    foreach ( ns_shield_plugins_list() as $file => $row ) {
        if ( ! ns_shield_plugins_is_bad( $row['verdict'] ) || ( 'update' === $row['verdict'] && time() - ( $row['since'] ? $row['since'] : time() ) < WEEK_IN_SECONDS ) ) { continue; }
        $now[ $file ] = $row['verdict'];
        if ( ( $state['told'][ $file ] ?? '' ) !== $row['verdict'] ) { $fresh[] = $row['name']; }
    }
    if ( $now !== $state['told'] ) { $state['told'] = $now; ns_shield_plugins_save( $state ); }
    if ( ! $fresh ) { return; }
    foreach ( get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'number' => 10 ) ) as $id ) {
        if ( ns_shield_plugins_allowed( (int) $id ) ) { ns_shield_notify_add( 'plugins_attention', array( 'plugins' => array_slice( $fresh, 0, 5 ), 'count' => count( $fresh ) ), (int) $id ); }
    }
}

function ns_shield_plugins_ajax() {
    if ( ! ns_shield_plugins_allowed() || ! check_ajax_referer( 'ns_shield_plugins', 'nonce', false ) ) { wp_send_json_error( null, 403 ); }
    $op = isset( $_POST['op'] ) && is_string( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
    if ( 'daily' === $op ) {
        $state = ns_shield_plugins_state(); $state['daily'] = isset( $_POST['on'] ) && '1' === $_POST['on']; ns_shield_plugins_save( $state );
        wp_clear_scheduled_hook( 'ns_shield_plugins_daily' );
        if ( $state['daily'] ) { wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'ns_shield_plugins_daily' ); }
        wp_send_json_success();
    }
    $failed = 0;
    if ( 'begin' === $op ) { $failed = ns_shield_plugins_refresh() ? 0 : 1; $left = ns_shield_plugins_begin(); }
    elseif ( 'step' === $op ) { list( $left, $failed ) = ns_shield_plugins_step( NS_SHIELD_PLUGINS_BATCH, 12 ); }
    else { wp_send_json_error( null, 400 ); }
    ob_start(); ns_shield_plugins_table(); $html = ob_get_clean();
    wp_send_json_success( array( 'left' => $left, 'failed' => $failed, 'html' => $html ) );
}
add_action( 'wp_ajax_ns_shield_plugins', 'ns_shield_plugins_ajax' );

function ns_shield_plugins_assets( $hook ) {
    if ( 'settings_page_secure-options' !== $hook || ! ns_shield_plugins_allowed() ) { return; }
    $url = plugin_dir_url( ns_shield_panel_file() ) . 'assets/';
    wp_enqueue_style( 'nss-plugins', $url . 'plugin-check.css', array( 'nss-panel' ), ns_shield_panel_asset_version( 'plugin-check.css' ) );
    wp_enqueue_script( 'nss-plugins', $url . 'plugin-check.js', array( 'nss-panel' ), ns_shield_panel_asset_version( 'plugin-check.js' ), true );
    wp_localize_script( 'nss-plugins', 'nssPlugins', array(
        'ajax' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'ns_shield_plugins' ),
        'looking' => __( 'Looking for updates…', 'netsensai-shield' ),
        /* translators: 1: number of plugins already checked, 2: number of plugins to check */
        'asking' => __( 'Checking plugins: %1$d of %2$d', 'netsensai-shield' ),
        'done' => __( 'The check is finished.', 'netsensai-shield' ),
        'partly' => __( 'WordPress.org did not answer every question. The earlier results stay. Try again later.', 'netsensai-shield' ),
        'error' => __( 'The operation could not be confirmed. Refresh the page and try again.', 'netsensai-shield' ),
        'daily_on' => __( 'The daily check is on.', 'netsensai-shield' ), 'daily_off' => __( 'The daily check is off.', 'netsensai-shield' ),
    ) );
}
add_action( 'admin_enqueue_scripts', 'ns_shield_plugins_assets', 20 );

/** Verdict => tone, short name. */
function ns_shield_plugins_words( $verdict ) {
    $words = array(
        'clash'      => array( 'bad', __( 'Do not update', 'netsensai-shield' ) ),
        'closed'     => array( 'bad', __( 'Withdrawn', 'netsensai-shield' ) ),
        'update_old' => array( 'warn', __( 'Update waiting', 'netsensai-shield' ) ),
        'update'     => array( 'warn', __( 'Update waiting', 'netsensai-shield' ) ),
        'old'        => array( 'warn', __( 'No longer developed', 'netsensai-shield' ) ),
        'nosource'   => array( 'ask', __( 'Unknown update source', 'netsensai-shield' ) ),
        'unknown'    => array( 'ask', __( 'Not checked yet', 'netsensai-shield' ) ),
        'own'        => array( 'good', __( 'Updates from its author', 'netsensai-shield' ) ),
        'ok'         => array( 'good', __( 'Fine', 'netsensai-shield' ) ),
    );
    return $words[ $verdict ];
}

/** What the verdict means and what to do about it. */
function ns_shield_plugins_advice( array $row ) {
    $known = $row['known']; $text = array(); $verdict = $row['verdict'];
    /* translators: %s: name of another plugin */
    if ( 'clash' === $verdict ) { $text[] = sprintf( __( 'WordPress.org has a different plugin under the same folder name: %s. An update would replace yours with it. Rename the folder of your plugin, or ask its author.', 'netsensai-shield' ), $known['name'] ); }
    if ( 'closed' === $verdict ) {
        $date = $known['closed'] ? ns_shield_date( 'd.m.Y', $known['closed'] ) : '';
        /* translators: %s: date */
        if ( $known['security'] ) { $text[] = '' !== $date ? sprintf( __( 'WordPress.org closed this plugin on %s because of a security problem.', 'netsensai-shield' ), $date ) : __( 'WordPress.org closed this plugin because of a security problem.', 'netsensai-shield' ); }
        /* translators: %s: date */
        else { $text[] = '' !== $date ? sprintf( __( 'WordPress.org closed this plugin on %s.', 'netsensai-shield' ), $date ) : __( 'WordPress.org closed this plugin.', 'netsensai-shield' ); }
        $text[] = __( 'It gets no fixes from there. Remove it and choose a replacement.', 'netsensai-shield' );
    }
    if ( 'update' === $verdict || 'update_old' === $verdict ) {
        /* translators: %s: version number */
        if ( '' !== $row['new'] ) { $text[] = sprintf( __( 'Version %s is available.', 'netsensai-shield' ), $row['new'] ); }
        $days = $row['since'] ? (int) floor( ( time() - $row['since'] ) / DAY_IN_SECONDS ) : 0;
        /* translators: %d: number of days */
        if ( $days > 0 ) { $text[] = sprintf( _n( 'It has been waiting for %d day.', 'It has been waiting for %d days.', $days, 'netsensai-shield' ), $days ); }
        /* translators: %s: WordPress version number */
        if ( '' !== $row['wp'] && version_compare( get_bloginfo( 'version' ), $row['wp'], '<' ) ) { $text[] = sprintf( __( 'It needs WordPress %s or newer. Update WordPress first.', 'netsensai-shield' ), $row['wp'] ); }
        /* translators: %s: PHP version number */
        if ( '' !== $row['php'] && version_compare( PHP_VERSION, $row['php'], '<' ) ) { $text[] = sprintf( __( 'It needs PHP %s or newer. Your hosting provider can change the version.', 'netsensai-shield' ), $row['php'] ); }
    }
    if ( 'old' === $verdict || 'update_old' === $verdict ) {
        /* translators: %s: date */
        $text[] = sprintf( __( 'Its last version is from %s, so nobody may be fixing holes. Consider a replacement that is still developed.', 'netsensai-shield' ), ns_shield_date( 'd.m.Y', $known['updated'] ) );
    }
    if ( 'nosource' === $verdict ) { $text[] = __( 'It is not in the WordPress.org directory and reports no other source of updates. Ask its author how you will get fixes.', 'netsensai-shield' ); }
    if ( 'unknown' === $verdict ) { $text[] = __( 'Choose Check now to ask WordPress.org about it.', 'netsensai-shield' ); }
    if ( 'own' === $verdict ) { $text[] = __( 'It does not use WordPress.org, so its age cannot be checked here.', 'netsensai-shield' ); }
    /* translators: %s: date */
    if ( 'ok' === $verdict ) { $text[] = $known['updated'] ? sprintf( __( 'Up to date. Its last version is from %s.', 'netsensai-shield' ), ns_shield_date( 'd.m.Y', $known['updated'] ) ) : __( 'Up to date.', 'netsensai-shield' ); }
    if ( ! $row['active'] && 'closed' !== $verdict ) { $text[] = __( 'It is turned off, but its files are still on the server. Remove it if you do not need it.', 'netsensai-shield' ); }
    return implode( ' ', $text );
}

/** Summary and list. The script replaces this part during a check; without the script it is a plain list. */
function ns_shield_plugins_table() {
    $found = get_site_transient( 'update_plugins' ); ns_shield_plugins_note_waiting( $found ); $rows = ns_shield_plugins_list(); $state = ns_shield_plugins_state(); $looked = is_object( $found ) ? (int) ( $found->last_checked ?? 0 ) : 0;
    $count = static function ( $test ) use ( $rows ) { return count( array_filter( $rows, $test ) ); };
    $filters = array(
        'all'    => array( '', __( 'All', 'netsensai-shield' ), count( $rows ) ),
        'bad'    => array( 'bad', __( 'Need attention', 'netsensai-shield' ), $count( static function ( $row ) { return ns_shield_plugins_is_bad( $row['verdict'] ); } ) ),
        'ask'    => array( 'ask', __( 'Not known', 'netsensai-shield' ), $count( static function ( $row ) { return 'ask' === ns_shield_plugins_words( $row['verdict'] )[0]; } ) ),
        'idle'   => array( '', __( 'Turned off', 'netsensai-shield' ), $count( static function ( $row ) { return ! $row['active']; } ) ),
    );
    ?>
    <div class="nss-plug-filters" role="group" aria-label="<?php esc_attr_e( 'Show plugins', 'netsensai-shield' ); ?>"><?php foreach ( $filters as $id => $filter ) { printf( '<button type="button" data-nss-plug-filter="%1$s" aria-pressed="%2$s" data-tone="%3$s"%6$s>%4$s <b>%5$d</b></button>', esc_attr( $id ), 'all' === $id ? 'true' : 'false', esc_attr( $filter[2] ? $filter[0] : '' ), esc_html( $filter[1] ), (int) $filter[2], $filter[2] ? '' : ' disabled' ); } ?></div>
    <p class="nss-muted nss-plug-times"><?php
        /* translators: %s: date and time */
        echo esc_html( $looked ? sprintf( __( 'WordPress last looked for updates: %s.', 'netsensai-shield' ), ns_shield_date( 'd.m.Y H:i', $looked ) ) : __( 'WordPress has not looked for updates yet.', 'netsensai-shield' ) ); echo ' ';
        /* translators: %s: date and time */
        echo esc_html( $state['run'] ? sprintf( __( 'Full check: %s.', 'netsensai-shield' ), ns_shield_date( 'd.m.Y H:i', $state['run'] ) ) : __( 'There has been no full check yet.', 'netsensai-shield' ) );
    ?></p>
    <?php if ( $looked && time() - $looked > 3 * DAY_IN_SECONDS ) : ?><p class="nss-plug-late"><?php esc_html_e( 'WordPress should look for updates twice a day, but it has not done so for over 3 days. Its scheduled tasks may not be working.', 'netsensai-shield' ); ?></p><?php endif; ?>
    <ul class="nss-plug-list">
        <?php foreach ( $rows as $row ) : $words = ns_shield_plugins_words( $row['verdict'] ); $waiting = 0 === strpos( $row['verdict'], 'update' ); ?>
        <li data-tone="<?php echo esc_attr( $words[0] ); ?>" data-nss-plug="<?php echo esc_attr( trim( ( ns_shield_plugins_is_bad( $row['verdict'] ) ? 'bad ' : '' ) . ( 'ask' === $words[0] ? 'ask ' : '' ) . ( $row['active'] ? '' : 'idle' ) ) ); ?>">
            <div class="nss-plug-name"><strong><?php echo esc_html( $row['name'] ); ?></strong><span><?php echo esc_html( $row['version'] ); ?><?php if ( ! $row['active'] ) : ?> · <?php esc_html_e( 'turned off', 'netsensai-shield' ); ?><?php endif; ?></span></div>
            <span class="nss-plug-tag"><?php echo esc_html( $words[1] ); ?></span>
            <p><?php echo esc_html( ns_shield_plugins_advice( $row ) ); ?></p>
            <?php if ( $waiting ) : ?><a class="button" href="<?php echo esc_url( self_admin_url( 'update-core.php' ) ); ?>"><?php esc_html_e( 'Open updates', 'netsensai-shield' ); ?></a>
            <?php elseif ( ns_shield_plugins_is_bad( $row['verdict'] ) || ! $row['active'] ) : ?><a class="button" href="<?php echo esc_url( add_query_arg( 's', rawurlencode( $row['name'] ), is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' ) ) ); ?>"><?php esc_html_e( 'Open in Plugins', 'netsensai-shield' ); ?></a><?php endif; ?>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php
}

function ns_shield_plugins_render() {
    if ( ! ns_shield_plugins_allowed() ) { return; }
    ?>
    <section id="nss-plugins" class="nss-card nss-section nss-tabpanel" role="tabpanel" aria-labelledby="nss-tab-plugins">
        <div class="nss-plug-head"><div><h2 class="nss-panel-title"><?php esc_html_e( 'Plugin control', 'netsensai-shield' ); ?></h2>
            <p class="nss-muted"><?php esc_html_e( 'Old and abandoned plugins are a common way into a WordPress site. Here you see which ones need an update or a replacement.', 'netsensai-shield' ); ?></p></div>
            <div class="nss-plug-tools"><button type="button" class="button button-primary" data-nss-plug-check hidden><?php esc_html_e( 'Check now', 'netsensai-shield' ); ?></button>
            <label class="nss-toggle" data-nss-plug-auto hidden><span><?php esc_html_e( 'Check every day', 'netsensai-shield' ); ?></span><span class="nss-toggle-control"><input class="nss-switch" type="checkbox" role="switch" data-nss-plug-daily aria-describedby="nss-plug-note" <?php checked( ns_shield_plugins_state()['daily'] ); ?>><span class="nss-slider" aria-hidden="true"></span></span></label></div></div>
        <div class="nss-plug-progress" hidden><i></i></div><p class="nss-plug-status" role="status" aria-live="polite" hidden></p>
        <div class="nss-plug-body"><?php ns_shield_plugins_table(); ?></div>
        <p id="nss-plug-note" class="nss-muted nss-plug-note"><?php esc_html_e( 'Check now runs the usual WordPress update check and then asks the public WordPress.org directory about each plugin by its folder name. It shows age and closures; it does not search for known holes in a given version. The daily check reports new problems under the bell.', 'netsensai-shield' ); ?></p>
    </section>
    <?php
}
