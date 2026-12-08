<?php
/** Synthetic checks for the shared ranking-disposition gate. */
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/synthetic-fixtures.php';

use MMAF\DataEngine\Migrations\MigrationRunner;
use MMAF\DataEngine\Migrations\Schema;
use MMAF\DataEngine\Repositories\FighterRepository;
use MMAF\DataEngine\Services\DataPipeline\ProfileStore;
use MMAF\DataEngine\Services\DataPipeline\Schema as PipelineSchema;
use MMAF\DataEngine\Services\RankingDispositionService;
use MMAF\DataEngine\Services\{EligibilityService,OtherSports};
use MMAF\DataEngine\Services\RegularImport\{Transaction,WriteGuard};

function disposition_expect( bool $condition, string $message ): void {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
	echo "PASS: $message\n";
}

function disposition_profile( array $fighter, int $wins, int $losses ): void {
	$profile = fixture_profile( $fighter, array(), array( 'wins' => $wins, 'losses' => $losses, 'draws' => 0, 'no_contests' => 0 ) );
	( new ProfileStore() )->put( $profile, 'tapology_fighter_profiles_v0_1' );
}

set_exception_handler( static function( Throwable $error ): void { fwrite( STDERR, $error->getMessage() . "\n" ); exit( 1 ); } );
MigrationRunner::run();
wp_set_current_user( 1 );
global $wpdb;
$tables = Schema::table_names();
$queue = PipelineSchema::tables()['queue'];
Transaction::begin();
WriteGuard::$worker = true;
try {
	$service = new RankingDispositionService();
	$repo = new FighterRepository();
	$reference = '2026-11-08';

	$benson = fixture_fighter( 948880001, 'Disposition Benson', array( 'date_of_birth' => '1998-01-01' ) );
	disposition_profile( $benson, 8, 11 );
	$wpdb->insert( $queue, array( 'fighter_id' => $benson['fighter_id'], 'status' => 'review', 'import_job_id' => 0, 'actor_user_id' => 1, 'attempts' => 0, 'requested_at' => gmdate( 'Y-m-d H:i:s' ) ) );
	$decision = $service->classify( $repo->find( $benson['fighter_id'] ), $reference );
	disposition_expect( RankingDispositionService::TEMPORARY === $decision['outcome'] && in_array( 'loss_limit', $decision['reasons'], true ), '8–11 is temporarily outside ranking for the loss limit' );
	$service->apply( $benson['fighter_id'], 1, $reference, false );
	$stored = $repo->find( $benson['fighter_id'] );
	disposition_expect( 'paused' === $stored['tracking_mode'] && 0 === (int) $stored['is_rankable'] && 'ineligible_loss_limit' === $stored['rankability_status'], 'loss-limit decision removes ranking permission without hiding the fighter' );
	disposition_expect( 'excluded' === $wpdb->get_var( $wpdb->prepare( "SELECT status FROM $queue WHERE fighter_id=%d", $benson['fighter_id'] ) ), 'existing ranking preparation is closed as excluded' );
	$service->apply( $benson['fighter_id'], 1, $reference, false );
	disposition_expect( 'excluded' === $wpdb->get_var( $wpdb->prepare( "SELECT status FROM $queue WHERE fighter_id=%d", $benson['fighter_id'] ) ), 'repeating the exclusion does not reopen review' );
	$stored = $repo->find( $benson['fighter_id'] );
	disposition_expect( ! empty( $stored['tracking_last_checked_at'] ) && null !== $stored['tracking_last_checked_bout_id'], 'a pause from the rules records the same baseline as a manual pause' );
	$tracking = new \MMAF\DataEngine\Services\TrackingService();
	$checked_ids = static function() use ( $wpdb, $tables ): array { return array_map( 'intval', $wpdb->get_col( "SELECT id FROM {$tables['fighters']} WHERE tracking_mode='paused' AND tracking_return_candidate_at IS NULL" ) ); };
	$tracking->refresh_paused_candidates( $reference, 1 );
	disposition_expect( (string) $repo->find( $benson['fighter_id'] )['tracking_last_checked_at'] === (string) $stored['tracking_last_checked_at'], 'a paused fighter without a new bout is not rechecked' );
	$wpdb->update( $tables['fighters'], array( 'tracking_last_checked_at' => null, 'tracking_last_checked_bout_id' => null ), array( 'id' => $benson['fighter_id'] ) );
	$tracking->refresh_paused_candidates( $reference, 1 );
	$legacy = $repo->find( $benson['fighter_id'] );
	disposition_expect( ! empty( $legacy['tracking_last_checked_at'] ) && null !== $legacy['tracking_last_checked_bout_id'] && empty( $legacy['tracking_return_candidate_at'] ), 'a pause written without a baseline gets one from the bouts it held, not a review' );
	disposition_expect( in_array( $benson['fighter_id'], $checked_ids(), true ), 'the legacy pause stays paused and out of review' );

	$marte = fixture_fighter( 948880002, 'Disposition Marte', array( 'date_of_birth' => '1987-01-01' ) );
	$age = $service->classify( $repo->find( $marte['fighter_id'] ), $reference );
	disposition_expect( RankingDispositionService::PERMANENT === $age['outcome'] && in_array( 'age_over_34', $age['reasons'], true ), 'a confirmed 39-year-old is permanently outside ranking' );
	$thirty_four = fixture_fighter( 948880003, 'Disposition Age 34', array( 'date_of_birth' => '1991-11-09' ) );
	$age34 = $service->classify( $repo->find( $thirty_four['fighter_id'] ), $reference );
	disposition_expect( ! in_array( 'age_over_34', $age34['reasons'], true ), 'a fighter still aged 34 is not excluded by age' );
	$birth_year_only = fixture_fighter( 948880004, 'Disposition Year Only', array( 'date_of_birth' => null, 'birth_year' => 1991 ) );
	$year_only = $service->classify( $repo->find( $birth_year_only['fighter_id'] ), $reference );
	disposition_expect( ! in_array( 'age_over_34', $year_only['reasons'], true ), 'a borderline birth year does not cause a premature permanent exclusion' );

	$thirty = fixture_fighter( 948880005, 'Disposition Thirty Bouts', array( 'date_of_birth' => '1999-01-01' ) );
	disposition_profile( $thirty, 30, 0 );
	$thirty_decision = $service->classify( $repo->find( $thirty['fighter_id'] ), $reference );
	disposition_expect( ! in_array( 'confirmed_pro_fights_over_30', $thirty_decision['reasons'], true ), 'exactly 30 professional bouts is not a permanent exclusion' );
	$thirty_one = fixture_fighter( 948880006, 'Disposition Thirty One Bouts', array( 'date_of_birth' => '1999-01-01' ) );
	disposition_profile( $thirty_one, 31, 0 );
	$over_limit = $service->classify( $repo->find( $thirty_one['fighter_id'] ), $reference );
	disposition_expect( RankingDispositionService::PERMANENT === $over_limit['outcome'] && in_array( 'confirmed_pro_fights_over_30', $over_limit['reasons'], true ), '31 professional bouts is permanently outside ranking' );
	$early = fixture_fighter( 948880007, 'Disposition Early Career', array( 'date_of_birth' => '1999-01-01' ) );
	disposition_profile( $early, 4, 1 );
	$early_decision = $service->classify( $repo->find( $early['fighter_id'] ), $reference );
	disposition_expect( ! in_array( 'loss_limit', $early_decision['reasons'], true ), 'fewer than five wins with one loss passes the loss limit' );
	$early_losses = fixture_fighter( 948880012, 'Disposition Early Career Losses', array( 'date_of_birth' => '1999-01-01' ) );
	disposition_profile( $early_losses, 4, 2 );
	$early_losses_decision = $service->classify( $repo->find( $early_losses['fighter_id'] ), $reference );
	disposition_expect( RankingDispositionService::TEMPORARY === $early_losses_decision['outcome'] && in_array( 'loss_limit', $early_losses_decision['reasons'], true ) && 1 === ( $early_losses_decision['evidence']['record']['allowed_losses'] ?? null ), 'fewer than five wins with two losses is temporarily outside ranking' );
	$ufc = fixture_fighter( 948880008, 'Disposition UFC', array( 'in_ufc' => 1, 'date_of_birth' => '1999-01-01' ) );
	$ufc_decision = $service->classify( $repo->find( $ufc['fighter_id'] ), $reference );
	disposition_expect( RankingDispositionService::PERMANENT === $ufc_decision['outcome'] && in_array( 'confirmed_ufc_signing', $ufc_decision['reasons'], true ), 'a confirmed UFC signing is permanently outside ranking' );
	$basic = fixture_fighter( 948880009, 'Disposition Basic Public Profile', array( 'date_of_birth' => '1980-01-01' ) );
	$basic_opponent = fixture_fighter( 948880010, 'Disposition Basic Profile Opponent' );
	$basic_fight = fixture_fight( 948880011, $basic_opponent, 'win' );
	$basic_profile = fixture_profile( $basic, array( $basic_fight ), array() );
	( new ProfileStore() )->put( $basic_profile, 'tapology_fighter_profiles_v0_1' );
	$basic_decision = $service->classify( $repo->find( $basic['fighter_id'] ), $reference );
	disposition_expect( RankingDispositionService::PERMANENT === $basic_decision['outcome'] && $service->can_publish_basic_profile( $repo->find( $basic['fighter_id'] ), $basic_decision ), 'a verified professional appearance permits a basic public profile without an accepted aggregate' );
	$service->apply( $basic['fighter_id'], 1, $reference, false );
	disposition_expect( 1 === (int) $repo->find( $basic['fighter_id'] )['is_public'] && 0 === (int) $repo->find( $basic['fighter_id'] )['is_rankable'], 'basic publication never restores ranking permission' );

	// Waiting for a confirmed record or a date of birth never hides a rule that already excludes.
	$unverified = array( 'career_record_evidence' => array( 'scope' => 'professional_mma', 'verified' => false ) );
	$no_dob_losses = fixture_fighter( 948880013, 'Disposition No DoB Losses', array( 'date_of_birth' => null, 'birth_year' => null ) );
	( new ProfileStore() )->put( fixture_profile( $no_dob_losses, array(), array( 'wins' => 8, 'losses' => 11, 'draws' => 0, 'no_contests' => 0 ), $unverified ), 'tapology_fighter_profiles_v0_1' );
	$no_dob_losses_decision = $service->classify( $repo->find( $no_dob_losses['fighter_id'] ), $reference );
	disposition_expect( RankingDispositionService::TEMPORARY === $no_dob_losses_decision['outcome'] && in_array( 'loss_limit', $no_dob_losses_decision['reasons'], true ) && 'unverified_source_record' === ( $no_dob_losses_decision['evidence']['record_source'] ?? null ), 'an unconfirmed 8–11 record excludes without a date of birth' );
	$service->apply( $no_dob_losses['fighter_id'], 1, $reference, false );
	$stored = $repo->find( $no_dob_losses['fighter_id'] );
	disposition_expect( 'paused' === $stored['tracking_mode'] && 'ineligible_loss_limit' === $stored['rankability_status'], 'the unconfirmed exclusion is temporary (paused), never permanent' );

	$no_dob_ok = fixture_fighter( 948880014, 'Disposition No DoB Clean', array( 'date_of_birth' => null, 'birth_year' => null ) );
	( new ProfileStore() )->put( fixture_profile( $no_dob_ok, array( fixture_fight( 948880015, $basic_opponent, 'win' ) ), array( 'wins' => 6, 'losses' => 1, 'draws' => 0, 'no_contests' => 0 ), $unverified ), 'tapology_fighter_profiles_v0_1' );
	$no_dob_ok_decision = $service->classify( $repo->find( $no_dob_ok['fighter_id'] ), $reference );
	disposition_expect( RankingDispositionService::UNRESOLVED === $no_dob_ok_decision['outcome'] && 'age_unresolved' === ( $no_dob_ok_decision['reasons'][0] ?? null ), 'a fighter that passes every other rule waits with "missing date of birth" first' );

	// A profile read before record proofs existed: its header record still excludes, temporarily.
	$legacy_profile = array( 'career_record_evidence' => null, 'parser_version' => 'profile_dom_v2', 'career_history_evidence' => null );
	$legacy = fixture_fighter( 948880090, 'Disposition Legacy Losses', array( 'date_of_birth' => null, 'birth_year' => null ) );
	( new ProfileStore() )->put( fixture_profile( $legacy, array(), array( 'wins' => 3, 'losses' => 6, 'draws' => 0, 'no_contests' => 0 ), $legacy_profile ), 'tapology_fighter_profiles_v0_1' );
	$legacy_decision = $service->classify( $repo->find( $legacy['fighter_id'] ), $reference );
	disposition_expect( RankingDispositionService::TEMPORARY === $legacy_decision['outcome'] && in_array( 'loss_limit', $legacy_decision['reasons'], true ) && 'legacy_source_record' === ( $legacy_decision['evidence']['record_source'] ?? null ), 'a legacy profile record over the loss limit excludes without a fresh scrape' );
	$service->apply( $legacy['fighter_id'], 1, $reference, false );
	disposition_expect( 'paused' === $repo->find( $legacy['fighter_id'] )['tracking_mode'], 'the legacy-record exclusion is a pause, re-checked on a new fight' );
	// A record proven for another scope is never used, legacy or not.
	$other_scope = fixture_fighter( 948880091, 'Disposition Other Scope Losses', array( 'date_of_birth' => null, 'birth_year' => null ) );
	( new ProfileStore() )->put( fixture_profile( $other_scope, array(), array( 'wins' => 3, 'losses' => 6, 'draws' => 0, 'no_contests' => 0 ), array( 'career_record_evidence' => array( 'scope' => 'all_combat_sports', 'verified' => false ) ) ), 'tapology_fighter_profiles_v0_1' );
	$other_scope_decision = $service->classify( $repo->find( $other_scope['fighter_id'] ), $reference );
	disposition_expect( ! in_array( 'loss_limit', $other_scope_decision['reasons'], true ), 'a record proven for another scope never excludes' );

	$many = fixture_fighter( 948880016, 'Disposition Unconfirmed Many Bouts', array( 'date_of_birth' => '1999-01-01' ) );
	( new ProfileStore() )->put( fixture_profile( $many, array(), array( 'wins' => 31, 'losses' => 0, 'draws' => 0, 'no_contests' => 0 ), $unverified ), 'tapology_fighter_profiles_v0_1' );
	$many_decision = $service->classify( $repo->find( $many['fighter_id'] ), $reference );
	disposition_expect( RankingDispositionService::TEMPORARY === $many_decision['outcome'] && in_array( 'pro_fights_over_30_unconfirmed', $many_decision['reasons'], true ), 'an unconfirmed record over 30 bouts excludes temporarily' );
	$service->apply( $many['fighter_id'], 1, $reference, false );
	disposition_expect( 'ineligible_too_many_fights' === $repo->find( $many['fighter_id'] )['rankability_status'], 'the unconfirmed bout-count exclusion keeps its own status' );

	$idle = fixture_fighter( 948880017, 'Disposition Unconfirmed Inactive', array( 'date_of_birth' => null, 'birth_year' => null ) );
	( new ProfileStore() )->put( fixture_profile( $idle, array( fixture_fight( 948880018, $basic_opponent, 'win', array( 'fight_date' => '2024-01-06' ) ) ), array( 'wins' => 3, 'losses' => 0, 'draws' => 0, 'no_contests' => 0 ), $unverified ), 'tapology_fighter_profiles_v0_1' );
	$idle_decision = $service->classify( $repo->find( $idle['fighter_id'] ), $reference );
	disposition_expect( RankingDispositionService::TEMPORARY === $idle_decision['outcome'] && in_array( 'inactive_24_months', $idle_decision['reasons'], true ) && 'latest_known_fight' === ( $idle_decision['evidence']['last_fight']['source'] ?? null ), 'the latest known fight proves inactivity without a confirmed record' );

	// Bouts in other sports: the admin decides once, and the decision is remembered.
	$boxing_profile = static function( array $fighter, int $source, string $scraped_at ) use ( $basic_opponent ): array {
		$profile = fixture_profile( $fighter, array(
			fixture_fight( $source, $basic_opponent, 'win', array( 'fight_date' => '2026-10-05' ) ),
			fixture_fight( $source + 1, $basic_opponent, 'loss', array( 'fight_date' => '2025-03-01', 'discipline' => 'other', 'source_sport' => 'boxing', 'is_professional' => false ) ),
		), array( 'wins' => 1, 'losses' => 0, 'draws' => 0, 'no_contests' => 0 ), array( 'scraped_at' => $scraped_at ) );
		$profile['career_history_evidence']['complete'] = true;
		return $profile;
	};
	$keep = fixture_fighter( 948880019, 'Disposition Boxing Keep', array( 'date_of_birth' => '1999-01-01' ) );
	( new ProfileStore() )->put( $boxing_profile( $keep, 948880020, '2026-11-01T10:00:00Z' ), 'tapology_fighter_profiles_v0_1' );
	disposition_expect( 'open' === OtherSports::state( $keep['fighter_id'] ), 'a stored profile with a boxing bout opens the other-sports review' );
	$keep_decision = $service->classify( $repo->find( $keep['fighter_id'] ), $reference );
	disposition_expect( RankingDispositionService::UNRESOLVED === $keep_decision['outcome'] && array( OtherSports::REVIEW_REASON ) === $keep_decision['reasons'], 'an otherwise rankable fighter waits for the admin only because of other sports' );
	$keep_eligibility = ( new EligibilityService() )->evaluate( $repo->find( $keep['fighter_id'] ) + array( 'other_sports_review_open' => 'open' === ( OtherSports::states( array( $keep['fighter_id'] ) )[ $keep['fighter_id'] ] ?? null ) ), array( 'wins' => 1, 'losses' => 0 ), $reference );
	disposition_expect( in_array( OtherSports::REVIEW_REASON, $keep_eligibility['reasons'], true ), 'while the review is open the fighter is not on the ranking' );
	disposition_expect( 1 === OtherSports::keep( array( $keep['fighter_id'] ), 1 ) && 'kept' === OtherSports::state( $keep['fighter_id'] ), 'keep records the decision' );
	( new ProfileStore() )->put( $boxing_profile( $keep, 948880022, '2026-11-03T10:00:00Z' ), 'tapology_fighter_profiles_v0_1' );
	disposition_expect( 'kept' === OtherSports::state( $keep['fighter_id'] ) && ! in_array( OtherSports::REVIEW_REASON, $service->classify( $repo->find( $keep['fighter_id'] ), $reference )['reasons'], true ), 'a kept fighter is never asked again, even after a newer profile with another boxing bout' );

	$remove = fixture_fighter( 948880024, 'Disposition Boxing Remove', array( 'date_of_birth' => '1999-01-01' ) );
	( new ProfileStore() )->put( $boxing_profile( $remove, 948880025, '2026-11-01T10:00:00Z' ), 'tapology_fighter_profiles_v0_1' );
	disposition_expect( 1 === OtherSports::remove( array( $remove['fighter_id'] ), 1 ), 'remove records the decision' );
	$removed = $repo->find( $remove['fighter_id'] );
	disposition_expect( 'opponent_only' === $removed['tracking_mode'] && OtherSports::RANKABILITY_STATUS === $removed['rankability_status'] && 0 === (int) $removed['is_rankable'], 'a removed fighter is opponent-only (never scraped again) and out of the ranking' );
	( new ProfileStore() )->put( $boxing_profile( $remove, 948880027, '2026-11-03T10:00:00Z' ), 'tapology_fighter_profiles_v0_1' );
	disposition_expect( 'removed' === OtherSports::state( $remove['fighter_id'] ), 'a removed fighter is recognised and never put back in review' );

	$excluded = fixture_fighter( 948880029, 'Disposition Boxing Too Old', array( 'date_of_birth' => '1980-01-01' ) );
	( new ProfileStore() )->put( $boxing_profile( $excluded, 948880030, '2026-11-01T10:00:00Z' ), 'tapology_fighter_profiles_v0_1' );
	disposition_expect( RankingDispositionService::PERMANENT === $service->classify( $repo->find( $excluded['fighter_id'] ), $reference )['outcome'], 'a fighter another rule excludes is excluded without asking the admin' );
} finally {
	Transaction::rollback();
	WriteGuard::$worker = false;
}
echo "Ranking-disposition integration checks completed.\n";
