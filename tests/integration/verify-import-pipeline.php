<?php
require __DIR__.'/bootstrap.php';
require __DIR__.'/synthetic-fixtures.php';
use MMAF\DataEngine\Migrations\{MigrationRunner,Schema};
use MMAF\DataEngine\Services\RegularImport\{Repository,Engine,Storage,Transaction,WriteGuard,Worker,Controller};
use MMAF\DataEngine\Services\DataPipeline\{ProfileStore,Processor,Schema as PipelineSchema};
function check($ok,string $reason): void {if(!$ok){throw new RuntimeException($reason);}echo "PASS: $reason\n";}
set_exception_handler(static function($e){fwrite(STDERR,$e->getMessage().' at '.$e->getFile().':'.$e->getLine()."\n");exit(1);});
set_error_handler(static function($severity,$message,$file,$line){if(error_reporting()&$severity){throw new ErrorException($message,0,$severity,$file,$line);}return false;});
MigrationRunner::run();wp_set_current_user(1);
// This suite exercises the automatic preparation chain; production defaults to manual approval.
add_filter('mmaf_auto_calculation','__return_true');
$queueTable=PipelineSchema::tables()['queue'];
if(!(int)$wpdb->get_var("SELECT COUNT(*) FROM $queueTable")){
    Repository::check($wpdb->query("ALTER TABLE $queueTable DROP COLUMN processed_context_hash"));update_option('mmaf_db_version','1.9.0',false);
    MigrationRunner::run();
    check(get_option('mmaf_db_version')===MMAF_DB_VERSION && $wpdb->get_row("SHOW COLUMNS FROM $queueTable LIKE 'processed_context_hash'"),'explicit upgrade from the prior queue schema adds the context column');
    MigrationRunner::run();check((int)$wpdb->get_var("SELECT COUNT(*) FROM $queueTable")===0,'additive schema upgrade is idempotent');
}
$archive=getenv('MMAF_PIPELINE_FIXTURE');if(!$archive||!is_file($archive)){throw new RuntimeException('Generate the parser/cycle/ZIP fixture first.');}
$repo=new Repository();$dir=null;$deltaDir=null;$failedDir=null;$uploadDir=null;$temporary=[];$t=Schema::table_names();$q=PipelineSchema::tables()['queue'];
WriteGuard::$worker=true;Transaction::begin();
try{
    $capacityPath=MMAF_OPERATIONS_DIR.'/capacity.json';$capacityBefore=is_file($capacityPath)?file_get_contents($capacityPath):null;
    try{
        try{\MMAF\DataEngine\Services\RegularImport\Preflight::recordCapacity(['bytes_unlimited'=>true,'used_bytes'=>'unknown','inodes_unlimited'=>true,'used_inodes'=>0]);throw new RuntimeException('Unknown quota accepted');}catch(\MMAF\DataEngine\Services\RegularImport\ImportException $e){check(true,'unknown quota cannot be made fresh by a timestamp alone');}
        $preflight=\MMAF\DataEngine\Services\RegularImport\Preflight::recordCapacity(['bytes_unlimited'=>true,'used_bytes'=>0,'inodes_unlimited'=>false,'used_inodes'=>100,'limit_inodes'=>800000]);
        check($preflight['ready'] && $preflight['capacity']['source']==='manual_cpanel','supported capacity entry verifies schema, storage, account quota and inode budget');
    }finally{if($capacityBefore!==null){file_put_contents($capacityPath,$capacityBefore);}else{@unlink($capacityPath);}}
    $contract=json_decode(file_get_contents(__DIR__.'/../fixtures/import-pipeline/contracts.json'),true);
    foreach($contract['digest_cases'] as $case){check(\MMAF\DataEngine\Services\RegularImport\InputDigest::hash($case['input'])===$case['sha256'],'shared JSON digest contract preserves floats, Unicode, empty maps and volatile observations');}
    foreach($contract['url_cases'] as $case){$identity=\MMAF\DataEngine\Support\TapologyFighterUrl::parse($case['url']);$source=$identity?($identity['source_fighter_id']?:'tapology_fighter_url_'.substr($identity['source_url_hash'],0,24)):null;check(($identity['source_url']??null)===$case['normalized'] && $source===$case['source_fighter_id'],'shared URL contract: '.$case['url']);}
    // Chunked upload → assemble: the verified bundle replaces the upload parts.
    $upload=$repo->create('synthetic-upload.zip',filesize($archive),1);$uploadDir=Storage::job($upload);$uploadMeta=$repo->get($upload)['meta'];$source=fopen($archive,'rb');
    for($i=0;!feof($source);$i++){$chunk=stream_get_contents($source,Storage::CHUNK_SIZE);if($chunk===''){break;}Storage::writeBytes($uploadDir.'/upload-'.$i.'.part',$chunk);$uploadMeta['received_chunks'][(string)$i]=hash('sha256',$chunk);}
    fclose($source);$repo->update($upload,['meta'=>$uploadMeta,'status'=>'queued','phase'=>'assemble']);
    check(count(glob($uploadDir.'/upload-*.part'))===count($uploadMeta['received_chunks']),'fixture upload is stored as verified parts before assembly');
    $result=(new Engine())->work();
    check(!empty($result['worked']) && $repo->get($upload)['phase']==='prepare' && hash_file('sha256',$uploadDir.'/bundle.zip')===hash_file('sha256',$archive) && !glob($uploadDir.'/upload-*.part'),'assembly verifies bundle.zip and removes every upload part');
    $repo->update($upload,['status'=>'queued','phase'=>'assemble']);$result=(new Engine())->work();
    check(!empty($result['worked']) && $repo->get($upload)['phase']==='prepare','a retried assembly accepts the verified bundle after its parts were removed');
    $repo->update($upload,['status'=>'discarded']);Storage::removeTree($uploadDir);$uploadDir=null;
    $a=fixture_fighter(94981101,'Synthetic A',['is_public'=>1,'is_rankable'=>1,'rankability_status'=>'rankable','status'=>'verified']);
    $b=fixture_fighter(94981102,'Synthetic B',['is_public'=>1,'is_rankable'=>1,'rankability_status'=>'rankable','status'=>'verified']);
    $job=$repo->create('synthetic-parser-cycle.zip',filesize($archive),1);$dir=Storage::job($job);copy($archive,$dir.'/bundle.zip');
    $repo->update($job,['phase'=>'prepare','status'=>'queued']);
    for($n=0;$n<100;$n++){
        $current=$repo->get($job);if($current['status']==='awaiting_approval'){break;}
        $result=(new Engine())->work();if(empty($result['worked'])){throw new RuntimeException(wp_json_encode($result));}
    }
    $current=$repo->get($job);
    check($current['status']==='awaiting_approval','actual Python parser/cycle ZIP passes PHP package validation and dry-run');
    check($current['meta']['package']['readiness']['profiles']['career_ready_candidates']===2,'source readiness is preserved through the real package reader');
    check((int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['bouts']}")===0,'dry-run keeps canonical bouts untouched');
    // Test safe writes with a frozen baseline; the separate backup tests cover actual restore.
    // This fixture never bypasses backup in application code.
    $meta=$current['meta'];$meta['baseline']=\MMAF\DataEngine\Services\RegularImport\DatabaseState::integrity();$meta['protected_baseline']=\MMAF\DataEngine\Services\RegularImport\DatabaseState::protectedState();$meta['calculation_input_baseline']=\MMAF\DataEngine\Services\RegularImport\DatabaseState::calculationRevision();$meta['backup']=['fixture_only'=>true];
    $repo->update($job,['meta'=>$meta,'approved_by'=>1,'writes_started'=>1,'phase'=>'results','status'=>'queued']);
    \MMAF\DataEngine\Services\RegularImport\DatabaseState::$calculationRevisionScans=0;
    // Regression for staging import #13: a statistics generation from before the canonical data changed.
    $guarded=WriteGuard::$worker;WriteGuard::$worker=true;
    try{$staleStats=\MMAF\DataEngine\Services\Operations\Calculation::create('stats',0,1,'import:'.$job.':stats');}finally{WriteGuard::$worker=$guarded;}
    $units=Worker::run(35,256,250);
    $current=$repo->get($job);
    check(in_array($current['status'],['completed','completed_with_review'],true) && !$current['error'],'one bounded worker finishes actual import, careers, statistics and final audit');
    $staleStatus=$wpdb->get_var($wpdb->prepare('SELECT status FROM '.\MMAF\DataEngine\Services\Operations\Schema::tables()['jobs'].' WHERE id=%d',$staleStats));
    check((int)($current['meta']['stats_restarts']??0)===1 && $staleStatus==='cancelled' && (int)($current['meta']['stats']['generation_id']??0)>$staleStats,'a statistics generation whose inputs changed before the import reached it is replaced instead of blocking the import');
    check(isset($current['meta']['protected_baseline']['publication_rows']),'final audit still accepts a job whose meta holds the older full protected baseline');
    check((int)($current['meta']['performance']['stats']['units']??0)>1 && \MMAF\DataEngine\Services\RegularImport\DatabaseState::$calculationRevisionScans===1 && ($current['meta']['calculation_needed']??null)===true,'the whole-table calculation input scan runs once per import, not on every statistics unit');
    $career=$wpdb->get_results($wpdb->prepare("SELECT status FROM {$t['fighter_career_coverage']} WHERE fighter_id IN (%d,%d)",$a['fighter_id'],$b['fighter_id']),ARRAY_A);
    check(count($career)===2 && array_column($career,'status')===['complete','complete'],'section evidence survives Python to PHP and confirms both fighter perspectives');
    check((int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['bout_sources']} WHERE source_bout_id='tapology_bout_94981301'")===1,'two source perspectives produce one canonical bout');
	// Regression for staging import #10: a recycled Tapology source ID with a
	// different participant pair is a review item, never an in-place replacement.
	Transaction::begin();
	try {
	$incidentSource='tapology_bout_1192678';
	$replacement=fixture_fighter(94981103,'Synthetic replacement participant',['is_public'=>1,'is_rankable'=>1,'rankability_status'=>'rankable','status'=>'verified']);
	$sourceBatch=null;$sourcePayload=null;$originalSource=null;
	foreach($repo->batches($job,'results') as $batch){
		$payload=\MMAF\DataEngine\Services\RegularImport\Package::payload($current,$batch);
		foreach((array)($payload['events']??[]) as $event){foreach((array)($event['bouts']??[]) as $bout){$candidate=(string)($bout['source_bout_id']??'');if($candidate!=='' && (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t['bout_sources']} WHERE source_bout_id=%s",$candidate))===1){$sourceBatch=$batch;$sourcePayload=$payload;$originalSource=$candidate;break 2;}}}
		if($sourcePayload){break;}
	}
	check($sourceBatch!==null && $sourcePayload!==null && $originalSource!==null,'fixture contains a canonical results source bout for the participant-identity regression');
	Repository::check($wpdb->update($t['bout_sources'],['source_bout_id'=>$incidentSource],['source_bout_id'=>$originalSource]));
	$canonicalBout=(int)$wpdb->get_var($wpdb->prepare("SELECT bout_id FROM {$t['bout_sources']} WHERE source_bout_id=%s",$incidentSource));
	$participantsBefore=$wpdb->get_col($wpdb->prepare("SELECT fighter_id FROM {$t['bout_participants']} WHERE bout_id=%d ORDER BY fighter_id",$canonicalBout));
	foreach ( $sourcePayload['events'] as &$event ) {
		foreach ( $event['bouts'] as &$bout ) {
			if ( ( $bout['source_bout_id'] ?? '' ) !== $originalSource ) {
				continue;
			}
			$bout['source_bout_id'] = $incidentSource;
			$bout['fighter_b'] = array_merge( (array) $bout['fighter_b'], array( 'name' => $replacement['display_name'], 'url' => $replacement['source_url'], 'source_fighter_id' => $replacement['source_fighter_id'] ) );
			$bout['identity_hash'] = hash( 'sha256', 'tapology_bout_1192678-recycled-participants' );
			$bout['content_hash'] = hash( 'sha256', 'tapology_bout_1192678-recycled-content' );
		}
		unset( $bout );
	}
	unset( $event );
	$identityConflict=(new \MMAF\DataEngine\Services\Import\ScraperJsonImportService())->import_json_string(wp_json_encode($sourcePayload),1);
	$conflictItem=$wpdb->get_row($wpdb->prepare("SELECT status,action,error_message FROM {$t['source_import_items']} WHERE import_run_id=%d AND item_type='bout' AND source_id=%s ORDER BY id DESC LIMIT 1",$identityConflict['summary']['import_run_id'],$incidentSource),ARRAY_A);
	check((int)$identityConflict['summary']['item_failures']===0 && (int)$identityConflict['summary']['needs_review_count']>0,'recycled source identity is handled as review instead of a failed batch record');
	check($conflictItem['status']==='needs_review' && $conflictItem['action']==='source_identity_conflict','source identity conflict is explicit and reviewable');
	check($participantsBefore===$wpdb->get_col($wpdb->prepare("SELECT fighter_id FROM {$t['bout_participants']} WHERE bout_id=%d ORDER BY fighter_id",$canonicalBout)),'source identity conflict never replaces canonical bout participants');
	} finally {
		Transaction::rollback();
	}
    check($units['bootstraps']===1 && $units['units']>1,'supported worker reuses one WordPress bootstrap for multiple atomic units');
    check((new Engine())->profileChanges($job)['snapshot_new']===2,'raw snapshot counters are separate from profile fact changes');
    check(!empty($current['meta']['performance']['stored_career']['units']),'phase performance is recorded durably');
    $draft=Processor::status()['calculation']['draft']['ranking_run_id']??0;
    $assessmentTable=\MMAF\DataEngine\Services\Scoring\Schema::tables()['assessments'];
    $draftVersion=$draft?$wpdb->get_var($wpdb->prepare("SELECT formula_version FROM {$t['ranking_runs']} WHERE id=%d",$draft)):null;
    check($draft && $draftVersion===\MMAF\DataEngine\Services\Formula\FormulaRegistry::current_version() && (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $assessmentTable WHERE ranking_run_id=%d AND fighter_id IN (%d,%d) AND status='main'",$draft,$a['fighter_id'],$b['fighter_id']))===2,'real parser → ZIP → import → frozen whole-career assessment → inactive v1.8 ranking draft covers both perspectives');
    $failed=$repo->create('synthetic-diagnostic.zip',filesize($archive),1);$failedDir=Storage::job($failed);copy($archive,$failedDir.'/bundle.zip');$repo->update($failed,['phase'=>'prepare','status'=>'queued']);
    for($n=0;$n<100;$n++){$candidate=$repo->get($failed);if($candidate['status']==='awaiting_approval'){break;}$result=(new Engine())->work();if(empty($result['worked'])){throw new RuntimeException(wp_json_encode($result));}}
    $candidate=$repo->get($failed);$failureMeta=$candidate['meta'];$failureMeta['baseline']=\MMAF\DataEngine\Services\RegularImport\DatabaseState::integrity();$failureMeta['protected_baseline']=\MMAF\DataEngine\Services\RegularImport\DatabaseState::protectedState();$failureMeta['backup']=['fixture_only'=>true];
    $runsBeforeFailure=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['source_import_runs']}");$repo->update($failed,['meta'=>$failureMeta,'approved_by'=>1,'writes_started'=>1,'phase'=>'results','status'=>'queued']);
    $stopImport=static function($jobId){if((int)$jobId===$GLOBALS['mmaf_diagnostic_job']){throw new RuntimeException('Synthetic deterministic checkpoint failure');}};$GLOBALS['mmaf_diagnostic_job']=$failed;add_action('mmaf_regular_import_before_checkpoint',$stopImport);
    try{Worker::run(35,256,1);}finally{remove_action('mmaf_regular_import_before_checkpoint',$stopImport);unset($GLOBALS['mmaf_diagnostic_job']);}
    $failedJob=$repo->get($failed);$failedBatch=$repo->nextBatch($failed,'results',false);$history=\MMAF\DataEngine\Services\RegularImport\Diagnostics::history($failed);
    check($failedJob['status']==='needs_attention' && empty($failedJob['error']['retryable']) && !empty($failedJob['error']['diagnostic']['diagnostic_id']),'a deterministic import failure stops without blind retries and retains a diagnostic ID');
    check($failedBatch && !(int)$failedBatch['completed'] && (int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['source_import_runs']}")===$runsBeforeFailure,'a failed batch rolls back its writes and leaves its checkpoint incomplete');
    check(count($history)===1 && ($history[0]['batch']['kind']??'')==='results' && (new Engine())->diagnose($failed)['artifacts']['next_batch_checksum'],'rollback diagnostics retain the failed batch and a verified resume artifact');
    $repo->update($failed,['status'=>'discarded']);
    if(getenv('MMAF_PIPELINE_METRICS')){file_put_contents(getenv('MMAF_PIPELINE_METRICS'),wp_json_encode(['worker'=>$units,'phases'=>$current['meta']['performance'],'source_readiness'=>$current['meta']['package']['readiness'],'environment'=>'isolated local synthetic database; two profiles; backup covered separately'],JSON_PRETTY_PRINT));}
    $receipt=Storage::read($dir.'/receipt.json');
    check(\MMAF\DataEngine\Services\RegularImport\Receipt::validate($receipt)['job_id']===$job,'committed destination receipt is accepted as a delta base');
    $wrong=$receipt;$wrong['destination_id']=str_repeat('0',64);
    try{\MMAF\DataEngine\Services\RegularImport\Receipt::validate($wrong);throw new RuntimeException('Foreign delta base accepted');}catch(\MMAF\DataEngine\Services\RegularImport\ImportException $e){check($e->reason==='delta_base','foreign destination base is rejected before writes');}
    $wrong=$receipt;$wrong['bundle_hash']=str_repeat('0',64);
    try{\MMAF\DataEngine\Services\RegularImport\Receipt::validate($wrong);throw new RuntimeException('Wrong base hash accepted');}catch(\MMAF\DataEngine\Services\RegularImport\ImportException $e){check($e->reason==='delta_base','incorrect committed bundle hash is rejected before writes');}
    $python=getenv('MMAF_TEST_PYTHON');if(!$python){throw new RuntimeException('Set MMAF_TEST_PYTHON for cross-language delta verification.');}
    $receiptPath=tempnam(sys_get_temp_dir(),'mmaf-delta-receipt-');file_put_contents($receiptPath,wp_json_encode($receipt));$temporary[]=$receiptPath;
    $deltaPath=$receiptPath.'.zip';$temporary[]=$deltaPath;
    $latest=getenv('MMAF_PIPELINE_LATEST');
    $process=proc_open([$python,__DIR__.'/build-delta-fixture.py',$latest,$receiptPath,$deltaPath],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    $output=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($process);
    check($code===0,'Python exports a delta using the real PHP receipt: '.$errors);
    $delta=$repo->create('synthetic-delta.zip',filesize($deltaPath),1);$deltaDir=Storage::job($delta);copy($deltaPath,$deltaDir.'/bundle.zip');$repo->update($delta,['phase'=>'prepare','status'=>'queued']);
    for($n=0;$n<100;$n++){$d=$repo->get($delta);if($d['status']==='awaiting_approval'){break;}$result=(new Engine())->work();if(empty($result['worked'])){throw new RuntimeException(wp_json_encode($result));}}
    $d=$repo->get($delta);
    check($d['status']==='awaiting_approval' && !$d['meta']['package']['counts']['results'] && !$d['meta']['package']['counts']['profiles'],'identical input becomes a valid empty delta across Python and PHP hashes');
    $dm=$d['meta'];$dm['baseline']=\MMAF\DataEngine\Services\RegularImport\DatabaseState::integrity();$dm['protected_baseline']=\MMAF\DataEngine\Services\RegularImport\DatabaseState::storeProtectedBaseline($delta,\MMAF\DataEngine\Services\RegularImport\DatabaseState::protectedState());$dm['calculation_input_baseline']=\MMAF\DataEngine\Services\RegularImport\DatabaseState::calculationRevision();$dm['backup']=['fixture_only'=>true];
    $runsBefore=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['ranking_runs']}");
    $repo->update($delta,['meta'=>$dm,'approved_by'=>1,'writes_started'=>1,'phase'=>'results','status'=>'queued']);\MMAF\DataEngine\Services\RegularImport\DatabaseState::$calculationRevisionScans=0;Worker::run(35,256,250);$d=$repo->get($delta);
    check(in_array($d['status'],['completed','completed_with_review'],true) && !empty($d['meta']['stats']['reused']) && \MMAF\DataEngine\Services\RegularImport\DatabaseState::$calculationRevisionScans===1 && (int)$wpdb->get_var("SELECT COUNT(*) FROM {$t['ranking_runs']}")===$runsBefore,'empty same-date delta reuses verified stats and creates no additional ranking draft');
    $stored=$d['meta']['protected_baseline'];$baselineFile=$deltaDir.'/protected-baseline.json';
    check(!isset($stored['publication_rows']) && isset($stored['publication_hash'],$stored['max_fighter_id'],$stored['publication_rows_sha256']) && is_file($baselineFile) && hash_equals($stored['publication_rows_sha256'],hash_file('sha256',$baselineFile)),'protected baseline rows live in the job file while meta keeps hashes, max_fighter_id and the file checksum');
    check(\MMAF\DataEngine\Services\RegularImport\DatabaseState::protectedStateMatches($stored,$delta) && \MMAF\DataEngine\Services\RegularImport\DatabaseState::protectedStateUnchanged($stored),'audit accepts the file-backed protected baseline');
    $baselineBytes=file_get_contents($baselineFile);
    Transaction::begin();
    try{
        $mode=$wpdb->get_var($wpdb->prepare("SELECT tracking_mode FROM {$t['fighters']} WHERE id=%d",$a['fighter_id']))==='paused'?'opponent_only':'paused';
        Repository::check($wpdb->update($t['fighters'],['is_rankable'=>0,'tracking_mode'=>$mode,'tracking_source'=>'ranking_disposition'],['id'=>$a['fighter_id']]));
        check(!\MMAF\DataEngine\Services\RegularImport\DatabaseState::protectedStateUnchanged($stored) && \MMAF\DataEngine\Services\RegularImport\DatabaseState::protectedStateMatches($stored,$delta),'approved disposition transition is verified row by row against the baseline file');
        Repository::check($wpdb->update($t['fighters'],['tracking_source'=>'manual'],['id'=>$a['fighter_id']]));
        check(!\MMAF\DataEngine\Services\RegularImport\DatabaseState::protectedStateMatches($stored,$delta),'a publication change outside the disposition policy fails against the baseline file');
        Repository::check($wpdb->update($t['fighters'],['tracking_source'=>'ranking_disposition'],['id'=>$a['fighter_id']]));
        // The rules end their own pause on new evidence; publication and a manual pause stay protected.
        $DS='MMAF\\DataEngine\\Services\\RegularImport\\DatabaseState';
        Repository::check($wpdb->update($t['fighters'],['tracking_mode'=>'paused'],['id'=>$a['fighter_id']]));
        $pausedBaseline=$DS::storeProtectedBaseline($delta,$DS::protectedState());
        $public=(int)$wpdb->get_var($wpdb->prepare("SELECT is_public FROM {$t['fighters']} WHERE id=%d",$a['fighter_id']));
        Repository::check($wpdb->query($wpdb->prepare("UPDATE {$t['fighters']} SET tracking_mode='normal',tracking_reason='normal',rankability_status='pending_review',tracking_revision=tracking_revision+1 WHERE id=%d",$a['fighter_id'])));
        check($DS::protectedStateMatches($pausedBaseline,$delta),'a fighter the rules paused may return to normal tracking on new evidence');
        Repository::check($wpdb->update($t['fighters'],['is_public'=>1-$public],['id'=>$a['fighter_id']]));
        check(!$DS::protectedStateMatches($pausedBaseline,$delta),'a return to normal tracking cannot change publication');
        Repository::check($wpdb->update($t['fighters'],['is_public'=>$public,'tracking_mode'=>'paused','tracking_source'=>'manual'],['id'=>$a['fighter_id']]));
        $manualPause=$DS::storeProtectedBaseline($delta,$DS::protectedState());
        Repository::check($wpdb->update($t['fighters'],['tracking_mode'=>'normal','tracking_source'=>'ranking_disposition'],['id'=>$a['fighter_id']]));
        check(!$DS::protectedStateMatches($manualPause,$delta),'the import cannot end a manual pause');
        Repository::check($wpdb->update($t['fighters'],['tracking_mode'=>$mode,'tracking_source'=>'ranking_disposition'],['id'=>$a['fighter_id']]));
        foreach(['rankability_status','display_name'] as $manualField){Repository::check($wpdb->insert($t['field_provenance'],['entity_type'=>'fighter','entity_id'=>$a['fighter_id'],'field_name'=>$manualField,'source_type'=>'manual_verified','locked'=>0,'created_at'=>gmdate('Y-m-d H:i:s')]));}
        $manualBaseline=\MMAF\DataEngine\Services\RegularImport\DatabaseState::storeProtectedBaseline($delta,\MMAF\DataEngine\Services\RegularImport\DatabaseState::protectedState());
        $status=$wpdb->get_var($wpdb->prepare("SELECT rankability_status FROM {$t['fighters']} WHERE id=%d",$a['fighter_id']))==='ineligible_loss_limit'?'ineligible_age':'ineligible_loss_limit';
        Repository::check($wpdb->query($wpdb->prepare("UPDATE {$t['fighters']} SET rankability_status=%s,tracking_revision=tracking_revision+1 WHERE id=%d",$status,$a['fighter_id'])));
        check(!\MMAF\DataEngine\Services\RegularImport\DatabaseState::protectedStateUnchanged($manualBaseline) && \MMAF\DataEngine\Services\RegularImport\DatabaseState::protectedStateMatches($manualBaseline,$delta),'an approved disposition may change a manually verified ranking flag');
        Repository::check($wpdb->update($t['fighters'],['display_name'=>'Changed '.$a['fighter_id']],['id'=>$a['fighter_id']]));
        check(!\MMAF\DataEngine\Services\RegularImport\DatabaseState::protectedStateMatches($manualBaseline,$delta),'any other manually verified field change still fails the audit');
        file_put_contents($baselineFile,$baselineBytes.' ');
        check(!\MMAF\DataEngine\Services\RegularImport\DatabaseState::protectedStateMatches($stored,$delta),'an altered baseline file fails the audit closed');
        unlink($baselineFile);
        check(!\MMAF\DataEngine\Services\RegularImport\DatabaseState::protectedStateMatches($stored,$delta),'a missing baseline file fails the audit closed');
    }finally{Transaction::rollback();file_put_contents($baselineFile,$baselineBytes);}
    $profile=(new ProfileStore())->for_fighter($a['fighter_id']);$raw=$profile['profile'];
    $invalid=$raw;$invalid['history_scope_verified']='false';$invalid['history_exhausted']='false';$adapted=ProfileStore::career_profile($invalid,$a['fighter_id']);
    check(!$adapted['history_scope_verified'] && !$adapted['history_exhausted'],'string false cannot masquerade as verified scope or complete history');
    check($adapted['rows'][0]['is_professional'] && ($adapted['rows'][0]['classification_evidence']??'')==='profile_dom_classification','independent row-level DOM classification survives an invalid profile-wide scope claim');
    $raw['last_attempt']=['at'=>gmdate('c',strtotime($profile['source_fetched_at'].' UTC')+1),'status'=>'failed_parse','error_reason'=>'Synthetic timeout'];
    (new ProfileStore())->put($raw,'tapology_fighter_profiles_v0_1');$saved=(new ProfileStore())->for_fighter($a['fighter_id']);
    check($saved['content_hash']===$profile['content_hash'] && $saved['last_attempt_status']==='failed_parse' && $saved['profile']['status']==='success','a newer failed attempt is visible without changing the retained success content hash');
    Processor::enqueue($a['fighter_id'],1,$job);
    check(!Processor::pending($job),'identical source and canonical context skip repeat preparation');
    $participant=$wpdb->get_row($wpdb->prepare("SELECT p.id,p.result_for_fighter FROM {$t['bout_participants']} p JOIN {$t['bout_sources']} s ON s.bout_id=p.bout_id WHERE s.source_bout_id='tapology_bout_94981301' AND p.fighter_id=%d",$b['fighter_id']),ARRAY_A);
    $wpdb->update($t['bout_participants'],['result_for_fighter'=>'win'],['id'=>$participant['id']]);
    Processor::enqueue($a['fighter_id'],1,$job);Processor::enqueue($b['fighter_id'],1,$job);
    check(Processor::pending($job)===2,'a shared opponent result correction invalidates both preparation contexts');
    try{\MMAF\DataEngine\Services\RegularImport\Receipt::validate($receipt);throw new RuntimeException('Changed destination base accepted');}catch(\MMAF\DataEngine\Services\RegularImport\ImportException $e){check($e->reason==='delta_base','canonical changes invalidate a previously valid delta base');}
    $calls=0;$result=Worker::run(35,256,2,static function()use(&$calls){++$calls;return ['worked'=>true];});
    check($calls===2 && $result['stop_reason']==='step_budget','worker stops at the explicit step budget');
    $flag=MMAF_OPERATIONS_DIR.'/writes-paused.flag';
    try{$calls=0;$result=Worker::run(35,256,3,static function()use(&$calls,$flag){++$calls;file_put_contents($flag,'fixture');return ['worked'=>true];});check($calls===1 && $result['stop_reason']==='protected_checkpoint','new release pause flag stops work between committed units');}finally{@unlink($flag);}
    $result=Worker::run(35,32,2,static function(){throw new RuntimeException('Memory guard did not stop before work.');});
    check($result['stop_reason']==='memory_budget' && !$result['worked'],'worker respects a memory ceiling before starting another unit');
    $result=Worker::run(1,256,3,static function(){usleep(1100000);return ['worked'=>true];});
    check($result['units']===1 && $result['stop_reason']==='time_budget','worker respects elapsed time between committed units');
    $table=$t['fighter_career_coverage'];
    for($n=0;$n<251;$n++){Repository::check($wpdb->insert($table,['fighter_id'=>94990000+$n,'status'=>'unavailable','accepted_bouts_count'=>0,'verified_at'=>gmdate('Y-m-d H:i:s')]));}
    $revision=\MMAF\DataEngine\Services\RegularImport\DatabaseState::calculationRevision();
    $wpdb->update($table,['accepted_bouts_count'=>1],['fighter_id'=>94990250]);
    check($revision!==\MMAF\DataEngine\Services\RegularImport\DatabaseState::calculationRevision(),'calculation digest covers pages beyond 250 career records with fighter_id cursors');
}finally{Transaction::rollback();WriteGuard::$worker=false;if($dir){Storage::removeTree($dir);}if($deltaDir){Storage::removeTree($deltaDir);}if($failedDir){Storage::removeTree($failedDir);}if($uploadDir){Storage::removeTree($uploadDir);}foreach($temporary as $file){@unlink($file);}wp_cache_flush();}
