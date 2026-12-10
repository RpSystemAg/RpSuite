<?php
declare(strict_types=1);
// Persistent-effect checks. Run only on the dedicated synthetic DB.
if(PHP_SAPI!=='cli'||$argc!==4)exit(2);
require $argv[1];
if(wp_get_environment_type()!=='local'||DB_NAME!=='rpsuite_fixture'||DB_HOST!=='127.0.0.1:39473'||!in_array(wp_parse_url(home_url(),PHP_URL_HOST),['localhost','127.0.0.1'],true)||!class_exists('WC_Product_Simple'))throw new RuntimeException('isolated fixture required');
$phase=$argv[2];$statefile=$argv[3];$option='prstudio_agency_semantic_state_v10';
$rpc=new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'dispatch_rpc');
$auth=['client_id'=>'shadow-fixture-'.wp_generate_uuid4(),'scope'=>'prstudio.read prstudio.write','scopes'=>['wp_ai_bridge.read','wp_ai_bridge.write']];
global $wpdb;
$countTasks=static fn()=>(int)$wpdb->get_var('SELECT COUNT(*) FROM '.PRSTUDIO_UC_Store::tasks_table());
$baseline=$countTasks();$fail=0;
function observe($op,$ok,$stage){global $fail;if(!$ok)$fail++;echo 'OBSERVATION ',json_encode(['op'=>$op,'stage'=>$stage,'pass'=>(bool)$ok],JSON_THROW_ON_ERROR),PHP_EOL;}
$invoke=static function($name,$args)use($rpc,$auth){return $rpc->invoke(null,['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>$name,'arguments'=>$args]],$auth);};
$run=static function($op,$payload,$read,$negative=false)use($invoke,$countTasks,$baseline){
    $cap='legacy.direct.'.str_replace('_','-',$op);
    $wire=$invoke('prstudio_command',['domain'=>'operations','operation_kind'=>'capability','operation'=>$cap,'args'=>['execution_mode'=>'run','payload'=>$payload],'read_only'=>$read,'idempotency_key'=>wp_generate_uuid4(),'objective'=>'Synthetic shadow persistence verification']);
    $e=$wire['result']['structuredContent']??[];
    for($i=0;$i<12&&($e['terminal']??true)===false;$i++){
        $next=$e['next_action']??[];if(($next['tool']??'')!=='prstudio_job')break;
        $wire=$invoke('prstudio_job',$next['arguments']);$e=$wire['result']['structuredContent']??[];
    }
    $backend=$e['result']??[];$inner=$backend['result']??[];$d=$backend['data']??($inner['result']??$inner);if(!is_array($d))$d=[];
    $out=$d['job']['result']['output']??$d;
    $ok=$countTasks()===$baseline&&($negative?(($e['ok']??null)===false&&!($e['verified']??false)):(($e['ok']??false)===true&&($e['terminal']??false)===true&&($e['verified']??false)===true&&($e['executor']??null)==='wordpress_native'&&($e['resolved_operation']??null)===$cap));
    observe($op,$ok,$negative?'denial':'dispatch');
    echo 'ROUTING ',json_encode(['op'=>$op,'ok'=>$ok,'status'=>$e['status']??null,'error'=>$e['error']['code']??$wire['error']['code']??null,'keys'=>array_keys($out)],JSON_THROW_ON_ERROR),PHP_EOL;
    return $out;
};
$save=static function($s)use($statefile){if(file_put_contents($statefile,json_encode($s,JSON_THROW_ON_ERROR),LOCK_EX)===false)throw new RuntimeException('fixture state write');};
if($phase==='setup'){
    if(file_exists($statefile))throw new RuntimeException('state already exists');
    $s=['old'=>get_option($option,false),'privacy'=>get_option('wp_page_for_privacy_policy',false),'products'=>[],'orders'=>[],'pages'=>[],'uid'=>0,'role_existed'=>get_role('wholesale_customer')!==null,'promo'=>null];
    $save($s);$tag='qa-wave3-'.wp_generate_uuid4();
    foreach([20,30] as $price){$p=new WC_Product_Simple();$p->set_name($tag.'-'.$price);$p->set_status('publish');$p->set_regular_price((string)$price);$p->set_tax_status('none');$s['products'][]=$p->save();$save($s);}
    [$id,$other]=$s['products'];
    $uid=wp_insert_user(['user_login'=>$tag,'user_pass'=>wp_generate_password(24),'user_email'=>$tag.'@example.invalid','role'=>'customer']);if(is_wp_error($uid))throw new RuntimeException('user');$s['uid']=$uid;$save($s);
    $order=wc_create_order(['customer_id'=>$uid]);$order->add_product(wc_get_product($id),1);$order->add_product(wc_get_product($other),1);$order->set_status('processing');$order->calculate_totals();$s['orders'][]=$order->save();$save($s);
    $run('personalized_merchandising',['products'=>[['id'=>$id,'menu_order'=>7,'featured'=>true]]],false);
    observe('personalized_merchandising',wc_get_product_object('simple',$id)->get_menu_order()===7&&wc_get_product_object('simple',$id)->get_featured()===true&&wc_get_product_object('simple',$other)->get_featured()===false,'product_oracle');
    $when=time()+300;$p=$run('promotion_engine_schedule',['product_ids'=>[$id],'discount_percent'=>25,'timestamp'=>$when],false);
    $s['promo']=$p['promotion_id']??null;$s['when']=$when;$save($s);
    observe('promotion_engine_schedule',is_string($s['promo'])&&wp_next_scheduled('prstudio_agency_apply_promotion',[$s['promo']])===$when&&wc_get_product($id)->get_sale_price()==='','scheduled_not_early');
    $run('promotion_engine_schedule',['product_ids'=>[$id],'timestamp'=>time()-60],false,true);
    $run('cookie_consent_manage',['enabled'=>true,'message'=>'QA consent only','policy_url'=>home_url('/qa-policy/')],false);
    $page=wp_insert_post(['post_type'=>'page','post_status'=>'draft','post_title'=>$tag],true);if(is_wp_error($page))throw new RuntimeException('page');$s['pages'][]=$page;$save($s);
    $run('privacy_policy_update',['post_id'=>$page,'title'=>'QA policy','content'=>'<p>Synthetic policy only</p>','status'=>'draft'],false);
    $run('b2b_wholesale_portal_manage',['enabled'=>true,'discount_percent'=>10,'minimum_order'=>50],false);
    $user=get_user_by('id',$uid);$user->set_role('wholesale_customer');
    $run('recommendation_engine_train',['limit'=>25],false);
    $run('currency_rates_update',['base'=>'EUR','rates'=>['USD'=>1.25],'as_of'=>'2026-01-01'],false);
    $save($s);
}elseif($phase==='verify'){
    $s=json_decode(file_get_contents($statefile),true,512,JSON_THROW_ON_ERROR);[$id,$other]=$s['products'];
    observe('personalized_merchandising',wc_get_product_object('simple',$id)->get_menu_order()===7&&wc_get_product_object('simple',$id)->get_featured()===true,'fresh_process');
    $next=wp_next_scheduled('prstudio_agency_apply_promotion',[$s['promo']]);
    observe('promotion_engine_schedule',$next===$s['when'],'fresh_process_cron');
    if($next!==false){wp_unschedule_event($next,'prstudio_agency_apply_promotion',[$s['promo']]);do_action('prstudio_agency_apply_promotion',$s['promo']);}
    observe('promotion_engine_schedule',(float)wc_get_product_object('simple',$id)->get_sale_price()===15.0&&wc_get_product_object('simple',$other)->get_sale_price()==='','cron_callback_effect');
    unset($_COOKIE['prstudio_cookie_consent']);ob_start();do_action('wp_footer');$html=ob_get_clean();
    observe('cookie_consent_manage',str_contains($html,'QA consent only')&&str_contains($html,'id="prstudio-cookie-consent"')&&str_contains($html,'_prstudio_cookie_nonce'),'fresh_process_render');
    $page=get_post($s['pages'][0]);observe('privacy_policy_update',$page&&$page->post_content==='<p>Synthetic policy only</p>'&&$page->post_status==='draft'&&(int)get_option('wp_page_for_privacy_policy')===$page->ID,'fresh_process_page');
    wp_set_current_user($s['uid']);observe('b2b_wholesale_portal_manage',(float)wc_get_product_object('simple',$other)->get_price()===27.0,'fresh_process_wholesale_price');
    wp_set_current_user(0);observe('b2b_wholesale_portal_manage',(float)wc_get_product_object('simple',$other)->get_price()===30.0,'retail_price_unchanged');
    $before=get_option($option,[]);
    $compile=static fn($cap,$mode)=>PRSTUDIO_UC_Command_Compiler::compile(['domain'=>'operations','operation_kind'=>'capability','operation'=>$cap,'args'=>['execution_mode'=>$mode,'payload'=>['product_id'=>$id]],'read_only'=>true]);
    $read=$compile('legacy.direct.recommendation-engine-serve','run');
    $schedule=$compile('legacy.direct.recommendation-engine-serve','schedule');
    $train=$compile('legacy.direct.recommendation-engine-train','run');
    observe('recommendation_engine_serve',!empty($read['read_only'])&&empty($read['mutation'])&&empty($schedule['read_only'])&&empty($train['read_only']),'read_only_contract_run_not_schedule_or_train');
    $hook='prstudio_ai_bridge_execute_recommendation_engine_serve';
    $adapter=static fn()=>null;
    add_filter($hook,$adapter);
    $withAdapter=$compile('legacy.direct.recommendation-engine-serve','run');
    remove_filter($hook,$adapter);
    observe('recommendation_engine_serve',empty($withAdapter['read_only']),'unknown_adapter_not_reclassified');
    $out=$run('recommendation_engine_serve',['product_id'=>$id],true);$match=false;foreach($out['recommendations']??[] as $rec){if((int)$rec['product_id']===$other&&(int)$rec['score']>=1)$match=true;}
    observe('recommendation_engine_serve',$match,'fresh_process_model');
    observe('recommendation_engine_train',isset($before['recommendation']['model']['pairs'][$id][$other])&&(int)$before['recommendation']['model']['pairs'][$id][$other]>=1,'persisted_aggregate_model');
    observe('recommendation_engine_serve',get_option($option,[])===$before,'read_only_state_unchanged');
    $persist=get_option($option,[]);observe('currency_rates_update',(float)($persist['finance']['currency_rates']['rates']['USD']??0)===1.25,'fresh_process_rate');
}elseif($phase==='cleanup'){
    $s=json_decode(file_get_contents($statefile),true,512,JSON_THROW_ON_ERROR);
    if(is_string($s['promo']))wp_clear_scheduled_hook('prstudio_agency_apply_promotion',[$s['promo']]);
    foreach($s['orders'] as $id){$o=wc_get_order($id);if($o)$o->delete(true);}
    foreach(array_merge($s['products'],$s['pages']) as $id)wp_delete_post($id,true);
    if($s['uid']){require_once ABSPATH.'wp-admin/includes/user.php';wp_delete_user($s['uid']);}
    if(!$s['role_existed'])remove_role('wholesale_customer');
    foreach([$option=>$s['old'],'wp_page_for_privacy_policy'=>$s['privacy']] as $k=>$v){if($v===false)delete_option($k);else update_option($k,$v,false);}
    observe('cleanup',get_option($option,false)===$s['old']&&get_option('wp_page_for_privacy_policy',false)===$s['privacy'],'restore');
}else throw new RuntimeException('unknown phase');
exit($fail?1:0);
