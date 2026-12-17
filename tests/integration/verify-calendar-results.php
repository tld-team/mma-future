<?php
// Past calendar days show results joined from the canonical lane by Tapology identity only; nothing is written.

require __DIR__ . '/bootstrap.php';

use MMAF\DataEngine\Migrations\Schema as CanonicalSchema;
use MMAF\DataEngine\Services\Upcoming\CalendarService;
use MMAF\DataEngine\Services\Upcoming\Repository;
use MMAF\DataEngine\Services\Upcoming\Schema;

global $wpdb;
$calendar = Schema::tables();
$canonical = CanonicalSchema::table_names();
$zone = new DateTimeZone( 'Europe/Belgrade' );
$today = new DateTimeImmutable( 'today', $zone );
$recent = $today->modify( '-2 days' )->format( 'Y-m-d' );
$old = $today->modify( '-20 days' )->format( 'Y-m-d' );
$now = gmdate( 'Y-m-d H:i:s' );
$tag = 'calres' . wp_rand( 100000, 999999 );
$created = array( 'cal_events' => array(), 'cal_bouts' => array(), 'events' => array(), 'event_sources' => array(), 'bouts' => array(), 'bout_sources' => array(), 'participants' => array() );

function calres_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}
function calres_insert( string $table, array $row, string $bucket ): int {
	global $wpdb, $created;
	if ( false === $wpdb->insert( $table, $row ) ) {
		throw new RuntimeException( $wpdb->last_error ?: 'Insert failed: ' . $table );
	}
	$created[ $bucket ][] = (int) $wpdb->insert_id;
	return (int) $wpdb->insert_id;
}
function calres_id( string $kind, int $n ): string {
	global $tag;
	return 'tapology_' . $kind . '_' . crc32( $tag ) . $n;
}

try {
	$before = array(
		'events' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$canonical['events']}" ),
		'bouts' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$canonical['bouts']}" ),
	);
	// Canonical lane: one imported event with a win (roles swapped against the calendar), a draw, a bout under review,
	// a bout the announced card did not list, and evidence that one listed bout was cancelled.
	$event_source = calres_id( 'event', 1 );
	$canonical_event = calres_insert( $canonical['events'], array( 'event_name' => 'Results Fixture ' . $tag, 'event_date' => $recent, 'status' => 'completed', 'created_at' => $now ), 'events' );
	$payload = array( 'source_event_id' => $event_source, 'event_coverage' => array( 'parser_version' => 'tapology_event_card_v3', 'status' => 'complete', 'bouts' => array( array( 'source_bout_id' => calres_id( 'bout', 5 ), 'decision' => 'excluded', 'reason' => 'cancelled', 'sport' => 'mma', 'division' => 'pro' ) ) ) );
	calres_insert( $canonical['event_sources'], array( 'event_id' => $canonical_event, 'source_type' => 'tapology', 'source_event_id' => $event_source, 'identity_hash' => hash( 'sha256', $event_source ), 'raw_payload' => wp_json_encode( $payload ), 'created_at' => $now ), 'event_sources' );
	$add_bout = static function ( int $n, array $bout, array $people ) use ( $canonical, $canonical_event, $now ): int {
		$id = calres_insert( $canonical['bouts'], $bout + array( 'event_id' => $canonical_event, 'bout_order' => $n, 'weight_class' => 'Lightweight', 'created_at' => $now ), 'bouts' );
		calres_insert( $canonical['bout_sources'], array( 'bout_id' => $id, 'source_type' => 'tapology', 'source_bout_id' => calres_id( 'bout', $n ), 'identity_hash' => hash( 'sha256', calres_id( 'bout', $n ) ), 'created_at' => $now ), 'bout_sources' );
		foreach ( $people as $role => $person ) {
			calres_insert( $canonical['bout_participants'], array( 'bout_id' => $id, 'participant_role' => $role, 'source_fighter_id' => $person[0], 'source_name' => $person[1], 'is_winner' => $person[2], 'result_for_fighter' => null === $person[2] ? 'draw' : ( $person[2] ? 'win' : 'loss' ), 'created_at' => $now ), 'participants' );
		}
		return $id;
	};
	$add_bout( 1, array( 'status' => 'completed', 'result_type' => 'win_loss', 'method_category' => 'ko_tko', 'method_detail' => 'Punches', 'round_number' => 2, 'time_in_round' => '3:14' ), array( 'fighter_a' => array( calres_id( 'fighter', 2 ), 'Bea B', 1 ), 'fighter_b' => array( calres_id( 'fighter', 1 ), 'Ana A', 0 ) ) );
	$add_bout( 2, array( 'status' => 'completed', 'result_type' => 'draw', 'method_category' => 'decision', 'method_detail' => 'Split', 'round_number' => 3, 'time_in_round' => '5:00' ), array( 'fighter_a' => array( calres_id( 'fighter', 3 ), 'Cara C', null ), 'fighter_b' => array( calres_id( 'fighter', 4 ), 'Dina D', null ) ) );
	$add_bout( 3, array( 'status' => 'pending_result_review', 'result_type' => 'win_loss' ), array( 'fighter_a' => array( calres_id( 'fighter', 5 ), 'Eva E', 1 ), 'fighter_b' => array( calres_id( 'fighter', 6 ), 'Fia F', 0 ) ) );
	$add_bout( 9, array( 'status' => 'completed', 'result_type' => 'win_loss', 'method_category' => 'submission', 'method_detail' => 'Armbar', 'round_number' => 1, 'time_in_round' => '2:05' ), array( 'fighter_a' => array( calres_id( 'fighter', 9 ), 'Late A', 0 ), 'fighter_b' => array( calres_id( 'fighter', 10 ), 'Late B', 1 ) ) );

	// Calendar lane: the card as it was announced, plus an older manual event and an older imported one with no results.
	$add_event = static function ( string $date, ?string $source, string $title ) use ( $calendar, $now ): int {
		return calres_insert( $calendar['events'], array( 'stable_id' => $source ?? 'test_' . wp_generate_uuid4(), 'source_type' => $source ? 'tapology' : 'manual', 'source_event_id' => $source, 'title' => $title, 'event_date' => $date, 'status' => 'published', 'is_manual' => $source ? 0 : 1, 'scope_confirmed' => 1, 'created_at' => $now ), 'cal_events' );
	};
	$add_cal_bout = static function ( int $event, int $n, ?string $source, string $a, string $b, ?string $a_id, ?string $b_id ) use ( $calendar, $now ): void {
		calres_insert( $calendar['bouts'], array( 'event_id' => $event, 'stable_id' => $source ?? 'test_' . wp_generate_uuid4(), 'source_bout_id' => $source, 'bout_order' => $n, 'weight_class' => 'Lightweight', 'status' => 'scheduled', 'scope_status' => 'confirmed', 'fighter_a_name' => $a, 'fighter_a_source_id' => $a_id, 'fighter_b_name' => $b, 'fighter_b_source_id' => $b_id, 'created_at' => $now ), 'cal_bouts' );
	};
	$imported = $add_event( $recent, $event_source, 'Results Fixture ' . $tag );
	$add_cal_bout( $imported, 1, calres_id( 'bout', 1 ), 'Ana A', 'Bea B', calres_id( 'fighter', 1 ), calres_id( 'fighter', 2 ) );
	$add_cal_bout( $imported, 2, calres_id( 'bout', 2 ), 'Cara C', 'Dina D', calres_id( 'fighter', 3 ), calres_id( 'fighter', 4 ) );
	$add_cal_bout( $imported, 3, calres_id( 'bout', 3 ), 'Eva E', 'Fia F', calres_id( 'fighter', 5 ), calres_id( 'fighter', 6 ) );
	$add_cal_bout( $imported, 4, calres_id( 'bout', 4 ), 'Gia G', 'Hana H', calres_id( 'fighter', 7 ), calres_id( 'fighter', 8 ) );
	$add_cal_bout( $imported, 5, calres_id( 'bout', 5 ), 'Iva I', 'Jana J', calres_id( 'fighter', 11 ), calres_id( 'fighter', 12 ) );
	$manual = $add_event( $old, null, 'Manual Past ' . $tag );
	$add_cal_bout( $manual, 1, null, 'Manual A', 'Manual B', null, null );
	( new Repository() )->bump_revision();

	$service = new CalendarService();
	$month = $service->month( substr( $recent, 0, 7 ), 'Europe/Belgrade' );
	$cell = current( array_filter( $month['days'], static fn( array $day ): bool => $day['date'] === $recent ) );
	calres_assert( 'past' === $cell['state'] && $cell['event_count'] >= 1, 'A past day with events is not counted in the month.' );

	$day = $service->day( $recent, 'Europe/Belgrade', 1, 50 );
	calres_assert( 'past' === $day['phase'], 'A past day is not marked past.' );
	$event = current( array_filter( $day['events'], static fn( array $item ): bool => (int) $item['id'] === $imported ) );
	calres_assert( is_array( $event ) && 'past' === $event['phase'], 'The past event is not listed.' );
	$by_a = array();
	foreach ( $event['bouts'] as $bout ) {
		$by_a[ $bout['fighter_a']['name'] ] = $bout;
	}
	calres_assert( 'b' === $by_a['Ana A']['result']['winner'], 'The winner was not placed by Tapology fighter id across swapped roles.' );
	calres_assert( 'KO/TKO (Punches) · R2 · 3:14' === $by_a['Ana A']['result']['text'], 'Unexpected result text: ' . $by_a['Ana A']['result']['text'] );
	calres_assert( null === $by_a['Cara C']['result']['winner'] && str_starts_with( $by_a['Cara C']['result']['text'], 'Draw' ), 'A draw is not shown as a draw.' );
	calres_assert( false === $by_a['Eva E']['result']['known'], 'A result still under review was shown.' );
	calres_assert( 'Result pending' === $by_a['Gia G']['result']['text'], 'A bout without a canonical result is not pending.' );
	calres_assert( 'Cancelled' === $by_a['Iva I']['result']['text'], 'A cancelled bout from the event evidence is not shown as cancelled.' );
	calres_assert( ! empty( $by_a['Late A']['late'] ) && 'b' === $by_a['Late A']['result']['winner'], 'A bout recorded after the announcement is missing.' );
	calres_assert( 6 === count( $event['bouts'] ), 'The card lists ' . count( $event['bouts'] ) . ' bouts, not 6.' );
	calres_assert( 'partial' === $event['result']['state'] && 'Results incoming' === $event['result']['label'], 'The event state is not "Results incoming".' );
	calres_assert( empty( array_filter( array_column( $event['bouts'], 'reminder_available' ) ) ), 'A past bout offers a reminder.' );

	$old_day = $service->day( $old, 'Europe/Belgrade', 1, 50 );
	$manual_event = current( array_filter( $old_day['events'], static fn( array $item ): bool => (int) $item['id'] === $manual ) );
	calres_assert( 'none' === $manual_event['result']['state'] && 'No result recorded' === $manual_event['bouts'][0]['result']['text'], 'An old manual event still promises a result.' );

	$after = array(
		'events' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$canonical['events']}" ),
		'bouts' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$canonical['bouts']}" ),
	);
	calres_assert( $after['events'] === $before['events'] + 1 && $after['bouts'] === $before['bouts'] + 4, 'Reading results changed canonical data.' );
	echo wp_json_encode( array( 'ok' => true, 'state' => $event['result'], 'bouts' => count( $event['bouts'] ) ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) . PHP_EOL;
} finally {
	foreach ( array( 'participants' => 'bout_participants', 'bout_sources' => 'bout_sources', 'bouts' => 'bouts', 'event_sources' => 'event_sources', 'events' => 'events' ) as $bucket => $table ) {
		if ( $created[ $bucket ] ) { $wpdb->query( "DELETE FROM {$canonical[ $table ]} WHERE id IN (" . implode( ',', array_map( 'intval', $created[ $bucket ] ) ) . ')' ); }
	}
	foreach ( array( 'cal_bouts' => 'bouts', 'cal_events' => 'events' ) as $bucket => $table ) {
		if ( $created[ $bucket ] ) { $wpdb->query( "DELETE FROM {$calendar[ $table ]} WHERE id IN (" . implode( ',', array_map( 'intval', $created[ $bucket ] ) ) . ')' ); }
	}
	( new Repository() )->bump_revision();
}
