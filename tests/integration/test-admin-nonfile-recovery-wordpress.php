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
if($mode==='reserve'){
    $route=['kind'=>'capability','capability'=>'legacy.direct.update-object-meta','arguments'=>['object_type'=>'post','object_id'=>(int)$case,'key'=>'rank_math_title','action'=>'set','value'=>'QA probe']];
    $work=PRSTUDIO_UC_Work_Session::ensure_for_objective('parallel '.$case,'',['wordpress'],$owner,$route);
    echo 'RPSUITE '.wp_json_encode(['outcome'=>is_wp_error($work)?$work->get_error_code():$work['work_id']]).PHP_EOL;
    return;
}
if($mode==='release'){
    $rows=get_option('prstudio_uc_active_works',[]);
    check(count($rows)===20,'twenty durable reservations survive concurrent admissions');
    $resources=array_column($rows,'_resource');
    check(count(array_unique($resources))===20,'all resource reservations unique');
    foreach($rows as $id=>$row){
        check(PRSTUDIO_UC_Work_Session::get($id)===$row,'independent readback '.$id);
        PRSTUDIO_UC_Work_Session::abort(['work_id'=>$id]);
    }
    return;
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
    if(!WC()->cart)wc_load_cart();
    $cart=WC()->cart;
    $cart->empty_cart();
    $item=$cart->add_to_cart($pid,2);
    $cart->calculate_totals();
    check($item&&$cart->get_cart_contents_count()===2&&(float)$cart->get_subtotal()===34.9,'cart quantity and subtotal');
    $order_id=WC()->checkout()->create_order(['billing_first_name'=>'Synthetic','billing_last_name'=>'QA','billing_country'=>'IT','shipping_method'=>[],'payment_method'=>'']);
    if(is_wp_error($order_id))throw new RuntimeException($order_id->get_error_message());
    $order=wc_get_order($order_id);
    check($order&&$order->get_item_count()===2&&(float)$order->get_subtotal()===34.9&&!$order->is_paid(),'checkout creates expected unpaid order');
    $cart->empty_cart();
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
    if($case==='commerce'){
        $cap='legacy.direct.update-product';$args=['id'=>$pid,'regular_price'=>'19.95','stock_quantity'=>8];
    }
    if($case==='taxonomy'){
        $term=wp_insert_term('QA category '.wp_generate_uuid4(),'product_cat');
        $cap='legacy.direct.upsert-term';$args=['id'=>(int)$term['term_id'],'taxonomy'=>'product_cat','description'=>'QA new category'];
    }
    if($case==='settings'){
        update_option('blogdescription','QA original description');
        $cap='legacy.security-identity.settings-manage.update-settings';
        $args=['values'=>['blogdescription'=>'QA new description']];
    }
    if($case==='order'){
        $order=wc_create_order();
        $note=$order->add_order_note('QA initial private note');
        $cap='legacy.orders-customers.orders-manage.update-note';
        $args=['order_id'=>$order->get_id(),'note_id'=>(int)$note,'content'=>'QA revised private note'];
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
    if($case==='taxonomy'){
        add_action('edited_term',$f,999,0);
    }elseif($case==='settings'){
        add_action('update_option_blogdescription',$f,999,0);
    }elseif($case==='order'){
        add_action('edit_comment',$f,999,0);
    }elseif(in_array($case,['product','commerce'],true)){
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
        $rpc=new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'dispatch_rpc');
        $other=wp_insert_post(['post_type'=>'post','post_title'=>'QA disjoint','post_status'=>'draft']);
        $probe=static function($target)use($rpc,$args,$auth){
            unset($args['expected_before']);
            $args['object_id']=$target;$args['value']='QA parallel';
            $auth['client_id']='qa-disjoint';
            return $rpc->invoke(null,['jsonrpc'=>'2.0','id'=>2,'method'=>'tools/call','params'=>['name'=>'prstudio_command','arguments'=>['operation'=>'legacy.direct.update-object-meta','operation_kind'=>'capability','args'=>$args,'objective'=>'Independent SEO '.$target,'idempotency_key'=>wp_generate_uuid4(),'read_only'=>false]]],$auth);
        };
        $probe($pid);
        check(get_post_meta($pid,'rank_math_title',true)==='QA title after','overlapping native write refused');
        $probe($other);
        check(get_post_meta($other,'rank_math_title',true)==='QA parallel'&&PRSTUDIO_UC_Work_Session::get($id)===$w,'independent native write completes without losing pending work');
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
    if($case==='taxonomy')check(get_term($args['id'],'product_cat')->description==='QA new category','term description persists');
    if($case==='settings')check(get_option('blogdescription')==='QA new description','configuration persists');
    if($case==='order')check(get_comment($args['note_id'])->comment_content==='QA revised private note','order note persists');
    if($case==='commerce'){
        $p=wc_get_product($pid);
        check((string)$p->get_price()==='19.95'&&(int)$p->get_stock_quantity()===8,'price and inventory both updated');
        $p->set_stock_quantity(7);$p->save();
        check(err(PRSTUDIO_UC_Work_Session::administrator_recovery_preview($id),'prstudio_nonfile_mismatch'),'partial commerce effect rejected');
        $p->set_stock_quantity(8);$p->save();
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
    check(wc_get_product($pid)->get_regular_price()===($case==='commerce'?'19.95':'17.45')&&(int)wc_get_product($pid)->get_stock_quantity()===($case==='commerce'?8:5),'price and inventory preserved');
    $next=PRSTUDIO_UC_Work_Session::ensure_for_objective('New post-recovery write','',['wordpress'],$foreign);
    check(is_array($next)&&!empty($next['work_id']),'new authorized work admitted after non-file recovery');
    PRSTUDIO_UC_Work_Session::abort(['work_id'=>$next['work_id']]);
    return;
}
throw new RuntimeException('Unknown fixture phase');
