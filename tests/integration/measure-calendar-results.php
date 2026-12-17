<?php
/**
 * Read-only measurement of how many past calendar events the results lane can complete.
 * Run on staging or production with: wp eval-file measure-calendar-results.php [days=30]
 * It writes nothing and needs no test bootstrap.
 *
 * Reports, for past calendar events of the window:
 * - how many events and bouts have a Tapology identity, a canonical counterpart, and a shown result;
 * - why the rest have none (no canonical bout, result not final, winner not placeable, ambiguous id);
 * - whether the import stored results for events its evidence calls partial (so "Results incoming" can occur);
 * - how long after the event day a result reached the database (bout_sources.created_at).
 */

use MMAF\DataEngine\Migrations\Schema as CanonicalSchema;
use MMAF\DataEngine\Services\Upcoming\CalendarService;
use MMAF\DataEngine\Services\Upcoming\Repository;
use MMAF\DataEngine\Services\Upcoming\Results;

if ( ! defined( 'ABSPATH' ) ) {
	fwrite( STDERR, "Run with wp eval-file.\n" );
	exit( 1 );
}

global $wpdb;
$days = max( 1, min( 365, (int) ( $args[0] ?? 30 ) ) );
$zone = new DateTimeZone( CalendarService::DEFAULT_TIMEZONE );
$today = new DateTimeImmutable( 'today', $zone );
$t = CanonicalSchema::table_names();
$events = ( new Repository() )->public_events_between( $today->modify( "-{$days} days" )->format( 'Y-m-d' ), $today->modify( '-1 day' )->format( 'Y-m-d' ) );
$events = array_values( array_filter( $events, static fn( array $event ): bool => 'postponed' !== $event['status'] ) );
$ages = array();
foreach ( $events as $event ) {
	$ages[ (int) $event['id'] ] = (int) ( new DateTimeImmutable( (string) $event['event_date'], $zone ) )->diff( $today )->days;
}
$attached = ( new Results() )->attach( $events, $ages );

$report = array(
	'window_days' => $days,
	'events' => array( 'total' => count( $events ), 'with_tapology_id' => 0, 'with_canonical_event' => 0, 'states' => array() ),
	'bouts' => array( 'calendar' => 0, 'with_tapology_id' => 0, 'with_canonical_bout' => 0, 'ambiguous_id' => 0, 'shown' => 0, 'cancelled_from_evidence' => 0, 'canonical_not_final' => 0, 'winner_not_placed' => 0, 'late_added' => 0 ),
	'partial_evidence_with_results' => 0,
	'delay_days' => array(),
);
$source_events = array_values( array_filter( array_column( $events, 'source_event_id' ) ) );
$canonical_by_source = array();
if ( $source_events ) {
	$in = implode( ',', array_fill( 0, count( $source_events ), '%s' ) );
	foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT es.source_event_id, es.event_id, es.raw_payload FROM {$t['event_sources']} es JOIN {$t['events']} e ON e.id=es.event_id WHERE es.source_type='tapology' AND es.source_event_id IN ($in) AND e.deleted_soft=0", ...$source_events ), ARRAY_A ) ?: array() as $row ) {
		$canonical_by_source[ $row['source_event_id'] ][] = $row;
	}
}
foreach ( $attached as $index => $event ) {
	$state = $event['result']['state'];
	$report['events']['states'][ $state ] = ( $report['events']['states'][ $state ] ?? 0 ) + 1;
	$sid = (string) ( $event['source_event_id'] ?? '' );
	$report['events']['with_tapology_id'] += preg_match( '/^tapology_event_\d+$/', $sid ) ? 1 : 0;
	$report['events']['with_canonical_event'] += isset( $canonical_by_source[ $sid ] ) ? 1 : 0;
	foreach ( $canonical_by_source[ $sid ] ?? array() as $row ) {
		$coverage = ( json_decode( (string) $row['raw_payload'], true ) ?: array() )['event_coverage'] ?? array();
		$with_results = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['bouts']} WHERE event_id=%d AND deleted_soft=0 AND status IN ('valid','completed') AND result_type IN ('win_loss','draw','no_contest')", (int) $row['event_id'] ) );
		if ( 'partial' === ( $coverage['status'] ?? '' ) && $with_results ) {
			$report['partial_evidence_with_results']++;
		}
	}
	foreach ( $event['bouts'] as $bout ) {
		if ( ! empty( $bout['late'] ) ) {
			$report['bouts']['late_added']++;
			continue;
		}
		$report['bouts']['calendar']++;
		$source = (string) ( $bout['source_bout_id'] ?? '' );
		if ( ! preg_match( '/^tapology_bout_\d+$/', $source ) ) {
			continue;
		}
		$report['bouts']['with_tapology_id']++;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT b.id, b.status, b.result_type, bs.created_at FROM {$t['bout_sources']} bs JOIN {$t['bouts']} b ON b.id=bs.bout_id WHERE bs.source_type='tapology' AND bs.source_bout_id=%s AND b.deleted_soft=0", $source ), ARRAY_A ) ?: array();
		$ids = array_unique( array_column( $rows, 'id' ) );
		if ( count( $ids ) > 1 ) {
			$report['bouts']['ambiguous_id']++;
		} elseif ( $ids ) {
			$report['bouts']['with_canonical_bout']++;
		}
		if ( ! empty( $bout['result']['known'] ) ) {
			$report['bouts']['shown']++;
			if ( 'Cancelled' === $bout['result']['text'] && ! $ids ) {
				$report['bouts']['cancelled_from_evidence']++;
			} elseif ( $rows ) {
				$report['delay_days'][] = (int) floor( ( strtotime( $rows[0]['created_at'] . ' UTC' ) - strtotime( $events[ $index ]['event_date'] . ' 00:00:00 UTC' ) ) / DAY_IN_SECONDS );
			}
		} elseif ( 1 === count( $ids ) ) {
			$final = in_array( $rows[0]['status'], array( 'valid', 'completed' ), true ) && in_array( $rows[0]['result_type'], array( 'win_loss', 'draw', 'no_contest' ), true );
			$report['bouts'][ $final ? 'winner_not_placed' : 'canonical_not_final' ]++;
		}
	}
}
sort( $report['delay_days'] );
$delays = $report['delay_days'];
$report['delay_days'] = $delays ? array( 'count' => count( $delays ), 'min' => $delays[0], 'median' => $delays[ intdiv( count( $delays ), 2 ) ], 'max' => end( $delays ) ) : null;
$report['bouts']['shown_share'] = $report['bouts']['calendar'] ? round( $report['bouts']['shown'] / $report['bouts']['calendar'], 3 ) : null;
echo wp_json_encode( $report, JSON_PRETTY_PRINT ) . PHP_EOL;
