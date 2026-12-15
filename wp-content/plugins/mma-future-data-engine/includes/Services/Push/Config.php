<?php
namespace MMAF\DataEngine\Services\Push;

use MMAF\DataEngine\Services\Notifications\Config as NotificationConfig;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Push notifications to the reader's browser or installed site, next to the email channel and independent of it.
 * Off unless MMAF_PUSH_ENABLED is true, the schema has its tables and reader accounts are on.
 */
final class Config {
	public const SCHEMA_VERSION = '1.22.0';

	/** What a reader can switch off on their own, one group at a time. Community and news arrive in a later release. */
	public const GROUPS = array( 'fights', 'reminders', 'community', 'news' );

	public static function schema_ready(): bool {
		return version_compare( (string) get_option( 'mmaf_db_version', '0' ), self::SCHEMA_VERSION, '>=' );
	}

	public static function feature_enabled(): bool {
		$enabled = self::schema_ready() && defined( 'MMAF_PUSH_ENABLED' ) && true === MMAF_PUSH_ENABLED && NotificationConfig::feature_enabled() && self::keys_configured();
		return (bool) apply_filters( 'mmaf_push_feature_enabled', $enabled );
	}

	/** The first condition that keeps push off, for the admin page. Empty when it is on. */
	public static function missing(): string {
		if ( ! self::schema_ready() ) { return 'The database schema is older than ' . self::SCHEMA_VERSION . '. Run wp mmaf system migrate.'; }
		if ( ! defined( 'MMAF_PUSH_ENABLED' ) || true !== MMAF_PUSH_ENABLED ) { return 'MMAF_PUSH_ENABLED is not defined as true in wp-config.php.'; }
		if ( ! NotificationConfig::feature_enabled() ) { return 'Reader accounts are off (MMAF_NOTIFICATIONS_ENABLED).'; }
		if ( ! self::keys_configured() ) { return 'MMAF_PUSH_VAPID_PUBLIC and MMAF_PUSH_VAPID_PRIVATE are missing or do not form a key pair. Create them with wp mmaf push keys.'; }
		return '';
	}

	public static function sending_paused(): bool {
		return (bool) get_option( 'mmaf_push_paused', true );
	}

	public static function public_key(): string { return defined( 'MMAF_PUSH_VAPID_PUBLIC' ) ? trim( (string) MMAF_PUSH_VAPID_PUBLIC ) : ''; }
	public static function private_key(): string { return defined( 'MMAF_PUSH_VAPID_PRIVATE' ) ? trim( (string) MMAF_PUSH_VAPID_PRIVATE ) : ''; }

	/** The contact push services ask senders for: a mailto: or https: URL. */
	public static function subject(): string {
		$subject = defined( 'MMAF_PUSH_SUBJECT' ) ? trim( (string) MMAF_PUSH_SUBJECT ) : '';
		if ( preg_match( '#^(mailto:|https://)#', $subject ) ) { return $subject; }
		$from = NotificationConfig::from_email();
		return $from ? 'mailto:' . $from : home_url( '/' );
	}

	/** Shape only; WebPush::self_test() proves that the two halves belong together. */
	public static function keys_configured(): bool {
		return 87 === strlen( self::public_key() ) && 43 === strlen( self::private_key() );
	}

	/** Identifies the key pair a device subscribed with, so a device left behind by a key change is retired instead of failing. */
	public static function key_id(): string {
		return substr( hash( 'sha256', self::public_key() ), 0, 16 );
	}

	/** Local and development sites never call a push service; deliveries land in an option to inspect. */
	public static function fake_transport(): bool {
		return in_array( NotificationConfig::environment(), array( 'local', 'development' ), true );
	}

	/** Notifications that are not reminders a reader gets per local day, at most. */
	public static function daily_limit(): int {
		return max( 1, (int) apply_filters( 'mmaf_push_daily_limit', 4 ) );
	}

	/** Devices one reader may keep subscribed; the oldest gives way to a new one. */
	public static function device_limit(): int {
		return max( 1, (int) apply_filters( 'mmaf_push_device_limit', 10 ) );
	}

	/**
	 * Hosts the browser vendors' push services use. The server only ever posts to these, so a forged subscription
	 * cannot make it call an address of the attacker's choosing.
	 *
	 * @return string[] Exact hosts, or suffixes starting with a dot.
	 */
	public static function endpoint_hosts(): array {
		$hosts = array( 'fcm.googleapis.com', 'android.googleapis.com', '.push.services.mozilla.com', '.notify.windows.com', 'web.push.apple.com', '.push.apple.com' );
		return array_values( array_filter( array_map( 'strval', (array) apply_filters( 'mmaf_push_endpoint_hosts', $hosts ) ) ) );
	}

	public static function endpoint_allowed( string $endpoint ): bool {
		$parts = wp_parse_url( $endpoint );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['port'] ) ) { return false; }
		$host = strtolower( (string) $parts['host'] );
		foreach ( self::endpoint_hosts() as $allowed ) {
			$allowed = strtolower( $allowed );
			if ( '.' === $allowed[0] ? substr( $host, -strlen( $allowed ) ) === $allowed : $host === $allowed ) { return true; }
		}
		return false;
	}
}
