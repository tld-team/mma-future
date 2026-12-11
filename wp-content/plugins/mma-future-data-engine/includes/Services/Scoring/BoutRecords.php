<?php
namespace MMAF\DataEngine\Services\Scoring;

use MMAF\DataEngine\Migrations\Schema;

/**
 * The professional record a fighter had after their latest completed bout, from what the site
 * already holds: the record the source labelled on that bout (prefight_*) plus its result.
 *
 * Only the latest completed bout counts, and only when its own record is labelled and proven
 * (the same evidence the scoring trusts for an opponent's record). An older bout's record is a
 * stale lower bound and could exclude a fighter whose later wins lift the loss limit.
 * No profile fetch is needed: used for fighters the site holds no stored profile for.
 */
final class BoutRecords {
    private const TRUSTED=['labelled_record_before_fight','labelled_record_at_fight','manual_verified_prefight'];
    private const RESULTS=['win'=>'wins','loss'=>'losses','draw'=>'draws','no_contest'=>'nc'];

    /** @return array<int,array{wins:int,losses:int,draws:int,nc:int,pro_fights_count:int,net_wins:int,bout_id:int,event_date:string,source:string}> */
    public function latest_for_fighters(array $ids): array {
        $ids=array_values(array_unique(array_filter(array_map('intval',$ids),static fn($id)=>$id>0)));
        if(!$ids){return [];}
        global $wpdb;$t=Schema::table_names();$out=[];
        foreach(array_chunk($ids,500) as $chunk){
            $in=implode(',',$chunk);
            $rows=$wpdb->get_results("SELECT * FROM (
                    SELECT p.fighter_id,p.bout_id,e.event_date,p.result_for_fighter,p.prefight_wins,p.prefight_losses,p.prefight_draws,p.prefight_nc,p.record_evidence_json,
                           ROW_NUMBER() OVER (PARTITION BY p.fighter_id ORDER BY e.event_date DESC,p.bout_id DESC) n
                    FROM {$t['bout_participants']} p
                    JOIN {$t['bouts']} b ON b.id=p.bout_id AND b.deleted_soft=0 AND b.status IN ('valid','completed')
                    JOIN {$t['events']} e ON e.id=b.event_id AND e.deleted_soft=0
                    WHERE p.fighter_id IN ($in) AND p.result_for_fighter IN ('win','loss','draw','no_contest') AND e.event_date<=UTC_DATE()
                ) latest WHERE n=1",ARRAY_A)?:[];
            if($wpdb->last_error){throw new \RuntimeException('Cannot read bout-recorded records.');}
            foreach($rows as $row){
                $record=self::after_bout($row);
                if($record){$out[(int)$row['fighter_id']]=$record;}
            }
        }
        return $out;
    }

    /** The record after this bout, or null when the bout carries no proven record for the fighter. */
    public static function after_bout(array $row): ?array {
        if(!isset($row['prefight_wins'],$row['prefight_losses']) || !is_numeric($row['prefight_wins']) || !is_numeric($row['prefight_losses'])){return null;}
        $proof=RecordEvidence::decode($row['record_evidence_json']??null)['fighter']??[];
        if(($proof['status']??'')!=='known' || !in_array($proof['evidence']??'',self::TRUSTED,true)){return null;}
        $record=[];
        foreach(['wins','losses','draws','nc'] as $key){
            $value=$row['prefight_'.$key]??null;$value=$value===null?0:(int)$value;
            $stated=$proof['record'][$key]??null;
            if($value<0 || ($stated!==null && (int)$stated!==$value)){return null;}
            $record[$key]=$value;
        }
        $result=self::RESULTS[(string)($row['result_for_fighter']??'')]??null;
        if(!$result){return null;}
        ++$record[$result];
        $record['pro_fights_count']=$record['wins']+$record['losses']+$record['draws']+$record['nc'];
        $record['net_wins']=$record['wins']-$record['losses'];
        return $record+['bout_id'=>(int)$row['bout_id'],'event_date'=>(string)$row['event_date'],'source'=>'bout_recorded_record'];
    }
}
