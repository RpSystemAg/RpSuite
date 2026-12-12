<?php
declare(strict_types=1);

// Run against the shipped PHP modules, or pass the wp-load.php of an isolated
// WordPress fixture as a second argument to include the installed legacy tool schemas.
$workflowPluginRoot = realpath($argv[1]);
if (isset($argv[2])) {
    define('WP_DISABLE_FATAL_ERROR_HANDLER', true);
    require $argv[2];
    if (realpath(PRSTUDIO_UC_DIR) !== $workflowPluginRoot) throw new RuntimeException('The fixture loaded a different plugin.');
    add_filter('pre_http_request', static fn() => new WP_Error('fixture_network', 'Fixture network disabled.'));
} else {
    define('PRSTUDIO_UC_TESTING', true);
    define('ABSPATH', __DIR__);
    class WP_Error {
        public function __construct(private string $code, private string $message, private array $data = []) {}
        public function get_error_code(): string { return $this->code; }
        public function get_error_message(): string { return $this->message; }
        public function get_error_data(): array { return $this->data; }
    }
    function sanitize_key($key): string { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$key)); }
    function is_wp_error($value): bool { return $value instanceof WP_Error; }
    function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
    function remove_accents($value): string { return $value; }
    foreach (['capability-registry','command-compiler','execution-router','schema-validator','enterprise-workflows','mcp-v5'] as $module) {
        require_once "$workflowPluginRoot/includes/class-prstudio-uc-$module.php";
    }
}

function workflow_assert(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException($label);
}

function fixture_value(array $schema) {
    if (isset($schema['enum'])) return $schema['enum'][0];
    if (array_key_exists('const', $schema)) return $schema['const'];
    if (isset($schema['anyOf'])) return fixture_value($schema['anyOf'][0]);
    if (($schema['pattern'] ?? '') === '^\d{4}-\d{2}-\d{2}$') return '2026-01-01';
    $type = (array)($schema['type'] ?? 'string');
    return match ($type[0]) {
        'integer','number' => max($schema['minimum'] ?? 1, 1),
        'boolean' => false,
        'array' => array_fill(0, max(1, $schema['minItems'] ?? 0), fixture_value((array)($schema['items'] ?? []))),
        'object' => fixture_required($schema),
        default => str_repeat('x', max(1, $schema['minLength'] ?? 1)),
    };
}

function fixture_required(array $schema): array {
    $args = [];
    foreach (($schema['required'] ?? []) as $key) {
        $args[$key] = fixture_value((array)($schema['properties'][$key] ?? []));
    }
    return $args;
}

$index = [];
$catalogFile = gzopen("$workflowPluginRoot/runtime/workflows/catalog.jsonl.gz", 'rb');
workflow_assert($catalogFile !== false, 'Cannot read packaged workflow catalog');
while (false !== ($line = gzgets($catalogFile, 32768))) {
    $item = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
    $index[$item['id']] = $item['phase_count'];
}
gzclose($catalogFile);
$tools = array_column(PRSTUDIO_UC_MCP_V5::tools(), null, 'name');
$run = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'execute_enterprise_workflow');
$validate = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'validate_basic');
$catalog = $tools['prstudio_workflow']['inputSchema'];
$page = $run->invoke(null, ['action'=>'catalog','limit'=>1,'offset'=>count($index)-2], []);
$next = ['action'=>'catalog','limit'=>1,'offset'=>$page['next_offset']];
workflow_assert($validate->invoke(null, $next, $catalog) === true, 'Public schema rejects the cursor returned by the penultimate workflow.');
$last = $run->invoke(null, $next, []);
workflow_assert($last['returned'] === 1 && $last['next_offset'] === null && $last['items'][0]['id'] !== $page['items'][0]['id'],
    'The final workflow page must be readable without repetition.');
$phases = $tested = $negatives = 0;
$search = ['action'=>'search','query'=>'audit','limit'=>20];
$first = $run->invoke(null, $search, []);
$second = $run->invoke(null, $search + ['offset'=>$first['next_offset']], []);
workflow_assert($first['count'] === 20 && $second['count'] === 20 && $first['matched'] === $second['matched']
    && $first['next_offset'] === 20 && $second['offset'] === 20
    && !array_intersect(array_column($first['items'], 'id'), array_column($second['items'], 'id')),
    'Workflow search must page past the first semantic candidates without repeating a result.');
$domain = $second['items'][0]['domain'];
$filtered = $run->invoke(null, $search + ['domain'=>$domain], []);
workflow_assert($filtered['count'] > 0 && $filtered['matched'] < $first['matched']
    && array_unique(array_column($filtered['items'], 'domain')) === [$domain], 'Workflow search ignored its domain filter.');
$resume = $run->invoke(null, ['action'=>'run','workflow_id'=>array_key_first($index),'dry_run'=>true,
    'inputs'=>['resume'=>true,'request_id'=>'fixture']], []);
workflow_assert(is_wp_error($resume) && $resume->get_error_code() === 'prstudio_workflow_resume_dry_run',
    'Dry-run must reject resuming a prior workflow before claiming its checkpoint.');
foreach (array_slice(array_keys($index), 0, 20) as $id) {
    $typed = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id, 'operation_kind'=>'workflow']);
    $untyped = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id]);
    workflow_assert(($typed['workflow_id'] ?? '') === $id && ($untyped['workflow_id'] ?? '') === $id,
        'Compact routing must preserve typed and untyped workflow identity.');
}
$snapshotControls = 0;
$counts = $errors = $signatures = [];
foreach ($index as $id => $expectedPhases) {
    $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id, 'operation_kind'=>'workflow']);
    workflow_assert(($route['workflow_id'] ?? '') === $id && ($route['compiled'] ?? false), "Workflow command route $id: " . json_encode($route));
    $workflow = PRSTUDIO_UC_Enterprise_Workflows::get($id);
    $inputs = fixture_required((array)($workflow['input_schema'] ?? []));
    $overrides = [];
    $destinations = $contracts = [];
    foreach ($workflow['phases'] as $phase) {
        $kind = $phase['executor_kind'];
        $name = $phase[$kind];
        $phaseId = $phase['id'];
        $destinations[] = $name;
        $contracts[] = ['phase_id'=>$phaseId,'execution_contract_id'=>"$id:$phaseId",'kind'=>$kind,'name'=>$name];
        $schema = $kind === 'tool' ? $tools[$name]['inputSchema'] : PRSTUDIO_UC_Capability_Registry::get($name)['input_schema'];
        $args = $phase['arguments'] ?? [];
        foreach (fixture_required((array)$schema) as $key=>$value) {
            if (!array_key_exists($key, $args)) $overrides[$phaseId][$key] = $value;
        }
        foreach ($args as $key=>$value) {
            if (is_string($value) && preg_match('/^\{\{input\.([\w-]+)\}\}$/D', $value, $match)) {
                $original = (array)($workflow['input_schema']['properties'][$match[1]] ?? []);
                $inputs[$match[1]] = fixture_value(array_replace((array)($schema['properties'][$key] ?? []), $original));
            }
        }
    }
    $signature = implode('|', $destinations);
    $signatures[$signature] = ($signatures[$signature] ?? 0) + 1;
    $invalid = PRSTUDIO_UC_Enterprise_Workflows::compile($id, $inputs, ['unknown_fixture_phase'=>[]]);
    workflow_assert(!($invalid['ok'] ?? true) && in_array('unknown_phase.unknown_fixture_phase', $invalid['missing_inputs'], true), "Unknown phase accepted: $id");
    ++$negatives;
    $request = ['action'=>'run','workflow_id'=>$id,'inputs'=>$inputs,'phase_arguments'=>$overrides,'dry_run'=>true];
    $result = $run->invoke(null, $request, []);
    if (in_array('legacy.data-storage.database-manage.snapshot', $destinations, true)) {
        workflow_assert(is_wp_error($result) && $result->get_error_code() === 'prstudio_snapshot_write_approval_required',
            "Storage snapshot was not explicitly gated for $id");
        ++$snapshotControls;
        $request['inputs']['authorize_storage_snapshot_write'] = true;
        $result = $run->invoke(null, $request, []);
    }
    if (is_wp_error($result)) {
        $code = $result->get_error_code();
        $counts[$code] = 1 + ($counts[$code] ?? 0);
        if (!isset($errors[$code])) $errors[$code] = "$id — " . $result->get_error_message() . ' ' . json_encode(array_intersect_key((array)$result->get_error_data(), array_flip(['index','phase','missing_inputs','path','errors','capability','scope'])));
        continue;
    }
    workflow_assert($result['status'] === 'validated_not_executed' && $result['dry_run'] === true && $result['verified'] === false
        && $result['phases_executed'] === 0 && $result['phases_total'] === $expectedPhases
        && $result['result']['execution_contracts'] === $contracts, "Preflight identity or execution receipt mismatch: $id");
    foreach ($result['result']['execution_contracts'] as $ordinal=>$contract) {
        echo 'QA_PHASE_COMPILED ',json_encode([
            'workflow'=>$id,'ordinal'=>$ordinal,'phase_id'=>$contract['phase_id'],
            'kind'=>$contract['kind'],'name'=>$contract['name']
        ],JSON_THROW_ON_ERROR),PHP_EOL;
    }
    $phases += count($contracts);
    ++$tested;
}
printf("Workflow routes %d, rejected unknown phases %d, snapshot controls %d, prepared workflows %d, prepared phases %d, unique ordered destinations %d, most frequent sequence %d, executed phases 0\n",
    count($index), $negatives, $snapshotControls, $tested, $phases, count($signatures), max($signatures));
foreach ($counts as $code=>$count) printf("%s %d, first example %s\n", $code, $count, $errors[$code]);
workflow_assert(!$counts, 'Unexpected workflows rejected during dry-run.');
