<?php
function remove_accents(string $value): string {return strtr($value,['Ž'=>'Z','ž'=>'z','ć'=>'c','č'=>'c','š'=>'s','đ'=>'d','Ć'=>'C']);}
function wp_json_encode($value,int $flags=0): string {return json_encode($value,$flags|JSON_THROW_ON_ERROR);}
function get_option(string $key,$default=null){return $GLOBALS['ufc_test_options'][$key]??$default;}
require __DIR__.'/../../wp-content/plugins/mma-future-data-engine/includes/Services/UfcMatcher.php';
require __DIR__.'/../../wp-content/plugins/mma-future-data-engine/includes/Services/UfcSigningService.php';
require __DIR__.'/../../wp-content/plugins/mma-future-data-engine/includes/Services/RegularImport/Package.php';
use MMAF\DataEngine\Services\UfcMatcher;
use MMAF\DataEngine\Services\UfcSigningService;
function expect_match(bool $condition,string $label): void {if(!$condition){throw new RuntimeException($label);}echo "PASS: $label\n";}
$fighters=[
    ['id'=>1,'display_name'=>'Aleksandar Jovanović','date_of_birth'=>'1995-01-02','gender'=>'male','weight_class'=>'Lightweight','in_ufc'=>0],
    ['id'=>2,'display_name'=>'Aleksandar Jovanović','date_of_birth'=>'1994-01-02','gender'=>'female','weight_class'=>'Welterweight','in_ufc'=>0],
    ['id'=>3,'display_name'=>'Marko Petrović','date_of_birth'=>'1991-02-03','gender'=>'male','in_ufc'=>0],
    ['id'=>4,'display_name'=>'Old Fighter','date_of_birth'=>'1991-02-03','deleted_soft'=>1],
];
$index=UfcMatcher::build_index($fighters,[['fighter_id'=>3,'alias'=>'Marcus Petrovic']]);
$same=UfcMatcher::match(['source_key'=>'one','display_name'=>'Aleksandar Jovanović','date_of_birth'=>'1995-01-02','gender'=>'male'],$index);
expect_match(count($same)===2 && $same[0]['fighter_id']===1 && $same[0]['reason']==='name_and_date_of_birth' && $same[1]['fighter_id']===2 && count($same[1]['conflicts'])>=2,'homonyms remain separate with DOB and gender conflicts');
expect_match(!$same[0]['conflicts'] && UfcMatcher::tier($same[0]['reason'],$same[0]['conflicts'])==='confirm','a roster DOB held by only one of two namesakes confirms that one');
expect_match(in_array('multiple_name_matches',array_column($same[1]['conflicts'],'type'),true),'the other namesake keeps the multiple-match conflict');
$noDob=UfcMatcher::match(['source_key'=>'one-no-dob','display_name'=>'Aleksandar Jovanović'],$index);
expect_match(count($noDob)===2 && UfcMatcher::tier($noDob[0]['reason'],$noDob[0]['conflicts'])==='manual' && in_array('multiple_name_matches',array_column($noDob[0]['conflicts'],'type'),true),'namesakes without a roster DOB stay manual');
$twins=UfcMatcher::build_index([
    ['id'=>21,'display_name'=>'Ivan Ilić','date_of_birth'=>'1996-03-04','in_ufc'=>0],
    ['id'=>22,'display_name'=>'Ivan Ilić','date_of_birth'=>'1996-03-04','in_ufc'=>0],
],[]);
$twinMatches=UfcMatcher::match(['source_key'=>'twins','display_name'=>'Ivan Ilic','date_of_birth'=>'1996-03-04'],$twins);
expect_match(count($twinMatches)===2 && !array_filter($twinMatches,static fn($row)=>UfcMatcher::tier($row['reason'],$row['conflicts'])!=='manual'),'two namesakes with the same DOB stay manual');
// Real case: the roster lists the nickname, the site the full first name, same DOB.
$ewert=UfcMatcher::build_index([['id'=>31,'display_name'=>'Christopher Ewert','date_of_birth'=>'1993-09-06','gender'=>'male','in_ufc'=>0]],[]);
$chris=UfcMatcher::match(['source_key'=>'chris-ewert','display_name'=>'Chris Ewert','date_of_birth'=>'1993-09-06','roster_status'=>'current'],$ewert);
expect_match(count($chris)===1 && $chris[0]['reason']==='name_and_date_of_birth' && UfcMatcher::tier($chris[0]['reason'],$chris[0]['conflicts'])==='confirm','nickname variant (Chris / Christopher Ewert) with the same DOB is confirmed');
$chrisNoDob=UfcMatcher::match(['source_key'=>'chris-ewert-2','display_name'=>'Chris Ewert'],$ewert);
expect_match(count($chrisNoDob)===1 && $chrisNoDob[0]['reason']==='name_variant' && UfcMatcher::tier($chrisNoDob[0]['reason'],$chrisNoDob[0]['conflicts'])==='manual','nickname variant without a DOB stays manual');
$chrisOther=UfcMatcher::match(['source_key'=>'chris-ewert-3','display_name'=>'Chris Ewert','date_of_birth'=>'1990-01-01'],$ewert);
expect_match(UfcMatcher::tier($chrisOther[0]['reason'],$chrisOther[0]['conflicts'])==='reject','nickname variant born years apart is still rejected');
$aliasIndex=UfcMatcher::build_index([['id'=>41,'display_name'=>'Mohammed Usman','date_of_birth'=>'1989-04-16','in_ufc'=>0]],[['fighter_id'=>41,'alias'=>'Mokhtar Usman']]);
$aliasVariant=UfcMatcher::match(['source_key'=>'m-usman','display_name'=>'M. Usman','date_of_birth'=>'1989-04-16'],$aliasIndex);
expect_match(count($aliasVariant)===1 && $aliasVariant[0]['reason']==='name_and_date_of_birth' && !$aliasVariant[0]['conflicts'],'initial variant with the same DOB is confirmed');
expect_match(UfcMatcher::VERSION==='3','matcher version 3 re-compares stored candidates');
$weight=UfcMatcher::match(['source_key'=>'weight','display_name'=>'Aleksandar Jovanović','weight_class'=>'Welterweight'],$index);
expect_match(($weight[0]['signals'][0]['type']??'')==='weight_class_changed','weight class change stays an auxiliary signal');
$initial=UfcMatcher::match(['source_key'=>'two','display_name'=>'A Jovanovic','date_of_birth'=>'1995-01-02'],$index);
expect_match(count($initial)>=1 && $initial[0]['fighter_id']===1,'controlled initial and accent variant matches');
if(function_exists('transliterator_transliterate')){$cyrillic=UfcMatcher::match(['source_key'=>'cyrillic','display_name'=>'Марко Петровић','date_of_birth'=>'1991-02-03'],$index);expect_match(count($cyrillic)===1 && $cyrillic[0]['fighter_id']===3,'Cyrillic transliteration matches Latin identity');}
$alias=UfcMatcher::match(['source_key'=>'three','display_name'=>'Marcus Petrovic','date_of_birth'=>'1991-02-03'],$index);
expect_match(count($alias)===1 && $alias[0]['fighter_id']===3,'alias matches');
$fuzzy=UfcMatcher::match(['source_key'=>'four','display_name'=>'Marko Petrovicc','date_of_birth'=>'1991-02-03'],$index);
expect_match(count($fuzzy)===1 && $fuzzy[0]['reason']==='similar_name_and_date_of_birth','small typo only matches with full DOB');
expect_match(!UfcMatcher::match(['source_key'=>'five','display_name'=>'Marko Petrovicc'],$index),'fuzzy name without DOB does not match');
$negative=UfcMatcher::build_index($fighters,[],[['source_key'=>'six','fighter_id'=>1,'status'=>'different']]);
expect_match(!array_filter(UfcMatcher::match(['source_key'=>'six','display_name'=>'Aleksandar Jovanović'],$negative),static fn($row)=>$row['fighter_id']===1),'negative identity link persists');
$row=['source_key'=>'one','display_name'=>'Test','roster_status'=>'log_only','events'=>[['date'=>'2026-10-25','action'=>'added','text'=>'Signed']]];
$hash=UfcSigningService::evidence_hash($row);$row['observed_at']='2026-10-26';$row['last_run_id']='next';
expect_match($hash===UfcSigningService::evidence_hash($row),'fetch time and run ID do not reopen a decision');
$row['events'][0]['text']='Signed officially';expect_match($hash!==UfcSigningService::evidence_hash($row),'material evidence change changes fingerprint');
$base=['schema_version'=>'mmaf_ufc_roster_v2','source'=>'roster.watch','run_id'=>'unit-v2','scraped_at'=>gmdate('c'),'source_urls'=>['current'=>'https://www.roster.watch/','former'=>'https://www.roster.watch/former.html','log'=>'https://www.roster.watch/log.html'],'counts'=>['current'=>1,'former'=>1,'log_events'=>1,'fighters'=>2],'fighters'=>[
    ['source_key'=>'current','display_name'=>'One Fighter','source_url'=>'https://www.roster.watch/','roster_status'=>'current','events'=>[]],
    ['source_key'=>'former','display_name'=>'Other Fighter','source_url'=>'https://www.roster.watch/former.html','roster_status'=>'former','events'=>[['date'=>'2026-10-25','action'=>'removed','text'=>'Removed','source_url'=>'https://www.roster.watch/log.html']]],
]];
$base['content_sha256']=hash('sha256',wp_json_encode($base,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
$service=(new ReflectionClass(UfcSigningService::class))->newInstanceWithoutConstructor();
expect_match(count($service->validate_document($base)['fighters'])===2,'v2 document validates with checksum and event source');
$tampered=$base;$tampered['fighters'][0]['display_name']='Changed';$bad=false;try{$service->validate_document($tampered);}catch(RuntimeException $error){$bad=true;}expect_match($bad,'content checksum rejects tampering');
$old=$base;$old['schema_version']='mmaf_ufc_roster_v1';$old['fighters'][1]['source_cells']=[];unset($old['fighters'][1]['events'][0]['source_url']);unset($old['content_sha256']);$old['content_sha256']=hash('sha256',wp_json_encode($old,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
expect_match($service->validate_document($old)['fighters'][1]['roster_status']==='log_only','v1 log-only evidence is adapted after checksum verification');
$package=new MMAF\DataEngine\Services\RegularImport\Package();$freshness=new ReflectionMethod($package,'ufc_warning');$freshness->setAccessible(true);
expect_match($freshness->invoke($package,$base)===null,'fresh standalone UFC evidence passes');
$stale=$base;$stale['scraped_at']=gmdate('c',time()-49*3600);expect_match($freshness->invoke($package,$stale)!==null,'snapshot older than 48 hours is rejected');
$GLOBALS['ufc_test_options']['mmaf_ufc_roster_last_import']=['scraped_at'=>gmdate('c',time()+60)];expect_match($freshness->invoke($package,$base)!==null,'older snapshot cannot overwrite a newer import');

// Automatic decision tiers.
expect_match(UfcMatcher::tier('name_and_date_of_birth',[])==='confirm','name + exact DOB without conflict is confirmed automatically');
expect_match(UfcMatcher::tier('similar_name_and_date_of_birth',[])==='confirm','transliterated name + exact DOB is confirmed automatically');
expect_match(UfcMatcher::tier('verified_link',[])==='confirm','an earlier verified identity link is confirmed automatically');
expect_match(UfcMatcher::tier('canonical_name',[])==='manual','name without a DOB stays manual');
expect_match(UfcMatcher::tier('name_and_date_of_birth',[['type'=>'multiple_name_matches','count'=>2]])==='manual','several fighters with one name stay manual');
expect_match(UfcMatcher::tier('name_and_date_of_birth',[['type'=>'gender','source'=>'male','fighter'=>'female']])==='manual','gender conflict stays manual');
expect_match(UfcMatcher::tier('name_variant',[['type'=>'date_of_birth','source'=>'1983-08-02','fighter'=>'1985-04-16'],['type'=>'multiple_name_matches','count'=>2]])==='reject','namesake born two years apart is rejected');
expect_match(UfcMatcher::tier('canonical_name',[['type'=>'date_of_birth','source'=>'1994-05-16','fighter'=>'1995-05-16']])==='manual','one-year DOB difference may be a typo and stays manual');
expect_match(UfcMatcher::tier('verified_link',[['type'=>'date_of_birth','source'=>'1980-01-01','fighter'=>'1990-01-01']])==='manual','verified link is never auto-rejected');
expect_match(UfcMatcher::tier('canonical_name',[['type'=>'date_of_birth','source'=>'','fighter'=>'1990-01-01']])==='manual','missing DOB is not a rejection');

// UFC cards in a fighter's own history.
foreach(['UFC 300: Pereira vs. Hill','UFC Fight Night','UFC Fight Night 245: Moreno vs. Albazi','UFC on ESPN 54','UFC on FOX 30','UFC on ESPN+ 12','UFC Vegas 90','UFC: Resolution'] as $name){expect_match(UfcMatcher::is_ufc_event($name),"UFC card: $name");}
foreach(['Road to UFC: Japan','Dana White\'s Contender Series 2026','Contender Series 2026','UFC Fight Pass Invitational 6','LFA 247: Breno vs. Torres','PFL New York','Super RIZIN 5','UFCX Amateur'] as $name){expect_match(!UfcMatcher::is_ufc_event($name),"not a UFC roster card: $name");}
$row=['event_name'=>'UFC Fight Night','fight_date'=>'2025-03-15','event_url'=>'https://www.tapology.com/fightcenter/events/120489-ufc-fight-night','source_event_id'=>'tapology_event_120489','opponent_name'=>'Su Young You','result'=>'loss','discipline'=>'mma','source_sport'=>'mma','is_professional'=>true,'is_cancelled'=>false,'is_upcoming'=>false];
$profile=['status'=>'success','fight_history'=>[
    $row,
    ['event_name'=>'LFA 200','fight_date'=>'2024-01-01','result'=>'win','source_sport'=>'mma','is_professional'=>true],
    array_merge($row,['event_name'=>'UFC 320','fight_date'=>'2026-11-01','result'=>'','is_upcoming'=>true]),
    array_merge($row,['event_name'=>'UFC 310','fight_date'=>'2025-12-01','is_cancelled'=>true]),
    array_merge($row,['event_name'=>'UFC Fight Pass Invitational 4','source_sport'=>'grappling']),
    array_merge($row,['event_name'=>'UFC 299','is_professional'=>false]),
]];
$bouts=UfcMatcher::career_ufc_bouts($profile);
expect_match(count($bouts)===1 && $bouts[0]['source_event_id']==='tapology_event_120489','only completed professional MMA bouts on UFC cards count as career evidence');
expect_match(!UfcMatcher::career_ufc_bouts(['status'=>'error','fight_history'=>[$row]]),'failed profile gives no career evidence');
