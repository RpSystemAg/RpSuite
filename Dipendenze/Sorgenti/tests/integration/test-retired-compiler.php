<?php
define('PRSTUDIO_UC_TESTING',true);
define('ABSPATH',__DIR__);
function wp_json_encode($v,$flags=0){return json_encode($v,$flags);}
function sanitize_key($v){return preg_replace('/[^a-z0-9_-]/','',strtolower((string)$v));}
require $argv[1].'/includes/class-prstudio-uc-command-compiler.php';
function check($ok,$message){if(!$ok)throw new RuntimeException($message);}
foreach(array(
 array('domain'=>'local','operation'=>'read'),
 array('operation'=>'local.fs.read','args'=>array('path'=>'example')),
 array('intent'=>'local.playwright.launch'),
 array('entity'=>'desktop','operation'=>'screenshot'),
 array('operation'=>'browser.navigate','intent'=>'local.fs.read'),
) as $request){
 $r=PRSTUDIO_UC_Command_Compiler::compile($request);
 check(empty($r['compiled']),'Retired request compiled');
}
foreach(array('run','status') as $op){
 $r=PRSTUDIO_UC_Command_Compiler::compile(array('domain'=>'wordpress','entity'=>'agency','operation'=>'wordpress.agency.'.$op));
 check(!empty($r['compiled'])&&($r['executor_lane']??'')==='wordpress_native','Agency resident operation failed '.json_encode($r));
}
foreach(array(array('read_only'=>true),array('args'=>array('limit'=>101)),array('args'=>array('command'=>'anything')),array('domain'=>'browser')) as $bad){
 $r=PRSTUDIO_UC_Command_Compiler::compile($bad+array('operation'=>'wordpress.agency.run'));
 check(empty($r['compiled']),'Invalid agency run admitted');
}
require $argv[1].'/includes/class-prstudio-uc-complete-runtime-registry.php';
foreach(array(
 array('kind'=>'local_core_commands','id'=>'local.fs.read'),
 array('kind'=>'mcp_tools_local_core','id'=>'local.status'),
 array('kind'=>'capabilities','operation_contract_ref'=>'mcp_tool:local_core:local.status'),
) as $item){
 $r=PRSTUDIO_UC_Complete_Runtime_Registry::operation_contract_for_item($item);
 check(empty($r['found'])&&empty($r['search_systems_used']),'Retired contract lookup was not rejected before registry access');
}
echo "PASS retired routing rejection and resident Agency contracts\n";
