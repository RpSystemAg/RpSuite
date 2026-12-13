<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||$argc!==2)exit(2);
require $argv[1];
if(wp_get_environment_type()!=='local'||DB_NAME!=='rpsuite_fixture'||DB_HOST!=='127.0.0.1:39473')throw new RuntimeException('fixture fence');

function ability_observation(string $name,string $stage,bool $passed):void{
 echo 'OBSERVATION ',wp_json_encode(['op'=>$name,'stage'=>$stage,'pass'=>$passed],JSON_THROW_ON_ERROR),PHP_EOL;
 if(!$passed)throw new RuntimeException($name.' '.$stage);
}

$names=[
 'pr-studio/status',
 'pr-studio/search-capabilities',
 'pr-studio/describe-capability',
 'pr-studio/search-workflows',
 'pr-studio/search-native-abilities',
 'pr-studio/describe-native-ability',
 'pr-studio/execute-native-ability',
];
$inputs=[
 'pr-studio/status'=>null,
 'pr-studio/search-capabilities'=>['query'=>'commerce.product.update'],
 'pr-studio/describe-capability'=>['capability'=>'commerce.product.update'],
 'pr-studio/search-workflows'=>['query'=>'accessibility'],
 'pr-studio/search-native-abilities'=>['namespace'=>'pr-studio','public_only'=>false],
 'pr-studio/describe-native-ability'=>['ability'=>'pr-studio/execute-native-ability'],
];

$old_user=(int)get_current_user_id();
$admin=get_user_by('login','qaadmin');
if(!$admin||!user_can($admin,'manage_options'))throw new RuntimeException('synthetic administrator unavailable');
wp_set_current_user((int)$admin->ID);

$target_calls=0;
wp_register_ability('qa-fixture/echo',[
 'label'=>'QA fixture echo',
 'description'=>'Synthetic target for testing the internal native ability bridge.',
 'category'=>'pr-studio-observability',
 'input_schema'=>[
  'type'=>'object',
  'properties'=>['value'=>['type'=>'string']],
  'required'=>['value'],
  'additionalProperties'=>false,
 ],
 'output_schema'=>[
  'type'=>'object',
  'properties'=>['value'=>['type'=>'string']],
  'required'=>['value'],
  'additionalProperties'=>false,
 ],
 'execute_callback'=>static function($input)use(&$target_calls):array{
  ++$target_calls;
  return ['value'=>(string)($input['value']??'')];
 },
 'permission_callback'=>static fn()=>current_user_can('manage_options'),
]);
if(!wp_get_ability('qa-fixture/echo'))throw new RuntimeException('native ability fixture registration failed');
$inputs['pr-studio/execute-native-ability']=[
 'ability'=>'qa-fixture/echo',
 'input'=>['value'=>'isolated-effect'],
];

try{
 foreach($names as $name){
  $ability=wp_get_ability($name);
  if(!$ability||!method_exists($ability,'execute')||!method_exists($ability,'get_meta'))throw new RuntimeException('ability not registered: '.$name);
  $meta=$ability->get_meta();
  $result=$ability->execute($inputs[$name]);
  $valid=!is_wp_error($result);
  switch($name){
   case 'pr-studio/status':
    $valid=$valid&&($result['product']??null)==='PR STUDIO Unified Control Plane'&&($result['rest_exposed']??null)===false;
    break;
   case 'pr-studio/search-capabilities':
    $valid=$valid&&($result['source']??null)==='unified-operation-index-v1'&&in_array('commerce.product.update',array_column($result['items']??[],'id'),true);
    break;
   case 'pr-studio/describe-capability':
    $valid=$valid&&($result['ok']??false)===true&&($result['capability']['id']??null)==='commerce.product.update';
    break;
   case 'pr-studio/search-workflows':
    $valid=$valid&&($result['source']??null)==='unified-operation-index-v1'&&($result['count']??0)>0;
    break;
   case 'pr-studio/search-native-abilities':
    $available=array_column($result['items']??[],'name');
    $valid=$valid&&in_array('pr-studio/status',$available,true)&&in_array('pr-studio/execute-native-ability',$available,true);
    break;
   case 'pr-studio/describe-native-ability':
    $valid=$valid&&($result['ok']??false)===true&&($result['name']??null)==='pr-studio/execute-native-ability'&&($result['public']??true)===false;
    break;
   case 'pr-studio/execute-native-ability':
    $valid=$valid&&($result['ok']??false)===true&&($result['result']['value']??null)==='isolated-effect'&&$target_calls===1;
    break;
  }
  $expected_public='pr-studio/execute-native-ability'!==$name;
  $valid=$valid&&array_key_exists('show_in_rest',$meta)&&$meta['show_in_rest']===false&&(!empty($meta['public'])===$expected_public);
  ability_observation($name,'availability',(bool)$valid);
 }

 wp_set_current_user(0);
 foreach($names as $name){
  $denied=wp_get_ability($name)->execute($inputs[$name]);
  ability_observation($name,'negative',is_wp_error($denied)&&$target_calls===1);
 }
}finally{
 wp_set_current_user($old_user);
}

echo 'PASS all seven native abilities execute or deny as intended'.PHP_EOL;
