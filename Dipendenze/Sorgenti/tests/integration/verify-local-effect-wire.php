<?php
declare(strict_types=1);

define('PRSTUDIO_UC_TESTING', true);
require $argv[1] . '/includes/class-prstudio-uc-verifier.php';

$witnesses = [
    'local.fs.mkdir'=>'present', 'local.fs.delete'=>'present', 'local.fs.patch'=>'observed_sha256',
    'local.fs.append'=>'payload_sha256', 'local.fs.copy'=>'source_present', 'local.fs.move'=>'source_present',
    'local.fs.rename'=>'source_present', 'local.fs.cleanup_empty'=>'removed_files',
    'local.fs.temp_workspace'=>'prefix', 'local.fs.archive'=>'request_paths_sha256', 'local.fs.extract'=>'request_archive',
    'local.fs.watch.start'=>'snapshot_verified', 'local.fs.watch.stop'=>'status',
    'local.shell.exec'=>'stdout_sha256', 'local.process.write'=>'sha256', 'local.process.terminate'=>'alive',
];
$seen = [];
$negative = 0;
foreach (json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR) as $row) {
    ['task'=>$task, 'result'=>$result, 'receipt'=>$receipt] = $row;
    $action = $task['action'];
    $case = $action;
    if (in_array($action, ['local.fs.archive', 'local.fs.extract'], true)) {
        $case .= ':' . ($receipt['readback']['format'] ?? '');
    }
    if (!isset($witnesses[$action]) || isset($seen[$case])) {
        throw new RuntimeException("Unexpected receipt: $action");
    }
    $verify = static fn(array $proof): bool => PRSTUDIO_UC_Verifier::local_exact_effect_receipt($task, $result, $proof)['ok'];
    if (!$verify($receipt)) {
        throw new RuntimeException("Verifier rejected the worker receipt for $action");
    }
    $seen[$case] = true;
    $wrongAction = $receipt;
    $wrongAction['readback']['action'] = 'other.fixture.action';
    $wrongEffect = $receipt;
    $field = $witnesses[$action];
    $value = $wrongEffect['readback'][$field];
    $wrongEffect['readback'][$field] = is_bool($value) ? !$value : 'mismatched fixture value';
    $wrongTask = $receipt;
    $wrongTask['task_id'] = 'other-task';
    foreach ([$wrongTask, $wrongAction, $wrongEffect] as $invalid) {
        if ($verify($invalid)) {
            throw new RuntimeException("Verifier accepted altered receipt for $action");
        }
        ++$negative;
    }
    if ($action === 'local.shell.exec') {
        foreach (['argv'=>['some-other-program'], 'cwd'=>'different-directory', 'env'=>['OTHER'=>'value']] as $key => $value) {
            $altered = $task;
            $altered['arguments'][$key] = $value;
            if (PRSTUDIO_UC_Verifier::local_exact_effect_receipt($altered, $result, $receipt)['ok']) {
                throw new RuntimeException("Execution receipt accepted a different $key");
            }
            ++$negative;
        }
    }
}
$expected = array_keys($witnesses);
$actual = array_map(static fn(string $case): string => explode(':', $case, 2)[0], array_keys($seen));
if (array_diff($expected, $actual) !== []) {
    throw new RuntimeException('Some exact effect contracts did not run');
}
printf("PASS %d worker receipts through WordPress verification and %d altered-receipt checks\n", count($seen), $negative);
