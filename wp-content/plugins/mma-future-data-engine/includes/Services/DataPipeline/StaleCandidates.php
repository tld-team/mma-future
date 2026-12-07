<?php
namespace MMAF\DataEngine\Services\DataPipeline;

use MMAF\DataEngine\Migrations\Schema as Canonical;

/**
 * Ranking candidates whose stored profile is too old for career verification and that no
 * other refresh covers: the ranking refresh queue reads only fighters already on the
 * public rankings. Exported as mmaf_source_enrichment_v1, which the operator's
 * prepare_fighters.py merges from data/latest/source_enrichment_queue.json.
 *
 * One SQL query: loading every stored profile in PHP timed out the admin download.
 */
final class StaleCandidates {
    public const MIN_AGE_DAYS=20;

    public function items(int $min_age_days=self::MIN_AGE_DAYS,int $limit=0): array {
        global $wpdb;$t=Canonical::table_names();$profiles=Schema::tables()['profiles'];
        $cutoff=gmdate('Y-m-d H:i:s',time()-max(1,$min_age_days)*86400);
        $period=\MMAF\DataEngine\Services\Formula\FormulaV17::PERIOD_START;
        // Scrape scope: normally tracked (rules have not excluded the fighter), not yet on
        // the rankings, and with a recorded bout since the period start.
        $readiness=\MMAF\DataEngine\Services\Operations\Schema::tables()['readiness'];
        // Order by closeness to the ranking: 1 approved but unranked (stale profile is what holds them
        // back), 2 waiting for approval, 3 the rest; inside a tier the better recorded W-L comes first.
        $sql=$wpdb->prepare(
            "SELECT f.id,f.display_name,p.source_fighter_id,p.source_url,p.source_fetched_at,MAX(e.event_date) last_fight_date,
                    CASE WHEN f.is_public=1 AND f.is_rankable=1 THEN 1
                         WHEN EXISTS (SELECT 1 FROM $readiness r WHERE r.fighter_id=f.id AND r.preparation_state IN ('ready','preparing')) THEN 2
                         ELSE 3 END tier,
                    COALESCE(MAX(s.wins),0)-COALESCE(MAX(s.losses),0) balance
             FROM {$t['fighters']} f
             JOIN {$t['fighter_sources']} fs ON fs.fighter_id=f.id AND fs.source_type='tapology'
             JOIN $profiles p ON p.source_type='tapology' AND p.source_fighter_id=fs.source_fighter_id AND p.payload_json IS NOT NULL
             JOIN {$t['bout_participants']} bp ON bp.fighter_id=f.id
             JOIN {$t['bouts']} b ON b.id=bp.bout_id AND b.deleted_soft=0
             JOIN {$t['events']} e ON e.id=b.event_id AND e.deleted_soft=0
             LEFT JOIN {$t['fighter_stats_current']} s ON s.fighter_id=f.id
             WHERE f.deleted_soft=0 AND f.in_ufc=0 AND f.tracking_mode='normal'
               AND f.status NOT IN ('hidden','merged','retired','deleted_soft')
               AND COALESCE(f.rankability_status,'') NOT LIKE 'ineligible%%'
               AND p.source_fetched_at<%s
               AND NOT EXISTS (SELECT 1 FROM {$t['ranking_current']} rc WHERE rc.fighter_id=f.id)
             GROUP BY f.id,f.display_name,f.is_public,f.is_rankable,p.source_fighter_id,p.source_url,p.source_fetched_at
             HAVING last_fight_date>=%s
             ORDER BY tier,balance DESC,last_fight_date DESC,f.id",
            $cutoff,$period
        ).($limit>0?' LIMIT '.(int)$limit:'');
        $rows=$wpdb->get_results($sql,ARRAY_A)?:[];$items=[];$count=count($rows);
        foreach($rows as $position=>$row){
            // prepare_fighters.py keeps enrichment items at priority >= 1000 and sorts by priority.
            $items[]=['source_fighter_id'=>$row['source_fighter_id'],'source_url'=>$row['source_url'],'display_name'=>$row['display_name'],'fighter_id'=>(int)$row['id'],'action'=>'refresh_source_evidence','fetch_scope'=>'professional_mma_career','force_refresh'=>true,'stale_reason'=>'candidate_profile_stale','priority'=>1000+$count-$position,'ranking_tier'=>(int)$row['tier'],'profile_fetched_at'=>$row['source_fetched_at'],'last_fight_date'=>$row['last_fight_date']];
        }
        return $items;
    }

    public function export(int $min_age_days=self::MIN_AGE_DAYS,int $limit=0): array {
        $items=$this->items($min_age_days,$limit);
        $tiers=['approved_unranked'=>0,'awaiting_approval'=>0,'other'=>0];
        foreach($items as $item){++$tiers[[1=>'approved_unranked',2=>'awaiting_approval',3=>'other'][$item['ranking_tier']]];}
        return ['schema_version'=>'mmaf_source_enrichment_v1','contract_version'=>1,'generated_at'=>gmdate('c'),'purpose'=>'stale_candidate_profiles','min_age_days'=>$min_age_days,'tiers'=>$tiers,'items'=>$items];
    }
}
