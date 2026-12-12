<?php
define('ABSPATH', __DIR__);
define('PRSTUDIO_UC_TESTING', true);
$root = $argv[1];
require $root . '/includes/class-prstudio-uc-verifier.php';
require $root . '/includes/class-prstudio-uc-job-engine.php';
require $root . '/includes/class-prstudio-uc-bridge.php';
require $argv[2] . '/includes/class-prstudio-uc-state-machine.php';

final class PRSTUDIO_UC_Store {
    public static array $task = array();
    public static function get_task($task_id) {
        return self::$task['task_uuid'] === $task_id ? self::$task : null;
    }
    public static function complete($task_id, $lease, $result, $device, $verification) {
        if (self::$task['lease_token'] !== $lease) { return null; }
        return self::$task = array_replace(self::$task, array('status'=>'completed', 'result'=>$result, 'verification'=>$verification));
    }
    public static function fail($task_id, $lease, $error, $device, $verification) {
        if (self::$task['lease_token'] !== $lease) { return null; }
        return self::$task = array_replace(self::$task, array('status'=>'failed', 'error'=>$error, 'verification'=>$verification));
    }
}

function expect_result($condition, $label) {
    if (!$condition) { throw new RuntimeException($label); }
    echo "PASS $label\n";
}

$base = array('status'=>'running', 'device_uuid'=>'fixture-device');
foreach (file($argv[3], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $proof = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
    $task = $proof['task'];
    $arguments = array($task['task_uuid'], $task['lease_token'], $proof['result'], 'fixture-device', $proof['receipt']);
    PRSTUDIO_UC_Store::$task = $base + $task;
    $result = PRSTUDIO_UC_Job_Engine::complete_browser_task(...$arguments);
    expect_result(($result['status'] ?? null) === 'completed' && ($result['verification']['ok'] ?? false) === true, 'worker result verified by actual PHP engine for '.$task['action']);
    $response = PRSTUDIO_UC_Bridge::local_task_response($result);
    expect_result($response['status'] === 'completed' && $response['_control_outcome']['verified'] === true, 'public bridge preserves verification for '.$task['action']);
    $duplicate = PRSTUDIO_UC_Job_Engine::complete_browser_task(...$arguments);
    expect_result(!empty($duplicate['idempotent_replay']), 'same task can return its existing receipt');

    PRSTUDIO_UC_Store::$task = $base + $task;
    $wrong_device = $arguments;
    $wrong_device[3] = 'other-device';
    expect_result(PRSTUDIO_UC_Job_Engine::complete_browser_task(...$wrong_device) === null, 'other device cannot complete the task');

    PRSTUDIO_UC_Store::$task = $base + $task;
    if ($proof['receipt'] !== null) {
        $arguments[4]['task_id'] = 'different-task';
        $result = PRSTUDIO_UC_Job_Engine::complete_browser_task(...$arguments);
        expect_result(($result['status'] ?? null) === 'failed' && !empty($result['error']['do_not_replay']), 'cross-task receipt cannot authorize success or replay');
        if ($task['action'] === 'local.playwright.navigate') {
            PRSTUDIO_UC_Store::$task = $base + $task;
            $arguments[4] = $proof['receipt'];
            $arguments[4]['readback']['url'] = 'https://fixture.invalid/wrong-path';
            $result = PRSTUDIO_UC_Job_Engine::complete_browser_task(...$arguments);
            expect_result(($result['status'] ?? null) === 'failed' && !empty($result['error']['readback_required']), 'navigation mismatch remains unverified');
        }
        if (str_ends_with($task['action'], '.delete')) {
            PRSTUDIO_UC_Store::$task = $base + $task;
            $arguments[4] = $proof['receipt'];
            $arguments[4]['readback']['present'] = true;
            $result = PRSTUDIO_UC_Job_Engine::complete_browser_task(...$arguments);
            expect_result($result['status'] === 'failed' && !empty($result['error']['readback_required']), 'registry delete requires confirmed absence');
        }
        if (PRSTUDIO_UC_Verifier::is_local_registry_effect($task['action'])) {
            $stored = $base + $task;
            $stored['status'] = 'completed';
            $stored['result'] = $proof['result'] + ['verified'=>true];
            $stored['verification'] = ['ok'=>true, 'receipt'=>$proof['receipt']];
            $stored['verification']['receipt']['readback']['id'] = 'another registry item';
            $public = PRSTUDIO_UC_Bridge::local_task_response($stored);
            expect_result($public['_control_outcome']['verified'] === false, 'public bridge rejects a mismatched persisted registry receipt for '.$task['action']);
        }
    } else {
        expect_result(($result['verification']['screenshot_delivery'] ?? '') === 'local_file', 'local image is not declared delivered to ChatGPT');
        $arguments[2]['session_id'] = 'other-session';
        $result = PRSTUDIO_UC_Job_Engine::complete_browser_task(...$arguments);
        expect_result(($result['verification']['ok'] ?? true) === false, 'cross-session observation is rejected');
    }
}
