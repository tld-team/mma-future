<?php
/** Fan-list rules that need no database: which lists exist and score, official and private keys, the one-year rule, and the men/women split. */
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
$GLOBALS['private_max_filter'] = null;
function apply_filters($tag, $value) {
    if ('mmaf_community_fan_stale_days' === $tag && null !== $GLOBALS['stale_days_filter']) { return $GLOBALS['stale_days_filter']; }
    if ('mmaf_community_private_lists_max' === $tag && null !== $GLOBALS['private_max_filter']) { return $GLOBALS['private_max_filter']; }
    return $value;
}
function sanitize_text_field($value) { return trim(preg_replace('/[\r\n\t ]+/', ' ', strip_tags((string) $value))); }
function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }

use MMAF\DataEngine\Services\Community\FanLists;
use MMAF\DataEngine\Services\Community\FanRanking;

function lists_check(bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException($label); }
    echo "PASS: $label\n";
}

lists_check(FanLists::categories() === array_merge(['male', 'female'], FanLists::DIVISIONS) && 14 === count(FanLists::categories()), 'A list is about all men, all women or one of twelve divisions');
lists_check(FanLists::is_scoring('male') && FanLists::is_scoring('female') && !FanLists::is_scoring('lightweight') && !FanLists::is_scoring('women_flyweight'), 'Only the men’s and the women’s list score');
lists_check(!FanLists::is_scoring('male-1') && !FanLists::is_scoring('female-3') && !FanLists::is_scoring('lightweight-2'), 'A private list never scores, a private men’s or women’s list included');
lists_check(!FanLists::is_board('overall') && !FanLists::is_board('under_30') && FanLists::is_board('women_strawweight'), 'The old mixed Top 10 and the age boards are not lists');
lists_check(['category' => 'male', 'number' => 0, 'private' => false] === FanLists::parse('male') && ['category' => 'female', 'number' => 0, 'private' => false] === FanLists::parse('female'), 'The men’s and the women’s list are the official lists');
lists_check(['category' => 'lightweight', 'number' => 0, 'private' => true] === FanLists::parse('lightweight'), 'The single division list of the last release is still a private list');
lists_check(['category' => 'lightweight', 'number' => 2, 'private' => true] === FanLists::parse('lightweight-2') && ['category' => 'male', 'number' => 1, 'private' => true] === FanLists::parse('male-1') && ['category' => 'women_featherweight', 'number' => 9999, 'private' => true] === FanLists::parse('women_featherweight-9999'), 'A reader keeps any number of private lists in a category');
foreach (['lightweight-0', 'lightweight-01', 'lightweight-10000', 'lightweight-', 'lightweight-2-3', 'overall-1', 'under_30-2', 'Lightweight-1', '-1', '', 'male_1', 'lightweight-1 '] as $bad) {
    lists_check(null === FanLists::parse($bad) && !FanLists::is_board($bad) && !FanLists::is_private($bad), 'Not a list: "' . $bad . '"');
}
lists_check(FanLists::is_private('lightweight') && FanLists::is_private('male-4') && !FanLists::is_private('male') && !FanLists::is_private('female'), 'Everything but the two official lists is private');
lists_check('lightweight' === FanLists::category_of('lightweight-7') && 'male' === FanLists::category_of('male-2') && 'female' === FanLists::category_of('female') && 'women_flyweight' === FanLists::category_of('women_flyweight'), 'A list draws its fighters from the official board of its category');
lists_check('female' === FanLists::gender_of('women_bantamweight') && 'female' === FanLists::gender_of('female') && 'male' === FanLists::gender_of('bantamweight') && 'male' === FanLists::gender_of('male'), 'Each list belongs to one gender');
lists_check('female' === FanLists::gender_of('women_bantamweight-3') && 'female' === FanLists::gender_of('female-1') && 'male' === FanLists::gender_of('heavyweight-12') && 'male' === FanLists::gender_of('male-9'), 'A private list has the gender of its category');
lists_check('Men’s Top 30' === FanLists::title('male') && 'Women’s Top 30' === FanLists::title('female'), 'The official lists are a Top 30 each');
lists_check('Men’s Top 30' === FanLists::title('male', 'Something else'), 'An official list cannot be renamed');
lists_check('Light Heavyweight list' === FanLists::title('light_heavyweight') && 'Lightweight list' === FanLists::title('lightweight-2') && 'Men’s list' === FanLists::title('male-1') && 'Women’s list' === FanLists::title('female-1') && 'Women’s Flyweight list' === FanLists::title('women_flyweight-4'), 'A private list is titled by its category until it is named');
lists_check('Prospects to watch' === FanLists::title('lightweight-2', 'Prospects to watch'), 'A named private list goes by its name');
lists_check('Lightweight' === FanLists::label('lightweight-2') && 'Men' === FanLists::label('male-1') && 'Men · all divisions' === FanLists::category_label('male') && 'Women · all divisions' === FanLists::category_label('female') && 'Welterweight' === FanLists::category_label('welterweight'), 'A category has a name');
lists_check(100 === FanLists::SIZE && 30 === FanLists::OFFICIAL_SIZE && 10 === FanLists::AWARD_SIZE, 'A list holds up to 100 fighters, its first 30 are official; the Full Top 10 award still needs ten');
lists_check(100 === FanLists::private_max(), 'A hundred private lists by default: a guard for scripts, not a limit readers meet');
$GLOBALS['private_max_filter'] = 0;
lists_check(1 === FanLists::private_max(), 'A site cannot switch private lists off through the guard');
$GLOBALS['private_max_filter'] = 5000000;
lists_check(1000 === FanLists::private_max(), 'Nor lift it without bound');
$GLOBALS['private_max_filter'] = null;
lists_check('Prospects to watch' === FanLists::clean_name("  Prospects \n to   watch "), 'A list name is kept on one line');
lists_check('bold' === FanLists::clean_name('<b>bold</b>') && '' === FanLists::clean_name(['x']) && '' === FanLists::clean_name('   '), 'A list name is plain text');
lists_check(40 === mb_strlen(FanLists::clean_name(str_repeat('Š', 60))) && 40 === FanLists::NAME_MAX, 'A list name is cut at forty characters, not bytes');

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
