<?php
/** A re-read capture whose only change is settled hidden non-MMA cards replaces the stored profile at the same timestamp. */
function wp_json_encode($value){return json_encode($value);}
require dirname(__DIR__,2).'/wp-content/plugins/mma-future-data-engine/includes/Services/DataPipeline/ProfileStore.php';
use MMAF\DataEngine\Services\DataPipeline\ProfileStore;
function check($ok,$reason){if(!$ok){fwrite(STDERR,"FAIL: $reason\n");exit(1);}echo "PASS: $reason\n";}
$stable=static function($value)use(&$stable){if(!is_array($value)){return $value;}if(!array_is_list($value)){ksort($value);}foreach($value as &$item){$item=$stable($item);}unset($item);return $value;};
$hash=static fn(array $content)=>hash('sha256',json_encode($stable($content)));
$loading=['contract_version'=>1,'hidden_cards'=>2,'load_complete'=>false,'navigation_exhausted'=>false];
$stored=['source_fighter_id'=>'tapology_fighter_1','display_name'=>'Fixture','history_exhausted'=>false,'fight_history'=>[['source_bout_id'=>'tapology_bout_1','result'=>'win']],
    'period_evidence'=>['history_exhausted'=>false],'career_history_evidence'=>['complete'=>false,'loading'=>$loading]];
$settled=array_replace($stored,['history_exhausted'=>true,'period_evidence'=>['history_exhausted'=>true],
    'career_history_evidence'=>['complete'=>true,'loading'=>['hidden_cards_all'=>2,'hidden_cards'=>0,'hidden_cards_other_sports'=>2,'load_complete'=>true,'navigation_exhausted'=>true]+$loading]]);
check(ProfileStore::settles_only_hidden_cards($settled,$hash($stored),json_encode($stored)),'only settled loading evidence differs: accepted');
$changed=$settled;$changed['fight_history'][0]['result']='loss';
check(!ProfileStore::settles_only_hidden_cards($changed,$hash($stored),json_encode($stored)),'a different fight row at the same timestamp stays in review');
$unmarked=$settled;unset($unmarked['career_history_evidence']['loading']['hidden_cards_all']);
check(!ProfileStore::settles_only_hidden_cards($unmarked,$hash($stored),json_encode($stored)),'evidence without the settlement marker stays in review');
$mma=$settled;$mma['career_history_evidence']['loading']['hidden_cards']=1;
check(!ProfileStore::settles_only_hidden_cards($mma,$hash($stored),json_encode($stored)),'a hidden professional MMA card is never settled');
check(!ProfileStore::settles_only_hidden_cards($settled,$hash($settled),json_encode($settled)),'an already settled profile is not settled again');
