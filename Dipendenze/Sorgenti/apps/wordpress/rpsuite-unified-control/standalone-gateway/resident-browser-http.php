<?php
declare(strict_types=1);

require_once __DIR__.'/resident-browser-broker.php';
require_once __DIR__.'/resident-browser-evidence.php';

function rpsg_browser_broker(): RpsgResidentBrowserBroker {
    return new RpsgResidentBrowserBroker(rpsg_state_dir());
}

function rpsg_browser_body(int $limit = 262144): array {
    $raw = file_get_contents('php://input',false,null,0,$limit+1);
    if (!is_string($raw) || strlen($raw)>$limit) rpsg_fail('browser_body_too_large','Browser request exceeds its body limit.',413);
    $body = json_decode($raw,true,32);
    if (!is_array($body)) rpsg_fail('browser_body_invalid','A JSON object is required.',400);
    return $body;
}

function rpsg_browser_device_request(array $state, string $route): never {
    $origin = (string)($_SERVER['HTTP_ORIGIN']??'');
    if ($origin!=='' && !preg_match('/^chrome-extension:\/\/[a-p]{32}$/D',$origin)) {
        rpsg_fail('browser_origin_invalid','This endpoint accepts requests from a paired extension.',403);
    }
    if ($origin!=='') {
        header('Access-Control-Allow-Origin: '.$origin);
        header('Access-Control-Allow-Headers: Content-Type, X-PRStudio-Device-Key');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Vary: Origin');
    }
    $method = (string)($_SERVER['REQUEST_METHOD']??'GET');
    if ($method==='OPTIONS') { http_response_code(204); exit; }
    $broker = rpsg_browser_broker();
    $key = (string)($_SERVER['HTTP_X_PRSTUDIO_DEVICE_KEY']??'');
    try {
        if ($method==='POST' && $route==='pair') {
            if (!rpsg_pair_rate_allowed($state)) rpsg_fail('slow_down','Too many pairing attempts.',429);
            $body=rpsg_browser_body(16384);
            $paired=$broker->pair(is_string($body['code']??null)?$body['code']:'',is_string($body['name']??null)?$body['name']:'Browser',(array)($body['capabilities']??[]));
            rpsg_json($paired+['ok'=>true,'api_base'=>rpsg_self_url($state),'canonical_url'=>rpsg_self_url($state)]);
        }
        if ($method==='POST' && $route==='/device/heartbeat') {
            rpsg_json($broker->heartbeatDevice($key,(array)(rpsg_browser_body(65536)['capabilities']??[])));
        }
        if ($method==='GET' && $route==='/tasks/next') rpsg_json($broker->claim($key));
        if ($method==='GET' && $route==='/artifact/screenshot') {
            $broker->heartbeatDevice($key);
            rpsg_json(['writable'=>is_writable(rpsg_state_dir()),'headroom_ok'=>true,'max_artifact_bytes'=>RPSG_BROWSER_EVIDENCE_BYTES]);
        }
        if ($method==='POST' && in_array($route,['/artifact/screenshot','/artifact/browser-evidence'],true)) {
            rpsg_json(rpsg_browser_store_evidence($broker,$key,$route,rpsg_browser_body(8500000)));
        }
        if (preg_match('#^/tasks/([0-9a-f-]{36})(?:/(running|heartbeat|checkpoint|complete|fail|cancel))?$#D',$route,$match)) {
            $operation=$match[2]??'';
            if ($method==='GET' && $operation==='') rpsg_json($broker->deviceTask($key,$match[1]));
            if ($method==='POST' && $operation!=='') {
                // Receipt payloads may be up to 512 KiB after canonical JSON
                // encoding in the broker. Allow bounded wire/envelope overhead
                // without relaxing the broker's semantic payload limit.
                $limit = in_array($operation, ['checkpoint','complete','fail'], true) ? 1048576 : 262144;
                rpsg_json($broker->deviceTransition($key,$match[1],$operation,rpsg_browser_body($limit)));
            }
        }
        rpsg_fail('browser_route_missing','Unsupported browser device route.',404);
    } catch (RpsgResidentBrowserError $error) {
        rpsg_fail($error->errorCode,$error->getMessage(),$error->httpStatus);
    }
}

function rpsg_browser_operations(): array {
    return [
        'browser_tabs'=>['playwright_list_pages',true,[]],
        'browser_open'=>['playwright_new_page',false,['url','expected_final_url','wait_until','timeout_ms']],
        'browser_guest_open'=>['playwright_new_page',false,['url','expected_final_url','wait_until','timeout_ms']],
        'browser_guest_close'=>['playwright_close_context',false,['context_id']],
        'browser_navigate'=>['playwright_goto',false,['tab_id','url','expected_final_url','wait_until','timeout_ms']],
        'browser_reload'=>['playwright_reload',false,['tab_id','action','ignore_cache']],
        'browser_close'=>['playwright_close_page',false,['tab_id']],
        'browser_viewport'=>['playwright_set_viewport',false,['tab_id','width','height','device_scale_factor','mobile','screen_orientation']],
        'browser_screenshot'=>['playwright_screenshot_page',true,['tab_id','format','quality','full_page','region','scale','max_pixels','annotate','max_marks','comparison','viewport']],
        'browser_pdf'=>['playwright_pdf',true,['tab_id','landscape','print_background','scale','margins','header','footer','max_pages']],
        'browser_dom'=>['playwright_dom_snapshot',true,['tab_id','view','selector','properties','max_bytes','max_items','max_chars','offset','interactive_offset','expected_fingerprint']],
        'browser_accessibility'=>['playwright_accessibility_snapshot',true,['tab_id','selector','max_items','max_bytes','offset']],
        'browser_computed_styles'=>['computed_styles',true,['tab_id','selector','target_ref','properties','view']],
        'browser_core_web_vitals'=>['playwright_core_web_vitals',true,['tab_id','view','sample_ms']],
        'browser.studio.page_health'=>['local_studio_run',true,['tab_id']],
        'browser.studio.debug_capture'=>['local_studio_run',true,['tab_id','reload']],
        'browser.studio.inspect_element'=>['local_studio_run',true,['tab_id','query']],
        'browser.studio.responsive_matrix'=>['local_studio_run',true,['tab_id','viewports']],
        'browser_network'=>['playwright_network_idle_report',true,['tab_id','view','sample_ms']],
        'browser_sitemap_crawl'=>['playwright_sitemap_crawl',true,['url','page_size','offset','expected_fingerprint','max_sitemaps']],
        'browser_render_environment'=>['playwright_emulate_media',false,['tab_id','media','color_scheme','reduced_motion','forced_colors','contrast','vision','cpu_rate','capture']],
        'browser_inspect_pseudo_state'=>['playwright_emulate_media',false,['tab_id','selector','target_ref','pseudo_states','properties']],
        'browser_trace'=>['playwright_start_trace',false,['tab_id','action','session_id','sessionId']],
        'browser_video'=>['playwright_start_video',false,['tab_id','action','session_id','sessionId']],
        'browser_wait'=>['playwright_wait_for_selector',true,['tab_id','mode','selector','expected_text','state','url','quiet_ms','timeout_ms']],
        'browser_scroll'=>['playwright_scroll',false,['tab_id','selector','mode','scroll_left','scroll_top','x','y','to','profile_interaction']],
        'browser_click'=>['playwright_click',false,['tab_id','selector','target_ref','button','click_count','profile_interaction']],
        'browser_fill'=>['playwright_fill',false,['tab_id','selector','target_ref','value','profile_interaction']],
        'browser_press'=>['playwright_press',false,['tab_id','selector','target_ref','key','profile_interaction']],
    ];
}

function rpsg_browser_resident_instructions(): string {
    return 'RpConnector controls the paired browser directly. Use prstudio_command operation=browser.pairing.create to issue a one-time pairing code and browser.devices to discover the paired device and exact operations. '
        .'Device online means the extension contacted the gateway recently. Use browser_tabs on that device to check owned tabs. '
        .'For browser_open supply args.url and a stable idempotency_key. RpSuite selects the single online browser, or pass its exact args.device_name or args.device_id. Keep the returned tab_id and device_id together for all tab interactions. '
        .'If several devices are online, resolve the intended device from browser.devices and use browser_tabs on that device before any interaction. Never infer the executor from a tab ID. '
        .'Use browser_guest_open for an exclusive private session when the user has enabled private-window access for RpSuite. Use the returned device_id, tab_id and context_id together, then close it with browser_guest_close. A competing private window blocks new guest work. '
        .'For a known redirect, browser_open and browser_navigate accept exactly one authorized expected_final_url. For a mismatched destination, read the actual URL on the original job before dispatching more input. '
        .'For CDP_SESSION_BUSY or cdp_target_busy_unowned, stop. Keep the original job and tab, check for effects and ask the user to release the other debugger. Never detach it, switch devices or replay input automatically. '
        .'For ELEMENT_NOT_FOUND, SEMANTIC_TARGET_STALE or CDP_TARGET_NOT_STABLE, obtain a fresh observation on the same authorized tab before choosing the next action. '
        .'Follow the original browser_ job ID with prstudio_job. For NETWORK_TIMEOUT inspect error.timeoutStage and reconcile the original action effect before another mutation. '
        .'For CONTROLLED_TAB_CLOSED or TAB_NOT_CONTROLLED, refresh browser_tabs. If a new tab is needed, open it as a new authorized operation with its own idempotency key and use only the verified new tab ID. '
        .'For sitemap inventories use browser_sitemap_crawl with the exact sitemap URL and device_id. Poll each original job, read result.observation.data, and follow next_arguments until has_more is false. Require inventory_complete and a consistent fingerprint. Sitemap inclusion alone does not verify the HTTP status of an individual URL. '
        .'Use browser_viewport with args.tab_id, width and height to verify a CSS viewport. For a screenshot at exact dimensions, use browser_screenshot with args.viewport={width,height} and authorize the emulation. Viewport overrides are restored at job cleanup. '
        .'Read the original image block or rpsuite://resident-evidence resource from the completed job using the same OAuth connection. A dispatch alone does not establish a page effect. '
        .'WordPress capabilities are available through the optional WordPress integration. ';
}

function rpsg_browser_mcp_route(string $tool, array $arguments): ?array {
    if ($tool==='prstudio_health') return ['browser_health',false];
    if (in_array($tool,['prstudio_job','prstudio_cancel','prstudio_recover'],true)) {
        $id=$arguments['job_id']??null;
        if (is_string($id) && preg_match('/^browser_[a-f0-9-]{36}$/D',$id)) return ['job',$tool==='prstudio_cancel'];
        return null;
    }
    if ($tool!=='prstudio_command') return null;
    $operation=$arguments['operation']??'';
    if (!is_string($operation)) return null;
    if ($operation==='browser.pairing.create') return [$operation,true];
    if ($operation==='browser.devices') return [$operation,false];
    $definition=rpsg_browser_operations()[$operation]??null;
    if ($definition) return [$operation,!$definition[1]
        ||($operation==='browser.studio.debug_capture'&&($arguments['args']['reload']??false)===true)
        ||($operation==='browser_screenshot'&&is_array($arguments['args']??null)&&array_key_exists('viewport',$arguments['args']))];
    if (str_starts_with($operation,'browser_') || str_starts_with($operation,'browser.') || ($arguments['domain']??'')==='browser') {
        return ['browser_unsupported',false];
    }
    return null;
}

function rpsg_validate_browser_viewport($viewport, bool $allowOrientation): array {
    $fields=['width','height','device_scale_factor','mobile'];
    if ($allowOrientation) $fields[]='screen_orientation';
    if (!is_array($viewport) || array_diff(array_keys($viewport),$fields)) {
        throw new RpsgResidentBrowserError('browser_viewport_invalid',400,'Supply an exact viewport object with width and height.');
    }
    foreach (['width','height'] as $name) {
        $size=$viewport[$name]??null;
        if (!is_int($size) || $size<240 || $size>7680) {
            throw new RpsgResidentBrowserError('browser_viewport_invalid',400,'Viewport width and height must be integers between 240 and 7680.');
        }
    }
    $scale=$viewport['device_scale_factor']??1;
    if ((array_key_exists('device_scale_factor',$viewport) && !is_int($viewport['device_scale_factor']) && !is_float($viewport['device_scale_factor']))
        || $scale<0.5 || $scale>4 || (array_key_exists('mobile',$viewport) && !is_bool($viewport['mobile']))) {
        throw new RpsgResidentBrowserError('browser_viewport_invalid',400,'Use a device scale factor from 0.5 to 4 and a boolean mobile value.');
    }
    if (array_key_exists('screen_orientation',$viewport)) {
        $orientation=$viewport['screen_orientation'];
        if (!is_array($orientation) || count($orientation)!==2
            || !in_array($orientation['type']??null,['portraitPrimary','portraitSecondary','landscapePrimary','landscapeSecondary'],true)
            || !in_array($orientation['angle']??null,[0,90,180,270],true)) {
            throw new RpsgResidentBrowserError('browser_viewport_invalid',400,'Supply a valid screen orientation type and angle.');
        }
    }
    return $viewport;
}

function rpsg_browser_mcp_result(array $state,string $clientId,string $tool,array $request,array $route): array {
    [$operation,$write]=$route;
    $tenant='rpconnector';
    $owner=rpsg_hash($state,'resident-browser-owner:'.$clientId);
    $broker=rpsg_browser_broker();
    if ($operation==='browser_health') {
        return rpsg_tool_result(['ok'=>true,'status'=>'completed','terminal'=>true,'gateway'=>'rpconnector_resident',
            'browser_devices'=>$broker->devices($tenant,$owner),
            'wordpress_integration_configured'=>rpsg_resident_wordpress_provider()!==null]);
    }
    if ($operation==='browser_unsupported') throw new RpsgResidentBrowserError('browser_action_unsupported',400,'Choose an operation from the independent browser catalog.');
    if ($operation==='job') {
        $id=substr($request['job_id'],8);
        $job=$tool==='prstudio_cancel'?$broker->cancel($tenant,$owner,$id):$broker->job($tenant,$owner,$id);
        return rpsg_browser_job_result($job,$owner);
    }
    if (!empty($request['commands']) || !empty($request['workflow_id']) || ($write && rpsg_read_only_requested($request))) {
        throw new RpsgResidentBrowserError('browser_route_contract',409,'Submit one exact authorized browser operation.');
    }
    if (rpsg_simulation_requested($request)) return rpsg_tool_result(['ok'=>true,'status'=>'planned','terminal'=>true,'operation'=>$operation,'executed'=>false]);
    $args=is_array($request['args']??null)?$request['args']:[];
    if ($operation==='browser.pairing.create') {
        return rpsg_tool_result(['ok'=>true,'terminal'=>true,'status'=>'pairing_ready','endpoint'=>rpsg_self_url($state)]
            +$broker->issuePairing($tenant,$owner));
    }
    if ($operation==='browser.devices') {
        return rpsg_tool_result(['ok'=>true,'terminal'=>true,'status'=>'completed','devices'=>$broker->devices($tenant,$owner),
            'browser_operations'=>array_keys(rpsg_browser_operations())]);
    }
    [$action,,$fields]=rpsg_browser_operations()[$operation];
    $device=$args['device_id']??null;
    $deviceName=$args['device_name']??null;
    $automaticDevice=$operation==='browser_open' && $device===null;
    if ($deviceName!==null && (!$automaticDevice || !is_string($deviceName) || trim($deviceName)==='' || strlen($deviceName)>160)) {
        throw new RpsgResidentBrowserError('browser_device_name_invalid',400,'For browser_open, supply an exact device_name or a device_id.');
    }
    if (!$automaticDevice && (!is_string($device) || !preg_match('/^[a-f0-9-]{36}$/D',$device))) {
        throw new RpsgResidentBrowserError('browser_device_required',400,'Supply the paired device_id from browser.devices.');
    }
    $arguments=array_intersect_key($args,array_flip($fields));
    if (in_array('tab_id',$fields,true) && array_key_exists('context_id',$args)) $arguments['context_id']=$args['context_id'];
    if (array_key_exists('context_id',$arguments) && (!is_string($arguments['context_id'])
        || !preg_match('/\Aguest-[a-f0-9-]{36}\z/D',$arguments['context_id']))) {
        throw new RpsgResidentBrowserError('browser_guest_context_invalid',400,'Supply the original guest context ID.');
    }
    if ($operation==='browser_guest_close' && empty($arguments['context_id'])) {
        throw new RpsgResidentBrowserError('browser_guest_context_required',400,'Supply the original guest context ID.');
    }
    if ($operation==='browser_guest_open') $arguments['_rp_guest']=true;
    if (!in_array($operation,['browser_tabs','browser_open','browser_sitemap_crawl','browser_guest_open','browser_guest_close'],true) && (!is_int($arguments['tab_id']??null)||$arguments['tab_id']<1)) {
        throw new RpsgResidentBrowserError('browser_tab_required',400,'Supply the authorized tab_id.');
    }
    if (in_array($operation,['browser_open','browser_navigate','browser_sitemap_crawl','browser_guest_open'],true)) {
        $url=$arguments['url']??null;
        $target=is_string($url)&&strlen($url)<=4096?parse_url($url):false;
        if (!is_array($target)||!in_array($target['scheme']??null,['http','https'],true)||empty($target['host'])
            ||isset($target['user'])||isset($target['pass'])) {
            throw new RpsgResidentBrowserError('browser_url_required',400,'Supply an HTTP(S) URL without embedded credentials.');
        }
    }
    if (array_key_exists('expected_final_url',$arguments)) {
        $finalUrl=$arguments['expected_final_url'];
        $target=is_string($finalUrl)&&strlen($finalUrl)<=4096?parse_url($finalUrl):false;
        if (!is_array($target)||!in_array($target['scheme']??null,['http','https'],true)||empty($target['host'])
            ||isset($target['user'])||isset($target['pass'])) {
            throw new RpsgResidentBrowserError('browser_destination_invalid',400,'Supply the exact final HTTP(S) URL without embedded credentials.');
        }
    }
    if ($operation==='browser_viewport') {
        rpsg_validate_browser_viewport(array_intersect_key($arguments,array_flip(['width','height','device_scale_factor','mobile','screen_orientation'])),true);
    }
    if ($operation==='browser_screenshot' && array_key_exists('viewport',$arguments)) {
        $arguments['viewport']=rpsg_validate_browser_viewport($arguments['viewport'],false);
    }
    if ($operation==='browser_sitemap_crawl') {
        $arguments['page_size'] ??= 50;
        $arguments['offset'] ??= 0;
        $offset=$arguments['offset'];
        $size=$arguments['page_size'];
        $maxSitemaps=$arguments['max_sitemaps']??25;
        $fingerprint=$arguments['expected_fingerprint']??null;
        if (!is_int($offset)||$offset<0||$offset>50000||!is_int($size)||$size<1||$size>100
            ||!is_int($maxSitemaps)||$maxSitemaps<1||$maxSitemaps>100
            ||($offset>0||$fingerprint!==null)&&(!is_string($fingerprint)||!preg_match('/\A[a-f0-9]{64}\z/D',$fingerprint))) {
            throw new RpsgResidentBrowserError('browser_sitemap_page_invalid',400,'Supply a valid offset, page size and fingerprint from the preceding sitemap page.');
        }
    }
    if ($operation==='browser_wait') {
        $mode=$arguments['mode']??'selector';
        unset($arguments['mode']);
        if (!in_array($mode,['selector','hidden','text','load','url'],true)) throw new RpsgResidentBrowserError('browser_wait_mode_invalid',400,'Unsupported wait condition.');
        if ($mode==='load') $action='playwright_wait_for_load_state';
        if ($mode==='url') $action='playwright_wait_for_url';
        if (in_array($mode,['hidden','text'],true)) $arguments['wait_condition']=$mode;
    }
    if ($operation==='browser_network'&&!in_array($arguments['view']??null,['connections','resources'],true)) {
        throw new RpsgResidentBrowserError('browser_network_view_required',400,'Choose connections or resources; network bodies and credentials are excluded.');
    }
    if ($operation==='browser_render_environment') $arguments['mode']='render_environment';
    if ($operation==='browser_inspect_pseudo_state') $arguments['mode']='inspect_pseudo_state';
    if ($action==='local_studio_run') {
        $arguments=['tab_id'=>$arguments['tab_id'],'operation'=>substr($operation,15),'context_id'=>$arguments['context_id']??null,
            'payload'=>array_diff_key($arguments,['tab_id'=>true])];
    }
    if (in_array($operation,['browser_trace','browser_video'],true)) {
        $requested=$arguments['action']??'';
        if (!in_array($requested,['start','stop'],true)) throw new RpsgResidentBrowserError('browser_capture_action_required',400,'Choose start or stop.');
        unset($arguments['action']);
        $action='playwright_'.$requested.($operation==='browser_trace'?'_trace':'_video');
    }
    $arguments['_prstudio_lane_id']='lane_'.substr($owner,0,32);
    $arguments['_mcp_operation_context']=['read_only'=>!$write];
    $idempotency=$request['idempotency_key']??'';
    if (!is_string($idempotency) || ($write && $idempotency==='')) {
        throw new RpsgResidentBrowserError('browser_idempotency_required',400,'Supply a stable idempotency_key for this write.');
    }
    return rpsg_browser_job_result($broker->submit($tenant,$owner,$device??'',$action,$arguments,$idempotency,$deviceName),$owner);
}
