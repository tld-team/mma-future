<?php
require __DIR__.'/bootstrap.php';
use MMAF\DataEngine\Repositories\{RankingRunRepository,PublicReadRepository};
use MMAF\DataEngine\Services\{PublicReadService,AuditLogService};
use MMAF\DataEngine\Services\RegularImport\{WriteGuard,Transaction};
use MMAF\DataEngine\Migrations\Schema;
set_exception_handler(function($e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);});
function check($ok,$why){if(!$ok){throw new RuntimeException($why);}echo "PASS: $why\n";}
$t=Schema::table_names();$runs=new RankingRunRepository();$original=$runs->get_active_ranking_run_id();$service=new PublicReadService();
$config=\MMAF\DataEngine\Services\Formula\FormulaV17::config();$ids=[];
function event($id){global $runs; $runs->set_active_ranking_run_id($id);$audit=(new AuditLogService())->write('ranking_activated','ranking_run',$id,null,['status'=>'activated','ranking_run_id'=>$id,'boards'=>['overall']],'Isolated fixture',1);\MMAF\DataEngine\Services\Operations\Activations::record($id,['overall'],gmdate('Y-m-d H:i:s'),1,$audit);}
function event_at($id,$date){$audit=(new AuditLogService())->write('ranking_activated','ranking_run',$id,null,['status'=>'activated','ranking_run_id'=>$id,'boards'=>['overall']],'Isolated fixture',1);\MMAF\DataEngine\Services\Operations\Activations::record($id,['overall'],$date,1,$audit);}
function snapshots($run,$positions){global $wpdb,$t,$ids;foreach($positions as $index=>$rank){$r=['ranking_run_id'=>$run,'board_key'=>'overall','fighter_id'=>$ids[$index],'rank_position'=>$rank,'total_score'=>20-$rank,'raw_score'=>20-$rank,'sample_size'=>2,'created_at'=>gmdate('Y-m-d H:i:s')];if(false===$wpdb->insert($t['ranking_snapshots'],$r)){throw new RuntimeException($wpdb->last_error);}}}
WriteGuard::$worker=true;Transaction::begin();
try{
 for($i=0;$i<6;$i++){
     $post=wp_insert_post(['post_type'=>'mmaf_fighter','post_status'=>'publish','post_title'=>'Synthetic mover '.$i]);
     // These rows model verified ranking entries, not merely public profiles.
     // Public-but-ineligible fighters must never affect movement calculations.
     $ids[]=(new \MMAF\DataEngine\Repositories\FighterRepository())->insert(['wp_post_id'=>$post,'display_name'=>'Synthetic mover '.$i,'normalized_name'=>'synthetic mover '.$i,'is_public'=>1,'is_rankable'=>1,'rankability_status'=>'rankable','created_at'=>gmdate('Y-m-d H:i:s')]);
 }
 $a=$runs->create('v1.7',$config,'2026-10-08','2026-10-08 10:00:00','completed','fixture A');
 $b=$runs->create('v1.7',$config,'2026-10-08','2026-10-08 11:00:00','completed','fixture B');
 $scope=$runs->find($a)['data_scope_version'];snapshots($a,[5,4,3,2,1]);snapshots($b,[1,2,3,4,5,6]);event($a);event($b);$m=$service->movers();
 check($m['status']==='available'&&array_column($m['items'],'rank_change')===[4,-4,2],'largest absolute changes include rises and falls, with deterministic ties');
 check(array_column($m['items'],'direction')===['up','down','up'],'movement direction follows the signed position difference');
 check(array_column($m['risers'],'rank_change')===[4,2]&&array_column($m['fallers'],'rank_change')===[-4,-2],'rises and falls are listed separately, largest first');
 check($m['window_days']===7&&$m['window_coverage']==='partial','a history shorter than the window starts from its oldest comparable update');
 check($m['new_entries'][0]['label']==='New'&&$m['new_entries'][0]['rank_change']===null,'new entry has a New label without numeric movement');
 event($b);$m=$service->movers();check($m['previous_ranking_run_id']===$a,'repeat activation is not a new comparison point');
 event($a);$m=$service->movers();check($m['previous_ranking_run_id']===$b&&$m['active_ranking_run_id']===$a,'rollback compares activation order instead of run ID order');
 event($b);$runs->update($b,['data_scope_version'=>'different_scope']);check($service->movers()['status']==='unavailable','incompatible career scope disables comparison');
 $runs->update($b,['data_scope_version'=>$scope,'formula_version'=>'v1.6']);check($service->movers()['status']==='unavailable','different formula disables comparison');
 $runs->update($b,['formula_version'=>'v1.7','formula_config_snapshot'=>'{"fixture_changed_rule":true}']);check($service->movers()['status']==='unavailable','changed formula rules disable comparison');
 $runs->update($b,['formula_config_snapshot'=>wp_json_encode($config)]);
 $wpdb->query($wpdb->prepare("DELETE FROM {$t['ranking_snapshots']} WHERE ranking_run_id IN (%d,%d)",$a,$b));snapshots($a,[3,4,1,2,5]);snapshots($b,[1,2,3,4,5,6]);$m=$service->movers();
 check(array_column(array_slice($m['items'],0,2),'fighter_id')===[(int)$ids[0],(int)$ids[1]],'equal movement resolves by better current rank');
 $wpdb->query($wpdb->prepare("DELETE FROM {$t['ranking_snapshots']} WHERE ranking_run_id=%d",$b));snapshots($b,[3,4,1,2,5]);$m=$service->movers();check($m['status']==='unchanged'&&$m['items']===[],'identical rankings have an explicit unchanged state');
 $wpdb->query($wpdb->prepare("DELETE FROM {$t['ranking_snapshots']} WHERE ranking_run_id IN (%d,%d)",$a,$b));snapshots($a,[1,2,3,4,5]);snapshots($b,[2,3,4,5,6,1]);$m=$service->movers();
 check($m['status']==='unchanged'&&$m['items']===[],'a newcomer at the top does not turn every fighter below it into a mover');
 check($m['new_entries'][0]['current_rank']===1 && $m['new_entries'][0]['rank_change']===null,'newcomers retain their current rank without fabricated movement');
 $wpdb->query($wpdb->prepare("DELETE FROM {$t['ranking_snapshots']} WHERE ranking_run_id IN (%d,%d)",$a,$b));snapshots($a,[1,2,3,4,5,6]);snapshots($b,[1=>1,2=>2,3=>3,4=>4,5=>5]);$m=$service->movers();
 check(count($m['items'])===1&&$m['items'][0]['fighter_id']===(int)$ids[0]&&!$m['risers'],'a fighter leaving the top does not turn every fighter below it into a mover');
 check(!empty($m['items'][0]['dropped_out'])&&$m['items'][0]['direction']==='out'&&$m['items'][0]['label']==='Out of the ranking'&&$m['items'][0]['current_rank']===null&&$m['items'][0]['previous_rank']===1&&$m['items'][0]['rank_change']===-5&&$m['items'][0]['reason']===null,'a fighter who left the ranking is a marked fall behind everyone who was below him');
 check(array_column($m['fallers'],'fighter_id')===[(int)$ids[0]],'an exit is listed with the falls');
 $wpdb->query($wpdb->prepare("DELETE FROM {$t['ranking_snapshots']} WHERE ranking_run_id IN (%d,%d)",$a,$b));snapshots($a,[1,2,3,4,5]);snapshots($b,[3,4,5,6,2,1]);$m=$service->movers();
 check(array_column($m['items'],'rank_change')===[4,-1,-1]&&$m['items'][0]['fighter_id']===(int)$ids[4],'movement counts the fighters overtaken, not the places taken by newcomers');
 check($m['items'][0]['previous_rank']===5&&$m['items'][0]['current_rank']===2&&$m['items'][1]['current_rank']===3,'mover positions stay the visible list positions');
 $wpdb->query($wpdb->prepare("DELETE FROM {$t['ranking_snapshots']} WHERE ranking_run_id IN (%d,%d)",$a,$b));snapshots($a,[5,4,3,2,1]);snapshots($b,[1,2,3,4,5,6]);
 $wpdb->update($t['fighters'],['in_ufc'=>1,'tracking_mode'=>'opponent_only','is_rankable'=>0,'rankability_status'=>'ineligible_ufc'],['id'=>$ids[2]]);$m=$service->movers();
 // The public ranking changes only through activation: a UFC signing keeps his activated place in both rankings.
 check($m['status']==='available'&&array_column($m['items'],'rank_change')===[4,-4,2]&&$m['new_entries'][0]['current_rank']===6,'a UFC signing keeps his activated place until the next activation');
 $visible=(new PublicReadRepository())->rank_map($b,'overall');
 check(isset($visible[(int)$ids[2]])&&$visible[(int)$ids[2]]===3,'the public list keeps an excluded fighter at his activated rank');
 foreach($m['items'] as $item){check($visible[$item['fighter_id']]===$item['current_rank'],'mover current rank matches the visible public ranking');}
 $limited=$service->movers('overall',1,['include_new'=>false]);
 check(count($limited['items'])===1 && !$limited['new_entries'],'homepage limit and omitted newcomer payload remain bounded');
 check(array_column($limited['risers'],'rank_change')===[4]&&array_column($limited['fallers'],'rank_change')===[-4],'the limit applies to rises and to falls separately');
 $wpdb->query($wpdb->prepare("DELETE FROM {$t['ranking_snapshots']} WHERE ranking_run_id=%d AND fighter_id=%d",$b,$ids[2]));$m=$service->movers();
 $out=array_values(array_filter($m['fallers'],static fn($x)=>$x['fighter_id']===(int)$ids[2]));
 check($out&&$out[0]['dropped_out']&&$out[0]['reason']==='Signed with the UFC'&&$out[0]['previous_rank']===3,'a UFC signing who left at activation is marked out, with the reason');
 snapshots($b,[2=>3]);$wpdb->update($t['fighters'],['tracking_mode'=>'normal','is_rankable'=>1,'rankability_status'=>'rankable'],['id'=>$ids[2]]);
 $wpdb->update($t['fighters'],['in_ufc'=>0,'is_public'=>0],['id'=>$ids[2]]);$m=$service->movers();
 check(array_column($m['items'],'rank_change')===[3,-3,1],'private fighters cannot distort the visible comparison');
 $wpdb->update($t['fighters'],['is_public'=>1],['id'=>$ids[2]]);
 $post=(int)$wpdb->get_var($wpdb->prepare("SELECT wp_post_id FROM {$t['fighters']} WHERE id=%d",$ids[2]));
 $wpdb->update($wpdb->posts,['post_status'=>'draft'],['ID'=>$post]);$m=$service->movers();
 check(array_column($m['items'],'rank_change')===[3,-3,1],'unpublished fighter posts are excluded from both comparison ranks');
 // The window: the ranking in force at the end of the day seven days ago, not merely the previous update.
 $c=$runs->create('v1.7',$config,'2026-10-08','2026-10-08 09:00:00','completed','fixture C');snapshots($c,[2,1,3,4,5]);event_at($c,gmdate('Y-m-d H:i:s',time()-10*86400));$m=$service->movers();
 check($m['previous_ranking_run_id']===$c&&$m['window_coverage']==='full'&&$m['compared_from']===gmdate('Y-m-d\T23:59:59\Z',time()-7*86400),'movers compare with the ranking in force seven days ago');
 check(array_column($m['risers'],'fighter_id')===[(int)$ids[0]]&&array_column($m['risers'],'rank_change')===[1]&&array_column($m['fallers'],'fighter_id')===[(int)$ids[1]]&&array_column($m['fallers'],'rank_change')===[-1],'movement is measured against that older ranking');
 $runs->update($c,['data_scope_version'=>'different_scope']);$m=$service->movers();
 check($m['previous_ranking_run_id']===$a&&$m['window_coverage']==='partial','an incomparable week-old ranking falls back to the oldest comparable update in the window');
 $runs->update($c,['data_scope_version'=>$scope]);
 $ledger=\MMAF\DataEngine\Services\Operations\Schema::tables()['activations'];
 $wpdb->query($wpdb->prepare("UPDATE $ledger SET activated_at=DATE_SUB(activated_at,INTERVAL 20 DAY) WHERE ranking_run_id IN (%d,%d,%d)",$a,$b,$c));$m=$service->movers();
 check($m['previous_ranking_run_id']===$a&&$m['window_coverage']==='none'&&$m['status']==='available','without an update in the window the latest update is compared instead');
 check($service->movers('female')['status']==='unavailable','board absent from previous activation is unavailable');
}finally{Transaction::rollback();WriteGuard::$worker=false;wp_cache_flush();}
check($runs->get_active_ranking_run_id()===$original,'fixture restores the active ranking without a real activation');
