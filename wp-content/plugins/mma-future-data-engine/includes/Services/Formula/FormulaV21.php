<?php
namespace MMAF\DataEngine\Services\Formula;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whole professional MMA career formula, v2.1.
 *
 * Same scoring as v2.0, with one change to source evidence: a verified career
 * stays valid until a professional result the site knows is missing from the
 * stored profile. A fighter without a new fight has nothing new on the source,
 * so the profile no longer expires after 30 days. A new fight comes in with the
 * regular event scrape, and the fighter's profile is fetched with it; until then
 * the assessment reports known_result_not_covered_refresh_required.
 */
class FormulaV21 extends FormulaV20 {
	public const VERSION = 'v2.1';

	public static function config(): array {
		$config = parent::config();
		$config['formula_version'] = self::VERSION;
		$config['scoring_scope']['max_verification_age_days'] = null;
		$config['scoring_scope']['verification_policy'] = 'until_new_known_result';

		return $config;
	}
}
