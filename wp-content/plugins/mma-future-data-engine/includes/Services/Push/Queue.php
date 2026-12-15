<?php
namespace MMAF\DataEngine\Services\Push;

use MMAF\DataEngine\Services\Notifications\Config as NotificationConfig;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Every push is stored once per reader and key before it is sent, so a repeated import or worker run cannot send it twice. */
final class Queue {
	private array $t;
	public function __construct() { $this->t = Schema::tables(); }

	/**
	 * @param array $m kind, dedupe (any string; hashed), title, body, url, payload, expires_at; optional bout_id, event_id,
	 *                 send_after (default now, moved out of quiet hours except for a test), counts_toward_limit (default true).
	 * @return bool Whether a new message was queued.
	 */
	public function add( int $user_id, array $m ): bool {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$expires = (string) ( $m['expires_at'] ?? '' );
		if ( '' === $expires || $expires <= $now ) { return false; }
		$send_after = (string) ( $m['send_after'] ?? $now );
		if ( 'test' !== ( $m['kind'] ?? '' ) ) { $send_after = Rules::outside_quiet( $send_after, NotificationConfig::timezone( $user_id ) ); }
		if ( $send_after >= $expires ) { return false; }
		$sql = $wpdb->prepare(
			"INSERT IGNORE INTO {$this->t['messages']} (user_id,kind,dedupe_key,bout_id,event_id,title,body,url,payload_json,counts_toward_limit,send_after,expires_at,status,created_at,updated_at) VALUES (%d,%s,%s,%d,%d,%s,%s,%s,%s,%d,%s,%s,'pending',%s,%s)",
			$user_id, (string) $m['kind'], hash( 'sha256', (string) $m['dedupe'] ), (int) ( $m['bout_id'] ?? 0 ), (int) ( $m['event_id'] ?? 0 ),
			mb_substr( (string) ( $m['title'] ?? '' ), 0, 160, 'UTF-8' ), mb_substr( (string) ( $m['body'] ?? '' ), 0, 255, 'UTF-8' ), (string) ( $m['url'] ?? '' ),
			wp_json_encode( $m['payload'] ?? array() ), array_key_exists( 'counts_toward_limit', $m ) ? (int) (bool) $m['counts_toward_limit'] : 1, $send_after, $expires, $now, $now
		);
		return 1 === (int) $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public function exists( int $user_id, string $dedupe ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$this->t['messages']} WHERE user_id=%d AND dedupe_key=%s", $user_id, hash( 'sha256', $dedupe ) ) );
	}

	/** Whether this reader was sent a push about this fight (an announcement or a reminder). */
	public function told_about( int $user_id, int $bout_id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$this->t['messages']} WHERE user_id=%d AND bout_id=%d AND kind IN ('new_bout','reminder_day','reminder_soon') AND status='sent' LIMIT 1", $user_id, $bout_id ) );
	}

	/** Notifications that count toward the daily limit, already sent in the reader's local day. A combined notification counts once. */
	public function sent_today( int $user_id, string $now ): int {
		global $wpdb;
		list( $from, $to ) = Rules::local_day( $now, NotificationConfig::timezone( $user_id ) );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT delivery_id) FROM {$this->t['messages']} WHERE user_id=%d AND status='sent' AND counts_toward_limit=1 AND sent_at>=%s AND sent_at<%s", $user_id, $from, $to ) );
	}

	/** Marks the notification a reader tapped, from the signed id the service worker sends back. */
	public function clicked( int $id, string $signature ): bool {
		global $wpdb;
		if ( $id < 1 || ! hash_equals( self::signature( $id ), $signature ) ) { return false; }
		$delivery = (string) $wpdb->get_var( $wpdb->prepare( "SELECT delivery_id FROM {$this->t['messages']} WHERE id=%d", $id ) );
		$where = '' !== $delivery ? $wpdb->prepare( 'delivery_id=%s', $delivery ) : $wpdb->prepare( 'id=%d', $id );
		$wpdb->query( "UPDATE {$this->t['messages']} SET clicked_at=COALESCE(clicked_at,UTC_TIMESTAMP()),read_at=COALESCE(read_at,UTC_TIMESTAMP()) WHERE $where" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return true;
	}

	public static function signature( int $id ): string {
		return substr( hash_hmac( 'sha256', 'push-click|' . $id, wp_salt( 'auth' ) ), 0, 32 );
	}
}
