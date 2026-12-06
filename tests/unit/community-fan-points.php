<?php
/** Fan-ranking arithmetic that needs no database: the points for each position and the order of the standings. */
define('ABSPATH', dirname(__DIR__, 2) . '/');
$includes = ABSPATH . 'wp-content/plugins/mma-future-data-engine/includes/';
spl_autoload_register(static function ($class) use ($includes) {
    $prefix = 'MMAF\\DataEngine\\';
    if (str_starts_with($class, $prefix)) {
        $file = $includes . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) { require_once $file; }
    }
});
$GLOBALS['fan_points_filter'] = null;
function apply_filters($tag, $value) { return 'mmaf_community_fan_points' === $tag && null !== $GLOBALS['fan_points_filter'] ? $GLOBALS['fan_points_filter'] : $value; }

use MMAF\DataEngine\Services\Community\FanLists;
use MMAF\DataEngine\Services\Community\FanRanking;

function fan_check(bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException($label); }
    echo "PASS: $label\n";
}

$points = FanRanking::points();
fan_check(array_keys($points) === range(1, FanLists::SIZE), 'There are points for positions 1 to 100');
fan_check(array_slice($points, 0, 10) === [275, 242, 215, 193, 175, 160, 148, 139, 132, 127], 'The top ten earn 2.75 down to 1.27');
fan_check(array_slice($points, 10, 11) === [122, 117, 112, 108, 104, 100, 96, 92, 88, 85, 82], 'Places 11 to 21 earn 1.22 down to 0.82');
$tail = true;
for ($position = 22; $position <= FanLists::SIZE; $position++) { $tail = $tail && $points[$position] === 101 - $position; }
fan_check($tail && 79 === $points[22] && 1 === $points[100], 'From place 22 every place is worth a hundredth less, down to 0.01 for 100th');
fan_check(6072 === array_sum($points), 'A full list hands out 60.72 points');
$graded = true;
for ($position = 2; $position <= FanLists::SIZE; $position++) { $graded = $graded && $points[$position] < $points[$position - 1]; }
fan_check($graded && $points[FanLists::SIZE] > 0, 'Every place is worth less than the one above it, and 100th place still scores');
fan_check($points[1] < 3 * $points[10] && $points[10] < 2 * $points[21], 'The top is weighted, but not steeply: first is worth under three tenths, tenth under two 21sts');
fan_check('2.75' === FanRanking::format_points(275) && '0.01' === FanRanking::format_points(1) && '60.72' === FanRanking::format_points(6072) && '0.00' === FanRanking::format_points(0), 'Points show as two decimals');

$GLOBALS['fan_points_filter'] = range(100, 1);
fan_check(FanRanking::points() === array_combine(range(1, 100), range(100, 1)), 'A site can set its own schedule of 100 values');
$GLOBALS['fan_points_filter'] = array_merge(['5', -3, 'x'], array_fill(0, 97, 1));
fan_check(array_slice(FanRanking::points(), 0, 4) === [5, 0, 0, 1], 'Values are read as whole, non-negative hundredths');
foreach (['ten values from an older release' => [25, 18, 15, 12, 10, 8, 6, 4, 2, 1], 'too long' => range(101, 1), 'not a list' => 'ten'] as $why => $bad) {
    $GLOBALS['fan_points_filter'] = $bad;
    fan_check(FanRanking::points() === $points, "A schedule of $why falls back to the default");
}
$GLOBALS['fan_points_filter'] = null;

$row = static fn(int $id, int $points, int $picks, int $firsts): array => ['fighter_id' => $id, 'points' => $points, 'picks' => $picks, 'firsts' => $firsts];
$official = [11 => 1, 12 => 2, 13 => 3, 14 => 4, 15 => 5, 16 => 6];
$ordered = FanRanking::order([$row(13, 40, 2, 0), $row(11, 40, 2, 0), $row(12, 50, 3, 1), $row(14, 40, 2, 1), $row(15, 40, 3, 0), $row(99, 500, 9, 9)], $official);
fan_check(array_column($ordered, 'fighter_id') === [12, 14, 15, 11, 13], 'Standings order by points, then first places, then lists, then the better official rank');
fan_check(!in_array(99, array_column($ordered, 'fighter_id'), true), 'A fighter the official ranking does not list is left out, whatever their points');
fan_check(FanRanking::order([], $official) === [] && FanRanking::order([$row(11, 1, 1, 0)], []) === [], 'No picks, or no official ranking, gives an empty board');
fan_check($ordered === FanRanking::order(array_reverse($ordered), $official), 'The order does not depend on the order the rows arrive in');
echo "community-fan-points: ok\n";
