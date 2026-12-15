<?php
namespace MMAF\DataEngine\Services\Push;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Wires push into WordPress: the service worker and web app manifest, the head links that let a phone install the site,
 * the browser script, sign-out, account deletion, privacy tools and WP-CLI.
 */
final class Module {
	public const DEVICE_COOKIE = 'mmaf_push_device';
	private const SW_PARAM = 'mmaf_push_sw';
	private const MANIFEST_PARAM = 'mmaf_push_manifest';

	public static function register(): void {
		// Query arguments on the home URL rather than rewrite rules: nothing to flush, and a service worker at the site root may control the whole site.
		add_action( 'init', array( self::class, 'serve_files' ), 0 );
		add_action( 'wp_head', array( self::class, 'head' ), 2 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'assets' ), 20 );
		add_action( 'wp_logout', array( self::class, 'forget_this_device' ) );
		add_action( 'delete_user', array( self::class, 'forget_user' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
		add_action( 'mmaf_notifications_run', static function (): void { self::run_worker(); }, 20 );
		if ( defined( 'WP_CLI' ) && WP_CLI ) { self::commands(); }
	}

	/** Runs the push worker and never lets it break its caller (the email worker's CLI command and cron hook). */
	public static function run_worker( int $seconds = 20 ): array {
		if ( ! Config::schema_ready() ) { return array( 'status' => 'schema' ); }
		try { return ( new Worker() )->run( $seconds ); }
		catch ( \Throwable $e ) { error_log( 'MMAF push worker: ' . $e->getMessage() ); return array( 'status' => 'error', 'error' => substr( $e->getMessage(), 0, 200 ) ); }
	}

	public static function sw_url(): string { return add_query_arg( self::SW_PARAM, '1', home_url( '/' ) ); }
	public static function manifest_url(): string { return add_query_arg( self::MANIFEST_PARAM, '1', home_url( '/' ) ); }
	public static function scope(): string { return (string) ( wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ?: '/' ); }

	public static function icon_url( int $size ): string {
		$site = function_exists( 'get_site_icon_url' ) ? (string) get_site_icon_url( $size ) : '';
		return '' !== $site ? $site : plugins_url( 'assets/push-icon-' . ( $size > 192 ? 512 : 192 ) . '.png', MMAF_PLUGIN_FILE );
	}

	public static function serve_files(): void {
		$sw = isset( $_GET[ self::SW_PARAM ] ); $manifest = isset( $_GET[ self::MANIFEST_PARAM ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ( ! $sw && ! $manifest ) || ! Config::feature_enabled() ) { return; }
		if ( ! defined( 'DONOTCACHEPAGE' ) ) { define( 'DONOTCACHEPAGE', true ); }
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex' );
		if ( $sw ) {
			// Browsers check a service worker for updates on their own; no-cache makes them always ask.
			header( 'Content-Type: application/javascript; charset=utf-8' );
			header( 'Cache-Control: no-cache, max-age=0' );
			header( 'Service-Worker-Allowed: ' . self::scope() );
			readfile( MMAF_PLUGIN_DIR . 'assets/push-sw.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
			exit;
		}
		header( 'Content-Type: application/manifest+json; charset=utf-8' );
		header( 'Cache-Control: public, max-age=3600' );
		echo wp_json_encode( self::manifest(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
		exit;
	}

	/** What a phone needs to install the site, which iOS requires before it allows web push. */
	public static function manifest(): array {
		$name = wp_strip_all_tags( html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) ) ?: 'MMA Future';
		$icons = array();
		foreach ( array( 192, 512 ) as $size ) {
			$icons[] = array( 'src' => self::icon_url( $size ), 'sizes' => $size . 'x' . $size, 'type' => 'image/png', 'purpose' => 'any' );
		}
		// The bundled icons keep the logo inside the central safe zone, so Android may crop them to its own shape.
		if ( '' === (string) ( function_exists( 'get_site_icon_url' ) ? get_site_icon_url( 512 ) : '' ) ) { $icons[] = array( 'src' => self::icon_url( 512 ), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable' ); }
		return (array) apply_filters( 'mmaf_push_manifest', array(
			'id' => self::scope(), 'name' => $name, 'short_name' => mb_substr( $name, 0, 12, 'UTF-8' ),
			'start_url' => home_url( '/' ), 'scope' => home_url( '/' ), 'display' => 'standalone',
			'background_color' => '#0b0f19', 'theme_color' => '#0047a8', 'icons' => $icons,
		) );
	}

	public static function head(): void {
		if ( ! Config::feature_enabled() ) { return; }
		echo '<link rel="manifest" href="' . esc_url( self::manifest_url() ) . '">' . "\n";
		echo '<meta name="mobile-web-app-capable" content="yes">' . "\n";
		echo '<meta name="apple-mobile-web-app-title" content="' . esc_attr( self::manifest()['short_name'] ) . '">' . "\n";
		// WordPress prints the touch icon itself once a site icon is set.
		if ( ! function_exists( 'has_site_icon' ) || ! has_site_icon() ) { echo '<link rel="apple-touch-icon" href="' . esc_url( self::icon_url( 192 ) ) . '">' . "\n"; }
	}

	public static function assets(): void {
		if ( is_admin() || ! Config::feature_enabled() ) { return; }
		$file = MMAF_PLUGIN_DIR . 'assets/push.js';
		wp_enqueue_script( 'mmaf-push', plugins_url( 'assets/push.js', MMAF_PLUGIN_FILE ), array(), MMAF_PLUGIN_VERSION . '.' . filemtime( $file ), true );
		wp_localize_script( 'mmaf-push', 'mmafPush', array(
			'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
			'restUrl'    => rest_url( 'mma-future/v1/notifications/push' ),
			'swUrl'      => self::sw_url(),
			'scope'      => self::scope(),
			'publicKey'  => Config::public_key(),
			'accountUrl' => home_url( '/account/' ),
			'cookie'     => self::DEVICE_COOKIE,
			'cookiePath' => COOKIEPATH ?: '/',
		) );
	}

	/** Signing out ends push on the device that signed out: the browser keeps its device id in a cookie for this. */
	public static function forget_this_device(): void {
		$hash = sanitize_key( wp_unslash( $_COOKIE[ self::DEVICE_COOKIE ] ?? '' ) );
		if ( '' === $hash ) { return; }
		if ( Config::schema_ready() ) { ( new Devices() )->forget_hash( $hash ); }
		// The next reader to sign in on this browser registers the device again for themselves.
		setcookie( self::DEVICE_COOKIE, '', time() - HOUR_IN_SECONDS, COOKIEPATH ?: '/', COOKIE_DOMAIN, is_ssl(), false );
	}

	public static function forget_user( $user_id ): void {
		global $wpdb;
		if ( ! Config::schema_ready() ) { return; }
		( new Devices() )->forget_user( (int) $user_id );
		$wpdb->delete( Schema::tables()['messages'], array( 'user_id' => (int) $user_id ) );
	}

	public static function exporters( array $exporters ): array {
		$exporters['mmaf-push'] = array( 'exporter_friendly_name' => 'MMA Future push notifications', 'callback' => array( self::class, 'export' ) );
		return $exporters;
	}

	public static function erasers( array $erasers ): array {
		$erasers['mmaf-push'] = array( 'eraser_friendly_name' => 'MMA Future push notifications', 'callback' => array( self::class, 'erase' ) );
		return $erasers;
	}

	public static function export( string $email, int $page = 1 ): array {
		global $wpdb;
		$user = get_user_by( 'email', $email );
		if ( ! $user || ! Config::schema_ready() ) { return array( 'data' => array(), 'done' => true ); }
		$t = Schema::tables();
		$devices  = $wpdb->get_results( $wpdb->prepare( "SELECT platform,browser,status,created_at,last_success_at FROM {$t['devices']} WHERE user_id=%d", $user->ID ), ARRAY_A ) ?: array();
		$messages = $wpdb->get_results( $wpdb->prepare( "SELECT kind,title,body,status,sent_at,clicked_at FROM {$t['messages']} WHERE user_id=%d ORDER BY id DESC LIMIT 500", $user->ID ), ARRAY_A ) ?: array();
		return array( 'data' => array( array( 'group_id' => 'mmaf-push', 'group_label' => 'MMA Future push notifications', 'item_id' => 'mmaf-push-' . $user->ID, 'data' => array(
			array( 'name' => 'Devices', 'value' => wp_json_encode( $devices ) ),
			array( 'name' => 'Settings', 'value' => wp_json_encode( Preferences::get( (int) $user->ID ) ) ),
			array( 'name' => 'Notifications', 'value' => wp_json_encode( $messages ) ),
		) ) ), 'done' => true );
	}

	public static function erase( string $email, int $page = 1 ): array {
		$user = get_user_by( 'email', $email );
		if ( ! $user ) { return array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true ); }
		self::forget_user( (int) $user->ID );
		delete_user_meta( $user->ID, Preferences::META );
		return array( 'items_removed' => true, 'items_retained' => false, 'messages' => array(), 'done' => true );
	}

	private static function commands(): void {
		\WP_CLI::add_command( 'mmaf push keys', static function (): void {
			$keys = WebPush::generate_keys();
			\WP_CLI::log( "define('MMAF_PUSH_VAPID_PUBLIC', '{$keys['public']}');" );
			\WP_CLI::log( "define('MMAF_PUSH_VAPID_PRIVATE', '{$keys['private']}');" );
			\WP_CLI::log( 'Use a different pair on staging and production. Changing the pair later retires every subscribed device.' );
		} );
		\WP_CLI::add_command( 'mmaf push selftest', static function (): void {
			$result = WebPush::self_test( Config::public_key(), Config::private_key() );
			\WP_CLI::log( wp_json_encode( $result ) );
			$result['ok'] ? \WP_CLI::success( 'This host can encrypt and sign web push messages.' ) : \WP_CLI::error( 'Push cannot work on this host or with these keys.' );
		} );
		\WP_CLI::add_command( 'mmaf push work', static function ( array $args, array $assoc ): void { \WP_CLI::log( wp_json_encode( self::run_worker( absint( $assoc['seconds'] ?? 20 ) ) ) ); } );
		\WP_CLI::add_command( 'mmaf push test', static function ( array $args, array $assoc ): void { \WP_CLI::log( wp_json_encode( ( new Worker() )->send_test( absint( $assoc['user'] ?? 0 ) ) ) ); } );
	}
}
