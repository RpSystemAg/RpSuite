<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const RESIDENT_STATE_PREFIX = "<?php http_response_code(404); exit; ?>\n";
const RESIDENT_APPROVAL_TTL = 300;

function provision_usage(): string {
    return <<<'USAGE'
Set RPSUITE_GATEWAY_STATE_DIR to an absolute, private directory outside the web root.

php provision-resident-gateway.php init --public-url=https://host/gateway/index.php --document-root=/absolute/web/root
php provision-resident-gateway.php approval --document-root=/absolute/web/root

Use the gateway service account. The approval command prints one short-lived sign-in code.
USAGE;
}

function provision_options(array $argv): array {
    $command = $argv[1] ?? '';
    $expected = match ($command) {
        'init' => ['public-url', 'document-root'],
        'approval' => ['document-root'],
        default => throw new InvalidArgumentException('Choose init or approval.'),
    };
    $options = [];
    foreach (array_slice($argv, 2) as $arg) {
        if (!preg_match('/\A--([a-z-]+)=(.+)\z/D', $arg, $match)
            || !in_array($match[1], $expected, true) || array_key_exists($match[1], $options)) {
            throw new InvalidArgumentException('Invalid or duplicate option.');
        }
        $options[$match[1]] = $match[2];
    }
    if (count($options) !== count($expected)) {
        throw new InvalidArgumentException('Required options are missing.');
    }
    return [$command, $options];
}

function provision_absolute(string $path): bool {
    return PHP_OS_FAMILY === 'Windows'
        ? preg_match('~\A[A-Za-z]:[/\\\\]~D', $path) === 1
        : str_starts_with($path, '/');
}

function provision_path_key(string $path): string {
    $path = rtrim(str_replace('\\', '/', $path), '/') . '/';
    return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
}

function provision_directory(string $documentRoot, bool $create): string {
    $requested = getenv('RPSUITE_GATEWAY_STATE_DIR');
    if (!is_string($requested) || !provision_absolute($requested) || !provision_absolute($documentRoot)) {
        throw new RuntimeException('The state directory and document root must be absolute paths.');
    }
    $requested = rtrim($requested, '/\\');
    $web = realpath($documentRoot);
    $parent = realpath(dirname($requested));
    if ($web === false || !is_dir($web) || $parent === false || !is_dir($parent)
        || in_array(basename($requested), ['', '.', '..'], true) || is_link($requested)) {
        throw new RuntimeException('The directory paths must resolve to regular directories.');
    }
    $candidate = $parent . DIRECTORY_SEPARATOR . basename($requested);
    $webKey = provision_path_key($web);
    $candidateKey = provision_path_key($candidate);
    if (str_starts_with($candidateKey, $webKey) || str_starts_with($webKey, $candidateKey)) {
        throw new RuntimeException('The private state directory and document root must be separate.');
    }
    if ($create && !file_exists($candidate) && !@mkdir($candidate, 0700) && !is_dir($candidate)) {
        throw new RuntimeException('Could not create the private state directory.');
    }
    $resolved = realpath($candidate);
    if ($resolved === false || !is_dir($resolved) || is_link($candidate)
        || provision_path_key($resolved) !== $candidateKey
        || !is_readable($resolved) || !is_writable($resolved)) {
        throw new RuntimeException('The private state directory is unavailable.');
    }
    $permissions = fileperms($resolved);
    if (PHP_OS_FAMILY !== 'Windows' && (!is_int($permissions) || ($permissions & 0077) !== 0)) {
        throw new RuntimeException('The private state directory must restrict access to its owner.');
    }
    return $resolved;
}

function provision_urls(string $publicUrl): array {
    $parts = strlen($publicUrl) <= 2048 && filter_var($publicUrl, FILTER_VALIDATE_URL) !== false
        ? parse_url($publicUrl)
        : false;
    if (!is_array($parts) || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))) {
        throw new InvalidArgumentException('Supply a direct gateway URL without credentials, query, or fragment.');
    }
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    $host = strtolower((string)($parts['host'] ?? ''));
    $port = $parts['port'] ?? null;
    $path = (string)($parts['path'] ?? '');
    $testLoopback = getenv('RPSUITE_GATEWAY_TEST_LOOPBACK') === '1' && $host === '127.0.0.1' && $port !== null;
    if (($scheme !== 'https' && !($scheme === 'http' && $testLoopback))
        || (in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true) && !$testLoopback)
        || $host === '' || $port === 0 || !preg_match('#\A/[A-Za-z0-9._~/-]+\z#D', $path)
        || str_contains($path, '//') || preg_match('~(?:^|/)\.{1,2}(?:/|$)~D', $path)) {
        throw new InvalidArgumentException('Supply a canonical HTTPS gateway URL.');
    }
    $origin = $scheme . '://' . $host;
    if ($port !== null && $port !== ($scheme === 'https' ? 443 : 80)) {
        $origin .= ':' . $port;
    }
    $mcp = $origin . $path;
    return [
        'site_url' => $origin . '/',
        'issuer' => $origin,
        'mcp_url' => $mcp,
        'standalone_file_url' => $mcp,
        'resource_aliases' => [$mcp],
        'authorization_endpoint' => $mcp . '?oauth=authorize',
        'protected_resource_metadata_url' => $mcp . '?meta=protected',
        'authorization_server_metadata_url' => $origin . '/.well-known/oauth-authorization-server',
    ];
}

function provision_regular_path(string $path): void {
    if (is_link($path) || (file_exists($path) && !is_file($path))) {
        throw new RuntimeException('A gateway state file path is unsafe.');
    }
}

function provision_lock(string $path, callable $execute): mixed {
    provision_regular_path($path);
    $lock = @fopen($path, 'c+b');
    if (!is_resource($lock)) {
        throw new RuntimeException('Could not open gateway state lock.');
    }
    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('Could not acquire gateway state lock.');
        }
        return $execute();
    } finally {
        fclose($lock);
    }
}

function provision_persist(string $path, array $state, string $prefix = ''): void {
    provision_regular_path($path);
    $contents = $prefix . json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
    $temp = $path . '.tmp.' . bin2hex(random_bytes(8));
    $stream = @fopen($temp, 'x+b');
    if (!is_resource($stream)) {
        throw new RuntimeException('Could not create a private gateway state transaction.');
    }
    try {
        $written = fwrite($stream, $contents);
        $synced = $written === strlen($contents) && fflush($stream) && fsync($stream);
        fclose($stream);
        if (!$synced || !@rename($temp, $path)) {
            throw new RuntimeException('Could not commit gateway state.');
        }
    } finally {
        if (is_resource($stream)) {
            fclose($stream);
        }
        if (is_file($temp)) {
            @unlink($temp);
        }
    }
}

function provision_initialize(string $directory, array $urls): array {
    return provision_lock($directory . '/gateway-state.lock', static function () use ($directory, $urls): array {
        $statePath = $directory . '/gateway-state.php';
        provision_regular_path($statePath);
        if (file_exists($statePath)) {
            throw new RuntimeException('Gateway state already exists. Initialization cannot replace it.');
        }
        $now = time();
        $state = [
            'schema' => 2,
            'gateway_version' => '2.0.0',
            'gateway_mode' => 'resident',
            'installation_id' => 'rps_' . bin2hex(random_bytes(12)),
            'secret' => bin2hex(random_bytes(32)),
            'generation' => 1,
            'created_at' => $now,
            'updated_at' => $now,
            'clients' => [],
            'codes' => [],
            'tokens' => [],
            'journal' => [],
            'continuity' => [],
            'session_verifiers' => [],
        ] + $urls;
        provision_persist($statePath, $state, RESIDENT_STATE_PREFIX);
        return ['gateway_mode' => 'resident'] + $urls;
    });
}

function provision_approval(string $directory): array {
    $statePath = $directory . '/gateway-state.php';
    provision_regular_path($statePath);
    $raw = @file_get_contents($statePath, false, null, 0, 1_048_577);
    $state = is_string($raw) && str_starts_with($raw, RESIDENT_STATE_PREFIX)
        ? json_decode(substr($raw, strlen(RESIDENT_STATE_PREFIX)), true)
        : null;
    if (!is_array($state) || ($state['schema'] ?? null) !== 2 || ($state['gateway_mode'] ?? null) !== 'resident'
        || !preg_match('/\A[a-f0-9]{64}\z/D', (string)($state['secret'] ?? ''))) {
        throw new RuntimeException('Initialize the independent gateway before issuing an approval.');
    }
    return provision_lock($directory . '/resident-approval.lock', static function () use ($directory, $state): array {
        $now = time();
        $code = 'RPSG-APPROVAL-' . strtoupper(bin2hex(random_bytes(16)));
        $expires = $now + RESIDENT_APPROVAL_TTL;
        provision_persist($directory . '/resident-approval.json', [
            'schema' => 1,
            'verifier' => hash_hmac('sha256', 'resident-approval:' . $code, hex2bin($state['secret'])),
            'created_at' => $now,
            'expires_at' => $expires,
        ]);
        return ['approval_code' => $code, 'expires_at' => $expires];
    });
}

if (in_array($argv[1] ?? '', ['--help', '-h'], true)) {
    fwrite(STDOUT, provision_usage() . PHP_EOL);
    exit;
}

umask(0077);
try {
    [$command, $options] = provision_options($argv);
    $urls = $command === 'init' ? provision_urls($options['public-url']) : null;
    $directory = provision_directory($options['document-root'], $command === 'init');
    $result = $command === 'init'
        ? provision_initialize($directory, $urls)
        : provision_approval($directory);
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL);
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL . provision_usage() . PHP_EOL);
    exit(2);
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
