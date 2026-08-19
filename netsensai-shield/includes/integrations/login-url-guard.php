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
		return ( $path === '/wp-admin' ) || ( strpos( $path, '/wp-admin/' ) === 0 );
	}
}

/** Jeden „fabryczny” zestaw login-paths (statyczny cache) */
if ( ! function_exists( 'ns_shield_default_login_paths' ) ) {
	function ns_shield_default_login_paths(): array {
		static $paths = null;
		if ( $paths !== null ) {
			return $paths;
		}
		return $paths = array(
			'/wp-login.php',
			'/wp_login.php',
			'/login.php',
			'/wp-login',
			'/wp_login',
			'/login',
		);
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

		$path = '/' . $slug;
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

		if ( isset( $_SERVER['HTTP_REFERER'] ) ) {
			$candidates[] = esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		}

		if ( isset( $_POST['_wp_http_referer'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$candidates[] = esc_url_raw( wp_unslash( $_POST['_wp_http_referer'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}

		if ( isset( $_REQUEST['redirect_to'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$candidates[] = esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		foreach ( $candidates as $candidate ) {
			if ( $candidate === '' ) {
				continue;
			}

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

		$has_login = isset( $_POST['log'] ) && trim( (string) wp_unslash( $_POST['log'] ) ) !== ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only checks whether the login is non-empty; it is not stored or output.
		$has_pass  = isset( $_POST['pwd'] ) && (string) wp_unslash( $_POST['pwd'] ) !== ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Password is only checked for non-emptiness and must not be sanitized, stored, or output.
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
	$allow = array(
		'/wp-admin/admin-ajax.php',
		'/wp-admin/admin-post.php',
		'/wp-admin/load-scripts.php',
		'/wp-admin/load-styles.php',
	);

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
	// Przygotuj bezpieczne źródła (przed ewentualnymi logami)
	$req_uri = isset( $_SERVER['REQUEST_URI'] )
		? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		: '';

	if ( defined( 'NS_SHIELD_SOFT_MODE' ) && NS_SHIELD_SOFT_MODE ) {
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log(
				'NS-SHIELD soft 404: ' .
				$req_uri .
				' reason=' . $reason . ' ctx=' . wp_json_encode( $ctx, JSON_UNESCAPED_SLASHES )
			);
		}
		return;
	}

	list( $path, $method ) = ns_shield_req_parts();

	// Status: 403 dla login-like, 404 dla reszty + anty-cache
	if ( headers_sent() === false ) {
		$is_login_like = ns_shield_is_default_login_path( $path );
		status_header( $is_login_like ? 403 : 404 );
		nocache_headers();
	}

	// Log (opcjonalny)
	if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
		$referer = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		$ip      = filter_input( INPUT_SERVER, 'REMOTE_ADDR', FILTER_VALIDATE_IP ) ?: '';

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( sprintf(
			'NS-SHIELD block: status=%d reason=%s path=%s method=%s referer=%s ip=%s ctx=%s',
			http_response_code(),
			( $reason ?: '-' ),
			$path,
			$method,
			( $referer !== '' ? $referer : '-' ),
			( $ip !== '' ? $ip : '-' ),
			wp_json_encode( $ctx, JSON_UNESCAPED_SLASHES )
		) );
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
			'message' => 'Netsensai-Shield protects this site',
		) );
		exit;
	}

	// CLI / narzędzia – minimalny tekst
	if ( ns_shield_is_cli_http_client() ) {
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/plain; charset=UTF-8' );
		}
		echo "Netsensai-Shield protects this site\n";
		exit;
	}

	// Przeglądarka – estetyczna strona (bez ujawniania $reason w produkcji)
	$logo_url_esc = esc_url( ns_shield_get_logo_url() );

	$debug_forced  = ( isset( $_GET['ns_shield_debug'] ) && $_GET['ns_shield_debug'] === '1' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$debug_flag    = ( ( defined( 'WP_DEBUG' ) && WP_DEBUG ) || ( defined( 'NS_SHIELD_DEBUG_404' ) && NS_SHIELD_DEBUG_404 ) || $debug_forced );
	$debug_enabled = ( ! ns_shield_is_default_login_path( $path ) && $debug_flag && ( current_user_can( 'manage_options' ) || $debug_forced ) );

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

/** Wsteczna kompatybilność – alias */
function ns_shield_render_guard_404( $reason = '' ) {
	ns_shield_die_404_brand( $reason, array( 'origin' => 'render_guard_404' ) );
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
		$allow = array(
			'/wp-admin/admin-ajax.php',
			'/wp-admin/admin-post.php',
		);

		$extra = (array) apply_filters( 'ns_shield_wp_admin_allowlist', array() );
		if ( $extra ) {
			$allow = array_unique( array_merge( $allow, array_map( 'strval', $extra ) ) );
		}

		if ( in_array( $path, $allow, true ) ) {
			return;
		}

		ns_shield_die_404_brand( 'guest_wp_admin', array( 'request_path' => $path, 'rule' => 'wp-admin-block' ) );
	}

	// Wejście na domyślne loginy
	if ( $is_default_login ) {

		// 0) specjalny przypadek: checkemail=... → przekieruj na custom slug i ZAKOŃCZ
		if ( isset( $_GET['checkemail'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$val  = sanitize_text_field( wp_unslash( $_GET['checkemail'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$slug = function_exists( 'ns_shield_get_custom_slug' ) ? ns_shield_get_custom_slug() : 'mysecurelogin';
			wp_safe_redirect( add_query_arg( 'checkemail', $val, home_url( '/' . $slug ) ) );
			exit;
		}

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

	// wylogowanie → redirect na custom
	$loggedout = isset( $_GET['loggedout'] ) ? sanitize_text_field( wp_unslash( $_GET['loggedout'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
	if ( $loggedout === 'true' ) {
		$slug = function_exists( 'ns_shield_get_custom_slug' ) ? ns_shield_get_custom_slug() : 'mysecurelogin';
		wp_safe_redirect( home_url( '/' . $slug . '?loggedout=true' ) );
		exit;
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
