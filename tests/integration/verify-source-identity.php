<?php
// An event or bout first written from a fighter's career history must be completed by the
// later event card instead of blocking the whole card as an identity conflict.
require __DIR__.'/bootstrap.php';
require __DIR__.'/synthetic-fixtures.php';
set_exception_handler(function($e){fwrite(STDERR,$e->getMessage().' at '.$e->getFile().':'.$e->getLine().PHP_EOL);exit(1);});
use MMAF\DataEngine\Migrations\Schema;
use MMAF\DataEngine\Repositories\BoutSourceRepository;
use MMAF\DataEngine\Repositories\EventSourceRepository;
use MMAF\DataEngine\Services\Import\ScraperJsonImportService;
use MMAF\DataEngine\Services\RegularImport\{CareerHistory,Transaction,WriteGuard};
wp_set_current_user(1);
\MMAF\DataEngine\Migrations\MigrationRunner::run();
$t=Schema::table_names();
function check($ok,$why){if(!$ok){throw new RuntimeException($why);}echo "PASS: $why\n";}
function counts($t){global $wpdb;$out=[];foreach(['events','bouts','bout_participants','event_sources','bout_sources'] as $k){$out[$k]=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$t[$k]}");}return $out;}
const EVENT_NUMBER=901237001;
function card_bout(int $number,array $a,array $b,string $position='main_card'):array{
    $ref=fn($f)=>['name'=>$f['display_name'],'url'=>$f['source_url'],'source_fighter_id'=>$f['source_fighter_id']];
    return ['source_bout_id'=>'tapology_bout_'.$number,'source_bout_numeric_id'=>(string)$number,'bout_url'=>'https://www.tapology.com/fightcenter/bouts/'.$number.'-card','status'=>'completed','pro_am'=>'professional','card_position'=>$position,
        'result_type'=>'win_loss','winner'=>'fighter_a','result'=>['method_category'=>'decision','method_detail'=>'unanimous','round'=>3,'time'=>'5:00'],
        'fighter_a'=>$ref($a),'fighter_b'=>$ref($b),
        'flags'=>['is_completed'=>true,'is_professional'=>true,'is_amateur'=>false,'is_cancelled'=>false,'is_overturned'=>false,'is_upcoming'=>false,'is_scoring_candidate'=>true],
        'identity_hash'=>hash('sha256','card-bout|'.$number.'|'.$a['source_fighter_id'].'|'.$b['source_fighter_id'].'|'.$position),'content_hash'=>hash('sha256','card-bout-content|'.$number.'|'.$a['source_fighter_id'].'|'.$b['source_fighter_id'])];
}
function card(string $date,string $name,array $bouts):string{
    return wp_json_encode(['schema_version'=>'scraper_results_v0_5','source'=>'tapology','events'=>[[
        'source_event_id'=>'tapology_event_'.EVENT_NUMBER,'source_event_numeric_id'=>(string)EVENT_NUMBER,'event_url'=>'https://www.tapology.com/fightcenter/events/'.EVENT_NUMBER.'-card',
        'event_name'=>$name,'promotion_name'=>'Synthetic Promotion','event_date'=>$date,
        'identity_hash'=>hash('sha256','card|'.$name.'|'.$date),'content_hash'=>hash('sha256','card-content|'.$name.'|'.$date.'|'.count($bouts)),'bouts'=>$bouts]]]);
}
function items(int $run):array{global $wpdb,$t;return $wpdb->get_results($wpdb->prepare("SELECT item_type,source_id,status,action FROM {$t['source_import_items']} WHERE import_run_id=%d AND item_type IN ('event','bout')",$run),ARRAY_A);}
function item(array $items,string $source):array{foreach($items as $i){if($i['source_id']===$source){return $i;}}throw new RuntimeException('No import item for '.$source);}
$baseline=counts($t);
WriteGuard::$worker=true;Transaction::begin();
try{
    $a=fixture_fighter(901237010,'Synthetic card A',['is_public'=>1]);$b=fixture_fighter(901237011,'Synthetic card B',['is_public'=>1]);$c=fixture_fighter(901237012,'Synthetic card C',['is_public'=>1]);
    $a+=['scraped_at'=>'2026-10-10T10:00:00Z','source_status'=>'success','expected_record'=>['wins'=>1,'losses'=>0,'draws'=>0,'nc'=>0],'history_scope'=>'professional_mma','history_scope_verified'=>true,'history_exhausted'=>true];
    $a['rows']=[fixture_fight(901237020,$b,'win',['source_event_id'=>'tapology_event_'.EVENT_NUMBER,'event_url'=>'https://www.tapology.com/fightcenter/events/'.EVENT_NUMBER.'-card','event_name'=>'Career label','fight_date'=>'2026-10-05'])];
    (new CareerHistory())->process($a,0,1,true);
    $eventSource=(new EventSourceRepository())->find_by_source('tapology','tapology_event_'.EVENT_NUMBER);
    $careerBout=(new BoutSourceRepository())->find_by_source('tapology','tapology_bout_901237020');
    check($eventSource && $eventSource['identity_hash']===hash('sha256','tapology|tapology_event_'.EVENT_NUMBER) && $careerBout,'career history writes the event and bout with source-ID-only identities');
    $eventId=(int)$eventSource['event_id'];$boutId=(int)$careerBout['bout_id'];

    // A different date for the same source ID is still a real conflict.
    $before=counts($t);
    $wrongDate=(new ScraperJsonImportService())->import_json_string(card('2026-10-06','Synthetic Card 1: A vs B',[card_bout(901237020,$a,$b),card_bout(901237021,$c,$b)]),1);
    $wrongItems=items((int)$wrongDate['summary']['import_run_id']);
    check(item($wrongItems,'tapology_event_'.EVENT_NUMBER)['status']==='conflict' && item($wrongItems,'tapology_bout_901237021')['action']==='unresolved_event' && counts($t)===$before,'a card with another date for the same event ID stays in review and writes nothing');

    // The same event on the same date: the card completes the career-history event.
    $json=card('2026-10-05','Synthetic Card 1: A vs B',[card_bout(901237020,$a,$b),card_bout(901237021,$c,$b,'prelim')]);
    $run=(new ScraperJsonImportService())->import_json_string($json,1);$runItems=items((int)$run['summary']['import_run_id']);
    $event=item($runItems,'tapology_event_'.EVENT_NUMBER);$known=item($runItems,'tapology_bout_901237020');$added=item($runItems,'tapology_bout_901237021');
    check($event['status']==='updated' && (int)$run['summary']['item_failures']===0,'the card is accepted as an update of the career-history event');
    check(in_array($known['status'],['updated','no_change'],true) && (int)(new BoutSourceRepository())->find_by_source('tapology','tapology_bout_901237020')['bout_id']===$boutId,'the bout known from the career is updated in place, not duplicated');
    $newBout=(new BoutSourceRepository())->find_by_source('tapology','tapology_bout_901237021');
    check($added['status']==='created' && $newBout && (int)$wpdb->get_var($wpdb->prepare("SELECT event_id FROM {$t['bouts']} WHERE id=%d",$newBout['bout_id']))===$eventId,'the other bouts on the card are written to the same event');
    $after=(new EventSourceRepository())->find_by_source('tapology','tapology_event_'.EVENT_NUMBER);
    check($after['identity_hash']===hash('sha256','card|Synthetic Card 1: A vs B|2026-10-05') && (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t['events']} WHERE id=%d AND deleted_soft=0",$eventId))===1,'the event source takes the card identity, so later imports match exactly');

    // Repeating the same card changes nothing.
    $once=counts($t);$repeat=(new ScraperJsonImportService())->import_json_string($json,1);$repeatItems=items((int)$repeat['summary']['import_run_id']);
    check(counts($t)===$once && !array_filter($repeatItems,fn($i)=>in_array($i['status'],['conflict','needs_review','failed'],true)),'a repeated card import is clean and adds no rows');

    // A renamed event (a subtitle added later) on the same date is the same event.
    $renamed=(new ScraperJsonImportService())->import_json_string(card('2026-10-05','Synthetic Card 1: A vs B 2',[card_bout(901237020,$a,$b),card_bout(901237021,$c,$b,'prelim')]),1);
    check(item(items((int)$renamed['summary']['import_run_id']),'tapology_event_'.EVENT_NUMBER)['status']==='updated' && counts($t)===$once,'a renamed event on the same date updates without review');

    // The same bout ID with different participants stays a reviewable conflict.
    $participantsBefore=$wpdb->get_col($wpdb->prepare("SELECT fighter_id FROM {$t['bout_participants']} WHERE bout_id=%d ORDER BY fighter_id",$boutId));
    $recycled=(new ScraperJsonImportService())->import_json_string(card('2026-10-05','Synthetic Card 1: A vs B 2',[card_bout(901237020,$a,$c),card_bout(901237021,$c,$b,'prelim')]),1);
    $recycledItem=item(items((int)$recycled['summary']['import_run_id']),'tapology_bout_901237020');
    check($recycledItem['status']==='needs_review' && $recycledItem['action']==='source_identity_conflict','a recycled bout ID with another participant stays in review');
    check($participantsBefore===$wpdb->get_col($wpdb->prepare("SELECT fighter_id FROM {$t['bout_participants']} WHERE bout_id=%d ORDER BY fighter_id",$boutId)),'the conflict never replaces canonical participants');
}finally{Transaction::rollback();WriteGuard::$worker=false;wp_cache_flush();}
check(counts($t)===$baseline,'all synthetic writes roll back');
