<?php
/** Which stored-profile bouts are "other sports" for the admin review. */
define('ABSPATH',__DIR__);
function wp_json_encode($value,$flags=0){return json_encode($value,$flags);}
require dirname(__DIR__,2).'/wp-content/plugins/mma-future-data-engine/includes/Services/OtherSports.php';
use MMAF\DataEngine\Services\OtherSports;
function check($ok,$reason){if(!$ok){fwrite(STDERR,"FAIL: $reason\n");exit(1);}echo "PASS: $reason\n";}
$row=static fn(array $v)=>$v+['discipline'=>'mma','source_sport'=>'mma','source_division'=>'pro','result'=>'win','fight_date'=>'2025-01-01','event_name'=>'Fixture','is_cancelled'=>false,'is_upcoming'=>false];
$profile=['fight_history'=>[
    $row([]),
    $row(['source_division'=>'amateur','is_amateur'=>true]),
    $row(['discipline'=>'other','source_sport'=>'boxing','result'=>'loss']),
    $row(['discipline'=>'other','source_sport'=>'kickboxing','source_division'=>'amateur','is_amateur'=>true]),
    $row(['discipline'=>'other','source_sport'=>'grappling','result'=>'cancelled','is_cancelled'=>true]),
    $row(['discipline'=>'other','source_sport'=>'muay','result'=>null,'is_upcoming'=>true]),
    $row(['discipline'=>'other','source_sport'=>null,'result'=>'draw']),
]];
$bouts=OtherSports::bouts($profile);
check(count($bouts)===3,'professional and amateur MMA never count; completed bouts in other sports do');
check(OtherSports::sports($bouts)===['boxing'=>1,'kickboxing'=>1,'other'=>1],'bouts are counted per sport');
check(!empty($bouts[1]['amateur']),'an amateur bout in another sport counts and is marked amateur');
check(OtherSports::bouts(['fight_history'=>[$row([])]])===[],'an MMA-only career needs no review');
check(OtherSports::key(42)==='other_sports_review:fighter:42','the decision key is stable per fighter');
