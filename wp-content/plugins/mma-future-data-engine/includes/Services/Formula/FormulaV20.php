<?php
namespace MMAF\DataEngine\Services\Formula;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whole professional MMA career formula, v2.0.
 *
 * Same evidence, scope, finishes, loss limit and loss penalties as v1.9, with
 * one change: win-opponent quality is scored once for the whole career. The
 * pre-fight W−L of every beaten opponent with a trusted record is added up
 * and the existing opponent-differential table is applied to that sum, so the
 * component ranges from −2 to +10 instead of up to +10 per win. Each loss keeps
 * its own loss-quality penalty.
 */
final class FormulaV20 extends FormulaV19 {
	public const VERSION = 'v2.0';

	public static function config(): array {
		$config = parent::config();
		$config['formula_version'] = self::VERSION;
		$config['opponent_differential_scope'] = 'beaten_opponents_combined';

		return $config;
	}
}
