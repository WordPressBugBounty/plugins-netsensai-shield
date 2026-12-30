<?php
/**
 * NETSENSAI Shield – login URL guard with CLI/JSON-friendly blocks
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** =======================
 *  A. Helpery niskiego poziomu
 *  ======================= */

/**
 * Zwraca [ path_norm, method, query_string ] – znormalizowane i zmemowane.
 */
if ( ! function_exists( 'ns_shield_req_parts' ) ) {
	function ns_shield_req_parts(): array {
		static $cache = null;
		if ( $cache !== null ) {
			return $cache;
		}

		$uri_raw = isset( $_SERVER['REQUEST_URI'] )
			? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
			: '/';

		// "//wp-admin/" would parse as a host with an empty path; collapse the leading slashes first.
		$uri_raw = '/' . ltrim( $uri_raw, '/' );
		$path = (string) wp_parse_url( $uri_raw, PHP_URL_PATH );
		$path = $path === '' ? '/' : $path;

		// normalizacja ścieżki: // → /, urldecode, lowercase, bez trailing slasha (poza "/")
		$path = preg_replace( '#/+#', '/', $path );
		$path = strtolower( urldecode( $path ) );
		if ( $path !== '/' ) {
			$path = rtrim( $path, '/' );
		}

		$method_raw = isset( $_SERVER['REQUEST_METHOD'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
			: 'GET';
		$method = strtoupper( $method_raw );

		$qs = isset( $_SERVER['QUERY_STRING'] )
			? sanitize_text_field( wp_unslash( $_SERVER['QUERY_STRING'] ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
			: '';

		return $cache = array( $path, $method, $qs );
	}
}

/** Czy ścieżka jest pod /wp-admin (prefiks)? */
if ( ! function_exists( 'ns_shield_is_wp_admin_path' ) ) {
	function ns_shield_is_wp_admin_path( string $path ): bool {
		foreach ( ns_shield_guard_base_paths() as $base ) {
			$admin = $base . '/wp-admin';
			if ( $path === $admin || strpos( $path, $admin . '/' ) === 0 ) { return true; }
		}
		return false;
	}
}

/** Configured installation/site paths; never derive these from the Host header. */
function ns_shield_guard_base_paths(): array {
	$urls = array( (string) get_option( 'siteurl' ), home_url( '/' ) );
	if ( is_multisite() ) { $urls[] = network_site_url( '/' ); }
	return array_values( array_unique( array_map( static function ( $url ) {
		return rtrim( ns_shield_normalize_url_path( $url ), '/' );
	}, $urls ) ) );
}

function ns_shield_guard_admin_allowlist( bool $assets = false ): array {
	$names = array( 'admin-ajax.php', 'admin-post.php' );
	if ( $assets ) { $names = array_merge( $names, array( 'load-scripts.php', 'load-styles.php' ) ); }
	$paths = array();
	foreach ( ns_shield_guard_base_paths() as $base ) {
		foreach ( $names as $name ) { $paths[] = $base . '/wp-admin/' . $name; }
	}
	return array_values( array_unique( $paths ) );
}

/** Jeden „fabryczny” zestaw login-paths (statyczny cache) */
if ( ! function_exists( 'ns_shield_default_login_paths' ) ) {
	function ns_shield_default_login_paths(): array {
		$paths = array();
		foreach ( ns_shield_guard_base_paths() as $base ) {
			foreach ( array( 'wp-login.php', 'wp_login.php', 'login.php', 'wp-login', 'wp_login', 'login' ) as $name ) {
				$paths[] = $base . '/' . $name;
			}
		}
		return array_values( array_unique( $paths ) );
	}
}

/** Logo URL (memo) */
if ( ! function_exists( 'ns_shield_get_logo_url' ) ) {
	function ns_shield_get_logo_url() {
		static $url = null;
		if ( $url !== null ) {
			return $url;
		}

		$main_file = dirname( __DIR__, 2 ) . '/netsensai-shield.php';
		if ( ! file_exists( $main_file ) ) {
			return $url = plugins_url( 'assets/ns_logo.png', dirname( __DIR__, 2 ) . '/netsensai-shield.php' );
		}

		return $url = plugins_url( 'assets/ns_logo.png', $main_file );
	}
}

/** Czy path wygląda jak “login-like” (wp-login/wp_admin/login)? */
if ( ! function_exists( 'ns_shield_is_default_login_path' ) ) {
	function ns_shield_is_default_login_path( string $path ): bool {
		if ( in_array( $path, ns_shield_default_login_paths(), true ) ) {
			return true;
		}
		return ns_shield_is_wp_admin_path( $path );
	}
}

/**
 * Zwraca znormalizowaną ścieżkę z URL-a.
 */
if ( ! function_exists( 'ns_shield_normalize_url_path' ) ) {
	function ns_shield_normalize_url_path( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$path = $path === '' ? '/' : $path;
		$path = preg_replace( '#/+#', '/', $path );
		$path = strtolower( urldecode( $path ) );

		if ( $path !== '/' ) {
			$path = rtrim( $path, '/' );
		}

		return $path;
	}
}

/**
 * Zwraca znormalizowaną ścieżkę custom login sluga.
 */
if ( ! function_exists( 'ns_shield_get_custom_login_path_norm' ) ) {
	function ns_shield_get_custom_login_path_norm(): string {
		$slug = function_exists( 'ns_shield_get_custom_slug' )
			? (string) ns_shield_get_custom_slug()
			: 'mysecurelogin';

		$slug = trim( $slug );
		$slug = trim( $slug, '/' );

		if ( $slug === '' ) {
			$slug = 'mysecurelogin';
		}

		$path = (string) wp_parse_url( home_url( '/' . $slug ), PHP_URL_PATH );
		$path = preg_replace( '#/+#', '/', $path );
		$path = strtolower( urldecode( $path ) );

		if ( $path !== '/' ) {
			$path = rtrim( $path, '/' );
		}

		return $path;
	}
}

/**
 * Czy referer albo _wp_http_referer wskazuje na customowy URL logowania.
 *
 * To jest celowo warunek pomocniczy dla POST logowania.
 * Nie odblokowuje GET /wp-login.php.
 */
if ( ! function_exists( 'ns_shield_login_post_has_custom_referrer' ) ) {
	function ns_shield_login_post_has_custom_referrer(): bool {
		$custom_path = ns_shield_get_custom_login_path_norm();

		$candidates = array();

		if ( isset( $_SERVER['HTTP_REFERER'] ) && is_string( $_SERVER['HTTP_REFERER'] ) ) {
			$candidates[] = esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		}

		if ( isset( $_POST['_wp_http_referer'] ) && is_string( $_POST['_wp_http_referer'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$candidates[] = esc_url_raw( wp_unslash( $_POST['_wp_http_referer'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}

		foreach ( $candidates as $candidate ) {
			if ( $candidate === '' ) {
				continue;
			}

			$parts = wp_parse_url( $candidate );
			$home = wp_parse_url( home_url( '/' ) );
			if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) { continue; }
			if ( isset( $parts['host'] ) ) {
				$scheme = strtolower( $parts['scheme'] ?? '' );
				$home_scheme = strtolower( $home['scheme'] ?? '' );
				if ( $scheme !== $home_scheme || strtolower( $parts['host'] ) !== strtolower( $home['host'] ?? '' )
					|| ( $parts['port'] ?? ( $scheme === 'https' ? 443 : 80 ) ) !== ( $home['port'] ?? ( $home_scheme === 'https' ? 443 : 80 ) ) ) { continue; }
			} elseif ( strpos( $candidate, '/' ) !== 0 || strpos( $candidate, '//' ) === 0 ) { continue; }
			// This is a compatibility routing hint, never authentication or a rate limit.
			$path = ns_shield_normalize_url_path( $candidate );

			if ( $path === $custom_path ) {
				return true;
			}
		}

		return false;
	}
}

/**
 * Czy request wygląda jak prawidłowy POST formularza logowania WordPress
 * wysłany z customowego URL.
 *
 * Ważne:
 * - GET /wp-login.php nadal jest blokowany.
 * - POST /wp-login.php bez referera z customowego sluga nadal jest blokowany.
 * - To zabezpiecza funkcjonalność custom login URL bez otwierania defaultowego loginu.
 */
if ( ! function_exists( 'ns_shield_is_allowed_custom_login_post' ) ) {
	function ns_shield_is_allowed_custom_login_post(): bool {
		list( $path, $method ) = ns_shield_req_parts();

		if ( $method !== 'POST' ) {
			return false;
		}

		$is_login_endpoint = in_array( $path, ns_shield_default_login_paths(), true )
			|| (bool) preg_match( '#/(wp-login|wp_login|login)\.php$#i', $path );

		if ( ! $is_login_endpoint ) {
			return false;
		}

		$has_login = isset( $_POST['log'] ) && trim( (string) wp_unslash( $_POST['log'] ) ) !== ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reviewed (K1): presence check only; credentials go to core unaltered (no nonce on the core login form).
		$has_pass  = isset( $_POST['pwd'] ) && (string) wp_unslash( $_POST['pwd'] ) !== ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reviewed (K1): presence check only; a password must never be sanitized.
		$has_test  = isset( $_POST['testcookie'] ) || isset( $_COOKIE['wordpress_test_cookie'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Standard login routing check; it does not change state.

		if ( ! $has_login || ! $has_pass || ! $has_test ) {
			return false;
		}

		if ( function_exists( 'ns_shield_login_post_has_custom_referrer' ) && ns_shield_login_post_has_custom_referrer() ) {
			return true;
		}

		/**
		 * Awaryjny filtr kompatybilności.
		 *
		 * Domyślnie false, żeby nie otwierać POST /wp-login.php bez śladu customowego sluga.
		 */
		return (bool) apply_filters( 'ns_shield_allow_login_post_without_custom_referrer', false, $path );
	}
}

/** =======================
 *  A+. Detekcja klientów CLI/JSON
 *  ======================= */
if ( ! function_exists( 'ns_shield_is_cli_http_client' ) ) {
	function ns_shield_is_cli_http_client(): bool {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) )
			: '';

		$accept = isset( $_SERVER['HTTP_ACCEPT'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) )
			: '';

		// typowe sygnatury narzędzi (curl/wget/httpie/requests itp.)
		foreach ( array( 'curl/', 'Wget/', 'HTTPie', 'python-requests', 'Go-http-client', 'libwww-perl', 'okhttp', 'PostmanRuntime', 'insomnia', 'Java/' ) as $sig ) {
			if ( stripos( $ua, $sig ) !== false ) {
				return true;
			}
		}

		// Brak UA lub brak prośby o HTML → traktuj jak CLI
		if ( $ua === '' ) {
			return true;
		}

		if ( $accept !== '' && stripos( $accept, 'text/html' ) === false ) {
			return true;
		}

		return false;
	}
}

/** =======================
 *  B. Init i nagłówki
 *  ======================= */

function ns_shield_login_url_guard_init() {
	// zdejmiemy legacy blokadę, jeśli istnieje
	remove_action( 'wp_loaded', 'ns_shield_block_default_urls' );
	add_action( 'wp_loaded', 'ns_shield_login_url_guard_blocker' );
}
add_action( 'plugins_loaded', 'ns_shield_login_url_guard_init', 20 );

/** Anty-cache tylko na custom slugu — nazwany hook, aby dało się go zdjąć */
function ns_shield_send_no_cache_headers() {
	if ( function_exists( 'ns_shield_is_custom_login_request' ) && ns_shield_is_custom_login_request() ) {
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
		header( 'Pragma: no-cache' );
	}
}
add_action( 'send_headers', 'ns_shield_send_no_cache_headers' );

/**
 * Wczesny strażnik /wp-admin (przed canonical 301/302)
 * Zatrzymuje gościa na /wp-admin oraz /wp-admin/... zanim WP/LiteSpeed zrobi redirect.
 */
function ns_shield_login_url_admin_blocker_early() {
	// wtyczka wyłączona?
	if ( ! ns_shield_login_url_is_enabled() ) {
		return;
	}

	// jeśli to nasz custom login – nie blokujemy
	if ( function_exists( 'ns_shield_is_custom_login_request' ) && ns_shield_is_custom_login_request() ) {
		return;
	}

	list( $path ) = ns_shield_req_parts();

	// tylko gość i tylko /wp-admin lub jego podścieżki
	if ( is_user_logged_in() || ! ns_shield_is_wp_admin_path( $path ) ) {
		return;
	}

	// whitelist dla endpointów, które mają działać bez logowania
	$allow = ns_shield_guard_admin_allowlist( true );

	$extra = (array) apply_filters( 'ns_shield_wp_admin_allowlist', array() );
	if ( $extra ) {
		$allow = array_unique( array_merge( $allow, array_map( 'strval', $extra ) ) );
	}

	if ( in_array( $path, $allow, true ) ) {
		return;
	}

	// hard stop — zamiast 301/302 dostaniesz naszą odpowiedź (403)
	ns_shield_die_404_brand( 'guest_wp_admin_early', array( 'request_path' => $path, 'rule' => 'wp-admin-early' ) );
}
add_action( 'init', 'ns_shield_login_url_admin_blocker_early', 0 );

/** =======================
 *  C. Brandowany blok (403/404) – z wariantami dla CLI/JSON/HTML
 *  ======================= */
function ns_shield_die_404_brand( string $reason = '', array $ctx = array() ) {
    // Request URLs, referrers, addresses and context can contain recovery secrets.
    // Diagnostics are reason codes only, explicitly enabled by the server operator.
    if ( defined( 'NS_SHIELD_DEBUG_404' ) && NS_SHIELD_DEBUG_404 && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
        error_log( 'NS-SHIELD block: ' . substr( sanitize_key( $reason ), 0, 60 ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Off by default: needs NS_SHIELD_DEBUG_404 and WP_DEBUG_LOG set by the server operator; writes a reason code only.
    }
    if ( defined( 'NS_SHIELD_SOFT_MODE' ) && NS_SHIELD_SOFT_MODE ) { return; }

	list( $path, $method ) = ns_shield_req_parts();

	// Status: 403 dla login-like, 404 dla reszty + anty-cache
	if ( headers_sent() === false ) {
		$is_login_like = ns_shield_is_default_login_path( $path );
		status_header( $is_login_like ? 403 : 404 );
		nocache_headers();
	}


	// HEAD/OPTIONS – pusta odpowiedź
	if ( $method === 'HEAD' ) {
		exit;
	}

	if ( $method === 'OPTIONS' ) {
		if ( ! headers_sent() ) {
			header( 'Allow: GET, HEAD' );
		}
		exit;
	}

	$accept = isset( $_SERVER['HTTP_ACCEPT'] )
		? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) )
		: '';

	// JSON – jeśli klient wyraźnie prosi
	if ( stripos( $accept, 'application/json' ) !== false ) {
		if ( ! headers_sent() ) {
			header( 'Content-Type: application/json; charset=UTF-8' );
		}
		echo wp_json_encode( array(
			'status'  => 'forbidden',
			'message' => __( 'Netsensai-Shield protects this site', 'netsensai-shield' ),
		) );
		exit;
	}

	// CLI / narzędzia – minimalny tekst
	if ( ns_shield_is_cli_http_client() ) {
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/plain; charset=UTF-8' );
		}
		echo esc_html__( 'Netsensai-Shield protects this site', 'netsensai-shield' ) . "\n";
		exit;
	}

	// Przeglądarka – estetyczna strona (bez ujawniania $reason w produkcji)
	$logo_url_esc = esc_url( ns_shield_get_logo_url() );

	$debug_enabled = defined( 'NS_SHIELD_DEBUG_404' ) && NS_SHIELD_DEBUG_404 && current_user_can( 'manage_options' );

	if ( ! headers_sent() ) {
		header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );
	}

	$title = __( 'Access blocked', 'netsensai-shield' );
	$desc  = __( 'This page is protected by NETSENSAI Shield.', 'netsensai-shield' );

	// ======= OUTPUT (bez łączenia surowych zmiennych) =======
	?>
	<!DOCTYPE html>
	<html lang="<?php echo esc_attr( get_locale() ); ?>">
	<head>
		<meta charset="<?php echo esc_attr( get_bloginfo( 'charset' ) ); ?>">
		<meta name="viewport" content="width=device-width, initial-scale=1" />
		<title><?php echo esc_html( get_bloginfo( 'name' ) . ' – ' . $title ); ?></title>
		<style>
			body{margin:0;background:#0f1115;color:#e7e9ee;font-family:system-ui,-apple-system,Segoe UI,Roboto,Ubuntu,Helvetica,Arial,sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center}
			.box{padding:32px;max-width:820px;text-align:center}
			.btn{display:inline-block;margin-top:20px;padding:10px 16px;border-radius:10px;text-decoration:none;border:1px solid #2a2f3a;color:#e7e9ee}
			img{width:96px;height:auto;opacity:.95}
			h1{font-size:28px;margin:16px 0 8px}
			p{font-size:16px;margin:0 0 12px}
		</style>
	</head>
	<body>
		<div class="box">
			<img src="<?php echo $logo_url_esc; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>" alt="NETSENSAI Shield" />
			<h1><?php echo esc_html( $title ); ?></h1>
			<p><?php echo esc_html( $desc ); ?></p>
			<a href="<?php echo esc_url( home_url( '/' ) ); ?>" class="btn"><?php esc_html_e( 'Go to homepage', 'netsensai-shield' ); ?></a>

			<?php if ( $debug_enabled ) : ?>
				<p style="opacity:.7;margin-top:12px"><?php echo esc_html( $reason ?: '-' ); ?></p>
			<?php endif; ?>
		</div>
	</body>
	</html>
	<?php
	exit;
}

/** =======================
 *  D. Strażnik /wp-admin + wp-login.php
 *  ======================= */

function ns_shield_login_url_guard_blocker() {
	if ( ! ns_shield_login_url_is_enabled() ) {
		return;
	}

	if ( function_exists( 'ns_shield_is_custom_login_request' ) && ns_shield_is_custom_login_request() ) {
		return;
	}

	// Pozwól na prawidłowy POST logowania wysłany z customowego URL.
	// GET /wp-login.php nadal pozostaje zablokowany.
	if ( ns_shield_is_allowed_custom_login_post() ) {
		return;
	}

	list( $path ) = ns_shield_req_parts();

	$is_default_login = in_array( $path, ns_shield_default_login_paths(), true );

	// /wp-admin dla gościa (z whitelistą)
	if ( ! is_user_logged_in() && ns_shield_is_wp_admin_path( $path ) ) {
		$allow = ns_shield_guard_admin_allowlist();

		$extra = (array) apply_filters( 'ns_shield_wp_admin_allowlist', array() );
		if ( $extra ) {
			$allow = array_unique( array_merge( $allow, array_map( 'strval', $extra ) ) );
		}

		if ( in_array( $path, $allow, true ) ) {
			return;
		}

		ns_shield_die_404_brand( 'guest_wp_admin', array( 'request_path' => $path, 'rule' => 'wp-admin-block' ) );
	}

	// With registration off, core sends wp-signup.php and wp-register.php to wp_registration_url(), which carries the custom address.
	if ( ! is_multisite() && ! get_option( 'users_can_register' ) ) {
		foreach ( ns_shield_guard_base_paths() as $base ) {
			if ( in_array( $path, array( $base . '/wp-signup.php', $base . '/wp-register.php' ), true ) ) {
				ns_shield_die_404_brand( 'registration_closed', array( 'request_path' => $path ) );
			}
		}
	}

	// Wejście na domyślne loginy. checkemail is not redirected: that would show the custom address to anyone (core's own flows already land there).
	if ( $is_default_login ) {

		// 1) wylogowanie – pokaż blok
		$loggedout = isset( $_GET['loggedout'] ) ? sanitize_text_field( wp_unslash( $_GET['loggedout'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		if ( $loggedout === 'true' ) {
			ns_shield_die_404_brand( 'loggedout_on_default_wp_login', array( 'request_path' => $path ) );
		}

		// 2) cała reszta wp-login.php → brandowany blok
		ns_shield_die_404_brand( 'direct_wp_login', array( 'request_path' => $path ) );
	}
}

/**
 * STRICT zapadka na wp-login.php — odpala się podczas strony logowania.
 * Blokuje lostpassword/register/rp/resetpass/checkemail na wp-login.php (w tym //, %2F, itp.).
 */
function ns_shield_lock_default_wp_login() {
	if ( ! ns_shield_login_url_is_enabled() ) {
		return;
	}

	if ( function_exists( 'ns_shield_is_custom_login_request' ) && ns_shield_is_custom_login_request() ) {
		return;
	}

	// Pozwól WordPressowi obsłużyć prawidłowy POST logowania wysłany z customowego URL.
	// To nie odblokowuje wejścia GET na /wp-login.php.
	if ( ns_shield_is_allowed_custom_login_post() ) {
		return;
	}

	global $pagenow;

	$is_wp_login_page = ( isset( $pagenow ) && $pagenow === 'wp-login.php' );
	list( $path )     = ns_shield_req_parts();

	$looks_like_login = (bool) preg_match( '#/(wp-login|wp_login|login)\.php$#i', $path );

	if ( ! $is_wp_login_page && ! $looks_like_login ) {
		return;
	}

	// wylogowanie → blok: a redirect would show the custom address (core's logout already goes there through wp_login_url()).
	$loggedout = isset( $_GET['loggedout'] ) ? sanitize_text_field( wp_unslash( $_GET['loggedout'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
	if ( $loggedout === 'true' ) {
		ns_shield_die_404_brand( 'loggedout_on_default_wp_login_strict', array( 'path_norm' => $path ) );
	}

	// lostpassword/register/rp/resetpass/checkemail → twardy blok na DOMYŚLNYM wp-login.php
	$action          = isset( $_GET['action'] ) ? sanitize_text_field( wp_unslash( $_GET['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
	$blocked_actions = array( 'lostpassword', 'register', 'rp', 'resetpass', 'checkemail' );

	if ( in_array( $action, $blocked_actions, true ) || isset( $_GET['key'] ) || isset( $_GET['login'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		ns_shield_die_404_brand( 'action_on_wp_login_strict', array( 'path_norm' => $path, 'action' => ( $action ?: '-' ) ) );
	}

	// inne wejścia na wp-login.php → blok
	ns_shield_die_404_brand( 'direct_wp_login_strict', array( 'path_norm' => $path ) );
}
add_action( 'login_init', 'ns_shield_lock_default_wp_login', 0 );

/** A stale owned rewrite rule must not turn a removed login path into the homepage. */
function ns_shield_reject_stale_login_route() {
	global $wp;
	if ( empty( $wp->matched_rule ) || ! preg_match( '/(?:^|&)ns_shield_custom_login=1(?:&|$)/', (string) $wp->matched_query ) ) { return; }
	$enabled = function_exists( 'ns_shield_login_url_is_enabled' ) ? ns_shield_login_url_is_enabled() : ns_shield_is_login_url_enabled();
	if ( ! $enabled || ! ns_shield_is_custom_login_request() ) { ns_shield_die_404_brand( 'stale_login_route' ); }
}
add_action( 'template_redirect', 'ns_shield_reject_stale_login_route', -1 );
