<?php
/** Deterministic Formula v2.1 checks: a verified career stays current until a known result is missing. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', dirname( __DIR__, 4 ) . DIRECTORY_SEPARATOR ); }
global $wpdb;
if ( ! isset( $wpdb ) ) { $wpdb = (object) array( 'prefix' => 'wp_' ); }

$base = dirname( __DIR__ ) . '/includes/';
foreach ( array( 'FormulaV13', 'FormulaV14', 'FormulaV15', 'FormulaV16', 'FormulaV17', 'FormulaV18', 'FormulaV19', 'FormulaV20', 'FormulaV21', 'FormulaRegistry' ) as $class ) {
	require_once $base . 'Services/Formula/' . $class . '.php';
}
require_once $base . 'Services/Scoring/CareerAssessment.php';

use MMAF\DataEngine\Services\Formula\FormulaRegistry;
use MMAF\DataEngine\Services\Formula\FormulaV20;
use MMAF\DataEngine\Services\Formula\FormulaV21;
use MMAF\DataEngine\Services\Scoring\CareerAssessment;

$failed = array(); $count = 0;
$check = static function ( string $name, $expected, $actual ) use ( &$failed, &$count ): void {
	++$count;
	if ( $expected !== $actual ) { $failed[ $name ] = array( 'expected' => $expected, 'actual' => $actual ); }
};

// Identity: v2.1 is v2.0 with one evidence switch; scoring is unchanged.
$v20 = FormulaV20::config(); $v21 = FormulaV21::config();
$check( 'version', 'v2.1', FormulaV21::VERSION );
$check( 'no_age_limit', null, $v21['scoring_scope']['max_verification_age_days'] );
$check( 'policy', 'until_new_known_result', $v21['scoring_scope']['verification_policy'] );
unset( $v20['formula_version'], $v21['formula_version'], $v20['scoring_scope']['max_verification_age_days'], $v21['scoring_scope']['max_verification_age_days'], $v21['scoring_scope']['verification_policy'] );
$check( 'scoring_same_as_v20', $v20, $v21 );

// Registry.
$check( 'current_version', 'v2.1', FormulaRegistry::current_version() );
$check( 'career_version', true, FormulaRegistry::is_career_version( 'v2.1' ) );
$check( 'activation_supported', true, in_array( 'v2.1', FormulaRegistry::activation_supported_versions(), true ) );
$check( 'career_formula', FormulaV21::class, get_class( FormulaRegistry::career_formula( 'v2.1' ) ) );
$check( 'max_days_v21', null, FormulaRegistry::verification_max_days( 'v2.1' ) );
$check( 'max_days_current', null, FormulaRegistry::verification_max_days() );
$check( 'max_days_v20_unchanged', 30, FormulaRegistry::verification_max_days( 'v2.0' ) );

// Freshness: a five-month-old verification stays current without an age limit, never a future one.
$check( 'old_profile_current_v21', true, CareerAssessment::fresh( '2026-07-01 10:00:00', '2026-12-07 10:00:00', null ) );
$check( 'old_profile_stale_v20', false, CareerAssessment::fresh( '2026-07-01 10:00:00', '2026-12-07 10:00:00', 30 ) );
$check( 'recent_profile_v20', true, CareerAssessment::fresh( '2026-11-20 10:00:00', '2026-12-07 10:00:00', 30 ) );
$check( 'future_profile_rejected', false, CareerAssessment::fresh( '2026-12-08 10:00:00', '2026-12-07 10:00:00', null ) );
$check( 'missing_profile_rejected', false, CareerAssessment::fresh( null, '2026-12-07 10:00:00', null ) );

if ( $failed ) { fwrite( STDERR, json_encode( $failed, JSON_PRETTY_PRINT ) . "\n" ); exit( 1 ); }
echo "Formula v2.1 checks passed ($count)\n";
