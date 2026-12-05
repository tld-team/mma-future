<?php
namespace MMAF\DataEngine\Services\Scoring;

/** Read point contributions from the frozen score, without recalculating fights. */
final class OpponentImpact {
    public static function from_breakdown(?array $breakdown, ?array $source_summary = null): ?array {
        if (!$breakdown) { return null; }
        foreach (['opponent_differential_points', 'loss_quality_penalty_points'] as $key) {
            if (!isset($breakdown[$key]) || !is_numeric($breakdown[$key]) || !is_finite((float)$breakdown[$key])) { return null; }
        }
        $wins = (float)$breakdown['opponent_differential_points'];
        $losses = (float)$breakdown['loss_quality_penalty_points'];
        $beaten = null;
        if (array_key_exists('opponent_aggregate', $breakdown)) {
            // v2.0+: the win part comes from the beaten opponents' combined record; a combined total that does not match is not shown.
            $beaten = self::beaten_opponents($breakdown['opponent_aggregate'], $wins);
            if (!$beaten) { return null; }
        }
        $sample = isset($breakdown['sample_size']) ? (int)$breakdown['sample_size'] : null;
        $missing = null;
        $items = $breakdown['per_fight_items'] ?? null;
        if ($sample === 0 && is_array($items) && count($items) === 0) {
            $missing = 0;
        } elseif ($sample > 0 && is_array($items) && count($items) === $sample) {
            $missing = 0;
            foreach ($items as $item) {
                if (!is_numeric($item['opponent_prefight_diff'] ?? null)) { ++$missing; }
            }
        } elseif ($sample > 0 && isset($source_summary['prefight_records_missing_count'])) {
            $count = (int)$source_summary['prefight_records_missing_count'];
            if ($count >= 0 && $count <= $sample) { $missing = $count; }
        }
        return [
            'total_points' => round($wins + $losses, 3),
            'win_points' => $wins,
            'loss_points' => $losses,
            'scoring_bouts' => $sample,
            'known_record_bouts' => $missing === null ? null : $sample - $missing,
            'missing_record_bouts' => $missing,
            'beaten_opponents' => $beaten,
        ];
    }

    /** The combined pre-fight record of every beaten opponent with a known record, or null when it is inconsistent. */
    public static function beaten_opponents($aggregate, float $win_points): ?array {
        if (!is_array($aggregate)) { return null; }
        foreach (['wins', 'losses', 'known_wins', 'unknown_wins'] as $key) {
            if (!is_int($aggregate[$key] ?? null) || $aggregate[$key] < 0) { return null; }
        }
        $diff = $aggregate['diff'] ?? null;
        $expected = $aggregate['known_wins'] > 0 ? $aggregate['wins'] - $aggregate['losses'] : null;
        if ($diff !== $expected || !is_numeric($aggregate['points'] ?? null) || abs((float)$aggregate['points'] - $win_points) > 0.0005) { return null; }
        return [
            'wins' => $aggregate['wins'],
            'losses' => $aggregate['losses'],
            'diff' => $diff,
            'known_wins' => $aggregate['known_wins'],
            'unknown_wins' => $aggregate['unknown_wins'],
            'points' => $win_points,
        ];
    }
}
