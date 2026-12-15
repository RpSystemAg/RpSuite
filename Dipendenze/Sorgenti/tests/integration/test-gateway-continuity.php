<?php
declare(strict_types=1);

define('RPSG_TEST_LIBRARY', true);
require $argv[1] . '/standalone-gateway/index.php';
require $argv[1] . '/standalone-gateway/gateway-compactor.php';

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
        $beforeIngress = rpsg_compactor_compact($state);
        json_encode($beforeIngress, JSON_THROW_ON_ERROR);
        if ($beforeIngress['continuity'] !== $compacted['continuity']
            || $beforeIngress !== rpsg_compactor_compact($beforeIngress)) {
            throw new RuntimeException('The standalone pre-compactor changed the UTF-8 checkpoint');
        }
    }
}
$exact = str_repeat('a', $limit - 3) . "\u{20AC}";
if (rpsg_bound_operational_value($exact) !== $exact) {
    throw new RuntimeException('A value at the exact byte limit was truncated');
}
echo "PASS gateway continuity remains JSON-encodable after Unicode truncation\n";


define('PRSTUDIO_UC_TESTING', true);
require $argv[1] . '/includes/class-prstudio-uc-turn.php';
require $argv[1] . '/includes/class-prstudio-uc-outcome.php';
function is_wp_error($value): bool { return false; }

// Historical terminal receipts must stay readable, never redispatched.
$executed = [
    'ok' => true,
    'status' => 'execution_result_unverified',
    'terminal' => true,
    'provider' => 'rp_local_agent',
    'task_id' => 'original-local-task',
    'next_action' => null,
    '_control_outcome' => ['status'=>'execution_result_unverified', 'executed'=>true, 'verified'=>false],
    'verification' => ['ok'=>false],
];

foreach (['execution_result_unverified', 'EXECUTION_RESULT_UNVERIFIED'] as $status) {
    $turn = PRSTUDIO_UC_Turn::normalize(array_replace($executed, ['status'=>$status]), 'corr_original');
    if (($turn['terminal'] ?? null) !== true || ($turn['task_id'] ?? '') !== 'original-local-task'
        || ($turn['ok'] ?? null) !== false || empty($turn['do_not_repeat_mutation'])
        || empty($turn['readback_required_before_retry']) || isset($turn['next_action'])
        || !PRSTUDIO_UC_Turn::is_terminal('execution_result_unverified')
        || rpsg_result_is_nonterminal($turn) || rpsg_worker_outcome($turn, true) !== 'execution_result_unverified') {
        throw new RuntimeException('A settled unverified task returned a polling continuation');
    }
    $public = PRSTUDIO_UC_Outcome::normalize(array_replace($turn, [
        'result'=>array_replace($turn, ['verified'=>true, 'committed'=>true]),
    ]));
    if (($public['effect']['committed'] ?? null) === true || ($public['verified'] ?? null) !== false || PRSTUDIO_UC_Outcome::is_mcp_error($public) || isset($public['next_action'])) {
        throw new RuntimeException('Unverified terminal task was published as a commit');
    }
}
$pending = PRSTUDIO_UC_Turn::normalize([
    'status'=>'running', 'terminal'=>false, 'provider'=>'prstudio_chrome_extension', 'task_id'=>'still-running',
], 'corr_pending');
if (!rpsg_result_is_nonterminal($pending)
    || ($pending['next_action']['arguments']['args']['task_id'] ?? '') !== 'still-running'
    || ($pending['next_action']['arguments']['read_only'] ?? null) !== true) {
    throw new RuntimeException('A running task lost its read-only continuation');
}
echo "PASS terminal unverified effects require independent readback and never start another polling loop\n";
