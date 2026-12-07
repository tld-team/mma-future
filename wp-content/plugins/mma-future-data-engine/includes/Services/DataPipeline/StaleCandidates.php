<?php
namespace MMAF\DataEngine\Services\DataPipeline;

use MMAF\DataEngine\Migrations\Schema as Canonical;
use MMAF\DataEngine\Services\RankingDispositionService;

/**
 * Ranking candidates whose stored profile is too old for career verification and that no
 * other refresh covers: the ranking refresh queue reads only fighters already on the
 * public rankings. Exported as mmaf_source_enrichment_v1, which the operator's
 * prepare_fighters.py merges from data/latest/source_enrichment_queue.json.
 */
final class StaleCandidates {
    public const MIN_AGE_DAYS=20;

    public function items(int $min_age_days=self::MIN_AGE_DAYS,int $limit=0): array {
        global $wpdb;$t=Canonical::table_names();$profiles=Schema::tables()['profiles'];
        $cutoff=gmdate('Y-m-d H:i:s',time()-max(1,$min_age_days)*86400);
        $period=\MMAF\DataEngine\Services\Formula\FormulaV17::PERIOD_START;
        $rows=$wpdb->get_results($wpdb->prepare("SELECT DISTINCT f.*,p.id snapshot_id,p.source_fighter_id snapshot_source_id,p.source_url snapshot_url,p.source_fetched_at FROM {$t['fighters']} f JOIN {$t['fighter_sources']} fs ON fs.fighter_id=f.id AND fs.source_type='tapology' JOIN $profiles p ON p.source_type='tapology' AND (p.source_fighter_id=fs.source_fighter_id OR p.source_url=fs.source_url) AND p.payload_json IS NOT NULL WHERE f.deleted_soft=0 AND f.in_ufc=0 AND f.tracking_mode='normal' AND f.status NOT IN ('hidden','merged','retired','deleted_soft') AND p.source_fetched_at<%s AND NOT EXISTS (SELECT 1 FROM {$t['ranking_current']} rc WHERE rc.fighter_id=f.id) ORDER BY p.source_fetched_at",$cutoff),ARRAY_A)?:[];
        $store=new ProfileStore();$disposition=new RankingDispositionService();$items=[];
        foreach($rows as $row){
            $saved=$store->for_fighter((int)$row['id']);
            if(!$saved || (int)$saved['id']!==(int)$row['snapshot_id']){continue;}
            // Scrape scope: active since the period start and not already outside ranking by a hard rule.
            $last='';foreach((array)($saved['profile']['fight_history']??[]) as $fight){if(($fight['is_professional']??false)===true && in_array((string)($fight['result']??''),['win','loss','draw','no_contest'],true)){$date=(string)($fight['fight_date']??$fight['event_date']??'');if($date>$last){$last=$date;}}}
            if($last<$period){continue;}
            $outcome=$disposition->classify($row)['outcome']??'';
            if(in_array($outcome,[RankingDispositionService::PERMANENT,RankingDispositionService::TEMPORARY],true)){continue;}
            $items[]=['source_fighter_id'=>$row['snapshot_source_id'],'source_url'=>$row['snapshot_url'],'display_name'=>$row['display_name'],'fighter_id'=>(int)$row['id'],'action'=>'refresh_source_evidence','fetch_scope'=>'professional_mma_career','force_refresh'=>true,'stale_reason'=>'candidate_profile_stale','profile_fetched_at'=>$row['source_fetched_at'],'last_fight_date'=>$last];
            if($limit>0 && count($items)>=$limit){break;}
        }
        return $items;
    }

    public function export(int $min_age_days=self::MIN_AGE_DAYS,int $limit=0): array {
        $items=$this->items($min_age_days,$limit);
        return ['schema_version'=>'mmaf_source_enrichment_v1','contract_version'=>1,'generated_at'=>gmdate('c'),'purpose'=>'stale_candidate_profiles','min_age_days'=>$min_age_days,'items'=>$items];
    }
}
