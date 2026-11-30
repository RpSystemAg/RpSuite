<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli' || $argc!==3) exit(2);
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
$device=PRSTUDIO_UC_Store::create_device('JPEG fixture browser',$caps)['device_id'];
$task=PRSTUDIO_UC_Store::create_task('playwright_screenshot_page',['_mcp_owner_hash'=>$owner],$device);
$taskId=$task['task_uuid'];
$claimed=PRSTUDIO_UC_Store::claim_next($device);
PRSTUDIO_UC_Store::mark_running($taskId,$claimed['lease_token'],$device);
$artifact=PRSTUDIO_UC_Artifacts::store($device,'data:image/jpeg;base64,'.base64_encode($raw),['task_id'=>$taskId]);
verify_image_wire(is_array($artifact)&&$artifact['sha256']===$digest,'private screenshot store keeps the exact capture hash');
PRSTUDIO_UC_Job_Engine::complete_browser_task($taskId,$claimed['lease_token'],[
    'verified'=>true,'ok'=>true,'tabId'=>81,'stepType'=>'screenshot','artifact'=>$artifact,'image'=>null,
],$device);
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
$binaryWire=$invoke('prstudio_command',['operation'=>'files.read','operation_kind'=>'capability','read_only'=>true,'args'=>['path'=>$upload['file']]],$auth);
$fileResult=$binaryWire['structuredContent']['data']??[];
verify_image_wire(($fileResult['encoding']??'')==='base64'&&base64_decode($fileResult['content'],true)===$raw,
    'file route preserves the binary encoding through MCP');
wp_delete_attachment($id,true);
PRSTUDIO_UC_Store::revoke_device($device);
