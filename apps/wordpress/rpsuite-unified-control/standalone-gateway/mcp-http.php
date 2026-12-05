<?php
declare(strict_types=1);

/** Wire behavior shared by the standalone ingress and the WordPress endpoint. */
final class PRSTUDIO_UC_MCP_HTTP {
    private const MANIFEST_URI = 'rpsuite://self/manifest';
    public const TOOL_PAGE_TOKEN_BUDGET = 5000;
    // Conservative ratio measured against the actual tool descriptors.
    public const TOKEN_BYTES_RATIO = 4.47;
    public const PUBLIC_TOOL_ORDER = [
        'prstudio_command', 'prstudio_job', 'prstudio_cancel', 'prstudio_recover',
        'prstudio_health', 'prstudio_capability_search', 'prstudio_capability_describe',
        'prstudio_workflow', 'prstudio_tool_manual',
    ];

    public const ORCHESTRATION = 'For a requested page diagnosis, call prstudio_command with the exact operation browser.studio.page_health, browser.studio.debug_capture, browser.studio.inspect_element, browser.studio.responsive_matrix or browser.studio.site_scan and read_only=true. Supply args.url for a new suite-owned tab or args.tab_id for a tab owned by the same lane. For debug with reload use args.reload=true; for inspection supply args.query and reuse the returned element reference. Choose these routes directly and follow the same job until terminal. For repeated multistep work, search prstudio_workflow, describe an applicable ID and use prstudio_command with operation_kind=workflow to run it. Check Local workflow.list and skill.match for previously saved procedures. Use Native Local filesystem and desktop operations for PC work. After independently verifying a repeatable series of workspace filesystem reads, persist a parameterized Local workflow in an authorized workspace with workflow.register and args.verified_procedure=true. Confirm with workflow.get and reuse with workflow.execute and args.verified_procedure=true. Store no credentials or customer data in a reusable manifest. '
        . 'For a PC file or directory, call prstudio_command with read_only=true and the exact operation local.status, local.fs.stat, local.fs.list, local.fs.find, local.fs.read, local.fs.read_many or local.analysis.file. Pass args.path in the authorized Local workspace (args.paths for read_many). The browser panel can stay closed. Use local.analysis.file for CSV, TSV, JSON and text. For opaque bytes use local.fs.read with args.encoding=base64, args.offset=0 and args.max_bytes=32768, then continue with next_offset. Require the page hash, a consistent whole-file hash and a terminal cursor. Consume next_index for read_many. Use a typed reader for other formats and report missing readers. For legacy servers resolving the structured alias only, use domain=local, entity=filesystem, operation=read with the installed Local encoding contract. '
        . 'For an authorized managed process on the PC, use local.process.start and retain the process_id. A terminal start receipt confirms registration of the process. Use local.process.status for its lifecycle and local.process.read with the returned next_arguments to read its streams. For an archive inventory, use local.archive.inspect and follow next_arguments until the last page. '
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

    /** The same ordered catalog and cursor continue discovery during backend failover. */
    public static function tool_page(array $named, $cursor = ''): array {
        $catalog = @hash_file('sha256', __DIR__ . '/public-tools.json');
        if ($catalog === false || array_diff(self::PUBLIC_TOOL_ORDER, array_keys($named))) {
            return ['code'=>'tools_catalog_unavailable', 'message'=>'Public tool catalog unavailable.', 'status'=>503];
        }
        $offset = 0;
        $total = count(self::PUBLIC_TOOL_ORDER);
        if ($cursor !== '') {
            if (!is_string($cursor) || !preg_match('/\A[A-Za-z0-9_-]{8,512}\z/', $cursor)) {
                return ['code'=>'tools_cursor_invalid', 'message'=>'Invalid tools/list cursor.', 'status'=>400];
            }
            $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
            $decoded = $raw === false ? null : json_decode($raw, true);
            $offset = $decoded['offset'] ?? null;
            if (!is_int($offset) || $offset < 0 || !is_string($decoded['catalog'] ?? null) || $catalog !== $decoded['catalog']) {
                return ['code'=>'tools_cursor_stale', 'message'=>'The tools/list cursor belongs to a different catalog.', 'status'=>400];
            }
            if ($offset >= $total) {
                return ['code'=>'tools_cursor_range', 'message'=>'The tools/list cursor is outside the current catalog.', 'status'=>400];
            }
        }

        $selected = [];
        $bytes = 1;
        $budget = (int) floor(self::TOOL_PAGE_TOKEN_BUDGET * self::TOKEN_BYTES_RATIO);
        for ($next = $offset; $next < $total; $next++) {
            $tool = (array) $named[self::PUBLIC_TOOL_ORDER[$next]];
            // Full output schemas are available through the tool manual.
            unset($tool['outputSchema']);
            $encoded = json_encode($tool, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encoded === false) {
                return ['code'=>'tool_descriptor_invalid', 'message'=>'Invalid descriptor in the public tool catalog.', 'status'=>500];
            }
            $cost = strlen($encoded) + 1;
            if ($bytes + $cost > $budget) {
                if (!$selected) {
                    return ['code'=>'tool_descriptor_over_budget', 'message'=>'A public tool descriptor exceeds the page budget.', 'status'=>500];
                }
                break;
            }
            $selected[] = $tool;
            $bytes += $cost;
        }
        $next_cursor = $next < $total
            ? rtrim(strtr(base64_encode((string) json_encode(['offset'=>$next,'catalog'=>$catalog])), '+/', '-_'), '=')
            : '';
        return ['tools'=>$selected, 'offset'=>$offset, 'total'=>$total, 'nextCursor'=>$next_cursor,
            'withheld'=>$total - $next, 'bytes'=>$bytes, 'tokens'=>(int) ceil($bytes / self::TOKEN_BYTES_RATIO)];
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
