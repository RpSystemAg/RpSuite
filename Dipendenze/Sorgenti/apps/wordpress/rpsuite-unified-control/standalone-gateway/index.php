<?php
/**
 * RpSuite standalone MCP ingress / recovery microkernel.
 *
 * CRITICAL ARCHITECTURAL RULE: this file must never bootstrap WordPress.
 * It is intentionally executable as a plain PHP endpoint so ChatGPT can stay
 * connected while wp-load.php, a plugin, a theme, REST, or wp-admin is broken.
 */
declare(strict_types=1);

const RPSG_VERSION = '2.0.0';
const RPSG_MAX_BODY = 1048576;
const RPSG_ACCESS_TTL = 14400;
const RPSG_REFRESH_TTL = 31536000;
const RPSG_REFRESH_REUSE_GRACE = 45;
const RPSG_CODE_TTL = 300;
const RPSG_PAIR_RATE_WINDOW = 600;
const RPSG_PAIR_RATE_MAX = 20;
const RPSG_MAX_STATE_BYTES = 1048576;
const RPSG_MAX_OPERATIONAL_SCALAR_BYTES = 65536;
// SHA-256-derived identifier of the published manifest key. This only permits
// the browser transport. It never authenticates an OAuth client or a device.
const RPSG_PANEL_ID = 'ocpopmjnfhmpbijhghggejdohfakfkpg';
const RPSG_PANEL_ORIGIN = 'chrome-extension://' . RPSG_PANEL_ID;
const RPSG_PANEL_REDIRECT = 'https://' . RPSG_PANEL_ID . '.chromiumapp.org/rpconnector';

final class RpsgWorkerLeaseLost extends RuntimeException {}

require_once __DIR__ . '/mcp-http.php';
require_once __DIR__ . '/resident-gateway-auth.php';
require_once __DIR__ . '/resident-browser-http.php';

if (defined('RPSG_TEST_LIBRARY') && RPSG_TEST_LIBRARY) { return; }

require_once __DIR__ . DIRECTORY_SEPARATOR . 'gateway-job-receipts.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'gateway-capacity-recovery.php';
$__rpsuite_compactor = __DIR__ . DIRECTORY_SEPARATOR . 'gateway-compactor.php';
if (!rpsg_resident_mode() && is_file($__rpsuite_compactor)) {
    require_once $__rpsuite_compactor;
    if (function_exists('rpsg_gateway_compact_once')) { try { rpsg_gateway_compact_once(); } catch (Throwable $e) { /* fail-open */ } }
}
unset($__rpsuite_compactor);

function rpsg_state_dir(): string {
    if (rpsg_resident_mode()) return rpsg_resident_state_dir();
    $wp_content = dirname(__DIR__, 3);
    $current = $wp_content . DIRECTORY_SEPARATOR . 'prstudio-unified-private';
    $legacy = $wp_content . DIRECTORY_SEPARATOR . 'rpsuite-private';
    if (!is_file($current . DIRECTORY_SEPARATOR . 'gateway-state.php') && is_file($legacy . DIRECTORY_SEPARATOR . 'gateway-state.php')) { return $legacy; }
    return $current;
}
function rpsg_state_path(): string { return rpsg_state_dir() . DIRECTORY_SEPARATOR . 'gateway-state.php'; }
function rpsg_lock_path(): string { return rpsg_state_dir() . DIRECTORY_SEPARATOR . 'gateway-state.lock'; }

function rpsg_json(array $payload, int $status = 200, array $headers = []): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    foreach ($headers as $name => $value) { header($name . ': ' . $value); }
    // PHP can change the status when WWW-Authenticate is emitted; retain the declared result.
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/** Preserve nested JSON object/array types when forwarding authority schemas. */
function rpsg_decode_wire_response(string $raw): array {
    $value=json_decode($raw,false,512,JSON_THROW_ON_ERROR);
    if(!is_object($value))throw new RuntimeException('Expected JSON-RPC response object');
    return (array)$value;
}

function rpsg_fail(string $code, string $message, int $status = 400, array $extra = []): never {
    rpsg_json(array_merge(['error' => $code, 'error_description' => $message], $extra), $status);
}

function rpsg_b64url(string $raw): string { return rtrim(strtr(base64_encode($raw), '+/', '-_'), '='); }
function rpsg_id(int $bytes = 12): string { return bin2hex(random_bytes($bytes)); }

function rpsg_bound_operational_value($value, int $depth = 0) {
    if ($depth > 8) { return '[DEPTH_LIMIT]'; }
    if (is_string($value)) {
        if (strlen($value) <= RPSG_MAX_OPERATIONAL_SCALAR_BYTES) { return $value; }
        $marker = '[TRUNCATED]';
        $end = RPSG_MAX_OPERATIONAL_SCALAR_BYTES - strlen($marker);
        // These values come from JSON. Back up to the start of a UTF-8 code point
        // so the shortened value cannot prevent encoding the entire checkpoint.
        while ((ord($value[$end]) & 0xC0) === 0x80) { --$end; }
        return substr($value, 0, $end) . $marker;
    }
    if (!is_array($value)) { return $value; }
    $out=[]; $n=0;
    foreach ($value as $key=>$item) { if ($n++ >= 128) { $out['_truncated_items']=true; break; } $out[$key]=rpsg_bound_operational_value($item,$depth+1); }
    return $out;
}

function rpsg_compact_state(array $state): array {
    $now = time();
    foreach (['clients','codes','tokens','journal','continuity','session_verifiers','pair_attempts','jobs','effects','resource_locks','leases','telemetry','backend_budget'] as $key) {
        if (!is_array($state[$key] ?? null)) { $state[$key] = []; }
    }
    foreach ($state['codes'] as $k => $row) { if (!is_array($row) || (int)($row['expires_at'] ?? 0) <= $now) { unset($state['codes'][$k]); } }
    foreach ($state['tokens'] as $k => $row) {
        if (!is_array($row)) { unset($state['tokens'][$k]); continue; }
        $expiry=max((int)($row['expires_at']??0),(int)($row['refresh_expires_at']??0),(int)($row['access_exp']??0),(int)($row['refresh_exp']??0),(int)($row['successor_expires_at']??0));
        if ($expiry>0 && $expiry <= $now-300) { unset($state['tokens'][$k]); }
    }
    foreach ($state['continuity'] as $k => $row) { if (!is_array($row) || (int)($row['updated_at']??0) < $now-3600) { unset($state['continuity'][$k]); } }
    foreach ($state['session_verifiers'] as $k => $row) { if (!is_array($row) || (int)($row['updated_at']??0) < $now-3600) { unset($state['session_verifiers'][$k]); } }
    foreach (['resource_locks','leases'] as $bucket) {
        foreach ($state[$bucket] as $k => $row) {
            if (!is_array($row) || (int)($row['expires_at'] ?? $row['until'] ?? 0) < $now) { unset($state[$bucket][$k]); }
        }
    }
    foreach ($state['effects'] as $k => $row) {
        $rawStatus=is_array($row)?($row['state']??$row['status']??''):'';
        $status=is_scalar($rawStatus)?strtolower((string)$rawStatus):'';
        $updated=is_array($row)?(int)($row['updated_at']??$row['created_at']??0):0;
        if (!is_array($row) || (in_array($status,['completed','failed','cancelled','done'],true) && $updated < $now-300)) { unset($state['effects'][$k]); }
    }
    // Reconcile impossible self-referential continuations before quota admission.
    // The diagnostic-only RPSG_TEST_LIBRARY mode deliberately omits runtime
    // module requires. In production the module is required above, strictly.
    if (function_exists('rpsg_capacity_reconcile_self_loops')) {
        $state = rpsg_capacity_reconcile_self_loops($state,$now);
    }
    // Hard upper bound on abandoned gateway continuations; the bound is
    // measured from creation, never extended by polling/heartbeat writes.
    // A dispatched operation is NOT assumed to have failed or succeeded.
    foreach ($state['jobs'] as $jobId => $job) {
        if (!is_array($job) || !in_array((string)($job['status'] ?? ''),
            ['accepted','planning','queued','running','verifying','waiting'], true)) continue;
        $created = (int)($job['created_at'] ?? 0);
        // Read-only calls get a 30-minute ceiling. Mutative continuations
        // receive six hours to accommodate long-running WooCommerce work.
        // Neither deadline is extended by mere status polling.
        $ageLimit = (($job['effect'] ?? 'write') === 'read') ? 1800 : 21600;
        if ($created <= 0 || $created > $now - $ageLimit) continue;
        $hasLiveLease = false;
        foreach (['leases','resource_locks'] as $bucket) {
            foreach ((array)($state[$bucket] ?? []) as $lease) {
                if (is_array($lease) && (string)($lease['job_id'] ?? '') === (string)$jobId
                    && (int)($lease['expires_at'] ?? $lease['until'] ?? 0) > $now) {
                    $hasLiveLease = true; break 2;
                }
            }
        }
        if ($hasLiveLease) continue;
        $dispatched = !isset($job['site_calls']) || !is_int($job['site_calls'])
            || !isset($job['dispatch_count']) || !is_int($job['dispatch_count'])
            || $job['site_calls'] > 0 || $job['dispatch_count'] > 0
            || ($job['result'] ?? null) !== null;
        $job['status'] = $dispatched ? 'execution_result_unverified' : 'failed';
        $job['error'] = [
            'code'=>$dispatched ? 'gateway_continuation_expired_unverified' : 'gateway_queue_expired_unexecuted',
            'created_at'=>$created, 'expired_at'=>$now,
            'do_not_repeat_mutation'=>$dispatched,
            'readback_required_before_retry'=>$dispatched
        ];
        $job['updated_at'] = $now;
        $job['next_action'] = null;
        $job['not_before'] = 0;
        $job['poll_after_ms'] = 0;
        $state['jobs'][$jobId] = $job;
        $effectId = (string)($job['effect_id'] ?? '');
        if ($effectId !== '' && is_array($state['effects'][$effectId] ?? null)) {
            $state['effects'][$effectId]['state'] = $dispatched ? 'UNKNOWN' : 'FAILED';
            $state['effects'][$effectId]['updated_at'] = $now;
        }
    }
    $pendingJournal=[]; foreach ($state['journal'] as $row) { if (is_array($row) && empty($row['restored_at']) && !empty($row['quarantine'])) { $pendingJournal[]=$row; } }
    $state['journal']=$pendingJournal ? [end($pendingJournal)] : [];
    foreach (['continuity','effects'] as $bucket) { $state[$bucket]=rpsg_bound_operational_value((array)$state[$bucket]); }
    foreach ($state['jobs'] as $k => $job) {
        if (!is_array($job)) { unset($state['jobs'][$k]); continue; }
        $rawStatus=$job['status']??''; $status=is_scalar($rawStatus)?strtolower((string)$rawStatus):''; $updated=(int)($job['updated_at']??$job['created_at']??0);
        if (in_array($status,['completed','failed','cancelled','dead_letter','execution_result_unverified'],true)) {
            // Terminal identity is retained; capacity rejects new work rather than allowing replay.
            $heavy=!empty($job['delivered_at'])?['args','request','response','checkpoint','steps','observations']:['request','response','checkpoint','steps','observations']; foreach ($heavy as $field) { unset($job[$field]); }
            $state['jobs'][$k]=$job;
        }
    }
    $caps=['clients'=>20,'codes'=>16,'journal'=>1,'continuity'=>4,'session_verifiers'=>8,'pair_attempts'=>8,'effects'=>8,'resource_locks'=>16,'leases'=>16,'backend_budget'=>4];
    foreach ($caps as $bucket=>$limit) {
        $rows=(array)$state[$bucket]; if (count($rows)<=$limit) { continue; }
        if (array_is_list($rows)) { $state[$bucket]=array_slice($rows,-$limit); continue; }
        uasort($rows,static function($a,$b){$ta=is_array($a)?(int)($a['updated_at']??$a['created_at']??$a['issued_at']??0):0;$tb=is_array($b)?(int)($b['updated_at']??$b['created_at']??$b['issued_at']??0):0;return $tb<=>$ta;});
        $state[$bucket]=array_slice($rows,0,$limit,true);
    }
    $state['telemetry']=[];
    $state['storage_policy']='connectivity_plus_active_continuations_only';
    return $state;
}

/** @return mixed */
function rpsg_with_state(callable $mutator, bool $write = false) {
    $dir = rpsg_state_dir();
    if (!is_dir($dir) || !is_readable($dir)) { return null; }
    $lock = @fopen(rpsg_lock_path(), 'c+');
    if (!is_resource($lock)) { return null; }
    if (!@flock($lock, $write ? LOCK_EX : LOCK_SH)) { fclose($lock); return null; }
    $raw = @file_get_contents(rpsg_state_path());
    $prefix = "<?php http_response_code(404); exit; ?>\n";
    if (is_string($raw) && str_starts_with($raw, $prefix)) { $raw = substr($raw, strlen($prefix)); }
    $state = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($state) || !preg_match('/^[a-f0-9]{64}$/', (string)($state['secret'] ?? ''))) {
        @flock($lock, LOCK_UN); fclose($lock); return null;
    }
    foreach (['clients', 'codes', 'tokens', 'journal', 'continuity', 'session_verifiers', 'pair_attempts', 'jobs', 'effects', 'resource_locks', 'leases', 'telemetry', 'backend_budget'] as $key) { if (!is_array($state[$key] ?? null)) { $state[$key] = []; } }
    // Reconcile immutable terminal receipts BEFORE interpreting an old state
    // snapshot. A crash may occur after receipt fsync but before state rename.
    // Never redispatch an active-looking job when a sealed receipt exists.
    if (is_link($dir . '/gateway-job-receipts')) {
        @flock($lock, LOCK_UN); fclose($lock); return null;
    }
    foreach ((array)$state['jobs'] as $jobId => $staleJob) {
        if (!is_array($staleJob) || !is_string($jobId) ||
            preg_match('/^job_[a-f0-9]{24}$/D', $jobId) !== 1) continue;
        $receiptPath = rpsg_receipt_path($dir, 'job', $jobId);
        if (!is_string($receiptPath) || !is_file($receiptPath)) continue;
        $receipt = rpsg_receipt_by_id($state, $dir, $jobId);
        $sameIdentity = is_array($receipt)
            && hash_equals((string)($staleJob['fingerprint'] ?? ''), (string)($receipt['fingerprint'] ?? ''))
            && hash_equals((string)($staleJob['principal_hash'] ?? ''), (string)($receipt['principal_hash'] ?? ''))
            && hash_equals((string)($staleJob['plan_hash'] ?? ''), (string)($receipt['plan_hash'] ?? ''))
            && rpsg_job_terminal((string)($receipt['status'] ?? ''));
        if (!$sameIdentity) {
            @flock($lock, LOCK_UN); fclose($lock); return null;
        }
        $fingerprint = (string)$receipt['fingerprint'];
        $indexRecord = rpsg_receipt_by_fingerprint($state, $dir, $fingerprint);
        // If a crash interrupted the second index write, only a write-locked
        // transaction may finish the existing authenticated receipt pair.
        if (!is_array($indexRecord) && $write) {
            if (!rpsg_receipt_archive($state, $receipt, $dir)) {
                @flock($lock, LOCK_UN); fclose($lock); return null;
            }
            $indexRecord = rpsg_receipt_by_fingerprint($state, $dir, $fingerprint);
        }
        if (!is_array($indexRecord) || $indexRecord !== $receipt) {
            @flock($lock, LOCK_UN); fclose($lock); return null;
        }
        $state['jobs'][$jobId] = $receipt;
    }
    $state = rpsg_compact_state($state);
    $result = $mutator($state);
    if ($write) {
        $state['updated_at'] = time();
        $state = rpsg_compact_state($state);
        if (!rpsg_receipt_compact_jobs($state, $dir)) { @flock($lock, LOCK_UN); fclose($lock); return null; }
        $encoded = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if (!is_string($encoded)) { @flock($lock, LOCK_UN); fclose($lock); return null; }
        if (strlen($encoded) > RPSG_MAX_STATE_BYTES) { @flock($lock, LOCK_UN); fclose($lock); return null; }
        $tmp = rpsg_state_path() . '.tmp.' . rpsg_id(4);
        $ok = false !== @file_put_contents($tmp, "<?php http_response_code(404); exit; ?>\n" . $encoded . "\n", LOCK_EX);
        if ($ok) { @chmod($tmp, 0600); $ok = @rename($tmp, rpsg_state_path()); }
        if (!$ok) { @unlink($tmp); @flock($lock, LOCK_UN); fclose($lock); return null; }
        @chmod(rpsg_state_path(), 0600);
    }
    @flock($lock, LOCK_UN); fclose($lock);
    return $result;
}

function rpsg_state(): array {
    $state = rpsg_with_state(static fn(array &$s) => $s, false);
    return is_array($state) ? $state : [];
}

function rpsg_key(array $state): string {
    $secret = (string)($state['secret'] ?? '');
    $raw = preg_match('/^[0-9a-fA-F]{64}$/D', $secret) === 1 ? hex2bin($secret) : false;
    return is_string($raw) ? $raw : $secret;
}
function rpsg_hash(array $state, string $value): string { return hash_hmac('sha256', $value, rpsg_key($state)); }

function rpsg_b64url_decode(string $value): string|false {
    $padding = (4 - strlen($value) % 4) % 4;
    return base64_decode(strtr($value . str_repeat('=', $padding), '-_', '+/'), true);
}

function rpsg_resource_aliases(array $state): array {
    $values = [(string)($state['mcp_url'] ?? ''), (string)($state['standalone_file_url'] ?? '')];
    foreach ((array)($state['resource_aliases'] ?? []) as $value) { $values[] = (string)$value; }
    $out = [];
    foreach ($values as $value) {
        $value = rtrim(trim($value), '/');
        if ($value !== '') { $out[$value] = true; }
    }
    return array_keys($out);
}

function rpsg_resource_equivalent(array $state, string $left, string $right): bool {
    $left = rtrim(trim($left), '/'); $right = rtrim(trim($right), '/');
    if ($left === '' || $right === '') { return false; }
    if (hash_equals($left, $right)) { return true; }
    $aliases = rpsg_resource_aliases($state);
    return in_array($left, $aliases, true) && in_array($right, $aliases, true);
}

function rpsg_protected_metadata_url(array $state): string {
    $url = trim((string)($state['protected_resource_metadata_url'] ?? ''));
    return $url !== '' ? $url : rpsg_url($state, ['meta' => 'protected']);
}

function rpsg_seal_response(array $state, array $payload): string {
    if (!function_exists('openssl_encrypt')) { return ''; }
    $plain = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($plain)) { return ''; }
    $key = hash_hmac('sha256', 'rpsuite-refresh-successor-v1', rpsg_key($state), true);
    $iv = random_bytes(12); $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return is_string($cipher) ? rpsg_b64url($iv . $tag . $cipher) : '';
}

function rpsg_open_response(array $state, string $sealed): ?array {
    if ($sealed === '' || !function_exists('openssl_decrypt')) { return null; }
    $raw = rpsg_b64url_decode($sealed);
    if (!is_string($raw) || strlen($raw) < 29) { return null; }
    $key = hash_hmac('sha256', 'rpsuite-refresh-successor-v1', rpsg_key($state), true);
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    $decoded = is_string($plain) ? json_decode($plain, true) : null;
    return is_array($decoded) ? $decoded : null;
}

function rpsg_self_url(array $state): string { return (string)($state['mcp_url'] ?? ''); }
function rpsg_url(array $state, array $query): string {
    $base = rpsg_self_url($state);
    return $base . (str_contains($base, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
}

function rpsg_origin_allowed(): bool {
    // Never normalize malformed wire headers into trusted origins. In particular,
    // trailing spaces/tabs must not silently become a trusted browser origin.
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin === '') { return true; }
    if ($origin === RPSG_PANEL_ORIGIN) { return true; }
    if ($origin !== trim($origin)) { return false; }
    // An Origin is an https scheme/host/optional-default-port, not an arbitrary URL.
    // Checking just parse_url(..., HOST) accepted forged headers containing userinfo,
    // paths and fragments. Those must fail closed before CORS authorization.
    if (strlen($origin) > 2048 || preg_match('/[\x00-\x20\x7f]/', $origin)) { return false; }
    $parts = parse_url($origin);
    if (!is_array($parts) || isset($parts['user']) || isset($parts['pass']) ||
        isset($parts['path']) || isset($parts['query']) || isset($parts['fragment'])) { return false; }
    if (strtolower((string)($parts['scheme'] ?? '')) !== 'https') { return false; }
    if (isset($parts['port']) && ((int)$parts['port'] !== 443 || !str_ends_with($origin, ':443'))) { return false; }
    $host = strtolower((string)($parts['host'] ?? ''));
    // The HTTP Origin host must be a syntactically valid DNS name. PHP's
    // parse_url accepts empty labels, overlong labels and edge hyphens.
    if (strlen($host) > 253 || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host)) { return false; }
    return $host === 'chatgpt.com' || str_ends_with($host, '.chatgpt.com') ||
        $host === 'openai.com' || str_ends_with($host, '.openai.com');
}

function rpsg_cors(): void {
    $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin !== '' && rpsg_origin_allowed()) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, MCP-Protocol-Version, MCP-Method, MCP-Name, MCP-Session-Id, Last-Event-ID');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS, DELETE');
        header('Access-Control-Expose-Headers: MCP-Protocol-Version, WWW-Authenticate');
    }
}

function rpsg_scope(string $scope): string {
    $allowed = ['prstudio.read', 'prstudio.write', 'offline_access'];
    $parts = preg_split('/\s+/', trim($scope)) ?: [];
    $out = array_values(array_intersect($allowed, $parts));
    if (!in_array('prstudio.read', $out, true)) { $out[] = 'prstudio.read'; }
    return implode(' ', array_values(array_unique($out)));
}

function rpsg_redirect_valid(string $uri): bool {
    if ($uri === RPSG_PANEL_REDIRECT) { return true; }
    if ($uri === '' || strlen($uri) > 2048) { return false; }
    $parts = parse_url($uri);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) { return false; }
    $scheme = strtolower((string)$parts['scheme']); $host = strtolower((string)$parts['host']);
    if ($scheme === 'http') { return in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true); }
    if ($scheme !== 'https') { return false; }
    return $host === 'chatgpt.com' || str_ends_with($host, '.chatgpt.com') || $host === 'openai.com' || str_ends_with($host, '.openai.com');
}

function rpsg_body_params(): array {
    $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($contentType, 'application/json')) {
        $raw = file_get_contents('php://input');
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($data) ? $data : [];
    }
    return is_array($_POST) ? $_POST : [];
}

function rpsg_metadata(array $state, string $kind): never {
    $mcp = rpsg_self_url($state);
    if ($kind === 'protected') {
        rpsg_json([
            'resource' => $mcp,
            'authorization_servers' => [(string)($state['issuer'] ?? '')],
            'scopes_supported' => ['prstudio.read', 'prstudio.write', 'offline_access'],
            'bearer_methods_supported' => ['header'],
            'resource_documentation' => (string)($state['documentation_url'] ?? ''),
        ]);
    }
    rpsg_json([
        'issuer' => (string)($state['issuer'] ?? ''),
        'authorization_endpoint' => (string)($state['authorization_endpoint'] ?? ''),
        'token_endpoint' => rpsg_url($state, ['oauth' => 'token']),
        'registration_endpoint' => rpsg_url($state, ['oauth' => 'register']),
        'client_id_metadata_document_supported' => true,
        'authorization_response_iss_parameter_supported' => true,
        'response_types_supported' => ['code'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'],
        'code_challenge_methods_supported' => ['S256'],
        'token_endpoint_auth_methods_supported' => ['none'],
        'scopes_supported' => ['prstudio.read', 'prstudio.write', 'offline_access'],
        'service_documentation' => (string)($state['documentation_url'] ?? ''),
    ]);
}

function rpsg_register(array $state): never {
    $p = rpsg_body_params();
    $redirects = is_array($p['redirect_uris'] ?? null) ? array_slice($p['redirect_uris'], 0, 10) : [];
    $clean = [];
    foreach ($redirects as $raw) {
        $uri = is_string($raw) ? trim($raw) : '';
        if (!rpsg_redirect_valid($uri) || ($uri === RPSG_PANEL_REDIRECT && $raw !== $uri)) {
            rpsg_fail('invalid_client_metadata', 'redirect_uri non consentita.', 400);
        }
        $clean[] = $uri;
    }
    if (in_array(RPSG_PANEL_REDIRECT, $clean, true) || ($_SERVER['HTTP_ORIGIN'] ?? '') === RPSG_PANEL_ORIGIN) {
        if (($p['redirect_uris'] ?? null) !== [RPSG_PANEL_REDIRECT]) {
            rpsg_fail('invalid_client_metadata', 'Use only the exact RpSuite panel callback.', 400);
        }
    }
    if (!$clean) { rpsg_fail('invalid_client_metadata', 'redirect_uris Ã¨ obbligatorio.', 400); }
    $clientId = 'prstudio_client_' . rpsg_id(16);
    $record = [
        'client_id' => $clientId,
        'client_name' => substr(trim((string)($p['client_name'] ?? 'ChatGPT')), 0, 120),
        'redirect_uris' => array_values(array_unique($clean)),
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'none',
        'scope' => rpsg_scope((string)($p['scope'] ?? 'prstudio.read prstudio.write offline_access')),
        'created_at' => time(),
    ];
    $ok = rpsg_with_state(static function(array &$s) use ($clientId, $record) {
        if (count($s['clients']) >= 20) { uasort($s['clients'], static fn($a, $b) => ((int)($a['created_at'] ?? 0)) <=> ((int)($b['created_at'] ?? 0))); $s['clients'] = array_slice($s['clients'], -18, null, true); }
        $s['clients'][$clientId] = $record; return true;
    }, true);
    if ($ok !== true) { rpsg_fail('temporarily_unavailable', 'Registro OAuth non disponibile.', 503); }
    rpsg_json($record, 201);
}

function rpsg_token_material(array $state, string $clientId, string $scope, string $resource, ?string $forcedId = null, bool $renewable = false): array {
    $id = $forcedId ?: rpsg_id(10);
    $access = 'prstudio_at_' . $id . '_' . rpsg_b64url(random_bytes(32));
    $scope = rpsg_scope($scope);
    $offline = $renewable || in_array('offline_access', preg_split('/\s+/', $scope) ?: [], true);
    $refresh = $offline ? 'prstudio_rt_' . $id . '_' . rpsg_b64url(random_bytes(40)) : '';
    $now = time();
    $record = [
        'id' => $id, 'state' => 'active',
        'access_hash' => rpsg_hash($state, $access), 'access_exp' => $now + RPSG_ACCESS_TTL,
        'refresh_hash' => $refresh !== '' ? rpsg_hash($state, $refresh) : '',
        'refresh_exp' => $refresh !== '' ? $now + RPSG_REFRESH_TTL : 0,
        'client_id' => $clientId, 'scope' => $scope, 'resource' => $resource,
        'generation' => (int)($state['generation'] ?? 1), 'created_at' => $now, 'last_used' => $now,
    ];
    $response = ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => RPSG_ACCESS_TTL, 'scope' => $scope, 'resource' => $resource];
    if ($refresh !== '') { $response['refresh_token'] = $refresh; }
    return ['id' => $id, 'record' => $record, 'response' => $response];
}

function rpsg_issue_tokens(string $clientId, string $scope, string $resource, bool $renewable, int $generation): array {
    $result = rpsg_with_state(static function(array &$s) use ($clientId, $scope, $resource, $renewable, $generation) {
        if ((int)($s['generation'] ?? 1) !== $generation) { return ['error'=>'invalid_grant']; }
        $now = time();
        foreach ($s['tokens'] as $key => $r) {
            if (!is_array($r) || max((int)($r['refresh_exp'] ?? 0),(int)($r['access_exp'] ?? 0),(int)($r['successor_expires_at'] ?? 0)) <= $now) { unset($s['tokens'][$key]); }
        }
        // Never evict an active grant merely to admit a new connection. Reserve room for rotation.
        if (count($s['tokens']) >= 128) { return ['error'=>'temporarily_unavailable']; }
        $material = rpsg_token_material($s, $clientId, $scope, $resource, null, $renewable);
        $s['tokens'][$material['id']] = $material['record'];
        return $material['response'];
    }, true);
    if (($result['error'] ?? '') === 'invalid_grant') { rpsg_fail('invalid_grant', 'Autorizzazione revocata.', 400); }
    if (!is_array($result) || isset($result['error'])) { rpsg_json(['error'=>'temporarily_unavailable','error_description'=>'Registro token non disponibile.'], 503, ['Retry-After'=>'5']); }
    return $result;
}

function rpsg_import_oauth_response(array $response, string $clientId): bool {
    $scope = $response['scope'] ?? null;
    if (!is_string($scope) || trim($scope) === '') { return false; }
    $scope = rpsg_scope($scope);
    $access = trim((string)($response['access_token'] ?? ''));
    if (!preg_match('/^prstudio_at_([^_]+)_(.+)$/', $access, $m)) { return false; }
    $id = preg_replace('/[^a-zA-Z0-9-]/', '', $m[1]);
    $refresh = trim((string)($response['refresh_token'] ?? ''));
    if ($refresh === '' && in_array('offline_access', explode(' ', $scope), true)) { return false; }
    if ($refresh !== '' && (!preg_match('/^prstudio_rt_([^_]+)_(.+)$/', $refresh, $rm) || preg_replace('/[^a-zA-Z0-9-]/', '', $rm[1]) !== $id)) { return false; }
    $result = rpsg_with_state(static function(array &$s) use ($response, $clientId, $access, $refresh, $id, $scope) {
        $now = time();
        $resource = trim((string)($response['resource'] ?? ($s['mcp_url'] ?? '')));
        if (!rpsg_resource_equivalent($s, $resource, (string)($s['mcp_url'] ?? ''))) { $resource = (string)($s['mcp_url'] ?? $resource); }
        $expires = max(60, min(RPSG_ACCESS_TTL, (int)($response['expires_in'] ?? RPSG_ACCESS_TTL)));
        $s['tokens'][$id] = [
            'id'=>$id, 'state'=>'active', 'access_hash'=>rpsg_hash($s,$access), 'access_exp'=>$now+$expires,
            'refresh_hash'=>$refresh!=='' ? rpsg_hash($s,$refresh) : '', 'refresh_exp'=>$refresh!=='' ? $now+RPSG_REFRESH_TTL : 0,
            'client_id'=>$clientId, 'scope'=>$scope, 'resource'=>(string)($s['mcp_url'] ?? $resource),
            'generation'=>(int)($s['generation']??1), 'created_at'=>$now, 'last_used'=>$now, 'legacy_migrated'=>true,
        ];
        return true;
    }, true);
    return $result === true;
}

function rpsg_rotate_refresh_local(string $refresh, string $clientId, string $requestedResource): array {
    if (!preg_match('/^prstudio_rt_([^_]+)_(.+)$/', $refresh, $m)) { return ['ok'=>false,'error'=>'invalid_grant','message'=>'Refresh token non valido.']; }
    $id = preg_replace('/[^a-zA-Z0-9-]/', '', $m[1]);
    $result = rpsg_with_state(static function(array &$s) use ($id, $refresh, $clientId, $requestedResource) {
        $now = time();
        $record = $s['tokens'][$id] ?? null;
        if (!is_array($record) || !hash_equals((string)($record['refresh_hash'] ?? ''), rpsg_hash($s, $refresh))) {
            return ['ok'=>false,'error'=>'not_found'];
        }
        if ((string)($record['client_id'] ?? '') !== $clientId || (int)($record['generation'] ?? 0) !== (int)($s['generation'] ?? 1)) {
            return ['ok'=>false,'error'=>'invalid_grant','message'=>'Refresh token revocato.'];
        }
        $recordResource = (string)($record['resource'] ?? ($s['mcp_url'] ?? ''));
        $requested = trim($requestedResource) !== '' ? trim($requestedResource) : $recordResource;
        if (!rpsg_resource_equivalent($s, $requested, $recordResource)) {
            return ['ok'=>false,'error'=>'invalid_target','message'=>'Resource OAuth non corrispondente.'];
        }
        if ((string)($record['state'] ?? 'active') === 'rotated') {
            if ((int)($record['successor_expires_at'] ?? 0) < $now) { return ['ok'=>false,'error'=>'invalid_grant','message'=>'Refresh token giÃ  utilizzato.']; }
            $response = rpsg_open_response($s, (string)($record['successor_response'] ?? ''));
            return is_array($response) ? ['ok'=>true,'response'=>$response,'replayed'=>true] : ['ok'=>false,'error'=>'temporarily_unavailable','message'=>'Replay refresh non disponibile.'];
        }
        if ((int)($record['refresh_exp'] ?? 0) <= $now) { return ['ok'=>false,'error'=>'invalid_grant','message'=>'Refresh token scaduto.']; }
        $canonical = (string)($s['mcp_url'] ?? $recordResource);
        if (count($s['tokens']) >= 256) { return ['ok'=>false,'error'=>'temporarily_unavailable','message'=>'Registro token occupato.']; }
        // A validated refresh token is proof of the already granted renewal permission.
        $material = rpsg_token_material($s, $clientId, (string)($record['scope'] ?? 'prstudio.read'), $canonical, null, true);
        $sealed = rpsg_seal_response($s, $material['response']);
        if ($sealed === '') { return ['ok'=>false,'error'=>'temporarily_unavailable','message'=>'Rotazione refresh sicura non disponibile.']; }
        $tombstone = $record;
        $tombstone['state'] = 'rotated';
        $tombstone['refresh_exp'] = $now + RPSG_REFRESH_REUSE_GRACE;
        $tombstone['successor_id'] = $material['id'];
        $tombstone['successor_response'] = $sealed;
        $tombstone['successor_expires_at'] = $now + RPSG_REFRESH_REUSE_GRACE;
        // Keep the old access verifier until its natural expiry so in-flight MCP
        // calls cannot be invalidated by a concurrent token refresh.
        $s['tokens'][$id] = $tombstone;
        $s['tokens'][$material['id']] = $material['record'];
        foreach ($s['tokens'] as $key => $candidate) {
            if ($key === $id || $key === $material['id']) { continue; }
            if (!is_array($candidate) || max((int)($candidate['refresh_exp'] ?? 0),(int)($candidate['access_exp'] ?? 0)) <= $now) { unset($s['tokens'][$key]); }
        }
        return ['ok'=>true,'response'=>$material['response'],'replayed'=>false];
    }, true);
    return is_array($result) ? $result : ['ok'=>false,'error'=>'temporarily_unavailable','message'=>'Registro token non disponibile.'];
}

function rpsg_refresh_via_wordpress(array $state, array $params): array {
    $url = trim((string)($state['wordpress_token_url'] ?? ''));
    if ($url === '') {
        return ['ok'=>false,'error'=>'invalid_grant','message'=>'Refresh token non riconosciuto dal gateway.'];
    }
    $resource = rpsg_self_url($state);
    $requested = trim((string)($params['resource'] ?? ''));
    if ($requested !== '' && !rpsg_resource_equivalent($state, $requested, $resource)) {
        return ['ok'=>false,'error'=>'invalid_target','message'=>'Resource OAuth non corrispondente.'];
    }
    $forward = [
        'grant_type'=>'refresh_token',
        'client_id'=>(string)($params['client_id'] ?? ''),
        'refresh_token'=>(string)($params['refresh_token'] ?? ''),
        'resource'=>$resource,
    ];
    $resp = rpsg_http_post($url, http_build_query($forward, '', '&', PHP_QUERY_RFC3986), ['Content-Type: application/x-www-form-urlencoded','Accept: application/json'], 8);
    $decoded = json_decode((string)($resp['body'] ?? ''), true);
    $status = (int)($resp['status'] ?? 0);
    $upstream_error = is_array($decoded) ? (string)($decoded['error'] ?? $decoded['code'] ?? '') : '';
    if ($status === 400 && in_array($upstream_error, ['invalid_grant','invalid_target'], true)) {
        return ['ok'=>false,'error'=>$upstream_error,'message'=>'Rinnovo respinto dal server OAuth WordPress.'];
    }
    if (!$resp['ok'] || $status < 200 || $status >= 300 || !is_array($decoded) || empty($decoded['access_token'])
        || !rpsg_import_oauth_response($decoded, (string)($params['client_id'] ?? ''))) {
        // A transport, rate, provider or persistence failure says nothing
        // about whether the original authorization is still valid.
        return ['ok'=>false,'error'=>'temporarily_unavailable','message'=>'Rinnovo OAuth WordPress temporaneamente indisponibile.'];
    }
    $decoded['resource'] = (string)($state['mcp_url'] ?? ($decoded['resource'] ?? ''));
    return ['ok'=>true,'response'=>$decoded];
}

function rpsg_token_endpoint(array $state): never {
    $p = rpsg_body_params();
    $grant = trim((string)($p['grant_type'] ?? '')); $clientId = trim((string)($p['client_id'] ?? ''));
    $mcp = rpsg_self_url($state);
    if ($grant === 'authorization_code') {
        $code = (string)($p['code'] ?? '');
        if (!preg_match('/^prstudio_ac_([^_]+)_(.+)$/', $code, $m)) { rpsg_fail('invalid_grant', 'Codice non valido.', 400); }
        $codeId = preg_replace('/[^a-zA-Z0-9-]/', '', $m[1]);
        $record = rpsg_with_state(static function(array &$s) use ($codeId) { $r = $s['codes'][$codeId] ?? null; unset($s['codes'][$codeId]); return is_array($r) ? $r : null; }, true);
        if (!is_array($record) || (int)($record['expires_at'] ?? 0) < time() || !hash_equals((string)($record['hash'] ?? ''), rpsg_hash($state, $code))) { rpsg_fail('invalid_grant', 'Codice scaduto o giÃ  utilizzato.', 400); }
        $redirect = (string)($p['redirect_uri'] ?? ''); $resource = trim((string)($p['resource'] ?? $mcp));
        if (($record['redirect_uri'] ?? '') !== RPSG_PANEL_REDIRECT) { $redirect = trim($redirect); }
        if ($clientId !== (string)($record['client_id'] ?? '') || $redirect !== (string)($record['redirect_uri'] ?? '')) { rpsg_fail('invalid_grant', 'Client o redirect URI non corrispondente.', 400); }
        if (!rpsg_resource_equivalent($state, $resource, (string)($record['resource'] ?? '')) || !rpsg_resource_equivalent($state, $resource, $mcp)) { rpsg_fail('invalid_target', 'Resource OAuth non corrispondente.', 400); }
        $verifier = (string)($p['code_verifier'] ?? '');
        if (!preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier)) { rpsg_fail('invalid_grant', 'Formato code_verifier PKCE non valido.', 400); }
        if (!hash_equals((string)($record['code_challenge'] ?? ''), rpsg_b64url(hash('sha256', $verifier, true)))) { rpsg_fail('invalid_grant', 'Verifica PKCE fallita.', 400); }
        if ((int)($record['generation'] ?? 0) !== (int)($state['generation'] ?? 1)) { rpsg_fail('invalid_grant', 'Autorizzazione revocata.', 400); }
        rpsg_json(rpsg_issue_tokens($clientId, (string)($record['scope'] ?? 'prstudio.read'), $mcp, true === ($record['renewable'] ?? false), (int)$record['generation']));
    }
    if ($grant === 'refresh_token') {
        $refresh = (string)($p['refresh_token'] ?? '');
        $renewed = rpsg_rotate_refresh_local($refresh, $clientId, (string)($p['resource'] ?? ''));
        if (($renewed['error'] ?? '') === 'not_found' && !rpsg_resident_mode()) { $renewed = rpsg_refresh_via_wordpress($state, $p); }
        if (!empty($renewed['ok']) && is_array($renewed['response'] ?? null)) { rpsg_json($renewed['response']); }
        $error = (string)($renewed['error'] ?? 'invalid_grant');
        $message = (string)($renewed['message'] ?? 'Refresh token non valido.');
        if ($error === 'temporarily_unavailable') {
            rpsg_json(['error'=>$error,'error_description'=>$message], 503, ['Retry-After'=>'5']);
        }
        rpsg_fail($error, $message, 400);
    }
    rpsg_fail('unsupported_grant_type', 'grant_type non supportato.', 400);
}

function rpsg_bearer(): string {
    $h = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($h === '' && function_exists('getallheaders')) { foreach ((array)getallheaders() as $k => $v) { if (strcasecmp((string)$k, 'Authorization') === 0) { $h = (string)$v; break; } } }
    return preg_match('/^Bearer\s+(.+)$/i', trim($h), $m) ? trim($m[1]) : '';
}

function rpsg_continuity_key(string $clientId): string {
    return $clientId === '' ? '' : hash_hmac('sha256', $clientId, 'rpsuite-standalone-continuity-v1');
}

function rpsg_resume_request(array $args): bool {
    foreach (['domain','entity','operation','facet','goal','intent','capability_id','workflow_id','engine_id','skill_id'] as $key) {
        if (isset($args[$key]) && trim((string)$args[$key]) !== '') { return false; }
    }
    if (!empty($args['targets']) || !empty($args['commands']) || !empty($args['args'])) { return false; }
    $objective = trim((string)($args['objective'] ?? ''));
    if ($objective === '' || strlen($objective) > 120) { return false; }
    return preg_match('/^(?:ok[,.! ]*)?(?:procedi|continua|continuare|riprendi|riprendere|prosegui|proseguire|vai avanti|avanti|continue|resume|proceed|go on)(?:[.! ]*)$/iu', $objective) === 1;
}

function rpsg_continuity_read(string $clientId): array {
    $key = rpsg_continuity_key($clientId); if ($key === '') { return []; }
    $record = rpsg_with_state(static function(array &$s) use ($key) { $r = $s['continuity'][$key] ?? null; return is_array($r) ? $r : []; }, false);
    if (!is_array($record) || (int)($record['updated_at'] ?? 0) < time() - 21600) { return []; }
    return $record;
}

function rpsg_continuity_store(string $clientId, array $args, array $result): void {
    $key = rpsg_continuity_key($clientId); if ($key === '') { return; }
    $active = rpsg_result_is_nonterminal($result);
    $error = $result['error'] ?? '';
    $errorCode = is_array($error)
        ? (string)($error['code'] ?? $error['error'] ?? '')
        : (is_scalar($error) ? (string)$error : '');
    if (!$active && empty($result['ok']) && in_array($errorCode, ['wordpress_required_for_capability','no_safe_recovery_target'], true)) { $active = true; }
    $cleanArgs = [];
    foreach (['objective','domain','entity','operation','facet','goal','targets','args','commands','intent','request_id','idempotency_key','mode','read_only','work_id','dry_run'] as $name) { if (array_key_exists($name, $args)) { $cleanArgs[$name] = $args[$name]; } }
    $summary = [];
    foreach (['ok','status','terminal','context_only','continuation_required','job_id','task_id','waiting_for_browser','poll_after_ms','deadline_gmt','degraded','objective','next_action','resident_preflight','woocommerce_sale_context','active_theme','render_source','evidence','error','message','mode','wordpress_available','write_outcome','do_not_repeat_mutation','readback_required_before_retry','mutation_blocked','guard','work_id','checkpoint'] as $name) { if (array_key_exists($name, $result)) { $summary[$name] = $result[$name]; } }
    rpsg_with_state(static function(array &$s) use ($key, $active, $cleanArgs, $summary) {
        $now = time();
        foreach ($s['continuity'] as $k => $r) { if (!is_array($r) || (int)($r['updated_at'] ?? 0) < $now - 3600) { unset($s['continuity'][$k]); } }
        $s['continuity'][$key] = ['schema'=>1,'active'=>$active,'objective'=>(string)($cleanArgs['objective'] ?? ''),'args'=>$cleanArgs,'last_result'=>$summary,'updated_at'=>$now];
        if (count($s['continuity']) > 4) { uasort($s['continuity'], static fn($a,$b) => ((int)($b['updated_at'] ?? 0)) <=> ((int)($a['updated_at'] ?? 0))); $s['continuity'] = array_slice($s['continuity'], 0, 4, true); }
        return true;
    }, true);
}

function rpsg_result_is_nonterminal(array $result): bool {
    $status = strtolower(trim((string)($result['status'] ?? '')));
    if (!empty($result['continuation_required']) || !empty($result['context_only']) || !empty($result['waiting_for_browser'])) { return true; }
    if (array_key_exists('terminal', $result) && $result['terminal'] === false) { return true; }
    return in_array($status, ['queued','running','working','waiting','waiting_for_browser','ready','resumed_context','accepted','pending'], true);
}

function rpsg_rpc_structured_result(array $rpc): array {
    $result = is_array($rpc['result'] ?? null) ? $rpc['result'] : [];
    $structured = is_array($result['structuredContent'] ?? null) ? $result['structuredContent'] : [];
    if (!$structured) {
        foreach ((array)($result['content'] ?? []) as $item) {
            if (!is_array($item) || ($item['type'] ?? '') !== 'text') continue;
            $decoded = json_decode((string)($item['text'] ?? ''), true);
            if (is_array($decoded)) { $structured = $decoded; break; }
        }
    }
    if (($result['isError'] ?? false) !== true) return $structured ?: $result;

    $structured['ok'] = false;
    if (rpsg_result_is_nonterminal($structured) && !rpsg_job_terminal((string)($structured['status'] ?? ''))) {
        $structured['status'] = 'failed';
    }
    $structured['terminal'] = true;
    unset($structured['continuation_required'],$structured['context_only'],$structured['waiting_for_browser']);
    $structured['error'] ??= ['code'=>'upstream_mcp_tool_error'];
    return $structured;
}

function rpsg_token_access(string $token, bool $write = false): array {
    if (!preg_match('/^prstudio_at_([a-zA-Z0-9-]+)_.+$/D', $token, $match)) return ['status'=>'invalid_token'];
    $id = $match[1];
    // Authentication is a read. Updating last_used used to make a full disk
    // or a failed queue commit appear to revoke a valid OAuth session.
    $decision = rpsg_with_state(static function(array &$state) use ($id, $token, $write): array {
        if (!array_key_exists($id, $state['tokens'])) return ['status'=>'unknown_token'];
        $record = $state['tokens'][$id];
        if (!is_array($record) || !hash_equals((string)($record['access_hash'] ?? ''), rpsg_hash($state, $token))
            || (int)($record['generation'] ?? 0) !== (int)($state['generation'] ?? 1)
            || '' === trim((string)($record['client_id'] ?? ''))) return ['status'=>'invalid_token'];
        // Historical learned tokens collapsed every WordPress client to one
        // principal. A valid cached verifier is not proof of that identity.
        // Imported refresh grants with an already proven client_id are unchanged.
        if (($record['client_id'] ?? '') === 'legacy-migrated') return ['status'=>'legacy_probe_required'];
        if ((int)($record['access_exp'] ?? 0) <= time()) return ['status'=>'expired_token'];
        $scopes = preg_split('/\s+/', (string)($record['scope'] ?? '')) ?: [];
        if ($write && !in_array('prstudio.write', $scopes, true)) return ['status'=>'insufficient_scope'];
        return ['status'=>'authorized','client_id'=>(string)$record['client_id']];
    }, false);
    return is_array($decision) ? $decision : ['status'=>'auth_store_unavailable'];
}

function rpsg_pairing_valid(array $state, string $pairing): bool {
    $pairing = strtoupper(trim($pairing));
    if ($pairing === '' || strlen($pairing) > 512) { return false; }
    $actual = rpsg_hash($state, 'pairing:' . $pairing); $now = time();
    $current = (string)($state['pairing_current_verifier'] ?? '');
    if ($current !== '' && (int)($state['pairing_expires_at'] ?? 0) >= $now && hash_equals($current, $actual)) { return true; }
    $previous = (string)($state['pairing_previous_verifier'] ?? '');
    return $previous !== '' && (int)($state['previous_valid_until'] ?? 0) >= $now && hash_equals($previous, $actual);
}

function rpsg_pair_rate_allowed(array $state): bool {
    $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    $bucket = substr(rpsg_hash($state, 'pair-rate:' . $remote), 0, 32); $now = time();
    $result = rpsg_with_state(static function(array &$s) use ($bucket, $now) {
        foreach ((array)$s['pair_attempts'] as $key => $record) {
            if (!is_array($record) || (int)($record['window_start'] ?? 0) < $now - RPSG_PAIR_RATE_WINDOW) { unset($s['pair_attempts'][$key]); }
        }
        $r = is_array($s['pair_attempts'][$bucket] ?? null) ? $s['pair_attempts'][$bucket] : ['window_start' => $now, 'count' => 0];
        if ((int)$r['window_start'] < $now - RPSG_PAIR_RATE_WINDOW) { $r = ['window_start' => $now, 'count' => 0]; }
        if ((int)$r['count'] >= RPSG_PAIR_RATE_MAX) { return false; }
        $r['count'] = (int)$r['count'] + 1; $s['pair_attempts'][$bucket] = $r; return true;
    }, true);
    return $result === true;
}

/**
 * Same canonical URL used by ChatGPT can pair the Browser extension. The
 * gateway verifies the HMAC-only identity first, then delegates device issue
 * to the existing WordPress pairing executor so the response contract remains
 * byte-compatible with the extension. No WordPress bootstrap occurs here.
 */
function rpsg_handle_pair(array $state): never {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') { rpsg_fail('method_not_allowed', 'Pairing richiede POST.', 405); }
    if (!rpsg_pair_rate_allowed($state)) { rpsg_fail('pair_rate_limited', 'Troppi tentativi di pairing.', 429, ['retry_after' => RPSG_PAIR_RATE_WINDOW]); }
    $raw = file_get_contents('php://input');
    if (!is_string($raw) || strlen($raw) > 262144) { rpsg_fail('pair_payload_invalid', 'Payload pairing non valido.', 413); }
    $body = json_decode($raw, true); if (!is_array($body)) { rpsg_fail('pair_payload_invalid', 'Payload pairing non valido.', 400); }
    $code = strtoupper(trim((string)($body['code'] ?? '')));
    if (!rpsg_pairing_valid($state, $code)) { rpsg_fail('prstudio_uc_pair_invalid', 'Codice pairing non valido o scaduto.', 403); }
    $pairUrl = (string)($state['pair_url'] ?? '');
    if ($pairUrl === '') { rpsg_fail('pair_executor_unavailable', 'Pairing executor non configurato.', 503); }
    $forward = json_encode([
        'code' => $code,
        'name' => substr((string)($body['name'] ?? 'Chrome personale'), 0, 160),
        'previous_device_id' => substr((string)($body['previous_device_id'] ?? ''), 0, 191),
        'capabilities' => is_array($body['capabilities'] ?? null) ? $body['capabilities'] : [],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $resp = rpsg_http_post($pairUrl, is_string($forward) ? $forward : '{}', ['Content-Type: application/json', 'Accept: application/json'], 8);
    $decoded = json_decode((string)($resp['body'] ?? ''), true);
    if (!$resp['ok'] || (int)$resp['status'] < 200 || (int)$resp['status'] >= 300 || !is_array($decoded)) {
        rpsg_fail('pair_executor_unavailable', 'WordPress non e disponibile per emettere una nuova sessione Browser. L identity standalone resta valida.', 503, ['wordpress_available' => false]);
    }
    $decoded['canonical_url'] = rpsg_self_url($state);
    $decoded['installation_id'] = (string)($state['installation_id'] ?? '');
    $decoded['pairing_generation'] = (int)($state['pairing_generation'] ?? 0);
    rpsg_json(rpsg_decode_wire_response((string)$upstream['body']), 200);
}

function rpsg_http_target_is_current_host(string $url): bool {
    $target = parse_url($url);
    if (!is_array($target) || empty($target['host'])) { return false; }
    $targetHost = strtolower(rtrim((string)$target['host'], '.'));
    $requestHost = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '')));
    if ($requestHost !== '') {
        // HTTP_HOST may include a port; IPv6 literals may be bracketed.
        if ($requestHost[0] === '[') {
            $end = strpos($requestHost, ']');
            $requestHost = $end === false ? $requestHost : substr($requestHost, 1, $end - 1);
        } else {
            $requestHost = preg_replace('/:\d+$/', '', $requestHost) ?: $requestHost;
        }
        $requestHost = rtrim($requestHost, '.');
    }
    return $targetHost !== '' && $requestHost !== '' && hash_equals($requestHost, $targetHost);
}

function rpsg_http_loopback_candidates(): array {
    $candidates = [];
    $serverAddr = trim((string)($_SERVER['SERVER_ADDR'] ?? ''));
    if ($serverAddr !== '' && filter_var($serverAddr, FILTER_VALIDATE_IP)) { $candidates[] = $serverAddr; }
    $candidates[] = '127.0.0.1';
    // Keep the list deterministic and bounded. IPv6 loopback is useful on hosts
    // where the vhost only listens on ::1, but only when cURL can resolve it.
    $candidates[] = '::1';
    return array_values(array_unique($candidates));
}

function rpsg_curl_http_post(string $url, string $body, array $headers, int $timeout, ?string $resolveIp = null): array {
    $ch = curl_init($url);
    if ($ch === false) { return ['ok'=>false,'status'=>0,'body'=>'','error'=>'curl_init','curl_errno'=>0,'transport'=>$resolveIp === null ? 'public' : 'loopback']; }
    $retryAfter = '';
    $options = [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => false,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$retryAfter): int {
            if (stripos($line, 'HTTP/') === 0) $retryAfter = '';
            elseif (stripos($line, 'Retry-After:') === 0) $retryAfter = trim(substr($line, 12, 128));
            return strlen($line);
        },
    ];
    if ($resolveIp !== null) {
        $parts = parse_url($url);
        $host = is_array($parts) ? trim((string)($parts['host'] ?? '')) : '';
        $scheme = is_array($parts) ? strtolower((string)($parts['scheme'] ?? 'https')) : 'https';
        $port = is_array($parts) && isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'http' ? 80 : 443);
        if ($host === '' || $port < 1 || $port > 65535 || !filter_var($resolveIp, FILTER_VALIDATE_IP)) {
            return ['ok'=>false,'status'=>0,'body'=>'','error'=>'invalid_loopback_target','curl_errno'=>0,'transport'=>'loopback'];
        }
        $encodedIp = str_contains($resolveIp, ':') ? '[' . trim($resolveIp, '[]') . ']' : $resolveIp;
        // CURLOPT_RESOLVE preserves the original URL host for Host/SNI/TLS
        // verification while bypassing broken hairpin DNS/routing to this host.
        $options[CURLOPT_RESOLVE] = [$host . ':' . $port . ':' . $encodedIp];
    }
    curl_setopt_array($ch, $options);
    $resp = curl_exec($ch);
    $err = curl_error($ch);
    $errno = curl_errno($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $primaryIp = (string)curl_getinfo($ch, CURLINFO_PRIMARY_IP);
    return [
        'ok' => is_string($resp) && $status > 0,
        'status' => $status,
        'retry_after' => $retryAfter,
        'body' => is_string($resp) ? $resp : '',
        'error' => $err,
        'curl_errno' => $errno,
        'primary_ip' => $primaryIp,
        'transport' => $resolveIp === null ? 'public' : 'loopback',
        'resolved_ip' => $resolveIp,
    ];
}

function rpsg_http_post(string $url, string $body, array $headers, int $timeout = 10): array {
    if ($url === '') { return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'missing_url', 'transport' => 'none']; }
    if (function_exists('curl_init')) {
        $public = rpsg_curl_http_post($url, $body, $headers, $timeout, null);
        // Never bypass an actual HTTP response. The fallback exists only for a
        // transport-level failure (status 0) when the gateway is calling its own host.
        if ((int)($public['status'] ?? 0) > 0 || !rpsg_http_target_is_current_host($url)) { return $public; }
        $attempts = [$public];
        foreach (rpsg_http_loopback_candidates() as $candidate) {
            $local = rpsg_curl_http_post($url, $body, $headers, $timeout, $candidate);
            $attempts[] = $local;
            if ((int)($local['status'] ?? 0) > 0) {
                $local['fallback_used'] = true;
                $local['transport_attempts'] = array_map(static fn(array $a): array => [
                    'transport'=>(string)($a['transport'] ?? ''),
                    'status'=>(int)($a['status'] ?? 0),
                    'curl_errno'=>(int)($a['curl_errno'] ?? 0),
                    'error'=>(string)($a['error'] ?? ''),
                    'primary_ip'=>(string)($a['primary_ip'] ?? ''),
                    'resolved_ip'=>$a['resolved_ip'] ?? null,
                ], $attempts);
                return $local;
            }
        }
        $public['fallback_used'] = true;
        $public['transport_attempts'] = array_map(static fn(array $a): array => [
            'transport'=>(string)($a['transport'] ?? ''),
            'status'=>(int)($a['status'] ?? 0),
            'curl_errno'=>(int)($a['curl_errno'] ?? 0),
            'error'=>(string)($a['error'] ?? ''),
            'primary_ip'=>(string)($a['primary_ip'] ?? ''),
            'resolved_ip'=>$a['resolved_ip'] ?? null,
        ], $attempts);
        $last = end($attempts);
        if (is_array($last) && trim((string)($last['error'] ?? '')) !== '') {
            $public['error'] = 'public=' . (string)($public['error'] ?? '') . '; loopback=' . (string)$last['error'];
        }
        return $public;
    }
    $public = rpsg_stream_http_post($url, $body, $headers, $timeout, null);
    if ((int)($public['status'] ?? 0) > 0 || !rpsg_http_target_is_current_host($url)) { return $public; }
    $attempts = [$public];
    foreach (rpsg_http_loopback_candidates() as $candidate) {
        $local = rpsg_stream_http_post($url, $body, $headers, $timeout, $candidate);
        $attempts[] = $local;
        if ((int)($local['status'] ?? 0) > 0) {
            $local['fallback_used'] = true;
            $local['transport_attempts'] = $attempts;
            return $local;
        }
    }
    $public['fallback_used'] = true;
    $public['transport_attempts'] = $attempts;
    return $public;
}

function rpsg_stream_http_post(string $url, string $body, array $headers, int $timeout, ?string $resolveIp = null): array {
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return ['ok'=>false,'status'=>0,'body'=>'','error'=>'invalid_url','transport'=>$resolveIp === null ? 'public_stream' : 'loopback_stream'];
    }
    $scheme = strtolower((string)$parts['scheme']);
    if (!in_array($scheme, ['http','https'], true)) {
        return ['ok'=>false,'status'=>0,'body'=>'','error'=>'unsupported_scheme','transport'=>$resolveIp === null ? 'public_stream' : 'loopback_stream'];
    }
    $host = (string)$parts['host'];
    $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'http' ? 80 : 443);
    $requestUrl = $url;
    $requestHeaders = $headers;
    if ($resolveIp !== null) {
        if (!filter_var($resolveIp, FILTER_VALIDATE_IP)) {
            return ['ok'=>false,'status'=>0,'body'=>'','error'=>'invalid_loopback_target','transport'=>'loopback_stream','resolved_ip'=>$resolveIp];
        }
        $connectHost = str_contains($resolveIp, ':') ? '[' . trim($resolveIp, '[]') . ']' : $resolveIp;
        $authority = $connectHost . (($scheme === 'http' && $port !== 80) || ($scheme === 'https' && $port !== 443) ? ':' . $port : '');
        $path = (string)($parts['path'] ?? '/'); if ($path === '') { $path = '/'; }
        $query = isset($parts['query']) && (string)$parts['query'] !== '' ? '?' . (string)$parts['query'] : '';
        $requestUrl = $scheme . '://' . $authority . $path . $query;
        $hostHeader = $host . (($scheme === 'http' && $port !== 80) || ($scheme === 'https' && $port !== 443) ? ':' . $port : '');
        $requestHeaders = array_values(array_filter($requestHeaders, static fn($h) => stripos((string)$h, 'Host:') !== 0));
        array_unshift($requestHeaders, 'Host: ' . $hostHeader);
    }
    $context = [
        'http' => [
            'method' => 'POST', 'header' => implode("\r\n", $requestHeaders), 'content' => $body,
            'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0,
        ],
    ];
    if ($scheme === 'https' && $resolveIp !== null) {
        // Connect locally while validating the certificate and SNI against the
        // canonical public host. TLS verification is never disabled.
        $context['ssl'] = [
            'peer_name' => $host,
            'SNI_enabled' => true,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
        ];
    }
    $ctx = stream_context_create($context);
    error_clear_last();
    $resp = @file_get_contents($requestUrl, false, $ctx);
    $warning = error_get_last();
    $status = 0;
    $retryAfter = '';
    foreach ((array)($http_response_header ?? []) as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$line, $m)) { $status = (int)$m[1]; $retryAfter = ''; }
        elseif (stripos($line, 'Retry-After:') === 0) $retryAfter = trim(substr($line, 12, 128));
    }
    return [
        'ok' => is_string($resp) && $status > 0,
        'status' => $status,
        'retry_after' => $retryAfter,
        'body' => is_string($resp) ? $resp : '',
        'error' => is_string($resp) ? '' : (is_array($warning) ? (string)($warning['message'] ?? 'stream_request_failed') : 'stream_request_failed'),
        'transport' => $resolveIp === null ? 'public_stream' : 'loopback_stream',
        'resolved_ip' => $resolveIp,
    ];
}

function rpsg_routing_headers(string $body, string $protocol): array {
    if ($protocol !== '2026-07-28') { return []; }
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) { return []; }
    $method = (string)($decoded['method'] ?? '');
    if ($method === '') { return []; }
    $headers = ['Mcp-Method: ' . $method];
    $field = PRSTUDIO_UC_MCP_HTTP::name_field($method);
    if ($field !== null) {
        $params = is_array($decoded['params'] ?? null) ? $decoded['params'] : [];
        $name = is_string($params[$field] ?? null) ? $params[$field] : '';
        if ($name !== '') { $headers[] = 'Mcp-Name: ' . PRSTUDIO_UC_MCP_HTTP::encode_name($name); }
    }
    return $headers;
}

function rpsg_owner_binding(array $state, string $clientId): string {
    $clientId = trim($clientId);
    if ($clientId === '') { return ''; }
    // Stable pseudonymous owner for the authenticated MCP client. WordPress
    // never receives the raw standalone OAuth client id, but can still bind
    // stateful execution lanes and durable retries to the same principal.
    return 'gw_' . substr(rpsg_hash($state, 'mcp-client:' . $clientId), 0, 48);
}

function rpsg_internal_headers(array $state, string $body, string $protocol, string $ownerBinding = ''): array {
    $ts = (string)time();
    $nonce = rpsg_b64url(random_bytes(18));
    $ownerBinding = trim($ownerBinding);
    $payload = $ts . "\n" . $nonce . "\n" . $ownerBinding . "\n" . hash('sha256', $body);
    $headers = [
        'Content-Type: application/json', 'Accept: application/json, text/event-stream',
        'MCP-Protocol-Version: ' . $protocol,
        'X-RpSuite-Gateway-Timestamp: ' . $ts,
        'X-RpSuite-Gateway-Nonce: ' . $nonce,
        'X-RpSuite-Gateway-Signature: ' . rpsg_hash($state, $payload),
    ];
    if ($ownerBinding !== '') { $headers[] = 'X-RpSuite-Gateway-Owner: ' . $ownerBinding; }
    return array_merge($headers, rpsg_routing_headers($body, $protocol));
}

function rpsg_proxy(array $state, string $body, string $protocol, ?string $bearer = null, string $ownerBinding = ''): array {
    if (rpsg_resident_mode()) {
        $provider=rpsg_resident_wordpress_provider();
        if ($provider===null) {
            return ['ok'=>false,'status'=>503,'error'=>'wordpress_integration_not_configured','body'=>''];
        }
        $state=array_replace($state,$provider);
    }
    $headers = $bearer !== null
        ? array_merge(['Content-Type: application/json', 'Accept: application/json, text/event-stream', 'MCP-Protocol-Version: ' . $protocol, 'Authorization: Bearer ' . $bearer], rpsg_routing_headers($body, $protocol))
        : rpsg_internal_headers($state, $body, $protocol, $ownerBinding);
    return rpsg_http_post((string)($state['legacy_mcp_url'] ?? ''), $body, $headers, 12);
}

// The upstream authenticate/initialize response is the authority for a
// previously unknown legacy bearer. Do not cache an extended lifetime or a
// shared owner. The OAuth client identifier is not a bearer secret; it is
// used internally so learned grants and later validated refresh imports have
// the same principal. rpsg_owner_binding signs its pseudonym for WordPress.
function rpsg_legacy_probe_decision(array $resp, bool $write): array {
    $status = (int)($resp['status'] ?? 0);
    if (in_array($status, [401,403], true)) return ['status'=>'invalid_token'];
    if (empty($resp['ok']) || $status < 200 || $status >= 300) return ['status'=>'auth_provider_unavailable'];
    $decoded = json_decode((string)($resp['body'] ?? ''), true);
    if (!is_array($decoded) || ($decoded['jsonrpc'] ?? '') !== '2.0'
        || ($decoded['id'] ?? '') !== 'gateway-auth-probe' || isset($decoded['error'])) return ['status'=>'auth_provider_unavailable'];
    $meta = $decoded['result']['_meta'] ?? null;
    $client = is_array($meta) ? ($meta['rpsuite/oauthClientId'] ?? null) : null;
    $scope = is_array($meta) ? ($meta['rpsuite/oauthScope'] ?? null) : null;
    $expiry = is_array($meta) ? ($meta['rpsuite/oauthAccessExpiresAt'] ?? null) : null;
    if (!is_string($client) || $client === '' || strlen($client)>2048 || preg_match('/[\x00-\x20\x7f]/',$client) !== 0
        || $client === 'legacy-migrated' || !is_string($scope) || !is_int($expiry)) return ['status'=>'auth_provider_unavailable'];
    if ($expiry <= time()) return ['status'=>'expired_token'];
    $scopes = preg_split('/\s+/', trim($scope)) ?: [];
    if (!in_array('prstudio.read',$scopes,true)) return ['status'=>'auth_provider_unavailable'];
    if ($write && !in_array('prstudio.write',$scopes,true)) return ['status'=>'insufficient_scope'];
    return ['status'=>'authorized','client_id'=>$client];
}

function rpsg_learn_legacy_token(array $state, string $token, bool $write = false): array {
    if (empty($state['legacy_mcp_url']) || !preg_match('/^prstudio_at_([a-zA-Z0-9-]+)_.+$/D', $token)) return ['status'=>'invalid_token'];
    $probe = json_encode(['jsonrpc'=>'2.0','id'=>'gateway-auth-probe','method'=>'initialize','params'=>['protocolVersion'=>'2025-06-18','capabilities'=>new stdClass(),'clientInfo'=>['name'=>'RpSuiteGateway','version'=>RPSG_VERSION]]], JSON_UNESCAPED_SLASHES);
    return rpsg_legacy_probe_decision(rpsg_proxy($state,(string)$probe,'2025-06-18',$token),$write);
}

function rpsg_authenticate(array $state, bool $write = false): string {
    $token = rpsg_bearer();
    $meta = rpsg_protected_metadata_url($state);
    if ($token === '') {
        rpsg_json(['error' => 'invalid_token', 'error_description' => 'Bearer token richiesto.'], 401, ['WWW-Authenticate' => 'Bearer resource_metadata="' . $meta . '"']);
    }
    $decision = rpsg_token_access($token, $write);
    if (!rpsg_resident_mode() && in_array($decision['status'], ['unknown_token','legacy_probe_required'], true)) {
        $decision = rpsg_learn_legacy_token($state, $token, $write);
    }
    $status = $decision['status'];
    if ($status === 'authorized') return $decision['client_id'];
    if ($status === 'insufficient_scope') {
        rpsg_json(['error'=>'insufficient_scope','error_description'=>'prstudio.write scope required.'],403,['WWW-Authenticate'=>'Bearer error="insufficient_scope", scope="prstudio.write", resource_metadata="' . $meta . '"']);
    }
    if (in_array($status, ['auth_store_unavailable','auth_provider_unavailable'], true)) {
        rpsg_json(['error'=>'temporarily_unavailable','error_description'=>'Verifica OAuth temporaneamente indisponibile.','reason'=>$status],503,['Retry-After'=>'5']);
    }
    $message = $status === 'expired_token' ? 'Sessione OAuth scaduta. Rinnova il token.' : 'Bearer token non valido o revocato.';
    rpsg_json(['error'=>'invalid_token','error_description'=>$message],401,['WWW-Authenticate'=>'Bearer error="invalid_token", resource_metadata="' . $meta . '"']);
}

function rpsg_rpc_error($id, int $code, string $message, array $data = []): array {
    $e = ['code' => $code, 'message' => $message]; if ($data) { $e['data'] = $data; }
    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => $e];
}
function rpsg_rpc_result($id, array $result): array {
    $protocol = (string)($GLOBALS['rpsg_protocol'] ?? '');
    if ($protocol === '2026-07-28') {
        if (!isset($result['resultType'])) { $result['resultType'] = 'complete'; }
        $meta = $result['_meta'] ?? [];
        $meta = is_array($meta) || $meta instanceof stdClass ? (array)$meta : [];
        if (!isset($meta['io.modelcontextprotocol/serverInfo'])) { $meta['io.modelcontextprotocol/serverInfo'] = ['name' => 'RpSuite Standalone Gateway', 'version' => RPSG_VERSION]; }
        $result['_meta'] = $meta;
    }
    return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result === [] ? new stdClass() : $result];
}

function rpsg_validate_modern_request(array $payload, string $protocol): ?array {
    if ($protocol !== '2026-07-28') { return null; }
    $invalid = PRSTUDIO_UC_MCP_HTTP::validate_request($payload);
    if ($invalid !== null) { return $invalid; }
    $id = $payload['id'] ?? null;
    $method = (string)($payload['method'] ?? '');
    $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];
    $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : null;
    if ($meta === null) { return rpsg_rpc_error($id, -32602, 'MCP 2026 request params._meta is required.'); }
    $bodyProtocol = is_string($meta['io.modelcontextprotocol/protocolVersion'] ?? null) ? trim((string)$meta['io.modelcontextprotocol/protocolVersion']) : '';
    if ($bodyProtocol === '') { return rpsg_rpc_error($id, -32602, 'MCP 2026 request _meta protocolVersion is required.'); }
    if (!hash_equals($protocol, $bodyProtocol)) { return rpsg_rpc_error($id, -32020, 'MCP-Protocol-Version header does not match request _meta protocolVersion.'); }
    if (!array_key_exists('io.modelcontextprotocol/clientCapabilities', $meta) || !is_array($meta['io.modelcontextprotocol/clientCapabilities'])) { return rpsg_rpc_error($id, -32602, 'MCP 2026 request _meta clientCapabilities object is required.'); }
    $headerMethod = trim((string)($_SERVER['HTTP_MCP_METHOD'] ?? ''));
    if ($headerMethod === '' || !hash_equals($method, $headerMethod)) { return rpsg_rpc_error($id, -32020, 'Mcp-Method header does not match the JSON-RPC method.'); }
    $field = PRSTUDIO_UC_MCP_HTTP::name_field($method);
    if ($field !== null) {
        $rawName = (string)($_SERVER['HTTP_MCP_NAME'] ?? '');
        $headerName = PRSTUDIO_UC_MCP_HTTP::decode_name($rawName);
        $bodyName = is_string($params[$field] ?? null) ? $params[$field] : '';
        if ($headerName === null || $headerName === '' || !hash_equals($bodyName, $headerName)) { return rpsg_rpc_error($id, -32020, 'Mcp-Name header does not match the routed request name/URI.'); }
    }
    return null;
}

function rpsg_tool_definition(string $name = 'prstudio_command'): array {
    static $implemented=null; if($implemented===null)$implemented=json_decode((string)file_get_contents(__DIR__.'/public-tools.json'),true)?:[];
    if(isset($implemented[$name]))return $implemented[$name];
    return []; // Unknown metadata cannot fall back to a different operation.

}

function rpsg_tool_definitions(): array {
    // Bounded public control plane. prstudio_command is the primary operational
    // entrypoint; the three helpers are durable lifecycle operations, not
    // alternate semantic executors and therefore do not compete with routing.
    // Introspection and submit remain internal compatibility helpers.
    $names = array_keys(json_decode((string)file_get_contents(__DIR__.'/public-tools.json'),true)?:[]);
    return array_map('rpsg_tool_definition', $names);
}

/**
 * When the WordPress backend is offline, the installed standalone gateway
 * still knows its exact public control-plane tools. These metadata are local
 * and do not authorize execution or invent capabilities.
 */
function rpsg_local_tool_list_fallback($cursor): array {
    // Decode the wire catalog as objects so an empty properties or schema
    // object stays a JSON object in the MCP response.
    $raw = @file_get_contents(__DIR__ . '/public-tools.json');
    $catalog = is_string($raw) ? json_decode($raw) : null;
    $failure = ['code'=>'tools_catalog_unavailable', 'message'=>'Packaged tool catalog unavailable.', 'status'=>503];
    if (!$catalog instanceof stdClass) return $failure;
    $named = get_object_vars($catalog);
    foreach ($named as $name=>$tool) {
        if (!($tool instanceof stdClass) || ($tool->name ?? null) !== $name
            || !(($tool->inputSchema ?? null) instanceof stdClass)) return $failure;
    }
    $page = PRSTUDIO_UC_MCP_HTTP::tool_page($named, $cursor);
    if (isset($page['code'])) return $page;
    $result = [
      'tools'=>$page['tools'],
      '_meta'=>[
          'rpsuite.catalog_source'=>'packaged_local_fallback',
          'rpsuite.wordpress_backend_available'=>false,
          'rpsuite.gateway_operations_only'=>true,
      ],
    ];
    if ($page['nextCursor'] !== '') $result['nextCursor'] = $page['nextCursor'];
    return $result;
}

function rpsg_job_wire_payload(array $payload): array {
    if (($payload['schema_version'] ?? '') !== 'rpsuite.public-outcome.v1'
        || !array_key_exists('site_calls', $payload) || !array_key_exists('effect_id', $payload)) return $payload;
    $upstream = is_array($payload['result'] ?? null) ? $payload['result'] : [];
    $payload['provider'] = is_string($upstream['provider'] ?? null) ? $upstream['provider'] : '';
    $payload['result'] = $upstream ?: ['available'=>false];
    if (!isset($payload['next_action'])) unset($payload['next_action']);
    $uncertain = ($payload['status'] ?? '') === 'execution_result_unverified';
    if ($uncertain) {
        $payload['ok'] = false;
        $payload['verified'] = false;
        $payload['verification']['status'] = 'unverified';
        $payload['verification']['verified'] = false;
        $payload['do_not_repeat_mutation'] = true;
        $payload['readback_required_before_retry'] = true;
        $payload['effect']['committed'] = ($payload['effect']['committed'] ?? null) === false ? false : null;
        $payload['phase'] = ($payload['effect']['executed'] ?? null) === true ? 'executed' : 'dispatched';
        $payload['trace']['phase'] = $payload['phase'];
    }
    $raw = $payload['error'] ?? null;
    if (is_array($raw) && $raw || $uncertain) {
        $raw = is_array($raw) ? $raw : [];
        $details = (array)($raw['details'] ?? []);
        $details += array_diff_key($raw, array_flip(['code','class','message','retryable','details']));
        $payload['error'] = [
            'code'=>(string)($raw['code'] ?? $raw['class'] ?? ($uncertain ? 'execution_result_unverified' : 'gateway_job_error')),
            'message'=>(string)($raw['message'] ?? ($uncertain ? 'Execution or effect is not independently verified. Read back the original operation; do not repeat it.' : 'Gateway job reported an error.')),
            'retryable'=>!$uncertain && ($raw['retryable'] ?? false) === true,
            'details'=>(object)$details,
        ];
    } elseif ($raw === null || $raw === []) unset($payload['error']);
    return $payload;
}
function rpsg_tool_result(array $payload, bool $error = false): array {
    $payload = rpsg_job_wire_payload($payload);
    // Verification uncertainty is an application outcome, not a malformed tool call.
    if (($payload['status'] ?? '') === 'execution_result_unverified'
        && ($payload['terminal'] ?? null) === true && ($payload['verified'] ?? null) === false
        && !empty($payload['do_not_repeat_mutation']) && !empty($payload['readback_required_before_retry'])) $error = false;
    $text = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    return ['content' => [['type' => 'text', 'text' => is_string($text) ? $text : '{}']], 'structuredContent' => $payload, 'isError' => $error];
}

function rpsg_job_image_path(string $jobId): ?string {
    if (!preg_match('/^job_[a-f0-9]{24}$/', $jobId)) return null;
    return rpsg_state_dir() . DIRECTORY_SEPARATOR . 'image-' . $jobId . '.php';
}

function rpsg_store_job_image(string $jobId, array $decoded): void {
    $path = rpsg_job_image_path($jobId);
    if ($path === null) return;
    foreach ((array)($decoded['result']['content'] ?? []) as $item) {
        $mime = $item['mimeType'] ?? '';
        $encoded = $item['data'] ?? null;
        if (($item['type'] ?? '') !== 'image' || !in_array($mime, ['image/png','image/jpeg','image/webp'], true)
            || !is_string($encoded) || strlen($encoded) > 8388608) continue;
        $raw = base64_decode($encoded, true);
        if (!is_string($raw) || (@getimagesizefromstring($raw)['mime'] ?? '') !== $mime) continue;
        $temporary = $path . '-' . bin2hex(random_bytes(8)) . '.php';
        $header = "<?php http_response_code(404); exit; ?>\n" . $mime . "\n" . hash('sha256', $raw) . "\n";
        if (@file_put_contents($temporary, $header . $encoded, LOCK_EX) === strlen($header) + strlen($encoded)) {
            @chmod($temporary, 0600);
            @rename($temporary, $path);
        }
        if (is_file($temporary)) @unlink($temporary);
        foreach (glob(rpsg_state_dir() . DIRECTORY_SEPARATOR . 'image-job_*.php') ?: [] as $old) {
            $written = @filemtime($old);
            if ($written !== false && $written < time() - 300) @unlink($old);
        }
        return;
    }
}

function rpsg_read_job_image(array $job): ?array {
    $path = rpsg_job_image_path((string)($job['job_id'] ?? ''));
    if ($path === null || ($job['status'] ?? '') !== 'completed') return null;
    $written = @filemtime($path);
    $size = @filesize($path);
    if ($written === false || $written < time() - 300 || $size === false || $size > 8388864) return null;
    $contents = @file_get_contents($path, false, null, 0, 8388864);
    if (!is_string($contents)) return null;
    $fields = explode("\n", $contents, 4);
    if (count($fields) !== 4) return null;
    [, $mime, $hash, $data] = $fields;
    if (!in_array($mime, ['image/png','image/jpeg','image/webp'], true)) return null;
    $raw = base64_decode($data, true);
    if (is_string($raw) && hash_equals($hash, hash('sha256', $raw))) {
        return ['block'=>['type'=>'image','mimeType'=>$mime,'data'=>$data], 'sha256'=>$hash, 'bytes'=>strlen($raw)];
    }
    return null;
}

function rpsg_job_tool_result(array $job, array $payload): array {
    $image = rpsg_read_job_image($job);
    $delivery = $payload['result']['image_delivery'] ?? $payload['image_delivery'] ?? null;
    if (is_array($delivery)) {
        if ($image && (($delivery['sha256'] ?? null)!==$image['sha256'] || ($delivery['bytes'] ?? null)!==$image['bytes']
            || (isset($delivery['mime_type']) && $delivery['mime_type'] !== $image['block']['mimeType']))) $image=null;
        $delivery['available']=$image!==null;
        $delivery['status']=$image?'mcp_image_block':'unavailable';
        if ($image) unset($delivery['reason']);
        elseif (empty($delivery['reason'])) $delivery['reason']='gateway_image_missing_expired_or_invalid';
        $payload['image_delivery']=$delivery;
        if (isset($payload['result']['image_delivery'])) $payload['result']['image_delivery']=$delivery;
    }
    $status = (string)($job['status'] ?? '');
    $result = rpsg_tool_result($payload, ($payload['ok'] ?? true) === false
        || in_array($status, ['failed','dead_letter','execution_result_unverified'], true));
    if ($image) $result['content'][]=$image['block'];
    return $result;
}

function rpsg_is_work_handle(string $id): bool {
    return preg_match('/^work_[A-Za-z0-9._-]+$/', trim($id)) === 1;
}

function rpsg_public_call_requires_write(string $tool, array $args, array $definition): bool {
    if ($tool === 'prstudio_cancel') return true;
    if ($tool === 'prstudio_recover') {
        $operation = strtolower(trim((string)($args['operation'] ?? '')));
        return !in_array($operation, ['', 'status', 'inspect', 'work_status', 'read_work', 'gateway.capacity.inspect'], true);
    }
    if ($tool === 'prstudio_command' && rpsg_read_only_requested($args)) return false;
    return $definition && empty($definition['annotations']['readOnlyHint']) && !rpsg_simulation_requested($args);
}

/**
 * Route lifecycle control to WordPress without creating a new durable job.
 * A valid 2xx/4xx JSON-RPC response is authoritative; transport/5xx failures
 * are returned to the caller so standalone recovery can take over.
 */
function rpsg_proxy_lifecycle_to_wordpress(array $state, string $raw, string $protocol, string $clientId): array {
    $upstream = rpsg_proxy($state, $raw, $protocol, null, rpsg_owner_binding($state, $clientId));
    $decoded = json_decode((string)($upstream['body'] ?? ''), true);
    $status = (int)($upstream['status'] ?? 0);
    $transportSuccess = !empty($upstream['ok']) && $status >= 200 && $status < 300 && is_array($decoded);
    $applicationAnswer = !empty($upstream['ok']) && $status >= 400 && $status < 500 && is_array($decoded) && (isset($decoded['error']) || isset($decoded['result']));
    if ($transportSuccess || $applicationAnswer) {
        rpsg_circuit_record(true);
        return ['handled'=>true,'decoded'=>$decoded,'http_status'=>$status,'upstream'=>$upstream];
    }
    rpsg_circuit_record(false);
    return ['handled'=>false,'decoded'=>is_array($decoded)?$decoded:[],'http_status'=>$status,'upstream'=>$upstream];
}

function rpsg_tail(string $path, int $max = 262144): string {
    if (!is_file($path) || !is_readable($path)) { return ''; }
    $size = filesize($path); if (!is_int($size)) { return ''; }
    $fh = @fopen($path, 'rb'); if (!is_resource($fh)) { return ''; }
    if ($size > $max) { @fseek($fh, -$max, SEEK_END); }
    $data = stream_get_contents($fh, $max); fclose($fh);
    return is_string($data) ? $data : '';
}

function rpsg_logs(array $state): array {
    $root = rtrim((string)($state['wp_root'] ?? ''), '/\\'); $content = rtrim((string)($state['wp_content_dir'] ?? ''), '/\\');
    $paths = [$content . DIRECTORY_SEPARATOR . 'debug.log', $content . DIRECTORY_SEPARATOR . 'error_log', $root . DIRECTORY_SEPARATOR . 'error_log'];
    $out = [];
    foreach ($paths as $p) { $tail = rpsg_tail($p); if ($tail !== '') { $out[] = ['path' => $p, 'tail' => substr($tail, -65536)]; } }
    return $out;
}

function rpsg_safe_slug(string $slug): string {
    $slug = trim(strtolower($slug));
    return preg_match('/^[a-z0-9][a-z0-9._-]{0,127}$/', $slug) ? $slug : '';
}

function rpsg_quarantine(array $state, string $kind, string $slug, string $reason): array {
    $slug = rpsg_safe_slug($slug); if ($slug === '') { return ['ok' => false, 'error' => 'invalid_resource_identifier']; }
    $content = rtrim((string)($state['wp_content_dir'] ?? ''), '/\\');
    $base = $content . DIRECTORY_SEPARATOR . ($kind === 'theme' ? 'themes' : 'plugins');
    $candidate = $base . DIRECTORY_SEPARATOR . $slug;
    if (!file_exists($candidate)) {
        if ($kind === 'plugin' && !str_ends_with($slug, '.php') && file_exists($base . DIRECTORY_SEPARATOR . $slug . '.php')) { $candidate = $base . DIRECTORY_SEPARATOR . $slug . '.php'; $slug .= '.php'; }
        else { return ['ok' => false, 'error' => 'resource_not_found', 'resource' => $slug]; }
    }
    $baseReal = realpath($base); $candidateReal = realpath($candidate);
    if (!is_string($baseReal) || !is_string($candidateReal) || !str_starts_with($candidateReal . DIRECTORY_SEPARATOR, rtrim($baseReal, '/\\') . DIRECTORY_SEPARATOR)) { return ['ok' => false, 'error' => 'path_boundary_rejected']; }
    // The recovery kernel must never quarantine/delete its own public ingress.
    // A broken RpSuite plugin can still be diagnosed from logs and repaired by
    // an authorized server administrator, but self-removal would destroy the only cloud recovery path.
    $selfRoot = realpath(dirname(__DIR__));
    if (is_string($selfRoot) && ($candidateReal === $selfRoot || str_starts_with($candidateReal . DIRECTORY_SEPARATOR, rtrim($selfRoot, '/\\') . DIRECTORY_SEPARATOR))) {
        return ['ok' => false, 'error' => 'protected_rpsuite_component'];
    }
    // Keep the exceptional reversible recovery quarantine inside the single RpSuite private root.
    $pending = rpsg_with_state(static function(array &$st) { foreach (array_reverse((array)($st['journal'] ?? [])) as $row) { if (is_array($row) && empty($row['restored_at']) && !empty($row['quarantine'])) { return $row; } } return null; }, false);
    if (is_array($pending)) { return ['ok'=>false,'error'=>'recovery_quarantine_already_pending','recovery_id'=>(string)($pending['id'] ?? '')]; }
    $qroot = $content . DIRECTORY_SEPARATOR . 'prstudio-unified-private' . DIRECTORY_SEPARATOR . 'quarantine' . DIRECTORY_SEPARATOR . ($kind === 'theme' ? 'themes' : 'plugins');
    if (!is_dir($qroot) && !@mkdir($qroot, 0700, true)) { return ['ok' => false, 'error' => 'quarantine_unavailable']; }
    $dest = $qroot . DIRECTORY_SEPARATOR . basename($candidate) . '--' . gmdate('YmdHis') . '-' . rpsg_id(3);
    if (!@rename($candidate, $dest)) { return ['ok' => false, 'error' => 'quarantine_move_failed']; }
    $entry = ['id' => 'rec_' . rpsg_id(8), 'kind' => $kind, 'slug' => $slug, 'source' => $candidate, 'quarantine' => $dest, 'reason' => $reason, 'created_at' => time(), 'restored_at' => 0];
    rpsg_with_state(static function(array &$s) use ($entry) { $s['journal'][] = $entry; if (count($s['journal']) > 20) { $s['journal'] = array_slice($s['journal'], -20); } return true; }, true);
    return ['ok' => true, 'effect' => 'quarantined_reversible', 'resource_type' => $kind, 'resource' => $slug, 'recovery_id' => $entry['id']];
}

function rpsg_restore_last(array $state): array {
    $entry = rpsg_with_state(static function(array &$s) {
        for ($i = count($s['journal']) - 1; $i >= 0; $i--) { if (is_array($s['journal'][$i]) && empty($s['journal'][$i]['restored_at'])) { return ['index' => $i, 'entry' => $s['journal'][$i]]; } }
        return null;
    }, false);
    if (!is_array($entry) || !is_array($entry['entry'] ?? null)) { return ['ok' => false, 'error' => 'nothing_to_restore']; }
    $e = $entry['entry']; $src = (string)($e['quarantine'] ?? ''); $dest = (string)($e['source'] ?? '');
    $content = rtrim((string)($state['wp_content_dir'] ?? ''), '/\\');
    $newQ = realpath($content . DIRECTORY_SEPARATOR . 'prstudio-unified-private' . DIRECTORY_SEPARATOR . 'quarantine');
    $oldQ = realpath($content . DIRECTORY_SEPARATOR . 'rpsuite-recovery-quarantine');
    $srcReal = realpath($src); $destParent = realpath(dirname($dest));
    $inside = false;
    foreach ([$newQ,$oldQ] as $qroot) { if (is_string($qroot) && is_string($srcReal) && str_starts_with($srcReal . DIRECTORY_SEPARATOR, rtrim($qroot, '/\\') . DIRECTORY_SEPARATOR)) { $inside = true; break; } }
    if (!$inside || !is_string($destParent) || file_exists($dest)) { return ['ok' => false, 'error' => 'restore_boundary_or_destination_rejected']; }
    if (!@rename($src, $dest)) { return ['ok' => false, 'error' => 'restore_move_failed']; }
    rpsg_with_state(static function(array &$s) use ($entry) { $i = (int)$entry['index']; if (isset($s['journal'][$i]) && is_array($s['journal'][$i])) { $s['journal'][$i]['restored_at'] = time(); } return true; }, true);
    @rmdir(dirname($src)); @rmdir(dirname(dirname($src)));
    return ['ok' => true, 'effect' => 'restored', 'resource_type' => (string)($e['kind'] ?? ''), 'resource' => (string)($e['slug'] ?? ''), 'recovery_id' => (string)($e['id'] ?? '')];
}

function rpsg_detect_fault_resource(array $state): ?array {
    $logs = rpsg_logs($state); if (!$logs) { return null; }
    $all = ''; foreach ($logs as $log) { $all .= "\n" . (string)($log['tail'] ?? ''); }
    $matches = [];
    if (preg_match_all('#wp-content[/\\\\]plugins[/\\\\]([^/\\\\\s:]+)#i', $all, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[1] as $match) { $matches[] = ['kind' => 'plugin', 'slug' => (string)$match[0], 'offset' => (int)$match[1]]; }
    }
    if (preg_match_all('#wp-content[/\\\\]themes[/\\\\]([^/\\\\\s:]+)#i', $all, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[1] as $match) { $matches[] = ['kind' => 'theme', 'slug' => (string)$match[0], 'offset' => (int)$match[1]]; }
    }
    if (!$matches) { return null; }
    usort($matches, static fn($a, $b) => $a['offset'] <=> $b['offset']); $hit = end($matches);
    return is_array($hit) ? ['kind' => $hit['kind'], 'slug' => rpsg_safe_slug($hit['slug'])] : null;
}

function rpsg_objective(array $args): string {
    $parts = [];
    foreach (['objective', 'operation', 'domain', 'entity'] as $key) { if (isset($args[$key]) && is_scalar($args[$key])) { $parts[] = (string)$args[$key]; } }
    if (is_array($args['targets'] ?? null)) { foreach ($args['targets'] as $v) { if (is_scalar($v)) { $parts[] = (string)$v; } } }
    return trim(implode(' ', $parts));
}

function rpsg_read_only_requested(array $args): bool {
    if (!empty($args['read_only'])) { return true; }
    $mode = strtolower(trim((string)($args['mode'] ?? $args['execution_intent'] ?? '')));
    if (in_array($mode, ['read_only','readonly','inspect','observe','probe','audit_only'], true)) { return true; }
    return rpsg_simulation_requested($args);
}

function rpsg_recovery(array $state, array $args, array $upstream): array {
    // Offline recovery cannot guess an executor or mutate files from objective prose.
    $structured=!empty($args['operation'])||!empty($args['intent'])||!empty($args['commands']);
    return ['ok'=>false,'status'=>$structured?'execution_result_unverified':'technical_error','error'=>['code'=>$structured?'exact_executor_unavailable':'explicit_recovery_contract_required'],'gateway_alive'=>true,'wordpress_available'=>false,'upstream_http_status'=>(int)($upstream['status']??0),'executed'=>$structured?null:false,'mutated'=>$structured?null:false,'do_not_repeat_mutation'=>$structured,'readback_required_before_retry'=>$structured,'terminal'=>true];
}


function rpsg_json_canonical($value) {
    if (is_array($value)) {
        if (array_is_list($value)) { return array_map('rpsg_json_canonical', $value); }
        ksort($value, SORT_STRING); foreach ($value as $k => $v) { $value[$k] = rpsg_json_canonical($v); }
    }
    return $value;
}

function rpsg_normalized_objective(array $args): string {
    $objective = strtolower(trim((string)($args['objective'] ?? '')));
    $objective = preg_replace('/\s+/u', ' ', $objective) ?? $objective;
    return trim($objective);
}

function rpsg_simulation_requested(array $args): bool {
    return !empty($args['dry_run']) || in_array(strtolower((string)($args['mode']??'')), ['inspect','probe'], true);
}
function rpsg_preflight_unavailable_result(array $args): array {
    $readOnly=!empty($args['read_only'])||in_array(strtolower((string)($args['mode']??'')),['inspect','probe','read_only'],true);
    $response=['ok'=>false,'status'=>$readOnly?'technical_error':'authorization_required',
      'error'=>['code'=>'preflight_backend_unavailable','retryable'=>false,
        'message'=>'La preflight non e disponibile; nessuna operazione e stata eseguita.'],
      'effect'=>['executed'=>false,'mutated'=>false,'committed'=>false,'simulation'=>true],
      'terminal'=>true,'executed'=>false,'mutated'=>false,
      'do_not_repeat_mutation'=>true];
    if(!$readOnly){
        $response['human_action']=['required'=>true,
          'prompt'=>'Non posso confermare una simulazione attendibile. Autorizzi esplicitamente a eseguire davvero il comando esatto con i target gia indicati? Prima di procedere verificare il rollback; nessuna esecuzione automatica.'];
    }else{
        $response['human_action']=['required'=>false,
          'instruction'=>'Rimanere in modalita di sola lettura, individuare il contratto di ispezione esatto e non eseguire mutazioni.'];
    }
    return $response;
}
function rpsg_job_effect(array $args, int $depth = 0): string {
    // Preserve the hard read lock: the WordPress execution guard rejects any
    // mutation inside it. In auto mode, only an exact packaged contract can
    // establish a read; narrative text and operation-name suffixes never can.
    if ($depth === 0 && rpsg_read_only_requested($args)) { return 'read'; }
    if ($depth > 16) { return 'write'; }
    if (array_key_exists('commands', $args)) {
        $commands = $args['commands'];
        if (!is_array($commands) || !$commands || !array_is_list($commands) || count($commands) > 100) { return 'write'; }
        foreach ($commands as $command) {
            if (!is_array($command) || rpsg_job_effect($command, $depth + 1) !== 'read') { return 'write'; }
        }
        if (empty($args['operation']) && empty($args['intent'])) { return 'read'; }
    }
    $operation = $args['operation'] ?? $args['intent'] ?? '';
    $kind = $args['operation_kind'] ?? '';
    if (!is_string($operation) || trim($operation) === '' || !is_string($kind)) { return 'write'; }
    $operation = trim($operation);
    if ($kind !== '' && !in_array($kind, ['tool','capability','workflow'], true)) { return 'write'; }
    static $exact = null;
    if ($exact === null) {
        $raw = @file_get_contents(dirname(__DIR__) . '/contract/rpsuite-runtime-index.json');
        $registry = is_string($raw) ? json_decode($raw, true) : null;
        $exact = is_array($registry['exact'] ?? null) ? $registry['exact'] : [];
    }
    $found = false;
    foreach ($kind !== '' ? [$kind] : ['tool','capability','workflow'] as $namespace) {
        $contract = $exact[$namespace][$operation] ?? null;
        if (!is_array($contract)) { continue; }
        $found = true;
        if (($contract['read_only'] ?? null) !== true || ($contract['mutation'] ?? null) !== false
            || ($contract['destructive'] ?? null) !== false) { return 'write'; }
    }
    return $found ? 'read' : 'write';
}

function rpsg_job_resources(array $args): array {
    $entity = strtolower(trim((string)($args['entity'] ?? ''))); $domain = strtolower(trim((string)($args['domain'] ?? '')));
    $targets = is_array($args['targets'] ?? null) ? $args['targets'] : [];
    $resources = [];
    foreach ($targets as $target) {
        if (!is_scalar($target)) { continue; } $t = strtolower(trim((string)$target)); if ($t === '') { continue; }
        if (str_contains($entity, 'plugin') || str_contains($domain, 'plugin')) { $resources[] = 'wordpress:plugin:' . $t; continue; }
        if (str_contains($entity, 'theme') || str_contains($entity, 'tema')) { $resources[] = 'wordpress:theme:' . $t; continue; }
        if (str_contains($domain, 'woocommerce') && str_contains(rpsg_normalized_objective($args), 'spedizion')) { $resources[] = 'woocommerce:shipping:' . $t; continue; }
        if (str_contains($entity, 'post')) { $resources[] = 'wordpress:post:' . $t; continue; }
    }
    $opArgs = is_array($args['args'] ?? null) ? $args['args'] : [];
    $path = is_scalar($opArgs['path'] ?? null) ? trim((string)$opArgs['path']) : '';
    if ($path !== '' && (str_contains($entity, 'file') || str_contains($domain, 'filesystem') || str_contains($domain, 'local'))) {
        $normalized = str_replace('\\', '/', $path); $normalized = preg_replace('#/+#', '/', $normalized) ?? $normalized;
        $resources[] = 'filesystem:' . strtolower($normalized);
    }
    if (!$resources) { $resources[] = 'installation:' . strtolower(trim((string)($args['domain'] ?? 'general'))); }
    $resources = array_values(array_unique($resources)); sort($resources, SORT_STRING); return $resources;
}

function rpsg_job_plan_hash(array $args): string {
    $canonical=$args;foreach(['request_id','idempotency_key','nonce','timestamp','work_id','correlation_id','objective'] as $key)unset($canonical[$key]);
    return hash('sha256',(string)json_encode(rpsg_json_canonical($canonical),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
}
function rpsg_job_fingerprint(array $state,string $principal,array $args): string {
    $key=trim((string)($args['idempotency_key']??''));
    $request=is_string($args['request_id']??null)?trim($args['request_id']):'';
    // Explicit new occurrences of browser UI navigation controls must not reuse
    // a receipt for an earlier browser state. Retain legacy payload deduplication
    // for arbitrary clicks, writes, batches and invocations without request IDs.
    $navigation=$request!=='' && strlen($request)<=256
        && ($args['domain']??'')==='browser' && ($args['entity']??'')==='browser'
        && ($args['operation_kind']??'')==='tool' && !array_key_exists('commands',$args)
        && in_array(($args['operation']??''),['browser_viewport','browser_back','browser_forward','browser_tabs','browser_scroll'],true);
    // Keep explicit idempotency keys, browser occurrence identity and mutation deduplication.
    $identity=$key!==''?'key:'.$key:($navigation?'browser-request:'.$request:'payload:'.rpsg_job_plan_hash($args));
    return hash('sha256',(string)($state['installation_id']??'').'|'.hash('sha256',$principal).'|'.$identity);
}
function rpsg_job_owned(array $job,string $client): bool {
    return $client!=='' && hash_equals((string)($job['principal_hash']??''),hash('sha256',$client));
}
function rpsg_job_terminal(string $status): bool {
    return in_array($status,['completed','failed','cancelled','dead_letter','execution_result_unverified'],true);
}
function rpsg_worker_outcome(array $structured,bool $write): string {
    $status=strtolower((string)($structured['status']??''));
    if(in_array($status,['execution_result_unverified','cancelled','dead_letter'],true))return $status;
    if(empty($structured)||($structured['ok']??null)===false||in_array($status,['technical_error','error','failed','anti_crash','expired'],true))return 'failed';
    if($write && ($structured['verified']??null)!==true)return 'execution_result_unverified';
    return 'completed';
}

function rpsg_telemetry(string $event, array $fields = []): void {
    // Durable telemetry is intentionally disabled on WordPress.
}


function rpsg_local_registry_summary(string $query = '', int $limit = 40): array {
    $base = dirname(__DIR__);
    $runtimeRegistry = $base . '/contract/rpsuite-complete-runtime-registry.json';
    if (!is_file($runtimeRegistry)) {
        // Release packaging intentionally removes the source-heavy registry.
        // The compact boot map remains packaged and is the authoritative
        // local-only fallback for standalone self knowledge.
        $runtimeRegistry = $base . '/contract/rpsuite-complete-runtime-boot-map.json';
    }
    $files = [
        'runtime_registry' => $runtimeRegistry,
        'capabilities' => $base . '/capabilities/capability-registry.json',
        'skills' => $base . '/agent-skills/skill-registry.json',
    ];
    $out = ['site_calls'=>0,'source'=>'packaged_local_registry','asset_types'=>['capability','tool','workflow','skill','executor','browser_action','recovery_action','mcp_provider'],'public_tools'=>array_map(static fn($t)=>(string)$t['name'], rpsg_tool_definitions()),'registries'=>[],'matches'=>[]];
    $query = strtolower(trim($query)); $limit = max(1,min(100,$limit));
    foreach ($files as $kind => $path) {
        $raw = @file_get_contents($path); $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) { $out['registries'][$kind] = ['available'=>false]; continue; }
        $encoded = json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $out['registries'][$kind] = ['available'=>true,'sha256'=>hash('sha256',(string)$raw),'bytes'=>strlen((string)$raw)];
        if ($query !== '' && is_string($encoded)) {
            $flat = preg_split('/[\r\n]+/', str_replace(['{','}','[',']',','], "\n", $encoded)) ?: [];
            foreach ($flat as $line) {
                if (count($out['matches']) >= $limit) { break 2; }
                $candidate = trim($line, " \t\n\r\0\x0B\"");
                if ($candidate !== '' && str_contains(strtolower($candidate), $query)) { $out['matches'][] = substr($candidate,0,500); }
            }
        }
    }
    return $out;
}

function rpsg_job_view(array $job): array {
    $now=time();$status=(string)($job['status']??'unknown');$terminal=rpsg_job_terminal($status);$result=is_array($job['result']??null)?$job['result']:null;
    $args=(array)($job['args']??[]);$context=(array)($job['operation_context']??[]);$read=($job['effect']??'write')==='read';
    $executed=$result['effect']['executed']??($terminal&&$status!=='cancelled'?null:false);$verified=$result['verified']??null;
    $correlation=(string)($job['correlation_id']??'');$phase=$status==='cancelled'?'cancelled':($verified===true?'independently_verified':($executed===true?'executed':'dispatched'));
    $view=['schema_version'=>'rpsuite.public-outcome.v1','ok'=>!in_array($status,['failed','dead_letter','execution_result_unverified'],true),'job_id'=>(string)($job['job_id']??''),'task_id'=>$result['task_id']??'','status'=>$status,'terminal'=>$terminal,
      'correlation_id'=>$correlation,'resolved_operation'=>(!empty($result['resolved_operation'])?$result['resolved_operation']:($context['operation']??'')),'executor'=>(!empty($result['executor'])?$result['executor']:'wordpress_gateway'),'target'=>$result['target']??['ids'=>$context['targets']??[],'tab_id'=>$context['tab_id']??null],
      'next_action'=>$terminal?null:['tool'=>'prstudio_job','arguments'=>['job_id'=>(string)($job['job_id']??'')]],'poll_after_ms'=>$terminal?0:max(500,((int)($job['not_before']??0)-$now)*1000,(int)($job['poll_after_ms']??1500)),
      'not_before'=>(int)($job['not_before']??0),'deduplicated'=>(bool)($job['deduplicated']??false),'site_calls'=>(int)($job['site_calls']??0),'effect_id'=>(string)($job['effect_id']??''),'result'=>$result,'data'=>$result['data']??null,'error'=>$job['error']??null,'verified'=>$verified,
      'verification'=>$result['verification']??['status'=>'unknown','verified'=>$verified,'evidence'=>[]],'effect'=>$result['effect']??['requested'=>$read?'read':'mutation','executed'=>$executed,'mutated'=>$read?false:null,'committed'=>null,'simulation'=>false],'phase'=>$phase];
    $view['effect']['requested']=$read?'read':'mutation';
    if($executed===false){$view['effect']['mutated']=false;$view['effect']['committed']=false;}
    if(empty($view['target']['ids'])&&!empty($context['targets']))$view['target']['ids']=$context['targets'];
    if(!empty($result['error']))$view['error']=$result['error'];
    if ($terminal && is_array($result)) {
        $readback = rpsg_result_readback_action($result);
        if ($readback !== null) $view['next_action'] = $readback;
    }
    if (($result['error']['code'] ?? '') === 'prstudio_active_work_requires_verification') {
        $workId = (string)($result['work_id'] ?? $result['error']['details']['work_id'] ?? '');
        if (rpsg_is_work_handle($workId)) {
            $view['work_id'] = $workId;
            $view['next_action'] = ['tool'=>'prstudio_recover','arguments'=>[
                'operation'=>'work_status','work_id'=>$workId,'read_only'=>true,
            ]];
            $view['effect']['executed'] = $view['effect']['mutated'] = $view['effect']['committed'] = false;
        }
    }
    $view['trace']=['correlation_id'=>$correlation,'operation'=>$view['resolved_operation'],'executor'=>$view['executor'],'job_id'=>$view['job_id'],'task_id'=>$view['task_id'],'phase'=>$phase];
    if($status==='execution_result_unverified'||($status==='cancelled'&&($job['site_calls']??0)>0)){$view['do_not_repeat_mutation']=true;$view['readback_required_before_retry']=true;}
    return $view;
}

function rpsg_task_result_from_job(array $job, bool $get = false): array {
    $status = (string) ($job['status'] ?? 'working');
    $operationError = in_array($status, ['failed', 'dead_letter', 'execution_result_unverified'], true);
    $error = is_array($job['error'] ?? null) ? $job['error'] : [];
    $rpcError = $operationError && is_int($error['code'] ?? null) && is_string($error['message'] ?? null);
    $mapped = $operationError ? ($rpcError ? 'failed' : 'completed') : (rpsg_job_terminal($status) ? $status : 'working');
    $base=['resultType'=>$get?'complete':'task','taskId'=>(string)($job['job_id']??''),'status'=>$mapped,'createdAt'=>gmdate('c',(int)($job['created_at']??time())),'lastUpdatedAt'=>gmdate('c',(int)($job['updated_at']??time())),'ttlMs'=>21600000,'pollIntervalMs'=>max(500,(int)($job['poll_after_ms']??1500))];
    if ($get && $mapped === 'completed') {
        $base['result'] = $operationError
            ? rpsg_tool_result(rpsg_job_view($job), true)
            : rpsg_job_tool_result($job, is_array($job['result'] ?? null) ? $job['result'] : ['ok' => true]);
    }
    if ($get && $mapped === 'failed') { $base['error'] = $error; }
    return $base;
}

function rpsg_submit_job(array $state, string $principal, array $args, string $kind = 'normal'): array {
    $fingerprint = rpsg_job_fingerprint($state, $principal, $args); $now = time(); $effect = rpsg_job_effect($args); $resources = rpsg_job_resources($args);
    $active = ['accepted','planning','queued','running','verifying','waiting'];
    $planHash=rpsg_job_plan_hash($args);
    if(rpsg_simulation_requested($args))return rpsg_preflight_unavailable_result($args);
    if(strlen((string)json_encode($args))>131072)return ['ok'=>false,'error'=>['code'=>'command_payload_too_large'],'terminal'=>true,'executed'=>false];
    $record = rpsg_with_state(static function(array &$s) use ($fingerprint,$principal,$args,$kind,$now,$effect,$resources,$active,$planHash) {
        foreach ((array)$s['jobs'] as $id => $job) {
            if (!is_array($job) || !hash_equals((string)($job['fingerprint']??''),$fingerprint)) { continue; }
            if(!hash_equals((string)($job['plan_hash']??rpsg_job_plan_hash((array)($job['args']??[]))),$planHash))return ['ok'=>false,'error'=>['code'=>'idempotency_payload_conflict'],'terminal'=>true,'executed'=>false];
            $job['deduplicated']=true;$s['jobs'][$id]=$job;return $job;
        }
        // Terminal receipts are immutable and remain addressable after archival.
        $receiptPath=rpsg_receipt_path(rpsg_state_dir(),'fingerprint',$fingerprint);
        if(is_string($receiptPath)&&is_file($receiptPath)){
            $archived=rpsg_receipt_by_fingerprint($s,rpsg_state_dir(),$fingerprint);
            if(!is_array($archived))return ['ok'=>false,'error'=>['code'=>'receipt_integrity_failure'],'terminal'=>true,'executed'=>false];
            if(!hash_equals((string)($archived['plan_hash']??''),$planHash)||
               !hash_equals((string)($archived['principal_hash']??''),hash('sha256',$principal)))
                return ['ok'=>false,'error'=>['code'=>'idempotency_payload_conflict'],'terminal'=>true,'executed'=>false];
            $archived['deduplicated']=true;return $archived;
        }
        // Execution concurrency is separate from durable, parked continuations.
        // Enforce both slot and backlog quotas, preserving the same hard file limit.
        $capacity=rpsg_capacity_report($s,$principal,$now);
        $stateBytes=(int)$capacity['state_bytes'];
        $argsBytes=strlen((string)json_encode($args,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
        $stateWouldOverflow=($stateBytes+$argsBytes+16384)>655360;
        if (!empty($capacity['at_capacity']) || $stateWouldOverflow) {
            return [
                'ok'=>false,'status'=>(!empty($capacity['requires_explicit_user_authorization']) ? 'authorization_required' : 'capacity_exhausted'),'terminal'=>true,
                'error'=>['code'=>'gateway_job_capacity','message'=>'Gateway al limite: non ripetere operazioni mutative alla cieca. Verificare i job e richiedere consenso esplicito per eventuali annullamenti sicuri.','retryable'=>false],
                'effect'=>['executed'=>false,'mutated'=>false,'committed'=>false],
                'executed'=>false,'mutated'=>false,'capacity'=>$capacity,
                'human_action'=>['required'=>!empty($capacity['requires_explicit_user_authorization']),'prompt'=>(!empty($capacity['requires_explicit_user_authorization']) ? ($capacity['authorization_prompt'] ?? 'Confermare annullamenti sicuri e verificati.') : 'Nessuna autorizzazione necessaria: riconciliare la coda senza ripetere mutazioni.') ,
                    
                    'eligible_job_ids'=>$capacity['eligible_undispatched_job_ids']],
                'next_action'=>['tool'=>'prstudio_recover',
                    'arguments'=>['operation'=>'gateway.capacity.inspect','read_only'=>true],
                    'instruction'=>'Prima ispezionare la capacita; chiedere il consenso. Dopo il consenso usare prstudio_command domain=operations operation=gateway.capacity.repair e args={user_authorized:true,job_ids:[...]} soltanto sugli ID proposti. Nessun retry della mutazione originale prima della verifica.']
            ];
        }
        $jobId='job_' . rpsg_id(12); $effectId=$effect==='read'?'':'eff_' . substr($fingerprint,0,24);
        $job=[
            'job_id'=>$jobId,'fingerprint'=>$fingerprint,'plan_hash'=>$planHash,'correlation_id'=>(preg_match('/^corr_[a-f0-9]{32}$/',(string)($args['correlation_id']??''))?(string)$args['correlation_id']:'corr_'.rpsg_id(16)),'operation_context'=>['operation'=>(string)($args['operation']??$args['intent']??''),'targets'=>(array)($args['targets']??(isset($args['args']['id'])?[$args['args']['id']]:[])),'tab_id'=>$args['args']['tab_id']??null],'principal_hash'=>hash('sha256',$principal),'kind'=>$kind,
            'owner_binding'=>rpsg_owner_binding($s,$principal),
            'objective'=>(string)($args['objective']??''),'args'=>$args,'effect'=>$effect,'resources'=>$resources,
            'status'=>'queued','created_at'=>$now,'updated_at'=>$now,'not_before'=>$now,'poll_after_ms'=>1500,
            'next_action'=>null,'site_calls'=>0,'dispatch_count'=>0,
            'deduplicated'=>false,'effect_id'=>$effectId,'result'=>null,'error'=>null,
        ];
        $s['jobs'][$jobId]=$job;
        if ($effectId!=='') { $s['effects'][$effectId]=['effect_id'=>$effectId,'job_id'=>$jobId,'state'=>'PREPARED','updated_at'=>$now,'resources'=>$resources]; }

        return $job;
    }, true);
    if (!is_array($record)) {
        return ['ok'=>false,'status'=>'authorization_required','terminal'=>true,
            'error'=>['code'=>'job_store_unavailable','retryable'=>false,
                'message'=>'Persistenza del job non disponibile. Non ripetere operazioni distruttive: verificare quota, permessi e integrita dello stato senza presumere la riuscita.'],
            'effect'=>['executed'=>false,'mutated'=>false,'committed'=>false],
            'executed'=>false,'do_not_repeat_mutation'=>true,'readback_required_before_retry'=>true,
            'human_action'=>['required'=>true,'prompt'=>
                'Autorizzi una verifica di sola lettura dello stato del gateway, della quota e dei permessi? Nessun job, backup o file sara eliminato automaticamente.'],
            'next_action'=>['tool'=>'prstudio_recover',
                'arguments'=>['operation'=>'gateway.capacity.inspect','read_only'=>true],
                'instruction'=>'Verificare lo storage e chiedere consenso esplicito prima di riparazioni. Non ripetere una mutazione incerta.']];
    }
    if(empty($record['job_id']))return $record;
    rpsg_telemetry('job.submit',['job_id'=>$record['job_id']??'','status'=>$record['status']??'','deduplicated'=>!empty($record['deduplicated']),'resource_count'=>count($resources),'site_calls'=>0]);
    if (empty($record['deduplicated']) || in_array((string)($record['status']??''),['queued','waiting'],true)) { rpsg_dispatch_worker($state,(string)$record['job_id']); }
    return rpsg_job_view($record);
}

function rpsg_get_job(string $jobId): ?array {
    $job = rpsg_with_state(static fn(array &$s) => is_array($s['jobs'][$jobId]??null) ? $s['jobs'][$jobId] : null, false);
    if (is_array($job)) return $job;
    $state = rpsg_state();
    $archived = rpsg_receipt_by_id($state, rpsg_state_dir(), $jobId);
    return is_array($archived) ? $archived : null;
}

function rpsg_consume_terminal_job(string $jobId): void {
    rpsg_with_state(static function(array &$s) use($jobId) {
        $job=is_array($s['jobs'][$jobId]??null)?$s['jobs'][$jobId]:null;if(!$job)return false;
        if(!in_array((string)($job['status']??''),['completed','failed','cancelled','dead_letter','execution_result_unverified'],true))return false;
        // Consumption is not cancellation of an in-flight worker.
        foreach (['leases','resource_locks'] as $bucket) {
            foreach ((array)$s[$bucket] as $row) {
                if (is_array($row) && ($row['job_id'] ?? '') === $jobId
                    && (int)($row['expires_at'] ?? 0) > time()) return false;
            }
        }
        $job['delivered_at']=time();$job['updated_at']=time();
        foreach(['args','request','response','checkpoint','steps','observations'] as $field)unset($job[$field]);
        $s['jobs'][$jobId]=$job;
        foreach((array)$s['effects'] as $eid=>$effect){if(is_array($effect)&&($effect['job_id']??'')===$jobId)unset($s['effects'][$eid]);}
        foreach((array)$s['resource_locks'] as $rid=>$lock){if(is_array($lock)&&($lock['job_id']??'')===$jobId)unset($s['resource_locks'][$rid]);}
        foreach((array)$s['leases'] as $lid=>$lease){if(is_array($lease)&&($lease['job_id']??'')===$jobId)unset($s['leases'][$lid]);}
        return true;
    },true);
}

function rpsg_cancel_job(string $jobId): array {
    $job = rpsg_with_state(static function(array &$s) use ($jobId) {
        if (!is_array($s['jobs'][$jobId]??null)) { return null; } $job=$s['jobs'][$jobId];
        if (!rpsg_job_terminal((string)($job['status']??''))) { $job['status']='cancelled'; $job['updated_at']=time(); $job['next_action']=null; $s['jobs'][$jobId]=$job; }
        return $job;
    }, true);
    if(!is_array($job)){
        $archived=rpsg_get_job($jobId);
        if(is_array($archived))return rpsg_job_view($archived);
    }
    return is_array($job) ? rpsg_job_view($job) : ['ok'=>false,'error'=>'job_not_found','job_id'=>$jobId,'terminal'=>true];
}

/** Reserve a backend slot, or return the earliest Unix time to try again. */
function rpsg_backend_retry_at(): int {
    $now=time(); $bucket=intdiv($now,60);
    $ok=rpsg_with_state(static function(array &$s) use($bucket) {
        $b=is_array($s['backend_budget']['wordpress']??null)?$s['backend_budget']['wordpress']:['bucket'=>$bucket,'count'=>0];
        if((int)($b['bucket']??-1)!==$bucket){$b=['bucket'=>$bucket,'count'=>0];}
        if((int)$b['count']>=12){$s['backend_budget']['wordpress']=$b;return false;}
        $b['count']=(int)$b['count']+1;$s['backend_budget']['wordpress']=$b;return true;
    },true);
    if ($ok === true) return 0;
    return $ok === false ? ($bucket + 1) * 60 : $now + 5;
}

function rpsg_circuit_allow(): bool {
    $now=time();
    $ok=rpsg_with_state(static function(array &$s) use($now) {
        $c=is_array($s['circuit_state']??null)?$s['circuit_state']:['state'=>'CLOSED','failures'=>0,'opened_until'=>0,'probe_in_flight'=>false];
        if(($c['state']??'CLOSED')==='OPEN'){
            if((int)($c['opened_until']??0)>$now){$s['circuit_state']=$c;return false;}
            $c['state']='HALF_OPEN';$c['probe_in_flight']=false;
        }
        if(($c['state']??'')==='HALF_OPEN'){
            if(!empty($c['probe_in_flight'])){$s['circuit_state']=$c;return false;}
            $c['probe_in_flight']=true;$s['circuit_state']=$c;return true;
        }
        $s['circuit_state']=$c;return true;
    },true);
    return $ok===true;
}

function rpsg_circuit_record(bool $success): void {
    rpsg_with_state(static function(array &$s) use($success) {
        $c=is_array($s['circuit_state']??null)?$s['circuit_state']:['state'=>'CLOSED','failures'=>0,'opened_until'=>0,'probe_in_flight'=>false];
        if($success){$c=['state'=>'CLOSED','failures'=>0,'opened_until'=>0,'probe_in_flight'=>false,'updated_at'=>time()];}
        else{$c['failures']=(int)($c['failures']??0)+1;$c['probe_in_flight']=false;if(($c['state']??'')==='HALF_OPEN'||$c['failures']>=3){$c['state']='OPEN';$c['opened_until']=time()+60;}else{$c['state']='CLOSED';}$c['updated_at']=time();}
        $s['circuit_state']=$c;return true;
    },true);
    rpsg_telemetry('circuit.breaker',['state'=>$success?'CLOSED':'failure']);
}

function rpsg_acquire_job_lease(string $jobId): ?array {
    $claimed = rpsg_with_state(static function (array &$s) use ($jobId) {
        $job = $s['jobs'][$jobId] ?? null;
        $now = time();
        if (!is_array($job) || rpsg_job_terminal((string)($job['status'] ?? ''))
            || (int)($job['not_before'] ?? 0) > $now) {
            return null;
        }
        $effect = (string)($job['effect'] ?? 'write');
        $kind = (string)($job['kind'] ?? 'normal');
        $resources = (array)($job['resources'] ?? []);
        $reads = 0;
        foreach ($s['leases'] as $key => $lease) {
            if (!is_array($lease) || (int)($lease['expires_at'] ?? 0) <= $now) {
                unset($s['leases'][$key]);
                continue;
            }
            if (($lease['job_id'] ?? '') === $jobId) return null;
            if (str_starts_with((string)$key, 'read:')) ++$reads;
        }
        foreach ($s['resource_locks'] as $key => $lock) {
            if (!is_array($lock) || (int)($lock['expires_at'] ?? 0) <= $now) {
                unset($s['resource_locks'][$key]);
            }
        }
        if ($effect === 'read') {
            if ($reads >= 3) return null;
        } elseif (isset($s['leases']['write']) || ($kind === 'recovery' && isset($s['leases']['recovery']))) {
            return null;
        }
        foreach ($resources as $resource) {
            if (isset($s['resource_locks'][(string)$resource])) return null;
        }
        $leaseToken = rpsg_id(16);
        $lease = ['job_id'=>$jobId, 'expires_at'=>$now+900, 'effect'=>$effect, 'lease_token'=>$leaseToken];
        if ($effect === 'read') {
            $s['leases']['read:'.$jobId] = $lease;
        } else {
            $s['leases']['write'] = $lease;
            if ($kind === 'recovery') $s['leases']['recovery'] = $lease;
        }
        foreach ($resources as $resource) {
            $s['resource_locks'][(string)$resource] = ['job_id'=>$jobId, 'expires_at'=>$lease['expires_at'], 'lease_token'=>$leaseToken];
        }
        $job['_worker_lease_token'] = $leaseToken;
        return $job;
    }, true);
    return is_array($claimed) ? $claimed : null;
}

/** A lease identifies an acquisition, not just a job. Never expose its token on the wire. */
function rpsg_lease_row_matches($row, string $jobId, string $token, bool $live = true): bool {
    return $token !== '' && is_array($row) && ($row['job_id'] ?? '') === $jobId
        && is_string($row['lease_token'] ?? null) && hash_equals($row['lease_token'], $token)
        && (!$live || (int)($row['expires_at'] ?? 0) > time());
}

function rpsg_worker_has_lease(array $s, string $jobId, string $token): bool {
    $job = $s['jobs'][$jobId] ?? null;
    if (!is_array($job) || rpsg_job_terminal((string)($job['status'] ?? ''))) return false;
    $key = ($job['effect'] ?? 'write') === 'read' ? 'read:' . $jobId : 'write';
    if (!rpsg_lease_row_matches($s['leases'][$key] ?? null, $jobId, $token)) return false;
    if ($key === 'write' && ($job['kind'] ?? '') === 'recovery'
        && !rpsg_lease_row_matches($s['leases']['recovery'] ?? null, $jobId, $token)) return false;
    foreach ((array)($job['resources'] ?? []) as $resource) {
        if (!rpsg_lease_row_matches($s['resource_locks'][(string)$resource] ?? null, $jobId, $token)) return false;
    }
    return true;
}

function rpsg_release_job_lease(string $jobId, string $leaseToken): void {
    rpsg_with_state(static function(array &$s) use($jobId,$leaseToken) {
        foreach (['leases','resource_locks'] as $bucket) {
            foreach ((array)$s[$bucket] as $key=>$row) {
                if (rpsg_lease_row_matches($row,$jobId,$leaseToken,false)) unset($s[$bucket][$key]);
            }
        }
        return true;
    },true);
}

function rpsg_update_job(string $jobId, array $patch, ?string $leaseToken = null): ?array {
    $job = rpsg_with_state(static function(array &$s) use($jobId,$patch,$leaseToken) {
        if (!is_array($s['jobs'][$jobId] ?? null)) return null;
        if ($leaseToken !== null && !rpsg_worker_has_lease($s,$jobId,$leaseToken)) return null;
        $job = $s['jobs'][$jobId];
        if (rpsg_job_terminal((string)($job['status'] ?? '')) && isset($patch['status']) && $patch['status'] !== $job['status']) return $job;
        foreach ($patch as $k=>$v) $job[$k] = $v;
        $job['updated_at'] = time();
        $s['jobs'][$jobId] = $job;
        return $job;
    },true);
    return is_array($job) ? $job : null;
}

function rpsg_effect_state(string $effectId,string $state,array $extra,string $jobId,string $leaseToken): bool {
    if ($effectId === '') return true;
    $ok = rpsg_with_state(static function(array &$s) use($effectId,$state,$extra,$jobId,$leaseToken) {
        if (!rpsg_worker_has_lease($s,$jobId,$leaseToken) || ($s['jobs'][$jobId]['effect_id'] ?? '') !== $effectId) return false;
        $e = is_array($s['effects'][$effectId] ?? null) ? $s['effects'][$effectId] : ['effect_id'=>$effectId,'job_id'=>$jobId];
        if (($e['job_id'] ?? $jobId) !== $jobId) return false;
        $e['state']=$state;
        $e['updated_at']=time();
        foreach ($extra as $k=>$v) $e[$k]=$v;
        $s['effects'][$effectId]=$e;
        return true;
    },true);
    if ($ok === true) rpsg_telemetry('effect.transition',['effect_id'=>$effectId,'state'=>$state]);
    return $ok === true;
}

function rpsg_worker_signature(array $state,string $jobId,int $ts): string { return rpsg_hash($state,'worker:' . $jobId . ':' . $ts); }

function rpsg_dispatch_worker(array $state,string $jobId): bool {
    $url=rpsg_self_url($state);$parts=parse_url($url);if(!is_array($parts)||empty($parts['host'])){return false;}
    $ts=time();$sig=rpsg_worker_signature($state,$jobId,$ts);$scheme=strtolower((string)($parts['scheme']??'https'));$host=(string)$parts['host'];$port=(int)($parts['port']??($scheme==='https'?443:80));$path=(string)($parts['path']??'/');
    $query=(string)($parts['query']??'');$worker=http_build_query(['worker'=>$jobId,'ts'=>$ts,'sig'=>$sig],'','&',PHP_QUERY_RFC3986);$path.=( $query!==''?'?'.$query.'&':'?').$worker;
    $target=($scheme==='https'?'ssl://':'').$host;$errno=0;$errstr='';$fp=@fsockopen($target,$port,$errno,$errstr,1.0);if(!is_resource($fp)){return false;}
    stream_set_timeout($fp,1);$request="GET {$path} HTTP/1.1\r\nHost: {$host}\r\nConnection: Close\r\nUser-Agent: RpSuite-Durable-Worker/" . RPSG_VERSION . "\r\n\r\n";@fwrite($fp,$request);@fflush($fp);@fclose($fp);
    rpsg_update_job($jobId,['dispatch_count'=>(int)((rpsg_get_job($jobId)['dispatch_count']??0)+1)]);return true;
}

function rpsg_legacy_job_reader($next) {
    if (!is_array($next) || ($next['tool'] ?? '') !== 'prstudio_job_get') return $next;
    $jobId = $next['arguments']['job_id'] ?? null;
    if (!is_string($jobId) || !preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/D', $jobId)) {
        return $next; // The normal continuation validator rejects invalid legacy readers.
    }
    return ['tool'=>'prstudio_job', 'arguments'=>['job_id'=>$jobId]];
}

function rpsg_job_backend_step(array $job): ?array {
    $next = rpsg_legacy_job_reader($job['next_action'] ?? null);
    $calls = $job['site_calls'] ?? null;
    $selfPoll = ($next['tool'] ?? '') === 'prstudio_job'
        && ($next['arguments']['job_id'] ?? '') === ($job['job_id'] ?? null);
    // Older jobs used their own public poll as a marker before the first dispatch.
    if ($next === null || $selfPoll) {
        $first = $calls === 0;
        $retryRead = $next === null && ($job['effect'] ?? 'write') === 'read';
        if (($first || $retryRead) && is_array($job['args'] ?? null) && $job['args']) {
            return ['tool'=>'prstudio_command', 'arguments'=>$job['args']];
        }
        return null;
    }
    if (!is_array($next) || !in_array($next['tool'] ?? '', ['prstudio_command','prstudio_job','prstudio_recover'], true)
        || !is_array($next['arguments'] ?? null) || !$next['arguments']
        || ($next['tool'] === 'prstudio_job' && trim((string)($next['arguments']['job_id'] ?? '')) === '')) {
        return null;
    }
    return $next;
}

function rpsg_result_readback_action(array $result): ?array {
    $data = $result['data'] ?? null;
    $page = is_array($data) && true === ($data['readback_only'] ?? false) ? $data : ($result['result'] ?? null);
    if (!is_array($page) || true !== ($page['readback_only'] ?? false) || true !== ($page['has_more'] ?? false)
        || 'json_utf8' !== ($page['encoding'] ?? null) || !is_string($page['json_page'] ?? null)
        || !preg_match('/^rb_[a-f0-9]{32}$/D', (string)($page['result_ref'] ?? ''))
        || !is_int($page['offset'] ?? null) || $page['offset'] < 0 || !is_int($page['next_offset'] ?? null)
        || $page['next_offset'] <= $page['offset'] || $page['next_offset'] !== $page['offset'] + strlen($page['json_page'])
        || !is_int($page['total_bytes'] ?? null) || $page['next_offset'] >= $page['total_bytes']) return null;
    return ['tool'=>'prstudio_command','arguments'=>['entity'=>'result','operation'=>'read','read_only'=>true,
        'args'=>['result_ref'=>$page['result_ref'],'offset'=>$page['next_offset']]]];
}

function rpsg_retry_delay(array $response): int {
    $value = trim((string)($response['retry_after'] ?? ''));
    $isSeconds = preg_match('/\A[0-9]+\z/', $value) === 1;
    $date = $value === '' || $isSeconds ? false : strtotime($value);
    $seconds = $isSeconds ? (int)$value : ($date === false ? 5 : $date - time());
    return max(1, min(300, $seconds));
}

function rpsg_run_worker(array $state,string $jobId): array {
    ignore_user_abort(true);
    @set_time_limit(0);
    $job = rpsg_acquire_job_lease($jobId);
    if ($job === null) {
        $current = rpsg_get_job($jobId);
        return $current ? rpsg_job_view($current) : ['ok'=>false,'error'=>'job_not_found'];
    }
    $leaseToken = (string)$job['_worker_lease_token'];
    unset($job['_worker_lease_token']);
    $effectId = (string)($job['effect_id'] ?? '');
    $assertLease = static function() use($jobId,$leaseToken): void {
        if (rpsg_with_state(static fn(array &$s) => rpsg_worker_has_lease($s,$jobId,$leaseToken),false) !== true) throw new RpsgWorkerLeaseLost();
    };
    $update = static function(array $patch) use($jobId,$leaseToken): array {
        $current = rpsg_update_job($jobId,$patch,$leaseToken);
        if (!is_array($current)) throw new RpsgWorkerLeaseLost();
        return $current;
    };
    $mark = static function(string $state,array $extra=[]) use($effectId,$jobId,$leaseToken): void {
        if (!rpsg_effect_state($effectId,$state,$extra,$jobId,$leaseToken)) throw new RpsgWorkerLeaseLost();
    };
    try {
        // Never resume an old queued action under an ambiguous common owner.
        // Preserve the receipt and require independent reconciliation.
        if (hash_equals((string)($job['principal_hash'] ?? ''),hash('sha256','legacy-migrated'))) {
            if ($effectId !== '') $mark('UNKNOWN',['reason'=>'legacy_owner_unverified']);
            return rpsg_job_view($update([
                'status'=>'execution_result_unverified','error'=>['class'=>'legacy_owner_unverified','readback_required'=>true],
                'next_action'=>null,'poll_after_ms'=>0,
            ]) ?? $job);
        }
        $nextAction = rpsg_job_backend_step($job);
        $effect = $effectId === '' ? null : rpsg_with_state(static fn(array &$s) => $s['effects'][$effectId] ?? null, false);
        $safeRepeat = $nextAction !== null && (($job['effect'] ?? 'write') === 'read'
            || $nextAction['tool'] === 'prstudio_job'
            || ($nextAction['tool'] === 'prstudio_command' && true === ($nextAction['arguments']['read_only'] ?? false)));
        $uncertain = !$safeRepeat && ($job['effect'] ?? 'write') !== 'read'
            && (($job['status'] ?? '') === 'running' || ($effect['state'] ?? '') === 'UNKNOWN');
        if ($nextAction === null || $uncertain) {
            $reason = $uncertain ? 'dispatch_effect_unknown' : 'missing_or_invalid_upstream_continuation';
            if ($effectId !== '') $mark('UNKNOWN', ['reason'=>$reason]);
            return rpsg_job_view($update([
                'status'=>'execution_result_unverified', 'error'=>['class'=>$reason,'readback_required'=>true],
                'next_action'=>null, 'poll_after_ms'=>0,
            ]) ?? $job);
        }
        // Reserve backend budget before claiming a half-open circuit probe.
        $retry_at = rpsg_backend_retry_at();
        if ($retry_at !== 0) {
            return rpsg_job_view($update([
                'status'=>'waiting', 'not_before'=>$retry_at, 'poll_after_ms'=>max(500, ($retry_at - time()) * 1000),
                'error'=>['class'=>'backend_budget_exhausted','retryable'=>true,'retry_at'=>$retry_at],
            ]) ?? $job);
        }
        if(!rpsg_circuit_allow()){return rpsg_job_view($update(['status'=>'waiting','not_before'=>time()+60,'poll_after_ms'=>60000,'error'=>['class'=>'wordpress_circuit_open']])??$job);}
        $upstreamTool = $nextAction['tool'];
        $args = $nextAction['arguments'];
        // Only operational command continuations receive effect/idempotency metadata.
        // Lifecycle reads must remain schema-clean and must never re-submit the
        // original command merely because their continuation has no `objective`.
        if($upstreamTool==='prstudio_command'){
            // A read-only durable job cannot become a write through a continuation.
            if(($job['effect']??'write')==='read')$args['read_only']=true;
            $stepIdentity=trim((string)($nextAction['workstream_id']??$args['facet']??''));
            $idempotencyBase=$effectId!==''?$effectId:(string)($job['fingerprint']??'');
            $args['idempotency_key']=$stepIdentity!==''?('step_'.substr(hash('sha256',$idempotencyBase.'|'.$stepIdentity),0,32)):$idempotencyBase;
            $args['correlation_id']=(string)($job['correlation_id']??'');
            $args['request_id']='job:' . $jobId . ($stepIdentity!==''?(':'.$stepIdentity):'');
        }
        $rpc=['jsonrpc'=>'2.0','id'=>'worker-'.$jobId,'method'=>'tools/call','params'=>['name'=>$upstreamTool,'arguments'=>$args]];$body=json_encode($rpc,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        $siteCalls = (int)($job['site_calls'] ?? 0) + 1;
        $dispatch = $update(['status'=>'running','site_calls'=>$siteCalls]);
        if ($dispatch === null || ($dispatch['status'] ?? '') !== 'running' || ($dispatch['site_calls'] ?? null) !== $siteCalls) {
            return rpsg_job_view($dispatch ?? $job);
        }
        if ($effectId !== '') $mark('SENT');
        $assertLease();
        $ownerBinding=trim((string)($job['owner_binding']??''));
        $started=microtime(true);$resp=rpsg_proxy($state,is_string($body)?$body:'{}','2025-11-25',null,$ownerBinding);$duration=(int)round((microtime(true)-$started)*1000);$decoded=json_decode((string)($resp['body']??''),true);
        $assertLease();
        $success=$resp['ok']&&(int)$resp['status']>=200&&(int)$resp['status']<300&&is_array($decoded)&&!isset($decoded['error']);rpsg_circuit_record($success||((int)$resp['status']>=400&&(int)$resp['status']<500));
        rpsg_telemetry('wordpress.backend',['job_id'=>$jobId,'duration_ms'=>$duration,'status'=>(int)$resp['status'],'backend'=>'wordpress']);
        if($success){
            $structured=rpsg_rpc_structured_result($decoded);
            $readback = rpsg_result_readback_action($structured);
            if ($readback === null && rpsg_result_is_nonterminal($structured)) {
                // HTTP success is transport success, not proof that the objective is finished.
                // Keep the durable job alive while WordPress/Browser/Local reports continuation,
                // context-only preflight or any explicit non-terminal state.
                $poll=max(500,min(60000,(int)($structured['poll_after_ms']??2000)));
                $next=rpsg_legacy_job_reader(is_array($structured['next_action']??null)?$structured['next_action']:null);
                $nextTool=is_array($next)?(string)($next['tool']??''):'';
                $nextArgs=is_array($next)?($next['arguments']??null):null;
                if(!in_array($nextTool,['prstudio_command','prstudio_job','prstudio_recover'],true)||!is_array($nextArgs)
                    ||($nextTool==='prstudio_job'&&(trim((string)($nextArgs['job_id']??''))===''||hash_equals($jobId,trim((string)($nextArgs['job_id']??'')))))){
                    if($effectId!=='')$mark('UNKNOWN',['reason'=>'missing_or_invalid_upstream_continuation']);
                    return rpsg_job_view($update(['status'=>'execution_result_unverified','result'=>$structured,'error'=>['class'=>'missing_or_invalid_upstream_continuation','readback_required'=>$effectId!==''],'next_action'=>null,'poll_after_ms'=>0])??$job);
                }
                $structured['next_action'] = $next;
                $waiting=$update([
                    'status'=>'waiting','result'=>$structured,'error'=>null,'not_before'=>time()+max(1,(int)ceil($poll/1000)),
                    'next_action'=>$next,'poll_after_ms'=>$poll,
                ]);
                return rpsg_job_view($waiting??$job);
            }
            $outcome=rpsg_worker_outcome($structured,($job['effect']??'write')!=='read');
            if($effectId!==''){$mark($outcome==='completed'?'COMMITTED':($outcome==='failed'?'FAILED':'UNKNOWN'));}
            if ($outcome === 'completed') {
                $saved = rpsg_with_state(static function(array &$s) use($jobId,$leaseToken,$decoded) {
                    if (!rpsg_worker_has_lease($s,$jobId,$leaseToken)) return false;
                    rpsg_store_job_image($jobId,$decoded);
                    return true;
                },false);
                if ($saved !== true) throw new RpsgWorkerLeaseLost();
            }
            $done=$update(['status'=>$outcome,'result'=>$structured,'error'=>$outcome==='completed'?null:['class'=>$outcome,'readback_required'=>$outcome==='execution_result_unverified'],'next_action'=>null,'poll_after_ms'=>0]);return rpsg_job_view($done??$job);
        }
        $http = (int)($resp['status'] ?? 0);
        $transient = in_array($http, [0,408,425,429], true) || $http >= 500
            || ($http >= 200 && $http < 300 && !is_array($decoded));
        if ($transient && $safeRepeat) {
            // Repeat only the existing read step. Retain the last receipt and
            // the exact original child handle even if WordPress is unavailable.
            $delay = rpsg_retry_delay($resp);
            $retry = $update(['status'=>'waiting','not_before'=>time()+$delay,'poll_after_ms'=>$delay*1000,
                'error'=>['code'=>'wordpress_status_temporarily_unavailable','http_status'=>$http,'retryable'=>true]]);
            return rpsg_job_view($retry ?? $job);
        }
        if ($transient && $effectId !== '') {
            $mark('UNKNOWN', ['reason'=>'response_lost_or_backend_failure']);
            $unverified = $update(['status'=>'execution_result_unverified','next_action'=>null,'poll_after_ms'=>0,
                'error'=>['code'=>'wordpress_dispatch_outcome_unknown','http_status'=>$http,'readback_required'=>true]]);
            return rpsg_job_view($unverified ?? $job);
        }
        if((int)$resp['status']>=400&&(int)$resp['status']<500&&is_array($decoded)){if($effectId!==''){$mark('FAILED');}$failed=$update(['status'=>'failed','error'=>['class'=>'wordpress_application_error','http_status'=>(int)$resp['status'],'rpc'=>$decoded],'next_action'=>null]);return rpsg_job_view($failed??$job);}
        if($effectId!==''){$mark('UNKNOWN',['reason'=>'response_lost_or_backend_failure']);}
        $recovery=rpsg_recovery($state,$args,$resp);
        if(!empty($recovery['ok'])&&(($recovery['effect']??'')!==''||($recovery['status']??'')==='read_only_guarded')){$status='completed';$result=$recovery;$error=null;}else{$status='waiting';$result=null;$error=['class'=>'wordpress_unavailable','http_status'=>(int)($resp['status']??0),'message'=>'Backend response unavailable; mutation is not retried while effect state is UNKNOWN.'];}
        $updated=$update(['status'=>$status,'result'=>$result,'error'=>$error,'not_before'=>time()+60,'poll_after_ms'=>60000,'next_action'=>$status==='completed'?null:($job['next_action']??null)]);return rpsg_job_view($updated??$job);
    } catch (RpsgWorkerLeaseLost $lost) {
        // A successor (or a cancellation) owns the durable truth now. Do not
        // overwrite its receipt or repeat the remote request.
        return rpsg_job_view(rpsg_get_job($jobId) ?? $job);
    } finally { rpsg_release_job_lease($jobId,$leaseToken); }
}

function rpsg_handle_worker(array $state): never {
    $jobId=trim((string)($_GET['worker']??''));$ts=(int)($_GET['ts']??0);$sig=strtolower(trim((string)($_GET['sig']??'')));
    if(!preg_match('/^job_[a-f0-9]{24}$/',$jobId)||abs(time()-$ts)>60||!preg_match('/^[a-f0-9]{64}$/',$sig)||!hash_equals(rpsg_worker_signature($state,$jobId,$ts),$sig)){rpsg_fail('worker_auth_invalid','Worker signature non valida.',403);}
    $result=rpsg_run_worker($state,$jobId);rpsg_json($result,200);
}

function rpsg_handle_mcp(array $state): never {
    if (!rpsg_origin_allowed()) { rpsg_json(rpsg_rpc_error(null, -32001, 'Origin non consentita.'), 403); }
    rpsg_cors();
    $httpMethod = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $requestedProtocol = trim((string)($_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? ''));
    $supported = ['2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26'];
    $protocol = in_array($requestedProtocol, $supported, true) ? $requestedProtocol : '2025-06-18';
    $GLOBALS['rpsg_protocol'] = $protocol;
    if ($httpMethod === 'OPTIONS') { http_response_code(204); exit; }
    if ($requestedProtocol === '2026-07-28' && in_array($httpMethod, ['GET', 'DELETE'], true)) { header('Allow: POST'); rpsg_json(['error' => 'method_not_allowed'], 405); }
    if ($httpMethod === 'GET') {
        rpsg_authenticate($state, false);
        rpsg_json(['ok' => true, 'server' => 'RpSuite Standalone Gateway', 'version' => RPSG_VERSION, 'transport' => 'streamable_http_stateless', 'endpoint' => rpsg_self_url($state), 'supported_protocols' => $supported, 'wordpress_independent_ingress' => true]);
    }
    if ($httpMethod === 'DELETE') { rpsg_authenticate($state, false); http_response_code(204); exit; }
    if ($httpMethod !== 'POST') { rpsg_fail('method_not_allowed', 'Metodo non consentito.', 405); }
    $raw = file_get_contents('php://input'); if (!is_string($raw) || strlen($raw) > RPSG_MAX_BODY) { rpsg_fail('payload_too_large', 'Payload non valido o troppo grande.', 413); }
    $payload = json_decode($raw, true); if (!is_array($payload)) { rpsg_json(rpsg_rpc_error(null, -32700, 'Parse error'), 400); }
    $id = $payload['id'] ?? null; $method = (string)($payload['method'] ?? '');
    $preParams = is_array($payload['params'] ?? null) ? $payload['params'] : [];
    if ($requestedProtocol === '' && $method === 'initialize'
        && in_array($preParams['protocolVersion'] ?? null, array_slice($supported, 1), true)) {
        $protocol = $preParams['protocolVersion'];
        $GLOBALS['rpsg_protocol'] = $protocol;
    }
    $preTool = $method === 'tools/call' ? (string)($preParams['name'] ?? '') : '';
    $preArgs=(array)($preParams['arguments']??[]);
    $definition=$preTool !== '' ? rpsg_tool_definition($preTool) : [];
    $requiresWrite=$method==='tasks/cancel'||($method==='tools/call'&&rpsg_public_call_requires_write($preTool,$preArgs,$definition));
    $residentRoute=rpsg_resident_mode()&&$method==='tools/call'&&$definition
        ? rpsg_browser_mcp_route($preTool,$preArgs) : null;
    if ($residentRoute!==null) $requiresWrite=$residentRoute[1];
    $clientId = rpsg_authenticate($state, $requiresWrite);
    header('MCP-Protocol-Version: ' . $protocol);
    if ($requestedProtocol !== '' && !in_array($requestedProtocol, $supported, true)) { rpsg_json(rpsg_rpc_error($id, -32022, 'Unsupported protocol version', ['supported' => $supported, 'requested' => $requestedProtocol]), 400); }
    if (($preParams['_meta']['io.modelcontextprotocol/protocolVersion'] ?? null) === '2026-07-28'
        && $requestedProtocol !== '2026-07-28') {
        rpsg_json(rpsg_rpc_error($id, -32020, 'MCP-Protocol-Version header does not match request _meta protocolVersion.'), 400);
    }
    $modernError = rpsg_validate_modern_request($payload, $protocol);
    if (is_array($modernError)) { rpsg_json($modernError, 400); }
    if ($residentRoute!==null) {
        try {
            rpsg_json(rpsg_rpc_result($id,rpsg_browser_mcp_result($state,$clientId,$preTool,$preArgs,$residentRoute)));
        } catch (RpsgResidentBrowserError $error) {
            rpsg_json(rpsg_rpc_result($id,rpsg_tool_result(['ok'=>false,'terminal'=>true,'status'=>'rejected',
                'error'=>['code'=>$error->errorCode,'message'=>$error->getMessage()]],true)));
        }
    }
    if (rpsg_resident_mode()&&$method==='resources/read'&&is_string($preParams['uri']??null)
        &&preg_match('#^rpsuite://resident-evidence/([a-f0-9]{32})$#D',$preParams['uri'],$matched)) {
        $evidence=rpsg_browser_read_evidence($matched[1],rpsg_hash($state,'resident-browser-owner:'.$clientId));
        if (!$evidence) rpsg_json(rpsg_rpc_error($id,-32002,'Browser evidence expired or unavailable.'),404);
        rpsg_json(rpsg_rpc_result($id,['contents'=>[['uri'=>$preParams['uri'],'mimeType'=>$evidence['mime_type'],'blob'=>$evidence['data']]]]));
    }
    $requestMeta = is_array($preParams['_meta'] ?? null) ? $preParams['_meta'] : [];
    $clientCapabilities = is_array($requestMeta['io.modelcontextprotocol/clientCapabilities'] ?? null) ? $requestMeta['io.modelcontextprotocol/clientCapabilities'] : [];
    $extensions = is_array($clientCapabilities['extensions'] ?? null) ? $clientCapabilities['extensions'] : [];
    $tasksNegotiated = $protocol === '2026-07-28' && array_key_exists('io.modelcontextprotocol/tasks', $extensions);
    if ($method === 'server/discover' && $protocol === '2026-07-28') {
        rpsg_json(rpsg_rpc_result($id, [
            'supportedVersions' => $supported,
            'capabilities' => ['tools' => ['listChanged' => false], 'resources'=>['listChanged'=>false], 'prompts'=>['listChanged'=>false], 'extensions' => ['io.modelcontextprotocol/tasks' => new stdClass()]],
            'instructions' => (rpsg_resident_mode()?rpsg_browser_resident_instructions():PRSTUDIO_UC_MCP_HTTP::ORCHESTRATION) . 'ChatGPT selects structured operations and owns sequencing and independent readback. Run through prstudio_command. Retain original execution identities across polling and recover effects before retrying.',
            'ttlMs' => 300000, 'cacheScope' => 'private',
        ]));
    }
    if (in_array($method, ['tasks/get','tasks/update','tasks/cancel'], true)) {
        if ($protocol !== '2026-07-28') { rpsg_json(rpsg_rpc_error($id, -32601, 'Method not found'), 200); }
        if (!$tasksNegotiated) {
            rpsg_json(rpsg_rpc_error($id, -32021, 'Missing required client capability', [
                'requiredCapabilities' => ['extensions' => ['io.modelcontextprotocol/tasks' => new stdClass()]],
            ]), 400);
        }
        $taskId=trim((string)($preParams['taskId']??'')); if($taskId===''){rpsg_json(rpsg_rpc_error($id,-32602,'taskId must be a non-empty string'),400);}
        $job=rpsg_get_job($taskId); if(!$job){rpsg_json(rpsg_rpc_error($id,-32602,'Failed to retrieve task: Task not found'),200);}
        if(!rpsg_job_owned($job,$clientId)){rpsg_json(rpsg_rpc_error($id,-32001,'Task owner mismatch'),403);}
        if($method==='tasks/cancel'){rpsg_cancel_job($taskId);rpsg_json(rpsg_rpc_result($id,[]),200);}
        if ($method === 'tasks/update') {
            // Validate the required map without conflating JSON arrays and objects.
            // These jobs never issue inputRequests, so ignore non-outstanding keys.
            $wire = json_decode($raw);
            if (!(($wire->params->inputResponses ?? null) instanceof stdClass)) {
                rpsg_json(rpsg_rpc_error($id, -32602, 'inputResponses must be an object.'), 200);
            }
            rpsg_json(rpsg_rpc_result($id, []), 200);
        }
        if(in_array((string)($job['status']??''),['queued','waiting'],true)&&(int)($job['not_before']??0)<=time()){$progress=rpsg_run_worker($state,$taskId);$job=rpsg_get_job($taskId)??$job;}
        rpsg_json(rpsg_rpc_result($id,rpsg_task_result_from_job($job,true)),200);
    }
    if ($method === 'initialize') {
        if ($protocol === '2026-07-28') { rpsg_json(rpsg_rpc_error($id, -32601, 'initialize is not part of MCP 2026-07-28; use server/discover or call tools directly.'), 404); }
        rpsg_json(rpsg_rpc_result($id, ['protocolVersion' => $protocol, 'capabilities' => ['tools' => ['listChanged' => false], 'resources'=>['listChanged'=>false], 'prompts'=>['listChanged'=>false]], 'serverInfo' => ['name' => 'RpSuite Standalone Gateway', 'version' => RPSG_VERSION], 'instructions' => (rpsg_resident_mode()?rpsg_browser_resident_instructions():PRSTUDIO_UC_MCP_HTTP::ORCHESTRATION) . 'Retain original execution identities across polling and recover effects before retrying.']));
    }
    if ($method === 'notifications/initialized') { http_response_code(202); exit; }
    if ($method === 'prompts/list') {
        $prompts = PRSTUDIO_UC_MCP_HTTP::prompts_list($preParams, $protocol, $id);
        rpsg_json(isset($prompts['error']) ? $prompts : rpsg_rpc_result($id, $prompts['result']));
    }
    if ($method === 'prompts/get') { rpsg_json(rpsg_rpc_error($id, -32602, 'Unknown prompt.')); }
    // Dynamic browser evidence belongs to the authenticated WordPress task, never the static gateway.
    if ($method==='resources/read' && is_string($preParams['uri']??null) && preg_match('#^rpsuite://browser-evidence/[a-f0-9]{32}$#D',$preParams['uri'])) {
        $up=rpsg_proxy_lifecycle_to_wordpress($state,$raw,$protocol,$clientId);
        if(!empty($up['handled'])) rpsg_json(rpsg_decode_wire_response((string)$up['upstream']['body']),(int)$up['http_status']);
        rpsg_json(rpsg_rpc_error($id,-32000,'Browser evidence backend unavailable.'),503);
    }
    if (in_array($method, ['resources/list', 'resources/templates/list', 'resources/read'], true)) {
        $resource = PRSTUDIO_UC_MCP_HTTP::resource_response($method, $preParams, $protocol, $id);
        rpsg_json(isset($resource['error']) ? $resource : rpsg_rpc_result($id, $resource['result']));
    }
    if ($method === 'tools/list') {
        $listed=rpsg_resident_mode()?[]:rpsg_proxy_lifecycle_to_wordpress($state,$raw,$protocol,$clientId);
        $cacheHints = $protocol === '2026-07-28' ? ['ttlMs'=>0, 'cacheScope'=>'private'] : [];
        if(!empty($listed['handled'])) {
            $wire = rpsg_decode_wire_response((string)$listed['upstream']['body']);
            if ($cacheHints && ($wire['result'] ?? null) instanceof stdClass) {
                $wire['result'] = rpsg_rpc_result($id, array_replace((array)$wire['result'], $cacheHints))['result'];
            }
            rpsg_json($wire,(int)$listed['http_status']);
        }
        // Preserve MCP discovery and job recovery when WordPress is offline.
        // This is a local list only; backend capabilities remain unavailable
        // until independently confirmed by the WordPress executor.
        $fallback=rpsg_local_tool_list_fallback($preParams['cursor'] ?? '');
        if (isset($fallback['code'])) {
            $error_code = $fallback['status'] === 400 ? -32602 : -32000;
            rpsg_json(rpsg_rpc_error($id, $error_code, $fallback['message'], ['code'=>$fallback['code']]), $fallback['status']);
        }
        rpsg_json(rpsg_rpc_result($id,$fallback + $cacheHints),200);
    }
    if ($method === 'ping') { if ($protocol === '2026-07-28') { rpsg_json(rpsg_rpc_error($id, -32601, 'Method not found: ping'), 404); } rpsg_json(rpsg_rpc_result($id, [])); }
    if ($method !== 'tools/call') { rpsg_json(rpsg_rpc_error($id, -32601, 'Method not found'), $protocol === '2026-07-28' ? 404 : 200); }
    $params = is_array($payload['params'] ?? null) ? $payload['params'] : []; $name = (string)($params['name'] ?? '');
    if (!$definition || ($definition['name'] ?? null) !== $name) { rpsg_json(rpsg_rpc_error($id, -32602, 'Tool non consentito.'), 200); }
    $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
    if (rpsg_resident_mode()&&$name==='prstudio_command'&&rpsg_resident_wordpress_provider()===null) {
        rpsg_json(rpsg_rpc_result($id,rpsg_tool_result(['ok'=>false,'terminal'=>true,'status'=>'unavailable','executed'=>false,
            'error'=>['code'=>'wordpress_integration_not_configured','retryable'=>false]],true)));
    }
    if(in_array($name,['prstudio_capability_search','prstudio_capability_describe','prstudio_tool_manual','prstudio_workflow','prstudio_health'],true)){$up=rpsg_proxy_lifecycle_to_wordpress($state,$raw,$protocol,$clientId);if(!empty($up['handled']))rpsg_json(rpsg_decode_wire_response((string)$up['upstream']['body']),(int)$up['http_status']);rpsg_json(rpsg_rpc_result($id,rpsg_tool_result(['ok'=>false,'status'=>'technical_error','error'=>['code'=>'exact_tool_backend_unavailable'],'executed'=>false,'mutated'=>false],true)),503);}
    if ($name === 'prstudio_introspect') {
        $result = rpsg_local_registry_summary((string)($args['query'] ?? ''), (int)($args['limit'] ?? 40));
        rpsg_telemetry('discovery.local',['operation'=>'introspect','site_calls'=>0]);
        rpsg_json(rpsg_rpc_result($id, rpsg_tool_result($result, false)), 200);
    }
    if ($name === 'prstudio_job') {
        $jobId = trim((string)($args['job_id'] ?? ''));
        if (rpsg_is_work_handle($jobId) || ($jobId!==''&&!str_starts_with($jobId,'job_'))) {
            $lifecycle = rpsg_proxy_lifecycle_to_wordpress($state, $raw, $protocol, $clientId);
            if (!empty($lifecycle['handled'])) { rpsg_json(rpsg_decode_wire_response((string)$lifecycle['upstream']['body']), (int)$lifecycle['http_status']); }
            $upstream=(array)($lifecycle['upstream']??[]);
            $result=['ok'=>false,'error'=>'wordpress_work_state_unavailable','job_id'=>$jobId,'work_id'=>$jobId,'terminal'=>false,'site_calls'=>1,'upstream_http_status'=>(int)($upstream['status']??0),'upstream_error'=>(string)($upstream['error']??'')];
            rpsg_json(rpsg_rpc_result($id, rpsg_tool_result($result, true)), 200);
        }
        $job = $jobId !== '' ? rpsg_get_job($jobId) : null;
        if($job&&!rpsg_job_owned($job,$clientId)){rpsg_json(rpsg_rpc_result($id,rpsg_tool_result(['ok'=>false,'status'=>'technical_error','error'=>['code'=>'job_owner_mismatch'],'terminal'=>true],true)),403);}
        // The async wake uses a same-origin socket and some hosts block/absorb
        // self-loopback requests. Polling is therefore also a safe progress
        // trigger under the existing lease/idempotency/effect-ledger guards.
        if ($job && in_array((string)($job['status'] ?? ''), ['queued','waiting'], true) && (int)($job['not_before'] ?? 0) <= time()) {
            $progress = rpsg_run_worker($state, $jobId);
            $job = rpsg_get_job($jobId) ?? $job;
        }
        $result = $job ? rpsg_job_view($job) : ['ok'=>false,'error'=>'job_not_found','job_id'=>$jobId,'terminal'=>true,'site_calls'=>0];
        if($job&&!empty($result['terminal']))rpsg_consume_terminal_job($jobId);
        rpsg_json(rpsg_rpc_result($id, $job ? rpsg_job_tool_result($job, $result) : rpsg_tool_result($result, true)), 200);
    }
    if ($name === 'prstudio_cancel') {
        $jobId=trim((string)($args['job_id'] ?? ''));
        if (rpsg_is_work_handle($jobId) || ($jobId!==''&&!str_starts_with($jobId,'job_'))) {
            $lifecycle = rpsg_proxy_lifecycle_to_wordpress($state, $raw, $protocol, $clientId);
            if (!empty($lifecycle['handled'])) { rpsg_json(rpsg_decode_wire_response((string)$lifecycle['upstream']['body']), (int)$lifecycle['http_status']); }
            $upstream=(array)($lifecycle['upstream']??[]);
            $result=['ok'=>false,'error'=>'wordpress_work_cancel_unavailable','job_id'=>$jobId,'work_id'=>$jobId,'terminal'=>false,'site_calls'=>1,'upstream_http_status'=>(int)($upstream['status']??0),'upstream_error'=>(string)($upstream['error']??'')];
            rpsg_json(rpsg_rpc_result($id, rpsg_tool_result($result, true)), 200);
        }
        $owned=rpsg_get_job($jobId);if($owned&&!rpsg_job_owned($owned,$clientId)){rpsg_json(rpsg_rpc_result($id,rpsg_tool_result(['ok'=>false,'error'=>['code'=>'job_owner_mismatch'],'terminal'=>true],true)),403);}
        $result = rpsg_cancel_job($jobId);
        rpsg_json(rpsg_rpc_result($id, rpsg_tool_result($result, empty($result['ok']))), 200);
    }
    if ($name === 'prstudio_recover') {
        if (($args['operation']??'')==='gateway.capacity.inspect') {
            $capacity=rpsg_capacity_report(rpsg_state(),$clientId);
            rpsg_json(rpsg_rpc_result($id,rpsg_tool_result(['ok'=>true,'status'=>'inspection_complete',
                'terminal'=>true,'data'=>$capacity,'capacity'=>$capacity,
                'effect'=>['requested'=>'read','executed'=>true,'mutated'=>false,'committed'=>false]])),200);
        }
        $existing=rpsg_get_job((string)($args['job_id']??''));
        if ($existing) {
            if (!rpsg_job_owned($existing,$clientId)) {
                rpsg_json(rpsg_rpc_result($id,rpsg_tool_result(['ok'=>false,'error'=>['code'=>'job_owner_mismatch'],'terminal'=>true],true)),403);
            }
            rpsg_json(rpsg_rpc_result($id,rpsg_job_tool_result($existing,rpsg_job_view($existing))),200);
        }
        $lifecycle = rpsg_proxy_lifecycle_to_wordpress($state, $raw, $protocol, $clientId);
        if (!empty($lifecycle['handled'])) { rpsg_json(rpsg_decode_wire_response((string)$lifecycle['upstream']['body']), (int)$lifecycle['http_status']); }
        $upstream=(array)($lifecycle['upstream']??[]);
        $result = rpsg_recovery($state,$args,$upstream); rpsg_telemetry('recovery.local',['status'=>(string)($result['status']??($result['effect']??'done')),'site_calls'=>1]);
        rpsg_json(rpsg_rpc_result($id, rpsg_tool_result($result, empty($result['ok']))), 200);
    }
    if ($name === 'prstudio_submit' || $name === 'prstudio_command') {
        $operation = $args['operation'] ?? $args['intent'] ?? '';
        if ($name === 'prstudio_command' && empty($args['commands']) && !rpsg_simulation_requested($args)
            && in_array($operation, ['legacy.direct.prstudio-work-finalize','prstudio_work_finalize','work.finalize'], true)) {
            $up = rpsg_proxy_lifecycle_to_wordpress($state,$raw,$protocol,$clientId);
            if (!empty($up['handled'])) rpsg_json(rpsg_decode_wire_response((string)$up['upstream']['body']), (int)$up['http_status']);
            rpsg_json(rpsg_rpc_result($id, rpsg_tool_result(['ok'=>false,'status'=>'technical_error','executed'=>false,
                'error'=>['code'=>'wordpress_work_finalize_unavailable','retryable'=>true]],true)),503);
        }
        // An exact, separately authorized gateway recovery bypasses the full
        // durable-job queue without bypassing authentication or user consent.
        if($name==='prstudio_command' && ($args['operation']??'')==='gateway.capacity.repair') {
            $valid=($args['domain']??'')==='operations'
                && ($args['mode']??'')==='execute'
                && empty($args['read_only'])
                && is_array($args['args']??null);
            $out=$valid ? rpsg_capacity_repair($clientId,$args['args'])
                : ['ok'=>false,'status'=>'blocked','terminal'=>true,
                    'error'=>['code'=>'capacity_repair_exact_contract_required'],
                    'effect'=>['executed'=>false,'mutated'=>false,'committed'=>false]];
            rpsg_json(rpsg_rpc_result($id,rpsg_tool_result($out,empty($out['ok']))),200);
        }
        if(rpsg_simulation_requested($args)){$up=rpsg_proxy_lifecycle_to_wordpress($state,$raw,$protocol,$clientId);if(!empty($up['handled']))rpsg_json(rpsg_decode_wire_response((string)$up['upstream']['body']),(int)$up['http_status']);rpsg_json(rpsg_rpc_result($id,rpsg_tool_result(rpsg_preflight_unavailable_result($args),true)),503);}
        if ($name === 'prstudio_command' && rpsg_read_only_requested($args)) {
            // Never classify a healthy operational command as standalone recovery merely
            // because it is read-only. Narrative text never chooses dispatch or recovery. Direct WordPress
            // execution shares the exact same global backend budget and circuit breaker
            // as durable workers. If admission is denied, fall through to the durable
            // job lane; no WordPress request is emitted and no command is lost.
            $directUpstreamAttempted = false;
            if (rpsg_backend_retry_at() === 0 && rpsg_circuit_allow()) {
                $directUpstreamAttempted = true;
                $upstream = rpsg_proxy($state, $raw, $protocol, null, rpsg_owner_binding($state, $clientId));
                $decoded = json_decode((string)($upstream['body'] ?? ''), true);
                $transportSuccess = $upstream['ok'] && (int)$upstream['status'] >= 200 && (int)$upstream['status'] < 300 && is_array($decoded);
                $applicationAnswer = $upstream['ok'] && (int)$upstream['status'] >= 400 && (int)$upstream['status'] < 500 && is_array($decoded) && (isset($decoded['error']) || isset($decoded['result']));
                rpsg_circuit_record($transportSuccess || $applicationAnswer);
                if ($transportSuccess) {
                    rpsg_continuity_store($clientId, $args, rpsg_rpc_structured_result($decoded));
                    rpsg_json(rpsg_decode_wire_response((string)$upstream['body']), 200);
                }
                if ($applicationAnswer) {
                    rpsg_json(rpsg_decode_wire_response((string)$upstream['body']), (int)$upstream['status']);
                }
            }
            if ($directUpstreamAttempted) {
                // Only an actual unavailable/5xx attempted upstream enters recovery.
                $local = rpsg_recovery($state, $args, $upstream);
                if (rpsg_read_only_requested($args) || !empty($local['effect']) || !empty($local['logs'])) {
                    rpsg_continuity_store($clientId, $args, $local);
                    rpsg_json(rpsg_rpc_result($id, rpsg_tool_result($local, empty($local['ok']))), 200);
                }
            }
        }
        if($name==='prstudio_command' && rpsg_resume_request($args)){
            $continuity=rpsg_continuity_read($clientId);
            if(!empty($continuity['active'])){
                $resume=['ok'=>true,'status'=>'resumed_context','terminal'=>false,'continuation_required'=>true,'resumed_from_server_state'=>true,'cross_chat'=>true,'wordpress_available'=>false,'objective'=>(string)($continuity['objective']??''),'last_result'=>(array)($continuity['last_result']??[]),'next_action'=>['tool'=>'prstudio_command','instruction'=>'Resume from the compact active RpSuite continuation; do not restart discovery or substitute another WordPress provider.'],'continuity_note'=>'The ChatGPT conversation is not the source of truth; only compact active continuity is stored in the standalone gateway and durable history must be retained by the caller or authorized external storage.'];
                rpsg_json(rpsg_rpc_result($id,rpsg_tool_result($resume,false)),200);
            }
        }
        $result = rpsg_submit_job($state,$clientId,$args,'normal');
        $result['compatibility_tool'] = $name === 'prstudio_command';
        if($tasksNegotiated&&!empty($result['job_id'])){$job=rpsg_get_job((string)$result['job_id']);if($job&&!rpsg_job_terminal((string)($job['status']??''))){rpsg_json(rpsg_rpc_result($id,rpsg_task_result_from_job($job,false)),200);}}
        rpsg_json(rpsg_rpc_result($id, rpsg_tool_result($result, empty($result['ok']))), 200);
    }
    // Defensive fallback: no other public tool reaches the WordPress executor directly.
    $upstream = rpsg_proxy($state, $raw, $protocol, null, rpsg_owner_binding($state, $clientId));
    $decoded = json_decode((string)($upstream['body'] ?? ''), true);
    if ($upstream['ok'] && (int)$upstream['status'] >= 200 && (int)$upstream['status'] < 300 && is_array($decoded)) {
        rpsg_continuity_store($clientId, $args, rpsg_rpc_structured_result($decoded));
        rpsg_json(rpsg_decode_wire_response((string)$upstream['body']), 200);
    }
    // A valid JSON-RPC 4xx is an application/protocol answer, not a WordPress outage.
    if ($upstream['ok'] && (int)$upstream['status'] >= 400 && (int)$upstream['status'] < 500 && is_array($decoded) && (isset($decoded['error']) || isset($decoded['result']))) { rpsg_json(rpsg_decode_wire_response((string)$upstream['body']), (int)$upstream['status']); }
    if (rpsg_resume_request($args)) {
        $continuity = rpsg_continuity_read($clientId);
        if (!empty($continuity['active'])) {
            $resume = [
                'ok'=>true,'status'=>'resumed_context','terminal'=>false,'continuation_required'=>true,
                'resumed_from_server_state'=>true,'cross_chat'=>true,'wordpress_available'=>false,
                'objective'=>(string)($continuity['objective'] ?? ''),'last_result'=>(array)($continuity['last_result'] ?? []),
                'next_action'=>['tool'=>'prstudio_command','instruction'=>'Resume from the compact active RpSuite continuation when the required executor is available; do not restart discovery or substitute another WordPress provider.'],
                'continuity_note'=>'The ChatGPT conversation is not the source of truth; only compact active continuity is stored in the standalone gateway and durable history must be retained by the caller or authorized external storage.'
            ];
            rpsg_json(rpsg_rpc_result($id, rpsg_tool_result($resume, false)), 200);
        }
    }
    $recovery = rpsg_recovery($state, $args, $upstream);
    rpsg_continuity_store($clientId, $args, $recovery);
    rpsg_json(rpsg_rpc_result($id, rpsg_tool_result($recovery, empty($recovery['ok']))), 200);
}

$state = rpsg_state();
if (!$state) { rpsg_fail('gateway_not_provisioned', 'Initialize the RpConnector gateway before connecting a client.', 503); }
if (rpsg_resident_mode()) {
    $publicUrl=parse_url(rpsg_self_url($state));
    $testLoopback=getenv('RPSUITE_GATEWAY_TEST_LOOPBACK')==='1'
        &&($publicUrl['scheme']??'')==='http'&&($publicUrl['host']??'')==='127.0.0.1';
    if (($state['gateway_mode']??null)!=='resident'||(($publicUrl['scheme']??'')!=='https'&&!$testLoopback)) {
        rpsg_fail('resident_gateway_configuration_invalid','Require a provisioned HTTPS RpConnector gateway.',503);
    }
    if (isset($_GET['browser'])) {
        if (!is_string($_GET['browser'])) rpsg_fail('browser_route_missing','Unsupported browser device route.',404);
        rpsg_browser_device_request($state,$_GET['browser']);
    }
    if (($_GET['oauth']??null)==='authorize') rpsg_resident_authorize($state);
    $metadataPath = parse_url((string)($_SERVER['REQUEST_URI']??''),PHP_URL_PATH);
    if ($metadataPath==='/.well-known/oauth-authorization-server') rpsg_metadata($state,'authorization');
    if ($metadataPath==='/.well-known/oauth-protected-resource') rpsg_metadata($state,'protected');
}
if (trim((string)($_GET['worker'] ?? '')) !== '') { rpsg_handle_worker($state); }
// Reject forged Origin on every HTTP verb, including early OPTIONS preflight.
// A 204 without CORS headers is browser-blocked but still an incorrect API verdict.
if (!rpsg_origin_allowed()) { rpsg_json(rpsg_rpc_error(null, -32001, 'Origin non consentita.'), 403); }
rpsg_cors();
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'OPTIONS') { http_response_code(204); exit; }
$meta = trim((string)($_GET['meta'] ?? '')); if ($meta === 'protected' || $meta === 'authorization') { rpsg_metadata($state, $meta); }
$pair = trim((string)($_GET['pair'] ?? '')); if ($pair === '1') { rpsg_handle_pair($state); }
$oauth = trim((string)($_GET['oauth'] ?? '')); if ($oauth === 'register') { rpsg_register($state); } if ($oauth === 'token') { rpsg_token_endpoint($state); }
rpsg_handle_mcp($state);
