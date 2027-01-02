<?php
declare(strict_types=1);

define('RPSG_TEST_LIBRARY', true);
$root = sys_get_temp_dir() . '/rpsuite-gateway-' . bin2hex(random_bytes(8));
$ingress = $root . '/plugins/rpsuite/standalone-gateway';
$private = $root . '/prstudio-unified-private';
mkdir($ingress, 0700, true);
mkdir($private, 0700);
register_shutdown_function(static function () use ($root): void {
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($root);
});
foreach (['index.php', 'gateway-job-receipts.php', 'mcp-http.php', 'resident-gateway-auth.php',
    'resident-browser-http.php', 'resident-browser-broker.php', 'resident-browser-evidence.php'] as $file) {
    if (!copy($argv[1] . '/standalone-gateway/' . $file, $ingress . '/' . $file)) {
        throw new RuntimeException('Cannot create isolated gateway fixture');
    }
}
require $ingress . '/index.php';
require $ingress . '/gateway-job-receipts.php';

function expect_gateway($condition, string $label): void {
    if (!$condition) { throw new RuntimeException($label); }
    echo "PASS $label\n";
}

$manifestUri = 'rpsuite://self/manifest';
foreach (['resource%2Finventory', 'città', '0', ' padded ', '=?base64?literal?='] as $value) {
    $encoded = PRSTUDIO_UC_MCP_HTTP::encode_name($value);
    expect_gateway(PRSTUDIO_UC_MCP_HTTP::decode_name($encoded) === $value, 'MCP header round trip for ' . $value);
}
expect_gateway(PRSTUDIO_UC_MCP_HTTP::encode_name('resource%2Finventory') === 'resource%2Finventory'
    && PRSTUDIO_UC_MCP_HTTP::decode_name('=?base64?%%%?=') === null, 'literal percent and malformed sentinel handling');
$contract = dirname($ingress) . '/contract';
mkdir($contract, 0700);
$manifestPath = $contract . '/rpsuite-self-manifest.json';
$manifest = file_get_contents($argv[1] . '/contract/rpsuite-self-manifest.json');
file_put_contents($manifestPath, $manifest);
foreach (['2026-07-28', '2025-11-25'] as $protocol) {
    $listed = PRSTUDIO_UC_MCP_HTTP::resource_response('resources/list', [], $protocol, 2)['result'];
    $read = PRSTUDIO_UC_MCP_HTTP::resource_response('resources/read', ['uri'=>$manifestUri], $protocol, 3)['result'];
    $templates = PRSTUDIO_UC_MCP_HTTP::resource_response('resources/templates/list', [], $protocol, 4)['result'];
    $missing = PRSTUDIO_UC_MCP_HTTP::resource_response('resources/read', ['uri'=>'rpsuite://self/unknown'], $protocol, 5);
    expect_gateway(array_column($listed['resources'], 'uri') === [$manifestUri] && $read['contents'][0]['text'] === $manifest
        && $templates['resourceTemplates'] === [], $protocol . ' resource discovery, exact bytes and templates');
    expect_gateway($missing['id'] === 5 && $missing['error']['code'] === ($protocol === '2026-07-28' ? -32602 : -32002)
        && (isset($read['cacheScope']) === ($protocol === '2026-07-28')), $protocol . ' resource miss and cache headers');
}
unlink($manifestPath);
$listed = PRSTUDIO_UC_MCP_HTTP::resource_response('resources/list', [], '2026-07-28', 6)['result'];
expect_gateway(!$listed['resources'], 'gateway omits the diagnostic resource in a standalone layout without it');
foreach (['tasks/get', 'tasks/update', 'tasks/cancel'] as $method) {
    $rpc = ['jsonrpc'=>'2.0', 'id'=>1, 'method'=>$method, 'params'=>['taskId'=>'job_opaque']];
    expect_gateway(rpsg_routing_headers(json_encode($rpc, JSON_THROW_ON_ERROR), '2026-07-28') ===
        ['Mcp-Method: ' . $method, 'Mcp-Name: job_opaque'], $method . ' forwards the exact task identity');
}
unset($rpc['id']);
expect_gateway(PRSTUDIO_UC_MCP_HTTP::validate_request($rpc)['error']['code'] === -32600,
    'modern requests without a JSON-RPC ID do not enter dispatch');

$jobId = 'job_' . str_repeat('a', 24);
expect_gateway(rpsg_recovery_job_handle(['operation'=>'workflow_status','args'=>['request_id'=>$jobId]]) === $jobId
    && rpsg_recovery_job_handle(['operation'=>'workflow_status','args'=>['request_id'=>'ordinary-workflow']]) === ''
    && rpsg_recovery_job_handle(['operation'=>'finalize_redirect','args'=>['request_id'=>$jobId]]) === '',
    'misrouted workflow status keeps only a concrete outer gateway job identity');
$seed = [
    'job_id'=>$jobId, 'effect'=>'write', 'status'=>'queued', 'not_before'=>time(),
    'created_at'=>time(), 'updated_at'=>time(), 'site_calls'=>0, 'dispatch_count'=>0,
    'fingerprint'=>str_repeat('b', 64), 'principal_hash'=>str_repeat('c', 64),
    'plan_hash'=>str_repeat('d', 64),
    'args'=>['operation'=>'browser_open', 'args'=>['url'=>'https://fixture.invalid/']],
];
$cancelledId = 'job_' . str_repeat('f', 24);
$transportError = rpsg_rpc_structured_result(['result'=>[
    'isError'=>true,
    'structuredContent'=>['status'=>'pending','terminal'=>false,'next_action'=>['tool'=>'prstudio_job']],
]]);
expect_gateway(rpsg_worker_outcome($transportError, false) === 'failed' && !rpsg_result_is_nonterminal($transportError),
    'an MCP tool error cannot look completed or enqueue another step');
foreach (['failed','dead_letter','execution_result_unverified'] as $status) {
    $job = array_replace($seed, ['status'=>$status]);
    $wire = rpsg_job_tool_result($job, rpsg_job_view($job));
    expect_gateway($wire['isError'] === ($status !== 'execution_result_unverified') && $wire['structuredContent']['status'] === $status,
        "job polling preserves the operational status and correct MCP error flag for $status");
}
$known = array_replace($seed,['status'=>'execution_result_unverified','site_calls'=>1,'result'=>[
    'provider'=>'fixture','data'=>['sha256'=>str_repeat('a',64)],'verified'=>false,
    'effect'=>['requested'=>'mutation','executed'=>true,'mutated'=>true,'committed'=>null,'simulation'=>false],
    'verification'=>['status'=>'unverified','verified'=>false,'evidence'=>['readback_required'=>true]],
]]);
$wire = rpsg_job_tool_result($known,rpsg_job_view($known));
$p = $wire['structuredContent'];
expect_gateway(!$wire['isError'] && !$p['ok'] && !$p['verified'] && $p['terminal']
    && $p['effect']['executed'] === true && $p['effect']['mutated'] === true && $p['effect']['committed'] === null
    && $p['do_not_repeat_mutation'] && $p['readback_required_before_retry']
    && $p['data']['sha256'] === str_repeat('a',64) && !$p['error']['retryable'],
    'executed but unverified write remains readable without certifying or retrying');
$schema = json_decode(file_get_contents($argv[1].'/standalone-gateway/public-tools.json'),true)['prstudio_job']['outputSchema'];
expect_gateway(!array_diff(array_keys($p),array_keys($schema['properties']))
    && !array_diff($schema['required'],array_keys($p)) && $p['provider']==='fixture'
    && is_array($p['result']) && is_object($p['error']['details']) && !isset($p['next_action']),
    'gateway receipt conforms to the advertised top-level contract');
$readback = ['result'=>['readback_only'=>true,'has_more'=>true,'encoding'=>'json_utf8',
    'result_ref'=>'rb_'.str_repeat('c',32),'offset'=>0,'next_offset'=>4,'total_bytes'=>10,'json_page'=>'{"a"']];
$firstPage = rpsg_job_view(array_replace($seed,['status'=>'execution_result_unverified','result'=>$readback]));
expect_gateway($firstPage['verified'] !== true && $firstPage['result']['result']['offset'] === 0
    && $firstPage['next_action']['arguments']['args']['offset'] === 4 && $firstPage['do_not_repeat_mutation'],
    'gateway exposes the first stored page and its owner-bound readback without certifying a write');
$envelopedReadback = ['result'=>$readback, 'data'=>$readback['result'], 'status'=>'pending', 'terminal'=>false];
expect_gateway(rpsg_result_readback_action($envelopedReadback) === $firstPage['next_action'],
    'the normalized WordPress envelope carries the same explicit readback cursor');
$readback['result']['next_offset'] = 5;
expect_gateway(rpsg_result_readback_action($readback) === null, 'gateway does not advertise an inconsistent byte cursor');
foreach (['twin.sync','sentinel.scan'] as $name) {
    expect_gateway(rpsg_job_effect(['operation'=>$name,'operation_kind'=>'capability']) === 'write',
        "Gateway requires write admission for $name");
}
expect_gateway(rpsg_retry_delay(['retry_after'=>'100']) === 100
    && rpsg_retry_delay(['retry_after'=>'1200']) === 300 && rpsg_retry_delay(['retry_after'=>'invalid']) === 5,
    'retry delay follows bounded upstream Retry-After headers');
$competitorId = 'job_' . str_repeat('9', 24);
$cancelled = array_replace($seed, ['job_id'=>$cancelledId,'fingerprint'=>str_repeat('f',64)]);
$competitor = array_replace($seed, ['job_id'=>$competitorId,'fingerprint'=>str_repeat('9',64)]);
$interruptedId = 'job_' . str_repeat('8', 24);
$interrupted = array_replace($seed, [
    'job_id'=>$interruptedId, 'fingerprint'=>str_repeat('8',64), 'status'=>'running', 'site_calls'=>2,
    'next_action'=>['tool'=>'prstudio_command','arguments'=>['operation'=>'browser_open']],
]);
$state = ['secret'=>str_repeat('e', 64), 'jobs'=>[
    $jobId=>$seed, $cancelledId=>$cancelled, $competitorId=>$competitor, $interruptedId=>$interrupted,
]];
file_put_contents($private . '/gateway-state.php', RPSG_RECEIPT_PREFIX . json_encode($state, JSON_THROW_ON_ERROR));
$readToken = rpsg_token_material($state, 'fixture-client', 'prstudio.read', 'https://fixture.invalid/mcp');
rpsg_with_state(static function (array &$saved) use ($readToken): bool {
    $saved['tokens'][$readToken['id']] = $readToken['record'];
    return true;
}, true);
$bearer = $readToken['response']['access_token'];
expect_gateway(rpsg_token_access($bearer) === ['status'=>'authorized','client_id'=>'fixture-client']
    && rpsg_token_access($bearer, true)['status'] === 'insufficient_scope'
    && rpsg_token_access('invalid')['status'] === 'invalid_token', 'fixture bearer authorizes resource reads and excludes writes');
expect_gateway(!rpsg_public_call_requires_write('prstudio_recover', ['operation'=>'work_status','work_id'=>'work_fixture'], [])
    && rpsg_public_call_requires_write('prstudio_recover', ['operation'=>'finalize','job_id'=>'work_fixture','read_only'=>true], [])
    && rpsg_public_call_requires_write('prstudio_cancel', ['job_id'=>'work_fixture'], []),
    'work inspection is read-only and a handle or read-only flag cannot authorize cancellation or finalization');
// Keep read admission, occurrence identity and mutation deduplication on resident contracts.
$statusArgs=['operation'=>'prstudio_health','read_only'=>true];
$commandDef=['annotations'=>['readOnlyHint'=>false]];
expect_gateway(rpsg_job_effect($statusArgs)==='read', 'explicit resident health read is locked to read scope');
expect_gateway(!rpsg_public_call_requires_write('prstudio_command',$statusArgs,$commandDef), 'read-only bearer can request resident health');
$navigation=['domain'=>'browser','entity'=>'browser','operation_kind'=>'tool',
    'operation'=>'browser_viewport','request_id'=>'fixture-navigation-a'];
$otherNavigation=array_replace($navigation,['request_id'=>'fixture-navigation-b']);
expect_gateway(rpsg_job_fingerprint($state,'fixture-client',$navigation)!==rpsg_job_fingerprint($state,'fixture-client',$otherNavigation)
    && rpsg_job_fingerprint($state,'fixture-client',$navigation)===rpsg_job_fingerprint($state,'fixture-client',$navigation),
    'independent resident observations get fresh identities while explicit retries are stable');
$explicit=$statusArgs+['idempotency_key'=>'status-occurrence'];
expect_gateway(rpsg_job_fingerprint($state,'fixture-client',$explicit)===rpsg_job_fingerprint($state,'fixture-client',$explicit)
    && rpsg_job_fingerprint($state,'other-client',$explicit)!==rpsg_job_fingerprint($state,'fixture-client',$explicit),
    'explicit occurrence preserves replay identity and principal isolation');
$mutating=['operation'=>'twin.sync','operation_kind'=>'capability'];
expect_gateway(rpsg_job_effect($mutating)==='write'
    && rpsg_job_fingerprint($state,'fixture-client',$mutating)===rpsg_job_fingerprint($state,'fixture-client',$mutating)
    && rpsg_public_call_requires_write('prstudio_command',$mutating,$commandDef),
    'unkeyed mutations retain payload deduplication and write scope');
// The standalone fixture has no exact runtime registry: unknown unmarked commands must fail closed.
$unmarked=['operation'=>'fixture.unknown.read'];
foreach ([
    $unmarked+['commands'=>[$mutating]],
    $unmarked+['intent'=>'twin.sync'],
    $unmarked+['operation_kind'=>'workflow'],
    $unmarked+['args'=>['id'=>71]],
] as $mixed) {
    expect_gateway(rpsg_job_effect($mixed)==='write' && rpsg_public_call_requires_write('prstudio_command',$mixed,$commandDef),
        'mixed or unknown unmarked command is not granted implicit read scope');
}
// Old installations may contain a bearer record with a shared pseudo-client.
$legacy = rpsg_token_material($state, 'legacy-migrated', 'prstudio.read prstudio.write', 'https://fixture.invalid/mcp');
rpsg_with_state(static function (array &$saved) use ($legacy): bool {
    $saved['tokens'][$legacy['id']] = $legacy['record'] + ['legacy_migrated'=>true];
    return true;
}, true);
expect_gateway(rpsg_token_access($legacy['response']['access_token'])['status']==='legacy_probe_required',
    'cached shared legacy owner is never authorized from local state');
$probe = static fn(string $client, string $scope, int $expiry): array => [
    'ok'=>true,'status'=>200,'body'=>json_encode(['jsonrpc'=>'2.0','id'=>'gateway-auth-probe',
        'result'=>['_meta'=>['rpsuite/oauthScope'=>$scope,'rpsuite/oauthClientId'=>$client,'rpsuite/oauthAccessExpiresAt'=>$expiry]]])
];
$first=rpsg_legacy_probe_decision($probe('fixture-a','prstudio.read',time()+60),false);
$second=rpsg_legacy_probe_decision($probe('fixture-b','prstudio.read prstudio.write',time()+60),true);
expect_gateway($first===['status'=>'authorized','client_id'=>'fixture-a'] && $second===['status'=>'authorized','client_id'=>'fixture-b']
    && rpsg_owner_binding($state,$first['client_id'])!==rpsg_owner_binding($state,$second['client_id']),
    'authenticated legacy clients retain distinct signed backend owners');
expect_gateway(rpsg_legacy_probe_decision($probe('https://chatgpt.com/oauth/client-metadata.json','prstudio.read',time()+60),false)===['status'=>'authorized','client_id'=>'https://chatgpt.com/oauth/client-metadata.json'],
    'URL-form MCP client identifiers retain their exact authenticated identity');
expect_gateway(rpsg_legacy_probe_decision($probe('fixture-a','prstudio.read',time()+60),true)['status']==='insufficient_scope'
    && rpsg_legacy_probe_decision($probe('fixture-a','prstudio.read',time()-1),false)['status']==='expired_token',
    'legacy scope and real expiry never widen');
foreach (['','legacy-migrated',"bad\nclient"] as $bad) {
    expect_gateway(rpsg_legacy_probe_decision($probe($bad,'prstudio.read',time()+60),false)['status']==='auth_provider_unavailable',
        'missing, shared or invalid attested owner fails closed');
}
expect_gateway(rpsg_legacy_probe_decision(['ok'=>false,'status'=>503,'body'=>''],false)['status']==='auth_provider_unavailable'
    && rpsg_legacy_probe_decision(['ok'=>true,'status'=>401,'body'=>''],false)['status']==='invalid_token',
    'legacy backend outage and revocation are distinguished');
expect_gateway(!rpsg_job_owned(['principal_hash'=>hash('sha256','legacy-migrated')],$first['client_id']),
    'old ambiguous jobs are not reassigned to an identified owner');
$stateFile = $private . '/gateway-state.php';
$savedState = file_get_contents($stateFile);
$oversized = json_decode(substr($savedState, strlen(RPSG_RECEIPT_PREFIX)), true, 512, JSON_THROW_ON_ERROR);
$oversized['uncompacted_fixture'] = str_repeat('q', RPSG_MAX_STATE_BYTES);
$fullState = RPSG_RECEIPT_PREFIX . json_encode($oversized, JSON_THROW_ON_ERROR);
file_put_contents($stateFile, $fullState);
try {
    expect_gateway(rpsg_with_state(static fn(array &$state): bool => true, true) === null
        && rpsg_token_access($bearer) === ['status'=>'authorized','client_id'=>'fixture-client']
        && file_get_contents($stateFile) === $fullState,
        'valid bearer remains usable when the state cannot be committed and auth does not write');
    $oversized['tokens'][$readToken['id']]['access_exp'] = time()-1;
    file_put_contents($stateFile, RPSG_RECEIPT_PREFIX . json_encode($oversized, JSON_THROW_ON_ERROR));
    expect_gateway(rpsg_token_access($bearer)['status'] === 'expired_token',
        'expired OAuth is distinguishable from a saturated state store');
    file_put_contents($stateFile, RPSG_RECEIPT_PREFIX . '{}');
    expect_gateway(rpsg_token_access($bearer)['status'] === 'auth_store_unavailable',
        'unreadable OAuth state is distinguishable from rejected credentials');
} finally {
    file_put_contents($stateFile, $savedState);
}
$activeConflict = rpsg_job_view(array_replace($seed, [
    'status'=>'failed', 'site_calls'=>1, 'result'=>['ok'=>false,
        'error'=>['code'=>'prstudio_active_work_requires_verification','details'=>['work_id'=>'work_fixture']]],
]));
expect_gateway($activeConflict['terminal'] && !empty($activeConflict['job_id']) && $activeConflict['work_id'] === 'work_fixture'
    && $activeConflict['next_action'] === ['tool'=>'prstudio_recover','arguments'=>[
        'operation'=>'work_status','work_id'=>'work_fixture','read_only'=>true]]
    && $activeConflict['effect']['executed'] === false && $activeConflict['effect']['mutated'] === false,
    'gateway preserves a distinct work recovery handle even when the rejected job is terminal');

$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aF1sAAAAASUVORK5CYII=';
$image = ['type'=>'image', 'mimeType'=>'image/png', 'data'=>$png];
rpsg_store_job_image($jobId, ['result'=>['content'=>[$image]]]);
$successful = array_replace($seed, ['status'=>'completed', 'result'=>['ok'=>true]]);
expect_gateway((rpsg_job_tool_result($successful, ['ok'=>true])['content'][1] ?? []) === $image, 'async gateway job preserves the verified image block');
expect_gateway((rpsg_task_result_from_job($successful, true)['result']['content'][1] ?? []) === $image, 'MCP tasks/get retains the image block');
expect_gateway(count(rpsg_job_tool_result(array_replace($successful, ['job_id'=>$competitorId]), ['ok'=>true])['content']) === 1, 'another job cannot return these image bytes');
expect_gateway(!str_contains((string)file_get_contents($private . '/gateway-state.php'), $png), 'image never expands the durable gateway state');
$imageRaw=base64_decode($png,true);
$delivery=['available'=>true,'status'=>'mcp_image_block','sha256'=>hash('sha256',$imageRaw),'bytes'=>strlen($imageRaw)];
$imageView=rpsg_job_tool_result($successful,['result'=>['image_delivery'=>$delivery]]);
expect_gateway($imageView['structuredContent']['image_delivery']['available'] && $imageView['content'][1]===$image,'gateway returns matching image bytes and delivery status together');
$badDelivery=array_replace($delivery,['sha256'=>str_repeat('0',64)]);
$imageView=rpsg_job_tool_result($successful,['result'=>['image_delivery'=>$badDelivery]]);
expect_gateway(!$imageView['structuredContent']['image_delivery']['available'] && count($imageView['content'])===1,'wrong image hash cannot claim pixel delivery');

$firstLease = rpsg_acquire_job_lease($jobId);
expect_gateway(is_array($firstLease) && !empty($firstLease['_worker_lease_token']), 'first competing worker obtains a fenced lease');
expect_gateway(!rpsg_acquire_job_lease($jobId), 'duplicate worker cannot reacquire the same job lease');
$parallel = rpsg_run_worker($state, $jobId);
expect_gateway($parallel['site_calls'] === 0 && rpsg_get_job($jobId)['status'] === 'queued', 'competing worker cannot change owner state');
$firstToken = $firstLease['_worker_lease_token'];
rpsg_with_state(static function(array &$s) use($jobId): bool {
    foreach (['leases','resource_locks'] as $bucket) {
        foreach ($s[$bucket] as &$row) {
            if (($row['job_id'] ?? '') === $jobId) $row['expires_at'] = time()-1;
        }
        unset($row);
    }
    return true;
},true);
$secondLease = rpsg_acquire_job_lease($jobId);
expect_gateway(is_array($secondLease) && $secondLease['_worker_lease_token'] !== $firstToken, 'expired worker receives a different lease acquisition identity');
$secondToken = $secondLease['_worker_lease_token'];
expect_gateway(rpsg_update_job($jobId,['status'=>'running','site_calls'=>99],$firstToken) === null
    && rpsg_get_job($jobId)['site_calls'] === 0, 'stale worker cannot overwrite the successor state');
rpsg_release_job_lease($jobId,$firstToken);
expect_gateway(!rpsg_acquire_job_lease($jobId) && !rpsg_acquire_job_lease($competitorId), 'stale release cannot unlock successor or competing write');
expect_gateway(rpsg_update_job($jobId,['not_before'=>time()],$secondToken) !== null
    && !isset(rpsg_get_job($jobId)['_worker_lease_token']), 'current fence permits updates without leaking token into job record');
$fixtureEffect = 'effect_lease_fixture';
$previousEffect = (string)($secondLease['effect_id'] ?? '');
rpsg_update_job($jobId,['effect_id'=>$fixtureEffect],$secondToken);
expect_gateway(!rpsg_effect_state($fixtureEffect,'COMMITTED',[],$jobId,$firstToken)
    && rpsg_effect_state($fixtureEffect,'PREPARED',[],$jobId,$secondToken)
    && !rpsg_effect_state($fixtureEffect,'UNKNOWN',[],$jobId,$firstToken)
    && rpsg_with_state(static fn(array &$s) => $s['effects'][$fixtureEffect]['state'] ?? null) === 'PREPARED',
    'stale worker cannot overwrite the successor effect receipt');
rpsg_update_job($jobId,['effect_id'=>$previousEffect],$secondToken);
rpsg_with_state(static function(array &$s) use($fixtureEffect): bool { unset($s['effects'][$fixtureEffect]); return true; },true);
rpsg_release_job_lease($jobId,$secondToken);

$job = rpsg_update_job($jobId, ['not_before'=>time()+20]);
expect_gateway(!rpsg_acquire_job_lease($jobId), 'a stale snapshot cannot bypass the persisted poll time');
$job = rpsg_update_job($jobId, ['status'=>'waiting','not_before'=>0,'site_calls'=>1]);
expect_gateway(rpsg_job_backend_step($job) === null, 'a dispatched mutation without continuation cannot select its original command');
$continuation = ['tool'=>'prstudio_command','arguments'=>['entity'=>'local','operation'=>'task_status','read_only'=>true,'args'=>['task_id'=>'original-task']]];
expect_gateway(rpsg_job_backend_step(array_replace($job, ['next_action'=>$continuation])) === $continuation, 'valid continuation keeps the exact original task reader');
$legacyId = '12345678-1234-4234-8234-123456789abc';
$legacy = ['tool'=>'prstudio_job_get','arguments'=>['job_id'=>$legacyId,'wait_seconds'=>10]];
expect_gateway(rpsg_job_backend_step(array_replace($job, ['next_action'=>$legacy]))
    === ['tool'=>'prstudio_job','arguments'=>['job_id'=>$legacyId]],
    'legacy WordPress receipt keeps the exact job handle through the supported public reader');
$legacy['arguments']['job_id'] = $jobId;
expect_gateway(rpsg_job_backend_step(array_replace($job, ['next_action'=>$legacy])) === null,
    'legacy WordPress reader cannot poll a gateway job or replay a write');
$redirectContinuation = ['tool'=>'prstudio_recover','arguments'=>['operation'=>'finalize_redirect','work_id'=>'work_fixture']];
expect_gateway(rpsg_job_backend_step(array_replace($job, ['next_action'=>$redirectContinuation])) === $redirectContinuation
    && rpsg_public_call_requires_write('prstudio_recover', $redirectContinuation['arguments'], []),
    'redirect continuation keeps the existing work handle and write authorization');
$self = ['tool'=>'prstudio_job','arguments'=>['job_id'=>$jobId]];
expect_gateway(rpsg_job_backend_step($seed + ['next_action'=>$self])['arguments'] === $seed['args'], 'legacy self-poll permits only the first dispatch');
expect_gateway(rpsg_job_backend_step($job + ['next_action'=>$self]) === null, 'previously dispatched self-poll cannot reselect the write');
$result = rpsg_run_worker($state, $jobId);
expect_gateway($result['terminal'] && $result['status'] === 'execution_result_unverified'
    && $result['site_calls'] === 1 && $result['readback_required_before_retry'], 'missing continuation settles without re-dispatch');
expect_gateway(!rpsg_acquire_job_lease($jobId), 'a stale queued snapshot cannot acquire a terminal job');

$cancelledLease = rpsg_acquire_job_lease($cancelledId);
expect_gateway(is_array($cancelledLease), 'running cancellation fixture holds the exclusive write lease');
rpsg_update_job($cancelledId, ['status'=>'running','site_calls'=>1]);
rpsg_cancel_job($cancelledId);
rpsg_consume_terminal_job($cancelledId);
expect_gateway(!rpsg_acquire_job_lease($competitorId), 'consuming cancellation cannot unlock an in-flight worker');
rpsg_release_job_lease($cancelledId,$cancelledLease['_worker_lease_token']);
$competitorLease = rpsg_acquire_job_lease($competitorId);
expect_gateway(is_array($competitorLease), 'another write can proceed after the worker releases the lease');
rpsg_release_job_lease($competitorId,$competitorLease['_worker_lease_token']);

$interruptedResult = rpsg_run_worker($state, $interruptedId);
expect_gateway($interruptedResult['status'] === 'execution_result_unverified'
    && $interruptedResult['site_calls'] === 2
    && $interruptedResult['error']['class'] === 'dispatch_effect_unknown', 'an interrupted write stops even with a persisted continuation');

$oldOwnerJobId='job_'.str_repeat('7',24);
rpsg_with_state(static function(array &$value) use($seed,$oldOwnerJobId) {
    $value['jobs'][$oldOwnerJobId]=array_replace($seed,[
        'job_id'=>$oldOwnerJobId,'principal_hash'=>hash('sha256','legacy-migrated'),'fingerprint'=>str_repeat('7',64),
    ]);
},true);
$quarantined=rpsg_run_worker($state,$oldOwnerJobId);
expect_gateway($quarantined['status']==='execution_result_unverified' && $quarantined['site_calls']===0
    && $quarantined['error']['class']==='legacy_owner_unverified' && !rpsg_acquire_job_lease($oldOwnerJobId),
    'old shared-owner queued task cannot dispatch and is retained for reconciliation');

foreach ([false, true] as $write) {
    expect_gateway(rpsg_worker_outcome(['ok'=>true,'status'=>'cancelled'], $write) === 'cancelled', 'upstream cancellation remains cancelled');
    expect_gateway(rpsg_worker_outcome(['ok'=>true,'status'=>'dead_letter'], $write) === 'dead_letter', 'upstream dead letter is not reported completed');
}
foreach (['failed', 'dead_letter', 'execution_result_unverified'] as $status) {
    $task = rpsg_task_result_from_job(['status'=>$status, 'error'=>['code'=>'operation_error']], true);
    expect_gateway($task['status'] === 'completed' && $task['result']['isError'] === ($status !== 'execution_result_unverified')
        && $task['result']['structuredContent']['status'] === $status, 'MCP task preserves the operational error for '.$status);
}
$rpcError = ['code'=>-32603, 'message'=>'Internal error'];
$task = rpsg_task_result_from_job(['status'=>'failed', 'error'=>$rpcError], true);
expect_gateway($task['status'] === 'failed' && $task['error'] === $rpcError, 'MCP task preserves a JSON-RPC failure');

if (time() % 60 === 59) usleep(1100000);
$bucket = intdiv(time(), 60);
rpsg_with_state(static function (array &$value) use ($bucket) {
    $value['backend_budget']['wordpress'] = ['bucket'=>$bucket, 'count'=>12];
}, true);
$waiting = rpsg_run_worker($state, $competitorId);
expect_gateway($waiting['status'] === 'waiting' && $waiting['job_id'] === $competitorId && $waiting['site_calls'] === 0
    && $waiting['not_before'] === ($bucket + 1) * 60 && $waiting['error']['retry_at'] === $waiting['not_before']
    && $waiting['error']['retryable'] === true && !rpsg_acquire_job_lease($competitorId),
    'backend saturation keeps the original unexecuted job until the next admission window');

// Keep this last so the retained gateway checks still run before reporting the migration blocker.
expect_gateway(!function_exists('rpsg_exact_local_status')
    && rpsg_job_effect(['operation'=>'local.status'])==='write'
    && rpsg_public_call_requires_write('prstudio_command',['operation'=>'local.status'],$commandDef),
    'retired workstation status has no special gateway admission');
