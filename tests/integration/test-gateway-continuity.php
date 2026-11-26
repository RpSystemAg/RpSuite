<?php
declare(strict_types=1);

define('RPSG_TEST_LIBRARY', true);
require $argv[1] . '/standalone-gateway/index.php';

$marker = '[TRUNCATED]';
$cut = RPSG_MAX_OPERATIONAL_SCALAR_BYTES - strlen($marker);
$limit = RPSG_MAX_OPERATIONAL_SCALAR_BYTES;
foreach (["\u{20AC}", "\u{1F642}"] as $character) {
    foreach ([$cut - 1, $cut, $limit - 1] as $prefixLength) {
        $observation = str_repeat('a', $prefixLength) . $character . 'before polling the original task';
        $state = ['continuity' => ['one' => ['updated_at' => time(), 'last_result' => [
            'evidence' => $observation,
            'task_id' => 'original-task',
            'next_action' => ['tool' => 'prstudio_job', 'arguments' => ['id' => 'original-task']],
        ]]]];
        $compacted = rpsg_compact_state($state);
        $decoded = json_decode(json_encode($compacted, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $result = $decoded['continuity']['one']['last_result'];
        if ($result['evidence'] !== str_repeat('a', min($prefixLength, $cut)) . $marker
            || $result['task_id'] !== 'original-task'
            || $result['next_action'] !== $state['continuity']['one']['last_result']['next_action']) {
            throw new RuntimeException('Unicode compaction damaged the task continuation');
        }
        if ($compacted !== rpsg_compact_state($compacted)) {
            throw new RuntimeException('Repeated checkpoint compaction changed the state');
        }
    }
}
$exact = str_repeat('a', $limit - 3) . "\u{20AC}";
if (rpsg_bound_operational_value($exact) !== $exact) {
    throw new RuntimeException('A value at the exact byte limit was truncated');
}
echo "PASS gateway continuity remains JSON-encodable after Unicode truncation\n";
