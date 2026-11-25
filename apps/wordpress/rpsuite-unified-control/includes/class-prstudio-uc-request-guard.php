<?php
if(!defined('ABSPATH')){exit;}
/** Explicit mutation identities are claimed atomically before dispatch and retained after uncertainty. */
final class PRSTUDIO_UC_Request_Guard {
 private const TTL=HOUR_IN_SECONDS;
 private static function identity(string $route,string $action,array $args): string {
  $explicit=PRSTUDIO_UC_Idempotency::explicit_key($args);if(''===$explicit)return '';
  $owner=(string)($args['_client_id']??$args['_prstudio_owner_hash']??(function_exists('get_current_user_id')?get_current_user_id():'server'));
  return 'prstudio_uc_req_'.substr(PRSTUDIO_UC_Idempotency::storage_key('control:'.$owner.':'.trim($route,'/').':'.sanitize_key($action),$explicit),0,32);
 }
 private static function fingerprint(string $action,array $args): string {
  foreach(array_keys($args)as $key)if(in_array($key,array('_route','_source','_source_meta','_client_id','execution_mode','work_id','lane_token'),true)||str_starts_with((string)$key,'_prstudio_')||str_starts_with((string)$key,'_mcp_'))unset($args[$key]);
  return PRSTUDIO_UC_Idempotency::plan_hash($action,$args);
 }
 public static function lookup(string $route,string $action,array $arguments){
  $key=self::identity($route,$action,$arguments);if(''===$key)return null;$fingerprint=self::fingerprint($action,$arguments);
  $claim=get_option($key.'_claim',null);
  if(is_array($claim)){
   if(!hash_equals((string)($claim['fingerprint']??''),$fingerprint))return new WP_Error('prstudio_idempotency_payload_conflict','This request identity is already bound to a different payload.',array('status'=>409,'executed'=>false,'mutated'=>false,'transaction_id'=>$key));
   $value=get_transient($key);if(is_array($value)&&!empty($value['_prstudio_idempotent_receipt'])){$value['idempotent_replay']=true;return $value;}
   return new WP_Error('prstudio_mutation_outcome_pending','This mutation identity has already been claimed. Read the original target; do not redispatch.',array('status'=>409,'transaction_id'=>$key,'do_not_repeat_mutation'=>true,'readback_required_before_retry'=>true,'retryable'=>false));
  }
  // options.option_name is unique: add_option is the single atomic admission point.
  if(!add_option($key.'_claim',array('fingerprint'=>$fingerprint,'created_at_gmt'=>gmdate('c')),'',false))return new WP_Error('prstudio_mutation_outcome_pending','Concurrent mutation with the same identity; read back before retry.',array('status'=>409,'transaction_id'=>$key,'do_not_repeat_mutation'=>true,'readback_required_before_retry'=>true,'retryable'=>false));
  return null;
 }
 public static function remember(string $route,string $action,array $arguments,array $response): void {
  $key=self::identity($route,$action,$arguments);if(''===$key)return;$response['_prstudio_idempotent_receipt']=true;$response['transaction_id']=$key;set_transient($key,$response,self::TTL);
  // Do not release the persistent claim on success or on an uncertain outcome.
  // Receipt expiry must never make an old write executable again.
 }
}
