<?php
define('PRSTUDIO_UC_TESTING', true);
define('ABSPATH', __DIR__);
function wp_json_encode($v,$flags=0){return json_encode($v,$flags);}
function sanitize_key($v){return preg_replace('/[^a-z0-9_-]/','',strtolower((string)$v));}
$root=$argv[1];
require $root.'/includes/class-prstudio-uc-command-compiler.php';
require $root.'/includes/class-prstudio-uc-bridge.php';
require $root.'/includes/class-prstudio-uc-verifier.php';
require $root.'/includes/class-prstudio-uc-store.php';
function demand($x,$m){if(!$x)throw new RuntimeException($m);}
foreach(['local.fs.read','local.playwright.launch','local.process.start','local.workflow.execute'] as $opcode){
    demand(empty(PRSTUDIO_UC_Command_Compiler::compile(['operation'=>$opcode])['compiled']), 'Unsupported route compiled');
}
foreach(['dispatch_local','local_task_response'] as $method)demand(!method_exists('PRSTUDIO_UC_Bridge',$method),'Retired bridge still exists');
demand(!method_exists('PRSTUDIO_UC_Store','dispatchable_local_agents'),'Retired executor discovery still exists');
demand(!PRSTUDIO_UC_Store::is_browser_device(['capabilities'=>['deviceRole'=>'local_agent']]),'Unsupported identity was promoted');
demand(!PRSTUDIO_UC_Store::is_browser_device(['capabilities'=>['rpLocalAgent'=>true]]),'Historical executor key was promoted');
demand(PRSTUDIO_UC_Store::is_browser_device(['capabilities'=>['deviceRole'=>'browser_executor']]),'Direct browser role rejected');
echo "PASS unsupported routes, absent bridge, browser identity isolation\n";
