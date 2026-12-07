<?php
declare(strict_types=1);

define('PRSTUDIO_UC_TESTING', true);
require $argv[1] . '/includes/class-prstudio-uc-mcp-toolchain.php';

final class WP_Error {
    public function __construct(public string $code, public string $message, public array $details) {}
}

function expect_budget(bool $condition, string $test): void {
    if (!$condition) { throw new RuntimeException($test); }
    echo "PASS {$test}\n";
}

$query = static fn(array $arguments) => PRSTUDIO_UC_MCP_Toolchain::postgres_query($arguments);
$page = $query(['sql'=>'SELECT id, title FROM audit_products WHERE id >= ? ORDER BY id;', 'params'=>[1], 'limit'=>2]);
expect_budget(is_array($page) && ($page['rows'][1]['title'] ?? '') === 'Prodotto β' && $page['truncated'], 'PostgreSQL parameters, UTF-8 and truncated page');
$exact = $query(['sql'=>'WITH selected AS (SELECT id FROM audit_products WHERE id >= ?) SELECT id FROM selected ORDER BY id', 'params'=>[2], 'limit'=>2]);
expect_budget(is_array($exact) && $exact['count'] === 2 && !$exact['truncated'], 'PostgreSQL exact page is complete');
$mode = $query(['sql'=>"SELECT current_setting('transaction_read_only') AS mode"]);
expect_budget(is_array($mode) && ($mode['rows'][0]['mode'] ?? '') === 'on', 'PostgreSQL transaction uses read-only mode');
$plan = $query(['sql'=>'EXPLAIN SELECT id FROM audit_products']);
expect_budget(is_array($plan) && $plan['count'] > 0, 'PostgreSQL EXPLAIN remains usable');
$empty = $query(['sql'=>'SELECT id FROM audit_products WHERE id < 0']);
if ($empty instanceof WP_Error) {
    throw new RuntimeException('PostgreSQL empty page returned ' . $empty->code . ' on PHP ' . PHP_VERSION);
}
expect_budget(is_array($empty) && $empty['rows'] === [] && !$empty['truncated'], 'PostgreSQL empty page is valid');
$write = $query(['sql'=>"UPDATE audit_products SET title = 'changed'"]);
expect_budget($write instanceof WP_Error && $write->code === 'toolchain_postgres_query_denied', 'PostgreSQL write request is denied');
$large = $query(['sql'=>"SELECT repeat('x', 65537) AS cell"]);
expect_budget($large instanceof WP_Error && $large->code === 'toolchain_postgres_result_budget', 'oversized PostgreSQL cell fails with a bounded error');
$time = $query(['sql'=>'SELECT pg_sleep(0.9)', 'timeout_ms'=>500]);
expect_budget($time instanceof WP_Error && $time->code === 'toolchain_postgres_query_timeout', 'PostgreSQL statement deadline is enforced by the database');
$after = $query(['sql'=>'SELECT count(*) AS count FROM audit_products']);
expect_budget(is_array($after) && (int) $after['rows'][0]['count'] === 3, 'successful read after a cancelled query');
