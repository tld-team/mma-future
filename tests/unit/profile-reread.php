<?php
/** The same capture read again by a newer scraper parser revision replaces the stored profile at the same timestamp. */
function wp_json_encode($value){return json_encode($value);}
require dirname(__DIR__,2).'/wp-content/plugins/mma-future-data-engine/includes/Services/DataPipeline/ProfileStore.php';
use MMAF\DataEngine\Services\DataPipeline\ProfileStore;
function check($ok,$reason){if(!$ok){fwrite(STDERR,"FAIL: $reason\n");exit(1);}echo "PASS: $reason\n";}
$stored=['source_fighter_id'=>'tapology_fighter_1','parser_version'=>'profile_dom_v4','fight_history'=>[['source_bout_id'=>'tapology_bout_1','result'=>'win','is_upcoming'=>true]],'career_history_evidence'=>['complete'=>false]];
$reread=['parser_revision'=>2,'fight_history'=>[['source_bout_id'=>'tapology_bout_1','result'=>'win','is_upcoming'=>false]],'career_history_evidence'=>['complete'=>true]]+$stored;
check(ProfileStore::rereads_same_capture($reread,json_encode($stored)),'a newer parser revision of the same capture is accepted');
check(!ProfileStore::rereads_same_capture($reread,json_encode($reread)),'the same revision with different content stays in review');
check(!ProfileStore::rereads_same_capture($stored,json_encode($reread)),'an older revision never replaces a newer reading');
$other=$reread;$other['source_fighter_id']='tapology_fighter_2';
check(!ProfileStore::rereads_same_capture($other,json_encode($stored)),'another source is never a re-read');
check(ProfileStore::parser_revision([])===1 && ProfileStore::parser_revision(['parser_revision'=>'2'])===1 && ProfileStore::parser_revision(['parser_revision'=>3])===3,'profiles without a valid revision count as revision 1');
