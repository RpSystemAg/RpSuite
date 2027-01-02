<?php
declare(strict_types=1);
// Installed WordPress REST route and independently observed database state.
if(PHP_SAPI!=='cli'||$argc!==2)exit(2);
require $argv[1];
if(wp_get_environment_type()!=='local'||DB_NAME!=='rpsuite_fixture'||DB_HOST!=='127.0.0.1:39473'||wp_parse_url(home_url(),PHP_URL_HOST)!=='127.0.0.1')throw new RuntimeException('fixture fence');
global $wpdb;
$option='prstudio_mcp_v5_clients';
$registry=static function()use($wpdb,$option):array{
 $raw=$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",$option));
 return null===$raw?[]:(array)maybe_unserialize($raw);
};
$old=get_option($option,false);$initial=$registry();
$register=static function(array $redirects):WP_REST_Response{
 $request=new WP_REST_Request('POST','/prstudio-unified/v1/oauth/register');
 $request->set_header('Content-Type','application/json');
 $request->set_body(wp_json_encode(['client_name'=>'synthetic DCR','redirect_uris'=>$redirects,'scope'=>'prstudio.read prstudio.read unknown.scope']));
 return rest_do_request($request);
};
function observe($stage,$ok){
 echo 'OBSERVATION ',json_encode(['op'=>'wp-dcr','stage'=>$stage,'pass'=>(bool)$ok],JSON_THROW_ON_ERROR),PHP_EOL;
 if(!$ok)throw new RuntimeException($stage);
}
$oldip=$_SERVER['REMOTE_ADDR']??null;$_SERVER['REMOTE_ADDR']='192.0.2.15';
$counter='prstudio_mcp_v5_dcr_'.substr(hash('sha256','192.0.2.15|'.wp_salt('auth')),0,32);
try{
 foreach(['http://example.invalid/callback','https://chatgpt.com.example.invalid/callback','https://console.mistral.ai.example.invalid/callback','https://evil.console.mistral.ai/callback','https://user@chatgpt.com/callback','https://chatgpt.com/callback#fragment','http://[::2]:12345/callback'] as $i=>$uri){
  $res=$register([$uri]);observe('invalid_redirect_'.$i,$res->get_status()===400&&($res->get_data()['code']??null)==='invalid_redirect_uri'&&$registry()===$initial);
 }
 foreach(['http://127.0.0.1:12345/callback','http://[::1]:12345/callback','https://chatgpt.com/callback','https://console.mistral.ai/oauth/callback'] as $i=>$uri){
  $res=$register([$uri,$uri]);$data=$res->get_data();$id=$data['client_id']??'';
  observe('valid_redirect_'.$i,$res->get_status()===200&&$id!==''&&($data['redirect_uris']??null)===[$uri]&&($data['scope']??null)==='prstudio.read'&&($data['application_type']??null)===($i<2?'native':'web')&&!isset($data['client_secret'])&&($registry()[$id]??null)===$data);
 }
 observe('registry_exact_count',count($registry())===count($initial)+4);
}finally{
 if($old===false)delete_option($option);else update_option($option,$old,false);
 delete_transient($counter);
 if($oldip===null)unset($_SERVER['REMOTE_ADDR']);else $_SERVER['REMOTE_ADDR']=$oldip;
}
observe('restored',$registry()===$initial);
