<?php
namespace MMAF\DataEngine\Services\Import;

use MMAF\DataEngine\Repositories\BoutParticipantRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides whether a stored Tapology mapping whose identity hash differs from the incoming
 * one still describes the same canonical record.
 *
 * The scraper's identity hash also covers fields that legitimately change or were never
 * known: the event name and URL slug (a subtitle added later), the card position, or a
 * record first written from a fighter's career history, which stores only the source ID.
 * The Tapology ID itself is stable, so the mapping is the same record when the facts that
 * identify it agree: the same date for an event, and the same event and both participants
 * for a bout. Anything else stays a reviewable conflict.
 *
 * The preview and the import call the same checks, so the plan and its execution agree.
 */
final class SourceIdentity {
	public static function same_event( ?array $canonical_event, array $incoming ): bool {
		if ( ! $canonical_event || ! empty( $canonical_event['deleted_soft'] ) ) {
			return false;
		}
		$stored   = (string) ( $canonical_event['event_date'] ?? '' );
		$incoming = (string) ( $incoming['event_date'] ?? '' );
		return '' !== $stored && $stored === $incoming;
	}

	/** @param int[] $fighter_ids The canonical fighters the incoming bout resolves to. */
	public static function same_bout( ?array $canonical_bout, int $event_id, array $fighter_ids ): bool {
		if ( ! $canonical_bout || ! empty( $canonical_bout['deleted_soft'] ) || $event_id <= 0 || (int) $canonical_bout['event_id'] !== $event_id ) {
			return false;
		}
		$incoming = array_map( 'intval', $fighter_ids );
		if ( 2 !== count( $incoming ) || in_array( 0, $incoming, true ) || $incoming[0] === $incoming[1] ) {
			return false;
		}
		$stored = array_map( 'intval', array_column( ( new BoutParticipantRepository() )->list_by_bout( (int) $canonical_bout['id'] ), 'fighter_id' ) );
		sort( $incoming );
		sort( $stored );
		return $stored === $incoming;
	}
}
