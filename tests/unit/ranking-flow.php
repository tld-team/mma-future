<?php
/** The admin guide to the official ranking: which calculation waits for activation, and what each step says. */
namespace {
    define('ABSPATH', dirname(__DIR__, 2) . '/');
    require ABSPATH . 'wp-content/plugins/mma-future-data-engine/includes/Admin/RankingFlow.php';

    function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
    function esc_attr($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
    function esc_url($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
    function admin_url($path = '') { return 'https://example.test/wp-admin/' . $path; }
    function flow_check(bool $ok, string $label): void {
        if (!$ok) { throw new RuntimeException($label); }
        echo "PASS: $label\n";
    }

    use MMAF\DataEngine\Admin\RankingFlow as Flow;

    $rows = static fn(array $counts) => static fn(int $id): int => $counts[$id] ?? 0;
    $run = static fn(int $id, string $status) => ['id' => $id, 'status' => $status];

    flow_check(Flow::pending_draft([$run(42, 'completed'), $run(40, 'completed')], 40, $rows([42 => 310, 40 => 300]))['id'] === 42, 'a completed calculation newer than the live one waits for activation');
    flow_check(Flow::pending_draft([$run(40, 'completed'), $run(39, 'completed')], 40, $rows([40 => 300, 39 => 280])) === null, 'nothing waits when the newest completed calculation is live');
    flow_check(Flow::pending_draft([$run(43, 'draft'), $run(42, 'completed'), $run(40, 'completed')], 40, $rows([42 => 310])) ['id'] === 42, 'an unfinished calculation is skipped for the completed one behind it');
    flow_check(Flow::pending_draft([$run(44, 'completed'), $run(43, 'failed'), $run(40, 'completed')], 40, $rows([44 => 0])) === null, 'an empty or failed calculation cannot be activated');
    flow_check(Flow::pending_draft([$run(41, 'completed'), $run(40, 'completed')], 45, $rows([41 => 10])) === null, 'calculations older than a re-activated ranking are not offered');
    flow_check(Flow::pending_draft([$run(3, 'completed')], 0, $rows([3 => 12]))['id'] === 3, 'the first calculation waits when no ranking was ever activated');
    flow_check(Flow::running_draft([$run(43, 'draft'), $run(40, 'completed')], 40)['id'] === 43, 'a calculation still being built is reported');
    flow_check(Flow::running_draft([$run(44, 'running')], 40)['id'] === 44, 'a calculation marked running is reported too');
    flow_check(Flow::running_draft([$run(42, 'completed'), $run(41, 'draft')], 40) === null, 'an abandoned older draft behind a completed one is not reported as running');

    flow_check(Flow::plural(1, 'a', 'b', 'c') === 'a' && Flow::plural(3, 'a', 'b', 'c') === 'b' && Flow::plural(5, 'a', 'b', 'c') === 'c' && Flow::plural(12, 'a', 'b', 'c') === 'c' && Flow::plural(21, 'a', 'b', 'c') === 'a' && Flow::plural(24, 'a', 'b', 'c') === 'b', 'Serbian counts take the right form');

    $state = ['awaiting' => 12, 'operations' => ['ready' => 1, 'ready_id' => 57, 'busy' => 0], 'ranking' => ['active_id' => 40, 'pending_id' => 42, 'running_id' => 0]];
    $html = Flow::markup($state, 'rankings');
    $doc = new DOMDocument(); @$doc->loadHTML('<?xml encoding="UTF-8">' . $html); $xpath = new DOMXPath($doc);
    flow_check($xpath->query('//nav[@class="mmaf-flow"]/ol/li')->length === 3, 'the guide shows three steps');
    flow_check($xpath->query('//li[@aria-current="step"]')->length === 1 && str_contains($xpath->query('//li[@aria-current="step"]')->item(0)->textContent, 'Aktiviraj ranking'), 'the current page marks its own step');
    flow_check(str_contains($html, '12 boraca čeka odobrenje') && str_contains($html, 'review_scope=awaiting_approval'), 'step one counts and links fighters waiting for approval');
    flow_check(str_contains($html, '1 čeka potvrdu') && str_contains($html, 'operation_id=57') && str_contains($html, 'Otvori operaciju #57'), 'one ready operation is linked directly');
    flow_check(str_contains($html, 'Obračun #42 je spreman, javni je i dalje #40') && str_contains($html, 'page=mmaf-rankings#mmaf-activate-panel'), 'step three names the calculation and the live ranking');
    flow_check($xpath->query('//form|//button|//input')->length === 0, 'the guide only links; it never submits anything');

    $idle = Flow::markup(['awaiting' => 0, 'operations' => ['ready' => 3, 'ready_id' => 60, 'busy' => 2], 'ranking' => ['active_id' => 40, 'pending_id' => 0, 'running_id' => 0]], '');
    flow_check(str_contains($idle, 'Nema boraca koji čekaju odobrenje') && str_contains($idle, '3 čekaju potvrdu · 2 u obradi') && str_contains($idle, 'Otvori operacije') && str_contains($idle, 'Javni ranking #40 je ažuran') && !str_contains($idle, 'aria-current'), 'idle states read plainly and no step is marked off its page');
    $building = Flow::markup(['awaiting' => 1, 'operations' => ['ready' => 0, 'ready_id' => 0, 'busy' => 0], 'ranking' => ['active_id' => 0, 'pending_id' => 0, 'running_id' => 43]], 'fighters');
    flow_check(str_contains($building, '1 borac čeka odobrenje') && str_contains($building, 'Obračun #43 se još računa') && str_contains($building, 'Nema operacija koje čekaju potvrdu'), 'a running calculation and singular counts are described');
    $escaped = Flow::markup(['awaiting' => 0, 'operations' => ['ready' => 1, 'ready_id' => '57"><script>', 'busy' => 0], 'ranking' => ['active_id' => 0, 'pending_id' => 0, 'running_id' => 0]], '');
    flow_check(!str_contains($escaped, '<script>'), 'values are escaped');
}
