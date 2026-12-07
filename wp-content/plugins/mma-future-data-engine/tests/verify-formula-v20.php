<?php
/** Deterministic Formula v2.0 checks: beaten opponents' pre-fight records are added up and rated once. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', dirname( __DIR__, 4 ) . DIRECTORY_SEPARATOR ); }
global $wpdb;
if ( ! isset( $wpdb ) ) { $wpdb = (object) array( 'prefix' => 'wp_' ); }
if ( ! function_exists( '__' ) ) { function __( string $text, string $domain = '' ): string { return $text; } }
if ( ! function_exists( 'wp_json_encode' ) ) { function wp_json_encode( $value ): string { return json_encode( $value ); } }

$base = dirname( __DIR__ ) . '/includes/';
require_once $base . 'Support/DateTime.php';
require_once $base . 'Migrations/Schema.php';
require_once $base . 'Repositories/RankingCurrentRepository.php';
require_once $base . 'Repositories/RankingRunRepository.php';
require_once $base . 'Services/AuditLogService.php';
foreach ( array( 'FormulaV13', 'FormulaV14', 'FormulaV15', 'FormulaV16', 'FormulaV17', 'FormulaV18', 'FormulaV19', 'FormulaV20', 'FormulaV21', 'FormulaRegistry' ) as $class ) {
	require_once $base . 'Services/Formula/' . $class . '.php';
}
require_once $base . 'Services/TrackingService.php';
require_once $base . 'Services/EligibilityService.php';
require_once $base . 'Services/RankingCalculatorService.php';
foreach ( array( 'RecordEvidence', 'OpponentImpact', 'ScoreComponents', 'ScoringFights' ) as $class ) {
	require_once $base . 'Services/Scoring/' . $class . '.php';
}

use MMAF\DataEngine\Services\Formula\FormulaRegistry;
use MMAF\DataEngine\Services\Formula\FormulaV18;
use MMAF\DataEngine\Services\Formula\FormulaV19;
use MMAF\DataEngine\Services\Formula\FormulaV20;
use MMAF\DataEngine\Services\Formula\FormulaV21;
use MMAF\DataEngine\Services\RankingCalculatorService;
use MMAF\DataEngine\Services\Scoring\OpponentImpact;
use MMAF\DataEngine\Services\Scoring\ScoreComponents;
use MMAF\DataEngine\Services\Scoring\ScoringFights;

$failed = array(); $count = 0;
$check = static function ( string $name, $expected, $actual ) use ( &$failed, &$count ): void {
	++$count;
	$ok = is_float( $expected ) || is_float( $actual ) ? null !== $actual && null !== $expected && abs( (float) $expected - (float) $actual ) < 0.000001 : $expected === $actual;
	if ( ! $ok ) { $failed[ $name ] = array( 'expected' => $expected, 'actual' => $actual ); }
};

// Identity: v2.0 is v1.9 with one config switch.
$check( 'version', 'v2.0', FormulaV20::VERSION );
$check( 'config_version', 'v2.0', FormulaV20::config()['formula_version'] );
$check( 'scope_same_as_v18', FormulaV18::SCOPE, FormulaV20::SCOPE );
$check( 'opponent_scope', 'beaten_opponents_combined', FormulaV20::config()['opponent_differential_scope'] );
$v19 = FormulaV19::config(); $v20 = FormulaV20::config();
unset( $v19['formula_version'], $v20['formula_version'], $v20['opponent_differential_scope'] );
$check( 'everything_else_same_as_v19', $v19, $v20 );
$check( 'v19_config_has_no_scope_key', false, array_key_exists( 'opponent_differential_scope', FormulaV19::config() ) );
$check( 'v18_config_has_no_scope_key', false, array_key_exists( 'opponent_differential_scope', FormulaV18::config() ) );

// Combined rating: the summed differential goes through the unchanged table once.
$v20f = new FormulaV20(); $v19f = new FormulaV19(); $v18f = new FormulaV18();
$check( 'v20_combines', true, $v20f->combines_win_opponents() );
$check( 'v19_per_win', false, $v19f->combines_win_opponents() );
$check( 'v18_per_win', false, $v18f->combines_win_opponents() );
foreach ( array( -10 => -2.0, -9 => 0.0, -1 => 0.0, 0 => 1.0, 10 => 1.0, 11 => 3.0, 30 => 3.0, 31 => 5.0, 60 => 5.0, 61 => 7.0, 100 => 7.0, 101 => 10.0, 211 => 10.0 ) as $sum => $points ) {
	$check( "combined_sum_{$sum}", $points, $v20f->win_opponent_points( array( $sum ) ) );
}
// Three beaten opponents at +20, +25 and +16: v1.9 gives 3 + 3 + 3 = 9; v2.0 rates the +61 sum once: 7.
$check( 'v19_three_wins', 9.0, $v19f->win_opponent_points( array( 20, 25, 16 ) ) );
$check( 'v20_three_wins', 7.0, $v20f->win_opponent_points( array( 20, 25, 16 ) ) );
// Twelve wins over +8 opponents: v1.9 gives 12 points; v2.0 rates +96 once: 7 (the cap is 10 for the whole career).
$check( 'v19_many_wins', 12.0, $v19f->win_opponent_points( array_fill( 0, 12, 8 ) ) );
$check( 'v20_many_wins', 7.0, $v20f->win_opponent_points( array_fill( 0, 12, 8 ) ) );
$check( 'v20_cap', 10.0, $v20f->win_opponent_points( array_fill( 0, 30, 50 ) ) );
// Weak opponents pull the sum down; strong ones can offset them.
$check( 'v20_weak_opponents', -2.0, $v20f->win_opponent_points( array( -4, -4, -3 ) ) );
$check( 'v20_mixed_opponents', 3.0, $v20f->win_opponent_points( array( -4, -4, 20 ) ) );
// Unknown records stay out of the sum; no known record at all is neutral, not +1.
$check( 'v20_unknown_left_out', 3.0, $v20f->win_opponent_points( array( 12, null, null ) ) );
$check( 'v20_all_unknown', 0.0, $v20f->win_opponent_points( array( null, null ) ) );
$check( 'v20_no_wins', 0.0, $v20f->win_opponent_points( array() ) );
$check( 'v20_known_zero', 1.0, $v20f->win_opponent_points( array( 0 ) ) );
$check( 'v20_loss_penalty_unchanged', $v19f->loss_quality_penalty_points( -12 ), $v20f->loss_quality_penalty_points( -12 ) );
$check( 'v20_finish_unchanged', 0.25, $v20f->finish_points( 'win', 'ko_tko' ) );

// Registry.
$check( 'current_version', 'v2.1', FormulaRegistry::current_version() );
$check( 'current_config', FormulaV21::config(), FormulaRegistry::current_config() );
$check( 'config_for_v20', FormulaV20::config(), FormulaRegistry::config_for_version( 'v2.0' ) );
$check( 'config_for_v19', FormulaV19::config(), FormulaRegistry::config_for_version( 'v1.9' ) );
$check( 'activation_supported', true, in_array( 'v2.0', FormulaRegistry::activation_supported_versions(), true ) );
$check( 'direct_scores', true, FormulaRegistry::uses_direct_scores( 'v2.0' ) );
$check( 'career_version', true, FormulaRegistry::is_career_version( 'v2.0' ) );
$check( 'known_points', true, FormulaRegistry::uses_known_points( 'v2.0' ) );
$check( 'career_formula_v20', FormulaV20::class, get_class( FormulaRegistry::career_formula( 'v2.0' ) ) );
$check( 'career_formula_v19', FormulaV19::class, get_class( FormulaRegistry::career_formula( 'v1.9' ) ) );
$check( 'per_finish_v20', 0.25, FormulaRegistry::points_per_finish( 'v2.0' ) );

// Calculator: the same frozen fights scored by v1.9 and v2.0.
$proof = static fn( int $wins, int $losses ): string => wp_json_encode( array( 'contract_version' => 1, 'opponent' => array( 'status' => 'known', 'evidence' => 'labelled_record_before_fight', 'record' => array( 'wins' => $wins, 'losses' => $losses ) ) ) );
$bout = static function ( int $id, string $result, string $method, ?array $opponent ) use ( $proof ): array {
	return array(
		'bout_id' => $id, 'event_id' => $id, 'event_date' => '2026-0' . $id . '-01', 'opponent_fighter_id' => 100 + $id, 'result_for_fighter' => $result, 'method_category' => $method,
		'prefight_wins' => null, 'prefight_losses' => null, 'prefight_draws' => null, 'prefight_nc' => null, 'prefight_record_raw' => null,
		'opponent_prefight_wins' => $opponent[0] ?? null, 'opponent_prefight_losses' => $opponent[1] ?? null, 'opponent_prefight_draws' => $opponent ? 0 : null, 'opponent_prefight_nc' => $opponent ? 0 : null,
		'opponent_prefight_record_raw' => $opponent ? $opponent[0] . '-' . $opponent[1] . '-0' : null, 'opponent_prefight_diff' => $opponent ? $opponent[0] - $opponent[1] : null,
		'record_evidence_json' => $opponent ? $proof( $opponent[0], $opponent[1] ) : null,
	);
};
$items = array(
	$bout( 1, 'win', 'ko_tko', array( 22, 2 ) ),      // +20
	$bout( 2, 'win', 'decision', array( 30, 5 ) ),    // +25
	$bout( 3, 'win', 'submission', array( 20, 4 ) ),  // +16
	$bout( 4, 'win', 'decision', null ),              // unknown record
	$bout( 5, 'loss', 'decision', array( 4, 10 ) ),   // −6 → −2 loss penalty
);
$fighter = array( 'id' => 7, 'date_of_birth' => '2000-01-01', 'birth_year' => 2000 );
$stats = array( 'wins' => 4, 'losses' => 1, 'finish_rate' => 0.5, 'last_fight_date' => '2026-05-01' );
$score = new ReflectionMethod( RankingCalculatorService::class, 'score_fighter' );
$score->setAccessible( true );
$run = static fn( string $version ) => $score->invoke( new RankingCalculatorService( $version ), $fighter, $stats, array( 'age' => 26, 'warnings' => array() ), $items, array( 'tapology' ), '2026-11-30 12:00:00' );
$r19 = $run( 'v1.9' )['breakdown']; $r20 = $run( 'v2.0' )['breakdown'];

$check( 'v19_win_points_per_win', 9.0, $r19['opponent_differential_points'] );
$check( 'v19_has_no_aggregate', false, array_key_exists( 'opponent_aggregate', $r19 ) );
$check( 'v20_win_points_combined', 7.0, $r20['opponent_differential_points'] );
$check( 'v20_aggregate', array( 'scope' => 'beaten_opponents_combined', 'wins' => 72, 'losses' => 11, 'diff' => 61, 'known_wins' => 3, 'unknown_wins' => 1, 'points' => 7.0 ), $r20['opponent_aggregate'] );
$check( 'v20_loss_penalty_unchanged', $r19['loss_quality_penalty_points'], $r20['loss_quality_penalty_points'] );
$check( 'v20_loss_penalty', -2.0, $r20['loss_quality_penalty_points'] );
$check( 'v20_per_fight_win_points_zero', array( 0.0, 0.0, 0.0, 0.0, 0.0 ), array_column( $r20['per_fight_items'], 'opponent_diff_points' ) );
$check( 'v20_per_fight_records_kept', array( 20, 25, 16, null, -6 ), array_column( $r20['per_fight_items'], 'opponent_prefight_diff' ) );
// 4 × 0.5 − 1.5 + 2 × 0.25 + 7 − 2 + 0 (age 26) = 6.0; v1.9 on the same fights: 8.0.
$check( 'v20_total', 6.0, $r20['total_score'] );
$check( 'v19_total', 8.0, $r19['total_score'] );
$check( 'only_opponent_component_differs', $r19['total_score'] - $r19['opponent_differential_points'], $r20['total_score'] - $r20['opponent_differential_points'] );

$none = $score->invoke( new RankingCalculatorService( 'v2.0' ), $fighter, $stats, array( 'age' => 26, 'warnings' => array() ), array( $items[3], $items[4] ), array( 'tapology' ), '2026-11-30 12:00:00' )['breakdown'];
$check( 'v20_only_unknown_wins_neutral', 0.0, $none['opponent_differential_points'] );
$check( 'v20_only_unknown_wins_aggregate', array( 'scope' => 'beaten_opponents_combined', 'wins' => 0, 'losses' => 0, 'diff' => null, 'known_wins' => 0, 'unknown_wins' => 1, 'points' => 0.0 ), $none['opponent_aggregate'] );

// Public DTOs explain the combined record and still add up to the score.
$impact = OpponentImpact::from_breakdown( $r20 );
$check( 'impact_win_points', 7.0, $impact['win_points'] ?? null );
$check( 'impact_loss_points', -2.0, $impact['loss_points'] ?? null );
$check( 'impact_beaten', array( 'wins' => 72, 'losses' => 11, 'diff' => 61, 'known_wins' => 3, 'unknown_wins' => 1, 'points' => 7.0 ), $impact['beaten_opponents'] ?? null );
$check( 'impact_coverage', 1, $impact['missing_record_bouts'] ?? null );
$impact19 = OpponentImpact::from_breakdown( $r19 );
$check( 'impact_v19_no_beaten', true, is_array( $impact19 ) && array_key_exists( 'beaten_opponents', $impact19 ) && null === $impact19['beaten_opponents'] );
$bad = $r20; $bad['opponent_aggregate']['points'] = 10.0;
$check( 'impact_rejects_mismatched_points', null, OpponentImpact::from_breakdown( $bad ) );
$bad = $r20; $bad['opponent_aggregate']['diff'] = 60;
$check( 'impact_rejects_mismatched_diff', null, OpponentImpact::from_breakdown( $bad ) );
$parts = ScoreComponents::from_breakdown( $r20, 6.0 );
$check( 'components_opponents', 5.0, $parts['opponent_points'] ?? null );
$fights = ScoringFights::from_breakdown( $r20 );
$check( 'fights_listed', 5, is_array( $fights ) ? count( $fights ) : null );
$check( 'fights_opponent_points_are_loss_penalties', -2.0, is_array( $fights ) ? array_sum( array_column( $fights, 'opponent_points' ) ) : null );
$check( 'fights_v19_still_listed', 5, count( ScoringFights::from_breakdown( $r19 ) ?? array() ) );

echo json_encode( array( 'ok' => ! $failed, 'checks' => $count, 'failed' => $failed ), JSON_PRETTY_PRINT ) . "\n";
exit( $failed ? 1 : 0 );
