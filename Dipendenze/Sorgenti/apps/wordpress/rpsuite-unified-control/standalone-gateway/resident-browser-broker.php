<?php
declare(strict_types=1);

final class RpsgResidentBrowserError extends RuntimeException {
    public function __construct(public readonly string $errorCode, public readonly int $httpStatus, string $message) {
        parent::__construct($message);
    }
}

/**
 * Standalone browser ledger. Identity and dispatch policy are supplied by the
 * gateway after OAuth verification. Extension requests use scoped device keys.
 */
final class RpsgResidentBrowserBroker {
    private const PREFIX = "<?php exit; ?>\n";
    private const MAX_LEDGER_BYTES = 16 * 1024 * 1024;
    private const MAX_ARGUMENT_BYTES = 128 * 1024;
    private const MAX_RECEIPT_BYTES = 512 * 1024;
    private const PAIRINGS_LIMIT = 128;
    private const DEVICES_LIMIT = 64;
    private const TASK_LIMIT = 256;
    private const DEVICE_QUEUE_LIMIT = 16;
    private const LEASE_SECONDS = 45;
    private const TASK_SECONDS = 1800;
    private const RETENTION_SECONDS = 86400;
    private const TERMINAL = ['completed', 'failed', 'cancelled', 'expired'];

    public function __construct(private readonly string $privateDir) {
        if ($privateDir === '' || !str_starts_with($privateDir, '/') && !preg_match('/\A[A-Za-z]:[\\\\\/]/D', $privateDir)) {
            throw new RpsgResidentBrowserError('browser_ledger_unavailable', 503, 'An absolute private browser ledger directory is required.');
        }
    }

    public function issuePairing(string $tenant, string $owner, int $ttl = 600): array {
        self::principal($tenant, $owner);
        if ($ttl < 60 || $ttl > 900) {
            throw new RpsgResidentBrowserError('browser_pairing_ttl_invalid', 400, 'Pairing code validity must be between 60 and 900 seconds.');
        }
        return $this->transaction(static function (array &$state, int $now) use ($tenant, $owner, $ttl): array {
            if (count($state['pairings']) >= self::PAIRINGS_LIMIT) self::capacity();
            $code = 'rpbp_' . bin2hex(random_bytes(24));
            $expiry = $now + $ttl;
            $state['pairings'][hash('sha256', $code)] = ['tenant' => $tenant, 'owner' => $owner, 'expiry' => $expiry];
            return ['code' => $code, 'expires_at' => $expiry, 'expires_in' => $ttl];
        });
    }

    public function pair(string $code, string $name, array $capabilities): array {
        if (!preg_match('/\Arpbp_[a-f0-9]{48}\z/D', $code)) self::pairingRejected();
        $family = strtolower((string)($capabilities['browserFamily'] ?? ''));
        if (!in_array($family, ['chrome', 'edge'], true) || empty($capabilities['browserTaskExecutor'])) {
            throw new RpsgResidentBrowserError('browser_executor_unsupported', 400, 'Pair a Chrome or Edge browser executor.');
        }
        if (strlen($name) > 160 || !preg_match('//u', $name) || preg_match('/[\x00-\x1f\x7f]/', $name)) {
            throw new RpsgResidentBrowserError('browser_device_name_invalid', 400, 'The browser device name is invalid.');
        }
        return $this->transaction(static function (array &$state, int $now) use ($code, $name, $family): array {
            $verifier = hash('sha256', $code);
            $pairing = $state['pairings'][$verifier] ?? null;
            if ($pairing === null) self::pairingRejected();
            if (count($state['devices']) >= self::DEVICES_LIMIT) self::capacity();
            $id = self::uuid();
            $key = 'rpbk_' . bin2hex(random_bytes(32));
            $state['devices'][$id] = [
                'tenant' => $pairing['tenant'], 'owner' => $pairing['owner'], 'family' => $family,
                'name' => trim($name) ?: ucfirst($family), 'key_hash' => hash('sha256', $key), 'last_seen' => $now,
            ];
            unset($state['pairings'][$verifier]);
            return ['device_id' => $id, 'device_key' => $key];
        });
    }

    public function devices(string $tenant, string $owner): array {
        self::principal($tenant, $owner);
        return $this->transaction(static function (array &$state, int $now) use ($tenant, $owner): array {
            $devices = [];
            foreach ($state['devices'] as $id => $device) {
                if (!self::belongsTo($device, $tenant, $owner)) continue;
                $devices[] = [
                    'device_id' => $id, 'name' => $device['name'], 'browser_family' => $device['family'],
                    'last_seen_gmt' => self::gmt($device['last_seen']), 'online' => $device['last_seen'] > $now - 90,
                ];
            }
            return $devices;
        });
    }

    public function heartbeatDevice(string $key, array $capabilities = []): array {
        return $this->transaction(static function (array &$state, int $now) use ($key, $capabilities): array {
            $id = self::deviceId($state, $key);
            if (isset($capabilities['browserFamily']) && $capabilities['browserFamily'] !== $state['devices'][$id]['family']) {
                throw new RpsgResidentBrowserError('browser_device_family_conflict', 409, 'The device family differs from its pairing.');
            }
            self::touchDevice($state['devices'][$id], $now);
            return ['ok' => true, 'device_id' => $id, 'server_time' => $now];
        });
    }

    public function submit(string $tenant, string $owner, string $deviceId, string $action, array $arguments, string $idempotencyKey = '', ?string $deviceName = null): array {
        self::principal($tenant, $owner);
        if (!preg_match('/\A[a-z][a-z0-9_]{0,80}\z/D', $action)) {
            throw new RpsgResidentBrowserError('browser_action_invalid', 400, 'A server-resolved browser action is required.');
        }
        if ($idempotencyKey !== '' && !preg_match('/\A[a-zA-Z0-9_.:-]{1,128}\z/D', $idempotencyKey)) {
            throw new RpsgResidentBrowserError('browser_idempotency_invalid', 400, 'The job idempotency key is invalid.');
        }
        $arguments['_mcp_owner_hash'] = hash('sha256', $tenant . "\0" . $owner);
        self::bounded($arguments, self::MAX_ARGUMENT_BYTES);
        $signatureFor = static fn(string $id): string => hash('sha256', self::encode([$id, $action, self::canonical($arguments)]));
        return $this->transaction(static function (array &$state, int $now) use ($tenant, $owner, $deviceId, $deviceName, $action, $arguments, $idempotencyKey, $signatureFor): array {
            if ($deviceId !== '') {
                $device = $state['devices'][$deviceId] ?? null;
                if ($device === null || !self::belongsTo($device, $tenant, $owner)) self::notFound('device');
            }
            foreach ($state['tasks'] as $task) {
                if ($idempotencyKey === '' || $task['idempotency_key'] !== $idempotencyKey || !self::belongsTo($task, $tenant, $owner)) continue;
                $originalDevice = $task['device_uuid'];
                if (($deviceId !== '' && $originalDevice !== $deviceId)
                    || ($deviceName !== null && ($state['devices'][$originalDevice]['name'] ?? null) !== $deviceName)
                    || !hash_equals($signatureFor($originalDevice), $task['signature'])) {
                    throw new RpsgResidentBrowserError('browser_idempotency_conflict', 409, 'The idempotency key already refers to a different request.');
                }
                return self::jobView($task) + ['idempotent_replay' => true];
            }
            if ($deviceId === '') {
                $matches = array_filter($state['devices'], static fn($device) =>
                    self::belongsTo($device, $tenant, $owner) && $device['last_seen'] > $now - 90
                    && ($deviceName === null || $device['name'] === $deviceName));
                if (!$matches) throw new RpsgResidentBrowserError('exact_executor_unavailable', 409, 'No matching paired browser is online.');
                if (count($matches) !== 1) throw new RpsgResidentBrowserError('prstudio_browser_executor_ambiguous', 409,
                    'Several paired browsers match. Supply an exact device_id.');
                $deviceId = (string)array_key_first($matches);
            }
            $signature = $signatureFor($deviceId);
            $queued = 0;
            foreach ($state['tasks'] as $task) {
                if ($task['device_uuid'] === $deviceId && !self::terminal($task['status'])) $queued++;
            }
            if ($queued >= self::DEVICE_QUEUE_LIMIT || count($state['tasks']) >= self::TASK_LIMIT) self::capacity();
            $id = self::uuid();
            $task = [
                'task_uuid' => $id, 'job_uuid' => $id, 'device_uuid' => $deviceId,
                'tenant' => $tenant, 'owner' => $owner, 'action' => $action, 'arguments' => $arguments,
                'idempotency_key' => $idempotencyKey, 'signature' => $signature,
                'status' => 'queued', 'step_index' => 0, 'checkpoint' => ['last_completed_step' => -1],
                'lease_hash' => '', 'lease_expiry' => 0, 'terminal_hash' => '',
                'created' => $now, 'updated' => $now, 'result' => [], 'error' => [],
            ];
            $state['tasks'][$id] = $task;
            return self::jobView($task);
        });
    }

    public function claim(string $key): array {
        return $this->transaction(static function (array &$state, int $now) use ($key): array {
            $id = self::deviceId($state, $key);
            self::touchDevice($state['devices'][$id], $now);
            $response = ['task' => null, 'server_time' => $now, 'wait_supported' => false];
            $candidate = null;
            foreach ($state['tasks'] as $taskId => $task) {
                if ($task['device_uuid'] !== $id || self::terminal($task['status'])) continue;
                if ($task['status'] !== 'queued') return $response;
                $candidate ??= $taskId;
            }
            if ($candidate !== null) {
                $task =& $state['tasks'][$candidate];
                $lease = bin2hex(random_bytes(32));
                $task['lease_hash'] = hash('sha256', $lease);
                $task['lease_expiry'] = $now + self::LEASE_SECONDS;
                $task['status'] = 'leased';
                $task['updated'] = $now;
                $response['task'] = self::deviceView($task) + ['lease_token' => $lease];
                // A client typically reads the result at 3.5 s before sending the
                // next command. Only an actual lease can arm a bounded follow-up.
                $response['queue_follow_up_ms'] = [4500, 11000];
            }
            return $response;
        });
    }

    public function deviceTask(string $key, string $taskId): array {
        return $this->transaction(static function (array &$state, int $now) use ($key, $taskId): array {
            $id = self::deviceId($state, $key);
            $task = self::taskForDevice($state, $taskId, $id);
            // An authenticated read of an owned task is evidence of device
            // connectivity, even if the separate device heartbeat was delayed.
            self::touchDevice($state['devices'][$id], $now);
            return self::deviceView($task);
        });
    }

    public function artifactLease(string $key, string $taskId, string $leaseToken): array {
        return $this->transaction(static function (array &$state, int $now) use ($key, $taskId, $leaseToken): array {
            $id = self::deviceId($state, $key);
            $task = self::taskForDevice($state, $taskId, $id);
            self::verifyLease($task, $leaseToken);
            if ($task['status'] !== 'running') self::leaseRejected();
            return ['owner' => $task['owner'], 'tenant' => $task['tenant'], 'device_id' => $id, 'action' => $task['action']];
        });
    }

    public function deviceTransition(string $key, string $taskId, string $operation, array $body): array {
        return $this->transaction(static function (array &$state, int $now) use ($key, $taskId, $operation, $body): array {
            $id = self::deviceId($state, $key);
            self::taskForDevice($state, $taskId, $id);
            $task =& $state['tasks'][$taskId];
            self::verifyLease($task, $body['lease_token'] ?? null);
            // Commit device presence in the same transaction as the accepted
            // task transition. A rejected lease/transition writes nothing.
            self::touchDevice($state['devices'][$id], $now);
            if (in_array($operation, ['complete', 'fail'], true)) {
                return self::finish($task, $operation, $body, $now);
            }
            if (self::terminal($task['status'])) {
                if ($operation === 'cancel' && $task['status'] === 'cancelled') return self::deviceView($task);
                self::leaseRejected();
            }
            switch ($operation) {
                case 'running':
                    $task['status'] = 'running';
                    break;
                case 'heartbeat':
                    break;
                case 'checkpoint':
                    self::checkpoint($task, $body);
                    break;
                case 'cancel':
                    self::cancelTask($task, $now);
                    return self::deviceView($task);
                default:
                    throw new RpsgResidentBrowserError('browser_transition_unknown', 404, 'The browser task transition is unavailable.');
            }
            $task['updated'] = $now;
            $task['lease_expiry'] = $now + self::LEASE_SECONDS;
            return self::deviceView($task) + ['ok' => true, 'checked_unexpired' => ($body['require_unexpired'] ?? false) === true];
        });
    }

    public function job(string $tenant, string $owner, string $taskId): array {
        self::principal($tenant, $owner);
        return $this->transaction(static function (array &$state, int $now) use ($tenant, $owner, $taskId): array {
            $task = $state['tasks'][$taskId] ?? null;
            if ($task === null || !self::belongsTo($task, $tenant, $owner)) self::notFound('job');
            return self::jobView($task);
        });
    }

    public function cancel(string $tenant, string $owner, string $taskId): array {
        self::principal($tenant, $owner);
        return $this->transaction(static function (array &$state, int $now) use ($tenant, $owner, $taskId): array {
            $task = $state['tasks'][$taskId] ?? null;
            if ($task === null || !self::belongsTo($task, $tenant, $owner)) self::notFound('job');
            self::cancelTask($state['tasks'][$taskId], $now);
            return self::jobView($state['tasks'][$taskId]);
        });
    }

    private static function checkpoint(array &$task, array $body): void {
        $index = $body['step_index'] ?? null;
        $result = $body['result'] ?? null;
        if ($task['status'] !== 'running' || !is_int($index) || $index < 0 || $index > 10000 || !is_array($result)) self::leaseRejected();
        self::bounded($result, self::MAX_RECEIPT_BYTES);
        $previous = $task['checkpoint']['last_completed_step'];
        if ($index <= $previous) {
            if ($index === $previous && self::canonical($result) === self::canonical($task['checkpoint']['last_result'])) return;
            throw new RpsgResidentBrowserError('browser_checkpoint_conflict', 409, 'The browser checkpoint is stale or differs from the original.');
        }
        // The extension writes some compact flows only at their final step.
        // The original device is authoritative for the forward cursor.
        $task['step_index'] = $index + 1;
        $task['checkpoint'] = ['last_completed_step' => $index, 'last_result' => $result];
    }

    private static function finish(array &$task, string $operation, array $body, int $now): array {
        $complete = $operation === 'complete';
        $payload = $body[$complete ? 'result' : 'error'] ?? null;
        if (!is_array($payload)) {
            throw new RpsgResidentBrowserError('browser_receipt_invalid', 400, 'A structured terminal browser receipt is required.');
        }
        self::bounded($payload, self::MAX_RECEIPT_BYTES);
        $signature = hash('sha256', self::encode([$operation, self::canonical($payload)]));
        if (self::terminal($task['status'])) {
            $afterExpiry = $task['status'] === 'expired' && ($task['error']['code'] ?? null) === 'browser_lease_lost';
            $afterCancellation = $task['status'] === 'cancelled' && ($task['error']['cancelled_after_start'] ?? false) === true;
            if ($afterExpiry || $afterCancellation) {
                // The original device and lease are authenticated above. Keep
                // the terminal status authoritative and retain its receipt as evidence.
                $previous = $task['late_receipt'] ?? null;
                if ($previous !== null && !hash_equals($previous['sha256'], $signature)) self::leaseRejected();
                $task['late_receipt'] = $previous ?? [
                    'kind' => $operation, 'sha256' => $signature, 'received_gmt' => self::gmt($now), 'payload' => $payload,
                ];
                return self::deviceView($task) + ['late_receipt_ack' => $operation, 'idempotent_replay' => $previous !== null];
            }
            if (hash_equals($task['terminal_hash'], $signature)) return self::deviceView($task) + ['idempotent_replay' => true];
            self::leaseRejected();
        }
        // A pre-dispatch failure can arrive before mark_running succeeds.
        if ($complete && $task['status'] !== 'running') self::leaseRejected();
        $task['status'] = $complete ? 'completed' : 'failed';
        $task[$complete ? 'result' : 'error'] = $payload;
        $task['terminal_hash'] = $signature;
        $task['updated'] = $now;
        return self::deviceView($task);
    }

    private static function cancelTask(array &$task, int $now): void {
        if (self::terminal($task['status'])) return;
        $started = $task['status'] === 'running';
        $task['error'] = [
            'code' => 'browser_task_cancelled', 'retryable' => false,
            'cancelled_after_start' => $started,
            'executed' => $started ? null : false,
            'mutated' => $started ? null : false,
        ];
        $task['status'] = 'cancelled';
        $task['updated'] = $now;
    }

    private static function deviceId(array $state, string $key): string {
        if (preg_match('/\Arpbk_[a-f0-9]{64}\z/D', $key)) {
            $digest = hash('sha256', $key);
            foreach ($state['devices'] as $id => $device) {
                if (hash_equals($device['key_hash'], $digest)) return $id;
            }
        }
        throw new RpsgResidentBrowserError('browser_device_unauthorized', 401, 'The browser device key is invalid.');
    }

    private static function taskForDevice(array $state, string $taskId, string $deviceId): array {
        $task = $state['tasks'][$taskId] ?? null;
        if ($task === null || $task['device_uuid'] !== $deviceId) self::notFound('job');
        return $task;
    }

    private static function deviceView(array $task): array {
        return array_intersect_key($task, array_flip([
            'task_uuid', 'job_uuid', 'device_uuid', 'action', 'arguments', 'status', 'step_index', 'checkpoint',
            'idempotency_key', 'result', 'error',
        ])) + ['lease_expires_gmt' => $task['lease_expiry'] > 0 ? self::gmt($task['lease_expiry']) : null];
    }

    private static function jobView(array $task): array {
        $terminal = self::terminal($task['status']);
        $view = [
            'ok' => !in_array($task['status'], ['failed', 'expired'], true),
            'task_id' => $task['task_uuid'], 'job_id' => $task['job_uuid'], 'device_id' => $task['device_uuid'],
            'status' => $task['status'], 'terminal' => $terminal, 'checkpoint' => $task['checkpoint'],
            'result' => $task['result'], 'error' => $task['error'],
            'poll_after_ms' => $terminal ? 0 : 3500,
            'executed' => match ($task['status']) {
                'queued' => false,
                'completed' => $task['result']['executed'] ?? null,
                default => $task['error']['executed'] ?? null,
            },
        ];
        if (isset($task['late_receipt'])) $view['late_receipt'] = $task['late_receipt'];
        return $view;
    }

    private static function terminal(string $status): bool {
        return in_array($status, self::TERMINAL, true);
    }

    private static function touchDevice(array &$device, int $now): void {
        if ($now - $device['last_seen'] >= 15) $device['last_seen'] = $now;
    }

    private static function compact(array &$state, int $now): void {
        foreach ($state['pairings'] as $verifier => $row) {
            if ($row['expiry'] <= $now) unset($state['pairings'][$verifier]);
        }
        foreach ($state['tasks'] as $id => &$task) {
            if (self::terminal($task['status'])) {
                if ($task['updated'] + self::RETENTION_SECONDS <= $now) unset($state['tasks'][$id]);
                continue;
            }
            $queued = $task['status'] === 'queued';
            $expiry = $queued ? $task['created'] + self::TASK_SECONDS : min($task['lease_expiry'], $task['created'] + self::TASK_SECONDS);
            if ($expiry > $now) continue;
            // The extension must acknowledge running before executing any
            // browser step. An expired assignment that never reached running
            // is therefore distinct from an interrupted execution.
            $notStarted = $queued || $task['status'] === 'leased';
            $code = $queued ? 'browser_queue_expired' : ($notStarted ? 'browser_lease_expired_before_dispatch' : 'browser_lease_lost');
            $task['status'] = 'expired';
            $task['updated'] = $now;
            $task['error'] = [
                'code' => $code,
                'retryable' => false, 'executed' => $notStarted ? false : null, 'mutated' => $notStarted ? false : null,
            ];
        }
        unset($task);
    }

    private static function principal(string $tenant, string $owner): void {
        if (!preg_match('/\A[A-Za-z0-9_.:-]{1,256}\z/D', $tenant) || !preg_match('/\A[A-Za-z0-9_.:-]{1,256}\z/D', $owner)) {
            throw new RpsgResidentBrowserError('browser_principal_unavailable', 401, 'An authenticated gateway principal is required.');
        }
    }

    private static function belongsTo(array $record, string $tenant, string $owner): bool {
        return hash_equals($record['tenant'], $tenant) && hash_equals($record['owner'], $owner);
    }

    private static function canonical(array $value): array {
        if (!array_is_list($value)) ksort($value, SORT_STRING);
        foreach ($value as &$item) {
            if (is_array($item)) $item = self::canonical($item);
        }
        unset($item);
        return $value;
    }

    private static function encode(array $value): string {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE, 48);
    }

    private static function bounded(array $value, int $limit): void {
        try {
            $valid = strlen(self::encode($value)) <= $limit;
        } catch (JsonException) {
            $valid = false;
        }
        if (!$valid) throw new RpsgResidentBrowserError('browser_payload_invalid', 413, 'The browser payload exceeds the ledger limits.');
    }

    private static function notFound(string $kind): never {
        throw new RpsgResidentBrowserError('browser_' . $kind . '_not_found', 404, 'The browser ' . $kind . ' does not exist for this principal.');
    }

    private static function leaseRejected(): never {
        throw new RpsgResidentBrowserError('browser_task_conflict', 409, 'The browser task lease or state does not allow this transition.');
    }

    private static function verifyLease(array $task, mixed $lease): void {
        if (!is_string($lease) || !preg_match('/\A[a-f0-9]{64}\z/D', $lease)
            || !hash_equals($task['lease_hash'], hash('sha256', $lease))) self::leaseRejected();
    }

    private static function pairingRejected(): never {
        throw new RpsgResidentBrowserError('browser_pairing_rejected', 401, 'The browser pairing code is invalid, expired or already used.');
    }

    private static function capacity(): never {
        throw new RpsgResidentBrowserError('browser_ledger_capacity', 503, 'The browser ledger has reached its current capacity.');
    }

    private static function uuid(): string {
        $raw = random_bytes(16);
        $raw[6] = chr((ord($raw[6]) & 0x0f) | 0x40);
        $raw[8] = chr((ord($raw[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($raw), 4));
    }

    private static function gmt(int $at): string {
        return gmdate('Y-m-d H:i:s', $at);
    }

    private function transaction(Closure $operation): array {
        $dir = rtrim($this->privateDir, '/\\');
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) $this->unavailable();
        $path = $dir . DIRECTORY_SEPARATOR . 'resident-browser-ledger.php';
        $lockPath = $dir . DIRECTORY_SEPARATOR . 'resident-browser-ledger.lock';
        if (is_link($dir) || is_link($path) || is_link($lockPath)) $this->unavailable();
        $lock = @fopen($lockPath, 'c+b');
        if ($lock === false) $this->unavailable();
        @chmod($lockPath, 0600);
        try {
            if (!flock($lock, LOCK_EX)) $this->unavailable();
            $state = $this->readLedger($path);
            $original = $state;
            $now = time();
            self::compact($state, $now);
            $result = $operation($state, $now);
            if ($state !== $original) $this->writeLedger($path, $state);
            return $result;
        } finally {
            fclose($lock);
        }
    }

    private function readLedger(string $path): array {
        clearstatcache(true, $path);
        if (!file_exists($path)) return ['version' => 1, 'pairings' => [], 'devices' => [], 'tasks' => []];
        $size = @filesize($path);
        if (!$size || $size > self::MAX_LEDGER_BYTES) $this->unavailable();
        $raw = @file_get_contents($path, false, null, 0, self::MAX_LEDGER_BYTES);
        if (!is_string($raw) || strlen($raw) !== $size || !str_starts_with($raw, self::PREFIX)) $this->unavailable();
        try {
            $state = json_decode(substr($raw, strlen(self::PREFIX)), true, 48, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->unavailable();
        }
        if (($state['version'] ?? null) !== 1 || !is_array($state['tasks'] ?? null)
            || !is_array($state['pairings'] ?? null) || !is_array($state['devices'] ?? null)) $this->unavailable();
        return $state;
    }

    private function writeLedger(string $path, array $state): void {
        $raw = self::PREFIX . self::encode($state);
        if (strlen($raw) > self::MAX_LEDGER_BYTES) self::capacity();
        $staged = @tempnam(dirname($path), '.resident-ledger-');
        if ($staged === false) $this->unavailable();
        try {
            if (!@chmod($staged, 0600) || @file_put_contents($staged, $raw) !== strlen($raw)) $this->unavailable();
            $file = @fopen($staged, 'r+b');
            if ($file === false) $this->unavailable();
            try {
                if (!@fsync($file)) $this->unavailable();
            } finally {
                fclose($file);
            }
            if (!@rename($staged, $path)) $this->unavailable();
        } finally {
            if (is_file($staged)) @unlink($staged);
        }
    }

    private function unavailable(): never {
        throw new RpsgResidentBrowserError('browser_ledger_unavailable', 503, 'The standalone browser ledger is unavailable.');
    }
}
