<?php
namespace MMAF\DataEngine\Services\RegularImport;
use MMAF\DataEngine\Migrations\Schema as CanonicalSchema;
final class DatabaseState {
    /** Number of whole-table calculation input scans in this process (diagnostics and tests). */
    public static int $calculationRevisionScans=0;
    public static function revision(): string {
        global $wpdb; $tables=CanonicalSchema::table_names(); $hash=hash_init('sha256');
        foreach (['fighters','fighter_sources','events','event_sources','bouts','bout_sources','bout_participants','field_provenance','fighter_stats_overrides','ranking_current'] as $kind) {
            $table=$tables[$kind];hash_update($hash,$kind);$last=0;
            do {
                $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE id>%d ORDER BY id LIMIT 250",$last),ARRAY_A);
                if ($wpdb->last_error) { throw new \RuntimeException('Could not check current data: '.$wpdb->last_error); }
                foreach ($rows ?: [] as $row) { hash_update($hash,wp_json_encode($row)); $last=(int)$row['id']; }
            } while(count($rows ?: [])===250);
        }
        $table=\MMAF\DataEngine\Services\DataPipeline\Schema::tables()['profiles'];$last=0;
        do {
            $rows=$wpdb->get_results($wpdb->prepare("SELECT id,source_type,source_fighter_id,source_url,content_hash,source_fetched_at,last_attempt_at,last_attempt_status FROM $table WHERE id>%d ORDER BY id LIMIT 250",$last),ARRAY_A);
            if($wpdb->last_error){throw new \RuntimeException('Could not check stored source revision.');}
            foreach($rows ?: [] as $row){hash_update($hash,wp_json_encode($row));$last=(int)$row['id'];}
        }while(count($rows ?: [])===250);
        $table=$tables['fighter_career_coverage'];$last=0;
        do {
            $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE fighter_id>%d ORDER BY fighter_id LIMIT 250",$last),ARRAY_A);
            if($wpdb->last_error){throw new \RuntimeException('Could not check career coverage revision.');}
            foreach($rows ?: [] as $row){hash_update($hash,wp_json_encode($row));$last=(int)$row['fighter_id'];}
        }while(count($rows ?: [])===250);
        $table=\MMAF\DataEngine\Services\Scoring\Schema::tables()['career'];
        foreach(self::rows("SELECT * FROM $table ORDER BY id") as $row){hash_update($hash,wp_json_encode($row));}
        return hash_final($hash);
    }
    public static function integrity(): array {
        global $wpdb;$t=CanonicalSchema::table_names();$out=[];
        foreach (['fighter_sources'=>'source_fighter_id','event_sources'=>'source_event_id','bout_sources'=>'source_bout_id'] as $key=>$col) {
            $out['duplicate_'.$key]=(int)$wpdb->get_var("SELECT COUNT(*) FROM (SELECT source_type,$col FROM {$t[$key]} WHERE $col IS NOT NULL AND $col<>'' GROUP BY source_type,$col HAVING COUNT(*)>1) d");
        }
        $out['malformed_bouts']=(int)$wpdb->get_var("SELECT COUNT(*) FROM (SELECT b.id FROM {$t['bouts']} b LEFT JOIN {$t['bout_participants']} p ON p.bout_id=b.id GROUP BY b.id HAVING COUNT(p.id)<>2 OR COUNT(DISTINCT p.fighter_id)<>2) d");
        $out['orphan_participants']=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['bout_participants']} p LEFT JOIN {$t['fighters']} f ON f.id=p.fighter_id LEFT JOIN {$t['bouts']} b ON b.id=p.bout_id WHERE f.id IS NULL OR b.id IS NULL");
        $out['bouts_without_event']=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['bouts']} b LEFT JOIN {$t['events']} e ON e.id=b.event_id WHERE e.id IS NULL");
        $out['fighters_without_stats']=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['fighters']} f LEFT JOIN {$t['fighter_stats_current']} s ON s.fighter_id=f.id WHERE f.deleted_soft=0 AND s.fighter_id IS NULL");
        foreach(['fighters','events','bouts','bout_participants','fighter_stats_current'] as $key){$out[$key]=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$t[$key]}");}
        $out['ranking_hash']=self::arrayHash(self::rows("SELECT * FROM {$t['ranking_current']} ORDER BY id"));
        if ($wpdb->last_error) { throw new \RuntimeException('Integrity check failed: '.$wpdb->last_error); }
        return $out;
    }
    /** Freshness and protected career decisions are calculation inputs in evidence-backed formulas. */
    public static function calculationRevision(): string {
        ++self::$calculationRevisionScans;
        $t=CanonicalSchema::table_names();$hash=hash_init('sha256');
        $queries=[
            ['fighters',"SELECT id,date_of_birth,gender,weight_class,status,is_public,is_rankable,rankability_status,in_ufc,tracking_mode,tracking_revision,tracking_last_checked_bout_id,tracking_return_candidate_at,deleted_soft FROM {$t['fighters']} ORDER BY id",'id'],
            ['events',"SELECT id,event_date,status,deleted_soft FROM {$t['events']} ORDER BY id",'id'],
            ['bouts',"SELECT * FROM {$t['bouts']} ORDER BY id",'id'],
            ['participants',"SELECT * FROM {$t['bout_participants']} ORDER BY id",'id'],
            ['overrides',"SELECT * FROM {$t['fighter_stats_overrides']} ORDER BY id",'id'],
            ['coverage',"SELECT fighter_id,status,accepted_bouts_count,expected_record_json FROM {$t['fighter_career_coverage']} ORDER BY fighter_id",'fighter_id'],
        ];
        $career=\MMAF\DataEngine\Services\Scoring\Schema::tables()['career'];
        $profiles=\MMAF\DataEngine\Services\DataPipeline\Schema::tables()['profiles'];
        $queries[]=['career_records',"SELECT * FROM $career ORDER BY id",'id'];
        $queries[]=['source_verifications',"SELECT id,content_hash,source_fetched_at FROM $profiles ORDER BY id",'id'];
        foreach($queries as [$name,$sql,$key]){hash_update($hash,$name);foreach(self::rows($sql,$key) as $row){unset($row['created_at'],$row['updated_at']);hash_update($hash,wp_json_encode($row));}}
        return hash_final($hash);
    }
    public static function calculationPolicy(): string {
        return hash('sha256',wp_json_encode([MMAF_DB_VERSION,\MMAF\DataEngine\Services\Formula\FormulaRegistry::current_version(),\MMAF\DataEngine\Services\Formula\FormulaRegistry::current_config()]));
    }
    /** @param bool $rows false omits the per-fighter map when only the hashes are compared. */
    public static function protectedState(?int $maxId=null,bool $rows=true): array {
        global $wpdb;$t=CanonicalSchema::table_names();
        $maxId=$maxId??(int)$wpdb->get_var("SELECT MAX(id) FROM {$t['fighters']}");
		$flags=iterator_to_array(self::rows($wpdb->prepare("SELECT f.id,f.is_public,f.is_rankable,f.status,f.rankability_status,f.deleted_soft,f.in_ufc,f.tracking_mode,f.tracking_reason,f.tracking_source,f.tracking_evidence_url,f.tracking_changed_at,f.tracking_revision,f.tracking_last_checked_at,f.tracking_last_checked_bout_id,f.tracking_return_candidate_at,p.post_status FROM {$t['fighters']} f LEFT JOIN {$wpdb->posts} p ON p.ID=f.wp_post_id WHERE f.id<=%d ORDER BY f.id",$maxId),'f.id'),false);
        $career=\MMAF\DataEngine\Services\Scoring\Schema::tables()['career'];
        $protectedCareer=self::rows("SELECT * FROM $career WHERE protected=1 ORDER BY id");
		$state=['max_fighter_id'=>$maxId,'publication_hash'=>self::arrayHash($flags)];
		if($rows){$byId=[];foreach($flags as $flag){$byId[(int)$flag['id']]=$flag;}$state['publication_rows']=$byId;}
		return $state+['manual_hash'=>self::arrayHash(self::manualFields()),'protected_career_hash'=>self::arrayHash($protectedCareer)];
    }
	/**
	 * Every manually protected field with its current value, in a stable order.
	 * $fighterValues[fighter id][field] replaces a fighter field's current value;
	 * the audit uses it to put back baseline values of approved disposition changes.
	 */
	private static function manualFields(array $fighterValues=[]): \Generator {
		global $wpdb;$t=CanonicalSchema::table_names();
		$cursor=null;
		do{
			$after=$cursor?$wpdb->prepare(" AND (entity_type>%s OR (entity_type=%s AND entity_id>%d) OR (entity_type=%s AND entity_id=%d AND field_name>%s) OR (entity_type=%s AND entity_id=%d AND field_name=%s AND id>%d))",$cursor['entity_type'],$cursor['entity_type'],$cursor['entity_id'],$cursor['entity_type'],$cursor['entity_id'],$cursor['field_name'],$cursor['entity_type'],$cursor['entity_id'],$cursor['field_name'],$cursor['id']):'';
			$fields=$wpdb->get_results("SELECT id,entity_type,entity_id,field_name FROM {$t['field_provenance']} FORCE INDEX (manual_protection) WHERE (locked=1 OR source_type IN ('manual_verified','manual_admin','admin_override','admin_verified','admin_protected')) $after ORDER BY entity_type,entity_id,field_name,id LIMIT 250",ARRAY_A);
			if($wpdb->last_error){throw new \RuntimeException('Cannot verify protected fields.');}
			$entities=[];
			foreach(['fighter'=>'fighters','event'=>'events','bout'=>'bouts'] as $type=>$kind){
				$ids=array_unique(array_map('intval',array_column(array_filter($fields,static fn($f)=>$f['entity_type']===$type),'entity_id')));
				if(!$ids){continue;}
				$rows=$wpdb->get_results("SELECT * FROM {$t[$kind]} WHERE id IN (".implode(',',$ids).")",ARRAY_A);
				if($wpdb->last_error){throw new \RuntimeException('Cannot read protected entities.');}
				foreach($rows as $row){$entities[$type][(int)$row['id']]=$row;}
			}
			foreach($fields as $field){
				if(!isset(['fighter'=>1,'event'=>1,'bout'=>1][$field['entity_type']])||!preg_match('/^[a-z_]+$/D',$field['field_name'])){continue;}
				$id=(int)$field['entity_id'];$name=$field['field_name'];
				$value=$field['entity_type']==='fighter' && isset($fighterValues[$id]) && array_key_exists($name,$fighterValues[$id])?$fighterValues[$id][$name]:($entities[$field['entity_type']][$id][$name]??null);
				unset($field['id']);yield [$field,$value];
			}
			if($fields){$cursor=end($fields);}
		}while(count($fields)===250);
	}
	public const PROTECTED_BASELINE_FILE='protected-baseline.json';
	/**
	 * Keep the large per-fighter publication map out of job meta. The rows go to
	 * the private job directory; meta keeps the hashes, max_fighter_id and the
	 * file checksum, so a missing or altered file fails the audit closed.
	 */
	public static function storeProtectedBaseline(int $jobId,array $state): array {
		$bytes=wp_json_encode(['format'=>1,'job_id'=>$jobId,'max_fighter_id'=>(int)$state['max_fighter_id'],'publication_hash'=>$state['publication_hash'],'publication_rows'=>(object)($state['publication_rows']??[])]);
		if(!is_string($bytes)){throw new ImportException('Cannot save the protected data baseline.','storage');}
		Storage::writeBytes(Storage::job($jobId).'/'.self::PROTECTED_BASELINE_FILE,$bytes);
		unset($state['publication_rows']);
		return $state+['publication_rows_file'=>self::PROTECTED_BASELINE_FILE,'publication_rows_sha256'=>hash('sha256',$bytes)];
	}
	/** Per-fighter baseline rows: from older job meta, or from the verified job file. Null when unavailable or altered. */
	public static function protectedBaselineRows(array $baseline,int $jobId): ?array {
		if(isset($baseline['publication_rows'])){return is_array($baseline['publication_rows'])?$baseline['publication_rows']:null;}
		if(empty($baseline['publication_rows_sha256']) || $jobId<1){return null;}
		$path=Storage::job($jobId).'/'.self::PROTECTED_BASELINE_FILE;
		$bytes=is_file($path)?file_get_contents($path):false;
		if(!is_string($bytes) || !hash_equals((string)$baseline['publication_rows_sha256'],hash('sha256',$bytes))){return null;}
		$data=json_decode($bytes,true);
		if(!is_array($data) || (int)($data['job_id']??0)!==$jobId || (int)($data['max_fighter_id']??-1)!==(int)($baseline['max_fighter_id']??0) || ($data['publication_hash']??'')!==($baseline['publication_hash']??'') || !is_array($data['publication_rows']??null)){return null;}
		return $data['publication_rows'];
	}
	/** Exact equality of protected state, compared through the hashes that cover every baseline row. */
	public static function protectedStateUnchanged(array $baseline): bool {
		$current=self::protectedState((int)($baseline['max_fighter_id']??0),false);
		foreach(['max_fighter_id','publication_hash','manual_hash','protected_career_hash'] as $key){
			if(!isset($baseline[$key]) || (string)$current[$key]!==(string)$baseline[$key]){return false;}
		}
		return true;
	}
	/**
	 * Permit only the explicit, evidence-backed disposition transition in an approved import.
	 * A disposition may also change a fighter flag that carries manual provenance (for example
	 * rankability_status after a loss-limit pause); the manual data still has to match the
	 * baseline exactly once those approved flag changes are put back to their baseline values.
	 * A pause the rules set may end the same way when new evidence returns the fighter to review.
	 */
	public static function protectedStateMatches(array $baseline,int $jobId=0): bool {
		$current=self::protectedState((int)($baseline['max_fighter_id']??0));
		if(($current['protected_career_hash']??'')!==($baseline['protected_career_hash']??'')){return false;}
		$manualSame=($current['manual_hash']??'')===($baseline['manual_hash']??'');
		if(($current['publication_hash']??'')===($baseline['publication_hash']??'')){return $manualSame;}
		$baselineRows=self::protectedBaselineRows($baseline,$jobId);
		if(!$baselineRows){return false;}
		$allowed=['is_public'=>true,'is_rankable'=>true,'status'=>true,'rankability_status'=>true,'tracking_mode'=>true,'tracking_reason'=>true,'tracking_source'=>true,'tracking_evidence_url'=>true,'tracking_changed_at'=>true,'tracking_revision'=>true,'tracking_last_checked_at'=>true,'tracking_last_checked_bout_id'=>true,'tracking_return_candidate_at'=>true,'post_status'=>true];
		$approved=[];
		foreach($baselineRows as $id=>$before){$after=$current['publication_rows'][(int)$id]??null;if(!$after){return false;}$changed=[];foreach($before as $field=>$value){if((string)($after[$field]??'')!==(string)$value){$changed[$field]=true;}}
			if(!$changed){continue;}
			// The rules may also end their own pause on new evidence: back to normal tracking,
			// still not rankable, and with publication unchanged. A manual pause stays manual.
			$returned=($after['tracking_mode']??'')==='normal' && ($before['tracking_mode']??'')==='paused' && ($before['tracking_source']??'')==='ranking_disposition' && (string)($after['is_public']??'')===(string)($before['is_public']??'');
			if(array_diff_key($changed,$allowed) || ($after['tracking_source']??'')!=='ranking_disposition' || (!$returned && !in_array($after['tracking_mode']??'', ['paused','opponent_only'],true)) || (int)($after['is_rankable']??1)!==0){return false;}
			unset($changed['post_status']);
			$approved[(int)$id]=array_intersect_key($before,$changed);
		}
		if($manualSame){return true;}
		return $approved && hash_equals((string)($baseline['manual_hash']??''),self::arrayHash(self::manualFields($approved)));
	}
    /** Hash exactly the former JSON array, without retaining the complete result. */
    public static function arrayHash(iterable $rows): string {
        $hash=hash_init('sha256');hash_update($hash,'[');$first=true;
        foreach($rows as $row){hash_update($hash,($first?'':',').wp_json_encode($row));$first=false;}
        hash_update($hash,']');return hash_final($hash);
    }
    private static function rows(string $sql,string $key='id'): \Generator {
        global $wpdb;$cursor=0;[$base,$order]=explode(' ORDER BY ',$sql,2);$parts=explode('.',$key);$column=end($parts);
        do{
            $rows=$wpdb->get_results($base.(str_contains($base,' WHERE ')?' AND ':' WHERE ').$key.'>'.(int)$cursor.' ORDER BY '.$order.' LIMIT 250',ARRAY_A);
            if($wpdb->last_error){throw new \RuntimeException('Cannot read protected database state.');}
            foreach($rows as $row){yield $row;$cursor=(int)$row[$column];}
        }while(count($rows)===250);
    }
    public static function engines(): void {
        global $wpdb;
        $engines=$wpdb->get_results($wpdb->prepare("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=%s AND TABLE_TYPE='BASE TABLE'",DB_NAME),ARRAY_A);
        if (!$engines || $wpdb->last_error) { throw new ImportException('Cannot inspect database tables for a consistent backup.','backup'); }
        foreach($engines as $table){if(strtoupper($table['ENGINE'])!=='INNODB'){throw new ImportException('Automatic import requires transactional tables. Ask the site administrator to review table '.$table['TABLE_NAME'].'.','backup');}}
    }
}
