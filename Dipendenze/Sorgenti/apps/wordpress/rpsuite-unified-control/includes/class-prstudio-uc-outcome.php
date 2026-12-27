<?php
if(!defined('ABSPATH')&&!defined('PRSTUDIO_UC_TESTING')){exit;}
/** Canonical public outcome. Unknown effects stay unknown; a transport success is not a commit. */
final class PRSTUDIO_UC_Outcome {
 public static function is_mcp_error(array $envelope): bool {
  if (($envelope['status']??'')==='execution_result_unverified' && ($envelope['terminal']??null)===true
      && ($envelope['verified']??null)===false && !empty($envelope['do_not_repeat_mutation'])
      && !empty($envelope['readback_required_before_retry'])) return false;
  return empty($envelope['ok']);
 }
 public static function normalize(array $envelope): array {
  $nodes=array();$current=$envelope['result']??array();
  $detail=$envelope['error']['details']??null;for($j=0;$j<6&&is_array($detail);$j++){$nodes[]=$detail;$detail=$detail['details']??null;}
  for($i=0;$i<10&&is_array($current);$i++){$nodes[]=$current;if((string)($current['status']??'')==='CANCELLED')break;if(isset($current['result'])&&is_array($current['result']))$current=$current['result'];elseif(isset($current['partial'])&&is_array($current['partial']))$current=$current['partial'];else break;}
  $meta=array();$verified=null;$executed=null;$mutated=null;$committed=null;$simulation=false;$job='';$task='';$tab=null;$evidence=array();$uncertain=false;
  $browser_binding=null;
  foreach($nodes as $node){
   if($browser_binding===null&&($node['provider']??'')==='prstudio_chrome_extension'&&isset($node['device_id'],$node['task_id'])){
    // The bridge row precedes the browser's nested payload. Its route comes
    // from the server's task record, including the device that owns the lease.
    $browser_binding=array();
    if(is_string($node['device_id'])&&preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i',$node['device_id']))
     $browser_binding['device_id']=$node['device_id'];
    if(is_string($node['lane_handle']??null)&&preg_match('/^lane_[a-f0-9]{32}$/',$node['lane_handle']))
     $browser_binding['lane_handle']=$node['lane_handle'];
   }
   if(isset($node['_r10_command']))$meta=array_replace($meta,(array)$node['_r10_command']);
   if(isset($node['_operation_context']))$meta=array_replace($meta,(array)$node['_operation_context']);
   if(isset($node['plan']))$meta=array_replace($meta,(array)$node['plan']);
   if(isset($node['resolved_operation']))$meta['intent']=$node['resolved_operation'];
   if(isset($node['executor']))$meta['executor_lane']=$node['executor'];
   if(!empty($node['correlation_id']))$meta['correlation_id']=$node['correlation_id'];
   foreach(array('job_id','job_uuid') as $key){if(!empty($node[$key]))$job=(string)$node[$key];}
   if(!empty($node['task_id']))$task=(string)$node['task_id'];
   if(isset($node['tabId'])||isset($node['tab_id']))$tab=(int)($node['tabId']??$node['tab_id']);
   $simulation=$simulation||!empty($node['simulation'])||!empty($node['dry_run']);
   $markers=array($node);if(isset($node['_control_outcome']))$markers[]=(array)$node['_control_outcome'];
   if(is_array($node['verification']??null)&&array_key_exists('ok',$node['verification']))$markers[]=array('verified'=>$node['verification']['ok']);
   foreach($markers as $marker){
    foreach(array('verified','requested_effect_verified','db_verified','application_effect_verified') as $key){if(array_key_exists($key,$marker)&&is_bool($marker[$key])){if(false===$marker[$key])$uncertain=true;$verified=$marker[$key];}}
    if(array_key_exists('executed',$marker))$executed=is_bool($marker['executed'])?$marker['executed']:$executed;
    if(array_key_exists('mutated',$marker))$mutated=is_bool($marker['mutated'])?$marker['mutated']:$mutated;
    if(array_key_exists('committed',$marker))$committed=is_bool($marker['committed'])?$marker['committed']:$committed;
   }
   foreach(array('evidence','effectEvidence','verification','readback') as $key){if(isset($node[$key])&&is_array($node[$key]))$evidence[$key]=$node[$key];}
  }
  if($uncertain)$verified=false;
  $write=array_key_exists('read_only',$meta)?!$meta['read_only']:(!empty($meta['mutation'])||true===$mutated);
  $status=strtolower((string)($envelope['status']??'completed'));
  if($simulation){$status=!empty($envelope['ok'])?'preflight':'technical_error';$verified=false;$executed=false;$mutated=false;$committed=false;}
  elseif($status==='pending'&&false===($envelope['terminal']??null)){
   $verified=false;
   $committed=null;
  }
  elseif($write&&true!==$verified&&((empty($job)&&empty($task))||in_array($status,array('completed','degraded','done','succeeded'),true))&&!in_array($status,array('technical_error','error','anti_crash','cancelled'),true)){$status='execution_result_unverified';}
  if($status==='execution_result_unverified'){
   $envelope['ok']=false;
   $envelope['terminal']=true;
   $envelope['do_not_repeat_mutation']=true;
   $envelope['readback_required_before_retry']=true;
   $verified=false;
   $committed=null;
  }elseif(true===$verified&&true===$executed&&$write){$committed=true;}
  $phase=$simulation?'routed':(true===$verified?'independently_verified':(true===$committed?'committed':(true===$executed?'executed':(($job||$task)?'dispatched':(!empty($meta['intent'])?'routed':'accepted')))));
  $envelope['schema_version']='rpsuite.public-outcome.v1';$envelope['status']=$status;
  $envelope['resolved_operation']=(string)($meta['intent']??'');$envelope['executor']=(string)($meta['executor_lane']??$meta['owner_runtime']??'');
  $envelope['target']=array('ids'=>array_values((array)($meta['targets']??array())),'tab_id'=>$tab)+($browser_binding??array());
  $envelope['job_id']=$job?:($envelope['job_id']??'');$envelope['task_id']=$task?:($envelope['task_id']??'');
  if(!empty($meta['correlation_id']))$envelope['correlation_id']=(string)$meta['correlation_id'];
  $envelope['effect']=array('requested'=>$write?'mutation':'read','executed'=>$executed,'mutated'=>$mutated,'committed'=>$committed,'simulation'=>$simulation);
  $envelope['verified']=$verified;$envelope['verification']=array('status'=>true===$verified?'verified':(false===$verified?'unverified':'unknown'),'verified'=>$verified,'evidence'=>$evidence);
  if($status==='cancelled')$phase='cancelled';
  $envelope['phase']=$phase;$envelope['data']=$current;
  $envelope['trace']=array('correlation_id'=>(string)($envelope['correlation_id']??''),'operation'=>$envelope['resolved_operation'],'executor'=>$envelope['executor'],'job_id'=>$envelope['job_id'],'task_id'=>$envelope['task_id'],'phase'=>$phase);
  if($status==='execution_result_unverified'){
   $next=$envelope['next_action']??null;
   if(!is_array($next)||empty($next['tool'])||!is_array($next['arguments']??null)
      ||($next['tool']==='prstudio_command'&&empty($next['arguments']['operation'])&&empty($next['arguments']['intent'])))unset($envelope['next_action']);
   $envelope['verification']['instruction']='Read the same target independently using its supported read operation. Do not repeat the mutation.';
  }
  return $envelope;
 }
}
