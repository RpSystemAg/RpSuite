<?php
declare(strict_types=1);
// Only disposable local site. Do not execute against an existing installation.
if (PHP_SAPI !== 'cli' || $argc < 3) exit(2);
$root=$argv[1];$mode=$argv[2];
if($mode==='install') define('WP_INSTALLING',true);
define('WP_ADMIN',true);
require $root.'/wp-load.php';
if(wp_get_environment_type()!=='local'||DB_NAME!=='rpsuite_acceptance'||!str_starts_with(DB_HOST,'127.0.0.1:')||!str_starts_with(WP_HOME,'http://127.0.0.1:')) throw new RuntimeException('Not a disposable loopback fixture');
function check(bool $ok,string $label):void{if(!$ok){echo 'FAIL '.$label.PHP_EOL;throw new RuntimeException($label);}echo 'PASS '.$label.PHP_EOL;}
function err($v,$code):bool{return is_wp_error($v)&&$v->get_error_code()===$code;}
if($mode==='install'){
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    require_once ABSPATH.'wp-admin/includes/plugin.php';
    wp_install('RpSuite recovery fixture','qa-admin','qa@example.invalid',false,'',bin2hex(random_bytes(24)));
    wp_installing(false);
    wp_set_current_user((int)get_user_by('login','qa-admin')->ID);
    foreach(['woocommerce/woocommerce.php','rpsuite-unified-control/prstudio-unified-control.php'] as $name){
        $r=activate_plugin($name);
        if(is_wp_error($r))throw new RuntimeException($r->get_error_message());
    }
    update_option('woocommerce_coming_soon','no');
    echo "PASS WordPress and both plugins installed\n";
    exit;
}
if(!defined('PRSTUDIO_UC_VERSION')||!class_exists('WC_Product_Simple'))throw new RuntimeException('Plugin activation missing');
$uid=(int)get_user_by('login','qa-admin')->ID;
wp_set_current_user($uid);
if($mode==='verify'){
    echo 'VERSIONS '.json_encode(['php'=>PHP_VERSION,'wordpress'=>get_bloginfo('version'),'woocommerce'=>WC_VERSION,'rpsuite'=>PRSTUDIO_UC_VERSION,'database'=>$GLOBALS['wpdb']->db_version()]).PHP_EOL;
    check(current_user_can('manage_options')&&current_user_can('update_plugins'),'real administrator capabilities');
    $health=PRSTUDIO_UC_Health::snapshot(['detail'=>'compact']);
    check(!empty($health['integrity']['verified']),'candidate package integrity');
}
function seed_work():array{
    $owner=str_repeat('a',64);
    $work=PRSTUDIO_UC_Work_Session::begin(['force'=>true,'objective'=>'Fixture interrupted file update','scope'=>['wordpress'],'_owner_hash'=>$owner]);
    $id=$work['work_id'];$resource='fixture-'.$id.'.txt';$path=ABSPATH.$resource;
    file_put_contents($path,'old');$before=hash_file('sha256',$path);
    check(PRSTUDIO_UC_Work_Session::capture_original($resource,$path)['ok'],'real backup captured');
    file_put_contents($path,'new');$after=hash_file('sha256',$path);
    PRSTUDIO_UC_Work_Session::record_change('file_write',$resource,['before_sha256'=>$before,'after_sha256'=>$after]);
    PRSTUDIO_UC_Work_Session::checkpoint_for($id,'file-patch','pending',['execution_observed'=>true,'mutated'=>true,'write_outcome'=>'executed_unverified'],'',$owner);
    // Accelerate the clock only in the dedicated test fixture.
    $all=get_option('prstudio_uc_active_works',[]);$w=$all[$id];
    $old=gmdate('c',time()-10800);
    $w['checkpoint']['updated_gmt']=$old;
    foreach($w['changes'] as &$row)$row['gmt']=$old;unset($row);
    $all[$id]=$w;update_option('prstudio_uc_active_works',$all,false);
    touch(PRSTUDIO_UC_Work_Session::work_dir($id).'/prechange.json',time()-10800);
    PRSTUDIO_UC_Work_Session::cleanup_stale_prechange();
    return [$id,$path,$owner,PRSTUDIO_UC_Work_Session::get($id)];
}
if($mode==='verify'){
    [$id,$path,$owner,$w]=seed_work();
    $conflict=PRSTUDIO_UC_Work_Session::ensure_for_objective('Other SEO','',['wordpress'],str_repeat('b',64));
    check(err($conflict,'prstudio_foreign_work_conflict'),'real persistent foreign-owner conflict reproduced');
    check(!empty($w['recovery_required']),'real GC marks stale work recovery-required');
    wp_set_current_user(0);
    check(err(PRSTUDIO_UC_Work_Session::administrator_recovery_preview($id),'prstudio_admin_recovery_forbidden'),'anonymous denied');
    $subscriber=wp_insert_user(['user_login'=>'qa-reader','user_email'=>'reader@example.invalid','user_pass'=>bin2hex(random_bytes(24)),'role'=>'subscriber']);
    if(is_wp_error($subscriber))throw new RuntimeException($subscriber->get_error_message());
    wp_set_current_user($subscriber);
    check(err(PRSTUDIO_UC_Work_Session::administrator_recovery_preview($id),'prstudio_admin_recovery_forbidden'),'subscriber denied');
    wp_set_current_user($uid);
    file_put_contents($path,'changed independently');
    check(err(PRSTUDIO_UC_Work_Session::administrator_recovery_preview($id),'prstudio_admin_recovery_hash'),'real disk hash mismatch rejected');
    check(is_file(PRSTUDIO_UC_Work_Session::work_dir($id).'/prechange.json'),'backup retained on mismatch');
    file_put_contents($path,'new');
    $preview=PRSTUDIO_UC_Work_Session::administrator_recovery_preview($id);
    if(is_wp_error($preview))throw new RuntimeException('preview '.$preview->get_error_code().': '.$preview->get_error_message());
    $fp=$preview['fingerprint'];
    $nonce=wp_create_nonce('prstudio_admin_recover:'.$id.':'.$fp);
    check(err(PRSTUDIO_UC_Work_Session::administrator_finalize_file_recovery($id,$fp,'invalid',true),'prstudio_admin_recovery_forbidden'),'real invalid WP nonce rejected');
    check(err(PRSTUDIO_UC_Work_Session::administrator_finalize_file_recovery($id,$fp,$nonce,false),'prstudio_admin_recovery_forbidden'),'explicit review required');
    $done=PRSTUDIO_UC_Work_Session::administrator_finalize_file_recovery($id,$fp,$nonce,true);
    if(is_wp_error($done))throw new RuntimeException('finalize '.$done->get_error_code().': '.$done->get_error_message());
    check(in_array($done['status'],['completed','completed_with_unverified_public_check'],true),'real administrative finalization');
    echo 'RPSUITE '.json_encode(['closure_status'=>$done['status'],'public_check'=>$done['post_finalize_consistency']??[]]).PHP_EOL;
    check(!PRSTUDIO_UC_Work_Session::get($id)&&file_get_contents($path)==='new','real DB session removed, file preserved');
    check(!is_file(PRSTUDIO_UC_Work_Session::work_dir($id).'/prechange.json'),'real rollback container removed after closure');
    check(!empty(PRSTUDIO_UC_Work_Session::completion_receipt($id,$owner)['work_released']),'original owner receives terminal receipt');
    check(!PRSTUDIO_UC_Work_Session::completion_receipt($id,str_repeat('b',64)),'foreign owner cannot retrieve receipt');
    $next=PRSTUDIO_UC_Work_Session::ensure_for_objective('New fixture SEO','',['wordpress'],str_repeat('b',64));
    check(is_array($next)&&$next['status']==='active','new authorized WordPress work admitted');
    // Genuine WooCommerce object and metadata persistence; not an MCP end-to-end write.
    $product=new WC_Product_Simple();$product->set_name('QA SEO recovery fixture');$product->set_status('publish');$product->set_regular_price('17.45');
    $pid=$product->save();
    check($pid>0,'WooCommerce fixture product stored');
    update_post_meta($pid,'rank_math_title','QA title after work recovery');
    check(get_post_meta($pid,'rank_math_title',true)==='QA title after work recovery','SEO metadata persisted in real WP database');
    PRSTUDIO_UC_Work_Session::checkpoint_for($next['work_id'],'seo-fixture','verified',['execution_observed'=>true,'mutated'=>true],'',str_repeat('b',64));
    check(!PRSTUDIO_UC_Work_Session::get($next['work_id']),'verified native mutation closes new work');
    // Separate process readback and two concurrent recovery calls use a second fixture.
    [$race,$racepath,$raceowner,$racework]=seed_work();
    $preview=PRSTUDIO_UC_Work_Session::administrator_recovery_preview($race);
    if(is_wp_error($preview))throw new RuntimeException('race preview '.$preview->get_error_code());
    $data=['id'=>$race,'path'=>$racepath,'fingerprint'=>$preview['fingerprint'],'product_id'=>$pid];
    file_put_contents(dirname(ABSPATH).'/race.json',wp_json_encode($data));
    echo 'PASS race fixture prepared'.PHP_EOL;
    return;
}
if($mode==='hold'){
    global $wpdb;
    $lock='prstudio-recover-'.substr(hash('sha256',ABSPATH),0,32);
    check('1'===(string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)',$lock,0)),'independent DB connection acquired lifecycle lock');
    try{
        $dir=dirname(ABSPATH);
        file_put_contents($dir.'/holder-ready','ready');
        $until=microtime(true)+30;
        while(!is_file($dir.'/owner-attempting')&&microtime(true)<$until)usleep(50000);
        check(is_file($dir.'/owner-attempting'),'owner attempt reached concurrent barrier');
        usleep(6500000);
    }finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
    return;
}
if($mode==='owner-attempt'){
    $data=json_decode(file_get_contents(dirname(ABSPATH).'/race.json'),true);
    $id=$data['id'];$path=$data['path'];$sha=hash_file('sha256',$path);
    file_put_contents(dirname(ABSPATH).'/owner-attempting','ready');
    $r=PRSTUDIO_UC_Work_Session::register_file_readback($id,basename($path),$sha,true,true,str_repeat('a',64));
    check(($r['reason']??'')==='work_lifecycle_busy'&&!($r['auto_finalized']??false),'original owner readback serialized against administrative recovery');
    check(PRSTUDIO_UC_Work_Session::get($id)!==[]&&is_file(PRSTUDIO_UC_Work_Session::work_dir($id).'/prechange.json'),'concurrent owner cannot delete backup or release active work');
    return;
}
if($mode==='attempt'){
    $data=json_decode(file_get_contents(dirname(ABSPATH).'/race.json'),true);
    $id=$data['id'];$fp=$data['fingerprint'];
    $nonce=wp_create_nonce('prstudio_admin_recover:'.$id.':'.$fp);
    $result=PRSTUDIO_UC_Work_Session::administrator_finalize_file_recovery($id,$fp,$nonce,true);
    echo 'RPSUITE '.json_encode(['outcome'=>is_wp_error($result)?$result->get_error_code():$result['status']]).PHP_EOL;
    return;
}
if($mode==='readback'){
    $d=json_decode(file_get_contents(dirname(ABSPATH).'/race.json'),true);
    check(!PRSTUDIO_UC_Work_Session::get($d['id']),'concurrent work released');
    check(file_get_contents($d['path'])==='new','concurrent recovery kept file');
    check(get_post_meta($d['product_id'],'rank_math_title',true)==='QA title after work recovery','independent process reads stored SEO metadata');
    $p=wc_get_product($d['product_id']);
    check($p&&$p->get_regular_price()==='17.45','independent WooCommerce price readback');
    return;
}
throw new RuntimeException('Unknown fixture mode');
