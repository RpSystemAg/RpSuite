<?php
define('PRSTUDIO_UC_TESTING', true);
define('ABSPATH', __DIR__);
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$value)); }

$root = $argv[1] ?? __DIR__ . '/wordpress';
require $root . '/includes/class-prstudio-uc-command-compiler.php';
require $root . '/includes/class-prstudio-uc-mcp-v5.php';
require $argv[2] . '/includes/class-prstudio-uc-control-plane-v2.php';

function check_playwright($condition, $label) {
    if (!$condition) { throw new RuntimeException($label); }
    echo 'PASS ', $label, PHP_EOL;
}

$work = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'needs_wordpress_work');
$request = array('domain'=>'local','entity'=>'playwright');
foreach (array('launch','navigate','observe','click','fill','press','close') as $operation) {
    $route = PRSTUDIO_UC_Command_Compiler::compile($request + array('operation'=>$operation));
    $read = 'observe' === $operation;
    check_playwright(($route['action'] ?? null) === 'local.playwright.' . $operation && $route['executor_lane'] === 'local_core', "exact route for $operation");
    check_playwright($route['read_only'] === $read && $route['mutation'] !== $read, "effect for $operation");
    check_playwright(PRSTUDIO_UC_Control_Plane_V2::admit('read', $route)['allowed'] === $read, "read admission for $operation");
    check_playwright(PRSTUDIO_UC_Control_Plane_V2::admit('write', $route)['allowed'], "execute admission for $operation");
    check_playwright($work->invoke(null, $route, array()) === in_array($operation, array('click','fill','press'), true), "WordPress work isolation for $operation");
}
$bad = PRSTUDIO_UC_Command_Compiler::compile($request + array('operation'=>'evaluate'));
check_playwright(empty($bad['compiled']) && ($bad['error'] ?? null) === 'local_playwright_operation_unknown', 'unknown operation does not fall through to browser or shell');
