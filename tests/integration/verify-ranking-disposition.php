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
use MMAF\DataEngine\Services\{EligibilityService,OtherSports,TrackingService};
use MMAF\DataEngine\Services\RegularImport\{Transaction,WriteGuard};

function disposition_expect( bool $condition, string $message ): void {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
	echo "PASS: $message\n";
}

function disposition_profile( array $fighter, int $wins, int $losses ): void {
	$profile = fixture_profile( $fighter, array(), array( 'wins' => $wins, 'losses' => $losses, 'draws' => 0, 'no_contests' => 0 ) );
	( new ProfileStore() )->put( $profile, 'tapology_fighter_profiles_v0_1' );
}

/** One bout on its own event; $prefight is the record labelled on the bout, proven unless said otherwise. */
function disposition_bout( array $fighter, string $date, string $result, ?array $prefight, bool $proven = true ): int {
	global $wpdb; $t = Schema::table_names(); $now = gmdate( 'Y-m-d H:i:s' );
	$wpdb->insert( $t['events'], array( 'event_name' => 'Disposition bout-record event ' . $fighter['fighter_id'] . ' ' . $date, 'event_date' => $date, 'status' => 'valid', 'created_at' => $now ) );
	$event = (int) $wpdb->insert_id;
	$wpdb->insert( $t['bouts'], array( 'event_id' => $event, 'status' => 'valid', 'created_at' => $now ) );
	$bout = (int) $wpdb->insert_id;
	$row = array( 'bout_id' => $bout, 'fighter_id' => $fighter['fighter_id'], 'participant_role' => 'fighter_a', 'result_for_fighter' => $result, 'created_at' => $now );
	if ( $prefight ) {
		list( $wins, $losses ) = $prefight;
		$row += array( 'prefight_wins' => $wins, 'prefight_losses' => $losses, 'prefight_draws' => 0, 'prefight_nc' => 0, 'prefight_record_raw' => "$wins-$losses-0" );
		if ( $proven ) { $row['record_evidence_json'] = wp_json_encode( array( 'contract_version' => 1, 'fighter' => array( 'status' => 'known', 'evidence' => 'labelled_record_at_fight', 'record' => array( 'wins' => $wins, 'losses' => $losses, 'draws' => 0, 'nc' => 0 ) ) ) ); }
	}
	$wpdb->insert( $t['bout_participants'], $row );
	if ( $wpdb->last_error ) { throw new RuntimeException( 'Cannot store the bout fixture: ' . $wpdb->last_error ); }
	return $bout;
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

	// A pause's own writes can land a second after its baseline: here linking the new fighter post waits for the next second.
	// That is not a later edit, so the closed preparation must not be reopened and the pause must not be due for a recheck.
	$disposition_late_link = static function( int $post_id, WP_Post $post ): void {
		if ( \MMAF\DataEngine\CPT\FighterPostType::POST_TYPE !== $post->post_type ) { return; }
		$second = time(); while ( time() === $second ) { usleep( 20000 ); }
	};
	foreach ( array( 'rule' => 948880050, 'admin' => 948880051 ) as $disposition_by => $disposition_source ) {
		$late = fixture_fighter( $disposition_source, 'Disposition Late Link ' . $disposition_by, array( 'date_of_birth' => '1998-01-01' ) );
		disposition_profile( $late, 8, 11 );
		$wpdb->insert( $queue, array( 'fighter_id' => $late['fighter_id'], 'status' => 'review', 'import_job_id' => 0, 'actor_user_id' => 1, 'attempts' => 0, 'requested_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		$started = gmdate( 'Y-m-d H:i:s' );
		add_action( 'wp_insert_post', $disposition_late_link, 10, 2 );
		if ( 'rule' === $disposition_by ) { $service->apply( $late['fighter_id'], 1, $reference, false ); } else { ( new TrackingService() )->set_mode( array( $late['fighter_id'] ), TrackingService::PAUSED, 'loss_limit', '', 'admin', 1 ); }
		remove_action( 'wp_insert_post', $disposition_late_link, 10 );
		$late_row = $repo->find( $late['fighter_id'] );
		disposition_expect( 'paused' === $late_row['tracking_mode'] && ! empty( $late_row['wp_post_id'] ) && (string) $late_row['updated_at'] > $started, "the $disposition_by pause linked its post a second after the pause began" );
		disposition_expect( (string) $late_row['tracking_last_checked_at'] === (string) $late_row['updated_at'], "the $disposition_by pause counts from after its own writes" );
		disposition_expect( ! ( new TrackingService() )->recheck_due( $late['fighter_id'] ), "the $disposition_by pause is not due for a recheck because of its own writes" );
		$late_status = (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM $queue WHERE fighter_id=%d", $late['fighter_id'] ) );
		disposition_expect( 'rule' === $disposition_by ? 'excluded' === $late_status : 'pending' !== $late_status, "the $disposition_by pause does not put the fighter back in preparation" );
	}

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

	// Without a stored profile the record labelled on the latest bout, plus its result, is evidence for a pause.
	$bout_losses = fixture_fighter( 948880040, 'Disposition Bout Record Losses' );
	$bout_losses_bout = disposition_bout( $bout_losses, '2026-06-01', 'loss', array( 8, 4 ) );
	$bout_losses_decision = $service->classify( $repo->find( $bout_losses['fighter_id'] ), $reference );
	disposition_expect( RankingDispositionService::TEMPORARY === $bout_losses_decision['outcome'] && in_array( 'loss_limit', $bout_losses_decision['reasons'], true ) && 'bout_recorded_record' === ( $bout_losses_decision['evidence']['record_source'] ?? null ) && 5 === ( $bout_losses_decision['evidence']['record']['losses'] ?? null ) && $bout_losses_bout === ( $bout_losses_decision['evidence']['record']['bout_id'] ?? null ), '8–4 before a loss is 8–5: over the loss limit without a profile' );
	disposition_expect( 'ranking-disposition-v6' === $bout_losses_decision['rule_version'], 'the decision carries the new rule version' );
	$service->apply( $bout_losses['fighter_id'], 1, $reference, false );
	$stored = $repo->find( $bout_losses['fighter_id'] );
	disposition_expect( 'paused' === $stored['tracking_mode'] && 'ineligible_loss_limit' === $stored['rankability_status'] && $bout_losses_bout === (int) $stored['tracking_last_checked_bout_id'], 'the bout-record exclusion is a pause with the latest bout as its baseline' );
	disposition_expect( ! ( new TrackingService() )->recheck_due( $bout_losses['fighter_id'] ), 'without a new bout the pause is not rechecked' );
	disposition_bout( $bout_losses, '2026-07-01', 'win', array( 10, 3 ) );
	disposition_expect( ( new TrackingService() )->recheck_due( $bout_losses['fighter_id'] ), 'a new bout makes the paused fighter due for a recheck, as before' );
	disposition_expect( ! in_array( 'loss_limit', $service->classify( $repo->find( $bout_losses['fighter_id'] ), $reference )['reasons'], true ), 'the new bout\'s record decides again (10–3 before a win passes)' );

	$bout_many = fixture_fighter( 948880042, 'Disposition Bout Record Many Bouts' );
	disposition_bout( $bout_many, '2026-06-01', 'win', array( 30, 0 ) );
	$bout_many_decision = $service->classify( $repo->find( $bout_many['fighter_id'] ), $reference );
	disposition_expect( RankingDispositionService::TEMPORARY === $bout_many_decision['outcome'] && in_array( 'pro_fights_over_30_unconfirmed', $bout_many_decision['reasons'], true ) && 31 === ( $bout_many_decision['evidence']['pro_fights']['count'] ?? null ), '30–0 before a win is 31 bouts: excluded without a profile' );

	$bout_stale = fixture_fighter( 948880043, 'Disposition Bout Record Stale' );
	disposition_bout( $bout_stale, '2026-06-01', 'loss', array( 4, 1 ) );
	disposition_bout( $bout_stale, '2026-07-01', 'win', null );
	disposition_expect( ! in_array( 'loss_limit', $service->classify( $repo->find( $bout_stale['fighter_id'] ), $reference )['reasons'], true ), 'an older bout\'s record is never used when the latest bout has none' );

	$bout_unproven = fixture_fighter( 948880044, 'Disposition Bout Record Unproven' );
	disposition_bout( $bout_unproven, '2026-06-01', 'loss', array( 8, 11 ), false );
	disposition_expect( ! in_array( 'loss_limit', $service->classify( $repo->find( $bout_unproven['fighter_id'] ), $reference )['reasons'], true ), 'a bout record without a proven label never excludes' );

	$bout_profiled = fixture_fighter( 948880045, 'Disposition Bout Record With Profile', array( 'date_of_birth' => null, 'birth_year' => null ) );
	( new ProfileStore() )->put( fixture_profile( $bout_profiled, array(), array( 'wins' => 3, 'losses' => 6, 'draws' => 0, 'no_contests' => 0 ), array( 'career_record_evidence' => array( 'scope' => 'all_combat_sports', 'verified' => false ) ) ), 'tapology_fighter_profiles_v0_1' );
	disposition_bout( $bout_profiled, '2026-06-01', 'loss', array( 8, 4 ) );
	disposition_expect( ! in_array( 'loss_limit', $service->classify( $repo->find( $bout_profiled['fighter_id'] ), $reference )['reasons'], true ), 'a fighter with a stored profile is judged on the profile, not on a bout record' );

	// Bouts in other sports never hold a fighter back: only the professional MMA record counts.
	$boxing_profile = static function( array $fighter, int $source, string $scraped_at ) use ( $basic_opponent ): array {
		$profile = fixture_profile( $fighter, array(
			fixture_fight( $source, $basic_opponent, 'win', array( 'fight_date' => '2026-10-05' ) ),
			fixture_fight( $source + 1, $basic_opponent, 'loss', array( 'fight_date' => '2025-03-01', 'discipline' => 'other', 'source_sport' => 'boxing', 'is_professional' => false ) ),
		), array( 'wins' => 1, 'losses' => 0, 'draws' => 0, 'no_contests' => 0 ), array( 'scraped_at' => $scraped_at ) );
		$profile['career_history_evidence']['complete'] = true;
		return $profile;
	};
	$boxer = fixture_fighter( 948880019, 'Disposition Boxing Candidate', array( 'date_of_birth' => '1999-01-01' ) );
	( new ProfileStore() )->put( $boxing_profile( $boxer, 948880020, '2026-11-01T10:00:00Z' ), 'tapology_fighter_profiles_v0_1' );
	disposition_expect( null === OtherSports::state( $boxer['fighter_id'] ), 'a stored profile with a boxing bout opens no review' );
	$boxer_decision = $service->classify( $repo->find( $boxer['fighter_id'] ), $reference );
	disposition_expect( RankingDispositionService::CANDIDATE === $boxer_decision['outcome'] && array() === $boxer_decision['reasons'], 'a fighter with a boxing bout is a candidate on the professional MMA record alone' );
	// A pause is lifted by the rules only when the rules set it; an administrator's own pause waits for an administrator.
	$boxer_before = $repo->find( $boxer['fighter_id'] );
	$pause = array( 'tracking_mode' => 'paused', 'tracking_reason' => 'admin_hold', 'tracking_source' => 'admin', 'tracking_return_candidate_at' => gmdate( 'Y-m-d H:i:s' ), 'is_rankable' => 0, 'rankability_status' => 'paused' );
	$wpdb->update( $tables['fighters'], $pause, array( 'id' => $boxer['fighter_id'] ) );
	$held = $service->apply( $boxer['fighter_id'], 1, $reference, false );
	disposition_expect( ! empty( $held['requires_admin'] ) && 'paused' === $repo->find( $boxer['fighter_id'] )['tracking_mode'], 'an administrator\'s pause is not lifted by the rules' );
	$wpdb->update( $tables['fighters'], array( 'tracking_source' => 'ranking_disposition' ) + $pause, array( 'id' => $boxer['fighter_id'] ) );
	$service->apply( $boxer['fighter_id'], 1, $reference, false );
	$lifted = $repo->find( $boxer['fighter_id'] );
	disposition_expect( 'normal' === $lifted['tracking_mode'] && 'pending_review' === $lifted['rankability_status'] && 0 === (int) $lifted['is_rankable'], 'a pause the rules set is lifted by them, with ranking approval still manual' );
	$wpdb->update( $tables['fighters'], array_intersect_key( $boxer_before, array_flip( array( 'tracking_mode', 'tracking_reason', 'tracking_source', 'tracking_return_candidate_at', 'tracking_changed_at', 'tracking_revision', 'is_rankable', 'rankability_status', 'is_public', 'status' ) ) ), array( 'id' => $boxer['fighter_id'] ) );
	$boxer_eligibility = ( new EligibilityService() )->evaluate( $repo->find( $boxer['fighter_id'] ), array( 'wins' => 1, 'losses' => 0 ), $reference );
	disposition_expect( ! array_filter( (array) $boxer_eligibility['reasons'], static fn( $reason ) => false !== strpos( (string) $reason, 'other_sports' ) ), 'eligibility has no other-sports gate' );

	// Fighters the former review held back are released once.
	$review_items = $tables['review_items'];
	$old_review = static function( int $fighter_id, string $status, ?string $action ) use ( $wpdb, $review_items ): void {
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( $review_items, array( 'item_type' => OtherSports::ITEM_TYPE, 'item_key' => OtherSports::key( $fighter_id ), 'source_type' => 'tapology', 'canonical_id' => $fighter_id, 'status' => $status, 'action_taken' => $action, 'created_at' => $now, 'updated_at' => $now ) );
	};
	$old_removal = static function( array $fighter ) use ( $old_review ): void {
		( new TrackingService() )->set_mode( array( $fighter['fighter_id'] ), TrackingService::OPPONENT_ONLY, OtherSports::REMOVED, '', OtherSports::ITEM_TYPE, 1 );
		$old_review( $fighter['fighter_id'], 'resolved', OtherSports::REMOVED );
	};
	$waiting = fixture_fighter( 948880031, 'Disposition Boxing Waiting', array( 'date_of_birth' => '1999-01-01' ) );
	( new ProfileStore() )->put( $boxing_profile( $waiting, 948880032, '2026-11-01T10:00:00Z' ), 'tapology_fighter_profiles_v0_1' );
	$old_review( $waiting['fighter_id'], 'open', null );
	disposition_expect( RankingDispositionService::CANDIDATE === $service->classify( $repo->find( $waiting['fighter_id'] ), $reference )['outcome'], 'a review left open by the former rule no longer holds the fighter' );

	$removed = fixture_fighter( 948880024, 'Disposition Boxing Removed', array( 'date_of_birth' => '1999-01-01' ) );
	( new ProfileStore() )->put( $boxing_profile( $removed, 948880025, '2026-11-01T10:00:00Z' ), 'tapology_fighter_profiles_v0_1' );
	$old_removal( $removed );
	disposition_expect( OtherSports::RANKABILITY_STATUS === $repo->find( $removed['fighter_id'] )['rankability_status'], 'the former removal is in place before the release' );

	$removed_old = fixture_fighter( 948880029, 'Disposition Boxing Removed Too Old', array( 'date_of_birth' => '1980-01-01' ) );
	( new ProfileStore() )->put( $boxing_profile( $removed_old, 948880030, '2026-11-01T10:00:00Z' ), 'tapology_fighter_profiles_v0_1' );
	$old_removal( $removed_old );

	$preview = OtherSports::release( false, 1, 500 );
	disposition_expect( 1 === $preview['counts']['reviews_closed'] && 1 === $preview['counts']['fighters_returned'] && 1 === $preview['counts']['fighters_excluded_by_rule'] && 'removed' === OtherSports::state( $removed['fighter_id'] ) && 'open' === OtherSports::state( $waiting['fighter_id'] ), 'the dry run counts the release and changes nothing' );
	$released = OtherSports::release( true, 1, 500 );
	disposition_expect( ! empty( $released['done'] ) && 0 === $released['counts']['failed'], 'the release finishes without failures' );
	disposition_expect( 'ignored' === OtherSports::state( $waiting['fighter_id'] ), 'an open review is closed by the release' );
	$back = $repo->find( $removed['fighter_id'] );
	disposition_expect( 'normal' === $back['tracking_mode'] && 'pending_review' === $back['rankability_status'] && OtherSports::RELEASE_SOURCE === $back['tracking_source'] && 'ignored' === OtherSports::state( $removed['fighter_id'] ), 'a fighter removed only for other sports returns to normal tracking' );
	disposition_expect( RankingDispositionService::CANDIDATE === $service->classify( $back, $reference )['outcome'], 'the returned fighter is judged on the professional MMA record alone' );
	$still_out = $repo->find( $removed_old['fighter_id'] );
	disposition_expect( 'opponent_only' === $still_out['tracking_mode'] && 'ineligible_age' === $still_out['rankability_status'] && 'ranking_disposition' === $still_out['tracking_source'], 'a removed fighter another rule excludes stays out under that rule' );
	disposition_expect( 0 === array_sum( OtherSports::release( true, 1, 500 )['counts'] ), 'a second release finds nothing to do' );

	// Only a professional MMA bout is a professional appearance: a pro boxing bout is not.
	$appearance = static function( int $source, string $name, array $values ) use ( $service, $repo, $basic_opponent, $reference ): bool {
		$fighter = fixture_fighter( $source, $name, array( 'date_of_birth' => '1980-01-01' ) );
		( new ProfileStore() )->put( fixture_profile( $fighter, array( fixture_fight( $source + 1, $basic_opponent, 'win', $values ) ), array( 'wins' => 0, 'losses' => 0, 'draws' => 0, 'no_contests' => 0 ) ), 'tapology_fighter_profiles_v0_1' );
		$row = $repo->find( $fighter['fighter_id'] );
		return $service->can_publish_basic_profile( $row, $service->classify( $row, $reference ) );
	};
	disposition_expect( $appearance( 948880034, 'Disposition Pro MMA Appearance', array() ), 'a professional MMA appearance permits a basic profile' );
	disposition_expect( ! $appearance( 948880036, 'Disposition Pro Boxing Appearance', array( 'discipline' => 'other', 'source_sport' => 'boxing' ) ), 'a professional boxing bout is not a professional MMA appearance' );
} finally {
	Transaction::rollback();
	WriteGuard::$worker = false;
}
echo "Ranking-disposition integration checks completed.\n";
