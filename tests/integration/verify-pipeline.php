<?php
require __DIR__.'/bootstrap.php';
require __DIR__.'/synthetic-fixtures.php';
require __DIR__.'/pipeline-tests/LegacyStatsRebuildService.php';
require __DIR__.'/pipeline-tests/LegacyRankingCalculatorService.php';
use MMAF\DataEngine\Services\DataPipeline\{ProfileStore,Processor,Schema as PipelineSchema};
use MMAF\DataEngine\Services\RegularImport\{Transaction,WriteGuard,CareerHistory};
use MMAF\DataEngine\Services\{StatsRebuildService,LegacyStatsRebuildService,RankingCalculatorService,LegacyRankingCalculatorService,FighterReadinessService,FieldProvenanceService};
use MMAF\DataEngine\Migrations\Schema;
use MMAF\DataEngine\Repositories\{FighterRepository,FighterSourceRepository,RankingRunRepository};
use MMAF\DataEngine\Services\Operations\{Jobs,Schema as Operations};
function check($ok,$reason){if(!$ok){throw new RuntimeException($reason);}echo "PASS: $reason\n";}
function stats_content($table){global $wpdb;return $wpdb->get_results("SELECT fighter_id,wins,losses,draws,nc,pro_fights_count,ko_tko_wins,submission_wins,decision_wins,finish_wins,finish_rate,last_fight_date,streak,recent_form,activity_status,warnings_json FROM $table ORDER BY fighter_id",ARRAY_A);}
function ranking_content($table,$run){global $wpdb;return $wpdb->get_results($wpdb->prepare("SELECT board_key,fighter_id,rank_position,total_score,raw_score,sample_size,quality_flags_json,breakdown_json,eligibility_json,warnings_json FROM $table WHERE ranking_run_id=%d ORDER BY board_key,rank_position",$run),ARRAY_A);}
function drive_processor(): array {
 for($n=0;$n<2000;++$n){$result=(new Processor())->work();$state=Processor::status()['calculation'];
  if(!empty($result['error']) || !empty($result['blocked'])){throw new RuntimeException('Processor cannot continue: '.wp_json_encode($result));}
  if(!Processor::pending() && empty($state['pending'])){return $result;}
 }
 throw new RuntimeException('Processor exceeded its test step budget.');
}
set_exception_handler(function($e){fwrite(STDERR,$e->getMessage().' at '.$e->getFile().':'.$e->getLine()."\n");exit(1);});
\MMAF\DataEngine\Migrations\MigrationRunner::run();wp_set_current_user(1);
// This suite exercises the automatic preparation chain; production defaults to manual approval.
add_filter('mmaf_auto_calculation','__return_true');
$t=Schema::table_names();$p=PipelineSchema::tables();$store=new ProfileStore();$now=gmdate('Y-m-d H:i:s');
$active=(new RankingRunRepository())->get_active_ranking_run_id();
$rank_hash=hash('sha256',wp_json_encode($wpdb->get_results("SELECT * FROM {$t['ranking_current']} ORDER BY id",ARRAY_A)));
// Any accidental fetch during preparation fails the test immediately.
add_filter('pre_http_request',static function(){throw new RuntimeException('Preparation attempted a network request.');});
WriteGuard::$worker=true;Transaction::begin();
try {
 fixture_canonical_baseline();
 $start=microtime(true);memory_reset_peak_usage();$legacy=(new LegacyStatsRebuildService())->rebuild_all();$old_stats=stats_content($t['fighter_stats_current']);$old_peak=memory_get_peak_usage(true);$old_time=microtime(true)-$start;
 $start=microtime(true);memory_reset_peak_usage();$new=(new StatsRebuildService())->rebuild_all();$new_peak=memory_get_peak_usage(true);$new_time=microtime(true)-$start;
 check($old_stats===stats_content($t['fighter_stats_current']),'batched statistics exactly match previous records, rates, form, streaks and warnings');
 foreach(['countable_bouts','skipped_bouts','malformed_bouts','participants_processed','warnings_count','warnings'] as $key){if($key==='warnings'){ksort($legacy[$key]);ksort($new[$key]);}check($legacy[$key]===$new[$key],'statistics diagnostic parity: '.$key);}
 $old_run=(new LegacyRankingCalculatorService())->calculate_draft(1,'2026-10-09');
 $new_run=(new RankingCalculatorService('v1.5'))->calculate_draft(1,'2026-10-09');
 $oldRanking=ranking_content($t['ranking_snapshots'],$old_run['ranking_run_id']);$newRanking=ranking_content($t['ranking_snapshots'],$new_run['ranking_run_id']);
 check($oldRanking===$newRanking,'batched v1.5 calculation exactly matches previous ranks, scores, breakdowns and eligibility');
 unset($old_stats);
 $invalidPair=$wpdb->get_results("SELECT p.id,p.result_for_fighter FROM {$t['bout_participants']} p WHERE p.bout_id=(SELECT b.id FROM {$t['bouts']} b WHERE b.deleted_soft=0 AND b.status='valid' AND (SELECT COUNT(*) FROM {$t['bout_participants']} p2 WHERE p2.bout_id=b.id AND p2.result_for_fighter IN ('win','loss','draw','no_contest'))=2 LIMIT 1) ORDER BY p.id",ARRAY_A);
 foreach ([1,2] as $invalidCount){$wpdb->update($t['bout_participants'],['result_for_fighter'=>'unknown'],['id'=>$invalidPair[$invalidCount-1]['id']]);(new LegacyStatsRebuildService())->rebuild_all();$expectedStats=stats_content($t['fighter_stats_current']);(new StatsRebuildService())->rebuild_all();check($expectedStats===stats_content($t['fighter_stats_current']),'invalid participant result diagnostic parity: '.$invalidCount);}
 foreach($invalidPair as $participant){$wpdb->update($t['bout_participants'],['result_for_fighter'=>$participant['result_for_fighter']],['id'=>$participant['id']]);}unset($expectedStats);
 $f=new FighterRepository();$s=new FighterSourceRepository();$fixture=[];
 foreach([1,2] as $n){$source='tapology_fighter_94990010'.$n;$url='https://www.tapology.com/fightcenter/fighters/94990010'.$n.'-pipeline';$id=$f->insert(['display_name'=>'Pipeline fixture '.$n,'gender'=>'male','date_of_birth'=>'2000-01-01','weight_class'=>'lightweight','status'=>'provisional','created_at'=>$now]);$s->upsert_for_fighter($id,['source_type'=>'tapology','source_fighter_id'=>$source,'source_url'=>$url,'identity_hash'=>hash('sha256',$url),'is_primary'=>1,'created_at'=>$now]);$fixture[$n]=['id'=>$id,'source'=>$source,'url'=>$url];}
 $a=$fixture[1];$b=$fixture[2];
	$baseTimestamp=time()-4*3600;$baseObserved=gmdate('Y-m-d\TH:i:s\Z',$baseTimestamp);$baseChecked=substr($baseObserved,0,10);
 $fight=['source_bout_id'=>'tapology_bout_949900301','bout_url'=>'https://www.tapology.com/fightcenter/bouts/949900301-pipeline','source_event_id'=>'tapology_event_949900401','event_url'=>'https://www.tapology.com/fightcenter/events/949900401-pipeline','event_name'=>'Pipeline fixture event','fight_date'=>'2026-09-01','opponent_source_id'=>$b['source'],'opponent_url'=>$b['url'],'opponent_name'=>'Pipeline fixture 2','discipline'=>'mma','source_sport'=>'mma','source_division'=>'pro','classification_evidence'=>'profile_dom_classification','is_professional'=>true,'result'=>'win','method_category'=>'decision','opponent_record_raw'=>'0-0-0'];
 $raw=['source_fighter_id'=>$a['source'],'source_url'=>$a['url'],'display_name'=>'Pipeline fixture 1','status'=>'success','scraped_at'=>$baseObserved,'profile_summary'=>['nickname'=>'Initial name','weight_class'=>'Lightweight'],'record_summary'=>['wins'=>2,'losses'=>0,'draws'=>0,'no_contests'=>0,'pro_record_raw'=>'2-0-0'],'career_record_evidence'=>['scope'=>'professional_mma','verified'=>true,'label'=>'Pro MMA Record','record_raw'=>'2-0-0','evidence'=>'explicit_mma_record_label','context'=>null,'record_context_verified'=>false],'period_evidence'=>['start_date'=>'2026-05-09','checked_through'=>$baseChecked,'scope_verified'=>true,'first_page_verified'=>true,'load_complete'=>true,'chronological_descending'=>true,'boundary_crossed'=>false,'history_exhausted'=>true,'parser_version'=>'scoring_period_v1'],'history_scope'=>'professional_mma','history_scope_verified'=>true,'history_exhausted'=>true,'fight_history'=>[array_merge($fight,['source_bout_id'=>'tapology_bout_949900302','bout_url'=>'https://www.tapology.com/fightcenter/bouts/949900302-pipeline','source_event_id'=>'tapology_event_949900402','event_url'=>'https://www.tapology.com/fightcenter/events/949900402-pipeline','fight_date'=>'2026-10-05']),$fight]];
 $raw['parser_version']='profile_dom_v4';
 $raw['career_history_evidence']=['contract_version'=>1,'scope'=>'professional_mma_career_v1','complete'=>true,'row_scope_verified'=>true,'aggregate_matches'=>true,'checked_through'=>$baseChecked,'loading'=>['contract_version'=>1,'canonical_card_dom'=>true,'first_page_verified'=>true,'load_complete'=>true,'navigation_exhausted'=>true,'hidden_cards'=>0,'pagination_present'=>false,'filters_present'=>false]];
 $before=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['bouts']}");$saved=$store->put($raw,'tapology_fighter_profiles_v0_1');
 check($saved['status']==='created' && $store->for_fighter($a['id'])['profile']===$raw,'full successful profile persists for a provisional fighter');
 check((int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['bouts']}")===$before,'storing an unapproved profile does not import its career or publish it');
 $older=$raw;$older['scraped_at']=gmdate('Y-m-d\TH:i:s\Z',$baseTimestamp-86400);$older['profile_summary']['nickname']='Old name';check($store->put($older,'tapology_fighter_profiles_v0_1')['status']==='older_ignored','old package cannot replace a newer successful snapshot');
 $failed=$raw;$failed['status']='failed_parse';$failed['scraped_at']=gmdate('Y-m-d\TH:i:s\Z',$baseTimestamp+3600);$failed['error_reason']='fixture source error';$store->put($failed,'tapology_fighter_profiles_v0_1');
 check($store->for_fighter($a['id'])['profile']['status']==='success' && $store->for_fighter($a['id'])['last_attempt_status']==='failed_parse','failed fetch retains last successful content and records the failed attempt separately');
 $same=$raw;$same['profile_summary']['nickname']='Conflict';check($store->put($same,'tapology_fighter_profiles_v0_1')['status']==='review','same timestamp with contradictory content requires review');
 $bad=$raw;$bad['source_fighter_id']=$b['source'];check($store->put($bad,'tapology_fighter_profiles_v0_1')['status']==='review','source ID/URL conflict cannot alter a saved profile');
 // Seed one canonical bout as the regular event import already would, then approve using stored profile history.
 $f->update($a['id'],['is_public'=>1]);$seed=ProfileStore::career_profile($raw,$a['id']);$seed['rows']=[$fight];(new CareerHistory())->process($seed,0,1,true);$f->update($a['id'],['is_public'=>0]);
 (new StatsRebuildService())->rebuild_all();
 $approval=(new FighterReadinessService())->process_bulk_action('approve_and_prepare',[$a['id']],1);
 check($approval['updated_count']===0 && !empty($approval['operation_id']) && !(int)$f->find($a['id'])['is_public'],'approval queues a frozen operation while keeping the candidate private');
 fixture_confirm_job($approval['operation_id']);
 $interruption=static function(){throw new RuntimeException('Interrupted before preparation checkpoint');};add_action('mmaf_profile_preparation_before_checkpoint',$interruption);
 $beforeRestart=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['bouts']}");Jobs::work(1);$item=Jobs::items($approval['operation_id'])['items'][0];
 check($item['status']==='pending' && (int)$item['attempts']===1 && (int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['bouts']}")===$beforeRestart && !(int)$f->find($a['id'])['is_public'],'interrupted approval rolls back career writes and keeps a retryable unpublished candidate');
 remove_action('mmaf_profile_preparation_before_checkpoint',$interruption);
 // Simulate the backoff expiring instead of sleeping in the regression suite.
 $wpdb->update(Operations::tables()['items'],['retry_at'=>gmdate('Y-m-d H:i:s',time()-1)],['operation_id'=>$approval['operation_id'],'fighter_id'=>$a['id']]);
 $operation=fixture_drive_job($approval['operation_id']);
 check($operation['status']==='completed' && !empty($operation['summary']['ranking_run_id']),'resumed approval finishes its stored preparation, statistics and one inactive draft');
 $post=(int)$f->find($a['id'])['wp_post_id'];check(get_post_status($post)==='publish' && get_post_type($post)==='mmaf_fighter','prepared approval creates a valid published canonical profile');
 // The regular-import queue uses the same checkpoint transaction independently.
 Processor::enqueue($a['id'],1);Processor::request_refresh(1);
 add_action('mmaf_profile_preparation_before_checkpoint',$interruption);(new Processor())->work(1);
 check(Processor::pending()===1 && (int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['bouts']}")===$beforeRestart+1,'interrupted regular preparation preserves its pending queue without duplicate career writes');
 remove_action('mmaf_profile_preparation_before_checkpoint',$interruption);
 $wpdb->update($p['queue'],['retry_at'=>gmdate('Y-m-d H:i:s',time()-1)],['fighter_id'=>$a['id']]);drive_processor();
 check(Processor::pending()===0,'regular preparation and its coalesced resumable calculations finish');
 $coverage=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['fighter_career_coverage']} WHERE fighter_id=%d",$a['id']),ARRAY_A);
 check($coverage['status']==='complete' && (int)$coverage['accepted_bouts_count']===2,'approved fighter gains complete canonical history from the saved JSON');
 $sharedParticipants=$wpdb->get_results("SELECT p.id,p.result_for_fighter FROM {$t['bout_participants']} p JOIN {$t['bout_sources']} s ON s.bout_id=p.bout_id WHERE s.source_bout_id='tapology_bout_949900302'",ARRAY_A);
 foreach($sharedParticipants as $participant){$wpdb->update($t['bout_participants'],['result_for_fighter'=>'no_contest'],['id'=>$participant['id']]);}(new StatsRebuildService())->rebuild_all();
 check($wpdb->get_var($wpdb->prepare("SELECT status FROM {$t['fighter_career_coverage']} WHERE fighter_id=%d",$a['id']))==='partial','shared final-result correction invalidates a stale complete-career claim');
 foreach($sharedParticipants as $participant){$wpdb->update($t['bout_participants'],['result_for_fighter'=>$participant['result_for_fighter']],['id'=>$participant['id']]);}(new StatsRebuildService())->rebuild_all();
 $coverage=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['fighter_career_coverage']} WHERE fighter_id=%d",$a['id']),ARRAY_A);
 check($coverage['status']==='complete','verified completeness recovers when canonical W/L/D/NC again match the source');
 $staleCareer=ProfileStore::career_profile($raw,$a['id']);$staleCareer['scraped_at']=gmdate('Y-m-d\TH:i:s\Z',$baseTimestamp-86400);$staleCareer['rows']=[];$staleResult=(new CareerHistory())->process($staleCareer,0,1,true);check(!empty($staleResult['retained_newer']) && $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['fighter_career_coverage']} WHERE fighter_id=%d",$a['id']),ARRAY_A)===$coverage,'an older career package cannot downgrade newer verified coverage');
 $prepared=Processor::status()['calculation'];check(!empty($prepared['draft']['ranking_run_id']) && !$prepared['pending'],'one completed ranking draft is recorded');
 $run_count=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['ranking_runs']}");$bout_count=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['bouts']}");
 Processor::enqueue($a['id'],1);drive_processor();
 check((int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['ranking_runs']}")===$run_count && (int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['bouts']}")===$bout_count,'repeat preparation creates neither another draft nor duplicate bouts');
 $latest=$raw;$latest['scraped_at']=gmdate('Y-m-d\TH:i:s\Z',$baseTimestamp+2*3600);$latest['period_evidence']['checked_through']=substr($latest['scraped_at'],0,10);$latest['profile_summary']['nickname']='Latest nickname';$store->put($latest,'tapology_fighter_profiles_v0_1');Processor::enqueue($a['id'],1);Processor::request_refresh(1);drive_processor();
 check($f->find($a['id'])['nickname']==='Latest nickname','newer source-owned evolving facts refresh automatically');
 (new FieldProvenanceService())->upsert('fighter',$a['id'],'nickname','Latest nickname',1);
 $latest['scraped_at']=gmdate('Y-m-d\TH:i:s\Z',$baseTimestamp+3*3600);$latest['period_evidence']['checked_through']=substr($latest['scraped_at'],0,10);$latest['profile_summary']['nickname']='Unwanted replacement';$store->put($latest,'tapology_fighter_profiles_v0_1');Processor::enqueue($a['id'],1);Processor::request_refresh(1);drive_processor();
 check($f->find($a['id'])['nickname']==='Latest nickname','manual verification remains protected from new source values');
 Processor::request_refresh(1);(new Processor())->work();$interruptedState=Processor::status()['calculation'];$failedChild=(int)$interruptedState['stats_job'];
 Jobs::save($failedChild,['status'=>'failed','error_message'=>'Synthetic statistics failure']);$failure=(new Processor())->work();
 check(($failure['blocked']??'')==='calculation_failed','failed frozen calculation remains explicit and never publishes an incomplete generation');
 $retry=Processor::retry_failed(1);
 check($retry['restarted_calculation'] && Jobs::get($failedChild)['status']==='cancelled' && !isset(Processor::status()['calculation']['frozen_generation']),'explicit retry retires the failed child and releases its frozen generation');
 drive_processor();$retryDrafts=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['ranking_runs']}");
 check(empty(Processor::status()['calculation']['pending']) && !empty(Processor::status()['calculation']['draft']['ranking_run_id']),'retried preparation completes a fresh statistics generation and inactive draft');
 $noRetry=Processor::retry_failed(1);drive_processor();
 check($noRetry['retried']===0 && !$noRetry['restarted_calculation'] && (int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['ranking_runs']}")===$retryDrafts,'retry without failures is a no-op rather than another calculation');
 // Manual mode (the production default): nothing calculates until an administrator asks.
 remove_filter('mmaf_auto_calculation','__return_true');$ops=Operations::tables()['jobs'];
 $countCalculations=static function()use($wpdb,$ops){return (int)$wpdb->get_var("SELECT COUNT(*) FROM $ops WHERE kind IN ('stats','ranking')");};
 $manualRuns=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['ranking_runs']}");$manualOps=$countCalculations();
 check(!Processor::auto_calculation(),'statistics and ranking drafts default to manual approval');
 Processor::request_refresh(1);$idle=(new Processor())->work();$idleAgain=(new Processor())->work();
 check(empty($idle['worked']) && empty($idleAgain['worked']) && !empty(Processor::status()['calculation']['pending']) && $countCalculations()===$manualOps && (int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['ranking_runs']}")===$manualRuns,'a queued refresh waits without creating statistics or a ranking draft');
 check(($idle['time_rules']??null)===null && ($idleAgain['time_rules']??null)===null,'the age/inactivity sweep never starts on its own');
 check(Processor::approve_queued(1),'an administrator can approve the queued calculation');
 for($n=0;$n<2000 && !empty(Processor::status()['calculation']['pending']);++$n){$step=(new Processor())->work();if(!empty($step['blocked'])){throw new RuntimeException('Approved calculation blocked: '.wp_json_encode($step));}}
 $afterApproval=Processor::status()['calculation'];
 check(empty($afterApproval['pending']) && empty($afterApproval['approved']) && (int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['ranking_runs']}")===$manualRuns+1,'one approval produces exactly one draft and is then consumed');
 Processor::request_refresh(1);(new Processor())->work();
 check((int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['ranking_runs']}")===$manualRuns+1,'a later change waits for a new approval');
 check(Processor::approve_queued(1),'the waiting change is approved separately');
 for($n=0;$n<2000 && !empty(Processor::status()['calculation']['pending']);++$n){(new Processor())->work();}
 check(!Processor::approve_queued(1),'approval without a queued refresh is a no-op');
 Processor::request_time_rules(1);$sweep=(new Processor())->work();
 check(isset($sweep['time_rules']['checked']),'a requested age/inactivity pass runs in the background worker');
 for($n=0;$n<500 && !empty(Processor::status()['calculation']['time_rules_requested']);++$n){(new Processor())->work();}
 $swept=Processor::status()['calculation'];
 check(empty($swept['time_rules_requested']) && !empty($swept['time_rules_finished_at']),'a requested pass finishes once and is not repeated automatically');
 if(!empty($swept['pending'])){Processor::approve_queued(1);for($n=0;$n<2000 && !empty(Processor::status()['calculation']['pending']);++$n){(new Processor())->work();}}
 add_filter('mmaf_auto_calculation','__return_true');
 $hidden=(new FighterReadinessService())->process_bulk_action('mark_not_public',[$a['id']],1);clean_post_cache($post);check($hidden['updated_count']===1 && get_post_status($post)==='draft','bulk hiding synchronizes the public profile immediately');
 check((new RankingRunRepository())->get_active_ranking_run_id()===$active && hash('sha256',wp_json_encode($wpdb->get_results("SELECT * FROM {$t['ranking_current']} ORDER BY id",ARRAY_A)))===$rank_hash,'all imports, approvals and draft calculations leave active rankings unchanged');
 $seedFile=tempnam(sys_get_temp_dir(),'mmaf-source-seed-');
 try {
  $seedProfiles=[];for($n=1;$n<=101;$n++){$seedProfiles[]=['source_fighter_id'=>'tapology_fighter_948880'.sprintf('%03d',$n),'source_url'=>'https://www.tapology.com/fightcenter/fighters/948880'.sprintf('%03d',$n).'-seed','status'=>'success','scraped_at'=>'2026-10-08T10:00:00Z','fight_history'=>[]];}
  file_put_contents($seedFile,wp_json_encode(['schema_version'=>'tapology_fighter_profiles_v0_1','source'=>'tapology','profiles_total'=>101,'profiles'=>$seedProfiles]));
  $backfill=new \MMAF\DataEngine\Services\DataPipeline\Backfill();
  $stopSeed=static function($state){if($state['processed']>100){throw new RuntimeException('Interrupted second seed batch');}};
  add_action('mmaf_profile_seed_before_checkpoint',$stopSeed);
  try{$backfill->run($seedFile);throw new RuntimeException('Seed did not interrupt');}catch(RuntimeException $e){check($e->getMessage()==='Interrupted second seed batch','seed interruption occurs after an atomic first batch: '.$e->getMessage());}
  remove_action('mmaf_profile_seed_before_checkpoint',$stopSeed);
  $seedResult=$backfill->run($seedFile);check($seedResult['processed']===101 && $seedResult['counts']['created']===101 && $seedResult['completed'],'seed resumes from its committed checkpoint without duplicating profiles');
  check($backfill->run($seedFile)===$seedResult,'repeated source backfill is idempotent');
  $invalidIdentity=$seedProfiles[0];$invalidIdentity['source_fighter_id']='tapology_fighter_1111111';file_put_contents($seedFile,wp_json_encode(['schema_version'=>'tapology_fighter_profiles_v0_1','source'=>'tapology','profiles'=>[$invalidIdentity]]));$reviewCount=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['review_items']}");$reviewSeed=$backfill->run($seedFile);check($reviewSeed['counts']['review']===1 && (int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['review_items']}")>$reviewCount,'source identity conflicts are retained in the administrator review queue');
  file_put_contents($seedFile,'{"schema_version":"tapology_fighter_profiles_v0_1","source":"tapology","profiles":[{}]} trailing');
  $profileCount=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$p['profiles']}");
  try{$backfill->run($seedFile);throw new RuntimeException('Invalid source accepted');}catch(Throwable $e){check($e->getMessage()!=='Invalid source accepted' && (int)$wpdb->get_var("SELECT COUNT(*) FROM {$p['profiles']}")===$profileCount,'invalid export is fully rejected before source writes');}
 }finally{unlink($seedFile);}
 // A candidate that is not approved yet gets its career from the stored profile; publication waits for approval.
 $candidate=fixture_fighter(949660001,'Auto prep candidate',['status'=>'provisional','is_public'=>0,'is_rankable'=>0,'rankability_status'=>'pending_review']);
 $foe=fixture_fighter(949660002,'Auto prep opponent');
 $store->put(fixture_profile($candidate,[fixture_fight(949660010,$foe,'win')],['wins'=>1,'losses'=>0,'draws'=>0,'no_contests'=>0]),'tapology_fighter_profiles_v0_1');
 check(Processor::preparation_scope((new FighterRepository())->find($candidate['fighter_id'])) && !Processor::preparation_scope(['tracking_mode'=>'opponent_only','is_public'=>0,'is_rankable'=>0]),'normally tracked candidates are in preparation scope, excluded fighters are not');
 check(in_array($candidate['fighter_id'],array_map('intval',array_column(Processor::waiting_candidates(),'id')),true),'a private candidate with a stored profile and no loaded career is listed as waiting');
 $queued=Processor::enqueue_waiting_candidates(true,1);check($queued['queued']>=1,'waiting candidates are queued for preparation');
 drive_processor();
 $prepStatus=$wpdb->get_var($wpdb->prepare("SELECT status FROM {$p['queue']} WHERE fighter_id=%d",$candidate['fighter_id']));
 $candidateBouts=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t['bout_participants']} WHERE fighter_id=%d",$candidate['fighter_id']));
 $candidateAfter=(new FighterRepository())->find($candidate['fighter_id']);
 check(in_array($prepStatus,['completed','review'],true) && $candidateBouts===1 && !(int)$candidateAfter['is_public'] && !(int)$candidateAfter['is_rankable'],'preparation loads the career of an unapproved candidate and leaves publication and ranking to approval');
 check(!in_array($candidate['fighter_id'],array_map('intval',array_column(Processor::waiting_candidates(),'id')),true),'a prepared candidate, also one in review, is no longer listed as waiting');
 // Coverage gaps: an event known only from a career is a gap; a UFC card never is; a scraped card is known.
 $gaps=new \MMAF\DataEngine\Services\Operations\CoverageGaps();$gapDate=gmdate('Y-m-d',time()-7*86400);
 $makeEvent=static function(string $name,string $status,?string $promotion,int $source) use($gapDate){$id=(new \MMAF\DataEngine\Repositories\EventRepository())->insert(['event_name'=>$name,'normalized_event_name'=>strtolower($name),'event_date'=>$gapDate,'status'=>$status,'promotion_name'=>$promotion]);(new \MMAF\DataEngine\Repositories\EventSourceRepository())->upsert_for_event($id,['source_type'=>'tapology','source_event_id'=>'tapology_event_'.$source,'source_url'=>'https://www.tapology.com/fightcenter/events/'.$source.'-gap','identity_hash'=>hash('sha256','tapology|tapology_event_'.$source),'is_verified'=>1,'is_primary'=>1]);return $id;};
 $makeEvent('Gap Fixture Fights 1','valid',null,949660101);$makeEvent('UFC Fight Night: Gap Fixture','valid',null,949660102);$makeEvent('Gap Fixture Scraped 2','completed','Gap Promotion',949660103);
 $careerOnly=array_column($gaps->career_only(gmdate('Y-m-d',time()-30*86400)),'source_event_id');
 check(in_array('tapology_event_949660101',$careerOnly,true) && !in_array('tapology_event_949660102',$careerOnly,true) && !in_array('tapology_event_949660103',$careerOnly,true),'coverage gaps list career-only events, never UFC cards or scraped cards');
 check(in_array('tapology_event_949660103',$gaps->known(gmdate('Y-m-d',time()-30*86400)),true),'scraped cards are exported as known for the listing backfill');
 // Owed profiles: only rule-passing fighters whose stored profile cannot cover what the site knows.
 $stale=new \MMAF\DataEngine\Services\DataPipeline\StaleCandidates();
 $owedFor=static fn()=>array_column($stale->items(),null,'fighter_id');
 $owedAll=static fn()=>array_column($stale->items(0,null),null,'fighter_id');
 $wpdb->update($p['profiles'],['source_fetched_at'=>'2026-05-01 00:00:00'],['source_type'=>'tapology','source_fighter_id'=>$candidate['source_fighter_id']]);
 $owed=$owedFor();$owedItem=$owed[$candidate['fighter_id']]??null;
 // The candidate is 1-0 (net 1): below the default threshold whatever the reason, so the stored-profile rules are checked with the threshold off.
 $owedCandidate=$owedAll()[$candidate['fighter_id']]??null;
 check($owedCandidate && in_array($owedCandidate['stale_reason'],['new_fight_after_profile','career_evidence_missing'],true) && in_array($owedCandidate['ranking_tier'],[1,3],true) && $owedCandidate['priority']>=1000 && $owedCandidate['net_wins']<3,'a candidate whose profile predates a known fight is owed a profile');
 check(!$owedItem,'below the net-wins threshold a fighter with a stored profile is not owed one by default either');
 $foeItem=$owedAll()[$foe['fighter_id']]??null;
 check($foeItem && $foeItem['stale_reason']==='profile_missing' && $foeItem['source_url']===$foe['source_url'] && $foeItem['age_known'],'a rule-passing fighter the site holds no profile for is owed one, from the source link');
 // Without a stored profile: net wins from the record labelled on the latest bout, default at least 3.
 check(!isset($owed[$foe['fighter_id']]) && $foeItem['net_wins']===-1 && $foeItem['record_source']==='site_results','below the net-wins threshold a fighter without a profile is not owed one by default');
 $foeRow=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$t['bout_participants']} WHERE fighter_id=%d LIMIT 1",$foe['fighter_id']));
 $labelBout=static function(int $row,int $wins,int $losses,bool $proven=true) use($wpdb,$t){
  $proof=$proven?wp_json_encode(['contract_version'=>1,'fighter'=>['status'=>'known','evidence'=>'labelled_record_at_fight','record'=>['wins'=>$wins,'losses'=>$losses,'draws'=>0,'nc'=>0]]]):null;
  $wpdb->update($t['bout_participants'],['prefight_wins'=>$wins,'prefight_losses'=>$losses,'prefight_draws'=>0,'prefight_nc'=>0,'prefight_record_raw'=>"$wins-$losses-0",'record_evidence_json'=>$proof],['id'=>$row]);
 };
 $labelBout($foeRow,5,1);$foeLabelled=$owedFor()[$foe['fighter_id']]??null;
 check($foeLabelled && $foeLabelled['net_wins']===3 && $foeLabelled['record']==='5-2-0-0' && $foeLabelled['record_source']==='bout_recorded_record','the record labelled on the latest bout plus its result gives the net wins (5-1 before a loss is 5-2, net 3)');
 check(!isset(array_column($stale->items(0,4),null,'fighter_id')[$foe['fighter_id']]),'a higher threshold leaves the fighter out');
 $labelBout($foeRow,5,1,false);check(!isset($owedFor()[$foe['fighter_id']]),'an unproven bout record is not used for the threshold');
 $labelBout($foeRow,5,2);check(!isset($owedAll()[$foe['fighter_id']]),'over the loss limit by the bout-recorded record (5-3) no profile is owed, whatever the threshold');
 $labelBout($foeRow,28,2);check(!isset($owedAll()[$foe['fighter_id']]),'over 30 fights by the bout-recorded record no profile is owed');
 // Order: inside the same tier, age and score, more net wins first.
 $netFixture=static function(int $source,string $name,int $wins,int $losses) use($wpdb,$t,$labelBout):array{
  $fighter=fixture_fighter($source,$name);$opponent=fixture_fighter($source+1,$name.' opponent');$now=gmdate('Y-m-d H:i:s');
  $wpdb->insert($t['events'],['event_name'=>$name.' event','event_date'=>'2026-10-05','status'=>'valid','created_at'=>$now]);$event=(int)$wpdb->insert_id;
  $wpdb->insert($t['bouts'],['event_id'=>$event,'status'=>'valid','created_at'=>$now]);$bout=(int)$wpdb->insert_id;
  $wpdb->insert($t['bout_participants'],['bout_id'=>$bout,'fighter_id'=>$fighter['fighter_id'],'opponent_fighter_id'=>$opponent['fighter_id'],'participant_role'=>'fighter_a','result_for_fighter'=>'win','created_at'=>$now]);$row=(int)$wpdb->insert_id;
  $wpdb->insert($t['bout_participants'],['bout_id'=>$bout,'fighter_id'=>$opponent['fighter_id'],'opponent_fighter_id'=>$fighter['fighter_id'],'participant_role'=>'fighter_b','result_for_fighter'=>'loss','created_at'=>$now]);
  if($wpdb->last_error){throw new RuntimeException('Cannot store the net-wins fixture: '.$wpdb->last_error);}
  $labelBout($row,$wins,$losses);
  return [$fighter,$opponent];
 };
 [$netLow,$netLowFoe]=$netFixture(949660201,'Owed net three',2,0);
 [$netHigh]=$netFixture(949660211,'Owed net six',5,0);
 $netOrder=array_column($stale->items(),'fighter_id');$netItems=array_column($stale->items(),null,'fighter_id');
 check(($netItems[$netHigh['fighter_id']]['net_wins']??null)===6 && ($netItems[$netLow['fighter_id']]['net_wins']??null)===3 && $netItems[$netHigh['fighter_id']]['ranking_tier']===$netItems[$netLow['fighter_id']]['ranking_tier'],'two fighters without a profile are owed with their bout-recorded net wins');
 check(array_search($netHigh['fighter_id'],$netOrder,true)<array_search($netLow['fighter_id'],$netOrder,true),'more net wins come first');
 check(!isset($netItems[$netLowFoe['fighter_id']]) && isset($owedAll()[$netLowFoe['fighter_id']]),'an 0-1 fighter passes the rules but stays below the threshold');
 $wpdb->update($t['bout_participants'],['prefight_wins'=>null,'prefight_losses'=>null,'prefight_draws'=>null,'prefight_nc'=>null,'prefight_record_raw'=>null,'record_evidence_json'=>null],['id'=>$foeRow]);
 $owedExport=$stale->export();check(array_sum($owedExport['tiers'])===count($owedExport['items']) && count($owedExport['tiers'])===4 && $owedExport['purpose']==='owed_ranking_profiles' && $owedExport['min_net_wins']===3,'the export counts every owed profile by tier and states its net-wins threshold');
 $wpdb->update($p['profiles'],['source_fetched_at'=>gmdate('Y-m-d H:i:s')],['source_type'=>'tapology','source_fighter_id'=>$candidate['source_fighter_id']]);
 $fresh=$owedFor()[$candidate['fighter_id']]??null;
 check(!$fresh || $fresh['stale_reason']==='career_evidence_missing','a profile fetched after the last known fight is owed only for missing career evidence');
 // A fully loaded history whose Tapology record disagrees with its fight list gives the same answer again: not owed.
 // A capture left unproven by hidden cards (before they were settled) is owed again.
 $payloadBefore=$wpdb->get_var($wpdb->prepare("SELECT payload_json FROM {$p['profiles']} WHERE source_type='tapology' AND source_fighter_id=%s",$candidate['source_fighter_id']));
 $setEvidence=static fn(int $hidden,int $revision=2)=>$wpdb->update($p['profiles'],['payload_json'=>wp_json_encode(['parser_version'=>'profile_dom_v4','parser_revision'=>$revision,'career_history_evidence'=>['complete'=>false,'aggregate_matches'=>false,'loading'=>['load_complete'=>$hidden===0,'navigation_exhausted'=>$hidden===0,'hidden_cards'=>$hidden]]]+json_decode($payloadBefore,true))],['source_type'=>'tapology','source_fighter_id'=>$candidate['source_fighter_id']]);
 $setEvidence(0);check(!isset($owedAll()[$candidate['fighter_id']]),'a fully loaded profile whose source record disagrees is left to review, not scraped again');
 $setEvidence(0,1);$older=$owedAll()[$candidate['fighter_id']]??null;check($older && $older['stale_reason']==='career_evidence_missing','a disagreeing career read by an older parser revision is retried');
 $setEvidence(2);$retry=$owedAll()[$candidate['fighter_id']]??null;check($retry && $retry['stale_reason']==='career_evidence_missing','a profile left unproven by hidden cards is owed a fresh capture');
 $wpdb->update($p['profiles'],['payload_json'=>$payloadBefore],['source_type'=>'tapology','source_fighter_id'=>$candidate['source_fighter_id']]);
 $wpdb->update($p['profiles'],['source_fetched_at'=>'2026-05-01 00:00:00'],['source_type'=>'tapology','source_fighter_id'=>$candidate['source_fighter_id']]);
 // A ranked fighter is first when owed.
 $wpdb->insert($t['ranking_current'],['ranking_run_id'=>949660,'board_key'=>'owed_fixture','fighter_id'=>$candidate['fighter_id'],'rank_position'=>1,'total_score'=>1,'created_at'=>gmdate('Y-m-d H:i:s')]);
 $rankedItems=$stale->items();$rankedItem=$owedFor()[$candidate['fighter_id']]??null;
 check($rankedItem && $rankedItem['ranking_tier']===0 && $rankedItem['net_wins']<3 && $rankedItems[0]['ranking_tier']===0,'an owed ranked fighter is first in the list and stays owed below the net-wins threshold');
 $wpdb->delete($t['ranking_current'],['board_key'=>'owed_fixture']);
 // Rules decide before any scrape: no date of birth (manual data) or too many losses means no profile is owed.
 $wpdb->update($t['fighters'],['date_of_birth'=>null,'birth_year'=>null],['id'=>$candidate['fighter_id']]);
 $noAge=$owedAll()[$candidate['fighter_id']]??null;
 check($noAge && !$noAge['age_known'],'a fighter without a date of birth is owed a profile, the source of a date of birth');
 $order=array_column($stale->items(0,null),'fighter_id');
 check(array_search($foe['fighter_id'],$order,true)<array_search($candidate['fighter_id'],$order,true) || (int)($owedAll()[$foe['fighter_id']]['ranking_tier']??9)!==(int)$noAge['ranking_tier'],'inside a tier, fighters with a known age come first');
 $wpdb->update($t['fighters'],['date_of_birth'=>'1980-01-01'],['id'=>$candidate['fighter_id']]);
 check(!isset($owedAll()[$candidate['fighter_id']]),'a fighter over the age limit is not scraped');
 $wpdb->update($t['fighters'],['date_of_birth'=>'2000-01-01'],['id'=>$candidate['fighter_id']]);
 $scoringTables=\MMAF\DataEngine\Services\Scoring\Schema::tables();$lossBout=$wpdb->get_var($wpdb->prepare("SELECT bout_id FROM {$t['bout_participants']} WHERE fighter_id=%d LIMIT 1",$candidate['fighter_id']));
 foreach([1,2] as $n){$wpdb->insert($t['bout_participants'],['bout_id'=>$lossBout,'fighter_id'=>$candidate['fighter_id'],'participant_role'=>'loss_fixture_'.$n,'result_for_fighter'=>'loss','created_at'=>gmdate('Y-m-d H:i:s')]);}
 check(!isset($owedAll()[$candidate['fighter_id']]) || ($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$scoringTables['career']} WHERE fighter_id=%d AND record_json IS NOT NULL",$candidate['fighter_id']))>0),'a fighter over the loss limit is not scraped');
 $wpdb->query($wpdb->prepare("DELETE FROM {$t['bout_participants']} WHERE fighter_id=%d AND participant_role LIKE 'loss_fixture_%%'",$candidate['fighter_id']));
 (new FighterRepository())->update($candidate['fighter_id'],['tracking_mode'=>'paused']);
 check(!in_array($candidate['fighter_id'],array_column($stale->items(0,null),'fighter_id'),true),'a fighter the rules paused is not refreshed');
 // A paused fighter with new evidence is prepared so the return can be judged; one with nothing new is not.
 $pausedTarget=ProfileStore::career_profile($store->for_fighter($candidate['fighter_id'])['profile'],$candidate['fighter_id']);
 $wpdb->update($t['fighters'],['tracking_last_checked_at'=>'2999-01-01 00:00:00','tracking_last_checked_bout_id'=>2000000000],['id'=>$candidate['fighter_id']]);
 try{(new CareerHistory())->verify_target($pausedTarget);throw new RuntimeException('Paused target accepted');}catch(\MMAF\DataEngine\Services\RegularImport\ImportException $e){check($e->reason==='identity','a paused fighter with nothing new stays outside the career scope');}
 $wpdb->update($t['fighters'],['tracking_last_checked_at'=>'2000-01-01 00:00:00','tracking_last_checked_bout_id'=>0],['id'=>$candidate['fighter_id']]);
 check((int)(new CareerHistory())->verify_target($pausedTarget)['id']===$candidate['fighter_id'],'a paused fighter due for a recheck is accepted as a career target');
 $recheck=(new Processor())->prepare($candidate['fighter_id'],1,0);
 check(!empty($recheck['excluded']) || isset($recheck['coverage']),'preparing a paused fighter due for a recheck does not stop on its scope');
 echo 'METRICS '.wp_json_encode(['stats_parity'=>true,'ranking_parity'=>true,'counts'=>['fighters'=>$new['fighters_total'],'bouts'=>$new['countable_bouts']],'legacy_stats'=>['seconds'=>$old_time,'peak_bytes'=>$old_peak],'batched_stats'=>['seconds'=>$new_time,'peak_bytes'=>$new_peak],'network_requests'=>0,'active_rankings_unchanged'=>true])."\n";
} finally {Transaction::rollback();WriteGuard::$worker=false;wp_cache_flush();}
check(!$store->for_fighter($fixture[1]['id']),'fixture snapshots and jobs roll back with canonical data');
