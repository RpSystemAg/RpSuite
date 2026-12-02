<?php
/**
 * RpSuite standalone gateway pre-compactor.
 *
 * Loaded by the generated front controller before the recovery microkernel and
 * by direct standalone-gateway requests. It never boots WordPress, never logs,
 * never changes MCP/OAuth semantics, and is fail-open. Its only job is to keep
 * gateway-state.php bounded before the main gateway has to parse it.
 */
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'gateway-job-receipts.php';

const RPSG_COMPACTOR_VERSION = '2.0.0';
const RPSG_COMPACTOR_MAX_INPUT_BYTES = 33554432; // accept/repair legacy state up to 32 MiB.
const RPSG_COMPACTOR_MAX_STATE_BYTES = 1048576;
const RPSG_COMPACTOR_MAX_OPERATIONAL_SCALAR_BYTES = 65536;
const RPSG_COMPACTOR_MIN_INTERVAL = 300;
const RPSG_COMPACTOR_SIZE_TRIGGER = 262144;

function rpsg_compactor_state_dir(): string {
    $wpContent = dirname(__DIR__, 3);
    $current = $wpContent . DIRECTORY_SEPARATOR . 'prstudio-unified-private';
    $legacy = $wpContent . DIRECTORY_SEPARATOR . 'rpsuite-private';
    if (!is_file($current . DIRECTORY_SEPARATOR . 'gateway-state.php') && is_file($legacy . DIRECTORY_SEPARATOR . 'gateway-state.php')) { return $legacy; }
    return $current;
}
function rpsg_compactor_state_path(): string { return rpsg_compactor_state_dir() . DIRECTORY_SEPARATOR . 'gateway-state.php'; }
function rpsg_compactor_lock_path(): string { return rpsg_compactor_state_dir() . DIRECTORY_SEPARATOR . 'gateway-state.lock'; }
function rpsg_compactor_scalar_text($value): string {
    return is_scalar($value) ? strtolower(trim((string)$value)) : '';
}
function rpsg_compactor_bound($value, int $depth = 0) {
    if ($depth > 8) { return '[DEPTH_LIMIT]'; }
    if (is_string($value)) {
        if (strlen($value) <= RPSG_COMPACTOR_MAX_OPERATIONAL_SCALAR_BYTES) return $value;
        $marker = '[TRUNCATED]';
        $end = RPSG_COMPACTOR_MAX_OPERATIONAL_SCALAR_BYTES - strlen($marker);
        while ((ord($value[$end]) & 0xC0) === 0x80) --$end;
        return substr($value, 0, $end) . $marker;
    }
    if (!is_array($value)) { return $value; }
    $out=[]; $n=0;
    foreach ($value as $key=>$item) {
        if ($n++ >= 128) { $out['_truncated_items']=true; break; }
        $out[$key]=rpsg_compactor_bound($item,$depth+1);
    }
    return $out;
}
function rpsg_compactor_compact(array $state): array {
    $allowed=[
        'schema','gateway_version','installation_id','secret','generation','created_at','updated_at','site_url','wp_root','wp_content_dir',
        'mcp_url','standalone_file_url','legacy_mcp_url','wordpress_token_url','pair_url','protected_resource_metadata_url',
        'authorization_server_metadata_url','resource_aliases','issuer','authorization_endpoint','documentation_url','clients','codes','tokens',
        'journal','continuity','pairing_generation','pairing_current_verifier','pairing_previous_verifier','pairing_expires_at',
        'previous_valid_until','pairing_rotated_at','session_verifiers','pair_attempts','jobs','effects','resource_locks','leases','telemetry',
        'backend_budget','storage_policy'
    ];
    $state=array_intersect_key($state,array_fill_keys($allowed,true));
    foreach (['clients','codes','tokens','journal','continuity','session_verifiers','resource_aliases','pair_attempts','jobs','effects','resource_locks','leases','telemetry','backend_budget'] as $key) {
        if (!is_array($state[$key] ?? null)) { $state[$key]=[]; }
    }
    $now=time();
    foreach ($state['codes'] as $k=>$row) { if (!is_array($row) || (int)($row['expires_at']??0) <= $now) unset($state['codes'][$k]); }
    foreach ($state['tokens'] as $k=>$row) {
        if (!is_array($row)) { unset($state['tokens'][$k]); continue; }
        $expiry=max((int)($row['expires_at']??0),(int)($row['refresh_expires_at']??0),(int)($row['access_exp']??0),(int)($row['refresh_exp']??0),(int)($row['successor_expires_at']??0));
        if ($expiry>0 && $expiry <= $now-300) unset($state['tokens'][$k]);
    }
    foreach ($state['continuity'] as $k=>$row) { if (!is_array($row) || (int)($row['updated_at']??0) < $now-3600) unset($state['continuity'][$k]); }
    foreach ($state['session_verifiers'] as $k=>$row) { if (!is_array($row) || (int)($row['updated_at']??0) < $now-3600) unset($state['session_verifiers'][$k]); }
    foreach (['resource_locks','leases'] as $bucket) {
        foreach ($state[$bucket] as $k=>$row) { if (!is_array($row) || (int)($row['expires_at']??$row['until']??0) < $now) unset($state[$bucket][$k]); }
    }
    foreach ($state['effects'] as $k=>$row) {
        if (!is_array($row)) { unset($state['effects'][$k]); continue; }
        $rawStatus=$row['state']??$row['status']??'';
        $status=rpsg_compactor_scalar_text($rawStatus);
        $updated=(int)($row['updated_at']??$row['created_at']??0);
        if (in_array($status,['completed','failed','cancelled','done'],true) && $updated < $now-300) unset($state['effects'][$k]);
    }
    $pending=[];
    foreach ($state['journal'] as $row) { if (is_array($row) && empty($row['restored_at']) && !empty($row['quarantine'])) $pending[]=$row; }
    $state['journal']=$pending ? [end($pending)] : [];
    foreach (['continuity','effects'] as $bucket) $state[$bucket]=rpsg_compactor_bound((array)$state[$bucket]);
    foreach ($state['jobs'] as $k=>$job) {
        if (!is_array($job)) { unset($state['jobs'][$k]); continue; }
        $status=rpsg_compactor_scalar_text($job['status']??'');
        $updated=(int)($job['updated_at']??$job['created_at']??0);
        if (in_array($status,['completed','failed','cancelled','dead_letter','execution_result_unverified'],true)) {
            // Terminal identity is retained; capacity rejects new work rather than allowing replay.
            $heavy=!empty($job['delivered_at'])?['args','request','response','checkpoint','steps','observations']:['request','response','checkpoint','steps','observations'];
            foreach ($heavy as $field) unset($job[$field]);
            $state['jobs'][$k]=$job;
        }
    }
    $caps=['clients'=>20,'codes'=>16,'journal'=>1,'continuity'=>4,'session_verifiers'=>8,'pair_attempts'=>8,'effects'=>8,'resource_locks'=>16,'leases'=>16,'backend_budget'=>4];
    foreach ($caps as $bucket=>$limit) {
        $rows=(array)$state[$bucket]; if (count($rows)<=$limit) continue;
        if (array_is_list($rows)) { $state[$bucket]=array_slice($rows,-$limit); continue; }
        uasort($rows,static function($a,$b){$ta=is_array($a)?(int)($a['updated_at']??$a['created_at']??$a['issued_at']??0):0;$tb=is_array($b)?(int)($b['updated_at']??$b['created_at']??$b['issued_at']??0):0;return $tb<=>$ta;});
        $state[$bucket]=array_slice($rows,0,$limit,true);
    }
    $state['telemetry']=[];
    $state['storage_policy']='connectivity_plus_active_continuations_only';
    return $state;
}
function rpsg_gateway_compact_once(): bool {
    static $ran=false;
    if ($ran) return true;
    $ran=true;
    $statePath=rpsg_compactor_state_path();
    if (!is_file($statePath) || !is_readable($statePath)) return true;
    $size=@filesize($statePath); $mtime=@filemtime($statePath);
    if (is_int($size) && $size > RPSG_COMPACTOR_MAX_INPUT_BYTES) return false;
    if (is_int($size) && $size <= RPSG_COMPACTOR_SIZE_TRIGGER && is_int($mtime) && $mtime >= time()-RPSG_COMPACTOR_MIN_INTERVAL) return true;
    $lock=@fopen(rpsg_compactor_lock_path(),'c+');
    if (!is_resource($lock)) return false;
    if (!@flock($lock,LOCK_EX|LOCK_NB)) { fclose($lock); return true; }
    $ok=true;
    try {
        clearstatcache(true,$statePath);
        $size=@filesize($statePath);
        if (is_int($size) && $size > RPSG_COMPACTOR_MAX_INPUT_BYTES) return false;
        $raw=@file_get_contents($statePath);
        $prefix="<?php http_response_code(404); exit; ?>\n";
        if (!is_string($raw) || !str_starts_with($raw,$prefix)) return false;
        $decoded=json_decode(substr($raw,strlen($prefix)),true);
        if (!is_array($decoded)) return false;
        $state=rpsg_compactor_compact($decoded);
        if (!rpsg_receipt_compact_jobs($state, rpsg_compactor_state_dir())) return false;
        $encoded=json_encode($state,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
        if (!is_string($encoded)) return false;
        if (strlen($encoded)>RPSG_COMPACTOR_MAX_STATE_BYTES) return false;
        $next=$prefix.$encoded."\n";
        if (hash_equals($raw,$next)) return true;
        $tmp=$statePath.'.compact.'.bin2hex(random_bytes(4));
        if (false===@file_put_contents($tmp,$next,LOCK_EX)) { @unlink($tmp); return false; }
        @chmod($tmp,0600);
        if (!@rename($tmp,$statePath)) { @unlink($tmp); return false; }
        @chmod($statePath,0600);
        return true;
    } catch (Throwable $e) { $ok=false; }
    finally { @flock($lock,LOCK_UN); fclose($lock); }
    return $ok;
}
