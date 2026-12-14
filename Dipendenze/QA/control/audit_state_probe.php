<?php
declare(strict_types=1);
// Diagnostic only. No official acceptance marker or production endpoint.
if (PHP_SAPI !== 'cli' || getenv('GITHUB_ACTIONS') !== 'true' || getenv('RUNNER_OS') !== 'Linux' || !in_array($argc, [2, 4], true)) exit(2);
$runner = realpath((string)getenv('RUNNER_TEMP'));
$wpLoad = realpath($argv[1]);
if (!$runner || !$wpLoad || !str_starts_with($wpLoad, $runner.DIRECTORY_SEPARATOR) || basename($wpLoad) !== 'wp-load.php') exit(2);
require $wpLoad;
if (wp_get_environment_type() !== 'local' || DB_NAME !== 'rpsuite_fixture' || DB_HOST !== '127.0.0.1:39473' || !in_array(wp_parse_url(home_url(), PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) throw new RuntimeException('fixture fence');
$admin = get_user_by('login', 'qaadmin');
if (!$admin || !$admin->ID) throw new RuntimeException('fixture user missing');
wp_set_current_user((int)$admin->ID);
function need_audit(bool $ok, string $reason): void { if (!$ok) throw new RuntimeException($reason); }
function audit_call(string $action, array $args) {
    PRSTUDIO_UC_Execution_Guard::enter(['read_only' => $action !== 'audit_start']);
    try { return PRSTUDIO_UC_Complete_Action_Executor::execute('/files-manage', $action, $args); }
    finally { PRSTUDIO_UC_Execution_Guard::leave(); }
}
function audit_error($value): ?string { return is_wp_error($value) ? $value->get_error_code() : null; }
function audit_emit(array $row): void { echo 'QA_AUDIT_DIAGNOSTIC '.json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL; }
function audit_fingerprint(string $root): array {
    $out = [];
    foreach (new FilesystemIterator(ABSPATH.$root, FilesystemIterator::SKIP_DOTS) as $entry) {
        need_audit($entry->isFile() && !$entry->isLink(), 'unexpected fixture entry');
        $bytes = file_get_contents($entry->getPathname());
        need_audit(is_string($bytes), 'fixture read');
        $out[$root.'/'.$entry->getFilename()] = ['bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
    }
    ksort($out);
    return $out;
}
function audit_expected_diff(array $before, array $after): array {
    $changed = [];
    foreach (array_intersect_key($after, $before) as $path => $value) {
        if ($value['sha256'] !== $before[$path]['sha256']) $changed[$path] = ['before' => $before[$path], 'after' => $value];
    }
    return ['added' => array_diff_key($after, $before), 'removed' => array_diff_key($before, $after), 'changed' => $changed];
}
function audit_compare($result, string $id, array $expected): bool {
    if (!is_array($result) || ($result['audit_id'] ?? null) !== $id || ($result['_control_outcome']['executed'] ?? null) !== true || ($result['_control_outcome']['mutated'] ?? null) !== false) return false;
    foreach ($expected as $key => $value) {
        if (!isset($result[$key]) || !is_array($result[$key])) return false;
        $actual = $result[$key]; ksort($actual); ksort($value);
        if ($actual !== $value) return false;
    }
    return ($result['verified'] ?? null) === (!$expected['added'] && !$expected['removed'] && !$expected['changed']);
}
if ($argc === 4) {
    if ($argv[2] !== '--fresh' || !preg_match('/^fs-[a-f0-9-]{12}$/D', $argv[3])) exit(2);
    $value = audit_call('audit_verify', ['audit_id' => $argv[3]]);
    audit_emit(['pid' => getmypid(), 'error' => audit_error($value), 'result' => is_array($value) ? $value : null]);
    exit(0);
}
$root = 'wp-content/qa-audit-probe-'.wp_generate_uuid4();
$abs = ABSPATH.$root;
need_audit(mkdir($abs, 0700), 'fixture mkdir');
try {
    foreach (['stable.txt' => 'stable', 'changed.txt' => 'before', 'removed.txt' => 'remove'] as $name => $bytes) {
        need_audit(file_put_contents($abs.'/'.$name, $bytes) === strlen($bytes), 'fixture write');
    }
    $before = audit_fingerprint($root);
    $start = audit_call('audit_start', ['path' => $root]);
    $id = is_array($start) ? ($start['audit_id'] ?? '') : '';
    need_audit(is_string($id) && preg_match('/^fs-[a-f0-9-]{12}$/D', $id) === 1 && ($start['root'] ?? null) === $root && ($start['files'] ?? null) === 3 && ($start['_control_outcome']['verified'] ?? null) === true, 'audit_start receipt');
    // Same WordPress administrator, different verified MCP owner: no fallback.
    PRSTUDIO_UC_Execution_Guard::enter_authorization(['client_id'=>'qa-foreign-'.wp_generate_uuid4(),'scope'=>'prstudio.read']);
    try {
        need_audit(audit_error(audit_call('audit_verify', ['audit_id' => $id])) === 'prstudio_file_audit_not_found', 'foreign audit owner disclosed');
        need_audit(audit_error(audit_call('audit_start', ['path' => $root])) === 'prstudio_file_audit_owner_required', 'insufficient MCP scope accepted');
    } finally { PRSTUDIO_UC_Execution_Guard::leave_authorization(); }
    $clean = audit_call('audit_verify', ['audit_id' => $id]);
    need_audit(audit_compare($clean, $id, audit_expected_diff($before, $before)), 'clean audit oracle');
    need_audit(audit_fingerprint($root) === $before, 'clean audit mutated fixture');
    need_audit(file_put_contents($abs.'/changed.txt', 'after') === 5 && unlink($abs.'/removed.txt') && file_put_contents($abs.'/added.txt', 'new') === 3, 'controlled changes');
    clearstatcache(true);
    $after = audit_fingerprint($root);
    $expected = audit_expected_diff($before, $after);
    need_audit(count($expected['added']) === 1 && count($expected['removed']) === 1 && count($expected['changed']) === 1, 'oracle fixture cardinality');
    $dirty = audit_call('audit_verify', ['audit_id' => $id]);
    need_audit(audit_compare($dirty, $id, $expected), 'dirty audit oracle');
    need_audit(audit_fingerprint($root) === $after, 'dirty audit mutated fixture');
    need_audit(audit_error(audit_call('audit_verify', [])) === 'prstudio_file_audit_id_required', 'missing ID not rejected');
    $unknown = 'fs-'.substr(wp_generate_uuid4(), 0, 12);
    need_audit($unknown !== $id && audit_error(audit_call('audit_verify', ['audit_id' => $unknown])) === 'prstudio_file_audit_not_found', 'unknown ID not rejected');
    need_audit(audit_fingerprint($root) === $after, 'negative audit mutated fixture');
    audit_emit(['scope' => 'same-process executor', 'status' => 'PASS', 'pid' => getmypid(), 'audit_id' => $id, 'before' => $before, 'after' => $after, 'expected' => $expected, 'clean' => $clean, 'dirty' => $dirty, 'missing_id' => 'prstudio_file_audit_id_required', 'unknown_id' => 'prstudio_file_audit_not_found']);
    // A genuinely fresh PHP process using the same installed package and database.
    $proc = proc_open([PHP_BINARY, __FILE__, $wpLoad, '--fresh', $id], [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['redirect',1]], $pipes);
    need_audit(is_resource($proc), 'fresh process launch');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]); fclose($pipes[1]); $exit = proc_close($proc);
    need_audit($exit === 0 && is_string($stdout), 'fresh process failed');
    $rows = [];
    foreach (explode("\n", $stdout) as $line) if (str_starts_with($line, 'QA_AUDIT_DIAGNOSTIC ')) $rows[] = json_decode(substr($line, strlen('QA_AUDIT_DIAGNOSTIC ')), true, 512, JSON_THROW_ON_ERROR);
    need_audit(count($rows) === 1 && is_int($rows[0]['pid'] ?? null) && $rows[0]['pid'] !== getmypid(), 'fresh receipt identity');
    $fresh = $rows[0];
    $continuity = $fresh['error'] === null && audit_compare($fresh['result'], $id, $expected);
    need_audit(audit_fingerprint($root) === $after, 'fresh audit mutated fixture');
    audit_emit(['scope' => 'cross-process executor (not HTTP)', 'status' => $continuity ? 'PASS' : 'BLOCKED', 'same_process_pid' => getmypid(), 'fresh' => $fresh, 'filesystem_unchanged' => true, 'official_credit' => 0]);
} finally {
    foreach (['stable.txt', 'changed.txt', 'removed.txt', 'added.txt'] as $name) if (is_file($abs.'/'.$name)) unlink($abs.'/'.$name);
    need_audit(rmdir($abs), 'fixture cleanup');
}
exit($continuity ? 0 : 1);
