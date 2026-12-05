<?php
namespace MMAF\DataEngine\Services\Formula;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whole professional MMA career formula.
 *
 * Every accepted professional MMA bout supplies its base, known finish and
 * reliable pre-fight quality; the aggregate is only a completeness control.
 */
class FormulaV18 {
	public const VERSION = 'v1.8';
	public const PERIOD_START = null;
	public const SCOPE = 'professional_mma_career_v1';
	/** Source profile evidence older than this (relative to the frozen calculation time) is stale. */
	public const MAX_VERIFICATION_AGE_DAYS = 30;

	public static function config(): array {
		return array(
			'formula_version' => self::VERSION,
			'eligibility' => array(
				'max_age' => 34,
				'inactivity_months' => 24,
				'max_pro_fights_count' => 30,
				'min_scoring_bouts' => 0,
				'min_career_win_loss_bouts' => 1,
				'required_is_rankable' => 1,
				'required_rankability' => 'rankable',
				'excluded_statuses' => array( 'deleted_soft', 'hidden', 'merged', 'retired' ),
				'loss_limit_by_wins' => array( '20' => 5, '15' => 4, '10' => 3, '5' => 2 ),
				'missing_birthdate_blocks' => true,
				'missing_last_fight_blocks' => true,
			),
			'base_record' => array( 'win' => 0.5, 'loss' => -1.5, 'draw' => 0.0, 'no_contest' => 0.0 ),
			'finishes' => array( 'ko_tko' => 1.0, 'submission' => 1.0, 'decision' => 0.0, 'dq' => 0.0, 'unknown' => 0.0 ),
			'age_adjustment' => array( 'under_25' => 1.0, '25_to_30' => 0.0, '31_plus' => -1.0 ),
			'opponent_differential_for_wins' => array(
				'od_lte_minus_10' => -2.0,
				'od_minus_9_to_minus_1' => 0.0,
				'od_0_to_10' => 1.0,
				'od_11_to_30' => 3.0,
				'od_31_to_60' => 5.0,
				'od_61_to_100' => 7.0,
				'od_gt_100' => 10.0,
				'missing' => 0.0,
			),
			'loss_quality_penalty' => array(
				'od_gt_0' => 0.0,
				'od_0_to_minus_10' => -2.0,
				'od_minus_11_to_minus_20' => -5.0,
				'od_lte_minus_21' => -10.0,
				'missing' => 0.0,
			),
			'scoring_scope' => array(
				'sport' => 'professional_mma',
				'strategy' => 'whole_professional_career',
				'start_date' => self::PERIOD_START,
				'end_date' => 'reference_date',
				'inclusive' => true,
				'career_eligibility' => true,
				'career_base_results' => array( 'win', 'loss' ),
				'career_quality_results' => array( 'win', 'loss' ),
				'max_verification_age_days' => self::MAX_VERIFICATION_AGE_DAYS,
				'minimum_sample' => 'career_win_loss_bouts',
			),
			'tie_breakers' => array(
				'total_score_desc',
				'career_wins_desc',
				'career_finish_rate_desc',
				'age_asc',
				'last_professional_fight_date_desc',
				'fighter_id_asc',
			),
		);
	}

	public function base_record_points( string $result ): float {
		return (float) ( static::config()['base_record'][ $result ] ?? 0.0 );
	}

	public function finish_points( string $result, ?string $method_category ): float {
		if ( 'win' !== $result ) {
			return 0.0;
		}

		return (float) ( static::config()['finishes'][ $method_category ?: 'unknown' ] ?? 0.0 );
	}

	public function age_adjustment_points( ?int $age ): float {
		if ( null === $age ) {
			return 0.0;
		}
		$config = static::config()['age_adjustment'];

		return (float) ( $age < 25 ? $config['under_25'] : ( $age <= 30 ? $config['25_to_30'] : $config['31_plus'] ) );
	}

	public function opponent_differential_points_for_win( ?int $diff ): float {
		$config = static::config()['opponent_differential_for_wins'];
		if ( null === $diff ) {
			return (float) $config['missing'];
		}
		if ( $diff <= -10 ) {
			return (float) $config['od_lte_minus_10'];
		}
		if ( $diff <= -1 ) {
			return (float) $config['od_minus_9_to_minus_1'];
		}
		if ( $diff <= 10 ) {
			return (float) $config['od_0_to_10'];
		}
		if ( $diff <= 30 ) {
			return (float) $config['od_11_to_30'];
		}
		if ( $diff <= 60 ) {
			return (float) $config['od_31_to_60'];
		}
		if ( $diff <= 100 ) {
			return (float) $config['od_61_to_100'];
		}

		return (float) $config['od_gt_100'];
	}

	/**
	 * Whether win-opponent quality is scored once from the combined pre-fight
	 * record of all beaten opponents (v2.0+) instead of once per win.
	 */
	public function combines_win_opponents(): bool {
		return 'beaten_opponents_combined' === ( static::config()['opponent_differential_scope'] ?? 'per_win' );
	}

	/**
	 * Win-opponent quality from the pre-fight W−L of each beaten opponent
	 * (null when the record is unknown or untrusted).
	 *
	 * Per win: every win is scored on the table and the points are added.
	 * Combined: the known differentials are summed and the table is applied
	 * once; unknown records stay out of the sum, and no known record at all
	 * scores the table's missing value.
	 */
	public function win_opponent_points( array $diffs ): float {
		if ( ! $this->combines_win_opponents() ) {
			$points = 0.0;
			foreach ( $diffs as $diff ) {
				$points += $this->opponent_differential_points_for_win( null === $diff ? null : (int) $diff );
			}

			return $points;
		}
		$known = array_map( 'intval', array_filter( $diffs, static fn( $diff ) => null !== $diff ) );

		return $this->opponent_differential_points_for_win( $known ? array_sum( $known ) : null );
	}

	public function loss_quality_penalty_points( ?int $diff ): float {
		$config = static::config()['loss_quality_penalty'];
		if ( null === $diff ) {
			return (float) $config['missing'];
		}
		if ( $diff > 0 ) {
			return (float) $config['od_gt_0'];
		}
		if ( $diff >= -10 ) {
			return (float) $config['od_0_to_minus_10'];
		}
		if ( $diff >= -20 ) {
			return (float) $config['od_minus_11_to_minus_20'];
		}

		return (float) $config['od_lte_minus_21'];
	}
}
