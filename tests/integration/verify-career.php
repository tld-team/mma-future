<?php
require __DIR__.'/bootstrap.php';
require __DIR__.'/synthetic-fixtures.php';
set_exception_handler(function($e){fwrite(STDERR,$e->getMessage().' at '.$e->getFile().':'.$e->getLine().PHP_EOL);exit(1);});
use MMAF\DataEngine\Services\RegularImport\CareerHistory;
use MMAF\DataEngine\Services\RegularImport\Transaction;
use MMAF\DataEngine\Services\RegularImport\WriteGuard;
use MMAF\DataEngine\Repositories\BoutParticipantRepository;
use MMAF\DataEngine\Repositories\BoutSourceRepository;
use MMAF\DataEngine\Services\FieldProvenanceService;
use MMAF\DataEngine\Migrations\Schema;
wp_set_current_user(1);
\MMAF\DataEngine\Migrations\MigrationRunner::run();
$t=Schema::table_names();$service=new CareerHistory();
function check($ok,$why){if(!$ok){throw new RuntimeException($why);}echo "PASS: $why\n";}
function row($number,$opponent,$result='win',$extra=[]){return array_merge(['source_bout_id'=>'tapology_bout_'.$number,'bout_url'=>'https://www.tapology.com/fightcenter/bouts/'.$number.'-fixture','source_event_id'=>'tapology_event_901234568','event_url'=>'https://www.tapology.com/fightcenter/events/901234568-fixture','event_name'=>'Isolated career fixture','fight_date'=>'2020-01-01','opponent_source_id'=>$opponent['source_fighter_id'],'opponent_url'=>$opponent['source_url'],'opponent_name'=>$opponent['display_name'],'discipline'=>'mma','is_professional'=>true,'source_division'=>'pro','result'=>$result,'method_category'=>'decision'], $extra);}
function bout($number){return (new BoutSourceRepository())->find_by_source('tapology','tapology_bout_'.$number);}
function tables_hash($t){global $wpdb; $out=[];foreach(['fighters','events','bouts','bout_participants'] as $key){$out[$key]=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$t[$key]}");}return $out;}
$baseline=tables_hash($t);
WriteGuard::$worker=true;Transaction::begin();
try{
 $event_import=new \MMAF\DataEngine\Services\Import\ScraperJsonImportService();
 $summary_property=new ReflectionProperty($event_import,'summary');$summary_property->setValue($event_import,['warnings_count'=>0]);
 $bout_row=new ReflectionMethod($event_import,'bout_row');$unknown_warnings=[];
 $unknown_method=$bout_row->invokeArgs($event_import,[['result_type'=>'win_loss','result'=>['method_category'=>'unknown'],'flags'=>['is_scoring_candidate'=>true]],1,&$unknown_warnings]);
 check((int)$unknown_method['is_scoring_candidate']===1 && in_array('method_category_unknown',$unknown_warnings,true),'unknown win/loss method remains a neutral scoring input');
 $identity_sources=new \MMAF\DataEngine\Repositories\FighterSourceRepository();
 $bare=fixture_fighter(901234562,'Synthetic numeric-only profile',['is_public'=>1]);
 $bare['source_url']='https://www.tapology.com/fightcenter/fighters/901234562';
 $identity_sources->upsert_for_fighter($bare['fighter_id'],['source_type'=>'tapology','source_fighter_id'=>$bare['source_fighter_id'],'source_url'=>$bare['source_url'],'is_primary'=>1]);
 check((int)$service->verify_target($bare)['id']===$bare['fighter_id'],'numeric-only profile URL resolves its exact numeric career target');
 $slug=fixture_fighter(901234563,'Synthetic slug-only profile',['is_public'=>1]);
 $slug['source_url']='https://www.tapology.com/fightcenter/fighters/isolated-slug-career-target';
 $slug['source_fighter_id']='tapology_fighter_url_'.substr(hash('sha256',$slug['source_url']),0,24);
 $identity_sources->upsert_for_fighter($slug['fighter_id'],['source_type'=>'tapology','source_fighter_id'=>$slug['source_fighter_id'],'source_url'=>$slug['source_url'],'is_primary'=>1]);
 check((int)$service->verify_target($slug)['id']===$slug['fighter_id'],'slug-only career target resolves the exact stored URL without name matching');
 $manifest=CareerHistory::manifest();$manifest_targets=array_column($manifest['targets'],null,'fighter_id');
 check($manifest_targets[$bare['fighter_id']]['source_fighter_id']===$bare['source_fighter_id'] && $manifest_targets[$slug['fighter_id']]['source_fighter_id']===$slug['source_fighter_id'],'career manifest keeps numeric-only and stable slug identities');
 foreach([
  array_replace($slug,['source_fighter_id'=>'tapology_fighter_url_'.str_repeat('0',24)]),
  array_replace($bare,['source_fighter_id'=>'tapology_fighter_901234999']),
  array_replace($slug,['fighter_id'=>$bare['fighter_id']]),
  array_replace($slug,['source_url'=>'https://example.test/fightcenter/fighters/isolated-slug-career-target']),
 ] as $invalid){
  try{$service->verify_target($invalid);throw new RuntimeException('Conflicting career identity accepted');}
  catch(\MMAF\DataEngine\Services\RegularImport\ImportException $e){check($e->reason==='identity','conflicting URL, declared identity or canonical target stays rejected');}
 }
 $a=fixture_fighter(901234560,'Synthetic career A',['is_public'=>1]);$b=fixture_fighter(901234561,'Synthetic career B');
 $a+=['scraped_at'=>'2026-10-10T10:00:00Z','source_status'=>'success','expected_record'=>['wins'=>1,'losses'=>0,'draws'=>0,'nc'=>0],'history_scope'=>'professional_mma','history_scope_verified'=>true,'history_exhausted'=>true];
 $b+=['scraped_at'=>'2026-10-10T10:00:00Z','source_status'=>'success','expected_record'=>['wins'=>0,'losses'=>1,'draws'=>0,'nc'=>0],'history_scope'=>'professional_mma','history_scope_verified'=>true,'history_exhausted'=>true];
 // Both perspectives require explicit approved scope; the linked third-party opponents do not.
 (new \MMAF\DataEngine\Repositories\FighterRepository())->update($b['fighter_id'],['is_public'=>1]);
 $before=tables_hash($t);$a['rows']=[row(901234570,$b)];$b['rows']=[row(901234570,$a,'loss')];
 $service->process($a,0,1,false);check(tables_hash($t)===$before,'dry-run leaves canonical tables unchanged');
 $a['verified_facts']=['coach_name'=>['label'=>'Head Coach','raw_value'=>'Isolated coach','value'=>'Isolated coach','evidence'=>'explicit_profile_label']];$r=$service->process($a,0,1,true);check($r['facts']['changes']['coach_name']==='Isolated coach','explicit source fact fills an empty canonical field');check($r['items'][0]['category']==='created','confirmed bout is created');$id=(int)bout(901234570)['bout_id'];
 $participants=(new BoutParticipantRepository())->list_by_bout($id);check(count($participants)===2&&$participants[0]['prefight_wins']===null&&$participants[1]['prefight_wins']===null,'unknown pre-fight records remain null');
 (new FieldProvenanceService())->upsert('fighter',(int)$a['fighter_id'],'coach_name','Isolated coach',1);$a['verified_facts']['coach_name']['value']='Different source coach';$fact_check=$service->process($a,0,1,false);check(empty($fact_check['facts']['changes'])&&$fact_check['facts']['skipped']['coach_name']==='manual_protection','manual canonical fact is protected');
 $once=tables_hash($t);$service->process($b,0,1,true);$service->process($a,0,1,true);check(tables_hash($t)===$once,'both profile perspectives and repeated import produce one canonical bout');
 $a['rows']=[row(901234571,$b,'draw'),row(901234572,$b,'no_contest',['is_overturned'=>true,'final_result_verified'=>true])];$r=$service->process($a,0,1,true);check(count(array_filter($r['items'],fn($i)=>$i['category']==='created'))===2,'draw and confirmed overturned NC are retained');
 check((int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['bouts']} WHERE event_id=(SELECT event_id FROM {$t['bouts']} WHERE id=$id)")===3,'partial historical event preserves other bouts');
 $a['rows']=[row(901234570,$b,'no_contest',['is_overturned'=>true,'final_result_verified'=>true])];$service->process($a,0,1,true);$participants=(new BoutParticipantRepository())->list_by_bout($id);check(array_unique(array_column($participants,'result_for_fighter'))===['no_contest'],'verified final NC updates both participants');
 $a['rows']=[row(901234570,$b,'win')];$r=$service->process($a,0,1,true);check($r['items'][0]['category']==='conflict','unverified changed final result is rejected');
 $a['rows']=[row(901234573,$b,'win',['record_eligible'=>false,'record_eligibility_evidence'=>'source_profile_record_ineligible_mma'])];$r=$service->process($a,0,1,true);$flagged=(int)bout(901234573)['bout_id'];$status=$wpdb->get_row("SELECT status,is_scoring_candidate FROM {$t['bouts']} WHERE id=$flagged",ARRAY_A);check($status['status']==='excluded_record_ineligible'&&(int)$status['is_scoring_candidate']===0,'record-ineligible history is retained without becoming a ranking input');
 $a['rows']=[row(901234573,$b)];$service->process($a,0,1,true);check($wpdb->get_var("SELECT status FROM {$t['bouts']} WHERE id=$flagged")==='excluded_record_ineligible','unflagged duplicate perspective does not remove an exclusion');
 $a['rows']=[row(901234583,$b)];$service->process($a,0,1,true);$newly_flagged=(int)bout(901234583)['bout_id'];
 $a['rows']=[row(901234583,$b,'win',['record_eligible'=>false,'record_eligibility_evidence'=>'source_profile_record_ineligible_mma'])];$service->process($a,0,1,true);
 check($wpdb->get_var("SELECT status FROM {$t['bouts']} WHERE id=$newly_flagged")==='excluded_record_ineligible','later confirmed record exclusion updates an existing completed bout');
 $legacy_url='https://www.tapology.com/fightcenter/fighters/isolated-legacy-opponent';$legacy=['source_url'=>$legacy_url,'source_fighter_id'=>'tapology_fighter_url_'.substr(hash('sha256',$legacy_url),0,24),'display_name'=>'Isolated legacy opponent'];
 $a['rows']=[row(901234580,$legacy)];$service->process($a,0,1,true);$legacy_once=tables_hash($t);$service->process($a,0,1,true);check(tables_hash($t)===$legacy_once,'exact legacy source URL identity is repeatable without name matching');
 $a['rows']=[row(901234574,$b,'win',['is_amateur'=>true]),row(901234575,$b,'win',['discipline'=>'boxing']),row(901234576,$b,'win',['is_cancelled'=>true]),row(901234577,$b,'win',['is_exhibition'=>true])];$r=$service->process($a,0,1,true);check(array_unique(array_column($r['items'],'category'))===['excluded'],'amateur, cancelled, non-MMA and exhibition results are excluded');
 $a['rows']=[row(901234581,$b)];$service->process($a,0,1,true);$classification_id=(int)bout(901234581)['bout_id'];
 $a['rows']=[row(901234581,$b,'win',['is_amateur'=>true,'source_division'=>'amateur','classification_evidence'=>'profile_dom_classification'])];$r=$service->process($a,0,1,false);check($r['items'][0]['category']==='updated'&&$wpdb->get_var("SELECT status FROM {$t['bouts']} WHERE id=$classification_id")==='valid','classification dry-run reports correction without changing the bout');
 $r=$service->process($a,0,1,true);check($wpdb->get_var("SELECT status FROM {$t['bouts']} WHERE id=$classification_id")==='excluded_amateur'&&(int)$wpdb->get_var("SELECT is_scoring_candidate FROM {$t['bouts']} WHERE id=$classification_id")===0,'confirmed amateur classification removes an existing scoring input');
 $a['rows']=[row(901234582,$b)];$service->process($a,0,1,true);$protected_id=(int)bout(901234582)['bout_id'];(new FieldProvenanceService())->upsert('bout',$protected_id,'status','valid',1);
 $a['rows']=[row(901234582,$b,'win',['discipline'=>'boxing','classification_evidence'=>'profile_dom_classification'])];$r=$service->process($a,0,1,true);check($r['items'][0]['category']==='conflict'&&$wpdb->get_var("SELECT status FROM {$t['bouts']} WHERE id=$protected_id")==='valid','manual classification is protected from source corrections');
 $a['rows']=[row(901234578,$b,'win',['source_event_id'=>'','event_url'=>''])];$r=$service->process($a,0,1,true);check($r['items'][0]['category']==='review','missing event identity without explicit profile evidence goes to review without guessing');
 $profile_only=row(901234584,$b,'win',['source_event_id'=>'','event_url'=>'','bout_url'=>'','source_identity_evidence'=>'profile_dom_bout_id','event_identity_evidence'=>'profile_dom_event_label_without_source_id']);
 $a['rows']=[$profile_only];$r=$service->process($a,0,1,true);$profile_only_bout=bout(901234584);$profile_only_event=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['events']} WHERE id=(SELECT event_id FROM {$t['bouts']} WHERE id=%d)",$profile_only_bout['bout_id']),ARRAY_A);
 check($r['items'][0]['category']==='created' && $profile_only_event['status']==='profile_history_placeholder','stable profile DOM bout is retained without inventing a Tapology event identity');
 check((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t['event_sources']} WHERE event_id=%d",$profile_only_event['id']))===0,'profile-only event container has no fabricated source event mapping');
 $profile_only_once=tables_hash($t);$service->process($a,0,1,true);check(tables_hash($t)===$profile_only_once,'repeated profile-only row remains one event and one bout');
 $resolved_profile_event=array_replace($profile_only,['source_event_id'=>'tapology_event_901234684','event_url'=>'https://www.tapology.com/fightcenter/events/901234684-resolved','event_name'=>'Resolved historical event']);
 $a['rows']=[$resolved_profile_event];$r=$service->process($a,0,1,true);$resolved_source=bout(901234584);$resolved_bout=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['bouts']} WHERE id=%d",$resolved_source['bout_id']),ARRAY_A);$resolved_event_source=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['event_sources']} WHERE event_id=%d",$resolved_bout['event_id']),ARRAY_A);
 check($r['items'][0]['category']==='updated' && (int)$resolved_source['bout_id']===(int)$profile_only_bout['bout_id'] && $resolved_event_source['source_event_id']==='tapology_event_901234684','later exact event evidence reconciles the same source bout instead of duplicating it');
 check((int)$resolved_source['event_source_id']===(int)$resolved_event_source['id'] && (int)$wpdb->get_var($wpdb->prepare("SELECT deleted_soft FROM {$t['events']} WHERE id=%d",$profile_only_event['id']))===1,'reconciliation binds the bout source and retires the empty placeholder');
 // Old regional bouts that Tapology counts: no event page and/or no opponent profile.
 $u=fixture_fighter(901234592,'Synthetic unlinked career',['is_public'=>1]);
 $proof=['contract_version'=>1,'scope'=>'professional_mma_career_v1','complete'=>true,'aggregate_matches'=>true,'row_scope_verified'=>true];
 $u+=['scraped_at'=>'2026-10-10T10:00:00Z','source_status'=>'success','expected_record'=>['wins'=>2,'losses'=>0,'draws'=>0,'nc'=>0],'history_scope'=>'professional_mma','history_scope_verified'=>true,'history_exhausted'=>true,'career_history_evidence'=>$proof];
 $classified=['classification_evidence'=>'profile_dom_classification','source_sport'=>'mma'];
 $unlinked=row(901234594,$b,'win',$classified+['source_event_id'=>'','event_url'=>'','bout_url'=>'','event_name'=>'Isolated Regional','source_identity_evidence'=>'profile_dom_bout_id','event_identity_evidence'=>'profile_dom_event_label_without_source_id','opponent_url'=>'','opponent_source_id'=>'','opponent_name'=>'Isolated unlinked opponent','fight_date'=>'2015-08-01','opponent_record_raw'=>'3-1','prefight_record_raw'=>'3-0','record_evidence'=>['opponent'=>['status'=>'known','evidence'=>'labelled_record_before_fight','record'=>['wins'=>3,'losses'=>1,'draws'=>0,'nc'=>0]]]]);
 $no_proof=$u;$no_proof['career_history_evidence']=array_replace($proof,['aggregate_matches'=>false]);$no_proof['rows']=[$unlinked];
 $r=$service->process($no_proof,0,1,true);check($r['items'][0]['category']==='review'&&!bout(901234594),'opponent without a source profile stays in review unless the rows prove the stated record');
 $malformed=$u;$malformed['rows']=[array_replace($unlinked,['opponent_url'=>'https://example.test/fightcenter/fighters/isolated'])];
 $r=$service->process($malformed,0,1,true);check($r['items'][0]['category']==='review'&&!bout(901234594),'an opponent link that is not a source profile is never treated as a missing one');
 $u['rows']=[row(901234593,$b,'win',$classified),$unlinked];$r=$service->process($u,0,1,true);
 $unlinked_bout=(int)bout(901234594)['bout_id'];$unlinked_participants=(new BoutParticipantRepository())->list_by_bout($unlinked_bout);
 $own_side=current(array_filter($unlinked_participants,fn($p)=>(int)$p['fighter_id']===(int)$u['fighter_id']));$other_side=current(array_filter($unlinked_participants,fn($p)=>(int)$p['fighter_id']!==(int)$u['fighter_id']));
 $unlinked_opponent=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['fighters']} WHERE id=%d",$other_side['fighter_id']),ARRAY_A);
 $unlinked_event=$wpdb->get_row($wpdb->prepare("SELECT e.* FROM {$t['events']} e JOIN {$t['bouts']} b ON b.event_id=e.id WHERE b.id=%d",$unlinked_bout),ARRAY_A);
 check(array_column($r['items'],'category')===['created','created'] && $r['coverage']['status']==='complete' && (int)$r['coverage']['accepted_bouts_count']===2,'proven career rows without event page or opponent profile complete the stated record');
 check($unlinked_event['status']==='profile_history_placeholder' && $unlinked_opponent['display_name']==='Isolated unlinked opponent' && $unlinked_opponent['status']==='provisional' && (int)$unlinked_opponent['is_public']===0 && (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t['fighter_sources']} WHERE fighter_id=%d",$unlinked_opponent['id']))===0,'opponent without a source profile is a private name with no invented source identity');
 $opponent_proof=\MMAF\DataEngine\Services\Scoring\RecordEvidence::opponent($own_side);
 check($opponent_proof['status']==='unknown' && $own_side['opponent_prefight_wins']===null && (int)$wpdb->get_var("SELECT is_scoring_candidate FROM {$t['bouts']} WHERE id=$unlinked_bout")===1,'bout counts toward the record but its opponent gives no quality points');
 $unlinked_once=tables_hash($t);$service->process($u,0,1,true);check(tables_hash($t)===$unlinked_once,'repeated unlinked-opponent import keeps one bout and one opponent');
 $u['rows']=[array_replace($unlinked,['source_bout_id'=>'tapology_bout_901234570'])];$r=$service->process($u,0,1,true);
 check($r['items'][0]['category']==='conflict','a known source bout between different participants stays a conflict');
 $u['rows']=[row(901234595,$b,'win',$classified+['opponent_url'=>'','opponent_source_id'=>'','opponent_name'=>'Isolated dated opponent','bout_url'=>'','source_identity_evidence'=>'profile_dom_bout_id','fight_date'=>'2019-05-05'])];$r=$service->process($u,0,1,true);
 check($r['items'][0]['category']==='conflict'&&!bout(901234595),'a different date for a known event stays a conflict');
 $u['rows']=[array_replace($unlinked,['source_bout_id'=>'tapology_bout_901234596','event_name'=>'','event_identity_evidence'=>null,'record_eligible'=>false,'record_eligibility_evidence'=>'source_profile_record_ineligible_mma'])];$r=$service->process($u,0,1,true);
 check($r['items'][0]['category']==='excluded'&&!bout(901234596),'record-ineligible bout without event identity is left out instead of blocking coverage');
 $a['rows']=[row(901234579,$b),row(901234579,$b,'loss')];$r=$service->process($a,0,1,true);check($r['items'][0]['category']==='conflict'&&!bout(901234579),'contradictory duplicate rows cannot write a result');
 $a['rows']=[row(901234570,$b,'draw',['final_result_verified'=>true])];(new FieldProvenanceService())->upsert('bout',$id,'result_type','no_contest',1);$r=$service->process($a,0,1,true);check($r['items'][0]['category']==='conflict','manual final-result decision is protected');
 try{(new BoutParticipantRepository())->replace_exactly_two($id,[$participants[0],$participants[0]]);throw new RuntimeException('Duplicate participants accepted');}catch(InvalidArgumentException $e){echo "PASS: duplicate fighter/role is rejected\n";}
 $large=fixture_fighter(901234590,'Synthetic long career',['is_public'=>1]);
 $rows=[];for($n=0;$n<103;++$n){$rows[]=fixture_fight(901235000+$n,$b,['win','loss','draw','no_contest'][$n%4],['fight_date'=>'2020-01-01']);}
 $large=\MMAF\DataEngine\Services\DataPipeline\ProfileStore::career_profile(fixture_profile($large,$rows,['wins'=>26,'losses'=>26,'draws'=>26,'no_contests'=>25]),$large['fighter_id']);
 $beforeChunk=tables_hash($t);
 try{Transaction::run(static function()use($service,$large){$service->process_chunk($large,0,1,0);throw new RuntimeException('Interrupted before durable checkpoint');});}
 catch(RuntimeException $e){check($e->getMessage()==='Interrupted before durable checkpoint' && tables_hash($t)===$beforeChunk,'interrupted career chunk rolls back all canonical writes before checkpoint');}
 $first=Transaction::run(fn()=>$service->process_chunk($large,0,1,0));
 check(!$first['done'] && $first['checkpoint']['offset']===50 && $first['coverage']['status']==='partial','long career checkpoints the first fifty rows without claiming completeness');
 $modified=$large;$modified['rows'][100]['result']='loss';$changedBefore=tables_hash($t);
 try{$service->process_chunk($modified,0,1,0,$first['checkpoint']);throw new RuntimeException('Changed input accepted');}
 catch(\MMAF\DataEngine\Services\RegularImport\ImportException $e){check($e->reason==='identity' && tables_hash($t)===$changedBefore,'changed source hash cannot resume a partially imported career');}
 $second=Transaction::run(fn()=>$service->process_chunk($large,0,1,0,$first['checkpoint']));
 $third=Transaction::run(fn()=>$service->process_chunk($large,0,1,0,$second['checkpoint']));
 check(!$second['done'] && $second['checkpoint']['offset']===100 && $third['done'] && $third['checkpoint']['offset']===103 && $third['coverage']['status']==='complete' && (int)$third['coverage']['accepted_bouts_count']===103,'resumed chunks verify the complete W/L/D/NC record across all career rows');
 $once=tables_hash($t);$cp=[];do{$repeat=$service->process_chunk($large,0,1,0,$cp);$cp=$repeat['checkpoint'];}while(!$repeat['done']);
 check(tables_hash($t)===$once && $repeat['coverage']['status']==='complete','repeated chunked career import preserves completeness without duplicate entities');
 $conflicted=fixture_fighter(901234591,'Synthetic split conflict',['is_public'=>1]);$conflictedRows=[];
 for($n=0;$n<51;++$n){$conflictedRows[]=fixture_fight(901236000+$n,$b);}
 $conflictedRows[]=fixture_fight(901236000,$b,'loss');
 $conflicted=\MMAF\DataEngine\Services\DataPipeline\ProfileStore::career_profile(fixture_profile($conflicted,$conflictedRows,['wins'=>51,'losses'=>1,'draws'=>0,'no_contests'=>0]),$conflicted['fighter_id']);
 $split=$service->process_chunk($conflicted,0,1,0);check(!bout(901236000),'contradictory duplicate beyond the first chunk prevents its first result from being written');
 $split=$service->process_chunk($conflicted,0,1,0,$split['checkpoint']);
 check($split['done'] && $split['coverage']['status']==='conflict' && !bout(901236000),'cross-chunk conflict remains reviewable after the final checkpoint');
}finally{Transaction::rollback();WriteGuard::$worker=false;wp_cache_flush();}
check(tables_hash($t)===$baseline,'synthetic fixtures and all career writes roll back completely');
