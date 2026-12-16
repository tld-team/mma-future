<?php
namespace MMAF\DataEngine\Services\Push\Sources;

use MMAF\DataEngine\Services\Notifications\Config as NotificationConfig;
use MMAF\DataEngine\Services\Notifications\Repository as NotificationRepository;
use MMAF\DataEngine\Services\Notifications\Schema as NotificationSchema;
use MMAF\DataEngine\Services\Push\Composer;
use MMAF\DataEngine\Services\Push\Devices;
use MMAF\DataEngine\Services\Push\Preferences;
use MMAF\DataEngine\Services\Push\Queue;
use MMAF\DataEngine\Services\Push\Rules;
use MMAF\DataEngine\Services\Push\Schema;
use MMAF\DataEngine\Services\Upcoming\Links;
use MMAF\DataEngine\Services\Upcoming\Schema as CalendarSchema;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Fight news for the readers who follow a fighter: a new fight, a fight that is off, and the automatic reminders.
 *
 * Reads the calendar changes the email channel records, through its own cursor, so the email worker and its
 * processed_at stay untouched and push works while email sending is paused.
 */
final class Fights {
	public const CURSOR = 'mmaf_push_change_cursor';
	/** Changes older than this are history, not news: after a long pause push starts from what is new. */
	private const CHANGE_MAX_AGE = 2 * DAY_IN_SECONDS;
	private const BATCH = 200;

	private Queue $queue; private Devices $devices; private NotificationRepository $repo;
	public function __construct() { $this->queue = new Queue(); $this->devices = new Devices(); $this->repo = new NotificationRepository(); }

	/** Turns new calendar changes into queued pushes. Returns how many were queued. */
	public function announcements( float $deadline ): int {
		global $wpdb;
		$changes = NotificationSchema::tables()['changes'];
		$cursor  = get_option( self::CURSOR, null );
		if ( null === $cursor || false === $cursor ) {
			// The first run starts at the newest change: what was recorded before push existed was already emailed.
			update_option( self::CURSOR, (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM {$changes}" ), false ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return 0;
		}
		$cursor = (int) $cursor; $queued = 0; $oldest = gmdate( 'Y-m-d H:i:s', time() - self::CHANGE_MAX_AGE );
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,bout_id,change_type,fingerprint,after_json,created_at FROM {$changes} WHERE id>%d ORDER BY id LIMIT %d", $cursor, self::BATCH ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( $rows as $row ) {
				if ( (string) $row['created_at'] >= $oldest ) { $queued += $this->change( $row ); }
				$cursor = (int) $row['id'];
				update_option( self::CURSOR, $cursor, false );
			}
		} while ( count( $rows ) === self::BATCH && microtime( true ) < $deadline );
		return $queued;
	}

	/** Who hears about one change: followers of either corner, filtered to readers with a device that wants fight news. */
	private function change( array $row ): int {
		$type = (string) $row['change_type'];
		$audience = (string) apply_filters( 'mmaf_push_change_audience', in_array( $type, array( 'new_bout', 'cancelled', 'postponed' ), true ) ? 'followers' : 'none', $type );
		if ( 'followers' !== $audience ) { return 0; }
		$p = json_decode( (string) $row['after_json'], true ) ?: array();
		$fighter_ids = array_values( array_filter( array_map( 'intval', (array) ( $p['notify_fighter_ids'] ?? array( $p['fighter_a_id'] ?? 0, $p['fighter_b_id'] ?? 0 ) ) ) ) );
		$followed = array();
		foreach ( $this->repo->subscribers_for( $fighter_ids ) as $sub ) { $followed[ (int) $sub['user_id'] ][] = (int) $sub['fighter_id']; }
		// A cancellation also reaches readers who asked for that fight's email reminder without following a corner.
		$askers = array_map( 'intval', (array) ( $p['notify_user_ids'] ?? array() ) );
		if ( 'new_bout' !== $type ) { foreach ( $askers as $user_id ) { $followed[ $user_id ] = $followed[ $user_id ] ?? array(); } }
		$count = 0; $now = gmdate( 'Y-m-d H:i:s' ); $bout_id = (int) $row['bout_id'];
		foreach ( $this->devices->reachable( array_keys( $followed ) ) as $user_id ) {
			if ( ! Preferences::wants( $user_id, 'fights' ) ) { continue; }
			$zone = NotificationConfig::timezone( $user_id );
			if ( Rules::event_begun( $p, $zone, $now ) ) { continue; }
			$payload = array_intersect_key( $p, array_flip( array( 'event_id', 'event_title', 'promotion', 'event_date', 'event_datetime_utc', 'bout_id', 'bout_stable_id', 'fighter_a_id', 'fighter_a_name', 'fighter_b_id', 'fighter_b_name', 'weight_class' ) ) );
			$payload['kind'] = $type; $payload['followed_ids'] = array_values( array_unique( $followed[ $user_id ] ) );
			$url = Links::event_url( $payload, $zone );
			if ( 'new_bout' === $type ) {
				$dedupe = 'new_bout|' . ( (string) ( $p['bout_stable_id'] ?? '' ) ?: $bout_id );
				if ( $this->queue->exists( $user_id, $dedupe ) || $this->announced_elsewhere( $user_id, $bout_id, $p ) ) { continue; }
				$text = Composer::new_fights( array( $payload ), $zone );
			} else {
				// "Off" is news only to readers who knew the fight was on.
				if ( ! $this->queue->told_about( $user_id, $bout_id ) && ! in_array( $user_id, $askers, true ) ) { continue; }
				$dedupe = 'off|' . $bout_id . '|' . $type . '|' . $row['fingerprint'];
				$text = Composer::fight_off( $payload, $zone );
			}
			$added = $this->queue->add( $user_id, array(
				'kind' => $type, 'dedupe' => $dedupe, 'bout_id' => $bout_id, 'event_id' => (int) ( $p['event_id'] ?? 0 ),
				'title' => $text['title'], 'body' => $text['body'], 'url' => $url, 'payload' => $payload,
				// A cancelled fight is still worth knowing about until its date has passed.
				'expires_at' => Rules::event_expiry( $p, $zone ),
			) );
			if ( $added ) { ++$count; }
		}
		return $count;
	}

	/**
	 * The same fight can reach the calendar as a second row (an event imported again under a new id).
	 * It is the same news if this reader was pushed about the same two fighters within 30 days and that fight still stands.
	 */
	private function announced_elsewhere( int $user_id, int $bout_id, array $p ): bool {
		global $wpdb;
		$ids  = array_values( array_filter( array( (int) ( $p['fighter_a_id'] ?? 0 ), (int) ( $p['fighter_b_id'] ?? 0 ) ) ) );
		$date = (string) ( $p['event_date'] ?? '' );
		if ( ! $ids || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) { return false; }
		$m = Schema::tables()['messages']; $u = CalendarSchema::tables(); $in = implode( ',', array_map( 'intval', $ids ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT b.fighter_a_id,b.fighter_a_name,b.fighter_b_id,b.fighter_b_name FROM {$m} m JOIN {$u['bouts']} b ON b.id=m.bout_id JOIN {$u['events']} e ON e.id=b.event_id
			WHERE m.user_id=%d AND m.kind='new_bout' AND m.status IN ('pending','sending','sent') AND m.bout_id<>%d AND b.status<>'cancelled' AND e.status NOT IN ('cancelled','postponed')
			AND (b.fighter_a_id IN ($in) OR b.fighter_b_id IN ($in)) AND ABS(DATEDIFF(e.event_date,%s))<=30",
			$user_id, $bout_id, $date
		), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $rows as $other ) { if ( NotificationRepository::same_pair( $other, $p ) ) { return true; } }
		return false;
	}

	/**
	 * Queues the automatic reminders that are due: for every fight in the next two days involving a fighter the reader follows,
	 * or one they asked to be reminded of. One reminder per event, naming each of their fights on it.
	 */
	public function reminders(): int {
		global $wpdb;
		$u = CalendarSchema::tables(); $n = NotificationSchema::tables(); $d = Schema::tables()['devices'];
		$now = gmdate( 'Y-m-d H:i:s' );
		$from = gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ); $to = gmdate( 'Y-m-d', time() + 2 * DAY_IN_SECONDS );
		$visible = "e.hidden=0 AND e.scope_confirmed=1 AND e.status NOT IN ('cancelled','postponed','draft') AND b.hidden=0 AND b.scope_status='confirmed' AND b.status NOT IN ('cancelled','hidden') AND e.event_date BETWEEN %s AND %s";
		$fields  = 'b.id bout_id,b.stable_id bout_stable_id,b.fighter_a_id,b.fighter_a_name,b.fighter_b_id,b.fighter_b_name,b.weight_class,b.bout_order,e.id event_id,e.title event_title,e.promotion,e.event_date,e.event_datetime_utc';
		$reachable = $wpdb->prepare( "SELECT user_id FROM {$d} WHERE status='active' AND key_id=%s", \MMAF\DataEngine\Services\Push\Config::key_id() ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT s.user_id,s.fighter_id followed_id,$fields FROM {$u['bouts']} b JOIN {$u['events']} e ON e.id=b.event_id JOIN {$n['subscriptions']} s ON s.status='active' AND (s.fighter_id=b.fighter_a_id OR s.fighter_id=b.fighter_b_id)
			WHERE $visible AND s.user_id IN ($reachable)
			UNION ALL
			SELECT r.user_id,0 followed_id,$fields FROM {$u['bouts']} b JOIN {$u['events']} e ON e.id=b.event_id JOIN {$n['reminders']} r ON r.bout_id=b.id AND r.status IN ('active','sent')
			WHERE $visible AND r.user_id IN ($reachable)",
			$from, $to, $from, $to
		), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$by_event = array();
		foreach ( $rows as $row ) {
			$key = (int) $row['user_id'] . '|' . (int) $row['event_id'];
			$bout = (int) $row['bout_id'];
			if ( ! isset( $by_event[ $key ][ $bout ] ) ) { $row['followed_ids'] = array(); $by_event[ $key ][ $bout ] = $row; }
			if ( (int) $row['followed_id'] ) { $by_event[ $key ][ $bout ]['followed_ids'][] = (int) $row['followed_id']; }
		}
		$count = 0;
		foreach ( $by_event as $key => $bouts ) {
			$user_id = (int) strtok( $key, '|' );
			if ( ! Preferences::wants( $user_id, 'reminders' ) ) { continue; }
			usort( $bouts, static fn( array $x, array $y ): int => (int) $y['bout_order'] <=> (int) $x['bout_order'] );
			$first = $bouts[0]; $zone = NotificationConfig::timezone( $user_id ); $start = $first['event_datetime_utc'] ?: null;
			$payloads = array_map( static function ( array $b ): array { unset( $b['user_id'], $b['followed_id'] ); $b['kind'] = 'reminder'; return $b; }, $bouts );
			foreach ( Rules::reminder_times( (string) $first['event_date'], $start, $zone ) as $which => $time ) {
				if ( ! $time || $time['due'] > $now || $time['expires'] <= $now ) { continue; }
				$kind   = 'reminder_' . $which;
				// Keyed on the event's date and start: a card that moves gets a new reminder at its new time.
				$dedupe = $kind . '|' . (int) $first['event_id'] . '|' . $first['event_date'] . '|' . (string) $start;
				if ( $this->queue->exists( $user_id, $dedupe ) ) { continue; }
				$text = 'day' === $which ? Composer::reminder_day( $payloads, $zone, $now ) : Composer::reminder_soon( $payloads, $zone );
				$added = $this->queue->add( $user_id, array(
					'kind' => $kind, 'dedupe' => $dedupe, 'bout_id' => (int) $first['bout_id'], 'event_id' => (int) $first['event_id'],
					'title' => $text['title'], 'body' => $text['body'], 'url' => Links::event_url( $first, $zone ),
					'payload' => array( 'event_id' => (int) $first['event_id'], 'event_date' => (string) $first['event_date'], 'event_datetime_utc' => $start, 'bouts' => $payloads ),
					'expires_at' => $time['expires'], 'counts_toward_limit' => false,
				) );
				if ( $added ) { ++$count; }
			}
		}
		return $count;
	}

	/**
	 * Whether a queued fight message still says something true when it is about to go out.
	 * A reminder whose event moved is dropped (the new time has its own); an announcement whose fight was withdrawn or began is dropped.
	 */
	public static function still_valid( array $message, int $user_id, string $now ): bool {
		global $wpdb;
		$p = json_decode( (string) $message['payload_json'], true ) ?: array();
		$u = CalendarSchema::tables();
		$kind = (string) $message['kind'];
		if ( in_array( $kind, array( 'reminder_day', 'reminder_soon' ), true ) ) {
			$e = $wpdb->get_row( $wpdb->prepare( "SELECT event_date,event_datetime_utc,status,hidden FROM {$u['events']} WHERE id=%d", (int) $message['event_id'] ), ARRAY_A );
			return $e && ! (int) $e['hidden'] && ! in_array( $e['status'], array( 'cancelled', 'postponed', 'draft' ), true )
				&& (string) $e['event_date'] === (string) ( $p['event_date'] ?? '' ) && (string) $e['event_datetime_utc'] === (string) ( $p['event_datetime_utc'] ?? '' );
		}
		if ( \MMAF\DataEngine\Services\Notifications\UfcNotice::KIND === $kind ) {
			return \MMAF\DataEngine\Services\Notifications\UfcNotice::still_valid( $p, ( new NotificationRepository() )->active_fighter_ids( $user_id ) );
		}
		if ( 'new_bout' === $kind ) {
			$c = ( new \MMAF\DataEngine\Services\Notifications\Reminders() )->bout_context( (int) $message['bout_id'] );
			return $c && ! (int) $c['event_hidden'] && ! (int) $c['hidden'] && ! in_array( $c['event_status'], array( 'cancelled', 'postponed', 'draft' ), true )
				&& ! in_array( $c['status'], array( 'cancelled', 'hidden' ), true ) && ! Rules::event_begun( $c, NotificationConfig::timezone( $user_id ), $now );
		}
		return true;
	}
}
