<?php
if(!defined('ABSPATH')&&!defined('PRSTUDIO_UC_TESTING')){exit;}
final class PRSTUDIO_UC_HTTP_Verifier {
 public static function redirect_header(string $url,int $status,string $destination){
  $expected=WP_Http::make_absolute_url($destination,$url);
  $current=$url;$canonical_hop=null;
  for($hop=0;$hop<2;$hop++){
   $response=wp_safe_remote_get($current,array('timeout'=>6,'redirection'=>0,'limit_response_size'=>2048,'cookies'=>array(),'headers'=>array('Cache-Control'=>'no-cache')));
   if(is_wp_error($response))return new WP_Error('prstudio_redirect_public_probe_failed','The public redirect could not be reached.',array('status'=>502,'retryable'=>true,'transport_code'=>$response->get_error_code()));
   $observed_status=(int)wp_remote_retrieve_response_code($response);
   $location=(string)wp_remote_retrieve_header($response,'location');
   $target=$location!==''?WP_Http::make_absolute_url($location,$current):'';
   $matched=$observed_status===$status&&$target===$expected;
   $slash_variant=str_ends_with($url,'/')?substr($url,0,-1):$url.'/';
   if(!$matched&&$hop===0&&in_array($observed_status,array(301,308),true)&&$target===$slash_variant){
    $canonical_hop=array('status_code'=>$observed_status,'location'=>$target);$current=$target;continue;
   }
   return array('ok'=>$matched,'source_url'=>$url,'probe_url'=>$current,'status_code'=>$observed_status,'location'=>$target,
    'source_canonical_hop'=>$canonical_hop,'method'=>'anonymous_redirect_header');
  }
 }
 public static function check(array $args){
  $url=(string)($args['url']??$args['source_url']??'');
  if(!filter_var($url,FILTER_VALIDATE_URL)||!in_array(strtolower((string)parse_url($url,PHP_URL_SCHEME)),array('http','https'),true))return new WP_Error('prstudio_http_url_invalid','An HTTP(S) URL is required.',array('status'=>400,'executed'=>false,'mutated'=>false));
  if(!function_exists('wp_safe_remote_get'))return new WP_Error('prstudio_http_transport_unavailable','WordPress safe HTTP transport is unavailable.',array('status'=>503,'executed'=>false,'mutated'=>false));
  $deadline=microtime(true)+15;$chain=array();$seen=array();$current=$url;$max=max(0,min(5,(int)($args['max_redirects']??5)));
  for($hop=0;$hop<=$max;$hop++){
   if(isset($seen[$current]))return new WP_Error('prstudio_http_redirect_loop','HTTP redirect loop observed.',array('status'=>502,'executed'=>true,'mutated'=>false,'chain'=>$chain,'final_url'=>$current));
   $seen[$current]=true;$remaining=$deadline-microtime(true);
   if($remaining<0.1)return new WP_Error('prstudio_http_timeout','HTTP verification budget exceeded.',array('status'=>504,'executed'=>true,'mutated'=>false,'chain'=>$chain,'final_url'=>$current));
   $response=wp_safe_remote_get($current,array('timeout'=>min(6,$remaining),'redirection'=>0,'limit_response_size'=>131072,'cookies'=>array(),'user-agent'=>'RpSuite/3.1.0 verification','headers'=>array('Cache-Control'=>'no-cache')));
   if(is_wp_error($response))return new WP_Error('prstudio_http_transport_failed',$response->get_error_message(),array('status'=>502,'executed'=>true,'mutated'=>false,'transport_code'=>$response->get_error_code(),'chain'=>$chain,'final_url'=>$current));
   $code=(int)wp_remote_retrieve_response_code($response);$location=(string)wp_remote_retrieve_header($response,'location');
   $chain[]=array('url'=>$current,'status_code'=>$code,'location'=>$location,'observed_at_gmt'=>gmdate('c'));
   if(!in_array($code,array(301,302,303,307,308),true)||!$location)break;
   if($hop===$max)return new WP_Error('prstudio_http_redirect_limit','HTTP redirect limit reached.',array('status'=>502,'executed'=>true,'mutated'=>false,'chain'=>$chain,'final_url'=>$current));
   $next=class_exists('WP_Http')?WP_Http::make_absolute_url($location,$current):'';
   if(!filter_var($next,FILTER_VALIDATE_URL)||!in_array(strtolower((string)parse_url($next,PHP_URL_SCHEME)),array('http','https'),true))return new WP_Error('prstudio_http_location_invalid','Invalid redirect Location.',array('status'=>502,'executed'=>true,'mutated'=>false,'chain'=>$chain));
   $current=$next;
  }
  $expected=(string)($args['expected_final_url']??$args['target_url']??'');$expected_code=isset($args['expected_status'])?(int)$args['expected_status']:null;
  $verified=$code>=200&&$code<400&&(''===$expected||$current===$expected)&&($expected_code===null||(int)$chain[0]['status_code']===$expected_code);
  return array('status'=>$verified?'completed':'degraded','read_only'=>true,'executed'=>true,'mutated'=>false,'verified'=>$verified,'http_status'=>$chain[0]['status_code'],'final_status'=>$code,'final_url'=>$current,'expected_final_url'=>$expected,'expected_status'=>$expected_code,'chain'=>$chain,'body_bytes'=>strlen((string)wp_remote_retrieve_body($response)),'verification_source'=>'independent_safe_http_get','_control_outcome'=>array('executed'=>true,'mutated'=>false,'verified'=>$verified));
 }
}
