<?php
declare(strict_types=1);
define('ABSPATH', __DIR__);
define('PRSTUDIO_UC_TESTING', true);
function wp_json_encode($value,$flags=0) { return json_encode($value,$flags); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/','',strtolower((string)$value)); }
$root=$argv[1]; $worker=(int)$argv[2];$workers=(int)$argv[3];$out=$argv[4];
require $root.'/includes/class-prstudio-uc-complete-runtime-registry.php';
function document(string $path):array {
 $bytes=file_get_contents($path);
 if($bytes===false) throw new RuntimeException("Read failed");
 $d=json_decode(str_ends_with($path,'.gz')?gzdecode($bytes):$bytes,true,512,JSON_THROW_ON_ERROR);
 return $d;
}
function emit($fh,array $record):void {fwrite($fh,json_encode($record,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)."\n");}
$base=$root.'/contract/unified-operation-index-v1';
$m=document($base.'/manifest.json');
$fh=fopen($out,'x');if(!$fh) throw new RuntimeException("Cannot create report");
$count=['object_pass'=>0,'object_fail'=>0,'alias_default_pass'=>0,'alias_default_fail'=>0,'alias_kind_pass'=>0,'alias_kind_fail'=>0,'alias_alternate_same_kind'=>0,'negative_pass'=>0,'negative_fail'=>0,'overlay_pass'=>0,'overlay_fail'=>0];
$shards=array_values($m['object_store']['shards']);
foreach($shards as $i=>$meta) {
 if($i%$workers!==$worker) continue;
 $expected=document($base.'/'.$meta['path']);
 foreach($expected as $key=>$v) {
  [$kind,$id]=explode('|',$key,2);
  $actual=PRSTUDIO_UC_Complete_Runtime_Registry::unified_object($kind,$id);
  $pass=$actual===$v;
  $count[$pass?'object_pass':'object_fail']++;
  emit($fh,['level'=>'object','key'=>$key,'ok'=>$pass,'actual_key'=>$actual['key']??null]);
 }
}
$shards=array_values($m['exact_index']['shards']);
foreach($shards as $i=>$meta) {
 if($i%$workers!==$worker) continue;
 foreach(document($base.'/'.$meta['path']) as $alias=>$refs) {
  $actual=PRSTUDIO_UC_Complete_Runtime_Registry::unified_resolve_exact((string)$alias);
  $got=$actual['item']['key']??null;
  $want=$refs[0]??null;
  $pass=($got===$want)&&!empty($actual['found']);
  $count[$pass?'alias_default_pass':'alias_default_fail']++;
  emit($fh,['level'=>'alias_default','alias'=>(string)$alias,'expected'=>$want,'actual'=>$got,'ok'=>$pass]);
  $seen=[];
  foreach($refs as $ref){
   [$kind,$id]=explode('|',$ref,2);
   if(isset($seen[$kind])){
    $count['alias_alternate_same_kind']++;
    emit($fh,['level'=>'alias_alternate_same_kind','alias'=>(string)$alias,'expected'=>$ref,'selected'=>$seen[$kind],'status'=>'NOT_SELECTED_BY_KIND_POLICY']);
    continue;
   }
   $seen[$kind]=$ref;
   $actual=PRSTUDIO_UC_Complete_Runtime_Registry::unified_resolve_exact((string)$alias,[$kind]);
   $got=$actual['item']['key']??null;
   $pass=$got===$ref&&!empty($actual['found']);
   $count[$pass?'alias_kind_pass':'alias_kind_fail']++;
   emit($fh,['level'=>'alias_kind','alias'=>(string)$alias,'kind'=>$kind,'expected'=>$ref,'actual'=>$got,'ok'=>$pass]);
  }
 }
}
foreach(['','unknown.qa.'.$worker.'.fixture'] as $x){
 $a=PRSTUDIO_UC_Complete_Runtime_Registry::unified_resolve_exact($x);
 $pass=empty($a['found']);$count[$pass?'negative_pass':'negative_fail']++;
 emit($fh,['level'=>'negative','alias'=>$x,'ok'=>$pass]);
}
if ($worker===0) {
 require $root.'/includes/class-prstudio-uc-capability-registry.php';
 $indexed=[];
 foreach (array_values($m['object_store']['shards']) as $meta) {
  foreach (document($base.'/'.$meta['path']) as $key=>$v)
   if ($v['kind']==='capabilities') $indexed[$v['id']]=true;
 }
 foreach (['capability-registry.json','agency-capabilities.json'] as $name) {
  foreach (document($root.'/capabilities/'.$name)['capabilities'] as $cap) {
   $id=$cap['id']; if(isset($indexed[$id])) continue;
   $actual=PRSTUDIO_UC_Capability_Registry::get($id);
   $ok=($actual['id']??null)===$id && ($actual['executor']??null)===$cap['executor']
      && ($actual['read_only']??null)===$cap['read_only']
      && ($actual['destructive']??null)===$cap['destructive'];
   $count[$ok?'overlay_pass':'overlay_fail']++;
   emit($fh,['level'=>'overlay','id'=>$id,'actual'=>$actual['id']??null,'ok'=>$ok]);
  }
 }
}
fclose($fh);
echo json_encode($count,JSON_THROW_ON_ERROR).PHP_EOL;
exit(array_sum(array_filter($count,fn($k)=>str_ends_with($k,'_fail'),ARRAY_FILTER_USE_KEY))?1:0);
