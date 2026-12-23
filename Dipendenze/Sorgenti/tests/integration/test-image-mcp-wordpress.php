<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli' || !in_array($argc,[3,4],true)) exit(2);
require $argv[1];
if (wp_get_environment_type()!=='local' || !in_array(wp_parse_url(home_url(),PHP_URL_HOST),['localhost','127.0.0.1','[::1]'],true)) {
    throw new RuntimeException('Disposable loopback WordPress only');
}
function verify_image_wire(bool $ok,string $description): void {
    if (!$ok) throw new RuntimeException($description);
    echo 'PASS ', $description, PHP_EOL;
}
$raw=file_get_contents($argv[2]);
$dimensions=getimagesizefromstring($raw);
$digest=hash('sha256',$raw);
verify_image_wire($dimensions['mime']==='image/jpeg','fixture contains valid Chromium JPEG pixels');
$auth=['client_id'=>'image-fixture-'.wp_generate_uuid4(),'scope'=>'prstudio.read prstudio.write'];
$another=['client_id'=>'different-image-fixture','scope'=>'prstudio.read'];
$owner=(new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'owner_hash'))->invoke(null,$auth);
$rpc=new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'dispatch_rpc');
$invoke=static function(string $tool,array $args,array $auth)use($rpc):array {
    $wire=$rpc->invoke(null,['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>$tool,'arguments'=>$args]],$auth);
    return $wire['result']??[];
};
$caps=['browserFamily'=>'chrome','deviceRole'=>'browser_executor','browserTaskExecutor'=>true];
$dispatch=new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'browser_dispatch');
foreach ([
    ['playwright_set_locale',['locale'=>'fr-FR']],
    ['playwright_set_timezone',['timezone'=>'Asia/Tokyo']],
    ['playwright_emulate_media',['mode'=>'render_environment','timezone_id'=>'Asia/Tokyo','media'=>'print']],
] as [$action,$options]) {
    $unsupported=$dispatch->invoke(null,$action,$options);
    verify_image_wire(is_wp_error($unsupported)&&$unsupported->get_error_code()==='emulation_internationalization_unavailable'
        &&$unsupported->get_error_data()['executed']===false,$action.' declines trusted-only emulation before dispatch');
}
$paired=PRSTUDIO_UC_Store::create_device('JPEG fixture browser',$caps);
$device=$paired['device_id'];
$otherDevice=PRSTUDIO_UC_Store::create_device('Other fixture browser',$caps);
$browserRequest=static function(string $method,string $route,string $key,array $body=[]):WP_REST_Response {
    $request=new WP_REST_Request($method,'/prstudio-unified/v1'.$route);
    $request->set_header('X-PRStudio-Device-Key',$key);
    $request->set_body_params($body);
    return rest_do_request($request);
};
foreach ([
    ['browser_computed_styles',['view'=>'node','selector'=>'#fixture']],
    ['browser_core_web_vitals',['view'=>'memory','sample_ms'=>250]],
    ['browser_screenshot',['comparison'=>['mode'=>'baseline']]],
    ['browser_wait',['mode'=>'load','state'=>'network_idle','quiet_ms'=>500]],
    ['browser_wait',['mode'=>'text','selector'=>'#fixture','expected_text'=>'Ready for QA']],
    ['browser_wait',['mode'=>'hidden','selector'=>'#fixture']],
] as [$operation,$options]) {
    $job=$invoke('prstudio_command',['operation'=>$operation,'read_only'=>true,
        'args'=>array_merge(['device_id'=>$device,'tab_id'=>81],$options)],$auth);
    $jobId=(string)($job['structuredContent']['task_id']??'');
    $jobClaim=$browserRequest('GET','/tasks/next',$paired['device_key'])->get_data()['task']??[];
    $routed=$options;
    $mode=$routed['mode']??null;
    unset($routed['mode']);
    if(in_array($mode,['text','hidden'],true))$routed['wait_condition']=$mode;
    verify_image_wire(wp_is_uuid($jobId)&&($jobClaim['task_uuid']??'')===$jobId
        &&array_intersect_key($jobClaim['arguments'],$routed)==$routed
        &&($operation!=='browser_wait'||$jobClaim['action']===($mode==='load'?'playwright_wait_for_load_state':'playwright_wait_for_selector')),
        $operation.' carries its diagnostic arguments through the connector and original browser job');
    $jobRunning=$browserRequest('POST',"/tasks/$jobId/running",$paired['device_key'],['lease_token'=>$jobClaim['lease_token']]);
    $closed=$browserRequest('POST',"/tasks/$jobId/complete",$paired['device_key'],
        ['lease_token'=>$jobClaim['lease_token'],'result'=>['verified'=>true,'ok'=>true,'tabId'=>81]]);
    verify_image_wire($jobRunning->get_status()===200&&$closed->get_status()===200,$operation.' accepts the result on the leased job');
}
$ambiguous=$invoke('prstudio_command',['operation'=>'browser_screenshot','read_only'=>true,
    'args'=>['tab_id'=>81,'format'=>'jpeg']],$auth);
verify_image_wire(($ambiguous['isError']??false)&&($ambiguous['structuredContent']['error']['code']??'')==='prstudio_browser_executor_ambiguous',
    'a browser-local tab ID cannot select an executor when more than one paired browser is online');
$ambiguousResult=$ambiguous['structuredContent'];
verify_image_wire(($ambiguousResult['executed']??null)===false
    &&($ambiguousResult['mutated']??null)===false
    &&($ambiguousResult['next_action']['tool']??'')==='prstudio_command'
    &&($ambiguousResult['next_action']['arguments']['operation']??'')==='browser_status'
    &&($ambiguousResult['error']['details']['required_arguments']??[])===['device_id'],
    'ambiguous executor returns a read-only discovery continuation and confirms no dispatch');
$submitted=$invoke('prstudio_command',['operation'=>'browser_screenshot','read_only'=>true,
    'args'=>['device_id'=>$device,'tab_id'=>81,'format'=>'jpeg']],$auth);
$taskId=(string)($submitted['structuredContent']['task_id']??'');
verify_image_wire(wp_is_uuid($taskId)&&empty($submitted['isError']),'public MCP submits a screenshot job to the explicitly selected browser');
$unauthorized=$browserRequest('GET','/tasks/next','invalid-device-key');
verify_image_wire($unauthorized->get_status()===401,'an invalid device key cannot access the extension queue');
$foreignQueue=$browserRequest('GET','/tasks/next',$otherDevice['device_key']);
verify_image_wire($foreignQueue->get_status()===200&&empty($foreignQueue->get_data()['task']),'a different browser cannot claim the screenshot job');
$claim=$browserRequest('GET','/tasks/next',$paired['device_key']);
$claimed=$claim->get_data()['task']??[];
verify_image_wire($claim->get_status()===200&&($claimed['task_uuid']??'')===$taskId&&$claimed['action']==='playwright_screenshot_page'
    &&(int)$claimed['arguments']['tab_id']===81&&$claimed['arguments']['format']==='jpeg',
    'the selected browser receives the original job with its exact tab and format over REST');
$lease=$claimed['lease_token'];
$running=$browserRequest('POST',"/tasks/$taskId/running",$paired['device_key'],['lease_token'=>$lease]);
verify_image_wire($running->get_status()===200,'the selected browser can acknowledge the leased job');
$stored=$browserRequest('POST','/artifact/screenshot',$paired['device_key'],[
    'task_id'=>$taskId,'image'=>'data:image/jpeg;base64,'.base64_encode($raw)]);
$artifact=$stored->get_data();
verify_image_wire(is_array($artifact)&&$artifact['sha256']===$digest,'private screenshot store keeps the exact capture hash');
$result=[
    'verified'=>true,'ok'=>true,'tabId'=>81,'stepType'=>'screenshot','artifact'=>$artifact,'image'=>null,
];
$foreignCompletion=$browserRequest('POST',"/tasks/$taskId/complete",$otherDevice['device_key'],['lease_token'=>$lease,'result'=>$result]);
verify_image_wire($foreignCompletion->get_status()===409,'a different browser cannot complete the job with the original lease');
$completed=$browserRequest('POST',"/tasks/$taskId/complete",$paired['device_key'],['lease_token'=>$lease,'result'=>$result]);
verify_image_wire($completed->get_status()===200,'the selected browser completes the original job through REST');
$wire=$invoke('prstudio_job',['job_id'=>$taskId],$auth);
$pixel=$wire['content'][1]??[];
verify_image_wire(($pixel['type']??'')==='image'&&$pixel['mimeType']==='image/jpeg'&&base64_decode($pixel['data'],true)===$raw,
    'browser task delivers the original JPEG through the actual public MCP response formatter');
verify_image_wire(($wire['structuredContent']['image_delivery']['sha256']??'')===$digest&&$wire['structuredContent']['image_delivery']['available'],
    'MCP status explicitly confirms the present image block');
$denied=$invoke('prstudio_job',['job_id'=>$taskId],$another);
verify_image_wire(count($denied['content']??[])===1&&($denied['isError']??false),'another OAuth client receives no screenshot pixels');
$formatter=(new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'tool_success'));
$borrowed=$formatter->invoke(null,['status'=>'completed','task_id'=>wp_generate_uuid4(),'artifact'=>$artifact],'prstudio_job','',$auth);
verify_image_wire(count($borrowed['content'])===1&&!$borrowed['structuredContent']['image_delivery']['available'],'a different task cannot relabel a valid image');

$upload=wp_upload_bits('rp-mcp-image-'.wp_generate_uuid4().'.jpg',null,$raw);
verify_image_wire(empty($upload['error']),'fixture uploaded through WordPress media storage');
$id=wp_insert_attachment(['post_mime_type'=>'image/jpeg','post_title'=>'RP MCP JPEG fixture','post_status'=>'inherit'],$upload['file']);
$media=$invoke('prstudio_command',['operation'=>'media.image.read','read_only'=>true,'args'=>['attachment_id'=>$id]],$auth);
verify_image_wire(($media['content'][1]['type']??'')==='image'&&base64_decode($media['content'][1]['data'],true)===$raw,
    'attachment ID returns lossless original image bytes as MCP image content');
verify_image_wire(!str_contains($media['content'][0]['text'],base64_encode($raw)),'photo bytes are only in the image block');
$binary=PRSTUDIO_UC_File_Engine::read(['path'=>$upload['file'],'max_bytes'=>1048576]);
verify_image_wire($binary['encoding']==='base64'&&$binary['sha256']===$digest&&base64_decode($binary['content'],true)===$raw,
    'generic binary file read has lossless encoding and matching hash');
$binaryWire=$invoke('prstudio_command',['operation'=>'files.read','operation_kind'=>'capability','read_only'=>true,'args'=>['path'=>$upload['file'],'max_bytes'=>16384]],$auth);
$fileResult=$binaryWire['structuredContent']['data']??[];
verify_image_wire(($fileResult['encoding']??'')==='base64'&&base64_decode($fileResult['content'],true)===substr($raw,0,16384),
    'file route preserves the binary encoding through MCP');
$binary_packet=static fn(string $bytes):array=>['path'=>'fixture.bin','encoding'=>'base64','bytes'=>strlen($bytes),
    'page_sha256'=>hash('sha256',$bytes),'content'=>base64_encode($bytes)];
$looks_like_token='ghp'.str_repeat('A',29);
$encoded='////'.$looks_like_token;
$page=$binary_packet(base64_decode($encoded,true));
verify_image_wire($page['content']===$encoded&&!PRSTUDIO_UC_Context_Leak_Gauge::blocking_verdict(['result'=>$page])['blocked'],
    'a token-shaped substring in transport Base64 is not treated as a credential');
$page['page_sha256']=str_repeat('0',64);
verify_image_wire(PRSTUDIO_UC_Context_Leak_Gauge::blocking_verdict(['result'=>$page])['blocked'],'wrong page hash does not select binary validation');
$secret='SecretFixtureValue789';
verify_image_wire(PRSTUDIO_UC_Context_Leak_Gauge::blocking_verdict(['result'=>$binary_packet("\xff\0$secret\0")],['known_secrets'=>[$secret]])['blocked'],
    'real known credentials inside valid binary transport remain blocked');
verify_image_wire(PRSTUDIO_UC_Context_Leak_Gauge::blocking_verdict(['result'=>$binary_packet("\xff\0Bearer $looks_like_token\0")])['blocked'],
    'credential patterns are checked in decoded bytes');
$text = 'Fixture Bearer fixture-only-credential and rest of text';
$encoded_hash = hash('sha256', $text);
$filtered = $formatter->invoke(null, ['path'=>'fixture.txt', 'encoding'=>'utf-8', 'bytes'=>strlen($text),
    'page_sha256'=>$encoded_hash, 'delivered_sha256'=>$encoded_hash, 'content'=>$text, 'redacted'=>false,
    'complete'=>true], 'prstudio_command', '', $auth)['structuredContent'];
$filtered = $filtered['data'] ?? $filtered['result'];
verify_image_wire($filtered['redacted'] && $filtered['page_sha256'] === $encoded_hash
    && $filtered['delivered_sha256'] === hash('sha256', $filtered['content']) && !str_contains($filtered['content'], 'fixture-only-credential'),
    'sanitized file pages flag redaction and report the checksum of the delivered text');
$offset=0;
$assembled='';
do {
    $read=$invoke('prstudio_command',['operation'=>'legacy.data-storage.files-manage.read','operation_kind'=>'capability','read_only'=>true,
        'args'=>['path'=>$upload['file'],'offset'=>$offset,'length'=>65536]],$auth);
    $part=$read['structuredContent']['data']??[];
    while (isset($part['result'])&&is_array($part['result'])) $part=$part['result'];
    $page=base64_decode($part['content']??'',true);
    verify_image_wire(!$read['isError']&&($part['encoding']??'')==='base64'&&$page!==false&&strlen($page)>0
        && ($part['offset']??null)===$offset&&($part['page_sha256']??'')===hash('sha256',$page),
        'native MCP file page has the exact bytes at offset '.$offset);
    $assembled.=$page;
    $offset=$part['next_offset'];
} while (empty($part['complete']) && $offset<strlen($raw));
verify_image_wire($assembled===$raw&&!empty($part['complete']),'MCP file pagination reconstructs the exact original bytes');
// Real VP8/WebM fixture generated from three colored WebP frames; independently decoded with FFmpeg.
$video=base64_decode('GkXfo59ChoEBQveBAULygQRC84EIQoKEd2VibUKHgQJChYECGFOAZ0E9FUmpZqYq17GDD0JATYCHUnBTdWl0ZVdBh1JwU3VpdGVEiYhAgsAAAAAAABZUrmuerpzXgQFzxYEBg4EBnIEAhoVWX1ZQOOCGsIFAuoEwH0O2dcnngQCjxIEAAICQAwCdASpAADAAPpVKoUylpCMiIqgAsBKJZwB2AAAqNMY4fBmAAP7udn//xbn7ddIf//uDj/sHH/YOP3TAAAAAH0O2dcfngcijwoEAAICQAwCdASpAADAAPpVKoUylpCMiIqgAsBKJZwB2AAAqNMY4fBmAAP709D//+4OP+wcf9g4/et/6n37/gAAAAB9DtnXQ54IBkKPKgQAAgLADAJ0BKkAAMAA+lUqhTKWkIyIiqACwEolnAM5mgAAVGmMcPgzAAP7upj/8W0joVOr/+LQ60OtDDGil5Y5hzKQroAAAAAA=',true);
$videoHash=hash('sha256',$video);
verify_image_wire($videoHash==='c68e91bfc6dc8d27988c717fe399a4489b98e586ccb69769d099eba2f5f36b1d','real WebM fixture hash');
$videoTask=PRSTUDIO_UC_Store::create_task('playwright_stop_video',['_mcp_owner_hash'=>$owner],$device);
$videoId=$videoTask['task_uuid'];
$lease=PRSTUDIO_UC_Store::claim_next($device)['lease_token'];
PRSTUDIO_UC_Store::mark_running($videoId,$lease,$device);
$deviceRow=array_values(array_filter(PRSTUDIO_UC_Store::list_devices(),static fn($row)=>($row['device_uuid']??'')===$device))[0];
$store=static function(string $mime,string $raw,string $hash,string $leaseToken)use($videoId,$deviceRow){
    $request=new WP_REST_Request('POST','/prstudio-unified/v1/artifact/browser-evidence');
    $request->set_param('_prstudio_device',$deviceRow);
    foreach(['task_id'=>$videoId,'lease_token'=>$leaseToken,'mime_type'=>$mime,'data'=>base64_encode($raw),'sha256'=>$hash] as $k=>$v)$request->set_param($k,$v);
    return PRSTUDIO_UC_REST::browser_evidence_store($request);
};
verify_image_wire(is_wp_error($store('video/webm',$video,$videoHash,'wrong-lease')),'recording upload denies a wrong lease');
verify_image_wire(is_wp_error($store('video/webm',$video,str_repeat('0',64),$lease)),'recording upload denies a wrong digest');
$videoReceipt=$store('video/webm',$video,$videoHash,$lease);
verify_image_wire(is_array($videoReceipt)&&$videoReceipt['verified']&&$videoReceipt['sha256']===$videoHash&&!isset($videoReceipt['owner_hash'])&&!isset($videoReceipt['url']),'recording upload persists exact bytes without exposing owner or signed bearer URL');
$trace=json_encode(['traceEvents'=>[['name'=>'Layout','cat'=>'devtools.timeline','ph'=>'X','ts'=>42,'pid'=>1,'tid'=>2,'dur'=>10]],'redacted'=>true,'sourceEventCount'=>1]);
$unredacted=str_replace('Layout','private-token',$trace);
verify_image_wire(is_wp_error($store('application/json',$unredacted,hash('sha256',$unredacted),$lease)),'server rejects unredacted trace labels');
$traceReceipt=$store('application/json',$trace,hash('sha256',$trace),$lease);
verify_image_wire(is_array($traceReceipt)&&$traceReceipt['verified'],'redacted trace stored with digest');
// A final screenshot and another capture must not invalidate video/trace references.
$finalShot=PRSTUDIO_UC_Artifacts::store($device,'data:image/jpeg;base64,'.base64_encode($raw),['task_id'=>$videoId]);
$nextShot=PRSTUDIO_UC_Artifacts::store($device,'data:image/jpeg;base64,'.base64_encode($raw),['task_id'=>$videoId]);
verify_image_wire(is_array($finalShot)&&is_array($nextShot),'subsequent screenshots persist');
verify_image_wire(is_wp_error(PRSTUDIO_UC_Artifacts::read_for_mcp($artifact['artifact_id'])),'oldest screenshot still obeys its two-item quota');
verify_image_wire(is_array(PRSTUDIO_UC_Artifacts::read_for_mcp($finalShot['artifact_id']))&&is_array(PRSTUDIO_UC_Artifacts::read_for_mcp($nextShot['artifact_id'])),'two newest screenshots retained independently of recording and trace');
PRSTUDIO_UC_Job_Engine::complete_browser_task($videoId,$lease,['verified'=>true,'ok'=>true,'recordingArtifact'=>$videoReceipt,'traceArtifact'=>$traceReceipt],$device);
$packet=$formatter->invoke(null,['status'=>'completed','task_id'=>$videoId,'recordingArtifact'=>$videoReceipt,'traceArtifact'=>$traceReceipt],'prstudio_job','',$auth);
$links=$packet['structuredContent']['browser_evidence_delivery']??[];
verify_image_wire(count($links)===2&&$links[0]['available']&&$links[1]['available'],'MCP tool result returns both authenticated evidence references');
$readResource=static fn(string $uri,array $credentials)=>$rpc->invoke(null,['jsonrpc'=>'2.0','id'=>2,'method'=>'resources/read','params'=>['uri'=>$uri]],$credentials);
$videoUri='rpsuite://browser-evidence/'.$videoReceipt['artifact_id'];
$traceUri='rpsuite://browser-evidence/'.$traceReceipt['artifact_id'];
$videoWire=$readResource($videoUri,$auth);
verify_image_wire(base64_decode($videoWire['result']['contents'][0]['blob']??'',true)===$video,'MCP resources/read returns original video bytes');
$traceWire=$readResource($traceUri,$auth);
verify_image_wire(($traceWire['result']['contents'][0]['text']??null)===$trace,'MCP resources/read returns original trace JSON');
verify_image_wire(isset($readResource($videoUri,$another)['error']),'another OAuth client cannot read the recording');
$borrowed=$formatter->invoke(null,['status'=>'completed','task_id'=>wp_generate_uuid4(),'recordingArtifact'=>$videoReceipt],'prstudio_job','',$auth);
verify_image_wire(empty($borrowed['structuredContent']['browser_evidence_delivery'][0]['available']),'a different task cannot relabel a valid recording');
$videoPath=PRSTUDIO_UC_Artifacts::root().DIRECTORY_SEPARATOR.$videoReceipt['artifact_id'].'.webm';
file_put_contents($videoPath,'corrupt');
verify_image_wire(isset($readResource($videoUri,$auth)['error']),'MCP refuses a modified recording');
if ($argc===4) {
    $pdf=file_get_contents($argv[3]);
    $pdfHash=hash('sha256',$pdf);
    $options=['landscape'=>true,'scale'=>0.8,'max_pages'=>1,'margins'=>['top'=>0.8],'header'=>'QA <header>','footer'=>'QA footer'];
    $submittedPdf=$invoke('prstudio_command',['operation'=>'browser_pdf','read_only'=>true,
        'args'=>array_merge(['device_id'=>$device,'tab_id'=>81],$options)],$auth);
    $pdfJob=(string)($submittedPdf['structuredContent']['task_id']??'');
    $pdfClaim=$browserRequest('GET','/tasks/next',$paired['device_key'])->get_data()['task']??[];
    verify_image_wire(wp_is_uuid($pdfJob)&&($pdfClaim['task_uuid']??'')===$pdfJob&&$pdfClaim['action']==='playwright_pdf'
        &&array_intersect_key($pdfClaim['arguments'],$options)==$options,'RpConnector sends PDF layout options on the leased job');
    $pdfLease=$pdfClaim['lease_token'];
    $browserRequest('POST',"/tasks/$pdfJob/running",$paired['device_key'],['lease_token'=>$pdfLease]);
    $uploadPdf=static function(string $bytes,string $sha)use($browserRequest,$pdfJob,$pdfLease,$paired):WP_REST_Response {
        return $browserRequest('POST','/artifact/browser-evidence',$paired['device_key'],['task_id'=>$pdfJob,'lease_token'=>$pdfLease,
            'mime_type'=>'application/pdf','data'=>base64_encode($bytes),'sha256'=>$sha]);
    };
    verify_image_wire($uploadPdf($pdf,str_repeat('0',64))->get_status()===409,'PDF upload rejects a wrong digest');
    $truncated="%PDF-1.4\n";
    verify_image_wire($uploadPdf($truncated,hash('sha256',$truncated))->get_status()===400,'PDF upload rejects incomplete framing');
    $savedPdf=$uploadPdf($pdf,$pdfHash);
    $pdfReceipt=$savedPdf->get_data();
    verify_image_wire($savedPdf->get_status()===200&&$pdfReceipt['verified']&&$pdfReceipt['sha256']===$pdfHash,'leased PDF persists exact Chromium bytes');
    $closedPdf=$browserRequest('POST',"/tasks/$pdfJob/complete",$paired['device_key'],
        ['lease_token'=>$pdfLease,'result'=>['verified'=>true,'ok'=>true,'tabId'=>81,'pdfArtifact'=>$pdfReceipt]]);
    $pdfWire=$invoke('prstudio_job',['job_id'=>$pdfJob],$auth);
    $pdfDelivery=$pdfWire['structuredContent']['browser_evidence_delivery'][0]??[];
    verify_image_wire($closedPdf->get_status()===200&&($pdfDelivery['available']??false)&&$pdfDelivery['sha256']===$pdfHash,'the original PDF job delivers the authenticated resource');
    $pdfUri=$pdfDelivery['uri'];
    $pdfResource=$readResource($pdfUri,$auth)['result']['contents'][0]??[];
    verify_image_wire(($pdfResource['mimeType']??'')==='application/pdf'&&base64_decode($pdfResource['blob'],true)===$pdf,'MCP resources/read returns original PDF bytes');
    verify_image_wire(isset($readResource($pdfUri,$another)['error']),'another OAuth client cannot read the PDF');
}
PRSTUDIO_UC_Artifacts::delete_current($device);
wp_delete_attachment($id,true);
PRSTUDIO_UC_Store::revoke_device($device);
