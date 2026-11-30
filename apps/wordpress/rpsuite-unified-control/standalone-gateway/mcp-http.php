<?php
declare(strict_types=1);

/** Wire behavior shared by the standalone ingress and the WordPress endpoint. */
final class PRSTUDIO_UC_MCP_HTTP {
    private const MANIFEST_URI = 'rpsuite://self/manifest';

    public static function name_field(string $method): ?string {
        return match ($method) {
            'tools/call', 'prompts/get' => 'name',
            'resources/read' => 'uri',
            'tasks/get', 'tasks/update', 'tasks/cancel' => 'taskId',
            default => null,
        };
    }

    /** This HTTP server has no client notification handlers in the modern revision. */
    public static function validate_request(array $rpc): ?array {
        $id = $rpc['id'] ?? null;
        if (($rpc['jsonrpc'] ?? null) !== '2.0' || !is_string($rpc['method'] ?? null)
            || $rpc['method'] === '' || (!is_int($id) && !is_string($id))
            || str_starts_with($rpc['method'], 'notifications/')) {
            return self::error(is_int($id) || is_string($id) ? $id : null, -32600, 'Invalid JSON-RPC request.');
        }
        return null;
    }

    public static function encode_name(string $value): string {
        if (!self::plain_header($value) || self::is_encoded($value)) {
            return '=?base64?' . base64_encode($value) . '?=';
        }
        return $value;
    }

    public static function decode_name(string $value): ?string {
        if (!self::plain_header($value)) { return null; }
        if (!self::is_encoded($value)) { return $value; }
        $payload = substr($value, 9, -2);
        $decoded = base64_decode($payload, true);
        if ($decoded === false || base64_encode($decoded) !== $payload || preg_match('//u', $decoded) !== 1) {
            return null;
        }
        return $decoded;
    }

    private static function is_encoded(string $value): bool {
        return str_starts_with($value, '=?base64?') && str_ends_with($value, '?=');
    }

    private static function plain_header(string $value): bool {
        return trim($value, " \t") === $value && !preg_match('/[^\x09\x20-\x7E]/', $value);
    }

    /** The caller must authenticate the request before invoking this reader. */
    public static function resource_response(string $method, array $params, string $protocol, $id): array {
        $manifest = dirname(__DIR__) . '/contract/rpsuite-self-manifest.json';
        $hints = $protocol === '2026-07-28' ? ['ttlMs'=>0, 'cacheScope'=>'private'] : [];
        if ($method === 'resources/templates/list' || $method === 'resources/list') {
            if (array_key_exists('cursor', $params) && $params['cursor'] !== '') {
                return self::error($id, -32602, 'Invalid resource cursor.');
            }
            if ($method === 'resources/templates/list') {
                return ['result'=>['resourceTemplates'=>[]] + $hints];
            }
            $resources = is_readable($manifest) ? [[
                'uri'=>self::MANIFEST_URI, 'name'=>'RpSuite self manifest',
                'description'=>'Packaged routing manifest. Live executor availability requires a separate status check.',
                'mimeType'=>'application/json',
            ]] : [];
            return ['result'=>['resources'=>$resources] + $hints];
        }
        if ($method !== 'resources/read' || ($params['uri'] ?? null) !== self::MANIFEST_URI) {
            return self::error($id, $protocol === '2026-07-28' ? -32602 : -32002, 'Unknown resource URI.');
        }
        $raw = @file_get_contents($manifest);
        if (!is_string($raw) || !(json_decode($raw) instanceof stdClass)) {
            return self::error($id, -32603, 'Self manifest unavailable.');
        }
        return ['result'=>['contents'=>[['uri'=>self::MANIFEST_URI,'mimeType'=>'application/json','text'=>$raw]]] + $hints];
    }

    private static function error($id, int $code, string $message): array {
        return ['jsonrpc'=>'2.0', 'id'=>$id, 'error'=>['code'=>$code, 'message'=>$message]];
    }
}
