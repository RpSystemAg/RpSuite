<?php
declare(strict_types=1);
// Only the dedicated local fixture created by tools/system_acceptance/admin_recovery.py.
if(PHP_SAPI!=='cli'||$argc!==4)exit(2);
define('WP_ADMIN',true);
require $argv[1].'/wp-load.php';
if(wp_get_environment_type()!=='local'||DB_NAME!=='rpsuite_acceptance'||!str_starts_with(DB_HOST,'127.0.0.1:')||!str_starts_with(WP_HOME,'http://127.0.0.1:')||!class_exists('WC_Product_Simple'))throw new RuntimeException('isolated fixture required');
$mode=$argv[2];$case=$argv[3];$dir=dirname(ABSPATH);$statefile=$dir.'/nonfile-'.$case.'.json';
$uid=(int)get_user_by('login','qa-admin')->ID;wp_set_current_user($uid);
$auth=['client_id'=>'qa-nonfile-'.$case,'scope'=>'prstudio.read prstudio.write','scopes'=>['wp_ai_bridge.read','wp_ai_bridge.write']];
$owner=hash_hmac('sha256',$auth['client_id'],wp_salt('auth').'|prstudio-mcp-task-owner');
$foreign=str_repeat('e',64);
function check(bool $ok,string $label):void{if(!$ok){echo 'FAIL '.$label.PHP_EOL;throw new RuntimeException($label);}echo 'PASS '.$label.PHP_EOL;}
function err($v,$code):bool{return is_wp_error($v)&&$v->get_error_code()===$code;}
function age_work(string $id):array{
    $all=get_option('prstudio_uc_active_works',[]);$w=$all[$id]??[];
    check(isset($w['nonfile_recovery']),'native dispatch persisted pre-effect intent');
    $old=gmdate('c',time()-10800);
    $w['nonfile_recovery']['prepared_gmt']=$old;
    if(isset($w['checkpoint']))$w['checkpoint']['updated_gmt']=$old;
    $all[$id]=$w;update_option('prstudio_uc_active_works',$all,false);
    PRSTUDIO_UC_Work_Session::cleanup_stale_prechange();
    $w=PRSTUDIO_UC_Work_Session::get($id);
    check(!empty($w['recovery_required']),'GC detects stale non-file work without rollback file');
    return $w;
}
if($mode==='normal'){
    $rpc=new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'dispatch_rpc');
    $call=static function(string $cap,array $args,string $objective)use($rpc,$auth){
        return $rpc->invoke(null,['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>'prstudio_command','arguments'=>['operation'=>$cap,'operation_kind'=>'capability','args'=>$args,'objective'=>$objective,'idempotency_key'=>wp_generate_uuid4(),'read_only'=>false]]],$auth);
    };
    $p=new WC_Product_Simple();$p->set_name('QA ordinary before');$p->set_status('publish');$p->set_regular_price('17.45');$pid=$p->save();
    update_post_meta($pid,'rank_math_title','QA before');
    $args=['object_type'=>'post','object_id'=>$pid,'key'=>'rank_math_title','action'=>'set','value'=>'QA ordinary after','expected_before'=>'wrong'];
    $bad=$call('legacy.direct.update-object-meta',$args,'QA stale precondition');
    check(get_post_meta($pid,'rank_math_title',true)==='QA before','stale metadata precondition prevents execution');
    check(!PRSTUDIO_UC_Work_Session::active(),'stale precondition does not strand a session');
    $args['expected_before']='QA before';
    $good=$call('legacy.direct.update-object-meta',$args,'QA normal meta');
    $e=$good['result']['structuredContent']??[];
    check(get_post_meta($pid,'rank_math_title',true)==='QA ordinary after','normal native metadata mutation persists');
    check(!PRSTUDIO_UC_Work_Session::active(),'normal metadata mutation closes work automatically');
    check(($e['ok']??false)===true,'normal metadata response remains successful');
    $good=$call('legacy.direct.update-product',['id'=>$pid,'name'=>'QA ordinary renamed','description'=>'<p>QA ordinary product</p>'],'QA normal product');
    $e=$good['result']['structuredContent']??[];
    check(wc_get_product($pid)->get_name()==='QA ordinary renamed'&&wc_get_product($pid)->get_description()==='<p>QA ordinary product</p>','normal product content persisted');
    check(!PRSTUDIO_UC_Work_Session::active(),'normal product mutation closes work automatically');
    check(($e['ok']??false)===true,'normal product response remains successful');
    $v=new WC_Product_Variable();$v->set_name('QA variable before');$v->set_status('draft');$vid=$v->save();
    $good=$call('legacy.direct.update-product',['id'=>$vid,'description'=>'<p>QA variable legacy path</p>'],'QA unsupported variable product');
    check(wc_get_product($vid)->get_description()==='<p>QA variable legacy path</p>','unsupported variable product retains existing native path');
    check(!PRSTUDIO_UC_Work_Session::active(),'unsupported normal operation closes through existing verifier');
    return;
}
if($mode==='seed'){
    $p=new WC_Product_Simple();$p->set_name('QA '.$case.' before');$p->set_status('publish');$p->set_regular_price('17.45');$p->set_manage_stock(true);$p->set_stock_quantity(5);$pid=$p->save();
    check($pid>0,'synthetic product stored');
    $args=['object_type'=>'post','object_id'=>$pid,'key'=>'rank_math_title','action'=>'set','value'=>'QA title after','expected_before'=>'QA title before'];
    $cap='legacy.direct.update-object-meta';
    update_post_meta($pid,'rank_math_title','QA title before');
    if($case==='term-delete'){
        $term=wp_insert_term('QA term '.wp_generate_uuid4(),'product_cat');
        if(is_wp_error($term))throw new RuntimeException($term->get_error_message());
        $tid=(int)$term['term_id'];update_term_meta($tid,'rank_math_title','');
        $args=['object_type'=>'term','object_id'=>$tid,'key'=>'rank_math_title','action'=>'delete','expected_before'=>''];
    }
    if($case==='product'){
        $cap='legacy.direct.update-product';$args=['id'=>$pid,'description'=>'<p>QA description after interruption</p>','short_description'=>'QA short description'];
    }
    $work=PRSTUDIO_UC_Work_Session::ensure_for_objective('QA native non-file '.$case,'',['wordpress'],$owner);
    check(is_array($work)&&!empty($work['work_id']),'original owner work created');
    file_put_contents($statefile,wp_json_encode(['id'=>$work['work_id'],'pid'=>$pid,'cap'=>$cap,'args'=>$args]),LOCK_EX);
    return;
}
$s=json_decode(file_get_contents($statefile),true,512,JSON_THROW_ON_ERROR);
$id=$s['id'];$pid=$s['pid'];$args=$s['args'];
if($mode==='crash'){
    $f=static function()use($id){
        $w=PRSTUDIO_UC_Work_Session::get($id);
        check(isset($w['nonfile_recovery']['expected_digest']),'intent persisted before native effect returned');
        echo 'PASS deliberate process interruption after or before real native database effect'.PHP_EOL;
        exit(77);
    };
    if($case==='product'){
        add_action('woocommerce_update_product',static function($product_id)use($pid,$f){if((int)$product_id===$pid)$f();},999,1);
    }elseif($case==='term-delete'){
        add_action('deleted_term_meta',static function($meta_ids,$term_id,$key)use($args,$f){if((int)$term_id===$args['object_id']&&$key===$args['key'])$f();},999,3);
    }elseif($case==='before'){
        add_filter('update_post_metadata',static function($check,$object_id,$key)use($pid,$f){if((int)$object_id===$pid&&$key==='rank_math_title')$f();return $check;},999,3);
    }else{
        add_action('updated_post_meta',static function($meta_id,$object_id,$key)use($pid,$f){if((int)$object_id===$pid&&$key==='rank_math_title')$f();},999,3);
    }
    $rpc=new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'dispatch_rpc');
    $result=$rpc->invoke(null,['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>'prstudio_command','arguments'=>['operation'=>$s['cap'],'operation_kind'=>'capability','args'=>$args,'objective'=>'QA native non-file '.$case,'work_id'=>$id,'idempotency_key'=>wp_generate_uuid4(),'read_only'=>false]]],$auth);
    $e=$result['result']['structuredContent']??$result['error']??[];
    echo 'FAIL native dispatch did not reach deliberate interruption: '.wp_json_encode(['status'=>$e['status']??null,'error'=>$e['error']??$e['code']??null,'message'=>$e['message']??null,'data'=>$e['data']??null]).PHP_EOL;
    exit(3);
}
if($mode==='recover'){
    $w=age_work($id);
    check(err(PRSTUDIO_UC_Work_Session::ensure_for_objective('QA native non-file '.$case,$id,['wordpress'],$owner),'prstudio_active_work_requires_verification'),'original owner cannot replay pending effect');
    check(err(PRSTUDIO_UC_Work_Session::ensure_for_objective('Other SEO','',['wordpress'],$foreign),'prstudio_foreign_work_conflict'),'foreign authorization remains blocked');
    if($case==='before'){
        check(get_post_meta($pid,'rank_math_title',true)==='QA title before','pre-effect crash did not mutate database');
        check(err(PRSTUDIO_UC_Work_Session::administrator_recovery_preview($id),'prstudio_nonfile_mismatch'),'pre-effect crash cannot be certified as applied');
        check(err(PRSTUDIO_UC_Work_Session::finalize(['work_id'=>$id,'postcondition_verified'=>true,'connectivity_verified'=>true,'_owner_hash'=>$owner]),'prstudio_nonfile_mismatch'),'asserted flags cannot bypass independent evidence');
        // Explicit test-only cleanup of a known unexecuted synthetic case.
        PRSTUDIO_UC_Work_Session::abort(['work_id'=>$id,'restore_changes'=>false]);
        return;
    }
    if($case==='meta'){
        check(get_post_meta($pid,'rank_math_title',true)==='QA title after','independent process sees committed metadata');
        update_post_meta($pid,'rank_math_title','external change');
        check(err(PRSTUDIO_UC_Work_Session::administrator_recovery_preview($id),'prstudio_nonfile_mismatch'),'changed target blocks recovery');
        update_post_meta($pid,'rank_math_title','QA title after');
        add_post_meta($pid,'rank_math_title','duplicate');
        check(err(PRSTUDIO_UC_Work_Session::administrator_recovery_preview($id),'prstudio_nonfile_readback'),'duplicate metadata blocks recovery');
        delete_post_meta($pid,'rank_math_title','duplicate');
    }
    if($case==='term-delete'){
        check(!metadata_exists('term',$args['object_id'],'rank_math_title'),'term metadata deletion really committed');
        update_term_meta($args['object_id'],'rank_math_title','');
        check(err(PRSTUDIO_UC_Work_Session::administrator_recovery_preview($id),'prstudio_nonfile_mismatch'),'empty metadata is not the same as deleted metadata');
        delete_term_meta($args['object_id'],'rank_math_title');
    }
    if($case==='product'){
        $p=wc_get_product($pid);
        check($p&&$p->get_description()==='<p>QA description after interruption</p>'&&$p->get_short_description()==='QA short description','real WooCommerce content committed');
        $p->set_regular_price('18.00');$p->save();
        check(err(PRSTUDIO_UC_Work_Session::administrator_recovery_preview($id),'prstudio_nonfile_mismatch'),'collateral price mutation blocks content recovery');
        $p->set_regular_price('17.45');$p->save();
    }
    wp_set_current_user(0);
    check(err(PRSTUDIO_UC_Work_Session::administrator_recovery_preview($id),'prstudio_admin_recovery_forbidden'),'non-file recovery requires administrator');
    wp_set_current_user($uid);
    $preview=PRSTUDIO_UC_Work_Session::administrator_recovery_preview($id);
    if(is_wp_error($preview))throw new RuntimeException('nonfile preview '.$preview->get_error_code().': '.$preview->get_error_message());
    check($preview['kind']==='nonfile'&&$preview['nonfile']['execution_attribution_verified']===false,'database proof does not falsely certify attribution');
    $fp=$preview['fingerprint'];$nonce=wp_create_nonce('prstudio_admin_recover:'.$id.':'.$fp);
    check(err(PRSTUDIO_UC_Work_Session::administrator_finalize_file_recovery($id,$fp,'invalid',true),'prstudio_admin_recovery_forbidden'),'invalid nonce denied for non-file effect');
    check(err(PRSTUDIO_UC_Work_Session::administrator_finalize_file_recovery($id,$fp,$nonce,false),'prstudio_admin_recovery_forbidden'),'explicit acceptance required for non-file effect');
    $done=PRSTUDIO_UC_Work_Session::administrator_finalize_file_recovery($id,$fp,$nonce,true);
    if(is_wp_error($done))throw new RuntimeException('nonfile finalize '.$done->get_error_code().': '.$done->get_error_message());
    check(!PRSTUDIO_UC_Work_Session::get($id),'non-file work released without replay');
    $receipt=PRSTUDIO_UC_Work_Session::completion_receipt($id,$owner);
    check(!empty($receipt['nonfile_readback']['postcondition_verified'])&&$receipt['nonfile_readback']['execution_attribution_verified']===false,'original owner receipt preserves exact evidence limits');
    check(!PRSTUDIO_UC_Work_Session::completion_receipt($id,$foreign),'foreign owner cannot read non-file receipt');
    check(wc_get_product($pid)->get_regular_price()==='17.45'&&(int)wc_get_product($pid)->get_stock_quantity()===5,'price and inventory preserved');
    $next=PRSTUDIO_UC_Work_Session::ensure_for_objective('New post-recovery write','',['wordpress'],$foreign);
    check(is_array($next)&&!empty($next['work_id']),'new authorized work admitted after non-file recovery');
    PRSTUDIO_UC_Work_Session::abort(['work_id'=>$next['work_id']]);
    return;
}
throw new RuntimeException('Unknown fixture phase');
