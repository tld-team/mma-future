<?php
namespace MMAF\DataEngine\Services\Push;

use MMAF\DataEngine\Services\Notifications\Config as NotificationConfig;
use MMAF\DataEngine\Services\Push\Sources\Fights;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Runs after the email worker on every supervisor minute: queues what is new, then sends what is due.
 * Holds its own lock, so it never waits for the email worker or blocks it.
 */
final class Worker {
	private const LOCK = 'mmaf_push_worker_lock';
	private const MAX_ATTEMPTS = 5;
	private array $t; private Queue $queue; private Devices $devices; private ?Transport $transport = null; private string $lock_token = '';
	public function __construct() { $this->t = Schema::tables(); $this->queue = new Queue(); $this->devices = new Devices(); }

	/** @return array{status:string,queued?:int,sent?:int} */
	public function run( int $seconds = 20 ): array {
		if ( ! Config::feature_enabled() || Config::sending_paused() ) { return array( 'status' => 'paused' ); }
		if ( ! $this->acquire_lock() ) { return array( 'status' => 'locked' ); }
		$deadline = microtime( true ) + max( 5, $seconds );
		try {
			$fights = new Fights();
			$queued = $fights->announcements( $deadline ) + $fights->reminders();
			$sent   = $this->send_due( $deadline );
			$this->cleanup();
			update_option( 'mmaf_push_worker_last_run', gmdate( 'Y-m-d H:i:s' ), false );
			return array( 'status' => 'ok', 'queued' => $queued, 'sent' => $sent );
		} finally { $this->release_lock(); }
	}

	/** Sends what is due, reader by reader, until the time budget runs out. Returns the number of notifications delivered. */
	public function send_due( float $deadline ): int {
		global $wpdb;
		$users = array_map( 'intval', $wpdb->get_col( "SELECT user_id FROM {$this->t['messages']} WHERE status='pending' AND send_after<=UTC_TIMESTAMP() GROUP BY user_id ORDER BY MIN(send_after) LIMIT 100" ) ?: array() ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sent = 0;
		foreach ( $users as $user_id ) {
			if ( microtime( true ) >= $deadline ) { break; }
			$sent += $this->send_user( $user_id );
		}
		return $sent;
	}

	private function send_user( int $user_id ): int {
		global $wpdb;
		$now  = gmdate( 'Y-m-d H:i:s' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->t['messages']} WHERE user_id=%d AND status='pending' AND send_after<=%s ORDER BY id", $user_id, $now ), ARRAY_A ) ?: array();
		$user = get_userdata( $user_id );
		if ( ! $user ) { $this->close( wp_list_pluck( $rows, 'id' ), 'cancelled', 'no_user' ); return 0; }
		// Staging sends only to the test group, as sports email does.
		if ( ! NotificationConfig::recipient_allowed( (string) $user->user_email ) ) { $this->close( wp_list_pluck( $rows, 'id' ), 'skipped', 'staging_recipient_blocked' ); return 0; }
		$devices = $this->devices->active( $user_id );
		if ( ! $devices ) { $this->close( wp_list_pluck( $rows, 'id' ), 'skipped', 'no_device' ); return 0; }
		$zone = NotificationConfig::timezone( $user_id ); $morning = Rules::next_morning( $now, $zone ); $quiet = Rules::quiet( $now, $zone );
		$groups = array();
		foreach ( $rows as $row ) {
			$id = (int) $row['id'];
			if ( (string) $row['expires_at'] <= $now ) { $this->close( array( $id ), 'expired', 'expired' ); continue; }
			if ( ! Preferences::wants( $user_id, Preferences::group( (string) $row['kind'] ) ) ) { $this->close( array( $id ), 'cancelled', 'switched_off' ); continue; }
			if ( ! Fights::still_valid( $row, $user_id, $now ) ) { $this->close( array( $id ), 'cancelled', 'no_longer_valid' ); continue; }
			// The reader may have changed time zone since this was queued; "Starting soon" was timed for a waking hour and goes as it is.
			if ( $quiet && 'reminder_soon' !== $row['kind'] ) { $this->defer( $row, $morning, 'quiet_hours' ); continue; }
			// Announcements due together become one notification; everything else goes on its own.
			$groups[ 'new_bout' === $row['kind'] ? 'new_bout' : 'm' . $id ][] = $row;
		}
		$sent = 0; $used = null;
		foreach ( $groups as $group ) {
			if ( (int) $group[0]['counts_toward_limit'] ) {
				$used = $used ?? $this->queue->sent_today( $user_id, $now );
				if ( $used >= Config::daily_limit() ) { foreach ( $group as $row ) { $this->defer( $row, $morning, 'daily_limit' ); } continue; }
			}
			if ( $this->deliver( $user_id, $group, $devices, $zone ) ) { ++$sent; if ( (int) $group[0]['counts_toward_limit'] ) { ++$used; } }
		}
		return $sent;
	}

	/**
	 * Sends one notification (one message, or several announcements as one) to every device of the reader.
	 * Delivered if at least one device took it. When none did and every refusal was temporary, it is tried again later.
	 */
	public function deliver( int $user_id, array $group, array $devices, string $zone ): bool {
		global $wpdb;
		$ids  = array_map( 'intval', wp_list_pluck( $group, 'id' ) );
		$head = $group[0];
		$title = (string) $head['title']; $body = (string) $head['body']; $url = (string) $head['url'];
		if ( count( $group ) > 1 ) {
			$text  = Composer::new_fights( array_map( static fn( array $r ): array => json_decode( (string) $r['payload_json'], true ) ?: array(), $group ), $zone );
			$title = $text['title']; $body = $text['body']; $url = home_url( '/account/' );
		}
		$in = implode( ',', $ids );
		$claimed = (int) $wpdb->query( "UPDATE {$this->t['messages']} SET status='sending',attempts=attempts+1,updated_at=UTC_TIMESTAMP() WHERE id IN ($in) AND status IN ('pending')" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $claimed !== count( $ids ) ) { $wpdb->query( "UPDATE {$this->t['messages']} SET status='pending' WHERE id IN ($in) AND status='sending'" ); return false; } // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$now = gmdate( 'Y-m-d H:i:s' );
		$expires = min( array_map( static fn( array $r ): string => (string) $r['expires_at'], $group ) );
		$payload = (string) wp_json_encode( array(
			'title' => $title, 'body' => $body, 'url' => $url ?: home_url( '/' ),
			'tag'   => self::tag( $head ), 'icon' => Module::icon_url( 192 ),
			'id'    => (int) $head['id'], 'sig' => Queue::signature( (int) $head['id'] ), 'click' => rest_url( 'mma-future/v1/notifications/push/clicked' ),
			'ts'    => time() * 1000,
		), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$urgency = in_array( $head['kind'], array( 'reminder_day', 'reminder_soon' ), true ) ? 'high' : 'normal';
		$ttl = max( 60, strtotime( $expires . ' UTC' ) - time() );
		$this->transport = $this->transport ?? new Transport();
		$delivered = 0; $retry = 0; $wait = 300; $error = '';
		foreach ( $devices as $device ) {
			$result = $this->transport->send( $device, $payload, $ttl, $urgency, self::topic( $head ) );
			if ( 'sent' === $result['status'] ) { ++$delivered; $this->devices->delivered( (int) $device['id'] ); continue; }
			$error = (string) ( $result['error'] ?? $result['status'] );
			if ( 'gone' === $result['status'] ) { $this->devices->gone( (int) $device['id'], $error ); }
			elseif ( 'retry' === $result['status'] ) { ++$retry; $wait = max( $wait, (int) ( $result['retry_after'] ?? 300 ) ); }
			else { $this->devices->failed( (int) $device['id'], $error ); }
		}
		if ( $delivered ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$this->t['messages']} SET status='sent',delivery_id=%s,devices_sent=%d,sent_at=%s,error=NULL,updated_at=%s WHERE id IN ($in)", str_replace( '-', '', wp_generate_uuid4() ), $delivered, $now, $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return true;
		}
		$attempts = (int) $head['attempts'] + 1; $next = gmdate( 'Y-m-d H:i:s', time() + $wait * $attempts );
		$again = $retry && $attempts < self::MAX_ATTEMPTS && $next < $expires;
		$wpdb->query( $wpdb->prepare( "UPDATE {$this->t['messages']} SET status=%s,send_after=IF(%d,%s,send_after),error=%s,updated_at=%s WHERE id IN ($in)", $again ? 'pending' : 'failed', $again ? 1 : 0, $next, substr( $error, 0, 120 ), $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return false;
	}

	/**
	 * A push sent right away to every device of one reader, outside the queue's rules: the "Send a test" buttons.
	 *
	 * @return array{status:string,devices:int,error?:string}
	 */
	public function send_test( int $user_id ): array {
		global $wpdb;
		if ( ! Config::feature_enabled() ) { return array( 'status' => 'off', 'devices' => 0 ); }
		$user = get_userdata( $user_id );
		if ( ! $user || ! NotificationConfig::recipient_allowed( (string) $user->user_email ) ) { return array( 'status' => 'skipped', 'devices' => 0, 'error' => 'staging_recipient_blocked' ); }
		$devices = $this->devices->active( $user_id );
		if ( ! $devices ) { return array( 'status' => 'skipped', 'devices' => 0, 'error' => 'no_device' ); }
		$text = Composer::test(); $now = gmdate( 'Y-m-d H:i:s' );
		$this->queue->add( $user_id, array( 'kind' => 'test', 'dedupe' => 'test|' . wp_generate_uuid4(), 'title' => $text['title'], 'body' => $text['body'], 'url' => home_url( '/account/' ) . '#push', 'payload' => array(), 'send_after' => $now, 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ), 'counts_toward_limit' => false ) );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->t['messages']} WHERE user_id=%d AND kind='test' AND status='pending' ORDER BY id DESC LIMIT 1", $user_id ), ARRAY_A );
		if ( ! $row ) { return array( 'status' => 'failed', 'devices' => 0, 'error' => 'not_queued' ); }
		$ok = $this->deliver( $user_id, array( $row ), $devices, NotificationConfig::timezone( $user_id ) );
		$after = $wpdb->get_row( $wpdb->prepare( "SELECT status,devices_sent,error FROM {$this->t['messages']} WHERE id=%d", (int) $row['id'] ), ARRAY_A );
		if ( ! $ok && $after && 'pending' === $after['status'] ) { $this->close( array( (int) $row['id'] ), 'failed', (string) $after['error'] ); }
		return $ok ? array( 'status' => 'sent', 'devices' => (int) $after['devices_sent'] ) : array( 'status' => 'failed', 'devices' => 0, 'error' => (string) ( $after['error'] ?? '' ) );
	}

	/** Reminders about one event replace each other on the device; announcements stack. */
	private static function tag( array $m ): string {
		$kind = (string) $m['kind'];
		if ( in_array( $kind, array( 'reminder_day', 'reminder_soon' ), true ) ) { return 'mmaf-event-' . (int) $m['event_id']; }
		return 'mmaf-' . $kind . '-' . (int) $m['id'];
	}

	private static function topic( array $m ): string {
		return in_array( (string) $m['kind'], array( 'reminder_day', 'reminder_soon' ), true ) ? 'event-' . (int) $m['event_id'] : '';
	}

	private function defer( array $row, string $until, string $reason ): void {
		global $wpdb;
		$expired = $until >= (string) $row['expires_at'];
		$wpdb->update( $this->t['messages'], array( 'status' => $expired ? 'expired' : 'pending', 'send_after' => $expired ? $row['send_after'] : $until, 'error' => $reason, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $row['id'] ) );
	}

	private function close( array $ids, string $status, string $reason ): void {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', $ids ) );
		if ( ! $ids ) { return; }
		$wpdb->query( $wpdb->prepare( "UPDATE {$this->t['messages']} SET status=%s,error=%s,updated_at=UTC_TIMESTAMP() WHERE id IN (" . implode( ',', $ids ) . ')', $status, $reason ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Hourly: a send interrupted mid-way is not repeated blindly, old messages and long-dead devices go. */
	private function cleanup(): void {
		global $wpdb;
		if ( (int) get_option( 'mmaf_push_cleanup_at', 0 ) > time() - HOUR_IN_SECONDS ) { return; }
		update_option( 'mmaf_push_cleanup_at', time(), false );
		$wpdb->query( "UPDATE {$this->t['messages']} SET status='failed',error='interrupted',updated_at=UTC_TIMESTAMP() WHERE status='sending' AND updated_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 10 MINUTE)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE FROM {$this->t['messages']} WHERE created_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 90 DAY)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE FROM {$this->t['devices']} WHERE status<>'active' AND updated_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 30 DAY)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private function acquire_lock(): bool {
		$this->lock_token = wp_generate_uuid4();
		$value = wp_json_encode( array( 'token' => $this->lock_token, 'expires' => time() + 120 ) );
		if ( add_option( self::LOCK, $value, '', false ) ) { return true; }
		$current = json_decode( (string) get_option( self::LOCK, '' ), true );
		if ( (int) ( $current['expires'] ?? 0 ) < time() ) { delete_option( self::LOCK ); return add_option( self::LOCK, $value, '', false ); }
		return false;
	}

	private function release_lock(): void {
		$current = json_decode( (string) get_option( self::LOCK, '' ), true );
		if ( $this->lock_token && hash_equals( $this->lock_token, (string) ( $current['token'] ?? '' ) ) ) { delete_option( self::LOCK ); }
	}
}
