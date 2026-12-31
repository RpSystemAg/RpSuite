<?php
declare(strict_types=1);
define('PRSTUDIO_UC_TESTING', true);
define('ABSPATH', __DIR__);

function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function sanitize_key($value): string { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }

$root = $argv[1];
foreach (['command-compiler', 'mcp-v5', 'control-plane-v2'] as $name) {
    require "$root/includes/class-prstudio-uc-$name.php";
}
$catalog = json_decode(file_get_contents("$root/contract/command-routes-compact.json"), true, 512, JSON_THROW_ON_ERROR);
$compile = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'compile_control_command');
$read_only = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class, 'compiled_route_read_only');
$fields = array_flip([
    'compiled', 'kind', 'intent', 'executor_lane', 'tool', 'capability', 'handler',
    'read_only', 'mutation', 'destructive', 'site_effect', 'runtime_effect', 'arguments', 'error',
]);
$targets = ['url'=>'http://localhost/qa', 'selector'=>'#qa', 'path'=>'qa/fixture.txt',
    'tab_id'=>51, 'tab_ids'=>51, 'plugin'=>'fixture/plugin.php', 'product_ids'=>71,
    'object_ids'=>71, 'object_id'=>71, 'id'=>71];
$entries = [];
$retiredAliases = [];
$retiredRoutes = array_values(array_filter(array_keys($catalog['routes']),
    static fn($route) => str_starts_with(strtolower($route), 'local.') || str_starts_with(strtolower($route), 'desktop.')));
foreach ($catalog['aliases'] as $alias => $canonical) {
    if (str_starts_with(strtolower($canonical), 'local.') || str_starts_with(strtolower($canonical), 'desktop.')) {
        $retiredAliases[$alias] = $canonical;
        fwrite(STDERR, "FAIL retired alias still advertised: $alias => $canonical" . PHP_EOL);
        continue;
    }
    $item = $catalog['routes'][$canonical] ?? throw new RuntimeException("Catalog target absent: $canonical");
    $target_arg = $item['target_arg'] ?? '';
    $args = match (true) {
        str_starts_with($canonical, 'browser.') => ['tab_id'=>51],
        str_starts_with($canonical, 'commerce.') => ['taxonomy'=>'product_cat','term_id'=>13,'name'=>'Fixture'],
        $canonical === 'wordpress.page.create' => ['title'=>'Fixture'],
        default => [],
    };
    $request = ['args'=>$args];
    if (isset($targets[$target_arg])) {
        $request['targets'] = [$targets[$target_arg]];
    }
    if ($canonical === 'commerce.product.brand.ensure_and_assign') {
        $request['targets'] = [71];
    }
    $reference = $compile->invoke(null, $request + ['operation'=>$canonical]);
    $result = $compile->invoke(null, $request + ['intent'=>$alias]);
    $reference_projection = array_intersect_key($reference, $fields);
    $actual = array_intersect_key($result, $fields);
    $actual_executor_matches = ($result['executor_lane'] ?? null) === $item['executor_lane'];
    $equivalent = $actual == $reference_projection && ($result['intent'] ?? null) === $canonical;
    $mcp = !empty($result['compiled']) && $read_only->invoke(null, $result);
    $canonical_mcp = !empty($reference['compiled']) && $read_only->invoke(null, $reference);
    $admit = !empty($result['compiled']) && PRSTUDIO_UC_Control_Plane_V2::admit('read', $result)['allowed'];
    $canonical_admit = !empty($reference['compiled']) && PRSTUDIO_UC_Control_Plane_V2::admit('read', $reference)['allowed'];
    $is_report = in_array($canonical, ['browser.console.report','browser.network.report','browser.errors.report'], true);
    $pass = !empty($result['compiled']) && $equivalent && $actual_executor_matches
        && $mcp === $canonical_mcp && $admit === $canonical_admit
        && (!$is_report || ($mcp && $admit));
    $entries[] = [
        'alias'=>$alias,'canonical'=>$canonical,'owner'=>$item['executor_lane'],'pass'=>$pass,
        'mcp_read'=>$mcp,'control_read'=>$admit,'contract'=>$actual,
    ];
    if (!$pass) {
        fwrite(STDERR, "FAIL $alias => $canonical, MCP read=" . (int) $mcp . ", plan read=" . (int) $admit . PHP_EOL);
    }
}
$summary = ['aliases'=>count($entries),'canonical_routes'=>count(array_unique(array_column($entries, 'canonical'))),
    'retired_aliases'=>$retiredAliases, 'retired_routes'=>$retiredRoutes,
    'pass'=>count(array_filter($entries,fn($row)=>$row['pass'])),
    'admission_disagreements'=>count(array_filter($entries,fn($row)=>$row['mcp_read'] !== $row['control_read'])),
    'catalog_sha256'=>hash_file('sha256',"$root/contract/command-routes-compact.json"),
    'compiler_sha256'=>hash_file('sha256',"$root/includes/class-prstudio-uc-command-compiler.php")];
$browser_url = 'https://www.iana.org/domains/reserved';
$browser_open = ['domain'=>'browser','operation'=>'browser_open','args'=>['url'=>$browser_url]];
$browser_route = $compile->invoke(null, $browser_open + ['entity'=>'browser']);
foreach (['tab','browser_tab','page'] as $label) {
    $target_route = $compile->invoke(null, $browser_open + ['entity'=>$label]);
    if (empty($target_route['compiled']) || array_intersect_key($target_route, $fields) !== array_intersect_key($browser_route, $fields)
        || $read_only->invoke(null, $target_route)) {
        throw new RuntimeException("Browser open with $label changed the executor or mutation contract");
    }
}
$unrelated = $compile->invoke(null, $browser_open + ['entity'=>'product']);
if (($unrelated['error'] ?? '') !== 'command_entity_route_conflict') {
    throw new RuntimeException('Browser open accepted an unrelated target entity');
}
echo 'PASS browser open accepts equivalent tab targets and rejects conflicting entities', PHP_EOL;
if (isset($argv[2])) {
    $report = fopen($argv[2], 'x') ?: throw new RuntimeException('Cannot open evidence');
    fwrite($report, json_encode(['summary'=>$summary,'entries'=>$entries],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
    fclose($report);
}
echo json_encode($summary, JSON_THROW_ON_ERROR), PHP_EOL;
// The previous 271 alias baseline includes three explicitly retired aliases.
$pass = $summary['aliases'] >= 268 && $summary['pass'] === $summary['aliases']
    && $retiredAliases === [] && $retiredRoutes === [];
if ($pass) {
    echo 'PASS compiler aliases preserve canonical owner, arguments and admission', PHP_EOL;
}
exit($pass ? 0 : 1);
