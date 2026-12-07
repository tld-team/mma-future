<?php
namespace MMAF\DataEngine\Services;

use MMAF\DataEngine\Migrations\Schema;
use MMAF\DataEngine\Services\DataPipeline\ProfileStore;
use MMAF\DataEngine\Services\RegularImport\{Repository, Transaction, WriteGuard};

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Fighters with bouts in another sport (boxing, kickboxing, muay thai, grappling, wrestling,
 * bare knuckle…) are the client's call: an admin keeps or removes them. One review item per
 * fighter with a stable key remembers the decision:
 *  - open:    waits for the admin; the fighter is not on the ranking meanwhile;
 *  - kept:    never asked again, even when a new bout in another sport appears;
 *  - removed: opponent-only tracking (never scraped again) and never put back in review.
 * A fighter that another rule already excludes never reaches the admin: the rule decides first
 * (RankingDispositionService::classify asks only for an otherwise-rankable fighter).
 */
final class OtherSports {
	public const ITEM_TYPE = 'other_sports_review';
	public const REVIEW_REASON = 'other_sports_review_required';
	public const KEPT = 'other_sports_kept';
	public const REMOVED = 'other_sports_removed';
	public const NONE_FOUND = 'other_sports_not_found';
	public const RANKABILITY_STATUS = 'ineligible_other_sports';

	public static function key( int $fighter_id ): string { return 'other_sports_review:fighter:' . $fighter_id; }

	/**
	 * Completed bouts in a sport other than MMA from a stored Tapology profile. Amateur and
	 * modified-rules MMA are MMA and do not count; cancelled and upcoming bouts do not count.
	 */
	public static function bouts( array $profile ): array {
		$out = array();
		foreach ( (array) ( $profile['fight_history'] ?? array() ) as $row ) {
			if ( ! is_array( $row ) ) { continue; }
			$sport = strtolower( trim( (string) ( $row['source_sport'] ?? '' ) ) );
			$other = ( '' !== $sport && 'mma' !== $sport ) || ( '' === $sport && 'other' === ( $row['discipline'] ?? '' ) );
			if ( ! $other || ! empty( $row['is_cancelled'] ) || ! empty( $row['is_upcoming'] ) ) { continue; }
			if ( ! in_array( (string) ( $row['result'] ?? '' ), array( 'win', 'loss', 'draw', 'no_contest' ), true ) ) { continue; }
			$out[] = array(
				'sport' => '' !== $sport ? $sport : 'other',
				'date' => (string) ( $row['fight_date'] ?? $row['event_date'] ?? '' ),
				'event' => (string) ( $row['event_name'] ?? '' ),
				'result' => (string) $row['result'],
				'amateur' => ! empty( $row['is_amateur'] ) || 'amateur' === ( $row['source_division'] ?? '' ),
				'bout_url' => (string) ( $row['bout_url'] ?? '' ),
			);
		}
		return $out;
	}

	/** Bout count per sport, e.g. ['boxing'=>3,'kickboxing'=>1]. */
	public static function sports( array $bouts ): array {
		$out = array(); foreach ( $bouts as $bout ) { $out[ $bout['sport'] ] = ( $out[ $bout['sport'] ] ?? 0 ) + 1; }
		arsort( $out ); return $out;
	}

	/** The fighter's review state: null (never flagged), open, kept, removed or not_found. */
	public static function state( int $fighter_id ): ?string {
		return self::states( array( $fighter_id ) )[ $fighter_id ] ?? null;
	}

	public static function states( array $fighter_ids ): array {
		global $wpdb; $table = Schema::table_names()['review_items'];
		$keys = array_map( array( self::class, 'key' ), array_filter( array_map( 'intval', $fighter_ids ) ) );
		if ( ! $keys ) { return array(); }
		$out = array();
		foreach ( array_chunk( $keys, 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT canonical_id,status,action_taken FROM $table WHERE item_key IN ($in)", $chunk ), ARRAY_A ) ?: array() as $row ) {
				$out[ (int) $row['canonical_id'] ] = 'open' === $row['status'] ? 'open' : ( array( self::KEPT => 'kept', self::REMOVED => 'removed', self::NONE_FOUND => 'not_found' )[ (string) $row['action_taken'] ] ?? 'closed' );
			}
			if ( $wpdb->last_error ) { throw new \RuntimeException( 'Cannot read other-sports reviews.' ); }
		}
		return $out;
	}

	public static function open( int $fighter_id ): bool { return 'open' === self::state( $fighter_id ); }

	/**
	 * Record what a stored profile shows. Opens a review for a fighter with bouts in another sport
	 * that was never decided; refreshes the bout list of an open one; closes an open one whose
	 * newer profile no longer shows such bouts. A decided fighter (kept/removed) is never touched.
	 * Returns the resulting state.
	 */
	public static function observe( int $fighter_id, array $profile ): ?string {
		if ( $fighter_id <= 0 || ( $profile['status'] ?? '' ) !== 'success' ) { return self::state( $fighter_id ); }
		$state = self::state( $fighter_id );
		if ( in_array( $state, array( 'kept', 'removed', 'closed' ), true ) ) { return $state; }
		$bouts = self::bouts( $profile );
		if ( ! $bouts ) {
			if ( 'open' === $state ) { self::write( $fighter_id, $profile, 'resolved', self::NONE_FOUND, 'The newer stored profile shows no bouts in other sports.' ); return 'not_found'; }
			return $state;
		}
		self::write( $fighter_id, $profile, 'open', null, self::notes( $bouts ) );
		return 'open';
	}

	/** Admin keeps the fighter: a normal candidate from now on, never asked again. */
	public static function keep( array $fighter_ids, int $actor ): int {
		WriteGuard::assertAllowed(); $done = 0;
		foreach ( array_filter( array_map( 'absint', $fighter_ids ) ) as $id ) {
			if ( 'open' !== self::state( $id ) ) { continue; }
			Transaction::run( static function() use ( $id, $actor ) {
				self::write( $id, null, 'resolved', self::KEPT, 'Kept by admin: bouts in other sports are allowed for this fighter.', $actor );
				( new AuditLogService() )->write( 'other_sports_kept', 'fighter', $id, null, array( 'decision' => self::KEPT ), 'Admin kept a fighter with bouts in other sports.', $actor );
				\MMAF\DataEngine\Services\Operations\Readiness::invalidate( $id );
			} );
			++$done;
		}
		if ( $done ) { \MMAF\DataEngine\Services\DataPipeline\Processor::request_refresh( $actor, true ); }
		return $done;
	}

	/** Admin removes the fighter: opponent-only (never scraped or reviewed again), out of the ranking. */
	public static function remove( array $fighter_ids, int $actor ): int {
		WriteGuard::assertAllowed(); $ids = array();
		foreach ( array_filter( array_map( 'absint', $fighter_ids ) ) as $id ) { if ( 'open' === self::state( $id ) ) { $ids[] = $id; } }
		if ( ! $ids ) { return 0; }
		( new TrackingService() )->set_mode( $ids, TrackingService::OPPONENT_ONLY, self::REMOVED, '', 'other_sports_review', $actor );
		foreach ( $ids as $id ) {
			Transaction::run( static function() use ( $id, $actor ) {
				self::write( $id, null, 'resolved', self::REMOVED, 'Removed by admin: bouts in other sports.', $actor );
				( new AuditLogService() )->write( 'other_sports_removed', 'fighter', $id, null, array( 'decision' => self::REMOVED ), 'Admin removed a fighter with bouts in other sports.', $actor );
				\MMAF\DataEngine\Services\Operations\Readiness::invalidate( $id );
			} );
		}
		return count( $ids );
	}

	/**
	 * One pass over every stored profile of a normally tracked fighter. Without $apply it only
	 * counts what would open. A fighter another rule already excludes is reported, not opened
	 * (classify never asks the admin about them).
	 */
	public static function scan( bool $apply = false, int $actor = 0, int $samples = 10 ): array {
		if ( $apply ) { WriteGuard::assertAllowed(); }
		global $wpdb; $t = Schema::table_names(); $cursor = 0;
		$counts = array( 'checked' => 0, 'with_other_sports' => 0, 'already_decided' => 0, 'excluded_by_other_rule' => 0, 'would_open' => 0, 'opened' => 0, 'sports' => array() );
		$examples = array(); $disposition = new RankingDispositionService();
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['fighters']} WHERE deleted_soft=0 AND tracking_mode='normal' AND id>%d ORDER BY id LIMIT 200", $cursor ), ARRAY_A ) ?: array();
			$states = self::states( array_column( $rows, 'id' ) );
			foreach ( $rows as $fighter ) {
				$cursor = (int) $fighter['id'];
				$stored = ( new ProfileStore() )->for_fighter( $cursor );
				if ( ! $stored || ! is_array( $stored['profile'] ?? null ) ) { continue; }
				++$counts['checked'];
				$bouts = self::bouts( $stored['profile'] );
				if ( ! $bouts ) { continue; }
				++$counts['with_other_sports'];
				foreach ( self::sports( $bouts ) as $sport => $n ) { $counts['sports'][ $sport ] = ( $counts['sports'][ $sport ] ?? 0 ) + 1; }
				if ( in_array( $states[ $cursor ] ?? null, array( 'kept', 'removed', 'closed' ), true ) ) { ++$counts['already_decided']; continue; }
				$decision = $disposition->classify( $fighter );
				if ( in_array( $decision['outcome'], array( RankingDispositionService::PERMANENT, RankingDispositionService::TEMPORARY ), true ) ) { ++$counts['excluded_by_other_rule']; }
				else {
					++$counts['would_open'];
					if ( count( $examples ) < $samples ) { $examples[] = array( 'fighter_id' => $cursor, 'display_name' => $fighter['display_name'], 'sports' => self::sports( $bouts ), 'disposition' => $decision['outcome'], 'reasons' => $decision['reasons'] ); }
				}
				// Every fighter with such bouts gets the item: classify asks only once nothing else excludes them.
				if ( $apply && 'open' === self::observe( $cursor, $stored['profile'] + array( 'scraped_at' => $stored['source_fetched_at'] ?? null ) ) && 'open' !== ( $states[ $cursor ] ?? null ) ) {
					++$counts['opened']; \MMAF\DataEngine\Services\Operations\Readiness::invalidate( $cursor );
				}
			}
		} while ( count( $rows ) === 200 );
		arsort( $counts['sports'] );
		if ( $apply && $counts['opened'] ) { \MMAF\DataEngine\Services\DataPipeline\Processor::request_refresh( $actor, true ); }
		return array( 'dry_run' => ! $apply, 'counts' => $counts, 'examples' => $examples );
	}

	private static function notes( array $bouts ): string {
		$lines = array();
		foreach ( self::sports( $bouts ) as $sport => $n ) { $lines[] = $sport . ': ' . $n; }
		$list = array();
		foreach ( array_slice( $bouts, 0, 20 ) as $bout ) { $list[] = trim( $bout['date'] . ' ' . $bout['sport'] . ( $bout['amateur'] ? ' (amateur)' : '' ) . ' ' . $bout['result'] . ' — ' . $bout['event'] ); }
		return wp_json_encode( array( 'sports' => self::sports( $bouts ), 'bouts' => array_slice( $bouts, 0, 50 ), 'summary' => implode( ', ', $lines ) . "\n" . implode( "\n", $list ) ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/** Bouts recorded with the open review, for the admin screens. */
	public static function details( int $fighter_id ): array {
		global $wpdb; $table = Schema::table_names()['review_items'];
		$notes = (string) $wpdb->get_var( $wpdb->prepare( "SELECT notes FROM $table WHERE item_key=%s", self::key( $fighter_id ) ) );
		$data = json_decode( $notes, true );
		return is_array( $data ) ? $data : array();
	}

	private static function write( int $fighter_id, ?array $profile, string $status, ?string $action, ?string $notes, int $actor = 0 ): void {
		global $wpdb; $table = Schema::table_names()['review_items']; $now = gmdate( 'Y-m-d H:i:s' ); $key = self::key( $fighter_id );
		$row = array( 'item_type' => self::ITEM_TYPE, 'item_key' => $key, 'source_type' => 'tapology', 'source_id' => $profile ? substr( (string) ( $profile['source_fighter_id'] ?? '' ), 0, 120 ) : null, 'canonical_id' => $fighter_id, 'status' => $status, 'action_taken' => $action, 'updated_at' => $now );
		if ( null !== $notes && 'open' === $status ) { $row['notes'] = $notes; }
		if ( 'open' !== $status ) { $row['resolved_by'] = $actor ?: null; $row['resolved_at'] = $now; }
		if ( null === $row['source_id'] ) { unset( $row['source_id'] ); }
		$existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE item_key=%s", $key ) );
		if ( $existing ) {
			Repository::check( $wpdb->update( $table, $row, array( 'id' => $existing ) ) );
			return;
		}
		$row += array( 'notes' => $notes, 'created_by' => $actor ?: null, 'created_at' => $now );
		Repository::check( $wpdb->insert( $table, $row ) );
	}
}
