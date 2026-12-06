<?php
/** Fan-list rules that need no database: which lists exist and score, the one-year rule, and the men/women split. */
define('ABSPATH', dirname(__DIR__, 2) . '/');
$includes = ABSPATH . 'wp-content/plugins/mma-future-data-engine/includes/';
spl_autoload_register(static function ($class) use ($includes) {
    $prefix = 'MMAF\\DataEngine\\';
    if (str_starts_with($class, $prefix)) {
        $file = $includes . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) { require_once $file; }
    }
});
$GLOBALS['stale_days_filter'] = null;
function apply_filters($tag, $value) { return 'mmaf_community_fan_stale_days' === $tag && null !== $GLOBALS['stale_days_filter'] ? $GLOBALS['stale_days_filter'] : $value; }
function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }

use MMAF\DataEngine\Services\Community\FanLists;
use MMAF\DataEngine\Services\Community\FanRanking;

function lists_check(bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException($label); }
    echo "PASS: $label\n";
}

lists_check(FanLists::boards() === array_merge(['male', 'female'], FanLists::DIVISIONS) && 14 === count(FanLists::boards()), 'A reader keeps a men’s list, a women’s list and one per division');
lists_check(FanLists::is_scoring('male') && FanLists::is_scoring('female') && !FanLists::is_scoring('lightweight') && !FanLists::is_scoring('women_flyweight'), 'Only the men’s and the women’s list score');
lists_check(!FanLists::is_board('overall') && !FanLists::is_board('under_30') && FanLists::is_board('women_strawweight'), 'The old mixed Top 10 and the age boards are not lists');
lists_check('female' === FanLists::gender_of('women_bantamweight') && 'female' === FanLists::gender_of('female') && 'male' === FanLists::gender_of('bantamweight') && 'male' === FanLists::gender_of('male'), 'Each list belongs to one gender');
lists_check('Men’s Top 100' === FanLists::title('male') && 'Women’s Top 100' === FanLists::title('female') && 'Light Heavyweight Top 100' === FanLists::title('light_heavyweight'), 'Lists are titled by who is on them');
lists_check(100 === FanLists::SIZE && 10 === FanLists::AWARD_SIZE, 'A list holds up to 100 fighters; the Full Top 10 award still needs ten');

$now = strtotime('2026-12-06 12:00:00 UTC');
$fresh = FanLists::stale_state('2026-06-01 12:00:00', $now);
lists_check(!$fresh['stale'] && !$fresh['expiring'] && '2027-06-01T12:00:00+00:00' === $fresh['expires_at'], 'A list saved half a year ago counts, and stops counting a year after it was saved');
$soon = FanLists::stale_state('2025-12-20 12:00:00', $now);
lists_check(!$soon['stale'] && $soon['expiring'], 'Within 30 days of the year running out the reader is warned');
$old = FanLists::stale_state('2025-12-06 11:59:59', $now);
lists_check($old['stale'] && !$old['expiring'], 'A list not saved or confirmed for a year stops counting');
lists_check(FanLists::stale_state('2025-12-06 12:00:00', $now)['stale'], 'The year ends on the second');
lists_check(!FanLists::stale_state('', $now)['stale'] && null === FanLists::stale_state('', $now)['expires_at'], 'A list with no date is not stale');
lists_check(FanLists::stale_state('2026-11-01 12:00:00', $now, 30)['stale'], 'The rule can be given a shorter span');

lists_check(365 === FanLists::stale_days(), 'By default a list counts for 365 days');
$GLOBALS['stale_days_filter'] = 5;
lists_check(30 === FanLists::stale_days(), 'A site cannot make lists lapse in under 30 days');
$GLOBALS['stale_days_filter'] = 100000;
lists_check(3650 === FanLists::stale_days(), 'Nor keep them for more than ten years');
$GLOBALS['stale_days_filter'] = null;

$split = FanLists::split_by_gender([9, 4, 7, 2, 5], [4 => 'female', 2 => 'female', 7 => 'male']);
lists_check($split === ['male' => [9, 7, 5], 'female' => [4, 2]], 'An old mixed list splits into men and women, each keeping its order; an unknown gender counts as a man');
lists_check(FanLists::split_by_gender([], []) === ['male' => [], 'female' => []], 'An empty list splits into two empty ones');
lists_check(FanRanking::SCORING === ['male', 'female'] && 'overall' === FanRanking::BOARD, 'The old board key is kept only to find lists to convert');
echo "community-fan-lists: ok\n";
