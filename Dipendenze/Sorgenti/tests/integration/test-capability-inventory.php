<?php
declare(strict_types=1);
define('PRSTUDIO_UC_TESTING', true);
define('ABSPATH', __DIR__);
final class WP_Error {
    public function __construct(public string $code, private string $message, private array $details) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->details; }
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function demand(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
}
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function wp_salt($scheme): string { return 'isolated-readback-test-' . $scheme; }
function get_transient($key) { return $GLOBALS['test_readbacks'][$key] ?? false; }
function set_transient($key, $value, $expires): bool { $GLOBALS['test_readbacks'][$key] = $value; return true; }
function delete_transient($key): void { unset($GLOBALS['test_readbacks'][$key]); }

$root = $argv[1];
require $root . '/includes/class-prstudio-uc-capability-registry.php';
$expected = [];
$aliases = [];
foreach (['capability-registry', 'agency-capabilities'] as $name) {
    $doc = json_decode(file_get_contents("$root/capabilities/$name.json"), true, 512, JSON_THROW_ON_ERROR);
    foreach ($doc['capabilities'] as $cap) { $expected[$cap['id']] = $cap; }
}
demand(count($expected) > 0, 'Empty capability inventory');
// Do not silently filter obsolete catalog entries: they are release defects.
foreach ($expected as $id=>$contract) {
    demand(!str_starts_with(strtolower($id), 'local.')
        && !str_starts_with(strtolower($id), 'desktop.')
        && ($contract['executor'] ?? '') !== 'PRSTUDIO_UC_Local_Capabilities::execute'
        && !in_array(strtolower((string)($contract['domain'] ?? '')), ['local','local_core','desktop'], true),
        "Retired workstation capability remains advertised: $id");
}
$executors = array_unique(array_column($expected, 'executor'));
foreach ($executors as $executor) {
    [$class, $method] = explode('::', $executor);
    if (!class_exists($class)) {
        $stem = $root . '/includes/class-' . strtolower(str_replace('_', '-', $class));
        $file = is_file("$stem.php") ? "$stem.php" : "$stem-v3.php";
        require_once $file;
    }
    demand(is_callable([$class, $method]), "Unavailable executor $executor");
}

require_once $root . '/includes/class-prstudio-uc-mcp-v5.php';
function sanitize_key($value): string {
    return preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$value));
}
$search = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'call_tool_unguarded');
$find = static fn(array $args): array => $search->invoke(null, 'prstudio_capability_search', $args, []);

$peak = memory_get_peak_usage(true);
$cold = $find(['query'=>'agency.status', 'limit'=>1]);
demand(($cold['items'][0]['id'] ?? null) === 'agency.status', 'Cold exact lookup must include resident overlay capabilities');
demand(memory_get_peak_usage(true) - $peak <= 8 * 1024 * 1024, 'Cold exact lookup exceeded its 8 MiB memory budget');
demand($cold['total_capabilities'] === count($expected), 'Incorrect source count in cold exact lookup');
demand($cold['registry_hash'] === hash_file('sha256', $root . '/capabilities/lookup-records.jsonl'),
    'Exact lookup digest must identify the canonical record archive');

$seen = [];
$cursor = '';
$pages = 0;
do {
    $page = PRSTUDIO_UC_Capability_Registry::catalog(['page_size'=>25, 'cursor'=>$cursor]);
    demand(!is_wp_error($page) && $page['page']['offset'] === count($seen), 'Invalid page offset');
    demand($page['page']['total'] === count($expected) && count($page['items']) > 0, 'Invalid page total');
    foreach ($page['items'] as $item) {
        $id = $item['name'];
        demand(isset($expected[$id]) && !isset($seen[$id]), "Missing or repeated ID $id");
        $seen[$id] = true;
        $desc = PRSTUDIO_UC_Capability_Registry::describe($id);
        demand($desc && $desc['id'] === $id && $item['executor'] === $expected[$id]['executor'], "Broken route $id");
        demand(is_array($desc['dependencies']), "Invalid dependencies for $id");
        foreach ($desc['dependencies'] as $dependency) {
            demand(isset($expected[$dependency]), "Unresolved dependency $dependency for $id");
        }
        demand($desc['input_schema'] === $item['inputSchema'] && $desc['output_schema'] === $item['outputSchema']
            && $desc['tool_annotations'] === $item['annotations'], "Inconsistent contract $id");
        $alias = strtolower($expected[$id]['source']['tool_name'] ?? '');
        if ($alias !== '') { $aliases[$alias][] = $id; }
    }
    $cursor = $page['page']['nextCursor'];
    demand($page['complete'] === ($cursor === ''), 'Inconsistent continuation');
    if ($pages++ === 0 && $cursor !== '') {
        $wrong = PRSTUDIO_UC_Capability_Registry::catalog(['page_size'=>25, 'cursor'=>$cursor, 'domain'=>'browser']);
        demand(is_wp_error($wrong), 'Cross-domain cursor accepted');
    }
} while ($cursor !== '');
foreach ($aliases as $alias => $ids) {
    $want = isset($expected[$alias]) ? $alias : (count($ids) === 1 ? $ids[0] : null);
    demand((PRSTUDIO_UC_Capability_Registry::get($alias)['id'] ?? null) === $want, "Ambiguous lookup $alias");
}
demand(PRSTUDIO_UC_Capability_Registry::get(' ') === null, 'Blank ID resolved');
demand(PRSTUDIO_UC_Capability_Registry::get('missing.inventory.fixture') === null, 'Unknown ID resolved');
printf("PASS %d capabilities, %d pages, %d executor methods\n", count($seen), $pages, count($executors));

require_once $root . '/includes/class-prstudio-uc-command-compiler.php';
require_once $root . '/includes/class-prstudio-uc-enterprise-workflows.php';
require_once $root . '/includes/class-prstudio-uc-memory.php';
$tools = [];
foreach (PRSTUDIO_UC_MCP_V5::tools() as $tool) {
    $name = $tool['name'];
    demand(!isset($tools[$name]) && isset($tool['inputSchema'], $tool['annotations']), "Invalid tool $name");
    foreach (['inputSchema','outputSchema'] as $field) {
        demand(($tool[$field]['type'] ?? null) === 'object', "Invalid $field root for $name");
    }
    $manual_entry = PRSTUDIO_UC_MCP_V5::tool_manual(['tool'=>$name]);
    foreach (['inputSchema'=>'input_schema', 'outputSchema'=>'output_schema', 'annotations'=>'annotations'] as $field=>$manual_field) {
        demand($tool[$field] === $manual_entry[$manual_field], "Manual contract differs from callable tool $name.$field");
    }
    $tools[$name] = $tool;
}
$recovery = $tools['prstudio_recover'];
demand(!$recovery['annotations']['readOnlyHint'] && $recovery['annotations']['destructiveHint']
    && !$recovery['annotations']['idempotentHint'] && $recovery['annotations']['openWorldHint'],
    'Recovery can finalize, discard rollback state and perform public readback');
demand(in_array('prstudio.write', $recovery['securitySchemes'][0]['scopes'], true),
    'Recovery must disclose the scope needed for state transitions');
$public = json_decode(file_get_contents("$root/standalone-gateway/public-tools.json"), false, 512, JSON_THROW_ON_ERROR);
foreach ($public as $name => $tool) {
    demand($tool->name === $name && isset($tools[$name]), "Unknown public tool $name");
    foreach (['title','description','inputSchema','outputSchema','annotations','securitySchemes','_meta'] as $field) {
        demand(isset($tool->$field) && json_encode($tool->$field, JSON_THROW_ON_ERROR)
            === json_encode($tools[$name][$field], JSON_THROW_ON_ERROR), "Gateway contract drift in $name.$field");
    }
}
$online = PRSTUDIO_UC_MCP_V5::advertised_tools_for_test();
$tool_names = static fn(array $page): array => array_column($page['tools'], 'name');
$fallback = PRSTUDIO_UC_MCP_HTTP::tool_page((array)$public);
foreach ([$online, $fallback] as $page) {
    demand($tool_names($page) === PRSTUDIO_UC_MCP_HTTP::PUBLIC_TOOL_ORDER && $page['nextCursor'] === '',
        'The first tools/list response must include all public tools, including workflows and the manual');
    demand($page['tokens'] <= PRSTUDIO_UC_MCP_HTTP::TOOL_PAGE_TOKEN_BUDGET, 'Public catalog exceeded the page budget');
}
echo "PASS all public tools are visible in the first tools/list response\n";

$validate = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'validate_basic');
foreach (['prstudio_cancel'=>['job_id'=>'job_fixture'], 'prstudio_recover'=>['operation'=>'gateway.capacity.inspect']] as $name=>$valid) {
    $schema = $tools[$name]['inputSchema'];
    demand(is_wp_error($validate->invoke(null, [], $schema)) && $validate->invoke(null, $valid, $schema) === true,
        "Required alternatives must be enforced for $name");
}
$commandSchema = $tools['prstudio_command']['inputSchema'];
demand($validate->invoke(null, ['commands'=>[['operation'=>'prstudio_health']]], $commandSchema) === true
    && is_wp_error($validate->invoke(null, ['commands'=>[]], $commandSchema))
    && is_wp_error($validate->invoke(null, ['operation'=>'prstudio_health','unrecognized'=>true], $commandSchema)),
    'Shorter descriptors must preserve selectors and strict argument validation');

// Keep pagination covered for future catalogs that do not fit in one page.
$expanded = (array)$public;
$expanded['prstudio_command'] = (array)$expanded['prstudio_command'];
$expanded['prstudio_command']['description'] .= str_repeat(' Expanded configuration.', 500);
$first = PRSTUDIO_UC_MCP_HTTP::tool_page($expanded);
demand(!isset($first['code']) && $first['nextCursor'] !== '', 'Expected a continuation for the expanded catalog');
$last = PRSTUDIO_UC_MCP_HTTP::tool_page($expanded, $first['nextCursor']);
demand(!isset($last['code']) && $last['nextCursor'] === ''
    && array_merge($tool_names($first), $tool_names($last)) === PRSTUDIO_UC_MCP_HTTP::PUBLIC_TOOL_ORDER,
    'MCP pagination must deliver every public tool exactly once');
demand(!isset($fallback['tools'][0]['outputSchema']) &&
    PRSTUDIO_UC_MCP_HTTP::tool_page((array)$public, ['malformed'])['code'] === 'tools_cursor_invalid',
    'Packaged catalog preserves the bounded wire shape and rejects a malformed cursor');

$manual = PRSTUDIO_UC_MCP_V5::tool_manual(['tool'=>'prstudio_command']);
foreach (PRSTUDIO_UC_MCP_HTTP::PUBLIC_TOOL_ORDER as $name) {
    $entry = PRSTUDIO_UC_MCP_V5::tool_manual(['tool'=>$name]);
    demand($entry['direct_public_tool'] && $entry['public_entry'] === $name && !isset($entry['command_binding']),
        "Manual must guide callers to the direct public tool $name");
}
$browserManual = PRSTUDIO_UC_MCP_V5::tool_manual(['tool'=>'browser_screenshot']);
demand(!$browserManual['direct_public_tool'] && $browserManual['public_entry'] === 'prstudio_command'
    && $browserManual['command_binding']['operation'] === 'browser_screenshot',
    'Internal browser tools still need their exact command binding');
foreach (['browser_baseline_audit'=>true, 'browser_visual_baseline_create'=>false] as $name=>$readOnly) {
    $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$name,'operation_kind'=>'tool']);
    demand(($route['tool'] ?? null) === $name && $route['executor_lane'] === 'browser' && $route['read_only'] === $readOnly,
        "Published browser binding must resolve to $name with its original effect");
}
foreach (['prstudio_introspect'=>'prstudio_capability_search', 'prstudio_submit'=>'prstudio_command'] as $name=>$publicTool) {
    $entry = PRSTUDIO_UC_MCP_V5::tool_manual(['tool'=>$name]);
    demand($entry['public_entry'] === $publicTool && !isset($entry['command_binding']),
        "Manual must not advertise an executable binding for internal compatibility tool $name");
}
$wire = PRSTUDIO_UC_Memory::redact($manual + ['session_token'=>'private-fixture']);
$encoded = json_decode(json_encode($wire, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
demand(is_object($encoded->input_schema->properties->args->properties),
    'Transport redaction converted JSON Schema properties into a list');
demand($encoded->session_token === '[REDACTED]', 'Transport change exposed a sensitive key');
echo "PASS sanitized tool manual preserves JSON object schemas and redacts sensitive fields\n";

$cleanResult = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'clean_result');
$readPage = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'read_result_page');
$deliver = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'tool_success');
$owner = ['client_id'=>'readback-fixture'];
$validateOutput = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'validate_schema_value');
$deliverError = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'tool_error');
$schema = $tools['prstudio_command']['outputSchema'];
foreach (['invalid_arguments'=>['status'=>400], 'prstudio_browser_executor_ambiguous'=>['status'=>409],
          'prstudio_active_work_requires_verification'=>['status'=>409,'work_id'=>'fixture-work']] as $code=>$details) {
    $reply = $deliverError->invoke(null, new WP_Error($code, 'Fixture failure', $details), 'fixture-correlation');
    $receipt = json_decode($reply['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
    demand($reply['isError'] && $validateOutput->invoke(null, $receipt, $schema, '
foreach (array_keys($tools) as $tool_name) {
    $args = ['tool'=>$tool_name];
    $entry = PRSTUDIO_UC_MCP_V5::tool_manual($args);
    $delivery = $deliver->invoke(null, $entry, 'prstudio_tool_manual', '', $owner, $args);
    $wire_manual = json_decode($delivery['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR)['result'];
    foreach (['input_schema','output_schema','annotations','command_binding'] as $field) {
        $wanted = json_decode(json_encode($entry[$field] ?? null, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        demand(!$delivery['isError'] && ($wire_manual[$field] ?? null) === $wanted,
            "MCP result altered the $tool_name manual field $field");
    }
}
$untrusted = PRSTUDIO_UC_MCP_V5::tool_manual(['tool'=>'browser_trace']);
$untrusted['input_schema']['properties']['session_token'] = 'private-fixture';
$delivery = $deliver->invoke(null, $untrusted, 'prstudio_tool_manual', '', $owner, ['tool'=>'browser_trace']);
demand(!str_contains($delivery['content'][0]['text'], 'private-fixture'), 'Untrusted manual data bypassed redaction');
$response = ['rows'=>array_fill(0, 400, ['label'=>str_repeat('È🍐β', 70),
    'href'=>'https://example.test/?token=private-fixture'])];
$expectedResponse = PRSTUDIO_UC_Memory::redact($response);
$page = $cleanResult->invoke(null, $response, $owner);
demand(!empty($page['result']['has_more']), 'Large response must use explicit readback pages');
$ref = $page['result']['result_ref'];
$hash = $page['result']['sha256'];
$otherOwner = $readPage->invoke(null, ['result_ref'=>$ref], ['client_id'=>'other-fixture']);
demand(($otherOwner['error']['code'] ?? null) === 'result_readback_unavailable', 'Readback crossed the OAuth owner boundary');
$assembled = '';
do {
    $item = $page['result'];
    demand($item['result_ref'] === $ref && $item['sha256'] === $hash
        && $item['offset'] === strlen($assembled) && preg_match('//u', $item['json_page']) === 1,
        'Result page drifted, skipped data or broke UTF-8');
    $assembled .= $item['json_page'];
    if (!$item['has_more']) break;
    $next = $page['next_action'];
    demand($next['tool'] === 'prstudio_command' && $next['arguments']['read_only']
        && $next['arguments']['args']['offset'] === strlen($assembled), 'Next action must read the exact next page');
    $read = $readPage->invoke(null, $next['arguments']['args'], $owner);
    $serialized = $deliver->invoke(null, $read, 'prstudio_command', '', $owner, $next['arguments']);
    $page = $serialized['structuredContent']['result'];
    demand(!$serialized['isError'] && $serialized['structuredContent']['data']['json_page'] === $read['result']['json_page'],
        'The published MCP page projection must preserve the stored bytes');
} while (strlen($assembled) < $item['total_bytes']);
demand($item['complete'] && hash('sha256', $assembled) === $hash
    && json_decode($assembled, true, 512, JSON_THROW_ON_ERROR) === $expectedResponse, 'Paged MCP result lost data');
echo "PASS complete UTF-8 result readback with verified hash and OAuth owner isolation\n";

$directory = "$root/runtime/workflows";
function load_workflow_document(string $path): array {
    return json_decode(gzdecode(file_get_contents($path)), true, 512, JSON_THROW_ON_ERROR);
}
$manifest = load_workflow_document("$directory/manifest.json.gz");
$index = load_workflow_document("$directory/index.json.gz")['items'];
$workflows = [];
$phaseCount = 0;
$fixtures = ['id'=>1,'path'=>'fixture.txt','search'=>'fixture','replace'=>'updated',
    'content'=>'fixture content','plugin'=>'fixture/plugin.php','stylesheet'=>'fixture-theme'];
foreach ($expected as $id=>$contract) {
    $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'capability']);
    if (empty($route['compiled'])) {
        demand(in_array($route['error'] ?? null, ['mutation_target_required','filesystem_arguments_required'], true),
            "Advertised capability is not routable: $id");
        $arguments = [];
        foreach ($route['missing_fields'] as $alternatives) {
            $field = explode('|', $alternatives)[0];
            demand(isset($fixtures[$field]), "No safe compile-only fixture for $field");
            $arguments[$field] = $fixtures[$field];
        }
        $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'capability','args'=>$arguments]);
    }
    demand(!empty($route['compiled']) && $route['intent'] === $id, "Capability $id did not compile to its exact operation");
    if (($contract['source']['kind'] ?? null) === 'native' && $route['executor_lane'] === 'wordpress_native') {
        $inDomain = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'capability',
            'domain'=>$contract['domain'],'args'=>$route['arguments']]);
        demand(!empty($inDomain['compiled']) && $inDomain['intent'] === $id
            && $inDomain['executor_lane'] === $route['executor_lane'] && $inDomain['read_only'] === $route['read_only'],
            "Published domain did not preserve the exact native route for $id");
    }
}
foreach (['twin.sync','sentinel.scan'] as $name) {
    $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$name,'operation_kind'=>'capability','domain'=>'operations']);
    demand(!empty($route['compiled']) && $route['mutation'] && !$route['read_only']
        && !PRSTUDIO_UC_Capability_Registry::describe($name)['read_only'],
        "Stateful maintenance must be advertised and routed as a mutation: $name");
}
foreach ($manifest['shards'] as $shard) {
    $file = "$directory/" . $shard['path'] . '.gz';
    demand(hash_file('sha256', $file) === $shard['runtime_gzip_sha256'], "Changed shard $file");
    $raw = gzdecode(file_get_contents($file));
    demand(hash('sha256', $raw) === $shard['runtime_payload_sha256'], "Changed workflow payload $file");
    $items = json_decode($raw, true, 512, JSON_THROW_ON_ERROR)['items'];
    demand(count($items) === $shard['workflow_count'], "Incomplete shard $file");
    foreach ($items as $id => $workflow) {
        demand(isset($index[$id]) && !isset($workflows[$id]) && $id === $workflow['id'], "Invalid workflow $id");
        demand(basename($shard['path']) === $index[$id]['shard'], "Wrong shard for $id");
        $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'workflow','dry_run'=>true]);
        demand(!empty($route['compiled']) && $route['workflow_id'] === $id, "Cannot select exact workflow $id");
        $workflows[$id] = true;
        demand(count($workflow['phases']) === $index[$id]['phase_count'], "Phase count mismatch $id");
        $phases = [];
        foreach ($workflow['phases'] as $phase) {
            demand(!isset($phases[$phase['id']]), "Duplicate phase in $id");
            $phases[$phase['id']] = true;
            $kind = $phase['executor_kind'];
            $known = ($kind === 'tool' && isset($tools[$phase['tool']]))
                || ($kind === 'capability' && isset($seen[$phase['capability']]));
            demand($known, "Unknown phase destination in $id");
            ++$phaseCount;
        }
    }
}
demand(count($index) === count($workflows) && count($workflows) === $manifest['workflow_count'], 'Incomplete workflow index');
demand($phaseCount === $manifest['phase_count'], 'Incomplete workflow phases');
printf("PASS %d MCP tool descriptors, %d gateway tools, %d workflows, %d phase destinations\n",
    count($tools), count((array)$public), count($workflows), $phaseCount);

// The canonical inventory can contain operations that are absent from the compiled index.
$missing = [];
foreach ($expected as $id => $cap) {
    $result = $find(['query'=>$id, 'limit'=>1]);
    if (($result['items'][0]['id'] ?? null) !== $id) {
        $missing[] = $id;
        continue;
    }
}
demand($missing === [], 'Missing exact capability IDs: ' . implode(', ', $missing));
foreach ($expected as $id => $cap) {
    $description = PRSTUDIO_UC_Capability_Registry::describe($id);
    $result = $find(['query'=>$id, 'limit'=>1]);
    demand($result['items'][0]['annotations'] === $description['tool_annotations'], "Search annotations differ for $id");
    $args = ['query'=>strtoupper($id), 'limit'=>1];
    demand($find($args + ['domain'=>'unmatched_fixture_domain'])['items'] === [], "Search domain filter leaked $id");
    $native = $find($args + ['include_legacy'=>false]);
    demand($native['count'] === (($cap['source']['kind'] ?? '') === 'native' ? 1 : 0), "Search native filter differs for $id");
    demand($native['total_capabilities'] === count($expected), "Wrong search count for $id");
}
$normalized = $find(['query'=>'  AGENCY.STATUS  ', 'limit'=>1]);
demand(($normalized['items'][0]['id'] ?? null) === 'agency.status', 'Exact search lost case or whitespace normalization');
require_once $root . '/includes/class-prstudio-uc-complete-runtime-registry.php';
$semantic = $find(['query'=>'browser screenshot capture', 'limit'=>5]);
demand(!empty($semantic['items']) && $semantic['source'] === 'unified-operation-index-v1', 'Semantic query lost the operation index');
printf("PASS exact discovery for %d capability IDs, filters, annotations and semantic search\n", count($expected));


// Actual MCP transport redaction must preserve the safe HTML after removing
// query secrets. The final gauge remains blocking for any non-redacted secret.
require_once $root . '/includes/class-prstudio-uc-context-leak-gauge.php';
$markup = '<a href="https://example.test/?access_token=fixture-private-value&amp;client_secret=another-private-value">Product</a>';
$clean = PRSTUDIO_UC_Memory::redact(['html'=>$markup]);
demand($clean['html'] === '<a href="https://example.test/?access_token=[REDACTED]&amp;client_secret=[REDACTED]">Product</a>',
    'Redaction must retain HTML delimiters and non-sensitive content');
$gauge = static fn(string $html, array $context = []): bool => PRSTUDIO_UC_Context_Leak_Gauge::blocking_verdict(['html'=>$html], $context)['blocked'];
demand(!$gauge($clean['html']), 'Exact redaction sentinel is not a context leak');
demand(!$gauge('<a href="?id_token=%5BREDACTED%5D">link</a>'), 'URL-encoded redaction sentinel is safe');
demand($gauge('<a href="?access_token=[REDACTED]suffix-secret">link</a>'), 'Sentinel prefix must not whitelist an appended secret');
demand($gauge('<a href="?access_token=%5BREDACTED%5Dsuffix-secret">link</a>'), 'Encoded sentinel prefix must not whitelist an appended secret');
demand($gauge('<a href="?id=1&amp;client_secret=fixture-private-value">link</a>'), 'HTML entity query separators must not bypass the leak guard');
demand($gauge('<p>prefix fixture-known-secret suffix</p>', ['known_secrets'=>['fixture-known-secret']]), 'Embedded known secret must be blocked');
$delivered = $cleanResult->invoke(null, ['html'=>$markup], $owner);
demand(($delivered['html'] ?? null) === $clean['html'], 'Safe HTML must pass actual MCP clean_result');
$blocked = $cleanResult->invoke(null, ['html'=>'<p>eyJabcdefghijk.abcdefghijk.abcdefghijk</p>'], $owner);
demand(($blocked['error']['code'] ?? null) === 'context_leak_blocked', 'Real unredacted secret must remain blocked');
echo "PASS sanitized HTML delivery, exact sentinel boundaries, embedded known-secret detection and fail-closed guard\n";
) === null,
        "MCP error receipt violates public output contract: $code");
    foreach (['executed','mutated','committed'] as $key) {
        demand(!array_key_exists($key, $receipt) && $receipt['effect'][$key] === false,
            "No-effect refusal lost its canonical marker: $code.$key");
    }
}
$reply = $deliver->invoke(null, ['ok'=>true,'status'=>'completed','poll_policy'=>['mode'=>'fixture']], 'prstudio_command', 'fixture-correlation', $owner);
$receipt = json_decode($reply['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
demand(isset($receipt['poll_policy']) && $validateOutput->invoke(null, $receipt, $schema, '
foreach (array_keys($tools) as $tool_name) {
    $args = ['tool'=>$tool_name];
    $entry = PRSTUDIO_UC_MCP_V5::tool_manual($args);
    $delivery = $deliver->invoke(null, $entry, 'prstudio_tool_manual', '', $owner, $args);
    $wire_manual = json_decode($delivery['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR)['result'];
    foreach (['input_schema','output_schema','annotations','command_binding'] as $field) {
        $wanted = json_decode(json_encode($entry[$field] ?? null, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        demand(!$delivery['isError'] && ($wire_manual[$field] ?? null) === $wanted,
            "MCP result altered the $tool_name manual field $field");
    }
}
$untrusted = PRSTUDIO_UC_MCP_V5::tool_manual(['tool'=>'browser_trace']);
$untrusted['input_schema']['properties']['session_token'] = 'private-fixture';
$delivery = $deliver->invoke(null, $untrusted, 'prstudio_tool_manual', '', $owner, ['tool'=>'browser_trace']);
demand(!str_contains($delivery['content'][0]['text'], 'private-fixture'), 'Untrusted manual data bypassed redaction');
$response = ['rows'=>array_fill(0, 400, ['label'=>str_repeat('È🍐β', 70),
    'href'=>'https://example.test/?token=private-fixture'])];
$expectedResponse = PRSTUDIO_UC_Memory::redact($response);
$page = $cleanResult->invoke(null, $response, $owner);
demand(!empty($page['result']['has_more']), 'Large response must use explicit readback pages');
$ref = $page['result']['result_ref'];
$hash = $page['result']['sha256'];
$otherOwner = $readPage->invoke(null, ['result_ref'=>$ref], ['client_id'=>'other-fixture']);
demand(($otherOwner['error']['code'] ?? null) === 'result_readback_unavailable', 'Readback crossed the OAuth owner boundary');
$assembled = '';
do {
    $item = $page['result'];
    demand($item['result_ref'] === $ref && $item['sha256'] === $hash
        && $item['offset'] === strlen($assembled) && preg_match('//u', $item['json_page']) === 1,
        'Result page drifted, skipped data or broke UTF-8');
    $assembled .= $item['json_page'];
    if (!$item['has_more']) break;
    $next = $page['next_action'];
    demand($next['tool'] === 'prstudio_command' && $next['arguments']['read_only']
        && $next['arguments']['args']['offset'] === strlen($assembled), 'Next action must read the exact next page');
    $read = $readPage->invoke(null, $next['arguments']['args'], $owner);
    $serialized = $deliver->invoke(null, $read, 'prstudio_command', '', $owner, $next['arguments']);
    $page = $serialized['structuredContent']['result'];
    demand(!$serialized['isError'] && $serialized['structuredContent']['data']['json_page'] === $read['result']['json_page'],
        'The published MCP page projection must preserve the stored bytes');
} while (strlen($assembled) < $item['total_bytes']);
demand($item['complete'] && hash('sha256', $assembled) === $hash
    && json_decode($assembled, true, 512, JSON_THROW_ON_ERROR) === $expectedResponse, 'Paged MCP result lost data');
echo "PASS complete UTF-8 result readback with verified hash and OAuth owner isolation\n";

$directory = "$root/runtime/workflows";
function load_workflow_document(string $path): array {
    return json_decode(gzdecode(file_get_contents($path)), true, 512, JSON_THROW_ON_ERROR);
}
$manifest = load_workflow_document("$directory/manifest.json.gz");
$index = load_workflow_document("$directory/index.json.gz")['items'];
$workflows = [];
$phaseCount = 0;
$fixtures = ['id'=>1,'path'=>'fixture.txt','search'=>'fixture','replace'=>'updated',
    'content'=>'fixture content','plugin'=>'fixture/plugin.php','stylesheet'=>'fixture-theme'];
foreach ($expected as $id=>$contract) {
    $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'capability']);
    if (empty($route['compiled'])) {
        demand(in_array($route['error'] ?? null, ['mutation_target_required','filesystem_arguments_required'], true),
            "Advertised capability is not routable: $id");
        $arguments = [];
        foreach ($route['missing_fields'] as $alternatives) {
            $field = explode('|', $alternatives)[0];
            demand(isset($fixtures[$field]), "No safe compile-only fixture for $field");
            $arguments[$field] = $fixtures[$field];
        }
        $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'capability','args'=>$arguments]);
    }
    demand(!empty($route['compiled']) && $route['intent'] === $id, "Capability $id did not compile to its exact operation");
    if (($contract['source']['kind'] ?? null) === 'native' && $route['executor_lane'] === 'wordpress_native') {
        $inDomain = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'capability',
            'domain'=>$contract['domain'],'args'=>$route['arguments']]);
        demand(!empty($inDomain['compiled']) && $inDomain['intent'] === $id
            && $inDomain['executor_lane'] === $route['executor_lane'] && $inDomain['read_only'] === $route['read_only'],
            "Published domain did not preserve the exact native route for $id");
    }
}
foreach (['twin.sync','sentinel.scan'] as $name) {
    $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$name,'operation_kind'=>'capability','domain'=>'operations']);
    demand(!empty($route['compiled']) && $route['mutation'] && !$route['read_only']
        && !PRSTUDIO_UC_Capability_Registry::describe($name)['read_only'],
        "Stateful maintenance must be advertised and routed as a mutation: $name");
}
foreach ($manifest['shards'] as $shard) {
    $file = "$directory/" . $shard['path'] . '.gz';
    demand(hash_file('sha256', $file) === $shard['runtime_gzip_sha256'], "Changed shard $file");
    $raw = gzdecode(file_get_contents($file));
    demand(hash('sha256', $raw) === $shard['runtime_payload_sha256'], "Changed workflow payload $file");
    $items = json_decode($raw, true, 512, JSON_THROW_ON_ERROR)['items'];
    demand(count($items) === $shard['workflow_count'], "Incomplete shard $file");
    foreach ($items as $id => $workflow) {
        demand(isset($index[$id]) && !isset($workflows[$id]) && $id === $workflow['id'], "Invalid workflow $id");
        demand(basename($shard['path']) === $index[$id]['shard'], "Wrong shard for $id");
        $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'workflow','dry_run'=>true]);
        demand(!empty($route['compiled']) && $route['workflow_id'] === $id, "Cannot select exact workflow $id");
        $workflows[$id] = true;
        demand(count($workflow['phases']) === $index[$id]['phase_count'], "Phase count mismatch $id");
        $phases = [];
        foreach ($workflow['phases'] as $phase) {
            demand(!isset($phases[$phase['id']]), "Duplicate phase in $id");
            $phases[$phase['id']] = true;
            $kind = $phase['executor_kind'];
            $known = ($kind === 'tool' && isset($tools[$phase['tool']]))
                || ($kind === 'capability' && isset($seen[$phase['capability']]));
            demand($known, "Unknown phase destination in $id");
            ++$phaseCount;
        }
    }
}
demand(count($index) === count($workflows) && count($workflows) === $manifest['workflow_count'], 'Incomplete workflow index');
demand($phaseCount === $manifest['phase_count'], 'Incomplete workflow phases');
printf("PASS %d MCP tool descriptors, %d gateway tools, %d workflows, %d phase destinations\n",
    count($tools), count((array)$public), count($workflows), $phaseCount);

// The canonical inventory can contain operations that are absent from the compiled index.
$missing = [];
foreach ($expected as $id => $cap) {
    $result = $find(['query'=>$id, 'limit'=>1]);
    if (($result['items'][0]['id'] ?? null) !== $id) {
        $missing[] = $id;
        continue;
    }
}
demand($missing === [], 'Missing exact capability IDs: ' . implode(', ', $missing));
foreach ($expected as $id => $cap) {
    $description = PRSTUDIO_UC_Capability_Registry::describe($id);
    $result = $find(['query'=>$id, 'limit'=>1]);
    demand($result['items'][0]['annotations'] === $description['tool_annotations'], "Search annotations differ for $id");
    $args = ['query'=>strtoupper($id), 'limit'=>1];
    demand($find($args + ['domain'=>'unmatched_fixture_domain'])['items'] === [], "Search domain filter leaked $id");
    $native = $find($args + ['include_legacy'=>false]);
    demand($native['count'] === (($cap['source']['kind'] ?? '') === 'native' ? 1 : 0), "Search native filter differs for $id");
    demand($native['total_capabilities'] === count($expected), "Wrong search count for $id");
}
$normalized = $find(['query'=>'  AGENCY.STATUS  ', 'limit'=>1]);
demand(($normalized['items'][0]['id'] ?? null) === 'agency.status', 'Exact search lost case or whitespace normalization');
require_once $root . '/includes/class-prstudio-uc-complete-runtime-registry.php';
$semantic = $find(['query'=>'browser screenshot capture', 'limit'=>5]);
demand(!empty($semantic['items']) && $semantic['source'] === 'unified-operation-index-v1', 'Semantic query lost the operation index');
printf("PASS exact discovery for %d capability IDs, filters, annotations and semantic search\n", count($expected));


// Actual MCP transport redaction must preserve the safe HTML after removing
// query secrets. The final gauge remains blocking for any non-redacted secret.
require_once $root . '/includes/class-prstudio-uc-context-leak-gauge.php';
$markup = '<a href="https://example.test/?access_token=fixture-private-value&amp;client_secret=another-private-value">Product</a>';
$clean = PRSTUDIO_UC_Memory::redact(['html'=>$markup]);
demand($clean['html'] === '<a href="https://example.test/?access_token=[REDACTED]&amp;client_secret=[REDACTED]">Product</a>',
    'Redaction must retain HTML delimiters and non-sensitive content');
$gauge = static fn(string $html, array $context = []): bool => PRSTUDIO_UC_Context_Leak_Gauge::blocking_verdict(['html'=>$html], $context)['blocked'];
demand(!$gauge($clean['html']), 'Exact redaction sentinel is not a context leak');
demand(!$gauge('<a href="?id_token=%5BREDACTED%5D">link</a>'), 'URL-encoded redaction sentinel is safe');
demand($gauge('<a href="?access_token=[REDACTED]suffix-secret">link</a>'), 'Sentinel prefix must not whitelist an appended secret');
demand($gauge('<a href="?access_token=%5BREDACTED%5Dsuffix-secret">link</a>'), 'Encoded sentinel prefix must not whitelist an appended secret');
demand($gauge('<a href="?id=1&amp;client_secret=fixture-private-value">link</a>'), 'HTML entity query separators must not bypass the leak guard');
demand($gauge('<p>prefix fixture-known-secret suffix</p>', ['known_secrets'=>['fixture-known-secret']]), 'Embedded known secret must be blocked');
$delivered = $cleanResult->invoke(null, ['html'=>$markup], $owner);
demand(($delivered['html'] ?? null) === $clean['html'], 'Safe HTML must pass actual MCP clean_result');
$blocked = $cleanResult->invoke(null, ['html'=>'<p>eyJabcdefghijk.abcdefghijk.abcdefghijk</p>'], $owner);
demand(($blocked['error']['code'] ?? null) === 'context_leak_blocked', 'Real unredacted secret must remain blocked');
echo "PASS sanitized HTML delivery, exact sentinel boundaries, embedded known-secret detection and fail-closed guard\n";
) === null,
    'Lifted polling policy must fit the strict public output contract');
$receipt['browser_evidence_delivery'] = [
    ['artifact_id'=>str_repeat('a',32),'available'=>true,'status'=>'mcp_authenticated_resource',
     'uri'=>'rpsuite://browser-evidence/'.str_repeat('a',32),'mime_type'=>'application/pdf','bytes'=>128,'sha256'=>str_repeat('b',64)],
    ['artifact_id'=>str_repeat('c',32),'available'=>false,'status'=>'unavailable'],
];
demand($validateOutput->invoke(null, $receipt, $schema, '
foreach (array_keys($tools) as $tool_name) {
    $args = ['tool'=>$tool_name];
    $entry = PRSTUDIO_UC_MCP_V5::tool_manual($args);
    $delivery = $deliver->invoke(null, $entry, 'prstudio_tool_manual', '', $owner, $args);
    $wire_manual = json_decode($delivery['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR)['result'];
    foreach (['input_schema','output_schema','annotations','command_binding'] as $field) {
        $wanted = json_decode(json_encode($entry[$field] ?? null, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        demand(!$delivery['isError'] && ($wire_manual[$field] ?? null) === $wanted,
            "MCP result altered the $tool_name manual field $field");
    }
}
$untrusted = PRSTUDIO_UC_MCP_V5::tool_manual(['tool'=>'browser_trace']);
$untrusted['input_schema']['properties']['session_token'] = 'private-fixture';
$delivery = $deliver->invoke(null, $untrusted, 'prstudio_tool_manual', '', $owner, ['tool'=>'browser_trace']);
demand(!str_contains($delivery['content'][0]['text'], 'private-fixture'), 'Untrusted manual data bypassed redaction');
$response = ['rows'=>array_fill(0, 400, ['label'=>str_repeat('È🍐β', 70),
    'href'=>'https://example.test/?token=private-fixture'])];
$expectedResponse = PRSTUDIO_UC_Memory::redact($response);
$page = $cleanResult->invoke(null, $response, $owner);
demand(!empty($page['result']['has_more']), 'Large response must use explicit readback pages');
$ref = $page['result']['result_ref'];
$hash = $page['result']['sha256'];
$otherOwner = $readPage->invoke(null, ['result_ref'=>$ref], ['client_id'=>'other-fixture']);
demand(($otherOwner['error']['code'] ?? null) === 'result_readback_unavailable', 'Readback crossed the OAuth owner boundary');
$assembled = '';
do {
    $item = $page['result'];
    demand($item['result_ref'] === $ref && $item['sha256'] === $hash
        && $item['offset'] === strlen($assembled) && preg_match('//u', $item['json_page']) === 1,
        'Result page drifted, skipped data or broke UTF-8');
    $assembled .= $item['json_page'];
    if (!$item['has_more']) break;
    $next = $page['next_action'];
    demand($next['tool'] === 'prstudio_command' && $next['arguments']['read_only']
        && $next['arguments']['args']['offset'] === strlen($assembled), 'Next action must read the exact next page');
    $read = $readPage->invoke(null, $next['arguments']['args'], $owner);
    $serialized = $deliver->invoke(null, $read, 'prstudio_command', '', $owner, $next['arguments']);
    $page = $serialized['structuredContent']['result'];
    demand(!$serialized['isError'] && $serialized['structuredContent']['data']['json_page'] === $read['result']['json_page'],
        'The published MCP page projection must preserve the stored bytes');
} while (strlen($assembled) < $item['total_bytes']);
demand($item['complete'] && hash('sha256', $assembled) === $hash
    && json_decode($assembled, true, 512, JSON_THROW_ON_ERROR) === $expectedResponse, 'Paged MCP result lost data');
echo "PASS complete UTF-8 result readback with verified hash and OAuth owner isolation\n";

$directory = "$root/runtime/workflows";
function load_workflow_document(string $path): array {
    return json_decode(gzdecode(file_get_contents($path)), true, 512, JSON_THROW_ON_ERROR);
}
$manifest = load_workflow_document("$directory/manifest.json.gz");
$index = load_workflow_document("$directory/index.json.gz")['items'];
$workflows = [];
$phaseCount = 0;
$fixtures = ['id'=>1,'path'=>'fixture.txt','search'=>'fixture','replace'=>'updated',
    'content'=>'fixture content','plugin'=>'fixture/plugin.php','stylesheet'=>'fixture-theme'];
foreach ($expected as $id=>$contract) {
    $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'capability']);
    if (empty($route['compiled'])) {
        demand(in_array($route['error'] ?? null, ['mutation_target_required','filesystem_arguments_required'], true),
            "Advertised capability is not routable: $id");
        $arguments = [];
        foreach ($route['missing_fields'] as $alternatives) {
            $field = explode('|', $alternatives)[0];
            demand(isset($fixtures[$field]), "No safe compile-only fixture for $field");
            $arguments[$field] = $fixtures[$field];
        }
        $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'capability','args'=>$arguments]);
    }
    demand(!empty($route['compiled']) && $route['intent'] === $id, "Capability $id did not compile to its exact operation");
    if (($contract['source']['kind'] ?? null) === 'native' && $route['executor_lane'] === 'wordpress_native') {
        $inDomain = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'capability',
            'domain'=>$contract['domain'],'args'=>$route['arguments']]);
        demand(!empty($inDomain['compiled']) && $inDomain['intent'] === $id
            && $inDomain['executor_lane'] === $route['executor_lane'] && $inDomain['read_only'] === $route['read_only'],
            "Published domain did not preserve the exact native route for $id");
    }
}
foreach (['twin.sync','sentinel.scan'] as $name) {
    $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$name,'operation_kind'=>'capability','domain'=>'operations']);
    demand(!empty($route['compiled']) && $route['mutation'] && !$route['read_only']
        && !PRSTUDIO_UC_Capability_Registry::describe($name)['read_only'],
        "Stateful maintenance must be advertised and routed as a mutation: $name");
}
foreach ($manifest['shards'] as $shard) {
    $file = "$directory/" . $shard['path'] . '.gz';
    demand(hash_file('sha256', $file) === $shard['runtime_gzip_sha256'], "Changed shard $file");
    $raw = gzdecode(file_get_contents($file));
    demand(hash('sha256', $raw) === $shard['runtime_payload_sha256'], "Changed workflow payload $file");
    $items = json_decode($raw, true, 512, JSON_THROW_ON_ERROR)['items'];
    demand(count($items) === $shard['workflow_count'], "Incomplete shard $file");
    foreach ($items as $id => $workflow) {
        demand(isset($index[$id]) && !isset($workflows[$id]) && $id === $workflow['id'], "Invalid workflow $id");
        demand(basename($shard['path']) === $index[$id]['shard'], "Wrong shard for $id");
        $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'workflow','dry_run'=>true]);
        demand(!empty($route['compiled']) && $route['workflow_id'] === $id, "Cannot select exact workflow $id");
        $workflows[$id] = true;
        demand(count($workflow['phases']) === $index[$id]['phase_count'], "Phase count mismatch $id");
        $phases = [];
        foreach ($workflow['phases'] as $phase) {
            demand(!isset($phases[$phase['id']]), "Duplicate phase in $id");
            $phases[$phase['id']] = true;
            $kind = $phase['executor_kind'];
            $known = ($kind === 'tool' && isset($tools[$phase['tool']]))
                || ($kind === 'capability' && isset($seen[$phase['capability']]));
            demand($known, "Unknown phase destination in $id");
            ++$phaseCount;
        }
    }
}
demand(count($index) === count($workflows) && count($workflows) === $manifest['workflow_count'], 'Incomplete workflow index');
demand($phaseCount === $manifest['phase_count'], 'Incomplete workflow phases');
printf("PASS %d MCP tool descriptors, %d gateway tools, %d workflows, %d phase destinations\n",
    count($tools), count((array)$public), count($workflows), $phaseCount);

// The canonical inventory can contain operations that are absent from the compiled index.
$missing = [];
foreach ($expected as $id => $cap) {
    $result = $find(['query'=>$id, 'limit'=>1]);
    if (($result['items'][0]['id'] ?? null) !== $id) {
        $missing[] = $id;
        continue;
    }
}
demand($missing === [], 'Missing exact capability IDs: ' . implode(', ', $missing));
foreach ($expected as $id => $cap) {
    $description = PRSTUDIO_UC_Capability_Registry::describe($id);
    $result = $find(['query'=>$id, 'limit'=>1]);
    demand($result['items'][0]['annotations'] === $description['tool_annotations'], "Search annotations differ for $id");
    $args = ['query'=>strtoupper($id), 'limit'=>1];
    demand($find($args + ['domain'=>'unmatched_fixture_domain'])['items'] === [], "Search domain filter leaked $id");
    $native = $find($args + ['include_legacy'=>false]);
    demand($native['count'] === (($cap['source']['kind'] ?? '') === 'native' ? 1 : 0), "Search native filter differs for $id");
    demand($native['total_capabilities'] === count($expected), "Wrong search count for $id");
}
$normalized = $find(['query'=>'  AGENCY.STATUS  ', 'limit'=>1]);
demand(($normalized['items'][0]['id'] ?? null) === 'agency.status', 'Exact search lost case or whitespace normalization');
require_once $root . '/includes/class-prstudio-uc-complete-runtime-registry.php';
$semantic = $find(['query'=>'browser screenshot capture', 'limit'=>5]);
demand(!empty($semantic['items']) && $semantic['source'] === 'unified-operation-index-v1', 'Semantic query lost the operation index');
printf("PASS exact discovery for %d capability IDs, filters, annotations and semantic search\n", count($expected));


// Actual MCP transport redaction must preserve the safe HTML after removing
// query secrets. The final gauge remains blocking for any non-redacted secret.
require_once $root . '/includes/class-prstudio-uc-context-leak-gauge.php';
$markup = '<a href="https://example.test/?access_token=fixture-private-value&amp;client_secret=another-private-value">Product</a>';
$clean = PRSTUDIO_UC_Memory::redact(['html'=>$markup]);
demand($clean['html'] === '<a href="https://example.test/?access_token=[REDACTED]&amp;client_secret=[REDACTED]">Product</a>',
    'Redaction must retain HTML delimiters and non-sensitive content');
$gauge = static fn(string $html, array $context = []): bool => PRSTUDIO_UC_Context_Leak_Gauge::blocking_verdict(['html'=>$html], $context)['blocked'];
demand(!$gauge($clean['html']), 'Exact redaction sentinel is not a context leak');
demand(!$gauge('<a href="?id_token=%5BREDACTED%5D">link</a>'), 'URL-encoded redaction sentinel is safe');
demand($gauge('<a href="?access_token=[REDACTED]suffix-secret">link</a>'), 'Sentinel prefix must not whitelist an appended secret');
demand($gauge('<a href="?access_token=%5BREDACTED%5Dsuffix-secret">link</a>'), 'Encoded sentinel prefix must not whitelist an appended secret');
demand($gauge('<a href="?id=1&amp;client_secret=fixture-private-value">link</a>'), 'HTML entity query separators must not bypass the leak guard');
demand($gauge('<p>prefix fixture-known-secret suffix</p>', ['known_secrets'=>['fixture-known-secret']]), 'Embedded known secret must be blocked');
$delivered = $cleanResult->invoke(null, ['html'=>$markup], $owner);
demand(($delivered['html'] ?? null) === $clean['html'], 'Safe HTML must pass actual MCP clean_result');
$blocked = $cleanResult->invoke(null, ['html'=>'<p>eyJabcdefghijk.abcdefghijk.abcdefghijk</p>'], $owner);
demand(($blocked['error']['code'] ?? null) === 'context_leak_blocked', 'Real unredacted secret must remain blocked');
echo "PASS sanitized HTML delivery, exact sentinel boundaries, embedded known-secret detection and fail-closed guard\n";
) === null,
    'Available and unavailable browser artifact receipts must fit the strict public output contract');
$receipt['browser_evidence_delivery'][0]['sha256'] = 'not-a-digest';
demand(is_wp_error($validateOutput->invoke(null, $receipt, $schema, '
foreach (array_keys($tools) as $tool_name) {
    $args = ['tool'=>$tool_name];
    $entry = PRSTUDIO_UC_MCP_V5::tool_manual($args);
    $delivery = $deliver->invoke(null, $entry, 'prstudio_tool_manual', '', $owner, $args);
    $wire_manual = json_decode($delivery['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR)['result'];
    foreach (['input_schema','output_schema','annotations','command_binding'] as $field) {
        $wanted = json_decode(json_encode($entry[$field] ?? null, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        demand(!$delivery['isError'] && ($wire_manual[$field] ?? null) === $wanted,
            "MCP result altered the $tool_name manual field $field");
    }
}
$untrusted = PRSTUDIO_UC_MCP_V5::tool_manual(['tool'=>'browser_trace']);
$untrusted['input_schema']['properties']['session_token'] = 'private-fixture';
$delivery = $deliver->invoke(null, $untrusted, 'prstudio_tool_manual', '', $owner, ['tool'=>'browser_trace']);
demand(!str_contains($delivery['content'][0]['text'], 'private-fixture'), 'Untrusted manual data bypassed redaction');
$response = ['rows'=>array_fill(0, 400, ['label'=>str_repeat('È🍐β', 70),
    'href'=>'https://example.test/?token=private-fixture'])];
$expectedResponse = PRSTUDIO_UC_Memory::redact($response);
$page = $cleanResult->invoke(null, $response, $owner);
demand(!empty($page['result']['has_more']), 'Large response must use explicit readback pages');
$ref = $page['result']['result_ref'];
$hash = $page['result']['sha256'];
$otherOwner = $readPage->invoke(null, ['result_ref'=>$ref], ['client_id'=>'other-fixture']);
demand(($otherOwner['error']['code'] ?? null) === 'result_readback_unavailable', 'Readback crossed the OAuth owner boundary');
$assembled = '';
do {
    $item = $page['result'];
    demand($item['result_ref'] === $ref && $item['sha256'] === $hash
        && $item['offset'] === strlen($assembled) && preg_match('//u', $item['json_page']) === 1,
        'Result page drifted, skipped data or broke UTF-8');
    $assembled .= $item['json_page'];
    if (!$item['has_more']) break;
    $next = $page['next_action'];
    demand($next['tool'] === 'prstudio_command' && $next['arguments']['read_only']
        && $next['arguments']['args']['offset'] === strlen($assembled), 'Next action must read the exact next page');
    $read = $readPage->invoke(null, $next['arguments']['args'], $owner);
    $serialized = $deliver->invoke(null, $read, 'prstudio_command', '', $owner, $next['arguments']);
    $page = $serialized['structuredContent']['result'];
    demand(!$serialized['isError'] && $serialized['structuredContent']['data']['json_page'] === $read['result']['json_page'],
        'The published MCP page projection must preserve the stored bytes');
} while (strlen($assembled) < $item['total_bytes']);
demand($item['complete'] && hash('sha256', $assembled) === $hash
    && json_decode($assembled, true, 512, JSON_THROW_ON_ERROR) === $expectedResponse, 'Paged MCP result lost data');
echo "PASS complete UTF-8 result readback with verified hash and OAuth owner isolation\n";

$directory = "$root/runtime/workflows";
function load_workflow_document(string $path): array {
    return json_decode(gzdecode(file_get_contents($path)), true, 512, JSON_THROW_ON_ERROR);
}
$manifest = load_workflow_document("$directory/manifest.json.gz");
$index = load_workflow_document("$directory/index.json.gz")['items'];
$workflows = [];
$phaseCount = 0;
$fixtures = ['id'=>1,'path'=>'fixture.txt','search'=>'fixture','replace'=>'updated',
    'content'=>'fixture content','plugin'=>'fixture/plugin.php','stylesheet'=>'fixture-theme'];
foreach ($expected as $id=>$contract) {
    $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'capability']);
    if (empty($route['compiled'])) {
        demand(in_array($route['error'] ?? null, ['mutation_target_required','filesystem_arguments_required'], true),
            "Advertised capability is not routable: $id");
        $arguments = [];
        foreach ($route['missing_fields'] as $alternatives) {
            $field = explode('|', $alternatives)[0];
            demand(isset($fixtures[$field]), "No safe compile-only fixture for $field");
            $arguments[$field] = $fixtures[$field];
        }
        $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'capability','args'=>$arguments]);
    }
    demand(!empty($route['compiled']) && $route['intent'] === $id, "Capability $id did not compile to its exact operation");
    if (($contract['source']['kind'] ?? null) === 'native' && $route['executor_lane'] === 'wordpress_native') {
        $inDomain = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'capability',
            'domain'=>$contract['domain'],'args'=>$route['arguments']]);
        demand(!empty($inDomain['compiled']) && $inDomain['intent'] === $id
            && $inDomain['executor_lane'] === $route['executor_lane'] && $inDomain['read_only'] === $route['read_only'],
            "Published domain did not preserve the exact native route for $id");
    }
}
foreach (['twin.sync','sentinel.scan'] as $name) {
    $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$name,'operation_kind'=>'capability','domain'=>'operations']);
    demand(!empty($route['compiled']) && $route['mutation'] && !$route['read_only']
        && !PRSTUDIO_UC_Capability_Registry::describe($name)['read_only'],
        "Stateful maintenance must be advertised and routed as a mutation: $name");
}
foreach ($manifest['shards'] as $shard) {
    $file = "$directory/" . $shard['path'] . '.gz';
    demand(hash_file('sha256', $file) === $shard['runtime_gzip_sha256'], "Changed shard $file");
    $raw = gzdecode(file_get_contents($file));
    demand(hash('sha256', $raw) === $shard['runtime_payload_sha256'], "Changed workflow payload $file");
    $items = json_decode($raw, true, 512, JSON_THROW_ON_ERROR)['items'];
    demand(count($items) === $shard['workflow_count'], "Incomplete shard $file");
    foreach ($items as $id => $workflow) {
        demand(isset($index[$id]) && !isset($workflows[$id]) && $id === $workflow['id'], "Invalid workflow $id");
        demand(basename($shard['path']) === $index[$id]['shard'], "Wrong shard for $id");
        $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'workflow','dry_run'=>true]);
        demand(!empty($route['compiled']) && $route['workflow_id'] === $id, "Cannot select exact workflow $id");
        $workflows[$id] = true;
        demand(count($workflow['phases']) === $index[$id]['phase_count'], "Phase count mismatch $id");
        $phases = [];
        foreach ($workflow['phases'] as $phase) {
            demand(!isset($phases[$phase['id']]), "Duplicate phase in $id");
            $phases[$phase['id']] = true;
            $kind = $phase['executor_kind'];
            $known = ($kind === 'tool' && isset($tools[$phase['tool']]))
                || ($kind === 'capability' && isset($seen[$phase['capability']]));
            demand($known, "Unknown phase destination in $id");
            ++$phaseCount;
        }
    }
}
demand(count($index) === count($workflows) && count($workflows) === $manifest['workflow_count'], 'Incomplete workflow index');
demand($phaseCount === $manifest['phase_count'], 'Incomplete workflow phases');
printf("PASS %d MCP tool descriptors, %d gateway tools, %d workflows, %d phase destinations\n",
    count($tools), count((array)$public), count($workflows), $phaseCount);

// The canonical inventory can contain operations that are absent from the compiled index.
$missing = [];
foreach ($expected as $id => $cap) {
    $result = $find(['query'=>$id, 'limit'=>1]);
    if (($result['items'][0]['id'] ?? null) !== $id) {
        $missing[] = $id;
        continue;
    }
}
demand($missing === [], 'Missing exact capability IDs: ' . implode(', ', $missing));
foreach ($expected as $id => $cap) {
    $description = PRSTUDIO_UC_Capability_Registry::describe($id);
    $result = $find(['query'=>$id, 'limit'=>1]);
    demand($result['items'][0]['annotations'] === $description['tool_annotations'], "Search annotations differ for $id");
    $args = ['query'=>strtoupper($id), 'limit'=>1];
    demand($find($args + ['domain'=>'unmatched_fixture_domain'])['items'] === [], "Search domain filter leaked $id");
    $native = $find($args + ['include_legacy'=>false]);
    demand($native['count'] === (($cap['source']['kind'] ?? '') === 'native' ? 1 : 0), "Search native filter differs for $id");
    demand($native['total_capabilities'] === count($expected), "Wrong search count for $id");
}
$normalized = $find(['query'=>'  AGENCY.STATUS  ', 'limit'=>1]);
demand(($normalized['items'][0]['id'] ?? null) === 'agency.status', 'Exact search lost case or whitespace normalization');
require_once $root . '/includes/class-prstudio-uc-complete-runtime-registry.php';
$semantic = $find(['query'=>'browser screenshot capture', 'limit'=>5]);
demand(!empty($semantic['items']) && $semantic['source'] === 'unified-operation-index-v1', 'Semantic query lost the operation index');
printf("PASS exact discovery for %d capability IDs, filters, annotations and semantic search\n", count($expected));


// Actual MCP transport redaction must preserve the safe HTML after removing
// query secrets. The final gauge remains blocking for any non-redacted secret.
require_once $root . '/includes/class-prstudio-uc-context-leak-gauge.php';
$markup = '<a href="https://example.test/?access_token=fixture-private-value&amp;client_secret=another-private-value">Product</a>';
$clean = PRSTUDIO_UC_Memory::redact(['html'=>$markup]);
demand($clean['html'] === '<a href="https://example.test/?access_token=[REDACTED]&amp;client_secret=[REDACTED]">Product</a>',
    'Redaction must retain HTML delimiters and non-sensitive content');
$gauge = static fn(string $html, array $context = []): bool => PRSTUDIO_UC_Context_Leak_Gauge::blocking_verdict(['html'=>$html], $context)['blocked'];
demand(!$gauge($clean['html']), 'Exact redaction sentinel is not a context leak');
demand(!$gauge('<a href="?id_token=%5BREDACTED%5D">link</a>'), 'URL-encoded redaction sentinel is safe');
demand($gauge('<a href="?access_token=[REDACTED]suffix-secret">link</a>'), 'Sentinel prefix must not whitelist an appended secret');
demand($gauge('<a href="?access_token=%5BREDACTED%5Dsuffix-secret">link</a>'), 'Encoded sentinel prefix must not whitelist an appended secret');
demand($gauge('<a href="?id=1&amp;client_secret=fixture-private-value">link</a>'), 'HTML entity query separators must not bypass the leak guard');
demand($gauge('<p>prefix fixture-known-secret suffix</p>', ['known_secrets'=>['fixture-known-secret']]), 'Embedded known secret must be blocked');
$delivered = $cleanResult->invoke(null, ['html'=>$markup], $owner);
demand(($delivered['html'] ?? null) === $clean['html'], 'Safe HTML must pass actual MCP clean_result');
$blocked = $cleanResult->invoke(null, ['html'=>'<p>eyJabcdefghijk.abcdefghijk.abcdefghijk</p>'], $owner);
demand(($blocked['error']['code'] ?? null) === 'context_leak_blocked', 'Real unredacted secret must remain blocked');
echo "PASS sanitized HTML delivery, exact sentinel boundaries, embedded known-secret detection and fail-closed guard\n";
)), 'Malformed evidence hash must be rejected');
unset($receipt['browser_evidence_delivery']);
$receipt['unexpected_public_field'] = true;
demand(is_wp_error($validateOutput->invoke(null, $receipt, $schema, '
foreach (array_keys($tools) as $tool_name) {
    $args = ['tool'=>$tool_name];
    $entry = PRSTUDIO_UC_MCP_V5::tool_manual($args);
    $delivery = $deliver->invoke(null, $entry, 'prstudio_tool_manual', '', $owner, $args);
    $wire_manual = json_decode($delivery['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR)['result'];
    foreach (['input_schema','output_schema','annotations','command_binding'] as $field) {
        $wanted = json_decode(json_encode($entry[$field] ?? null, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        demand(!$delivery['isError'] && ($wire_manual[$field] ?? null) === $wanted,
            "MCP result altered the $tool_name manual field $field");
    }
}
$untrusted = PRSTUDIO_UC_MCP_V5::tool_manual(['tool'=>'browser_trace']);
$untrusted['input_schema']['properties']['session_token'] = 'private-fixture';
$delivery = $deliver->invoke(null, $untrusted, 'prstudio_tool_manual', '', $owner, ['tool'=>'browser_trace']);
demand(!str_contains($delivery['content'][0]['text'], 'private-fixture'), 'Untrusted manual data bypassed redaction');
$response = ['rows'=>array_fill(0, 400, ['label'=>str_repeat('È🍐β', 70),
    'href'=>'https://example.test/?token=private-fixture'])];
$expectedResponse = PRSTUDIO_UC_Memory::redact($response);
$page = $cleanResult->invoke(null, $response, $owner);
demand(!empty($page['result']['has_more']), 'Large response must use explicit readback pages');
$ref = $page['result']['result_ref'];
$hash = $page['result']['sha256'];
$otherOwner = $readPage->invoke(null, ['result_ref'=>$ref], ['client_id'=>'other-fixture']);
demand(($otherOwner['error']['code'] ?? null) === 'result_readback_unavailable', 'Readback crossed the OAuth owner boundary');
$assembled = '';
do {
    $item = $page['result'];
    demand($item['result_ref'] === $ref && $item['sha256'] === $hash
        && $item['offset'] === strlen($assembled) && preg_match('//u', $item['json_page']) === 1,
        'Result page drifted, skipped data or broke UTF-8');
    $assembled .= $item['json_page'];
    if (!$item['has_more']) break;
    $next = $page['next_action'];
    demand($next['tool'] === 'prstudio_command' && $next['arguments']['read_only']
        && $next['arguments']['args']['offset'] === strlen($assembled), 'Next action must read the exact next page');
    $read = $readPage->invoke(null, $next['arguments']['args'], $owner);
    $serialized = $deliver->invoke(null, $read, 'prstudio_command', '', $owner, $next['arguments']);
    $page = $serialized['structuredContent']['result'];
    demand(!$serialized['isError'] && $serialized['structuredContent']['data']['json_page'] === $read['result']['json_page'],
        'The published MCP page projection must preserve the stored bytes');
} while (strlen($assembled) < $item['total_bytes']);
demand($item['complete'] && hash('sha256', $assembled) === $hash
    && json_decode($assembled, true, 512, JSON_THROW_ON_ERROR) === $expectedResponse, 'Paged MCP result lost data');
echo "PASS complete UTF-8 result readback with verified hash and OAuth owner isolation\n";

$directory = "$root/runtime/workflows";
function load_workflow_document(string $path): array {
    return json_decode(gzdecode(file_get_contents($path)), true, 512, JSON_THROW_ON_ERROR);
}
$manifest = load_workflow_document("$directory/manifest.json.gz");
$index = load_workflow_document("$directory/index.json.gz")['items'];
$workflows = [];
$phaseCount = 0;
$fixtures = ['id'=>1,'path'=>'fixture.txt','search'=>'fixture','replace'=>'updated',
    'content'=>'fixture content','plugin'=>'fixture/plugin.php','stylesheet'=>'fixture-theme'];
foreach ($expected as $id=>$contract) {
    $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'capability']);
    if (empty($route['compiled'])) {
        demand(in_array($route['error'] ?? null, ['mutation_target_required','filesystem_arguments_required'], true),
            "Advertised capability is not routable: $id");
        $arguments = [];
        foreach ($route['missing_fields'] as $alternatives) {
            $field = explode('|', $alternatives)[0];
            demand(isset($fixtures[$field]), "No safe compile-only fixture for $field");
            $arguments[$field] = $fixtures[$field];
        }
        $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'capability','args'=>$arguments]);
    }
    demand(!empty($route['compiled']) && $route['intent'] === $id, "Capability $id did not compile to its exact operation");
    if (($contract['source']['kind'] ?? null) === 'native' && $route['executor_lane'] === 'wordpress_native') {
        $inDomain = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'capability',
            'domain'=>$contract['domain'],'args'=>$route['arguments']]);
        demand(!empty($inDomain['compiled']) && $inDomain['intent'] === $id
            && $inDomain['executor_lane'] === $route['executor_lane'] && $inDomain['read_only'] === $route['read_only'],
            "Published domain did not preserve the exact native route for $id");
    }
}
foreach (['twin.sync','sentinel.scan'] as $name) {
    $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$name,'operation_kind'=>'capability','domain'=>'operations']);
    demand(!empty($route['compiled']) && $route['mutation'] && !$route['read_only']
        && !PRSTUDIO_UC_Capability_Registry::describe($name)['read_only'],
        "Stateful maintenance must be advertised and routed as a mutation: $name");
}
foreach ($manifest['shards'] as $shard) {
    $file = "$directory/" . $shard['path'] . '.gz';
    demand(hash_file('sha256', $file) === $shard['runtime_gzip_sha256'], "Changed shard $file");
    $raw = gzdecode(file_get_contents($file));
    demand(hash('sha256', $raw) === $shard['runtime_payload_sha256'], "Changed workflow payload $file");
    $items = json_decode($raw, true, 512, JSON_THROW_ON_ERROR)['items'];
    demand(count($items) === $shard['workflow_count'], "Incomplete shard $file");
    foreach ($items as $id => $workflow) {
        demand(isset($index[$id]) && !isset($workflows[$id]) && $id === $workflow['id'], "Invalid workflow $id");
        demand(basename($shard['path']) === $index[$id]['shard'], "Wrong shard for $id");
        $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'workflow','dry_run'=>true]);
        demand(!empty($route['compiled']) && $route['workflow_id'] === $id, "Cannot select exact workflow $id");
        $workflows[$id] = true;
        demand(count($workflow['phases']) === $index[$id]['phase_count'], "Phase count mismatch $id");
        $phases = [];
        foreach ($workflow['phases'] as $phase) {
            demand(!isset($phases[$phase['id']]), "Duplicate phase in $id");
            $phases[$phase['id']] = true;
            $kind = $phase['executor_kind'];
            $known = ($kind === 'tool' && isset($tools[$phase['tool']]))
                || ($kind === 'capability' && isset($seen[$phase['capability']]));
            demand($known, "Unknown phase destination in $id");
            ++$phaseCount;
        }
    }
}
demand(count($index) === count($workflows) && count($workflows) === $manifest['workflow_count'], 'Incomplete workflow index');
demand($phaseCount === $manifest['phase_count'], 'Incomplete workflow phases');
printf("PASS %d MCP tool descriptors, %d gateway tools, %d workflows, %d phase destinations\n",
    count($tools), count((array)$public), count($workflows), $phaseCount);

// The canonical inventory can contain operations that are absent from the compiled index.
$missing = [];
foreach ($expected as $id => $cap) {
    $result = $find(['query'=>$id, 'limit'=>1]);
    if (($result['items'][0]['id'] ?? null) !== $id) {
        $missing[] = $id;
        continue;
    }
}
demand($missing === [], 'Missing exact capability IDs: ' . implode(', ', $missing));
foreach ($expected as $id => $cap) {
    $description = PRSTUDIO_UC_Capability_Registry::describe($id);
    $result = $find(['query'=>$id, 'limit'=>1]);
    demand($result['items'][0]['annotations'] === $description['tool_annotations'], "Search annotations differ for $id");
    $args = ['query'=>strtoupper($id), 'limit'=>1];
    demand($find($args + ['domain'=>'unmatched_fixture_domain'])['items'] === [], "Search domain filter leaked $id");
    $native = $find($args + ['include_legacy'=>false]);
    demand($native['count'] === (($cap['source']['kind'] ?? '') === 'native' ? 1 : 0), "Search native filter differs for $id");
    demand($native['total_capabilities'] === count($expected), "Wrong search count for $id");
}
$normalized = $find(['query'=>'  AGENCY.STATUS  ', 'limit'=>1]);
demand(($normalized['items'][0]['id'] ?? null) === 'agency.status', 'Exact search lost case or whitespace normalization');
require_once $root . '/includes/class-prstudio-uc-complete-runtime-registry.php';
$semantic = $find(['query'=>'browser screenshot capture', 'limit'=>5]);
demand(!empty($semantic['items']) && $semantic['source'] === 'unified-operation-index-v1', 'Semantic query lost the operation index');
printf("PASS exact discovery for %d capability IDs, filters, annotations and semantic search\n", count($expected));


// Actual MCP transport redaction must preserve the safe HTML after removing
// query secrets. The final gauge remains blocking for any non-redacted secret.
require_once $root . '/includes/class-prstudio-uc-context-leak-gauge.php';
$markup = '<a href="https://example.test/?access_token=fixture-private-value&amp;client_secret=another-private-value">Product</a>';
$clean = PRSTUDIO_UC_Memory::redact(['html'=>$markup]);
demand($clean['html'] === '<a href="https://example.test/?access_token=[REDACTED]&amp;client_secret=[REDACTED]">Product</a>',
    'Redaction must retain HTML delimiters and non-sensitive content');
$gauge = static fn(string $html, array $context = []): bool => PRSTUDIO_UC_Context_Leak_Gauge::blocking_verdict(['html'=>$html], $context)['blocked'];
demand(!$gauge($clean['html']), 'Exact redaction sentinel is not a context leak');
demand(!$gauge('<a href="?id_token=%5BREDACTED%5D">link</a>'), 'URL-encoded redaction sentinel is safe');
demand($gauge('<a href="?access_token=[REDACTED]suffix-secret">link</a>'), 'Sentinel prefix must not whitelist an appended secret');
demand($gauge('<a href="?access_token=%5BREDACTED%5Dsuffix-secret">link</a>'), 'Encoded sentinel prefix must not whitelist an appended secret');
demand($gauge('<a href="?id=1&amp;client_secret=fixture-private-value">link</a>'), 'HTML entity query separators must not bypass the leak guard');
demand($gauge('<p>prefix fixture-known-secret suffix</p>', ['known_secrets'=>['fixture-known-secret']]), 'Embedded known secret must be blocked');
$delivered = $cleanResult->invoke(null, ['html'=>$markup], $owner);
demand(($delivered['html'] ?? null) === $clean['html'], 'Safe HTML must pass actual MCP clean_result');
$blocked = $cleanResult->invoke(null, ['html'=>'<p>eyJabcdefghijk.abcdefghijk.abcdefghijk</p>'], $owner);
demand(($blocked['error']['code'] ?? null) === 'context_leak_blocked', 'Real unredacted secret must remain blocked');
echo "PASS sanitized HTML delivery, exact sentinel boundaries, embedded known-secret detection and fail-closed guard\n";
)), 'Unknown public field must remain rejected');
echo "PASS strict MCP output contract for no-effect errors, polling and browser evidence receipts\n";

foreach (array_keys($tools) as $tool_name) {
    $args = ['tool'=>$tool_name];
    $entry = PRSTUDIO_UC_MCP_V5::tool_manual($args);
    $delivery = $deliver->invoke(null, $entry, 'prstudio_tool_manual', '', $owner, $args);
    $wire_manual = json_decode($delivery['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR)['result'];
    foreach (['input_schema','output_schema','annotations','command_binding'] as $field) {
        $wanted = json_decode(json_encode($entry[$field] ?? null, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        demand(!$delivery['isError'] && ($wire_manual[$field] ?? null) === $wanted,
            "MCP result altered the $tool_name manual field $field");
    }
}
$untrusted = PRSTUDIO_UC_MCP_V5::tool_manual(['tool'=>'browser_trace']);
$untrusted['input_schema']['properties']['session_token'] = 'private-fixture';
$delivery = $deliver->invoke(null, $untrusted, 'prstudio_tool_manual', '', $owner, ['tool'=>'browser_trace']);
demand(!str_contains($delivery['content'][0]['text'], 'private-fixture'), 'Untrusted manual data bypassed redaction');
$response = ['rows'=>array_fill(0, 400, ['label'=>str_repeat('È🍐β', 70),
    'href'=>'https://example.test/?token=private-fixture'])];
$expectedResponse = PRSTUDIO_UC_Memory::redact($response);
$page = $cleanResult->invoke(null, $response, $owner);
demand(!empty($page['result']['has_more']), 'Large response must use explicit readback pages');
$ref = $page['result']['result_ref'];
$hash = $page['result']['sha256'];
$otherOwner = $readPage->invoke(null, ['result_ref'=>$ref], ['client_id'=>'other-fixture']);
demand(($otherOwner['error']['code'] ?? null) === 'result_readback_unavailable', 'Readback crossed the OAuth owner boundary');
$assembled = '';
do {
    $item = $page['result'];
    demand($item['result_ref'] === $ref && $item['sha256'] === $hash
        && $item['offset'] === strlen($assembled) && preg_match('//u', $item['json_page']) === 1,
        'Result page drifted, skipped data or broke UTF-8');
    $assembled .= $item['json_page'];
    if (!$item['has_more']) break;
    $next = $page['next_action'];
    demand($next['tool'] === 'prstudio_command' && $next['arguments']['read_only']
        && $next['arguments']['args']['offset'] === strlen($assembled), 'Next action must read the exact next page');
    $read = $readPage->invoke(null, $next['arguments']['args'], $owner);
    $serialized = $deliver->invoke(null, $read, 'prstudio_command', '', $owner, $next['arguments']);
    $page = $serialized['structuredContent']['result'];
    demand(!$serialized['isError'] && $serialized['structuredContent']['data']['json_page'] === $read['result']['json_page'],
        'The published MCP page projection must preserve the stored bytes');
} while (strlen($assembled) < $item['total_bytes']);
demand($item['complete'] && hash('sha256', $assembled) === $hash
    && json_decode($assembled, true, 512, JSON_THROW_ON_ERROR) === $expectedResponse, 'Paged MCP result lost data');
echo "PASS complete UTF-8 result readback with verified hash and OAuth owner isolation\n";

$directory = "$root/runtime/workflows";
function load_workflow_document(string $path): array {
    return json_decode(gzdecode(file_get_contents($path)), true, 512, JSON_THROW_ON_ERROR);
}
$manifest = load_workflow_document("$directory/manifest.json.gz");
$index = load_workflow_document("$directory/index.json.gz")['items'];
$workflows = [];
$phaseCount = 0;
$fixtures = ['id'=>1,'path'=>'fixture.txt','search'=>'fixture','replace'=>'updated',
    'content'=>'fixture content','plugin'=>'fixture/plugin.php','stylesheet'=>'fixture-theme'];
foreach ($expected as $id=>$contract) {
    $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'capability']);
    if (empty($route['compiled'])) {
        demand(in_array($route['error'] ?? null, ['mutation_target_required','filesystem_arguments_required'], true),
            "Advertised capability is not routable: $id");
        $arguments = [];
        foreach ($route['missing_fields'] as $alternatives) {
            $field = explode('|', $alternatives)[0];
            demand(isset($fixtures[$field]), "No safe compile-only fixture for $field");
            $arguments[$field] = $fixtures[$field];
        }
        $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'capability','args'=>$arguments]);
    }
    demand(!empty($route['compiled']) && $route['intent'] === $id, "Capability $id did not compile to its exact operation");
    if (($contract['source']['kind'] ?? null) === 'native' && $route['executor_lane'] === 'wordpress_native') {
        $inDomain = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'capability',
            'domain'=>$contract['domain'],'args'=>$route['arguments']]);
        demand(!empty($inDomain['compiled']) && $inDomain['intent'] === $id
            && $inDomain['executor_lane'] === $route['executor_lane'] && $inDomain['read_only'] === $route['read_only'],
            "Published domain did not preserve the exact native route for $id");
    }
}
foreach (['twin.sync','sentinel.scan'] as $name) {
    $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$name,'operation_kind'=>'capability','domain'=>'operations']);
    demand(!empty($route['compiled']) && $route['mutation'] && !$route['read_only']
        && !PRSTUDIO_UC_Capability_Registry::describe($name)['read_only'],
        "Stateful maintenance must be advertised and routed as a mutation: $name");
}
foreach ($manifest['shards'] as $shard) {
    $file = "$directory/" . $shard['path'] . '.gz';
    demand(hash_file('sha256', $file) === $shard['runtime_gzip_sha256'], "Changed shard $file");
    $raw = gzdecode(file_get_contents($file));
    demand(hash('sha256', $raw) === $shard['runtime_payload_sha256'], "Changed workflow payload $file");
    $items = json_decode($raw, true, 512, JSON_THROW_ON_ERROR)['items'];
    demand(count($items) === $shard['workflow_count'], "Incomplete shard $file");
    foreach ($items as $id => $workflow) {
        demand(isset($index[$id]) && !isset($workflows[$id]) && $id === $workflow['id'], "Invalid workflow $id");
        demand(basename($shard['path']) === $index[$id]['shard'], "Wrong shard for $id");
        $route = PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$id,'operation_kind'=>'workflow','dry_run'=>true]);
        demand(!empty($route['compiled']) && $route['workflow_id'] === $id, "Cannot select exact workflow $id");
        $workflows[$id] = true;
        demand(count($workflow['phases']) === $index[$id]['phase_count'], "Phase count mismatch $id");
        $phases = [];
        foreach ($workflow['phases'] as $phase) {
            demand(!isset($phases[$phase['id']]), "Duplicate phase in $id");
            $phases[$phase['id']] = true;
            $kind = $phase['executor_kind'];
            $known = ($kind === 'tool' && isset($tools[$phase['tool']]))
                || ($kind === 'capability' && isset($seen[$phase['capability']]));
            demand($known, "Unknown phase destination in $id");
            ++$phaseCount;
        }
    }
}
demand(count($index) === count($workflows) && count($workflows) === $manifest['workflow_count'], 'Incomplete workflow index');
demand($phaseCount === $manifest['phase_count'], 'Incomplete workflow phases');
printf("PASS %d MCP tool descriptors, %d gateway tools, %d workflows, %d phase destinations\n",
    count($tools), count((array)$public), count($workflows), $phaseCount);

// The canonical inventory can contain operations that are absent from the compiled index.
$missing = [];
foreach ($expected as $id => $cap) {
    $result = $find(['query'=>$id, 'limit'=>1]);
    if (($result['items'][0]['id'] ?? null) !== $id) {
        $missing[] = $id;
        continue;
    }
}
demand($missing === [], 'Missing exact capability IDs: ' . implode(', ', $missing));
foreach ($expected as $id => $cap) {
    $description = PRSTUDIO_UC_Capability_Registry::describe($id);
    $result = $find(['query'=>$id, 'limit'=>1]);
    demand($result['items'][0]['annotations'] === $description['tool_annotations'], "Search annotations differ for $id");
    $args = ['query'=>strtoupper($id), 'limit'=>1];
    demand($find($args + ['domain'=>'unmatched_fixture_domain'])['items'] === [], "Search domain filter leaked $id");
    $native = $find($args + ['include_legacy'=>false]);
    demand($native['count'] === (($cap['source']['kind'] ?? '') === 'native' ? 1 : 0), "Search native filter differs for $id");
    demand($native['total_capabilities'] === count($expected), "Wrong search count for $id");
}
$normalized = $find(['query'=>'  AGENCY.STATUS  ', 'limit'=>1]);
demand(($normalized['items'][0]['id'] ?? null) === 'agency.status', 'Exact search lost case or whitespace normalization');
require_once $root . '/includes/class-prstudio-uc-complete-runtime-registry.php';
$semantic = $find(['query'=>'browser screenshot capture', 'limit'=>5]);
demand(!empty($semantic['items']) && $semantic['source'] === 'unified-operation-index-v1', 'Semantic query lost the operation index');
printf("PASS exact discovery for %d capability IDs, filters, annotations and semantic search\n", count($expected));


// Actual MCP transport redaction must preserve the safe HTML after removing
// query secrets. The final gauge remains blocking for any non-redacted secret.
require_once $root . '/includes/class-prstudio-uc-context-leak-gauge.php';
$markup = '<a href="https://example.test/?access_token=fixture-private-value&amp;client_secret=another-private-value">Product</a>';
$clean = PRSTUDIO_UC_Memory::redact(['html'=>$markup]);
demand($clean['html'] === '<a href="https://example.test/?access_token=[REDACTED]&amp;client_secret=[REDACTED]">Product</a>',
    'Redaction must retain HTML delimiters and non-sensitive content');
$gauge = static fn(string $html, array $context = []): bool => PRSTUDIO_UC_Context_Leak_Gauge::blocking_verdict(['html'=>$html], $context)['blocked'];
demand(!$gauge($clean['html']), 'Exact redaction sentinel is not a context leak');
demand(!$gauge('<a href="?id_token=%5BREDACTED%5D">link</a>'), 'URL-encoded redaction sentinel is safe');
demand($gauge('<a href="?access_token=[REDACTED]suffix-secret">link</a>'), 'Sentinel prefix must not whitelist an appended secret');
demand($gauge('<a href="?access_token=%5BREDACTED%5Dsuffix-secret">link</a>'), 'Encoded sentinel prefix must not whitelist an appended secret');
demand($gauge('<a href="?id=1&amp;client_secret=fixture-private-value">link</a>'), 'HTML entity query separators must not bypass the leak guard');
demand($gauge('<p>prefix fixture-known-secret suffix</p>', ['known_secrets'=>['fixture-known-secret']]), 'Embedded known secret must be blocked');
$delivered = $cleanResult->invoke(null, ['html'=>$markup], $owner);
demand(($delivered['html'] ?? null) === $clean['html'], 'Safe HTML must pass actual MCP clean_result');
$blocked = $cleanResult->invoke(null, ['html'=>'<p>eyJabcdefghijk.abcdefghijk.abcdefghijk</p>'], $owner);
demand(($blocked['error']['code'] ?? null) === 'context_leak_blocked', 'Real unredacted secret must remain blocked');
echo "PASS sanitized HTML delivery, exact sentinel boundaries, embedded known-secret detection and fail-closed guard\n";
