<?php
declare(strict_types=1);
define('PRSTUDIO_UC_TESTING', true);
define('ABSPATH', __DIR__);
function sanitize_key($value): string { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$value)); }
function demand(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
$root = $argv[1];
require $root . '/includes/class-prstudio-uc-mcp-v5.php';
$manifest = json_decode(gzdecode(file_get_contents($root.'/runtime/workflows/manifest.json.gz')), true, 512, JSON_THROW_ON_ERROR);
require_once $root . '/includes/class-prstudio-uc-enterprise-workflows.php';
$normalize = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'normalize_tool_arguments');
$args = $normalize->invoke(null, 'prstudio_workflow', ['action'=>'catalog','limit'=>5]);
$first = PRSTUDIO_UC_Enterprise_Workflows::catalog($args);
demand($first['returned'] === 5 && $first['next_offset'] === 5
    && $first['matched'] === $manifest['workflow_count']
    && $first['filters']['execution_mode'] === '', 'The default public catalog filtered out actual workflows');
$second = PRSTUDIO_UC_Enterprise_Workflows::catalog($args + ['offset'=>$first['next_offset']]);
demand($second['returned'] === 5 && $second['next_offset'] === 10
    && !array_intersect(array_column($first['items'], 'id'), array_column($second['items'], 'id')),
    'Public workflow catalog pagination repeats or drops its page boundary');
$only = $normalize->invoke(null, 'prstudio_workflow', ['action'=>'catalog','execution_mode'=>'planner_assisted','limit'=>5]);
$filtered = PRSTUDIO_UC_Enterprise_Workflows::catalog($only);
demand($filtered['matched'] > 0 && $filtered['matched'] < $first['matched']
    && array_unique(array_column($filtered['items'], 'execution_mode')) === ['planner_assisted'],
    'Explicit workflow filters must still apply');
demand($normalize->invoke(null, 'prstudio_execute', [])['execution_mode'] === 'sync',
    'Capability execution lost its sync default');
echo "PASS default workflow discovery, pagination and explicit execution-mode filtering\n";
