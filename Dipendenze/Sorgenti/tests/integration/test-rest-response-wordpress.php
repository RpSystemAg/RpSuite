<?php
// Checks response metadata against real WordPress dispatch on a disposable site.
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require $argv[1];
if (wp_get_environment_type() !== 'local' ||
    !in_array(wp_parse_url(home_url(), PHP_URL_HOST), ['localhost','127.0.0.1','[::1]'], true)) {
    throw new RuntimeException('Disposable loopback WordPress only');
}

function demand_rest_response(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException($label);
    echo 'PASS ', $label, PHP_EOL;
}

$route = '/wp/v2/rpsuite-rest-fixture-items';
add_action('rest_api_init', static function () use ($route): void {
    register_rest_route('wp/v2', '/rpsuite-rest-fixture-items', [
        'methods'=>['GET','POST'], 'permission_callback'=>'__return_true',
        'callback'=>static function (WP_REST_Request $request) use ($route): WP_REST_Response {
            $page = (int)($request->get_param('page') ?? 1);
            if ($request->get_method() === 'POST' || $request->get_param('limited')) {
                return new WP_REST_Response(['code'=>'fixture_limit'], 429, ['Retry-After'=>'15']);
            }
            if ($request->get_param('unavailable')) {
                return new WP_REST_Response(['code'=>'fixture_unavailable'], 503,
                    ['Retry-After'=>gmdate('D, d M Y H:i:s', time()+30) . ' GMT']);
            }
            if ($request->get_param('external_link')) {
                return new WP_REST_Response([], 200,
                    ['Link'=>'<https://external.invalid/items?page=2>; rel="next"']);
            }
            if ($request->get_param('link_only')) {
                $link = '<' . add_query_arg('page', $page+1, rest_url(ltrim($route,'/'))) . '>';
                return new WP_REST_Response([], 200, ['Link'=>$link . '; rel="next"']);
            }
            $headers = ['X-WP-Total'=>'5','X-WP-TotalPages'=>'3','ETag'=>'"fixture-v1"',
                'Set-Cookie'=>'fixture=discard','Authorization'=>'Bearer discard'];
            if ($request->has_param('offset')) {
                $ids = array_slice(range(1,5), (int)$request->get_param('offset'), (int)($request->get_param('per_page') ?? 2));
                return new WP_REST_Response(array_map(static fn($id)=>['id'=>$id],$ids),200,$headers);
            }
            if ($page < 3) {
                $headers['Link'] = '<' . add_query_arg('page', $page+1, rest_url(ltrim($route,'/'))) . '>; rel="next"';
            }
            return new WP_REST_Response($page === 3 ? [['id'=>5]] : [['id'=>2*$page-1],['id'=>2*$page]], 200, $headers);
        },
    ]);
});

$proxy = new ReflectionMethod(WPAIB_REST::class, 'proxy_internal_rest');
$executor = new ReflectionMethod(PRSTUDIO_UC_Complete_Action_Executor::class, 'rest');
$callers = [
    'WordPress proxy'=>static fn($method,$query) => $proxy->invoke(null, $method, $route, ['query'=>$query]),
    'WordPress/WooCommerce internal REST'=>static fn($method,$query) => $executor->invoke(null, $method, $route, $query),
];
foreach ($callers as $name=>$call) {
    $page = $call('GET', ['page'=>1,'per_page'=>2,'_fields'=>'id']);
    demand_rest_response($page['pagination'] === ['page'=>1,'total'=>5,'total_pages'=>3,'has_more'=>true,
        'next_query'=>['page'=>2,'per_page'=>2,'_fields'=>'id']], "$name preserves total and the exact continuation filters");
    demand_rest_response($page['headers'] === ['x-wp-total'=>'5','x-wp-totalpages'=>'3','etag'=>'"fixture-v1"'],
        "$name keeps ETag and omits sensitive headers");
    $ids = array_column($page['data'],'id');
    for ($next = 2; $next <= 3 && !empty($page['pagination']['next_query']); $next++) {
        $page = $call('GET',$page['pagination']['next_query']);
        array_push($ids,...array_column($page['data'],'id'));
    }
    demand_rest_response($ids === [1,2,3,4,5] && $page['pagination']['has_more'] === false,
        "$name reads the complete collection across three pages");
    $segment = $call('GET',['page'=>2,'offset'=>1,'per_page'=>2,'_fields'=>'id']);
    demand_rest_response(array_column($segment['data'],'id') === [2,3]
        && ($segment['pagination']['offset'] ?? null) === 1
        && ($segment['pagination']['has_more'] ?? null) === true
        && ($segment['pagination']['next_query'] ?? null) === ['offset'=>3,'per_page'=>2,'_fields'=>'id'],
        "$name advances an offset query using the actual slice and preserves its filters");
    $tail = $call('GET',$segment['pagination']['next_query']);
    demand_rest_response(array_column($tail['data'],'id') === [4,5]
        && ($tail['pagination']['has_more'] ?? null) === false
        && !isset($tail['pagination']['next_query']), "$name recognizes the end of the offset collection");
    $empty = $call('GET',['offset'=>1,'per_page'=>0]);
    demand_rest_response(array_key_exists('has_more',$empty['pagination']) && $empty['pagination']['has_more'] === null
        && !isset($empty['pagination']['next_query']), "$name never repeats a cursor when the current slice makes zero progress");
    demand_rest_response(!isset($call('GET',['_wpnonce'=>'fixture-placeholder'])['pagination']['next_query']),
        "$name does not copy an authentication query parameter into a continuation");
    demand_rest_response(!isset($call('GET',['external_link'=>true])['pagination']),
        "$name ignores an off-origin continuation");
    demand_rest_response(($call('GET',['link_only'=>true])['pagination']['next_query']['page'] ?? null) === 2,
        "$name supports an exact same-route Link without WordPress totals");
    $rate = $call('GET',['limited'=>true])->get_error_data();
    demand_rest_response($rate['status'] === 429 && $rate['headers']['retry-after'] === '15'
        && $rate['retry_after_ms'] === 15000 && $rate['retryable'] === true, "$name preserves 429 cooldown");
    $out = $call('GET',['unavailable'=>true])->get_error_data();
    demand_rest_response($out['status'] === 503 && $out['retry_after_ms'] >= 28000 &&
        $out['retry_after_ms'] <= 30000, "$name parses HTTP-date cooldown in 503");
    $write = $call('POST',[])->get_error_data();
    demand_rest_response($write['retry_after_ms'] === 15000 && $write['retryable'] === false,
        "$name provides cooldown without authorizing replay of a write");
    PRSTUDIO_UC_Execution_Guard::enter(['read_only'=>true]);
    try {
        $blocked = $call('POST',[]);
        demand_rest_response(is_wp_error($blocked) && $blocked->get_error_code() === 'prstudio_executor_write_forbidden',
            "$name keeps mutating requests behind the write guard");
    } finally {
        PRSTUDIO_UC_Execution_Guard::leave();
    }
}
$error_response = new ReflectionMethod(WPAIB_REST::class,'control_error_response');
$rate_error = $callers['WordPress proxy']('GET',['limited'=>true]);
$wrapped = $error_response->invoke(null,$rate_error);
demand_rest_response($wrapped->get_status() === 429 &&
    (array_change_key_case($wrapped->get_headers(),CASE_LOWER)['retry-after'] ?? '') === '15',
    'outer WordPress REST route forwards the Retry-After header');
$tool_error = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'tool_error');
$mcp = $tool_error->invoke(null,$rate_error)['structuredContent'];
demand_rest_response(($mcp['error']['details']['retry_after_ms'] ?? 0) === 15000 && $mcp['error']['retryable'] === true,
    'MCP caller receives the cooldown in the structured error');
