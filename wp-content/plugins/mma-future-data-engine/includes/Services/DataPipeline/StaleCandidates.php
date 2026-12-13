<?php
namespace MMAF\DataEngine\Services\DataPipeline;

use MMAF\DataEngine\Migrations\Schema as Canonical;

/**
 * Tapology profiles the ranking still owes, and nothing else. A fighter is listed only when
 *  - the ranking rules can still admit them on the data the site has: normally tracked, not UFC,
 *    not over the age limit when the age is known, at most 30 professional fights, within the
 *    loss limit for their wins, at least one win or loss, a fight since the period start; and
 *  - a fresh scrape changes something: the site has no stored profile, knows a fight newer than
 *    the profile, or the stored profile has no versioned whole-career evidence because it was read
 *    by an older parser or its history did not fully load. A profile whose whole history loaded but
 *    whose Tapology record disagrees with its own fight list is not listed: the same page gives the
 *    same answer.
 * Age alone never puts a profile here (Formula v2.1): without a new fight nothing changed on the
 * source, and a new fight brings the profile in with the regular event scrape anyway. A fighter
 * without a date of birth is listed too, after those with one: the career and gender evidence are
 * owed either way, and a date of birth comes with them when Tapology lists one.
 *
 * Every owed fighter, whatever the reason, is listed only when their net wins (wins minus losses)
 * reach a threshold, default 3: the top 500 of the ranking holds no one below it (ranking #61: nobody
 * with net wins of 2 or fewer ranks above 625), and every profile fetch is slow attended work. A
 * fighter on the current ranking is always listed: their place depends on the profile. Without a
 * stored profile the record is the one the source labelled on their latest bout plus its result
 * (BoutRecords); it also re-checks the loss limit and the 30-fight cap. Otherwise the record the
 * source stated stands, and without one the results the site holds. The list is ordered by net wins
 * inside the same tier, age and score.
 *
 * This export is the only source of backlog profile fetches: the scraper adds a never-scraped
 * fighter on its own only when they fought on an event of the current cycle.
 *
 * Exported as mmaf_source_enrichment_v1; the operator's prepare_fighters.py appends it after the
 * regular event-driven queue from data/latest/source_enrichment_queue.json.
 */
final class StaleCandidates {
    /** Order of the list; a lower tier is closer to (or already on) the ranking. */
    /** Scraper parser revision from which a fully loaded, still disagreeing career is final (profile_reread.py). */
    public const SETTLED_PARSER_REVISION=2;
    public const TIERS=[0=>'ranked',1=>'awaiting_approval',2=>'approved_unranked',3=>'other'];
    /** Default net-wins threshold for every owed fighter not on the ranking; null lists them all. */
    public const MIN_NET_WINS=3;

    public function items(int $limit=0,?int $min_net_wins=self::MIN_NET_WINS): array {
        global $wpdb;$t=Canonical::table_names();$profiles=Schema::tables()['profiles'];
        $period=\MMAF\DataEngine\Services\Formula\FormulaV17::PERIOD_START;
        $readiness=\MMAF\DataEngine\Services\Operations\Schema::tables()['readiness'];
        $scoring=\MMAF\DataEngine\Services\Scoring\Schema::tables();
        $eligibility=\MMAF\DataEngine\Services\Formula\FormulaRegistry::current_config()['eligibility'];
        $max_age=(int)$eligibility['max_age'];$max_fights=(int)$eligibility['max_pro_fights_count'];
        $loss_limit='CASE';
        $limits=$eligibility['loss_limit_by_wins'];krsort($limits,SORT_NUMERIC);
        foreach($limits as $wins=>$losses){$loss_limit.=' WHEN w>='.(int)$wins.' THEN '.(int)$losses;}
        $loss_limit.=' ELSE 1000 END';
        $run=(int)((new \MMAF\DataEngine\Repositories\RankingRunRepository())->get_active_ranking_run_id()??0);
        $registry=\MMAF\DataEngine\Services\Priorities\Schema::table();
        // The client's list of once-missed fighters only moves them up inside their tier; it is never a source.
        $client=$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$registry))===$registry
            ?"EXISTS (SELECT 1 FROM $registry pt WHERE pt.fighter_id=f.id AND pt.is_active=1)":'0';
        // The professional record from the latest Tapology observation (a protected correction wins);
        // without one, the results the site holds.
        $record="SELECT c.fighter_id,c.record_json FROM {$scoring['career']} c JOIN (
                    SELECT fighter_id,CAST(SUBSTRING_INDEX(GROUP_CONCAT(id ORDER BY protected DESC,id DESC),',',1) AS UNSIGNED) id
                    FROM {$scoring['career']} WHERE record_json IS NOT NULL GROUP BY fighter_id) latest ON latest.id=c.id";
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT * FROM (
               SELECT f.id,f.display_name,p.id snapshot_id,COALESCE(p.source_fighter_id,fs.source_fighter_id) source_fighter_id,
                      COALESCE(p.source_url,fs.source_url) source_url,p.source_fetched_at,
                      MAX((f.date_of_birth IS NOT NULL AND f.date_of_birth<>'0000-00-00') OR COALESCE(f.birth_year,0)>0) age_known,
                      MAX(e.event_date) last_fight_date,MAX($client) client_priority,
                      MAX(COALESCE(a.total_score,CAST(JSON_UNQUOTE(JSON_EXTRACT(a.assessment_json,'$.known_points')) AS DECIMAL(12,3)))) score,
                      COALESCE(MAX(CAST(JSON_EXTRACT(cr.record_json,'$.wins') AS UNSIGNED)),SUM(bp.result_for_fighter='win')) w,
                      COALESCE(MAX(CAST(JSON_EXTRACT(cr.record_json,'$.losses') AS UNSIGNED)),SUM(bp.result_for_fighter='loss')) l,
                      COALESCE(MAX(CAST(JSON_EXTRACT(cr.record_json,'$.draws') AS UNSIGNED)),SUM(bp.result_for_fighter='draw')) d,
                      COALESCE(MAX(CAST(JSON_EXTRACT(cr.record_json,'$.nc') AS UNSIGNED)),SUM(bp.result_for_fighter='no_contest')) nc,
                      MAX(cr.record_json IS NOT NULL) record_stated,
                      CASE WHEN EXISTS (SELECT 1 FROM {$t['ranking_current']} rc WHERE rc.fighter_id=f.id) THEN 0
                           WHEN NOT (f.is_public=1 AND f.is_rankable=1) AND EXISTS (SELECT 1 FROM $readiness r WHERE r.fighter_id=f.id AND r.preparation_state IN ('ready','preparing')) THEN 1
                           WHEN f.is_public=1 AND f.is_rankable=1 THEN 2
                           ELSE 3 END tier
               FROM {$t['fighters']} f
               JOIN {$t['fighter_sources']} fs ON fs.fighter_id=f.id AND fs.source_type='tapology'
               LEFT JOIN $profiles p ON p.source_type='tapology' AND p.source_fighter_id=fs.source_fighter_id AND p.payload_json IS NOT NULL
               JOIN {$t['bout_participants']} bp ON bp.fighter_id=f.id
               JOIN {$t['bouts']} b ON b.id=bp.bout_id AND b.deleted_soft=0
               JOIN {$t['events']} e ON e.id=b.event_id AND e.deleted_soft=0
               LEFT JOIN ($record) cr ON cr.fighter_id=f.id
               LEFT JOIN {$scoring['assessments']} a ON a.ranking_run_id=$run AND a.fighter_id=f.id
               WHERE f.deleted_soft=0 AND f.in_ufc=0 AND f.tracking_mode='normal'
                 AND f.status NOT IN ('hidden','merged','retired','deleted_soft')
                 AND COALESCE(f.rankability_status,'') NOT LIKE 'ineligible%%'
                 AND (p.id IS NOT NULL OR (fs.source_fighter_id IS NOT NULL AND fs.source_url IS NOT NULL))
                 AND CASE WHEN f.date_of_birth IS NOT NULL AND f.date_of_birth<>'0000-00-00' THEN TIMESTAMPDIFF(YEAR,f.date_of_birth,UTC_DATE())<=%d
                          WHEN COALESCE(f.birth_year,0)>0 THEN YEAR(UTC_DATE())-f.birth_year<=%d
                          ELSE 1 END
               GROUP BY f.id,f.display_name,f.is_public,f.is_rankable,p.id,p.source_fighter_id,p.source_url,p.source_fetched_at,fs.source_fighter_id,fs.source_url
             ) owed
             WHERE last_fight_date>=%s AND w+l>=1 AND w+l+d+nc<=%d AND l<=($loss_limit)",
            $max_age,$max_age+1,$period,$max_fights
        ),ARRAY_A)?:[];
        if($wpdb->last_error){throw new \RuntimeException('Cannot read owed ranking profiles.');}
        // A fighter with two Tapology sources appears once: with a stored profile when one has it.
        $unique=[];
        foreach($rows as $row){
            if(!isset($unique[$row['id']]) || ($unique[$row['id']]['snapshot_id']===null && $row['snapshot_id']!==null)){$unique[$row['id']]=$row;}
        }
        $rows=array_values($unique);
        // Without a stored profile or a stated record, the record labelled on the latest bout decides.
        $limits_by_wins=$limits;
        $allowed=static function(int $wins) use($limits_by_wins):int{foreach($limits_by_wins as $minimum=>$losses){if($wins>=(int)$minimum){return (int)$losses;}}return 1000;};
        $bout_records=(new \MMAF\DataEngine\Services\Scoring\BoutRecords())->latest_for_fighters(array_map('intval',array_column(array_filter($rows,static fn($row)=>$row['snapshot_id']===null && empty($row['record_stated'])),'id')));
        $kept=[];
        foreach($rows as $row){
            $row['net_source']=!empty($row['record_stated'])?'source_record':'site_results';
            $bout=$row['snapshot_id']===null && empty($row['record_stated'])?($bout_records[(int)$row['id']]??null):null;
            if($bout){
                if($bout['pro_fights_count']>$max_fights || $bout['losses']>$allowed($bout['wins'])){continue;}
                foreach(['w'=>'wins','l'=>'losses','d'=>'draws','nc'=>'nc'] as $column=>$key){$row[$column]=$bout[$key];}
                $row['net_source']='bout_recorded_record';
            }
            $row['net']=(int)$row['w']-(int)$row['l'];
            // A ranked fighter (tier 0) is always owed: the profile decides their place on the list.
            if((int)$row['tier']!==0 && null!==$min_net_wins && $row['net']<$min_net_wins){continue;}
            $kept[]=$row;
        }
        $rows=$kept;
        // What the stored profile proves; payloads are read only for rule-passing fighters.
        //  complete: versioned whole-career evidence. settled: the whole history loaded and was read by
        //  a parser revision that reads records correctly, yet the record and fight list still
        //  disagree; fetching the same page again changes nothing until a new fight. An older reading
        //  is retried: its saved snapshot is re-read offline, otherwise the profile is fetched again.
        $evidence=[];
        foreach(array_chunk(array_filter(array_map('intval',array_column($rows,'snapshot_id'))),200) as $chunk){
            $in=implode(',',$chunk);
            foreach($wpdb->get_results($wpdb->prepare("SELECT id,
                    JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.career_history_evidence.complete'))='true' complete,
                    JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.career_history_evidence.loading.load_complete'))='true'
                      AND JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.career_history_evidence.loading.navigation_exhausted'))='true'
                      AND JSON_EXTRACT(payload_json,'$.career_history_evidence.loading.hidden_cards')=0
                      AND COALESCE(JSON_EXTRACT(payload_json,'$.parser_revision'),1)>=%d settled
                FROM $profiles WHERE id IN ($in) AND JSON_VALID(payload_json)
                AND JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.parser_version'))='profile_dom_v4'",self::SETTLED_PARSER_REVISION),ARRAY_A)?:[] as $hit){
                $evidence[(int)$hit['id']]=!empty($hit['complete'])?'complete':(!empty($hit['settled'])?'source_disagrees':'retry');
            }
            if($wpdb->last_error){throw new \RuntimeException('Cannot read stored career evidence.');}
        }
        $owed=[];
        foreach($rows as $row){
            $fetched=substr((string)$row['source_fetched_at'],0,10);
            $state=$evidence[(int)$row['snapshot_id']]??'retry';
            if($row['snapshot_id']===null){$row['reason']='profile_missing';}
            elseif($fetched==='' || $row['last_fight_date']>$fetched){$row['reason']='new_fight_after_profile';}
            elseif($state==='retry'){$row['reason']='career_evidence_missing';}
            else{continue;}
            $owed[]=$row;
        }
        // Inside a tier a fighter with a known age comes first: only they can enter the ranking at once.
        // Then the score, then net wins: without a profile there is no score, so net wins decide.
        usort($owed,static fn($a,$b)=>[(int)$a['tier'],-(int)$a['client_priority'],-(int)$a['age_known'],$a['score']===null?1:0,-(float)$a['score'],-$a['net'],$b['last_fight_date'],(int)$a['id']]
            <=>[(int)$b['tier'],-(int)$b['client_priority'],-(int)$b['age_known'],$b['score']===null?1:0,-(float)$b['score'],-$b['net'],$a['last_fight_date'],(int)$b['id']]);
        if($limit>0){$owed=array_slice($owed,0,$limit);}
        $items=[];$count=count($owed);
        foreach($owed as $position=>$row){
            // prepare_fighters.py keeps enrichment items at priority >= 1000 and keeps the list order.
            $items[]=['source_fighter_id'=>$row['source_fighter_id'],'source_url'=>$row['source_url'],'display_name'=>$row['display_name'],'fighter_id'=>(int)$row['id'],'action'=>'refresh_source_evidence','fetch_scope'=>'professional_mma_career','force_refresh'=>true,'stale_reason'=>$row['reason'],'priority'=>1000+$count-$position,'ranking_tier'=>(int)$row['tier'],'client_priority'=>(bool)$row['client_priority'],'score'=>$row['score']===null?null:(float)$row['score'],'record'=>$row['w'].'-'.$row['l'].'-'.$row['d'].'-'.$row['nc'],'net_wins'=>$row['net'],'record_source'=>$row['net_source'],'profile_fetched_at'=>$row['source_fetched_at'],'last_fight_date'=>$row['last_fight_date'],'age_known'=>(bool)$row['age_known']];
        }
        return $items;
    }

    public function export(int $limit=0,?int $min_net_wins=self::MIN_NET_WINS): array {
        $items=$this->items($limit,$min_net_wins);
        $tiers=array_fill_keys(self::TIERS,0);$reasons=[];
        foreach($items as $item){++$tiers[self::TIERS[$item['ranking_tier']]];$reasons[$item['stale_reason']]=($reasons[$item['stale_reason']]??0)+1;}
        // min_age_days: prepare_fighters.py skips profiles it fetched locally within this many days (not imported yet).
        return ['schema_version'=>'mmaf_source_enrichment_v1','contract_version'=>1,'generated_at'=>gmdate('c'),'purpose'=>'owed_ranking_profiles','min_age_days'=>20,'min_net_wins'=>$min_net_wins,'tiers'=>$tiers,'reasons'=>$reasons,'items'=>$items];
    }
}
