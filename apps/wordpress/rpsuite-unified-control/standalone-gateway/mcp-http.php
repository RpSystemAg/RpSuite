<?php
declare(strict_types=1);

/** Wire behavior shared by the standalone ingress and the WordPress endpoint. */
final class PRSTUDIO_UC_MCP_HTTP {
    private const MANIFEST_URI = 'rpsuite://self/manifest';

    public const ORCHESTRATION = 'For a requested page diagnosis, call prstudio_command with the exact operation browser.studio.page_health, browser.studio.debug_capture, browser.studio.inspect_element, browser.studio.responsive_matrix or browser.studio.site_scan and read_only=true. Supply args.url for a new suite-owned tab or args.tab_id for a tab owned by the same lane. For debug with reload use args.reload=true; for inspection supply args.query and reuse the returned element reference. Choose these routes directly and follow the same job until terminal. For repeated multistep work, search prstudio_workflow, describe an applicable ID and use prstudio_command with operation_kind=workflow to run it. Check Local workflow.list and skill.match for previously saved procedures. Use Native Local filesystem and desktop operations for PC work. After independently verifying a repeatable series of workspace filesystem reads, persist a parameterized Local workflow in an authorized workspace with workflow.register and args.verified_procedure=true. Confirm with workflow.get and reuse with workflow.execute and args.verified_procedure=true. Store no credentials or customer data in a reusable manifest. '
        . 'For a PC file or directory, call prstudio_command with read_only=true and the exact operation local.status, local.fs.stat, local.fs.list, local.fs.find, local.fs.read, local.fs.read_many or local.analysis.file. Pass args.path in the authorized Local workspace (args.paths for read_many). The browser panel can stay closed. Use local.analysis.file for CSV, TSV, JSON and text. For opaque bytes use local.fs.read with args.encoding=base64, args.offset=0 and args.max_bytes=32768, then continue with next_offset. Require the page hash, a consistent whole-file hash and a terminal cursor. Consume next_index for read_many. Use a typed reader for other formats and report missing readers. For legacy servers resolving the structured alias only, use domain=local, entity=filesystem, operation=read with the installed Local encoding contract. '
        . 'For an existing WordPress photo, use prstudio_command operation=media.image.read with read_only=true and args.attachment_id. Follow an explicit preview continuation when the original exceeds the inline budget. For screenshots and media inspect the MCP image block and image_delivery status before claiming to have seen the pixels. Follow prstudio_recover operation=finalize_redirect with the same work_id when the original Rank Math write returns it. ';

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

    public static function prompts_list(array $params, string $protocol, $id): array {
        if (array_key_exists('cursor', $params) && $params['cursor'] !== '') {
            return self::error($id, -32602, 'Invalid prompt cursor.');
        }
        $hints = $protocol === '2026-07-28' ? ['ttlMs'=>0, 'cacheScope'=>'private'] : [];
        return ['result'=>['prompts'=>[]] + $hints];
    }

    private static function error($id, int $code, string $message): array {
        return ['jsonrpc'=>'2.0', 'id'=>$id, 'error'=>['code'=>$code, 'message'=>$message]];
    }
}
