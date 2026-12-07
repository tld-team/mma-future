<?php
namespace MMAF\DataEngine\Services\Operations;

use MMAF\DataEngine\Migrations\Schema as Canonical;
use MMAF\DataEngine\Services\UfcMatcher;

/**
 * Events inside the scraping window that the site does not hold with a full results card.
 *
 * Every fighter must reach the site through the regular event scrape. When an event card
 * was never scraped, its participants are missing (or known only as somebody's opponent),
 * so an important fighter can stay invisible. Two signals find such events:
 *  - career_only: the event exists only because a fighter's career history mentioned it
 *    (status 'valid', no promotion) — the card itself was never fetched;
 *  - not_in_database: a stored fighter profile lists a professional bout on an event the
 *    site does not have at all.
 * UFC cards, Road to UFC and Contender Series are out of scope and never reported.
 */
final class CoverageGaps {
    /** Start of the scoring period; the scrape window starts here (FormulaV17::PERIOD_START). */
    public static function default_from(): string {
        return \MMAF\DataEngine\Services\Formula\FormulaV17::PERIOD_START;
    }

    public static function out_of_scope(string $event_name): bool {
        return UfcMatcher::is_ufc_event($event_name) || (bool)preg_match('/\bRoad to UFC\b|Contender Series/i',$event_name);
    }

    /** Career-only events in the window. Cheap enough for admin pages. */
    public function career_only(string $from,int $limit=0): array {
        global $wpdb;$t=Canonical::table_names();
        $sql=$wpdb->prepare("SELECT e.id event_id,e.event_name,e.event_date,s.source_event_id,s.source_url,(SELECT COUNT(*) FROM {$t['bouts']} b WHERE b.event_id=e.id AND b.deleted_soft=0) known_bouts FROM {$t['events']} e LEFT JOIN {$t['event_sources']} s ON s.event_id=e.id AND s.source_type='tapology' WHERE e.deleted_soft=0 AND e.status='valid' AND COALESCE(e.promotion_name,'')='' AND e.event_date>=%s AND e.event_date<=UTC_DATE() ORDER BY e.event_date DESC,e.id DESC",$from).($limit>0?' LIMIT '.(int)$limit:'');
        $out=[];
        foreach($wpdb->get_results($sql,ARRAY_A)?:[] as $row){
            if(self::out_of_scope((string)$row['event_name'])){continue;}
            $out[]=['source_event_id'=>$row['source_event_id'],'event_url'=>$row['source_url'],'event_name'=>$row['event_name'],'event_date'=>$row['event_date'],'reason'=>'career_only','event_id'=>(int)$row['event_id'],'known_bouts'=>(int)$row['known_bouts']];
        }
        return $out;
    }

    public function career_only_count(string $from): int {
        return count($this->career_only($from));
    }

    /** Events named in stored fighter profiles that the site does not have. Reads every stored profile; CLI use. */
    public function referenced_missing(string $from): array {
        global $wpdb;$t=Canonical::table_names();$profiles=\MMAF\DataEngine\Services\DataPipeline\Schema::tables()['profiles'];
        $known=array_flip($wpdb->get_col("SELECT source_event_id FROM {$t['event_sources']} WHERE source_type='tapology'")?:[]);
        $today=gmdate('Y-m-d');$found=[];$cursor=0;
        do{
            $rows=$wpdb->get_results($wpdb->prepare("SELECT id,source_fighter_id,fighter_id,payload_json FROM $profiles WHERE id>%d AND payload_json IS NOT NULL ORDER BY id LIMIT 100",$cursor),ARRAY_A)?:[];
            foreach($rows as $snapshot){
                $cursor=(int)$snapshot['id'];$profile=json_decode((string)$snapshot['payload_json'],true);if(!is_array($profile)){continue;}
                foreach((array)($profile['fight_history']??[]) as $fight){
                    if(!is_array($fight)){continue;}
                    $date=(string)($fight['fight_date']??$fight['event_date']??'');$sid=(string)($fight['source_event_id']??'');$name=(string)($fight['event_name']??'');
                    if(!$sid || $date<$from || $date>$today || isset($known[$sid]) || self::out_of_scope($name)){continue;}
                    if(($fight['is_professional']??false)!==true || strtolower((string)($fight['source_sport']??$fight['discipline']??''))!=='mma' || !empty($fight['is_cancelled']) || !empty($fight['is_upcoming'])){continue;}
                    if(!in_array((string)($fight['result']??''),['win','loss','draw','no_contest'],true)){continue;}
                    $found[$sid]??=['source_event_id'=>$sid,'event_url'=>(string)($fight['event_url']??''),'event_name'=>$name,'event_date'=>$date,'reason'=>'not_in_database','fighters'=>[]];
                    $found[$sid]['fighters'][(string)($profile['display_name']??$snapshot['source_fighter_id'])]=true;
                }
            }
        }while(count($rows)===100);
        foreach($found as &$item){$item['fighters']=array_keys($item['fighters']);}unset($item);
        uasort($found,static fn($a,$b)=>strcmp($b['event_date'],$a['event_date']));
        return array_values($found);
    }

    /** Source event IDs the site holds with a full card, for the scraper's --known-events-file. */
    public function known(string $from): array {
        global $wpdb;$t=Canonical::table_names();
        return $wpdb->get_col($wpdb->prepare("SELECT DISTINCT s.source_event_id FROM {$t['event_sources']} s JOIN {$t['events']} e ON e.id=s.event_id WHERE s.source_type='tapology' AND e.deleted_soft=0 AND e.status='completed' AND e.event_date>=%s ORDER BY s.source_event_id",$from))?:[];
    }

    public function report(string $from,bool $profiles=true): array {
        $career=$this->career_only($from);$missing=$profiles?$this->referenced_missing($from):[];
        $gaps=array_merge($missing,$career);
        $months=[];foreach($gaps as $gap){$month=substr((string)$gap['event_date'],0,7);$months[$month]=($months[$month]??0)+1;}krsort($months);
        return ['from'=>$from,'generated_at'=>gmdate('c'),'counts'=>['not_in_database'=>count($missing),'career_only'=>count($career),'total'=>count($gaps)],'by_month'=>$months,'events'=>$gaps,'control'=>$this->priority_control()];
    }

    /**
     * The client's list of important fighters the scraper once missed. Used only as a control:
     * how many of them now reached the site through the regular pipeline. Never a scrape source.
     */
    public function priority_control(): array {
        global $wpdb;$t=Canonical::table_names();$registry=\MMAF\DataEngine\Services\Priorities\Schema::table();
        if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$registry))!==$registry){return ['available'=>false];}
        $names=$wpdb->get_results("SELECT id,client_name,fighter_id FROM $registry WHERE is_active=1",ARRAY_A)?:[];
        $out=['available'=>true,'total'=>count($names),'full_profile'=>0,'opponent_only'=>0,'not_found'=>0,'not_found_names'=>[]];
        $store=new \MMAF\DataEngine\Services\DataPipeline\ProfileStore();
        foreach($names as $row){
            $ids=$row['fighter_id']?[(int)$row['fighter_id']]:array_map('intval',$wpdb->get_col($wpdb->prepare("SELECT id FROM {$t['fighters']} WHERE deleted_soft=0 AND (normalized_name=%s OR id IN (SELECT fighter_id FROM {$t['fighter_aliases']} WHERE normalized_alias=%s)) LIMIT 3",\MMAF\DataEngine\Support\Sanitizer::normalize_name((string)$row['client_name']),\MMAF\DataEngine\Support\Sanitizer::normalize_name((string)$row['client_name']))));
            if(!$ids){++$out['not_found'];if(count($out['not_found_names'])<200){$out['not_found_names'][]=(string)$row['client_name'];}continue;}
            $profiled=false;foreach($ids as $id){if($store->for_fighter($id)){$profiled=true;break;}}
            ++$out[$profiled?'full_profile':'opponent_only'];
        }
        return $out;
    }
}
