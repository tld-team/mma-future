<?php
namespace MMAF\DataEngine\Services;

use MMAF\DataEngine\Migrations\Schema;
use MMAF\DataEngine\Repositories\RankingCurrentRepository;
use MMAF\DataEngine\Repositories\RankingRunRepository;
use MMAF\DataEngine\Services\Formula\FormulaRegistry;
use MMAF\DataEngine\Services\Formula\FormulaV15;
use MMAF\DataEngine\Services\Formula\FormulaV17;
use MMAF\DataEngine\Services\Formula\FormulaV18;
use MMAF\DataEngine\Support\DateTime;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RankingCalculatorService {
	private const VALID_BOUT_STATUSES = array( 'valid', 'completed' );
	private const BOARD_KEYS = array(
		'overall',
		'male',
		'female',
		'under_30',
		'over_30_to_34',
		'flyweight',
		'bantamweight',
		'featherweight',
		'lightweight',
		'welterweight',
		'middleweight',
		'light_heavyweight',
		'heavyweight',
		'women_strawweight',
		'women_flyweight',
		'women_bantamweight',
		'women_featherweight',
	);
	private const WEIGHT_BOARD_KEYS = array(
		'flyweight',
		'bantamweight',
		'featherweight',
		'lightweight',
		'welterweight',
		'middleweight',
		'light_heavyweight',
		'heavyweight',
		'women_strawweight',
		'women_flyweight',
		'women_bantamweight',
		'women_featherweight',
	);

	private RankingRunRepository $runs;
	private RankingCurrentRepository $rankings;
	private EligibilityService $eligibility;
	private FormulaV15|FormulaV17|FormulaV18 $formula;
	private AuditLogService $audit_log;
    private string $version;
    private array $config;

	public function __construct(?string $version=null) {
        $this->version=$version??FormulaRegistry::current_version();
		if(!in_array($this->version,['v1.5','v1.6','v1.7','v1.8','v1.9','v2.0','v2.1'],true)){throw new \InvalidArgumentException('Only v1.5, v1.6, v1.7, v1.8, v1.9 and v2.0 calculation engines are supported.');}
        $this->config=FormulaRegistry::config_for_version($this->version);
		$this->runs       = new RankingRunRepository();
		$this->rankings   = new RankingCurrentRepository();
		$this->eligibility = new EligibilityService();
		$this->formula    = FormulaRegistry::is_career_version( $this->version ) ? FormulaRegistry::career_formula( $this->version ) : (FormulaV17::VERSION === $this->version ? new FormulaV17() : new FormulaV15());
		$this->audit_log  = new AuditLogService();
	}

	public function calculate_draft( int $actor_user_id = 0, ?string $reference_date = null, string $reason = 'Manual draft ranking calculation' ): array {
		if(FormulaRegistry::is_career_version($this->version) && version_compare((string)get_option('mmaf_db_version','0'),'1.17.0','<')){throw new \RuntimeException('Migrate to schema 1.17.0 before '.$this->version.' calculation.');}
		if(in_array($this->version,['v1.6','v1.7'],true) && version_compare((string)get_option('mmaf_db_version','0'),'1.11.0','<')){throw new \RuntimeException('Migrate the additive schema before creating evidence-backed ranking drafts.');}
		\MMAF\DataEngine\Services\RegularImport\WriteGuard::assertAllowed();
		$reference_date = $reference_date ? $reference_date : current_time( 'Y-m-d' );
		$calculated_at  = DateTime::mysql_now();
		$config         = $this->config;
		$previous       = $this->runs->get_last_calculation_summary();
		$run_id         = $this->runs->create(
			$this->version,
			$config,
			$reference_date,
			$calculated_at,
			'draft',
			$reason
		);

		try {
			$result = $this->build_result( $run_id, $reference_date, $calculated_at );
			$written=$this->rankings->insert_draft_snapshots( $run_id, $result['rows'] );

			$summary = $result['summary'];
			$summary['ranked_rows'] = $written;
			$summary['status']      = 'completed';

			$this->runs->update(
				$run_id,
				array(
					'status' => 'completed',
					'notes'  => wp_json_encode( $summary ),
				)
			);
			$this->runs->set_last_calculation_summary( $summary );
			$this->audit_log->write(
				'ranking_calculated',
				'system',
				$run_id,
				$previous,
				$summary,
				$reason,
				$actor_user_id
			);

			return $summary;
		} catch ( \Throwable $error ) {
			$summary = array(
				'ranking_run_id'      => $run_id,
				'calculated_at'       => $calculated_at,
				'formula_version'     => $this->version,
				'reference_date'      => $reference_date,
				'status'              => 'failed',
				'eligible_fighters'   => 0,
				'ineligible_fighters' => 0,
				'ranked_rows'         => 0,
				'boards_generated'    => array(),
				'warnings_count'      => 0,
				'failed_reason'       => $error->getMessage(),
				'storage_strategy'    => $this->storage_strategy(),
			);

			$this->runs->update(
				$run_id,
				array(
					'status' => 'failed',
					'notes'  => wp_json_encode( $summary ),
				)
			);
			$this->runs->set_last_calculation_summary( $summary );

			throw $error;
		}
	}

	private function build_result( int $run_id, string $reference_date, string $calculated_at ): array {
        $ranked=[];$summary=[];
        foreach($this->runs->fighter_batches_with_stats() as $fighters){
            $result=$this->score_batch($fighters,$reference_date,$calculated_at,$run_id);
            foreach($result['rows'] as $item){$ranked[]=$item;}
            foreach($result['summary'] as $key=>$value){
                if(in_array($key,['eligible_fighters','ineligible_fighters','provisional_fighters','calculated_fighters','trusted_ranked_fighters','excluded_insufficient_sample','missing_prefight_count','warnings_count'],true)){$summary[$key]=($summary[$key]??0)+$value;}
                elseif(in_array($key,['eligibility_reasons','structural_warnings'],true)){foreach($value as $reason=>$count){$summary[$key][$reason]=($summary[$key][$reason]??0)+$count;}}
                else{$summary[$key]=$value;}
            }
        }
        $this->sort_ranked($ranked);
        return ['rows'=>$this->rows_for_boards($ranked),'summary'=>$summary+['ranking_run_id'=>$run_id,'calculated_at'=>$calculated_at,'formula_version'=>$this->version,'reference_date'=>$reference_date,'status'=>'draft','is_active'=>0,'ranked_rows'=>0,'boards_generated'=>self::BOARD_KEYS]];
    }

	public function score_batch( array $fighters, string $reference_date, string $calculated_at, int $run_id=0 ): array {
		if(FormulaRegistry::is_career_version($this->version)){return $this->score_career_batch($fighters,$reference_date,$calculated_at,$run_id);}
		if($this->version===FormulaV17::VERSION){return $this->score_hybrid_batch($fighters,$reference_date,$calculated_at,$run_id);}
        if($this->version===\MMAF\DataEngine\Services\Formula\FormulaV16::VERSION){return $this->score_period_batch($fighters,$reference_date,$calculated_at,$run_id);}
		$ranked              = array();
		$eligible_count      = 0;
		$ineligible_count    = 0;
		$calculated_count    = 0;
		$excluded_insufficient_sample = 0;
		$min_scoring_bouts   = (int) ( $this->config['eligibility']['min_scoring_bouts'] ?? 1 );
		$total_missing_prefight = 0;
		$total_warnings      = 0;
		$structural_warnings = array();
		$eligibility_reasons = array();

		foreach ([$fighters] as $fighters) {
			$eligible_ids=[];
			foreach ($fighters as $candidate) { if (!empty($this->eligibility->evaluate($candidate,$this->stats_from_row($candidate),$reference_date,null,false,$this->version)['eligible_for_calculation'])) { $eligible_ids[]=(int)$candidate['id']; } }
			$source_types=$eligible_ids?$this->runs->source_types_by_fighter($eligible_ids):[];
			$scoring_items=$eligible_ids?$this->scoring_items_by_fighter($eligible_ids):[];
		foreach ( $fighters as $fighter ) {
			$fighter_id = (int) $fighter['id'];
			$stats      = $this->stats_from_row( $fighter );
			$evaluation = $this->eligibility->evaluate( $fighter, $stats, $reference_date, null, false, $this->version );
			$warnings   = $evaluation['warnings'];

			foreach ( $evaluation['reasons'] as $reason ) {
				if ( ! isset( $eligibility_reasons[ $reason ] ) ) {
					$eligibility_reasons[ $reason ] = 0;
				}
				++$eligibility_reasons[ $reason ];
			}

			if ( empty( $evaluation['eligible_for_calculation'] ) ) {
				++$ineligible_count;
				$total_warnings += count( $warnings );
				continue;
			}

			$calculation = $this->score_fighter( $fighter, $stats, $evaluation, $scoring_items[ $fighter_id ] ?? array(), $source_types[ $fighter_id ] ?? array(), $calculated_at );
			$warnings    = array_values( array_unique( array_merge( $warnings, $calculation['warnings'] ) ) );
			$total_warnings += count( $warnings );
			++$calculated_count;
			$total_missing_prefight += (int) $calculation['source_summary']['prefight_records_missing_count'];
			$actual_sample_size = (int) $calculation['breakdown']['sample_size'];

			if ( $actual_sample_size < $min_scoring_bouts ) {
				++$ineligible_count;
				++$excluded_insufficient_sample;
				if ( ! isset( $eligibility_reasons['insufficient_sample_size'] ) ) {
					$eligibility_reasons['insufficient_sample_size'] = 0;
				}
				++$eligibility_reasons['insufficient_sample_size'];
				continue;
			}

			if ( empty( $evaluation['eligible_for_current_ranking'] ) ) {
				++$ineligible_count;
				if ( in_array( 'insufficient_sample_size', (array) $evaluation['reasons'], true ) ) {
					++$excluded_insufficient_sample;
				}
				continue;
			}

			++$eligible_count;

			$ranked[] = array(
				'fighter'      => $fighter,
				'stats'        => $stats,
				'total_score'  => $calculation['breakdown']['total_score'],
				'raw_score'    => $calculation['breakdown']['raw_score'],
				'normalized_score' => null,
				'confidence_score' => null,
				'sample_size'  => $calculation['breakdown']['sample_size'],
				'quality_flags'=> $calculation['quality_flags'],
				'breakdown'    => $calculation['breakdown'],
				'eligibility'  => $evaluation,
				'warnings'     => $warnings,
				'source_summary' => $calculation['source_summary'],
			);
		}

		}

		$rows = $ranked;

		$summary = array(
			'ranking_run_id'      => $run_id,
			'calculated_at'       => $calculated_at,
			'formula_version'     => $this->version,
			'reference_date'      => $reference_date,
			'status'              => 'draft',
			'is_active'           => 0,
			'eligible_fighters'   => $eligible_count,
			'ineligible_fighters' => $ineligible_count,
			'calculated_fighters' => $calculated_count,
			'trusted_ranked_fighters' => $eligible_count,
			'excluded_insufficient_sample' => $excluded_insufficient_sample,
			'missing_prefight_count' => $total_missing_prefight,
			'ranked_rows'         => 0,
			'boards_generated'    => self::BOARD_KEYS,
			'warnings_count'      => $total_warnings,
			'eligibility_reasons' => $eligibility_reasons,
			'structural_warnings' => array_filter( $structural_warnings ),
			'storage_strategy'    => $this->storage_strategy(),
		);

		return array(
			'rows'    => $rows,
			'summary' => $summary,
		);
	}

    private function score_period_batch(array $fighters,string $reference_date,string $calculated_at,int $run_id): array {
        $records=(new \MMAF\DataEngine\Services\Scoring\CareerRecords())->for_fighters(array_column($fighters,'id'));
        $ids=[];$preliminary=[];
        foreach($fighters as $fighter){
            $id=(int)$fighter['id'];$career=$records[$id]??null;
			$preliminary[$id]=$this->hard_ineligibility($this->eligibility->evaluate($fighter,$this->stats_from_row($fighter),$reference_date,($career['status']??'')==='accepted'?$career['record']:null,true,$this->version));
            if(!$preliminary[$id]){$ids[]=$id;}
        }
        $histories=[];foreach((new \MMAF\DataEngine\Repositories\FighterStatsRepository())->history_for_fighters($ids) as $row){$histories[(int)$row['fighter_id']][]=$row;}
        $items=$ids?$this->scoring_items_by_fighter($ids):[];$sources=$ids?$this->runs->source_types_by_fighter($ids):[];
        $period=new \MMAF\DataEngine\Services\Scoring\PeriodAssessment();$rows=[];$assessments=[];
        $summary=['ranking_run_id'=>$run_id,'calculated_at'=>$calculated_at,'formula_version'=>$this->version,'reference_date'=>$reference_date,'status'=>'draft','is_active'=>0,'eligible_fighters'=>0,'ineligible_fighters'=>0,'provisional_fighters'=>0,'calculated_fighters'=>0,'trusted_ranked_fighters'=>0,'excluded_insufficient_sample'=>0,'missing_prefight_count'=>0,'warnings_count'=>0,'ranked_rows'=>0,'boards_generated'=>self::BOARD_KEYS,'eligibility_reasons'=>[],'structural_warnings'=>[],'storage_strategy'=>'Immutable career and period inputs; main board snapshots and separate provisional assessments.'];
        foreach($fighters as $fighter){
            $id=(int)$fighter['id'];$career=$records[$id]??null;$history=$histories[$id]??[];
            $stats=$period::stats($history,$reference_date);
			$evaluation=$this->eligibility->evaluate($fighter,$stats,$reference_date,($career['status']??'')==='accepted'?$career['record']:null,true,$this->version);
            $hard=array_values(array_unique(array_merge($preliminary[$id],$this->hard_ineligibility($evaluation))));
            $assessment=$hard?['status'=>'ineligible','period'=>['start'=>\MMAF\DataEngine\Services\Formula\FormulaV16::PERIOD_START,'end'=>$reference_date,'inclusive'=>true],'sample_size'=>$stats['wins']+$stats['losses'],'period_stats'=>$stats,'coverage'=>'not_assessed','verified_at'=>null,'career_verified_at'=>$career['verified_at']??null,'reasons'=>array_values($hard),'warnings'=>[],'total_score'=>null,'rank_position'=>null,'input_profile_hash'=>null]:$period->evaluate($id,$history,$career,$reference_date,$calculated_at);
            $source_inputs=$assessment['_source_inputs']??null;unset($assessment['_source_inputs']);
            // Source roster signals remain evidence only. UFC exclusion starts with a
            // durable signing event (fighters.in_ufc): an administrator's confirmation, or
            // the automatic rules in UfcSigningService::auto_resolve() once switched on.
            $assessment['reasons']=array_values(array_unique(array_merge($assessment['reasons'],$evaluation['reasons'])));
            if($hard){$assessment['status']='ineligible';}
            elseif($assessment['reasons']){$assessment['status']='provisional';}
            $accepted_ids=array_column(array_filter($history,[$period,'accepted']),'bout_id');
            $scoring=array_values(array_filter($items[$id]??[],static fn($item)=>in_array($item['bout_id'],$accepted_ids,true) && $period::valid_date($item['event_date']??null) && $item['event_date']>=\MMAF\DataEngine\Services\Formula\FormulaV16::PERIOD_START && $item['event_date']<=$reference_date));
            $assessment['sample_size']=count($scoring);
            if(!$scoring){$assessment['reasons']=array_values(array_unique(array_merge($assessment['reasons'],['insufficient_sample_size'])));}
            if(!$scoring || $evaluation['age']===null){$assessment['status']=$hard?'ineligible':'provisional';}
            $can_score=$scoring && $evaluation['age']!==null;
            $calculation=$can_score?$this->score_fighter($fighter,$stats,$evaluation,$scoring,$sources[$id]??[],$calculated_at):null;
            $assessment['total_score']=$calculation?$calculation['breakdown']['total_score']:null;
            $assessment['warnings']=array_values(array_unique(array_merge($assessment['warnings'],$evaluation['warnings'],$calculation['warnings']??[])));
            $assessment['eligibility']=$evaluation;
            $assessment['career_record_used']=$career['record']??null;
            $assessments[$id]=$assessment;
            $assessment['boards']=[];foreach(self::BOARD_KEYS as $board){if($this->item_matches_board(['fighter'=>$fighter,'eligibility'=>$evaluation],$board)){$assessment['boards'][]=$board;}}
            $period->save($run_id,$id,$assessment,['career_record'=>$career,'recorded_stats'=>$this->stats_from_row($fighter),'period_stats'=>$stats,'fighter'=>$fighter,'accepted_period_bouts'=>$scoring,'breakdown'=>$calculation['breakdown']??null,'profile_hash'=>$assessment['input_profile_hash'],'source_evidence'=>$source_inputs,'formula_config'=>$this->config],$calculated_at);
            ++$summary[$assessment['status']==='main'?'eligible_fighters':($assessment['status']==='provisional'?'provisional_fighters':'ineligible_fighters')];
            $summary['warnings_count']+=count($assessment['warnings']);
            if($calculation){++$summary['calculated_fighters'];$summary['missing_prefight_count']+=$calculation['source_summary']['prefight_records_missing_count'];}
            foreach($assessment['reasons'] as $reason){$summary['eligibility_reasons'][$reason]=($summary['eligibility_reasons'][$reason]??0)+1;}
            if(in_array('insufficient_sample_size',$assessment['reasons'],true)){++$summary['excluded_insufficient_sample'];}
            if($assessment['status']!=='main' || !$calculation){continue;}
            $calculation['source_summary']['career_record']=$career;$calculation['source_summary']['scoring_assessment']=$assessment;
            $calculation['quality_flags']=array_values(array_diff($calculation['quality_flags'],['provisional_sample_size']));
            if($assessment['sample_size']<3){$calculation['quality_flags'][]='small_scoring_sample';}
            ++$summary['trusted_ranked_fighters'];
            $rows[]=['fighter'=>$fighter,'stats'=>$stats,'total_score'=>$assessment['total_score'],'raw_score'=>$calculation['breakdown']['raw_score'],'normalized_score'=>null,'confidence_score'=>null,'sample_size'=>$assessment['sample_size'],'quality_flags'=>$calculation['quality_flags'],'breakdown'=>$calculation['breakdown'],'eligibility'=>$evaluation,'warnings'=>$assessment['warnings'],'source_summary'=>$calculation['source_summary']];
        }
        return ['rows'=>$rows,'summary'=>$summary,'assessments'=>$assessments];
    }

	private function score_hybrid_batch( array $fighters, string $reference_date, string $calculated_at, int $run_id ): array {
		$ids = array_map( 'intval', array_column( $fighters, 'id' ) );
		$career_records = new \MMAF\DataEngine\Services\Scoring\CareerRecords();
		$records = $career_records->for_fighters( $ids );
		$known_records = $career_records->known_for_fighters( $ids );
		$other_sports = \MMAF\DataEngine\Services\OtherSports::states( $ids );
		$histories = array();
		foreach ( ( new \MMAF\DataEngine\Repositories\FighterStatsRepository() )->history_for_fighters( $ids ) as $row ) {
			$histories[ (int) $row['fighter_id'] ][] = $row;
		}
		$items = $ids ? $this->scoring_items_by_fighter( $ids ) : array();
		$sources = $ids ? $this->runs->source_types_by_fighter( $ids ) : array();
		$hybrid = new \MMAF\DataEngine\Services\Scoring\HybridAssessment();
		$rows = array();
		$assessments = array();
		$summary = array(
			'ranking_run_id' => $run_id,
			'calculated_at' => $calculated_at,
			'formula_version' => $this->version,
			'reference_date' => $reference_date,
			'status' => 'draft',
			'is_active' => 0,
			'eligible_fighters' => 0,
			'ineligible_fighters' => 0,
			'provisional_fighters' => 0,
			'calculated_fighters' => 0,
			'trusted_ranked_fighters' => 0,
			'excluded_insufficient_sample' => 0,
			'missing_prefight_count' => 0,
			'warnings_count' => 0,
			'ranked_rows' => 0,
			'boards_generated' => self::BOARD_KEYS,
			'eligibility_reasons' => array(),
			'structural_warnings' => array(),
			'storage_strategy' => 'Immutable accepted career aggregate plus verified recent-period inputs; final score only for complete main assessments.',
		);

		foreach ( $fighters as $fighter ) {
			$id = (int) $fighter['id'];
			$fighter['other_sports_review_open'] = 'open' === ( $other_sports[ $id ] ?? null );
			$career = $records[ $id ] ?? null;
			$history = $histories[ $id ] ?? array();
			$accepted_ids = array_map(
				'intval',
				array_column(
					array_filter( $history, array( \MMAF\DataEngine\Services\Scoring\PeriodAssessment::class, 'accepted' ) ),
					'bout_id'
				)
			);
			$scoring = array_values(
				array_filter(
					$items[ $id ] ?? array(),
					static fn( $item ) => in_array( (int) $item['bout_id'], $accepted_ids, true )
						&& \MMAF\DataEngine\Services\Scoring\PeriodAssessment::valid_date( $item['event_date'] ?? null )
						&& $item['event_date'] >= FormulaV17::PERIOD_START
						&& $item['event_date'] <= $reference_date
				)
			);

			$assessment = $hybrid->evaluate( $id, $history, $career, $scoring, $reference_date, $calculated_at );
			$source_inputs = $assessment['_source_inputs'] ?? null;
			unset( $assessment['_source_inputs'] );

			$period_stats = $assessment['period_record'];
			$eligibility_stats = $period_stats;
			$eligibility_stats['last_fight_date'] = $assessment['last_professional_fight_date'];
			$eligibility_stats['calculated_at'] = $calculated_at;
			$evaluation = $this->eligibility->evaluate(
				$fighter,
				$eligibility_stats,
				$reference_date,
				( $career['status'] ?? '' ) === 'accepted' ? $career['record'] : null,
				true,
				$this->version,
				$known_records[ $id ]['record'] ?? null
			);
			$hard = $this->hard_ineligibility( $evaluation );
			$assessment['reasons'] = array_values( array_unique( array_merge( $assessment['reasons'], $evaluation['reasons'] ) ) );
			$assessment['eligibility'] = $evaluation;

			$calculation = null;
			$invalid_historical = array_intersect(
				$assessment['reasons'],
				array( 'career_period_record_conflict', 'historical_record_conflict', 'career_period_snapshot_mismatch', 'career_snapshot_after_reference_date', 'period_snapshot_after_reference_date' )
			);
			if ( null !== $evaluation['age'] && is_array( $assessment['historical_record'] ) && ! $invalid_historical ) {
				$calculation = $this->score_fighter( $fighter, $eligibility_stats, $evaluation, $scoring, $sources[ $id ] ?? array(), $calculated_at );
				$calculation = $this->add_historical_base( $calculation, $assessment );
				$assessment['historical_base_points'] = $calculation['breakdown']['historical_base_points'];
				$assessment['period_base_points'] = $calculation['breakdown']['period_base_points'];
				$assessment['career_base_points'] = $calculation['breakdown']['career_base_points'];
				$assessment['period_finishes_points'] = $calculation['breakdown']['finishes_points'];
				$assessment['period_opponent_differential_points'] = $calculation['breakdown']['opponent_differential_points'];
				$assessment['period_loss_quality_penalty_points'] = $calculation['breakdown']['loss_quality_penalty_points'];
				$assessment['age_adjustment_points'] = $calculation['breakdown']['age_adjustment_points'];
				$assessment['known_points'] = $calculation['breakdown']['known_points'];
				++$summary['calculated_fighters'];
				$summary['missing_prefight_count'] += (int) $calculation['source_summary']['prefight_records_missing_count'];
			}

			if ( $hard ) {
				$assessment['status'] = 'ineligible';
			} elseif ( $assessment['reasons'] ) {
				$assessment['status'] = 'provisional';
			} else {
				$assessment['status'] = 'main';
			}
			$assessment['total_score'] = 'main' === $assessment['status'] && $calculation ? $calculation['breakdown']['total_score'] : null;
			$assessment['warnings'] = array_values( array_unique( array_merge( $assessment['warnings'], $evaluation['warnings'], $calculation['warnings'] ?? array() ) ) );
			$assessment['boards'] = array();
			foreach ( self::BOARD_KEYS as $board ) {
				if ( $this->item_matches_board( array( 'fighter' => $fighter, 'eligibility' => $evaluation ), $board ) ) {
					$assessment['boards'][] = $board;
				}
			}
			$assessments[ $id ] = $assessment;

			$hybrid->save(
				$run_id,
				$id,
				$assessment,
				array(
					'career_record' => $career,
					'recorded_stats' => $this->stats_from_row( $fighter ),
					'period_stats' => $period_stats,
					'historical_record' => $assessment['historical_record'],
					'fighter' => $fighter,
					'accepted_period_bouts' => $scoring,
					'breakdown' => $calculation['breakdown'] ?? null,
					'profile_hash' => $assessment['input_profile_hash'],
					'source_evidence' => $source_inputs,
					'formula_config' => $this->config,
				),
				$calculated_at
			);

			++$summary[ 'main' === $assessment['status'] ? 'eligible_fighters' : ( 'provisional' === $assessment['status'] ? 'provisional_fighters' : 'ineligible_fighters' ) ];
			$summary['warnings_count'] += count( $assessment['warnings'] );
			foreach ( $assessment['reasons'] as $reason ) {
				$summary['eligibility_reasons'][ $reason ] = ( $summary['eligibility_reasons'][ $reason ] ?? 0 ) + 1;
			}

			if ( 'main' !== $assessment['status'] || ! $calculation ) {
				continue;
			}

			$calculation['source_summary']['career_record'] = $career;
			$calculation['source_summary']['scoring_assessment'] = $assessment;
			$calculation['quality_flags'] = array_values( array_diff( $calculation['quality_flags'], array( 'provisional_sample_size', 'insufficient_sample_size' ) ) );
			if ( $assessment['sample_size'] > 0 && $assessment['sample_size'] < 3 ) {
				$calculation['quality_flags'][] = 'small_scoring_sample';
			}
			++$summary['trusted_ranked_fighters'];
			$rows[] = array(
				'fighter' => $fighter,
				'stats' => $eligibility_stats,
				'total_score' => $assessment['total_score'],
				'raw_score' => $calculation['breakdown']['raw_score'],
				'normalized_score' => null,
				'confidence_score' => null,
				'sample_size' => $assessment['sample_size'],
				'quality_flags' => array_values( array_unique( $calculation['quality_flags'] ) ),
				'breakdown' => $calculation['breakdown'],
				'eligibility' => $evaluation,
				'warnings' => $assessment['warnings'],
				'source_summary' => $calculation['source_summary'],
			);
		}

		return array( 'rows' => $rows, 'summary' => $summary, 'assessments' => $assessments );
	}

	private function score_career_batch( array $fighters, string $reference_date, string $calculated_at, int $run_id ): array {
		$ids = array_map( 'intval', array_column( $fighters, 'id' ) );
		$career_records = new \MMAF\DataEngine\Services\Scoring\CareerRecords();
		$records = $career_records->for_fighters( $ids );
		$known_records = $career_records->known_for_fighters( $ids );
		$other_sports = \MMAF\DataEngine\Services\OtherSports::states( $ids );
		$histories = array();
		foreach ( ( new \MMAF\DataEngine\Repositories\FighterStatsRepository() )->history_for_fighters( $ids ) as $row ) {
			$histories[ (int) $row['fighter_id'] ][] = $row;
		}
		$items = $ids ? $this->scoring_items_by_fighter( $ids ) : array();
		$sources = $ids ? $this->runs->source_types_by_fighter( $ids ) : array();
		$hybrid = new \MMAF\DataEngine\Services\Scoring\CareerAssessment( $this->version );
		$rows = array();
		$assessments = array();
		$summary = array(
			'ranking_run_id' => $run_id,
			'calculated_at' => $calculated_at,
			'formula_version' => $this->version,
			'reference_date' => $reference_date,
			'status' => 'draft',
			'is_active' => 0,
			'eligible_fighters' => 0,
			'ineligible_fighters' => 0,
			'provisional_fighters' => 0,
			'calculated_fighters' => 0,
			'trusted_ranked_fighters' => 0,
			'excluded_insufficient_sample' => 0,
			'missing_prefight_count' => 0,
			'warnings_count' => 0,
			'ranked_rows' => 0,
			'boards_generated' => self::BOARD_KEYS,
			'eligibility_reasons' => array(),
			'structural_warnings' => array(),
			'storage_strategy' => 'Immutable accepted whole-career bouts and independent aggregate control; final score only for complete main assessments.',
		);

		foreach ( $fighters as $fighter ) {
			$id = (int) $fighter['id'];
			$fighter['other_sports_review_open'] = 'open' === ( $other_sports[ $id ] ?? null );
			$career = $records[ $id ] ?? null;
			$history = $histories[ $id ] ?? array();
			$accepted_ids = array_map(
				'intval',
				array_column(
					array_filter( $history, array( \MMAF\DataEngine\Services\Scoring\CareerAssessment::class, 'accepted' ) ),
					'bout_id'
				)
			);
			$scoring = array_values(
				array_filter(
					$items[ $id ] ?? array(),
					static fn( $item ) => in_array( (int) $item['bout_id'], $accepted_ids, true )
						&& \MMAF\DataEngine\Services\Scoring\CareerAssessment::valid_date( $item['event_date'] ?? null )
						&& $item['event_date'] <= $reference_date
				)
			);

			$assessment = $hybrid->evaluate( $id, $history, $career, $scoring, $reference_date, $calculated_at );
			$source_inputs = $assessment['_source_inputs'] ?? null;
			unset( $assessment['_source_inputs'] );

			$career_stats = $assessment['career_stats'];
			$eligibility_stats = $career_stats;
			$eligibility_stats['last_fight_date'] = $assessment['last_professional_fight_date'];
			$eligibility_stats['calculated_at'] = $calculated_at;
			$evaluation = $this->eligibility->evaluate(
				$fighter,
				$eligibility_stats,
				$reference_date,
				( $career['status'] ?? '' ) === 'accepted' ? $career['record'] : null,
				true,
				$this->version,
				$known_records[ $id ]['record'] ?? null
			);
			$hard = $this->hard_ineligibility( $evaluation );
			$assessment['reasons'] = array_values( array_unique( array_merge( $assessment['reasons'], $evaluation['reasons'] ) ) );
			$assessment['eligibility'] = $evaluation;

            $calculation = $this->score_fighter($fighter,$eligibility_stats,$evaluation,$scoring,$sources[$id]??[],$calculated_at);
            $calculation['breakdown']['score_scope']=FormulaV18::SCOPE;
            $calculation['breakdown']['career_stats']=$career_stats;
            $calculation['breakdown']['detail_coverage']=$assessment['detail_coverage'];
            $assessment['known_points']=$calculation['breakdown']['total_score'];
            $calculation['breakdown']['known_points']=$assessment['known_points'];
            ++$summary['calculated_fighters'];
            $summary['missing_prefight_count']+=(int)$calculation['source_summary']['prefight_records_missing_count'];

			if ( $hard ) {
				$assessment['status'] = 'ineligible';
			} elseif ( $assessment['reasons'] ) {
				$assessment['status'] = 'provisional';
			} else {
				$assessment['status'] = 'main';
			}
			$assessment['total_score'] = 'main' === $assessment['status'] && $calculation ? $calculation['breakdown']['total_score'] : null;
			$assessment['warnings'] = array_values( array_unique( array_diff(
				array_merge( $assessment['warnings'], $evaluation['warnings'], $calculation['warnings'] ?? array() ),
				array( 'missing_method_category', 'missing_prefight_record', 'no_countable_fights' )
			) ) );
			$assessment['boards'] = array();
			foreach ( self::BOARD_KEYS as $board ) {
				if ( $this->item_matches_board( array( 'fighter' => $fighter, 'eligibility' => $evaluation ), $board ) ) {
					$assessment['boards'][] = $board;
				}
			}
            $assessment['score']=$assessment['total_score'];
            $assessment['raw_score']=$assessment['total_score'];
            if($assessment['status']!=='main'){$calculation['breakdown']['raw_score']=null;$calculation['breakdown']['total_score']=null;}
            $inputs=['contract_version'=>2,'reference_date'=>$reference_date,'calculated_at'=>$calculated_at,
                'career_record'=>$career,'career_stats'=>$career_stats,'fighter'=>$fighter,
                'accepted_career_bouts'=>array_values(array_filter($history,static fn($row)=>\MMAF\DataEngine\Services\Scoring\CareerAssessment::accepted($row) && \MMAF\DataEngine\Services\Scoring\CareerAssessment::valid_date($row['event_date']??null) && $row['event_date']<=$reference_date)),
                'scoring_bouts'=>$scoring,'breakdown'=>$calculation['breakdown'],'source_evidence'=>$source_inputs,'formula_config'=>$this->config];
            $assessment['input_hash']=\MMAF\DataEngine\Services\Scoring\CareerAssessment::input_hash($inputs);
            $assessment['breakdown']=$calculation['breakdown'];
            $assessments[$id]=$assessment;
            $hybrid->save($run_id,$id,$assessment,$inputs,$calculated_at);

			++$summary[ 'main' === $assessment['status'] ? 'eligible_fighters' : ( 'provisional' === $assessment['status'] ? 'provisional_fighters' : 'ineligible_fighters' ) ];
			$summary['warnings_count'] += count( $assessment['warnings'] );
			foreach ( $assessment['reasons'] as $reason ) {
				$summary['eligibility_reasons'][ $reason ] = ( $summary['eligibility_reasons'][ $reason ] ?? 0 ) + 1;
			}

			if ( 'main' !== $assessment['status'] || ! $calculation ) {
				continue;
			}

			$calculation['source_summary']['career_record'] = $career;
			$calculation['source_summary']['scoring_assessment'] = $assessment;
			$calculation['quality_flags'] = array_values( array_diff( $calculation['quality_flags'], array( 'provisional_sample_size', 'insufficient_sample_size' ) ) );
			if ( $assessment['sample_size'] > 0 && $assessment['sample_size'] < 3 ) {
				$calculation['quality_flags'][] = 'small_scoring_sample';
			}
			++$summary['trusted_ranked_fighters'];
			$rows[] = array(
				'fighter' => $fighter,
				'stats' => $eligibility_stats,
				'total_score' => $assessment['total_score'],
				'raw_score' => $calculation['breakdown']['raw_score'],
				'normalized_score' => null,
				'confidence_score' => null,
				'sample_size' => $assessment['sample_size'],
				'quality_flags' => array_values( array_unique( $calculation['quality_flags'] ) ),
				'breakdown' => $calculation['breakdown'],
				'eligibility' => $evaluation,
				'warnings' => $assessment['warnings'],
				'source_summary' => $calculation['source_summary'],
			);
		}

		return array( 'rows' => $rows, 'summary' => $summary, 'assessments' => $assessments );
	}

	private function add_historical_base( array $calculation, array $assessment ): array {
		$formula = new FormulaV17();
		$historical_points = $formula->historical_base_points( $assessment['historical_record'] );
		$period_points = $formula->historical_base_points( $assessment['period_record'] );
		$career_points = $formula->historical_base_points( $assessment['career_record_used'] );
		$scored_period_base = (float) $calculation['breakdown']['base_record_points'];
		$known_points = round( (float) $calculation['breakdown']['total_score'] - $scored_period_base + $career_points, 3 );
		$calculation['breakdown']['historical_record'] = $assessment['historical_record'];
		$calculation['breakdown']['period_record'] = $assessment['period_record'];
		$calculation['breakdown']['career_record'] = $assessment['career_record_used'];
		$calculation['breakdown']['historical_base_points'] = $historical_points;
		$calculation['breakdown']['period_base_points'] = $period_points;
		$calculation['breakdown']['career_base_points'] = $career_points;
		$calculation['breakdown']['period_wins_points'] = $formula->base_record_points( 'win' ) * (int) ( $assessment['period_record']['wins'] ?? 0 );
		$calculation['breakdown']['period_losses_points'] = $formula->base_record_points( 'loss' ) * (int) ( $assessment['period_record']['losses'] ?? 0 );
		$calculation['breakdown']['base_record_points'] = $calculation['breakdown']['career_base_points'];
		$calculation['breakdown']['known_points'] = $known_points;
		$calculation['breakdown']['raw_score'] = $known_points;
		$calculation['breakdown']['total_score'] = $known_points;
		$calculation['breakdown']['score_scope'] = FormulaV17::SCOPE;
		$calculation['warnings'] = array_values( array_diff( $calculation['warnings'], array( 'no_countable_fights' ) ) );

		return $calculation;
	}

    private function hard_ineligibility(array $evaluation): array {
		$hard = ['deleted_soft','not_rankable_flag','rankability_status_not_rankable','ineligible_too_many_fights','ineligible_loss_limit','ineligible_ufc','ineligible_age_35_plus','tracking_mode_paused','tracking_mode_opponent_only'];
		if ( FormulaRegistry::uses_known_points( $this->version ) ) {
			$hard[] = 'ineligible_inactive_24_months';
			$hard[] = 'insufficient_career_sample_size';
		}
		return array_values(array_filter($evaluation['reasons'],static fn($r)=>in_array($r,$hard,true) || strpos($r,'ineligible_status_')===0));
    }
	private function rows_for_boards( array $ranked ): \Generator {

		foreach ( self::BOARD_KEYS as $board_key ) {
			$position = 1;
			foreach ( $ranked as $item ) {
				if ( ! $this->item_matches_board( $item, $board_key ) ) {
					continue;
				}

				yield $this->snapshot_row_for_item( $item, $board_key, $position );
				++$position;
			}
		}

	}

    public static function boards(): array { return self::BOARD_KEYS; }

	public function snapshot_row_for_item( array $item, string $board_key, int $position ): array {
		return array(
			'board_key'              => $board_key,
			'fighter_id'             => (int) $item['fighter']['id'],
			'rank_position'          => $position,
			'total_score'            => number_format( (float) $item['total_score'], 3, '.', '' ),
			'raw_score'              => number_format( (float) $item['raw_score'], 3, '.', '' ),
			'normalized_score'       => null,
			'confidence_score'       => null,
			'sample_size'            => (int) $item['sample_size'],
			'quality_flags_json'     => wp_json_encode( $item['quality_flags'] ),
			'previous_rank_position' => null,
			'previous_total_score'   => null,
			'movement'               => null,
			'breakdown_json'         => wp_json_encode( $item['breakdown'] ),
			'eligibility_json'       => wp_json_encode( $item['eligibility'] ),
			'warnings_json'          => wp_json_encode( array( 'warnings' => $item['warnings'] ) ),
			'source_summary_json'    => wp_json_encode( $item['source_summary'] ),
		);
	}

	public function item_matches_board( array $item, string $board_key ): bool {
		if ( 'overall' === $board_key ) {
			return true;
		}

		$gender = $this->normalize_gender( $item['fighter']['gender'] ?? null );
		$age    = isset( $item['eligibility']['age'] ) && null !== $item['eligibility']['age'] ? (int) $item['eligibility']['age'] : null;

		if ( 'male' === $board_key || 'female' === $board_key ) {
			return $gender === $board_key;
		}

		if ( 'under_30' === $board_key ) {
			return null !== $age && $age < 30;
		}

		if ( 'over_30_to_34' === $board_key ) {
			return null !== $age && $age >= 30 && $age <= 34;
		}

		if ( in_array( $board_key, self::WEIGHT_BOARD_KEYS, true ) ) {
			return $this->weight_class_board_key( $item['fighter']['weight_class'] ?? null, $gender ) === $board_key;
		}

		return false;
	}

	private function normalize_gender( $gender ): string {
		$normalized = strtolower( trim( (string) $gender ) );
		if ( in_array( $normalized, array( 'm', 'man', 'men' ), true ) ) {
			return 'male';
		}
		if ( in_array( $normalized, array( 'f', 'woman', 'women' ), true ) ) {
			return 'female';
		}

		return $normalized;
	}

	private function weight_class_board_key( $weight_class, string $gender ): string {
		$normalized = strtolower( trim( (string) $weight_class ) );
		$normalized = str_replace( array( "women's", 'womens', 'women ' ), 'women ', $normalized );
		$normalized = preg_replace( '/[^a-z0-9]+/', '_', $normalized );
		$normalized = trim( (string) $normalized, '_' );

		if ( '' === $normalized || 'unknown' === $normalized ) {
			return '';
		}

		if ( 0 === strpos( $normalized, 'women_' ) ) {
			return $normalized;
		}

		if ( 'female' === $gender && in_array( $normalized, array( 'strawweight', 'flyweight', 'bantamweight', 'featherweight' ), true ) ) {
			return 'women_' . $normalized;
		}

		return $normalized;
	}

	private function score_fighter( array $fighter, ?array $stats, array $eligibility, array $items, array $source_types, string $calculated_at ): array {
		$warnings = array();
		$breakdown = array(
			'total_score'                  => 0.0,
			'raw_score'                    => 0.0,
			'sample_size'                  => 0,
			'base_record_points'           => 0.0,
			'wins_points'                  => 0.0,
			'losses_points'                => 0.0,
			'finishes_points'              => 0.0,
			'age_adjustment_points'        => $this->formula->age_adjustment_points( $eligibility['age'] ),
			'opponent_differential_points' => 0.0,
			'loss_quality_penalty_points'  => 0.0,
			'per_fight_items'              => array(),
		);
		$countable_bouts_used = 0;
		$prefight_missing     = 0;
		$method_missing       = 0;
		// v2.0+: beaten opponents' pre-fight records are added up and scored once after the loop.
		$combined_wins = $this->formula instanceof FormulaV18 && $this->formula->combines_win_opponents();
		$win_diffs     = array();
		$beaten        = array( 'wins' => 0, 'losses' => 0 );

		foreach ( $items as $item ) {
			$item_warnings = array();
			$result        = (string) ( $item['result_for_fighter'] ?? '' );

			if ( ! in_array( $result, array( 'win', 'loss' ), true ) ) {
				$item_warnings[] = 'skipped_non_scoring_bout';
				$warnings[]      = 'skipped_non_scoring_bout';
				continue;
			}

			++$countable_bouts_used;
			$method_category = $item['method_category'] ? (string) $item['method_category'] : 'unknown';
			if ( 'unknown' === $method_category || '' === $method_category ) {
				++$method_missing;
				$item_warnings[] = 'missing_method_category';
				$warnings[]      = 'missing_method_category';
			}

			$base_points   = $this->formula->base_record_points( $result );
			$finish_points = $this->formula->finish_points( $result, $method_category );
			$opponent_diff = $this->opponent_prefight_diff( $item );
			if ( null === $opponent_diff ) {
				++$prefight_missing;
				$item_warnings[] = 'missing_prefight_record';
				$warnings[]      = 'missing_prefight_record';
			}

			$od_points = 'win' === $result && ! $combined_wins ? $this->formula->opponent_differential_points_for_win( $opponent_diff ) : 0.0;
			if ( $combined_wins && 'win' === $result ) {
				$win_diffs[] = $opponent_diff;
				if ( null !== $opponent_diff ) {
					$known_record = \MMAF\DataEngine\Services\Scoring\RecordEvidence::opponent( $item )['record'];
					$beaten['wins']   += $known_record['wins'];
					$beaten['losses'] += $known_record['losses'];
				}
			}
			$loss_quality = 'loss' === $result ? $this->formula->loss_quality_penalty_points( $opponent_diff ) : 0.0;

			$breakdown['base_record_points'] += $base_points;
			if ( 'win' === $result ) {
				$breakdown['wins_points'] += $base_points;
			} elseif ( 'loss' === $result ) {
				$breakdown['losses_points'] += $base_points;
			}
			$breakdown['finishes_points'] += $finish_points;
			$breakdown['opponent_differential_points'] += $od_points;
			$breakdown['loss_quality_penalty_points'] += $loss_quality;

			$per_fight = array(
				'bout_id'                 => (int) $item['bout_id'],
				'event_id'                => (int) $item['event_id'],
				'event_date'              => $item['event_date'],
				'opponent_fighter_id'     => null === $item['opponent_fighter_id'] ? null : (int) $item['opponent_fighter_id'],
				'result_for_fighter'      => $result,
				'method_category'         => $method_category,
				'fighter_prefight_record' => $this->record_summary_from_item( $item, 'prefight' ),
				'opponent_prefight_record' => $this->record_summary_from_item( $item, 'opponent_prefight' ),
				'finish_points'           => $finish_points,
				'base_points'             => $base_points,
				'opponent_prefight_diff'  => $opponent_diff,
				'opponent_diff_points'    => $od_points,
				'loss_quality_penalty'    => $loss_quality,
				'warnings'                => array_values( array_unique( $item_warnings ) ),
			);
			if ( FormulaRegistry::is_career_version( $this->version ) ) {
				$record_status = \MMAF\DataEngine\Services\Scoring\RecordEvidence::opponent( $item );
				$per_fight['quality_evidence_status'] = $record_status['status'];
				$per_fight['quality_fallback_reason'] = $record_status['reason'];
			}
			$breakdown['per_fight_items'][] = $per_fight;
		}

		if ( 0 === $countable_bouts_used ) {
			$warnings[] = 'no_countable_fights';
		}

		if ( $combined_wins ) {
			$known_wins = count( array_filter( $win_diffs, static fn( $diff ) => null !== $diff ) );
			$breakdown['opponent_differential_points'] = $this->formula->win_opponent_points( $win_diffs );
			$breakdown['opponent_aggregate'] = array(
				'scope'        => 'beaten_opponents_combined',
				'wins'         => $beaten['wins'],
				'losses'       => $beaten['losses'],
				'diff'         => $known_wins ? $beaten['wins'] - $beaten['losses'] : null,
				'known_wins'   => $known_wins,
				'unknown_wins' => count( $win_diffs ) - $known_wins,
				'points'       => $breakdown['opponent_differential_points'],
			);
		}

		$performance_raw_score =
			$breakdown['base_record_points']
			+ $breakdown['finishes_points']
			+ $breakdown['age_adjustment_points']
			+ $breakdown['opponent_differential_points']
			+ $breakdown['loss_quality_penalty_points'];
		$direct_score = round( $performance_raw_score, 3 );

		$breakdown['raw_score']   = $direct_score;
		$breakdown['total_score'] = $direct_score;
		$breakdown['sample_size']                  = $countable_bouts_used;
		$breakdown['tie_breaker'] = $this->tie_breaker_values( $fighter, $stats, $eligibility );
		$quality_flags = $this->quality_flags( $countable_bouts_used, $prefight_missing, $method_missing, $eligibility );

		$source_summary = array(
			'stats_calculated_at'              => $stats['calculated_at'] ?? null,
			'stats_row_id'                     => $stats['id'] ?? null,
			'countable_bouts_used'             => $countable_bouts_used,
			'scoring_bouts_used'               => $countable_bouts_used,
			'prefight_records_missing_count'   => $prefight_missing,
			'method_category_missing_count'    => $method_missing,
			'quality_flags'                    => $quality_flags,
			'source_types_linked_to_fighter'   => $source_types,
			'generated_by'                     => 'ranking_engine',
			'formula_version'                  => $this->version,
			'generated_at'                     => $calculated_at,
			'tie_breaker_order'                => (array) ( $this->config['tie_breakers'] ?? array() ),
		);

		return array(
			'breakdown'      => $breakdown,
			'warnings'       => array_values( array_unique( $warnings ) ),
			'source_summary' => $source_summary,
			'quality_flags'  => $quality_flags,
		);
	}

	private function quality_flags( int $sample_size, int $prefight_missing, int $method_missing, array $eligibility ): array {
		$config = $this->config;
		$flags  = array();

		if ( $sample_size < (int) $config['eligibility']['min_scoring_bouts'] ) {
			$flags[] = 'insufficient_sample_size';
		}

		if ( $sample_size < 3 ) {
			$flags[] = 'provisional_sample_size';
		}

		if ( $prefight_missing > 0 ) {
			$flags[] = 'missing_prefight_records';
		}

		if ( $method_missing > 0 ) {
			$flags[] = 'missing_method_category';
		}

		foreach ( (array) ( $eligibility['warnings'] ?? array() ) as $warning ) {
			if ( in_array( $warning, array( 'birth_year_only_age_estimate', 'missing_tapology_identity_mapping', 'invalid_tapology_identity_mapping' ), true ) ) {
				$flags[] = $warning;
			}
		}

		return array_values( array_unique( $flags ) );
	}

	private function scoring_items_by_fighter(?array $ids=null): array {
		global $wpdb;

		$tables = Schema::table_names();
		$where=null===$ids?'':' WHERE EXISTS (SELECT 1 FROM '.$tables['bout_participants'].' target WHERE target.bout_id=p.bout_id AND target.fighter_id IN ('.implode(',',array_map('intval',$ids?:[0])).'))';
		$rows   = $wpdb->get_results(
			"
			SELECT
				p.id AS participant_id,
				p.bout_id,
				p.fighter_id,
				p.opponent_fighter_id,
				p.result_for_fighter,
				p.prefight_wins,
				p.prefight_losses,
				p.prefight_draws,
				p.prefight_nc,
				p.prefight_record_raw,
				p.opponent_prefight_wins,
				p.opponent_prefight_losses,
				p.opponent_prefight_draws,
				p.opponent_prefight_nc,
				p.opponent_prefight_record_raw,
				p.opponent_prefight_diff,
                p.record_evidence_json,
				b.event_id,
				b.status AS bout_status,
				b.deleted_soft AS bout_deleted_soft,
				b.result_type,
				b.method_category,
				b.is_scoring_candidate,
				(SELECT bs.source_bout_id FROM {$tables['bout_sources']} bs WHERE bs.bout_id=p.bout_id AND bs.source_type='tapology' ORDER BY bs.id LIMIT 1) AS source_bout_id,
				e.event_date,
				e.id AS event_exists,
				f.id AS fighter_exists
			FROM {$tables['bout_participants']} p
			LEFT JOIN {$tables['bouts']} b ON b.id = p.bout_id
			LEFT JOIN {$tables['events']} e ON e.id = b.event_id AND e.deleted_soft = 0
			LEFT JOIN {$tables['fighters']} f ON f.id = p.fighter_id
			$where
			ORDER BY b.event_id ASC, p.bout_id ASC, p.id ASC
			", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		$participants_by_bout = array();
		foreach ( $rows as $row ) {
			$bout_id = (int) $row['bout_id'];
			if ( ! isset( $participants_by_bout[ $bout_id ] ) ) {
				$participants_by_bout[ $bout_id ] = array();
			}
			$participants_by_bout[ $bout_id ][] = $row;
		}

		$grouped = array();
		foreach ( $participants_by_bout as $bout_id => $participants ) {
			if ( 2 !== count( $participants ) ) {
				continue;
			}

			foreach ( $participants as $participant ) {
				if ( empty( $participant['fighter_id'] ) || empty( $participant['fighter_exists'] ) ) {
					continue;
				}

				if ( empty( $participant['event_exists'] ) ) {
					continue;
				}

				if ( 1 === (int) $participant['bout_deleted_soft'] ) {
					continue;
				}

				if ( ! in_array( (string) $participant['bout_status'], self::VALID_BOUT_STATUSES, true ) ) {
					continue;
				}

				if ( 1 !== (int) $participant['is_scoring_candidate'] ) {
					continue;
				}

				if ( 'win_loss' !== (string) $participant['result_type'] ) {
					continue;
				}

				$fighter_id = (int) $participant['fighter_id'];
				if ( ! isset( $grouped[ $fighter_id ] ) ) {
					$grouped[ $fighter_id ] = array();
				}
				$grouped[ $fighter_id ][] = $participant;
			}
		}

		return $grouped;
	}

	private function tie_breaker_values( array $fighter, ?array $stats, array $eligibility ): array {
		return array(
			'wins'            => is_array( $stats ) ? (int) ( $stats['wins'] ?? 0 ) : 0,
			'finish_rate'     => is_array( $stats ) && null !== ( $stats['finish_rate'] ?? null ) ? (float) $stats['finish_rate'] : 0.0,
			'age'             => null === ( $eligibility['age'] ?? null ) ? null : (int) $eligibility['age'],
			'last_fight_date' => is_array( $stats ) ? ( $stats['last_fight_date'] ?? null ) : null,
			'fighter_id'      => (int) ( $fighter['id'] ?? 0 ),
			'order'           => (array) ( $this->config['tie_breakers'] ?? array() ),
		);
	}

	private function opponent_prefight_diff( array $item ): ?int {
        if(FormulaRegistry::is_career_version($this->version)){return \MMAF\DataEngine\Services\Scoring\RecordEvidence::opponent($item)['diff'];}
		if ( FormulaV17::VERSION === $this->version ) {
			if ( null === ( $item['opponent_prefight_wins'] ?? null ) || null === ( $item['opponent_prefight_losses'] ?? null ) ) {
				return null;
			}

			return (int) $item['opponent_prefight_wins'] - (int) $item['opponent_prefight_losses'];
		}
		if ( null !== $item['opponent_prefight_diff'] ) {
			return (int) $item['opponent_prefight_diff'];
		}

		if ( null === $item['opponent_prefight_wins'] || null === $item['opponent_prefight_losses'] ) {
			return null;
		}

		return (int) $item['opponent_prefight_wins'] - (int) $item['opponent_prefight_losses'];
	}

	private function record_summary_from_item( array $item, string $prefix ): array {
		$wins   = $this->nullable_int_value( $item[ "{$prefix}_wins" ] ?? null );
		$losses = $this->nullable_int_value( $item[ "{$prefix}_losses" ] ?? null );
		$draws  = $this->nullable_int_value( $item[ "{$prefix}_draws" ] ?? null );
		$nc     = $this->nullable_int_value( $item[ "{$prefix}_nc" ] ?? null );
		$raw    = $item[ "{$prefix}_record_raw" ] ?? null;

		return array(
			'wins'   => $wins,
			'losses' => $losses,
			'draws'  => $draws,
			'nc'     => $nc,
			'raw'    => null === $raw || '' === $raw ? null : (string) $raw,
			'diff'   => null === $wins || null === $losses ? null : $wins - $losses,
		);
	}

	private function nullable_int_value( $value ): ?int {
		if ( null === $value || '' === $value ) {
			return null;
		}

		return (int) $value;
	}

	private function stats_from_row( array $row ): ?array {
		if ( null === $row['stats_row_id'] ) {
			return null;
		}

		return array(
			'id'                => (int) $row['stats_row_id'],
			'wins'              => (int) $row['wins'],
			'losses'            => (int) $row['losses'],
			'draws'             => (int) $row['draws'],
			'nc'                => (int) $row['nc'],
			'pro_fights_count'  => (int) $row['pro_fights_count'],
			'finish_rate'       => null === $row['finish_rate'] ? null : (float) $row['finish_rate'],
			'last_fight_date'   => $row['last_fight_date'],
			'calculated_at'     => $row['stats_calculated_at'],
		);
	}

	private function sort_ranked( array &$ranked ): void {
		usort(
			$ranked,
			static function ( array $a, array $b ): int {
				$a_total = (float) ( $a['total_score'] ?? 0 );
				$b_total = (float) ( $b['total_score'] ?? 0 );
				if ( $a_total !== $b_total ) {
					return $b_total <=> $a_total;
				}

				$a_stats = is_array( $a['stats'] ?? null ) ? $a['stats'] : array();
				$b_stats = is_array( $b['stats'] ?? null ) ? $b['stats'] : array();

				if ( (int) ( $a_stats['wins'] ?? 0 ) !== (int) ( $b_stats['wins'] ?? 0 ) ) {
					return (int) ( $b_stats['wins'] ?? 0 ) <=> (int) ( $a_stats['wins'] ?? 0 );
				}

				$a_finish_rate = null === ( $a_stats['finish_rate'] ?? null ) ? 0.0 : (float) $a_stats['finish_rate'];
				$b_finish_rate = null === ( $b_stats['finish_rate'] ?? null ) ? 0.0 : (float) $b_stats['finish_rate'];
				if ( $a_finish_rate !== $b_finish_rate ) {
					return $b_finish_rate <=> $a_finish_rate;
				}

				$a_age = null === ( $a['eligibility']['age'] ?? null ) ? 999 : (int) $a['eligibility']['age'];
				$b_age = null === ( $b['eligibility']['age'] ?? null ) ? 999 : (int) $b['eligibility']['age'];
				if ( $a_age !== $b_age ) {
					return $a_age <=> $b_age;
				}

				$a_last = (string) ( $a_stats['last_fight_date'] ?? '' );
				$b_last = (string) ( $b_stats['last_fight_date'] ?? '' );
				if ( $a_last !== $b_last ) {
					return strcmp( $b_last, $a_last );
				}

				return (int) $a['fighter']['id'] <=> (int) $b['fighter']['id'];
			}
		);
	}

	private function storage_strategy(): string {
		return 'draft rows are stored in mmaf_ranking_snapshots by ranking_run_id; mmaf_ranking_current is live-only; direct-score formulas v1.5-v2.0 store the same component total in total_score and raw_score, while normalized_score and confidence_score stay NULL until a manual activation chooses a completed draft.';
	}
}
