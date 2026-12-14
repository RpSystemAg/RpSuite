<?php
declare(strict_types=1);

function rpsg_resident_mode(): bool {
    return trim((string)getenv('RPSUITE_GATEWAY_STATE_DIR')) !== '';
}

function rpsg_resident_wordpress_provider(): ?array {
    $url=trim((string)getenv('RPSUITE_WORDPRESS_MCP_URL'));
    $secret=trim((string)getenv('RPSUITE_WORDPRESS_BRIDGE_SECRET'));
    $target=parse_url($url);
    if (!is_array($target)||($target['scheme']??'')!=='https'||empty($target['host'])
        ||isset($target['user'])||isset($target['pass'])||isset($target['fragment'])
        ||!preg_match('/^[a-f0-9]{64}$/D',$secret)) return null;
    return ['legacy_mcp_url'=>$url,'secret'=>$secret];
}

function rpsg_resident_state_dir(): string {
    $configured = trim((string)getenv('RPSUITE_GATEWAY_STATE_DIR'));
    $path = realpath($configured);
    $documentRoot = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    if ($path === false || $documentRoot === false || !is_dir($path) || is_link($configured)) {
        rpsg_fail('resident_state_path_invalid', 'Configure an existing private gateway state directory.', 503);
    }
    $normalize = static fn(string $value): string => rtrim(str_replace('\\','/',$value),'/');
    $statePath = $normalize($path);
    $publicPath = $normalize($documentRoot);
    if (DIRECTORY_SEPARATOR === '\\') {
        $statePath = strtolower($statePath);
        $publicPath = strtolower($publicPath);
    }
    if ($statePath === '' || $publicPath === '' || $statePath === $publicPath || str_starts_with($statePath,$publicPath.'/')) {
        rpsg_fail('resident_state_path_invalid', 'Gateway state must be outside the public document root.', 503);
    }
    return $path;
}

function rpsg_resident_approval_consume(array $state, string $code): bool {
    $code = strtoupper(trim($code));
    if (!preg_match('/^RPSG-APPROVAL-[A-F0-9]{32}$/D',$code)) return false;
    $path = rpsg_state_dir().DIRECTORY_SEPARATOR.'resident-approval.json';
    $lockPath = rpsg_state_dir().DIRECTORY_SEPARATOR.'resident-approval.lock';
    if (is_link($path) || is_link($lockPath)) return false;
    $lock = @fopen($lockPath,'c+b');
    if (!is_resource($lock)) return false;
    try {
        if (!flock($lock,LOCK_EX)) return false;
        $raw = @file_get_contents($path,false,null,0,4097);
        $approval = is_string($raw) && strlen($raw)<=4096 ? json_decode($raw,true) : null;
        if (!is_array($approval) || ($approval['schema']??null)!==1 || (int)($approval['expires_at']??0)<time()
            || !hash_equals((string)($approval['verifier']??''),rpsg_hash($state,'resident-approval:'.$code))) return false;
        return @unlink($path);
    } finally {
        flock($lock,LOCK_UN);
        fclose($lock);
    }
}

function rpsg_resident_authorize(array $state): never {
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (!in_array($method,['GET','POST'],true)) rpsg_fail('method_not_allowed','Use GET or POST.',405);
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($method==='POST' && $origin!=='' && $origin!==(string)($state['issuer']??'')) {
        rpsg_fail('invalid_origin','Approval must come from the gateway origin.',403);
    }
    $parameters = $method==='POST' ? $_POST : $_GET;
    $names = ['response_type','client_id','redirect_uri','scope','code_challenge','code_challenge_method','resource','state'];
    $request = [];
    foreach ($names as $name) {
        $request[$name] = $parameters[$name] ?? '';
        if (!is_string($request[$name]) || strlen($request[$name])>2048 || preg_match('/[\x00-\x1f\x7f]/',$request[$name])) {
            rpsg_fail('invalid_request','Invalid OAuth authorization parameter.');
        }
    }
    $client = $state['clients'][$request['client_id']] ?? null;
    $resource = $request['resource']!=='' ? $request['resource'] : rpsg_self_url($state);
    $scope = rpsg_scope($request['scope']!=='' ? $request['scope'] : 'prstudio.read');
    if ($request['response_type']!=='code' || $request['code_challenge_method']!=='S256'
        || !preg_match('/^[A-Za-z0-9_-]{43}$/D',$request['code_challenge'])
        || !is_array($client) || !in_array($request['redirect_uri'],(array)($client['redirect_uris']??[]),true)
        || !rpsg_redirect_valid($request['redirect_uri']) || !rpsg_resource_equivalent($state,$resource,rpsg_self_url($state))
        || array_diff(explode(' ',$scope),explode(' ',(string)($client['scope']??'')))) {
        rpsg_fail('invalid_request','OAuth client, redirect, resource, scope or PKCE verification failed.');
    }
    if ($method==='GET') {
        $escape = static fn(string $value): string => htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; form-action 'self'; frame-ancestors 'none'");
        echo '<!doctype html><meta charset="utf-8"><title>RpConnector authorization</title><h1>Authorize RpConnector</h1>',
            '<p>Client: ',$escape((string)$client['client_name']),'</p><p>Permissions: ',$escape($scope),'</p>',
            '<form method="post" action="',$escape(rpsg_url($state,['oauth'=>'authorize'])),'">';
        foreach ($request as $name=>$value) echo '<input type="hidden" name="',$name,'" value="',$escape($value),'">';
        echo '<label>One-time approval code <input type="password" name="approval" required maxlength="46"></label> <button>Authorize</button></form>';
        exit;
    }
    if (!rpsg_pair_rate_allowed($state)) rpsg_fail('slow_down','Too many approval attempts.',429);
    if (!is_string($parameters['approval']??null) || !rpsg_resident_approval_consume($state,$parameters['approval'])) {
        rpsg_fail('access_denied','The one-time approval has expired or is invalid.',403);
    }
    $id = rpsg_id(10);
    $code = 'prstudio_ac_'.$id.'_'.rpsg_id(32);
    $created = rpsg_with_state(static function(array &$current)use($request,$resource,$scope,$id,$code): bool{
        if (!isset($current['clients'][$request['client_id']])) return false;
        $current['codes'][$id]=[
            'hash'=>rpsg_hash($current,$code),'expires_at'=>time()+RPSG_CODE_TTL,'client_id'=>$request['client_id'],
            'redirect_uri'=>$request['redirect_uri'],'resource'=>$resource,'code_challenge'=>$request['code_challenge'],
            'generation'=>(int)($current['generation']??1),'scope'=>$scope,'renewable'=>in_array('offline_access',explode(' ',$scope),true),
        ];
        return true;
    },true);
    if ($created!==true) rpsg_fail('temporarily_unavailable','Authorization could not be persisted.',503);
    $redirect = $request['redirect_uri'];
    $response = ['code'=>$code,'iss'=>(string)$state['issuer']];
    if ($request['state']!=='') $response['state']=$request['state'];
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('Location: '.$redirect.(str_contains($redirect,'?')?'&':'?').http_build_query($response,'','&',PHP_QUERY_RFC3986),true,303);
    exit;
}
