<?php
namespace MMAF\DataEngine\Services\DataPipeline;

use MMAF\DataEngine\Migrations\Schema as Canonical;

/**
 * Every Tapology profile the ranking still owes a scrape, in one list: stored profiles too old for
 * career verification (ranked fighters included, so they do not drop out) and normally tracked
 * fighters who fought on a scraped card in the period but never got a stored profile.
 * Exported as mmaf_source_enrichment_v1; the operator's prepare_fighters.py appends it to the
 * regular event-driven queue from data/latest/source_enrichment_queue.json.
 *
 * SQL only: loading every stored profile in PHP timed out the admin download.
 */
final class StaleCandidates {
    public const MIN_AGE_DAYS=20;
    /** Order of the list; a lower tier is closer to (or already on) the ranking. */
    public const TIERS=[0=>'ranked',1=>'awaiting_approval',2=>'approved_unranked',3=>'profile_missing',4=>'other'];

    public function items(int $min_age_days=self::MIN_AGE_DAYS,int $limit=0): array {
        global $wpdb;$t=Canonical::table_names();$profiles=Schema::tables()['profiles'];
        $cutoff=gmdate('Y-m-d H:i:s',time()-max(1,$min_age_days)*86400);
        $period=\MMAF\DataEngine\Services\Formula\FormulaV17::PERIOD_START;
        $readiness=\MMAF\DataEngine\Services\Operations\Schema::tables()['readiness'];
        $assessments=\MMAF\DataEngine\Services\Scoring\Schema::tables()['assessments'];
        $run=(int)((new \MMAF\DataEngine\Repositories\RankingRunRepository())->get_active_ranking_run_id()??0);
        $registry=\MMAF\DataEngine\Services\Priorities\Schema::table();
        // The client's list of once-missed fighters only moves them up inside their tier; it is never a source.
        $client=$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$registry))===$registry
            ?"EXISTS (SELECT 1 FROM $registry pt WHERE pt.fighter_id=f.id AND pt.is_active=1)":'0';
        // Scrape scope: normally tracked and not excluded by the rules.
        $scope="f.deleted_soft=0 AND f.in_ufc=0 AND f.tracking_mode='normal'
               AND f.status NOT IN ('hidden','merged','retired','deleted_soft')
               AND COALESCE(f.rankability_status,'') NOT LIKE 'ineligible%%'";
        $columns="f.id,f.display_name,MAX(e.event_date) last_fight_date,MAX($client) client_priority,
                  MAX(COALESCE(a.total_score,CAST(JSON_UNQUOTE(JSON_EXTRACT(a.assessment_json,'$.known_points')) AS DECIMAL(12,3)))) score,
                  COALESCE(MAX(s.wins),0)-COALESCE(MAX(s.losses),0) balance";
        $joins="JOIN {$t['bout_participants']} bp ON bp.fighter_id=f.id
                JOIN {$t['bouts']} b ON b.id=bp.bout_id AND b.deleted_soft=0
                JOIN {$t['events']} e ON e.id=b.event_id AND e.deleted_soft=0
                LEFT JOIN {$t['fighter_stats_current']} s ON s.fighter_id=f.id
                LEFT JOIN $assessments a ON a.ranking_run_id=$run AND a.fighter_id=f.id";
        // Stored profile older than the limit.
        $stale=$wpdb->get_results($wpdb->prepare(
            "SELECT $columns,p.source_fighter_id,p.source_url,p.source_fetched_at,
                    CASE WHEN EXISTS (SELECT 1 FROM {$t['ranking_current']} rc WHERE rc.fighter_id=f.id) THEN 0
                         WHEN NOT (f.is_public=1 AND f.is_rankable=1) AND EXISTS (SELECT 1 FROM $readiness r WHERE r.fighter_id=f.id AND r.preparation_state IN ('ready','preparing')) THEN 1
                         WHEN f.is_public=1 AND f.is_rankable=1 THEN 2
                         ELSE 4 END tier
             FROM {$t['fighters']} f
             JOIN {$t['fighter_sources']} fs ON fs.fighter_id=f.id AND fs.source_type='tapology'
             JOIN $profiles p ON p.source_type='tapology' AND p.source_fighter_id=fs.source_fighter_id AND p.payload_json IS NOT NULL
             $joins
             WHERE $scope AND p.source_fetched_at<%s
             GROUP BY f.id,f.display_name,f.is_public,f.is_rankable,p.source_fighter_id,p.source_url,p.source_fetched_at
             HAVING last_fight_date>=%s",
            $cutoff,$period
        ),ARRAY_A)?:[];
        if($wpdb->last_error){throw new \RuntimeException('Cannot read stale stored profiles.');}
        // No stored profile, but the fighter is on a card the site scraped inside the period. Fighters known only
        // from somebody's career (event status 'valid') stay out, as agreed for opponents.
        $missing=$wpdb->get_results($wpdb->prepare(
            "SELECT $columns,fs.source_fighter_id,fs.source_url,NULL source_fetched_at,3 tier
             FROM {$t['fighters']} f
             JOIN {$t['fighter_sources']} fs ON fs.fighter_id=f.id AND fs.source_type='tapology' AND COALESCE(fs.source_url,'')<>''
             $joins
             WHERE $scope AND e.status='completed' AND e.event_date>=%s AND e.event_date<=UTC_DATE()
               AND NOT ".Processor::stored_profile_exists_sql('fs')."
             GROUP BY f.id,f.display_name,fs.source_fighter_id,fs.source_url",
            $period
        ),ARRAY_A)?:[];
        if($wpdb->last_error){throw new \RuntimeException('Cannot read fighters without a stored profile.');}
        // A fighter with two Tapology sources appears once, with the first row read.
        $rows=[];
        foreach(array_merge($stale,$missing) as $row){$rows[$row['id']]??=$row;}
        $rows=array_values($rows);
        usort($rows,static fn($a,$b)=>[(int)$a['tier'],-(int)$a['client_priority'],$a['score']===null?1:0,-(float)$a['score'],-(int)$a['balance'],$b['last_fight_date'],(int)$a['id']]
            <=>[(int)$b['tier'],-(int)$b['client_priority'],$b['score']===null?1:0,-(float)$b['score'],-(int)$b['balance'],$a['last_fight_date'],(int)$b['id']]);
        if($limit>0){$rows=array_slice($rows,0,$limit);}
        $items=[];$count=count($rows);
        foreach($rows as $position=>$row){
            $tier=(int)$row['tier'];
            $reason=$tier===0?'ranked_profile_expiring':($tier===3?'event_participant_profile_missing':'candidate_profile_stale');
            // prepare_fighters.py keeps enrichment items at priority >= 1000 and keeps the list order.
            $items[]=['source_fighter_id'=>$row['source_fighter_id'],'source_url'=>$row['source_url'],'display_name'=>$row['display_name'],'fighter_id'=>(int)$row['id'],'action'=>'refresh_source_evidence','fetch_scope'=>'professional_mma_career','force_refresh'=>true,'stale_reason'=>$reason,'priority'=>1000+$count-$position,'ranking_tier'=>$tier,'client_priority'=>(bool)$row['client_priority'],'score'=>$row['score']===null?null:(float)$row['score'],'profile_fetched_at'=>$row['source_fetched_at'],'last_fight_date'=>$row['last_fight_date']];
        }
        return $items;
    }

    public function export(int $min_age_days=self::MIN_AGE_DAYS,int $limit=0): array {
        $items=$this->items($min_age_days,$limit);
        $tiers=array_fill_keys(self::TIERS,0);
        foreach($items as $item){++$tiers[self::TIERS[$item['ranking_tier']]];}
        return ['schema_version'=>'mmaf_source_enrichment_v1','contract_version'=>1,'generated_at'=>gmdate('c'),'purpose'=>'owed_ranking_profiles','min_age_days'=>$min_age_days,'tiers'=>$tiers,'items'=>$items];
    }
}
