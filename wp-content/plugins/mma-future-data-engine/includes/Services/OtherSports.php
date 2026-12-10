<?php
namespace MMAF\DataEngine\Services;

use MMAF\DataEngine\Migrations\Schema;
use MMAF\DataEngine\Repositories\FighterRepository;
use MMAF\DataEngine\Services\RegularImport\{Repository, Transaction, WriteGuard};

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Bouts in other sports (boxing, kickboxing, muay thai, grappling, wrestling, bare knuckle…)
 * never hold a fighter back: only the professional MMA record counts, and the ranking rules
 * (age, UFC, fight count, loss limit, activity, career evidence) decide as for anyone else.
 *
 * Until 2026-12 such fighters waited for an admin to keep or remove them, with one review
 * item per fighter. Those items are history now: release() closes every open one and returns
 * every fighter removed only for this reason to normal tracking, once, after which the regular
 * disposition rules apply. Nothing opens a new item any more.
 */
final class OtherSports {
	public const ITEM_TYPE = 'other_sports_review';
	public const KEPT = 'other_sports_kept';
	public const REMOVED = 'other_sports_removed';
	public const NONE_FOUND = 'other_sports_not_found';
	/** Closed by the rule change: other sports are ignored and only the pro MMA record counts. */
	public const IGNORED = 'other_sports_ignored';
	public const RANKABILITY_STATUS = 'ineligible_other_sports';
	/** Tracking reason and source of a fighter returned to normal tracking by release(). */
	public const RELEASE_REASON = 'pro_mma_record_only';
	public const RELEASE_SOURCE = 'pro_mma_record_policy';
	public const RELEASE_OPTION = 'mmaf_other_sports_release_v1';

	public static function key( int $fighter_id ): string { return 'other_sports_review:fighter:' . $fighter_id; }

	/** The fighter's old review state: null (never flagged), open, kept, removed, not_found, ignored or closed. */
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
				$out[ (int) $row['canonical_id'] ] = 'open' === $row['status'] ? 'open' : ( array( self::KEPT => 'kept', self::REMOVED => 'removed', self::NONE_FOUND => 'not_found', self::IGNORED => 'ignored' )[ (string) $row['action_taken'] ] ?? 'closed' );
			}
			if ( $wpdb->last_error ) { throw new \RuntimeException( 'Cannot read other-sports reviews.' ); }
		}
		return $out;
	}

	/**
	 * One batch of the one-time release. Open items are closed; a fighter removed only because of
	 * other sports goes back to normal tracking (or straight to the exclusion another rule gives,
	 * with that rule's reason). A fighter whose tracking changed since the removal is left as it is.
	 * Every handled item becomes IGNORED, so a second pass finds nothing. Without $apply it only
	 * reports what would happen. Returns the batch counts, the next cursor and whether it is done.
	 */
	public static function release( bool $apply, int $actor = 0, int $limit = 50, int $cursor = 0 ): array {
		if ( $apply ) { WriteGuard::assertAllowed(); }
		global $wpdb; $table = Schema::table_names()['review_items']; $limit = min( 500, max( 1, $limit ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,canonical_id,status,action_taken FROM $table WHERE item_type=%s AND id>%d AND (status='open' OR action_taken=%s) ORDER BY id LIMIT %d", self::ITEM_TYPE, $cursor, self::REMOVED, $limit ), ARRAY_A ) ?: array();
		if ( $wpdb->last_error ) { throw new \RuntimeException( 'Cannot read other-sports reviews.' ); }
		$counts = array( 'reviews_closed' => 0, 'fighters_returned' => 0, 'fighters_excluded_by_rule' => 0, 'fighters_left_as_they_are' => 0, 'failed' => 0 );
		$failed = array(); $examples = array(); $last = $cursor; $changed = false;
		$fighters = new FighterRepository(); $disposition = new RankingDispositionService();
		foreach ( $rows as $row ) {
			$last = (int) $row['id']; $id = (int) $row['canonical_id'];
			try {
				if ( 'open' === $row['status'] ) {
					if ( $apply ) {
						Transaction::run( static function() use ( $id, $actor ) {
							self::write( $id, null, 'resolved', self::IGNORED, null, $actor );
							\MMAF\DataEngine\Services\Operations\Readiness::invalidate( $id );
						} );
						$changed = true;
					}
					++$counts['reviews_closed'];
					continue;
				}
				$fighter = $fighters->find( $id );
				$still_removed = $fighter && empty( $fighter['deleted_soft'] ) && TrackingService::OPPONENT_ONLY === TrackingService::mode( $fighter )
					&& self::ITEM_TYPE === (string) ( $fighter['tracking_source'] ?? '' ) && self::REMOVED === (string) ( $fighter['tracking_reason'] ?? '' );
				if ( ! $still_removed ) {
					if ( $apply ) { self::write( $id, null, 'resolved', self::IGNORED, null, $actor ); }
					++$counts['fighters_left_as_they_are'];
					continue;
				}
				$decision = $disposition->classify( $fighter );
				$outcome = (string) $decision['outcome'];
				$excluded = in_array( $outcome, array( RankingDispositionService::PERMANENT, RankingDispositionService::TEMPORARY ), true );
				$count = $excluded ? 'fighters_excluded_by_rule' : 'fighters_returned';
				$example = array( 'fighter_id' => $id, 'display_name' => $fighter['display_name'], 'outcome' => $outcome, 'reasons' => $decision['reasons'] );
				if ( ! $apply ) { ++$counts[ $count ]; if ( count( $examples ) < 10 ) { $examples[] = $example; } continue; }
				// A permanent exclusion (UFC, age, fight count) keeps opponent-only tracking under the
				// rule's own reason; anything else returns to normal and the rules apply from there.
				if ( RankingDispositionService::PERMANENT !== $outcome ) {
					( new TrackingService() )->set_mode( array( $id ), TrackingService::NORMAL, self::RELEASE_REASON, '', self::RELEASE_SOURCE, $actor );
				}
				if ( $excluded ) { $disposition->apply( $id, $actor, null, false ); }
				Transaction::run( static function() use ( $id, $actor, $outcome ) {
					self::write( $id, null, 'resolved', self::IGNORED, null, $actor );
					( new AuditLogService() )->write( 'other_sports_released', 'fighter', $id, array( 'decision' => self::REMOVED ), array( 'decision' => self::IGNORED, 'disposition' => $outcome ), 'Bouts in other sports no longer exclude a fighter: only the professional MMA record counts.', $actor );
					\MMAF\DataEngine\Services\Operations\Readiness::invalidate( $id );
				} );
				$changed = true;
				++$counts[ $count ]; if ( count( $examples ) < 10 ) { $examples[] = $example; }
			} catch ( \Throwable $e ) {
				++$counts['failed']; $failed[] = array( 'fighter_id' => $id, 'error' => substr( $e->getMessage(), 0, 200 ) );
			}
		}
		if ( $apply && $changed ) { \MMAF\DataEngine\Services\DataPipeline\Processor::request_refresh( $actor, true ); }
		return array( 'dry_run' => ! $apply, 'done' => count( $rows ) < $limit, 'cursor' => $last, 'counts' => $counts, 'failed' => $failed, 'examples' => $examples );
	}

	/**
	 * Called by the operations worker on every tick until the release is done. It waits while an
	 * import or a frozen calculation holds the data, so neither sees a fighter change under it.
	 * A failed fighter is reported in the option and skipped; its item stays for a manual look.
	 */
	public static function release_step( int $limit = 25 ): array {
		$state = (array) get_option( self::RELEASE_OPTION, array() );
		if ( ! empty( $state['done'] ) ) { return $state; }
		try { WriteGuard::assertAllowed(); }
		catch ( \MMAF\DataEngine\Services\RegularImport\ImportException $e ) { return $state + array( 'waiting' => $e->getMessage() ); }
		$result = self::release( true, 0, $limit, (int) ( $state['cursor'] ?? 0 ) );
		$counts = (array) ( $state['counts'] ?? array() );
		foreach ( $result['counts'] as $key => $value ) { $counts[ $key ] = (int) ( $counts[ $key ] ?? 0 ) + (int) $value; }
		$state = array(
			'done' => $result['done'], 'cursor' => $result['cursor'], 'counts' => $counts,
			'failed' => array_slice( array_merge( (array) ( $state['failed'] ?? array() ), $result['failed'] ), 0, 100 ),
			'started_at' => $state['started_at'] ?? gmdate( 'c' ), 'updated_at' => gmdate( 'c' ), 'completed_at' => $result['done'] ? gmdate( 'c' ) : null,
		);
		update_option( self::RELEASE_OPTION, $state, false );
		return $state;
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
