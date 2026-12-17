<?php
namespace MMAF\DataEngine\Services\Upcoming;

use MMAF\DataEngine\Migrations\Schema as CanonicalSchema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Results for calendar events that have already taken place, read from the canonical results lane.
 *
 * Only an exact identity counts: a calendar bout gets a result when its Tapology bout id is the source of exactly one
 * canonical bout with a final outcome, and the winner is placed by Tapology fighter id (else canonical fighter id),
 * never by name or by the A/B order. Anything less stays "Result pending". Nothing is written: the join runs on read,
 * so a result shows as soon as the regular import stores it, and a later correction replaces it the same way.
 */
final class Results {
	/** After this many days without a result, the calendar stops promising one. */
	public const NO_RESULT_AFTER_DAYS = 14;
	private const FINAL_STATUSES = array( 'valid', 'completed' );
	private const OUTCOMES = array( 'win_loss', 'draw', 'no_contest' );
	private const METHODS = array( 'ko_tko' => 'KO/TKO', 'submission' => 'Submission', 'decision' => 'Decision', 'dq' => 'DQ' );

	private array $tables;

	public function __construct() {
		$this->tables = CanonicalSchema::table_names();
	}

	/**
	 * Adds results to past calendar events (rows from Repository::public_events_between(), with their bouts).
	 * Each event gets 'result' (state, label, note); each bout gets 'result' (winner a|b|null, text, known).
	 * Canonical bouts of the same event that the announced card did not list are appended with 'late' => true.
	 *
	 * @param array $events Past events only.
	 * @param array $ages   Event id => whole days since the event's day (yesterday = 1).
	 */
	public function attach( array $events, array $ages ): array {
		if ( ! $events ) {
			return $events;
		}
		$source_bout_ids = array();
		$source_event_ids = array();
		foreach ( $events as $event ) {
			if ( self::is_tapology_event( $event['source_event_id'] ?? null ) ) {
				$source_event_ids[] = (string) $event['source_event_id'];
			}
			foreach ( $event['bouts'] ?? array() as $bout ) {
				if ( self::is_tapology_bout( $bout['source_bout_id'] ?? null ) ) {
					$source_bout_ids[] = (string) $bout['source_bout_id'];
				}
			}
		}
		$by_source = $this->bouts_by_source( $source_bout_ids );
		$canonical_events = $this->canonical_events( $source_event_ids );
		$event_bouts = $this->bouts_of_events( array_column( $canonical_events, 'id' ) );
		$by_event = self::group( $event_bouts );
		$participants = $this->participants( array_merge( array_keys( $event_bouts ), array_map( static fn( array $bout ): int => (int) $bout['id'], array_filter( $by_source ) ) ) );
		foreach ( $events as &$event ) {
			$stale = ( $ages[ (int) $event['id'] ] ?? 0 ) >= self::NO_RESULT_AFTER_DAYS;
			$matched = array();
			$known = 0;
			$canonical_event = $canonical_events[ (string) ( $event['source_event_id'] ?? '' ) ] ?? null;
			$listed = array();
			foreach ( $event['bouts'] as &$bout ) {
				$source = (string) ( $bout['source_bout_id'] ?? '' );
				$listed[ $source ] = true;
				$canonical = $by_source[ $source ] ?? null;
				$result = $canonical ? self::calendar_result( $bout, $canonical, $participants[ (int) $canonical['id'] ] ?? array() ) : null;
				// The results import leaves cancelled bouts out, but its event evidence names them by the same bout id.
				if ( ! $result && ! $canonical && isset( $canonical_event['cancelled'][ $source ] ) ) {
					$result = array( 'winner' => null, 'text' => 'Cancelled', 'known' => true );
				}
				if ( $canonical ) {
					$matched[ (int) $canonical['id'] ] = true;
				}
				$bout['result'] = $result ?? self::unresolved( $stale );
				$known += $result ? 1 : 0;
			}
			unset( $bout );
			foreach ( $canonical_event ? $by_event[ $canonical_event['id'] ] ?? array() : array() as $canonical ) {
				if ( isset( $matched[ (int) $canonical['id'] ] ) || array_intersect_key( $listed, array_flip( array_filter( explode( ',', (string) $canonical['source_ids'] ) ) ) ) ) {
					continue;
				}
				$late = self::late_bout( $canonical, $participants[ (int) $canonical['id'] ] ?? array(), (int) $event['id'] );
				if ( $late ) {
					$event['bouts'][] = $late;
					$known++;
				}
			}
			$event['result'] = self::event_state( count( $event['bouts'] ), $known, $stale );
		}
		unset( $event );
		return $events;
	}

	private static function event_state( int $bouts, int $known, bool $stale ): array {
		if ( $bouts && $known === $bouts ) {
			return array( 'state' => 'final', 'label' => 'Final', 'note' => null );
		}
		if ( $known ) {
			return array( 'state' => 'partial', 'label' => $stale ? 'Partial results' : 'Results incoming', 'note' => null );
		}
		if ( $stale ) {
			return array( 'state' => 'none', 'label' => 'No result recorded', 'note' => null );
		}
		return array( 'state' => 'pending', 'label' => 'Result pending', 'note' => 'Results appear here once they are confirmed.' );
	}

	private static function unresolved( bool $stale ): array {
		return array( 'winner' => null, 'text' => $stale ? 'No result recorded' : 'Result pending', 'known' => false );
	}

	/** The canonical outcome placed on the calendar bout's own sides, or null when any link in the chain is missing. */
	private static function calendar_result( array $bout, array $canonical, array $participants ): ?array {
		if ( 'excluded_cancelled' === $canonical['status'] ) {
			return array( 'winner' => null, 'text' => 'Cancelled', 'known' => true );
		}
		if ( ! in_array( $canonical['status'], self::FINAL_STATUSES, true ) || ! in_array( $canonical['result_type'], self::OUTCOMES, true ) ) {
			return null;
		}
		$winner = null;
		if ( 'win_loss' === $canonical['result_type'] ) {
			$winners = array_values( array_filter( $participants, array( self::class, 'won' ) ) );
			$losers = array_values( array_filter( $participants, static fn( array $p ): bool => ! self::won( $p ) ) );
			if ( 1 !== count( $winners ) ) {
				return null;
			}
			$winner = self::side( $bout, $winners[0] );
			$loser = $losers ? self::side( $bout, $losers[0] ) : null;
			// A winner who cannot be placed, or whose opponent lands on the same side, is not shown.
			if ( null === $winner || ( $losers && $loser !== ( 'a' === $winner ? 'b' : 'a' ) ) ) {
				return null;
			}
		}
		return array( 'winner' => $winner, 'text' => self::text( $canonical ), 'known' => true );
	}

	/** A bout the results import recorded for this event that the announced card did not list. */
	private static function late_bout( array $canonical, array $participants, int $event_id ): ?array {
		if ( ! in_array( $canonical['status'], self::FINAL_STATUSES, true ) || ! in_array( $canonical['result_type'], self::OUTCOMES, true ) ) {
			return null;
		}
		$by_role = array();
		foreach ( $participants as $participant ) {
			$by_role[ $participant['participant_role'] ] = $participant;
		}
		if ( ! isset( $by_role['fighter_a'], $by_role['fighter_b'] ) || '' === trim( (string) $by_role['fighter_a']['name'] ) || '' === trim( (string) $by_role['fighter_b']['name'] ) ) {
			return null;
		}
		$winner = null;
		if ( 'win_loss' === $canonical['result_type'] ) {
			$a = self::won( $by_role['fighter_a'] );
			$b = self::won( $by_role['fighter_b'] );
			if ( $a === $b ) {
				return null;
			}
			$winner = $a ? 'a' : 'b';
		}
		$row = array(
			'id' => 0, 'event_id' => $event_id, 'bout_order' => 10000 + (int) $canonical['bout_order'], 'weight_class' => $canonical['weight_class'] ?: null,
			'status' => 'confirmed', 'late' => true,
			'result' => array( 'winner' => $winner, 'text' => self::text( $canonical ), 'known' => true ),
		);
		foreach ( array( 'a' => 'fighter_a', 'b' => 'fighter_b' ) as $side => $role ) {
			$row[ "fighter_{$side}_id" ] = (int) ( $by_role[ $role ]['fighter_id'] ?? 0 );
			$row[ "fighter_{$side}_name" ] = trim( (string) $by_role[ $role ]['name'] );
			$row[ "fighter_{$side}_url" ] = null;
			$row[ "fighter_{$side}_profile_url" ] = null;
		}
		return $row;
	}

	private static function won( array $participant ): bool {
		return '1' === (string) $participant['is_winner'] || ( null === $participant['is_winner'] && 'win' === $participant['result_for_fighter'] );
	}

	/** Which side of the calendar bout a canonical participant is: Tapology fighter id first, canonical fighter id second. */
	private static function side( array $bout, array $participant ): ?string {
		$source = (string) ( $participant['source_fighter_id'] ?? '' );
		$fighter = (int) ( $participant['fighter_id'] ?? 0 );
		$sides = array();
		foreach ( array( 'a', 'b' ) as $side ) {
			$own_source = (string) ( $bout[ "fighter_{$side}_source_id" ] ?? '' );
			$own_id = (int) ( $bout[ "fighter_{$side}_id" ] ?? 0 );
			if ( ( '' !== $source && $source === $own_source ) || ( $fighter && $fighter === $own_id && ( '' === $source || '' === $own_source ) ) ) {
				$sides[] = $side;
			}
		}
		return 1 === count( $sides ) ? $sides[0] : null;
	}

	/** "KO/TKO (Punches) · R2 · 3:14", "Draw · Decision", "No contest". */
	private static function text( array $bout ): string {
		$parts = array();
		if ( 'draw' === $bout['result_type'] ) {
			$parts[] = 'Draw';
		} elseif ( 'no_contest' === $bout['result_type'] ) {
			$parts[] = 'No contest';
		}
		$method = self::METHODS[ (string) $bout['method_category'] ] ?? null;
		$detail = trim( (string) $bout['method_detail'] );
		if ( $method ) {
			$parts[] = $method . ( '' !== $detail && 0 !== strcasecmp( $detail, $method ) ? ' (' . $detail . ')' : '' );
		}
		if ( (int) $bout['round_number'] > 0 ) {
			$parts[] = 'R' . (int) $bout['round_number'];
		}
		if ( preg_match( '/^\d{1,2}:\d{2}$/', trim( (string) $bout['time_in_round'] ) ) ) {
			$parts[] = trim( (string) $bout['time_in_round'] );
		}
		return implode( ' · ', $parts );
	}

	/** Tapology bout id => canonical bout; an id claimed by two canonical bouts is ambiguous and maps to nothing. */
	private function bouts_by_source( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( $ids ) );
		if ( ! $ids ) {
			return array();
		}
		$t = $this->tables;
		$in = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT bs.source_bout_id, b.id, b.event_id, b.bout_order, b.weight_class, b.status, b.result_type, b.method_category, b.method_detail, b.round_number, b.time_in_round
			FROM {$t['bout_sources']} bs JOIN {$t['bouts']} b ON b.id=bs.bout_id
			WHERE bs.source_type='tapology' AND bs.source_bout_id IN ($in) AND b.deleted_soft=0",
			...$ids
		), ARRAY_A ) ?: array();
		$out = array();
		foreach ( $rows as $row ) {
			$key = (string) $row['source_bout_id'];
			$out[ $key ] = array_key_exists( $key, $out ) && (int) ( $out[ $key ]['id'] ?? 0 ) !== (int) $row['id'] ? null : $row;
		}
		return $out;
	}

	/**
	 * Tapology event id => ['id' => canonical event id, 'cancelled' => Tapology bout ids its evidence lists as cancelled],
	 * for ids that point at exactly one live canonical event.
	 */
	private function canonical_events( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( $ids ) );
		if ( ! $ids ) {
			return array();
		}
		$t = $this->tables;
		$in = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT es.source_event_id, e.id, es.raw_payload FROM {$t['event_sources']} es JOIN {$t['events']} e ON e.id=es.event_id
			WHERE es.source_type='tapology' AND es.source_event_id IN ($in) AND e.deleted_soft=0 ORDER BY es.id",
			...$ids
		), ARRAY_A ) ?: array();
		$found = array();
		$payloads = array();
		foreach ( $rows as $row ) {
			$found[ (string) $row['source_event_id'] ][ (int) $row['id'] ] = true;
			$payloads[ (string) $row['source_event_id'] ] = (string) $row['raw_payload'];
		}
		$out = array();
		foreach ( $found as $source => $events ) {
			if ( 1 === count( $events ) ) {
				$out[ $source ] = array( 'id' => (int) array_key_first( $events ), 'cancelled' => self::cancelled( $payloads[ $source ] ) );
			}
		}
		return $out;
	}

	/** Bout ids the event evidence (current parser only) excludes as cancelled, as a set. */
	private static function cancelled( string $payload ): array {
		$coverage = ( json_decode( $payload, true ) ?: array() )['event_coverage'] ?? null;
		if ( ! is_array( $coverage ) || 'legacy' === ( $coverage['parser_version'] ?? 'legacy' ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) ( $coverage['bouts'] ?? array() ) as $bout ) {
			if ( is_array( $bout ) && 'excluded' === ( $bout['decision'] ?? '' ) && 'cancelled' === ( $bout['reason'] ?? '' ) && self::is_tapology_bout( $bout['source_bout_id'] ?? null ) ) {
				$out[ (string) $bout['source_bout_id'] ] = true;
			}
		}
		return $out;
	}

	/** Canonical bout id => bout, for every live bout of these canonical events. */
	private function bouts_of_events( array $event_ids ): array {
		global $wpdb;
		$event_ids = array_values( array_unique( array_filter( array_map( 'intval', $event_ids ) ) ) );
		if ( ! $event_ids ) {
			return array();
		}
		$t = $this->tables;
		$in = implode( ',', array_fill( 0, count( $event_ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT b.id, b.event_id, b.bout_order, b.weight_class, b.status, b.result_type, b.method_category, b.method_detail, b.round_number, b.time_in_round,
				(SELECT GROUP_CONCAT(bs.source_bout_id) FROM {$t['bout_sources']} bs WHERE bs.bout_id=b.id AND bs.source_type='tapology') AS source_ids
			FROM {$t['bouts']} b WHERE b.event_id IN ($in) AND b.deleted_soft=0 ORDER BY b.event_id, b.bout_order IS NULL, b.bout_order, b.id",
			...$event_ids
		), ARRAY_A ) ?: array();
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['id'] ] = $row;
		}
		return $out;
	}

	/** Canonical bout id => participants (role, identities, outcome, display name). */
	private function participants( array $bout_ids ): array {
		global $wpdb;
		$bout_ids = array_values( array_unique( array_filter( array_map( 'intval', $bout_ids ) ) ) );
		if ( ! $bout_ids ) {
			return array();
		}
		$t = $this->tables;
		$in = implode( ',', array_fill( 0, count( $bout_ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT p.bout_id, p.participant_role, p.fighter_id, p.source_fighter_id, p.is_winner, p.result_for_fighter, COALESCE(NULLIF(f.display_name,''), p.source_name) AS name
			FROM {$t['bout_participants']} p LEFT JOIN {$t['fighters']} f ON f.id=p.fighter_id
			WHERE p.bout_id IN ($in) ORDER BY p.bout_id, p.id",
			...$bout_ids
		), ARRAY_A ) ?: array();
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['bout_id'] ][] = $row;
		}
		return $out;
	}

	private static function group( array $bouts ): array {
		$out = array();
		foreach ( $bouts as $bout ) {
			$out[ (int) $bout['event_id'] ][] = $bout;
		}
		return $out;
	}

	private static function is_tapology_event( $id ): bool {
		return is_string( $id ) && (bool) preg_match( '/^tapology_event_\d+$/D', $id );
	}

	private static function is_tapology_bout( $id ): bool {
		return is_string( $id ) && (bool) preg_match( '/^tapology_bout_\d+$/D', $id );
	}
}
