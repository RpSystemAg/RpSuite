<?php
/**
 * Standalone gateway immutable job receipt ledger (no WordPress dependency).
 *
 * A terminal job cannot be dropped from the bounded gateway state until both
 * durable lookup keys have been written, reread and authenticated. The two
 * files live in a PHP-guarded private area, not an HTTP-readable JSON file.
 * An incomplete archive leaves the original state untouched (fail closed).
 */
declare(strict_types=1);

const RPSG_RECEIPT_PREFIX = "<?php http_response_code(404); exit; ?>\n";
const RPSG_RECEIPT_MAX_BYTES = 1048576;

function rpsg_receipt_secret(array $state): string|false {
    $hex = (string)($state['secret'] ?? '');
    return preg_match('/^[a-f0-9]{64}$/D', $hex) ? hex2bin($hex) : false;
}

function rpsg_receipt_path(string $stateDir, string $kind, string $id, bool $create = false): string|false {
    $pattern = $kind === 'job' ? '/^job_[a-f0-9]{24}$/D' : ($kind === 'fingerprint' ? '/^[a-f0-9]{64}$/D' : '');
    if ($pattern === '' || !preg_match($pattern, $id)) return false;
    $root = $stateDir . '/gateway-job-receipts';
    $group = $root . '/' . ($kind === 'job' ? 'jobs' : 'fingerprints');
    $prefix = $kind === 'job' ? substr($id, 4, 2) : substr($id, 0, 2);
    $dir = $group . '/' . $prefix;
    if ($create) {
        foreach ([$root, $group, $dir] as $part) {
            if (is_link($part)) return false;
            if (!is_dir($part) && !@mkdir($part, 0700) && !is_dir($part)) return false;
            if (is_link($part) || !is_dir($part)) return false;
            @chmod($part, 0700);
        }
    } elseif (!is_dir($dir) || is_link($root) || is_link($group) || is_link($dir)) {
        return false;
    }
    return $dir . '/' . $id . '.php';
}

/** Atomic insert, never overwrite: exact duplicate is safe, conflict is fatal. */
function rpsg_receipt_insert(string $path, string $payload): bool {
    if (is_link($path)) return false;
    if (is_file($path)) {
        $current = @file_get_contents($path);
        return is_string($current) && hash_equals($current, $payload);
    }
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(8));
    $handle = @fopen($tmp, 'x+b');
    if (!is_resource($handle)) return false;
    @chmod($tmp, 0600);
    $offset = 0;
    $ok = true;
    $length = strlen($payload);
    while ($offset < $length) {
        $written = @fwrite($handle, substr($payload, $offset));
        if ($written === false || $written === 0) { $ok = false; break; }
        $offset += $written;
    }
    if (!@fflush($handle)) $ok = false;
    if ($ok && function_exists('fsync') && !@fsync($handle)) $ok = false;
    @fclose($handle);
    if (!$ok) { @unlink($tmp); return false; }
    // Exclusive link: a concurrent writer can never replace an existing receipt.
    $installed = @link($tmp, $path);
    @unlink($tmp);
    if (!$installed && !is_file($path)) return false;
    $readback = @file_get_contents($path);
    return is_string($readback) && hash_equals($payload, $readback);
}

function rpsg_receipt_envelope(array $state, array $job): array|false {
    $secret = rpsg_receipt_secret($state);
    $id = (string)($job['job_id'] ?? '');
    $fingerprint = (string)($job['fingerprint'] ?? '');
    if ($secret === false || !preg_match('/^job_[a-f0-9]{24}$/D', $id) ||
        !preg_match('/^[a-f0-9]{64}$/D', $fingerprint)) return false;
    $json = json_encode($job, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (!is_string($json) || strlen($json) > RPSG_RECEIPT_MAX_BYTES / 2) return false;
    return ['v'=>1, 'job'=>$job, 'seal'=>hash_hmac('sha256', $json, $secret)];
}

function rpsg_receipt_archive(array $state, array $job, string $stateDir): bool {
    try {
        $envelope = rpsg_receipt_envelope($state, $job);
        if ($envelope === false) return false;
        $id = (string)$job['job_id'];
        $fingerprint = (string)$job['fingerprint'];
        $jobPath = rpsg_receipt_path($stateDir, 'job', $id, true);
        $fingerPath = rpsg_receipt_path($stateDir, 'fingerprint', $fingerprint, true);
        if (!is_string($jobPath) || !is_string($fingerPath)) return false;
        $receipt = json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (!is_string($receipt)) return false;
        $index = json_encode(['v'=>1,'job_id'=>$id,'fingerprint'=>$fingerprint,
            'seal'=>hash_hmac('sha256', $id . '|' . $fingerprint, rpsg_receipt_secret($state))], JSON_THROW_ON_ERROR);
        if (!is_string($index)) return false;
        if (!rpsg_receipt_insert($jobPath, RPSG_RECEIPT_PREFIX . $receipt . "\n")) return false;
        if (!rpsg_receipt_insert($fingerPath, RPSG_RECEIPT_PREFIX . $index . "\n")) return false;
        // Readback verifies both persisted files and HMACs before state eviction.
        $read = rpsg_receipt_by_id($state, $stateDir, $id);
        $byFingerprint = rpsg_receipt_by_fingerprint($state, $stateDir, $fingerprint);
        return is_array($read) && is_array($byFingerprint) && $read === $byFingerprint;
    } catch (Throwable $e) { return false; }
}

function rpsg_receipt_json(string|false $path): array|false {
    if (!is_string($path) || !is_file($path) || is_link($path)) return false;
    $size = @filesize($path);
    if (!is_int($size) || $size > RPSG_RECEIPT_MAX_BYTES || $size < strlen(RPSG_RECEIPT_PREFIX)) return false;
    $raw = @file_get_contents($path);
    if (!is_string($raw) || !str_starts_with($raw, RPSG_RECEIPT_PREFIX)) return false;
    try { $data = json_decode(substr($raw, strlen(RPSG_RECEIPT_PREFIX)), true, 32, JSON_THROW_ON_ERROR); }
    catch (Throwable $e) { return false; }
    return is_array($data) ? $data : false;
}

function rpsg_receipt_by_id(array $state, string $stateDir, string $id): array|false {
    $secret = rpsg_receipt_secret($state);
    if ($secret === false) return false;
    $data = rpsg_receipt_json(rpsg_receipt_path($stateDir, 'job', $id));
    if (!is_array($data) || (int)($data['v'] ?? 0) !== 1 || !is_array($data['job'] ?? null)) return false;
    $job = $data['job'];
    if (!hash_equals($id, (string)($job['job_id'] ?? ''))) return false;
    $json = json_encode($job, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($json) || !hash_equals((string)($data['seal'] ?? ''), hash_hmac('sha256', $json, $secret))) return false;
    return $job;
}

function rpsg_receipt_by_fingerprint(array $state, string $stateDir, string $fingerprint): array|false {
    $secret = rpsg_receipt_secret($state);
    if ($secret === false) return false;
    $index = rpsg_receipt_json(rpsg_receipt_path($stateDir, 'fingerprint', $fingerprint));
    if (!is_array($index) || (int)($index['v'] ?? 0) !== 1) return false;
    $id = (string)($index['job_id'] ?? '');
    if (!hash_equals($fingerprint, (string)($index['fingerprint'] ?? '')) ||
        !hash_equals((string)($index['seal'] ?? ''), hash_hmac('sha256', $id . '|' . $fingerprint, $secret))) return false;
    $job = rpsg_receipt_by_id($state, $stateDir, $id);
    if (!is_array($job) || !hash_equals($fingerprint, (string)($job['fingerprint'] ?? ''))) return false;
    return $job;
}

/**
 * In an exclusive gateway-state transaction, migrate verified terminal jobs.
 * A failed archive leaves its original job in the state, never silently drops it.
 * Returns false on an archive failure, so callers must abort their state commit.
 */
function rpsg_receipt_compact_jobs(array &$state, string $stateDir, int $maxJobs = 256): bool {
    // Preserve the caller's original state atomically. A later archive I/O
    // failure must not leave earlier completed jobs removed from the in-memory
    // state if a caller accidentally serializes after a false result.
    if ($maxJobs < 1) return false;
    $candidate = $state;
    $count = 0;
    foreach ($state['jobs'] ?? [] as $id => $job) {
        if (!is_array($job) || !in_array((string)($job['status'] ?? ''),
            ['completed','failed','cancelled','dead_letter','execution_result_unverified'], true)) continue;
        if (!rpsg_receipt_archive($state, $job, $stateDir)) return false;
        unset($candidate['jobs'][$id]);
        $count++;
        if ($count >= $maxJobs) break;
    }
    $state = $candidate;
    return true;
}
