<?php
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/synthetic-fixtures.php';
set_exception_handler(function($e){fwrite(STDERR,$e->getMessage().' at '.$e->getLine().PHP_EOL);exit(1);});
use MMAF\DataEngine\Migrations\Schema;
use MMAF\DataEngine\Services\PublicReadService;
use MMAF\DataEngine\Services\RegularImport\Transaction;
use MMAF\DataEngine\Services\UfcSigningService;
use MMAF\DataEngine\Services\UfcMatcher;
function ufc_expect($ok,$label){if(!$ok){throw new RuntimeException($label);}echo "PASS: $label\n";}
global $wpdb;$t=Schema::table_names();
Transaction::begin();
try{
    $now=gmdate('Y-m-d H:i:s');$post=wp_insert_post(['post_type'=>'mmaf_fighter','post_status'=>'publish','post_title'=>'Synthetic UFC Review Fighter']);
    ufc_expect($post>0,'isolated fighter post fixture exists');
    $wpdb->insert($t['fighters'],['wp_post_id'=>$post,'display_name'=>'Synthetic UFC Review Fighter','normalized_name'=>'synthetic ufc review fighter','date_of_birth'=>'1995-01-02','gender'=>'male','weight_class'=>'lightweight','status'=>'verified','rankability_status'=>'rankable','is_public'=>1,'is_rankable'=>1,'created_at'=>$now]);$fighter_id=(int)$wpdb->insert_id;
    $wpdb->insert($t['ranking_runs'],['formula_version'=>'v1.6','formula_config_snapshot'=>'{}','reference_date'=>gmdate('Y-m-d'),'calculated_at'=>$now,'status'=>'active','is_active'=>1,'created_at'=>$now]);$run=(int)$wpdb->insert_id;
    $rank=['ranking_run_id'=>$run,'board_key'=>'overall','fighter_id'=>$fighter_id,'rank_position'=>1,'total_score'=>80,'raw_score'=>80,'normalized_score'=>80,'confidence_score'=>80,'sample_size'=>5,'created_at'=>$now];
    if(false===$wpdb->insert($t['ranking_snapshots'],$rank)){throw new RuntimeException('Fixture snapshot failed: '.$wpdb->last_error);}
    // Activation copies the run into ranking_current, which the profile reads; the fixture does the same.
    if(false===$wpdb->insert($t['ranking_current'],$rank)){throw new RuntimeException('Fixture current ranking failed: '.$wpdb->last_error);}(new MMAF\DataEngine\Repositories\RankingRunRepository())->set_active_ranking_run_id($run);
    $fighter=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['fighters']} WHERE id=%d",$fighter_id),ARRAY_A);
$service=new UfcSigningService();$public=new PublicReadService();
ufc_expect(UfcSigningService::normalize_name(' Željko--Petrović ')==='zeljko petrovic','name normalization handles diacritics and punctuation');
$index=UfcMatcher::build_index([['id'=>1,'display_name'=>'Same Name','date_of_birth'=>'2000-01-01'],['id'=>2,'display_name'=>'Other Name','date_of_birth'=>'1999-01-01']],[['fighter_id'=>2,'alias'=>'Same Name']]);
$ambiguous=UfcMatcher::match(['source_key'=>'integration/ambiguous','display_name'=>'Same Name','date_of_birth'=>'2000-01-01'],$index);
ufc_expect(count($ambiguous)===2 && $ambiguous[0]['reason']==='name_and_date_of_birth' && count($ambiguous[1]['conflicts'])===2,'same-name and DOB conflicts stay visible for review');
    $row=['source_key'=>'integration/ufc/'.wp_generate_uuid4(),'display_name'=>$fighter['display_name'],'source_url'=>'https://www.roster.watch/fighters/integration-test','date_of_birth'=>$fighter['date_of_birth'],'gender'=>$fighter['gender'],'weight_class'=>$fighter['weight_class'],'roster_status'=>'current','events'=>[['date'=>'2026-10-20','action'=>'added','text'=>'added']]];
    $former=['source_key'=>'integration/former/'.wp_generate_uuid4(),'display_name'=>'Unmatched Former Integration Fighter','source_url'=>'https://www.roster.watch/fighters/former-integration-test','date_of_birth'=>null,'gender'=>null,'weight_class'=>null,'roster_status'=>'former','events'=>[]];
    $doc=['schema_version'=>'mmaf_ufc_roster_v1','source'=>'roster.watch','run_id'=>'integration-'.wp_generate_uuid4(),'scraped_at'=>'2026-10-20T10:00:00Z','source_urls'=>['current'=>'https://www.roster.watch/','former'=>'https://www.roster.watch/former.html','log'=>'https://www.roster.watch/log.html'],'counts'=>['current'=>1,'former'=>1,'log_events'=>1,'fighters'=>2],'fighters'=>[$row,$former]];
    $doc['content_sha256']=hash('sha256',wp_json_encode($doc,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
    $first=$service->import_document($doc,1,9001);$second=$service->import_document($doc,1,9002);
    ufc_expect($first['candidates_created']===1 && $second['candidates_created']===0,'repeated roster import is idempotent');
    $candidate=$wpdb->get_row($wpdb->prepare("SELECT c.* FROM {$t['ufc_signing_candidates']} c JOIN {$t['ufc_roster_observations']} o ON o.id=c.observation_id WHERE o.source_key=%s AND c.fighter_id=%d",$row['source_key'],$fighter['id']),ARRAY_A);
    ufc_expect($candidate && $candidate['match_reason']==='name_and_date_of_birth','exact name and DOB create a strong candidate');
    $service->resolve_candidate((int)$candidate['id'],'confirm',1,'Integration test reviewed roster evidence',(string)$candidate['evidence_hash'],(string)$candidate['fighter_hash']);
    do_action('mmaf_public_data_changed','ufc_signing_test'); // Outer test transaction delays the normal after-commit callback.
    $stored=$wpdb->get_row($wpdb->prepare("SELECT in_ufc,tracking_mode,is_public,is_rankable FROM {$t['fighters']} WHERE id=%d",$fighter['id']),ARRAY_A);
    ufc_expect((int)$stored['in_ufc']===1 && $stored['tracking_mode']==='opponent_only' && (int)$stored['is_public']===1 && !(int)$stored['is_rankable'] && $service->signing((int)$fighter['id']),'confirmation records a signing, preserves the public profile and excludes it from ranking');
    $rankings=$public->rankings(['board'=>'overall','q'=>$fighter['display_name'],'per_page'=>100]);
    // The public ranking changes only through activation (2026-12-16): the signer keeps his activated place until then.
    ufc_expect(count($rankings['items'])===1 && (int)$rankings['items'][0]['rank']===1 && !empty($rankings['items'][0]['in_ufc']),'a confirmed signer keeps his activated place until the next activation');
    ufc_expect(!(new MMAF\DataEngine\Services\Notifications\Repository())->followable_ids([(int)$fighter['id']]),'a confirmed signer cannot be newly followed while he keeps his place');
    $all=$public->rankings(['board'=>'overall','per_page'=>100]);$expected_top=min(15,(int)$all['total']);
    $top=$public->rankings(['board'=>'overall','top15'=>1,'per_page'=>100]);$top_ranks=array_column($top['items'],'rank');
    ufc_expect($top['total']===$expected_top && $top_ranks===($expected_top?range(1,$expected_top):[]),'Top 15 stays filled and contiguous after a UFC confirmation');
    $top_page_two=$public->rankings(['board'=>'overall','top15'=>1,'page'=>2,'per_page'=>10]);
    $expected_page_two=$expected_top>10?range(11,$expected_top):[];
    ufc_expect($top_page_two['total']===$expected_top && array_column($top_page_two['items'],'rank')===$expected_page_two,'Top 15 pagination stays contiguous after a UFC confirmation');
    $profile=$public->fighter((int)$fighter['id']);
    ufc_expect(!is_wp_error($profile) && !empty($profile['ufc_signing']['confirmed']) && !empty($profile['fighter']['leaves_ranking']) && $profile['rankings'],'the signer\'s profile shows the signing and his activated rank until the next activation');
    $cards=$public->fighter_cards([(int)$fighter['wp_post_id']]);
    ufc_expect(isset($cards[(int)$fighter['wp_post_id']]) && $cards[(int)$fighter['wp_post_id']]['rankings'] && !empty($cards[(int)$fighter['wp_post_id']]['fighter']['in_ufc']),'fighter cards keep the activated rank and carry the UFC flag');
    $run_row=(new MMAF\DataEngine\Repositories\RankingRunRepository())->find($run);
    $validator=new ReflectionMethod(MMAF\DataEngine\Services\RankingActivationService::class,'validate_snapshots');$validator->setAccessible(true);$blocked=false;
    try{$validator->invoke(new MMAF\DataEngine\Services\RankingActivationService(),$run,(string)$run_row['formula_version']);}catch(RuntimeException $error){$blocked=str_contains($error->getMessage(),'confirmed UFC signing');}
    ufc_expect($blocked,'a stale draft containing the confirmed signer cannot be activated');
    $service->correct((int)$fighter['id'],1,'Integration-test correction');
    $events=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t['ufc_signing_events']} WHERE fighter_id=%d",$fighter['id']));
    $candidate_status=$wpdb->get_var($wpdb->prepare("SELECT status FROM {$t['ufc_signing_candidates']} WHERE id=%d",$candidate['id']));
    $corrected=$wpdb->get_row($wpdb->prepare("SELECT in_ufc,tracking_mode,tracking_reason,is_public,is_rankable FROM {$t['fighters']} WHERE id=%d",$fighter['id']),ARRAY_A);
    ufc_expect(!$service->signing((int)$fighter['id']) && $events>=2 && $candidate_status==='rejected' && !(int)$corrected['in_ufc'] && $corrected['tracking_mode']==='opponent_only' && $corrected['tracking_reason']==='ufc_confirmation_corrected_pending_review' && (int)$corrected['is_public']===1 && !(int)$corrected['is_rankable'],'correction preserves history, publication and exclusion until an administrator separately restores tracking');
    $other=['source_key'=>'integration/decision/'.wp_generate_uuid4(),'display_name'=>$fighter['display_name'],'source_url'=>'https://www.roster.watch/fighters/decision-test','date_of_birth'=>$fighter['date_of_birth'],'gender'=>$fighter['gender'],'weight_class'=>$fighter['weight_class'],'roster_status'=>'current','events'=>[['date'=>gmdate('Y-m-d'),'action'=>'added','text'=>'Fighter added','source_url'=>'https://www.roster.watch/log.html']]];
    $fallback=['source_key'=>'integration/fallback/'.wp_generate_uuid4(),'display_name'=>'Unmatched Former Decision Test','source_url'=>'https://www.roster.watch/former.html','date_of_birth'=>null,'gender'=>null,'weight_class'=>null,'roster_status'=>'former','events'=>[]];
    $make_doc=static function(array $source,array $former): array {$doc=['schema_version'=>'mmaf_ufc_roster_v2','source'=>'roster.watch','run_id'=>'integration-'.wp_generate_uuid4(),'scraped_at'=>gmdate('c'),'source_urls'=>['current'=>'https://www.roster.watch/','former'=>'https://www.roster.watch/former.html','log'=>'https://www.roster.watch/log.html'],'counts'=>['current'=>1,'former'=>1,'log_events'=>1,'fighters'=>2],'fighters'=>[$source,$former]];$doc['content_sha256']=hash('sha256',wp_json_encode($doc,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));return $doc;};
    $second_doc=$make_doc($other,$fallback);$service->import_document($second_doc,1,9003);
    $second=$wpdb->get_row($wpdb->prepare("SELECT c.* FROM {$t['ufc_signing_candidates']} c JOIN {$t['ufc_roster_observations']} o ON o.id=c.observation_id WHERE o.source_key=%s AND c.fighter_id=%d",$other['source_key'],$fighter['id']),ARRAY_A);
    $service->resolve_candidate((int)$second['id'],'reject',1,'Different athlete despite same name',$second['evidence_hash'],$second['fighter_hash']);
    $service->import_document($second_doc,1,9004);$other['events'][0]['text']='Fighter added with updated evidence';$service->import_document($make_doc($other,$fallback),1,9005);
    $rejected=$wpdb->get_var($wpdb->prepare("SELECT status FROM {$t['ufc_signing_candidates']} WHERE id=%d",$second['id']));ufc_expect($rejected==='rejected','different-identity decision survives repeated and changed evidence');
    $service->reopen_candidate((int)$second['id'],1,'Source identity correction');$reopened=$wpdb->get_var($wpdb->prepare("SELECT status FROM {$t['ufc_signing_candidates']} WHERE id=%d",$second['id']));ufc_expect($reopened==='pending','negative source link can be explicitly corrected');
    $third=$other;$third['source_key']='integration/insufficient/'.wp_generate_uuid4();$service->import_document($make_doc($third,$fallback),1,9006);
    $third_candidate=$wpdb->get_row($wpdb->prepare("SELECT c.* FROM {$t['ufc_signing_candidates']} c JOIN {$t['ufc_roster_observations']} o ON o.id=c.observation_id WHERE o.source_key=%s AND c.fighter_id=%d",$third['source_key'],$fighter['id']),ARRAY_A);
    $service->resolve_candidate((int)$third_candidate['id'],'insufficient_evidence',1,'Same athlete, contract evidence insufficient',$third_candidate['evidence_hash'],$third_candidate['fighter_hash']);
    $service->import_document($make_doc($third,$fallback),1,9007);$still_closed=$wpdb->get_var($wpdb->prepare("SELECT status FROM {$t['ufc_signing_candidates']} WHERE id=%d",$third_candidate['id']));ufc_expect($still_closed==='insufficient_evidence','fetch time alone does not reopen insufficient evidence');
    $third['events'][0]['text']='New official roster addition detail';$service->import_document($make_doc($third,$fallback),1,9008);$now_open=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['ufc_signing_candidates']} WHERE id=%d",$third_candidate['id']),ARRAY_A);ufc_expect($now_open['status']==='pending','materially new evidence reopens insufficient-evidence decision');
    $wpdb->insert($t['fighter_aliases'],['fighter_id'=>$fighter['id'],'alias'=>'New identity alias','normalized_alias'=>'new identity alias','created_at'=>gmdate('Y-m-d H:i:s')]);$stale_blocked=false;
    try{$service->resolve_candidate((int)$third_candidate['id'],'defer',1,'Review after identity change',$now_open['evidence_hash'],$now_open['fighter_hash']);}catch(RuntimeException $error){$stale_blocked=str_contains($error->getMessage(),'identity changed');}
    ufc_expect($stale_blocked,'stale review screen cannot submit after canonical identity changes');
    $service->enqueue_compare('integration');$work=$service->work_compare();ufc_expect($work['worked'] && $work['done'],'saved-roster rematch runs without network after alias change');
    $fresh=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['ufc_signing_candidates']} WHERE id=%d",$third_candidate['id']),ARRAY_A);ufc_expect($fresh['fighter_hash']!==$now_open['fighter_hash'],'rematch refreshes identity version');
    // Automatic rules: former roster, namesake rejection and the fighter's own UFC history.
    $tag=substr(md5(wp_generate_uuid4()),0,8);$flags=['status'=>'verified','is_public'=>1,'is_rankable'=>1,'rankability_status'=>'rankable'];
    $former_fighter=fixture_fighter(949770001,'Auto Former '.$tag,$flags+['date_of_birth'=>'1996-03-04']);
    $namesake=fixture_fighter(949770002,'Auto Namesake '.$tag,$flags+['date_of_birth'=>'1990-01-01']);
    $career_fighter=fixture_fighter(949770003,'Auto Career '.$tag,$flags+['date_of_birth'=>'1997-05-06']);
    $opponent=fixture_fighter(949770004,'Auto Opponent '.$tag);
    $former_row=['source_key'=>'integration/auto-former/'.$tag,'display_name'=>'Auto Former '.$tag,'source_url'=>'https://www.roster.watch/fighters/auto-former','date_of_birth'=>'1996-03-04','gender'=>'male','weight_class'=>'lightweight','roster_status'=>'former','events'=>[['date'=>'2025-05-01','action'=>'removed','text'=>'Fighter removed','source_url'=>'https://www.roster.watch/log.html']]];
    $namesake_row=['source_key'=>'integration/auto-namesake/'.$tag,'display_name'=>'Auto Namesake '.$tag,'source_url'=>'https://www.roster.watch/fighters/auto-namesake','date_of_birth'=>'1996-01-01','gender'=>'male','weight_class'=>'lightweight','roster_status'=>'current','events'=>[]];
    $auto_doc=['schema_version'=>'mmaf_ufc_roster_v2','source'=>'roster.watch','run_id'=>'integration-auto-'.$tag,'scraped_at'=>gmdate('c'),'source_urls'=>['current'=>'https://www.roster.watch/','former'=>'https://www.roster.watch/former.html','log'=>'https://www.roster.watch/log.html'],'counts'=>['current'=>1,'former'=>1,'log_events'=>1,'fighters'=>2],'fighters'=>[$namesake_row,$former_row]];
    $auto_doc['content_sha256']=hash('sha256',wp_json_encode($auto_doc,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));$service->import_document($auto_doc,1,9101);
    $ufc_row=fixture_fight(949770010,$opponent,'win',['event_name'=>'UFC Fight Night: Fixture vs. Fixture','fight_date'=>'2025-03-15']);
    (new MMAF\DataEngine\Services\DataPipeline\ProfileStore())->put(fixture_profile($career_fighter,[$ufc_row,fixture_fight(949770011,$opponent,'win',['event_name'=>'Road to UFC: Fixture'])],['wins'=>2,'losses'=>0,'draws'=>0,'no_contests'=>0]),'tapology_fighter_profiles_v0_1');
    $dry=$service->auto_resolve(false);
    $ids=static fn(array $items)=>array_map('intval',array_column($items,'fighter_id'));
    ufc_expect(in_array($former_fighter['fighter_id'],$ids($dry['confirm']),true) && in_array($namesake['fighter_id'],$ids($dry['reject']),true) && in_array($career_fighter['fighter_id'],$ids($dry['career']),true),'dry run lists former-roster confirmation, namesake rejection and own-history confirmation');
    ufc_expect(!(int)$wpdb->get_var($wpdb->prepare("SELECT in_ufc FROM {$t['fighters']} WHERE id=%d",$former_fighter['fighter_id'])) && !UfcSigningService::auto_enabled(),'dry run writes nothing and leaves the rules off');
    $applied=$service->auto_resolve(true,1);
    $after=$wpdb->get_row($wpdb->prepare("SELECT in_ufc,tracking_mode,is_rankable FROM {$t['fighters']} WHERE id=%d",$former_fighter['fighter_id']),ARRAY_A);$signing=$service->signing($former_fighter['fighter_id']);
    ufc_expect((int)$after['in_ufc']===1 && $after['tracking_mode']==='opponent_only' && !(int)$after['is_rankable'] && ($signing['source_type']??'')==='roster_watch_auto','former roster fighter with name and DOB is excluded automatically');
    ufc_expect($service->exclusion_status($former_fighter['fighter_id'])==='former' && UfcSigningService::label('former')==='Former UFC fighter','former roster exclusion is labelled as a former UFC fighter');
    $decision=$wpdb->get_var($wpdb->prepare("SELECT d.action FROM {$t['ufc_candidate_decisions']} d WHERE d.fighter_id=%d ORDER BY d.id DESC LIMIT 1",$former_fighter['fighter_id']));ufc_expect($decision==='auto_confirm','automatic decision is recorded in the decision history');
    $namesake_candidate=$wpdb->get_row($wpdb->prepare("SELECT c.* FROM {$t['ufc_signing_candidates']} c JOIN {$t['ufc_roster_observations']} o ON o.id=c.observation_id WHERE o.source_key=%s AND c.fighter_id=%d",$namesake_row['source_key'],$namesake['fighter_id']),ARRAY_A);
    ufc_expect($namesake_candidate['status']==='rejected' && !(int)$wpdb->get_var($wpdb->prepare("SELECT in_ufc FROM {$t['fighters']} WHERE id=%d",$namesake['fighter_id'])),'namesake born years apart is rejected and stays rankable');
    $service->reopen_candidate((int)$namesake_candidate['id'],1,'Administrator rechecks automatic rejection');ufc_expect($wpdb->get_var($wpdb->prepare("SELECT status FROM {$t['ufc_signing_candidates']} WHERE id=%d",$namesake_candidate['id']))==='pending','automatic rejection can be reopened like a manual one');
    $career_signing=$service->signing($career_fighter['fighter_id']);
    ufc_expect(($career_signing['source_type']??'')==='career_history' && ($career_signing['source_ref']??'')==='tapology_event_949770010' && $service->exclusion_status($career_fighter['fighter_id'])==='former','a UFC bout in the own stored history excludes the fighter; Road to UFC alone would not');
    ufc_expect(UfcSigningService::auto_enabled() && $applied['counts']['confirm']>=1 && $applied['counts']['career']>=1,'applying switches the rules on for later imports');
    $again=$service->auto_resolve(false);ufc_expect(!in_array($career_fighter['fighter_id'],$ids($again['career']),true) && !in_array($former_fighter['fighter_id'],$ids($again['confirm']),true),'a second run finds nothing new for already excluded fighters');
    $service->correct((int)$career_fighter['fighter_id'],1,'Integration test: the UFC bout belongs to a namesake');
    ufc_expect(!in_array($career_fighter['fighter_id'],$ids($service->auto_resolve(false)['career']),true),'the career rule does not confirm again a fighter whose confirmation was corrected');
    UfcSigningService::request_auto();$state=get_option(UfcSigningService::AUTO_OPTION);ufc_expect(!empty($state['pending']),'an import can request a background run');
    $background=$service->work_auto();ufc_expect(!empty($background['worked']) && empty(get_option(UfcSigningService::AUTO_OPTION)['pending']),'background step runs the rules once and clears the request');
    ufc_expect($wpdb->get_var($wpdb->prepare("SELECT status FROM {$t['ufc_signing_candidates']} WHERE id=%d",$namesake_candidate['id']))==='pending','a candidate the administrator reopened is not decided automatically again');
    $bulk_row=$former_row;$bulk_row['source_key']='integration/auto-bulk/'.$tag;$bulk_row['display_name']='Auto Bulk '.$tag;$bulk_row['date_of_birth']=null;$bulk_fighter=fixture_fighter(949770005,'Auto Bulk '.$tag,$flags);
    $bulk_doc=$auto_doc;$bulk_doc['run_id']='integration-auto-bulk-'.$tag;$bulk_doc['fighters']=[$namesake_row,$bulk_row];unset($bulk_doc['content_sha256']);$bulk_doc['content_sha256']=hash('sha256',wp_json_encode($bulk_doc,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));$service->import_document($bulk_doc,1,9102);
    $bulk_candidate=$wpdb->get_row($wpdb->prepare("SELECT c.* FROM {$t['ufc_signing_candidates']} c JOIN {$t['ufc_roster_observations']} o ON o.id=c.observation_id WHERE o.source_key=%s",$bulk_row['source_key']),ARRAY_A);
    ufc_expect(UfcMatcher::tier($bulk_candidate['match_reason'],json_decode($bulk_candidate['conflicts_json'],true)?:[])==='manual','name-only match stays for the administrator');
    $filtered=$service->candidate_page('open',$tag,1,['roster_status'=>'former','strength'=>'name_only']);ufc_expect((int)$filtered['total']===1,'review filters narrow by roster status and match strength');
    $many=$service->resolve_many([$bulk_candidate['id'].'|'.$bulk_candidate['evidence_hash'].'|'.$bulk_candidate['fighter_hash']],'confirm',1,'Bulk confirmation after review');
    ufc_expect($many['done']===1 && (int)$wpdb->get_var($wpdb->prepare("SELECT in_ufc FROM {$t['fighters']} WHERE id=%d",$bulk_fighter['fighter_id']))===1,'administrator can confirm several reviewed candidates at once');
    // Matcher 3: the roster's nickname (Chris) and the site's full first name (Christopher) with the same DOB is one person.
    $ewert=fixture_fighter(949770006,'Christopher Ewert'.$tag,$flags+['date_of_birth'=>'1993-09-06']);
    $ewert_row=['source_key'=>'integration/nickname/'.$tag,'display_name'=>'Chris Ewert'.$tag,'source_url'=>'https://www.roster.watch/fighters/chris-ewert','date_of_birth'=>'1993-09-06','gender'=>'male','weight_class'=>'lightweight','roster_status'=>'current','events'=>[]];
    // Relevant scope: on the ranking, approved, awaiting approval; a private fighter with nothing prepared is not.
    $scope_flags=['status'=>'provisional','is_public'=>0,'is_rankable'=>0,'rankability_status'=>'pending_review','tracking_mode'=>'normal','date_of_birth'=>null];
    $scope=[
        'ranked'=>fixture_fighter(949770021,'Ranked Scope'.$tag,['status'=>'verified','is_public'=>1,'is_rankable'=>0,'date_of_birth'=>null]),
        'approved'=>fixture_fighter(949770022,'Approved Scope'.$tag,$flags+['date_of_birth'=>null]),
        'waiting'=>fixture_fighter(949770023,'Waiting Scope'.$tag,$scope_flags),
        'private'=>fixture_fighter(949770024,'Private Scope'.$tag,$scope_flags),
    ];
    $wpdb->insert($t['ranking_current'],['ranking_run_id'=>$run,'board_key'=>'ufc_scope_fixture','fighter_id'=>$scope['ranked']['fighter_id'],'rank_position'=>1,'total_score'=>1,'created_at'=>$now]);
    $readiness=MMAF\DataEngine\Services\Operations\Schema::tables()['readiness'];
    foreach(['waiting'=>'ready','private'=>'excluded'] as $who=>$state){$wpdb->replace($readiness,['fighter_id'=>$scope[$who]['fighter_id'],'preparation_state'=>$state,'input_hash'=>str_repeat('0',64),'data_revision'=>'fixture','rules_version'=>'fixture','checked_at'=>$now,'expires_at'=>gmdate('Y-m-d H:i:s',time()+86400),'projection_json'=>'{}']);}
    if($wpdb->last_error){throw new RuntimeException('Scope fixture failed: '.$wpdb->last_error);}
    $counts_before=$service->open_counts();
    $scope_rows=[$ewert_row];foreach($scope as $who=>$scoped){$scope_rows[]=['source_key'=>'integration/scope/'.$who.'/'.$tag,'display_name'=>$scoped['display_name'],'source_url'=>'https://www.roster.watch/fighters/scope-'.$who,'date_of_birth'=>null,'gender'=>'male','weight_class'=>'lightweight','roster_status'=>'current','events'=>[]];}
    // An import needs both roster pages and the change log; this former fighter matches nobody on the site.
    $scope_rows[]=['source_key'=>'integration/scope-former/'.$tag,'display_name'=>'Unmatched Scope Former Integration Fighter','source_url'=>'https://www.roster.watch/fighters/scope-former','date_of_birth'=>null,'gender'=>null,'weight_class'=>null,'roster_status'=>'former','events'=>[['date'=>'2025-05-01','action'=>'removed','text'=>'Fighter removed','source_url'=>'https://www.roster.watch/log.html']]];
    $scope_doc=['schema_version'=>'mmaf_ufc_roster_v2','source'=>'roster.watch','run_id'=>'integration-scope-'.$tag,'scraped_at'=>gmdate('c'),'source_urls'=>['current'=>'https://www.roster.watch/','former'=>'https://www.roster.watch/former.html','log'=>'https://www.roster.watch/log.html'],'counts'=>['current'=>count($scope_rows)-1,'former'=>1,'log_events'=>1,'fighters'=>count($scope_rows)],'fighters'=>$scope_rows];
    $scope_doc['content_sha256']=hash('sha256',wp_json_encode($scope_doc,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));$service->import_document($scope_doc,1,9103);
    $ewert_candidate=$wpdb->get_row($wpdb->prepare("SELECT c.* FROM {$t['ufc_signing_candidates']} c JOIN {$t['ufc_roster_observations']} o ON o.id=c.observation_id WHERE o.source_key=%s AND c.fighter_id=%d",$ewert_row['source_key'],$ewert['fighter_id']),ARRAY_A);
    ufc_expect($ewert_candidate && $ewert_candidate['match_reason']==='name_and_date_of_birth' && (json_decode($ewert_candidate['conflicts_json'],true)?:[])===[] && $ewert_candidate['matcher_version']==='3','a nickname variant with the same DOB is stored as a name + DOB match by matcher 3');
    ufc_expect(in_array($ewert['fighter_id'],$ids($service->auto_resolve(false)['confirm']),true),'the automatic rules confirm a nickname variant with the same DOB');
    $relevant=array_map('intval',array_column($service->candidate_page('open',$tag,1,['scope'=>'relevant'])['rows'],'fighter_id'));
    $everyone=array_map('intval',array_column($service->candidate_page('open',$tag,1,['scope'=>'all'])['rows'],'fighter_id'));
    ufc_expect(in_array($scope['ranked']['fighter_id'],$relevant,true) && in_array($scope['approved']['fighter_id'],$relevant,true) && in_array($scope['waiting']['fighter_id'],$relevant,true) && !in_array($scope['private']['fighter_id'],$relevant,true),'relevant scope keeps ranked, approved and awaiting-approval fighters and leaves out other private fighters');
    ufc_expect(in_array($scope['private']['fighter_id'],$everyone,true) && count($everyone)===count($relevant)+1,'the all scope still lists every candidate');
    $counts_after=$service->open_counts();
    ufc_expect($counts_after['total']-$counts_before['total']===5 && $counts_after['relevant']-$counts_before['relevant']===4 && $counts_after['relevant']<=$counts_after['total'],'the tab counts relevant and all open candidates');
    $now=gmdate('Y-m-d H:i:s');for($i=0;$i<505;$i++){$key='integration/bulk/'.$i.'/'.$fighter['id'];$source=['source_key'=>$key,'display_name'=>$fighter['display_name'],'source_url'=>'https://www.roster.watch/','date_of_birth'=>$fighter['date_of_birth'],'roster_status'=>'log_only','events'=>[]];$wpdb->insert($t['ufc_roster_observations'],['source_key'=>$key,'display_name'=>$fighter['display_name'],'normalized_name'=>UfcSigningService::normalize_name($fighter['display_name']),'source_url'=>$source['source_url'],'roster_status'=>'log_only','events_json'=>'[]','evidence_json'=>wp_json_encode($source),'content_hash'=>hash('sha256',wp_json_encode($source)),'last_run_id'=>'integration-bulk','observed_at'=>$now,'created_at'=>$now]);$observation=(int)$wpdb->insert_id;$wpdb->insert($t['ufc_signing_candidates'],['observation_id'=>$observation,'fighter_id'=>$fighter['id'],'status'=>'pending','match_reason'=>'canonical_name','conflicts_json'=>'[]','evidence_hash'=>UfcSigningService::evidence_hash($source),'fighter_hash'=>$fresh['fighter_hash'],'matcher_version'=>MMAF\DataEngine\Services\UfcMatcher::VERSION,'created_at'=>$now,'updated_at'=>$now]);}
    $listing=$service->candidate_page('pending','',1);$last_page=$service->candidate_page('pending','',11);ufc_expect($listing['total']>=505 && count($listing['rows'])===50 && count($last_page['rows'])>0,'more than 500 candidates retain real totals and 50-row pagination');
    $service->enqueue_compare('integration_bulk');$steps=0;$processed=0;do{$step=$service->work_compare();$processed+=$step['processed']??0;++$steps;}while(!empty($step['worked']) && empty($step['done']) && $steps<20);ufc_expect($steps>=6 && !empty($step['done']) && $processed>=505,'comparison checkpoints every 100 observations and resumes to completion');
}finally{Transaction::rollback();}
echo "UFC signing integration checks completed.\n";
