<?php
namespace MMAF\DataEngine\Services\Notifications;

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Repository {
	private array $t;
	public function __construct() { $this->t = Schema::tables(); }
	public function tables(): array { return $this->t; }

	public function active_fighter_ids( int $user_id ): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT fighter_id FROM {$this->t['subscriptions']} WHERE user_id=%d AND status='active' ORDER BY id", $user_id ) ) ?: array() );
	}

	public function subscribers_for( array $fighter_ids ): array {
		global $wpdb;
		$fighter_ids = array_values( array_unique( array_filter( array_map( 'absint', $fighter_ids ) ) ) );
		if ( ! $fighter_ids ) { return array(); }
		$in = implode( ',', $fighter_ids );
		return $wpdb->get_results( "SELECT user_id,fighter_id FROM {$this->t['subscriptions']} WHERE status='active' AND fighter_id IN ($in)", ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public function add_item( int $user_id, int $bout_id, string $kind, string $dedupe_key, array $payload, ?int $change_id = null, ?string $due_at = null ): bool {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$sql = $wpdb->prepare(
			"INSERT INTO {$this->t['items']} (user_id,change_id,bout_id,kind,dedupe_key,payload_json,due_at,status,created_at,updated_at) VALUES (%d,%s,%d,%s,%s,%s,%s,'pending',%s,%s) ON DUPLICATE KEY UPDATE change_id=IF(status='cancelled',VALUES(change_id),change_id),bout_id=IF(status='cancelled',VALUES(bout_id),bout_id),kind=IF(status='cancelled',VALUES(kind),kind),payload_json=IF(status='cancelled',VALUES(payload_json),payload_json),due_at=IF(status='cancelled',VALUES(due_at),due_at),message_id=IF(status='cancelled',NULL,message_id),status=IF(status='cancelled','pending',status),updated_at=IF(status='cancelled',VALUES(updated_at),updated_at)",
			$user_id, $change_id ?: null, $bout_id, $kind, $dedupe_key, wp_json_encode( $payload ), $due_at ?: $now, $now, $now
		);
		return (int) $wpdb->query( $sql ) > 0;
	}

	/**
	 * Queues the "new fight" announcement at most once per reader per fight.
	 * The existence check is deliberately independent of the dedupe key: earlier releases built that key two different ways,
	 * so only the row itself says reliably whether this reader has been told.
	 */
	public function add_new_bout_item( int $user_id, int $bout_id, array $payload, ?int $change_id = null, ?string $due_at = null ): bool {
		global $wpdb;
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$this->t['items']} WHERE user_id=%d AND bout_id=%d AND kind='new_bout' AND status<>'cancelled' LIMIT 1", $user_id, $bout_id ) ) ) { return false; }
		if ( $this->announced_elsewhere( $user_id, $bout_id, $payload ) ) { return false; }
		return $this->add_item( $user_id, $bout_id, 'new_bout', hash( 'sha256', 'new_bout|' . (string) ( $payload['bout_stable_id'] ?? $bout_id ) ), $payload, $change_id, $due_at );
	}

	/**
	 * The same fight can reach the calendar as a second row, for instance when an event is imported again under a new source id.
	 * It is the same news if this reader was already told about the same two fighters within 30 days and that fight still stands.
	 * A fight that was cancelled or postponed and is booked again is news, so it is announced.
	 * A row the import withdrew (hidden) still counts as told: a card that drops a fight in one scrape and lists it again in the next must not announce it twice.
	 */
	private function announced_elsewhere( int $user_id, int $bout_id, array $payload ): bool {
		global $wpdb;
		$ids  = array_values( array_filter( array( (int) ( $payload['fighter_a_id'] ?? 0 ), (int) ( $payload['fighter_b_id'] ?? 0 ) ) ) );
		$date = (string) ( $payload['event_date'] ?? '' );
		if ( ! $ids || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) { return false; }
		$u    = \MMAF\DataEngine\Services\Upcoming\Schema::tables();
		$in   = implode( ',', array_map( 'intval', $ids ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT b.fighter_a_id,b.fighter_a_name,b.fighter_b_id,b.fighter_b_name FROM {$this->t['items']} i JOIN {$u['bouts']} b ON b.id=i.bout_id JOIN {$u['events']} e ON e.id=b.event_id
			WHERE i.user_id=%d AND i.kind='new_bout' AND i.status<>'cancelled' AND i.bout_id<>%d AND b.status<>'cancelled' AND e.status NOT IN ('cancelled','postponed')
			AND (b.fighter_a_id IN ($in) OR b.fighter_b_id IN ($in)) AND ABS(DATEDIFF(e.event_date,%s))<=30",
			$user_id, $bout_id, $date
		), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $rows as $row ) { if ( self::same_pair( $row, $payload ) ) { return true; } }
		return false;
	}

	/** Two fights between the same two fighters, in either order. A linked corner compares by fighter id, an unlinked one by name. */
	public static function same_pair( array $x, array $y ): bool {
		$corner = static function ( array $row, string $side ): array {
			return array( (int) ( $row[ "fighter_{$side}_id" ] ?? 0 ), mb_strtolower( trim( (string) preg_replace( '/\s+/', ' ', (string) ( $row[ "fighter_{$side}_name" ] ?? '' ) ) ) ) );
		};
		$same = static fn( array $p, array $q ): bool => $p[0] && $q[0] ? $p[0] === $q[0] : ( '' !== $p[1] && $p[1] === $q[1] );
		list( $xa, $xb ) = array( $corner( $x, 'a' ), $corner( $x, 'b' ) );
		list( $ya, $yb ) = array( $corner( $y, 'a' ), $corner( $y, 'b' ) );
		return ( $same( $xa, $ya ) && $same( $xb, $yb ) ) || ( $same( $xa, $yb ) && $same( $xb, $ya ) );
	}

	/** Whether today's announcement slot is taken. Reminders have their own channel and never count. */
	public function user_has_daily_message( int $user_id, string $local_day ): bool {
		global $wpdb;
		$guard = (string) get_user_meta( $user_id, '_mmaf_notification_slot_guard_until', true );
		if ( $guard && strtotime( $guard . ' UTC' ) > time() ) { return true; }
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$this->t['messages']} WHERE user_id=%d AND digest_day=%s AND status IN ('reserved','sending','accepted','delivered','needs_review','retry') LIMIT 1", $user_id, $local_day ) );
	}

	public function next_local_nine_utc( int $user_id, int $days = 1 ): string {
		$zone = new \DateTimeZone( Config::timezone( $user_id ) );
		$local = new \DateTimeImmutable( 'now', $zone );
		$target = $local->modify( '+' . max( 0, $days ) . ' day' )->setTime( 9, 0 );
		if ( 0 === $days && $target <= $local ) { $target = $target->modify( '+1 day' ); }
		return $target->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	public function public_fighter( int $fighter_id ): ?array {
		global $wpdb;
		$table = \MMAF\DataEngine\Migrations\Schema::table_names()['fighters'];
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id,display_name,wp_post_id,is_public,in_ufc FROM $table WHERE id=%d AND deleted_soft=0", $fighter_id ), ARRAY_A );
		// Any public profile: a fighter who left the ranking keeps his page, so emails still link to it.
		if ( ! $row || empty( $row['is_public'] ) || empty($row['wp_post_id']) || 'publish'!==get_post_status((int)$row['wp_post_id']) ) { return null; }
		$row['profile_url'] = get_permalink( (int) $row['wp_post_id'] );
		return $row;
	}

	/**
	 * The ids among $ids a reader may start following: fighters on the active public ranking (the overall list),
	 * except a confirmed UFC signing, who keeps his place only until the next activation and whose UFC fights are not announced.
	 * Existing follows are not touched by this rule.
	 */
	public function followable_ids( array $ids ): array {
		global $wpdb;
		$run = ( new \MMAF\DataEngine\Repositories\RankingRunRepository() )->get_active_ranking_run_id();
		$ranked = $run ? ( new \MMAF\DataEngine\Repositories\PublicReadRepository() )->ranked_among( (int) $run, $ids ) : array();
		if ( ! $ranked ) { return array(); }
		$table = \MMAF\DataEngine\Migrations\Schema::table_names()['fighters'];
		$signed = array_map( 'intval', $wpdb->get_col( "SELECT id FROM $table WHERE in_ufc=1 AND id IN (" . implode( ',', array_map( 'intval', $ranked ) ) . ')' ) ?: array() ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_values( array_diff( $ranked, $signed ) );
	}

	public function has_active_reminder( int $user_id, int $bout_id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$this->t['reminders']} WHERE user_id=%d AND bout_id=%d AND status='active' LIMIT 1", $user_id, $bout_id ) );
	}

	/** What one calendar import means for followers, for the admin's confirmation message. */
	public function import_summary( int $import_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT change_type,bout_id,after_json FROM {$this->t['changes']} WHERE import_id=%d", $import_id ), ARRAY_A ) ?: array();
		$new = array(); $off = array(); $quiet = array(); $fighter_ids = array(); $askers = array();
		foreach ( $rows as $row ) {
			$p        = json_decode( (string) $row['after_json'], true ) ?: array();
			$audience = Config::change_audience( (string) $row['change_type'] );
			if ( 'followers' === $audience ) {
				$new[ (int) $row['bout_id'] ] = true;
				foreach ( (array) ( $p['notify_fighter_ids'] ?? array( $p['fighter_a_id'] ?? 0, $p['fighter_b_id'] ?? 0 ) ) as $fighter_id ) { $fighter_ids[] = (int) $fighter_id; }
			} elseif ( 'reminders' === $audience ) {
				$off[ (int) $row['bout_id'] ] = true;
				foreach ( (array) ( $p['notify_user_ids'] ?? array() ) as $user_id ) { $askers[ (int) $user_id ] = true; }
			} else {
				$quiet[ (int) $row['bout_id'] ] = true;
			}
		}
		$followers = array_unique( array_map( 'intval', wp_list_pluck( $this->subscribers_for( $fighter_ids ), 'user_id' ) ) );
		return array(
			'new_bouts'       => count( $new ),
			'off_bouts'       => count( array_diff_key( $off, $new ) ),
			'quiet_bouts'     => count( array_diff_key( $quiet, $new, $off ) ),
			'followers'       => count( $followers ),
			'reminder_owners' => count( $askers ),
		);
	}

	public function notification_allowed( int $user_id ): bool {
		$user = get_userdata( $user_id );
		return $user && Config::feature_enabled() && Config::user_enabled( $user_id ) && Config::email_verified( $user_id ) && ! get_user_meta( $user_id, '_mmaf_notifications_unsubscribed_at', true );
	}
}
