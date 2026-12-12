<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require $argv[1];
if (wp_get_environment_type() !== 'local' || !in_array(wp_parse_url(home_url(),PHP_URL_HOST),['localhost','127.0.0.1','[::1]'],true)) {
    throw new RuntimeException('Disposable loopback WordPress only');
}

function expect_redirect_work(bool $ok,string $label,$details=null): void {
    if (!$ok) throw new RuntimeException($label . ' ' . wp_json_encode($details));
    echo 'PASS ', $label, PHP_EOL;
}

if (!class_exists('RankMath\Redirections\DB')) throw new RuntimeException('Enable the Rank Math Redirections module in the fixture.');
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
\RankMath\Installer::create_tables(['redirections']);
$owner = ['client_id'=>'redirect-fixture-' . wp_generate_uuid4(),'scope'=>'prstudio.read prstudio.write'];
$other = ['client_id'=>'other-redirect-fixture','scope'=>'prstudio.read prstudio.write'];
$call = new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'call_tool');
$previous_fixture = PRSTUDIO_UC_Work_Session::active();
if (($previous_fixture['objective']??'')==='Create only the fixture redirect') {
    PRSTUDIO_UC_Work_Session::abort(['work_id'=>$previous_fixture['work_id'],'restore_changes'=>false]);
}
$source = '/rpverify-' . wp_generate_uuid4();
$destination = home_url('/rpverify-destination/');
$observed_destination = home_url('/wrong-target/');
$canonical_hop = false;
$http_calls = 0;
add_filter('pre_http_request', static function($pre,array $options,string $url) use ($source,&$observed_destination,&$http_calls,&$canonical_hop) {
    if (!in_array($url,[home_url($source),home_url($source.'/')],true)) return new WP_Error('fixture_network_blocked','Fixture network disabled');
    expect_redirect_work($options['redirection']===0 && $options['cookies']===array(),'probe is anonymous and checks only the first hop');
    $http_calls++;
    $location=$canonical_hop && $url===home_url($source)?home_url($source.'/'):$observed_destination;
    return ['response'=>['code'=>301],'headers'=>['location'=>$location],'body'=>''];
},10,3);

$upsert = ['operation'=>PRSTUDIO_UC_Work_Session::RANK_MATH_REDIRECT,'mode'=>'execute','objective'=>'Create only the fixture redirect',
    'args'=>['source'=>$source,'destination'=>$destination,'header_code'=>301,'status'=>'active']];
$result = $call->invoke(null,'prstudio_command',$upsert,$owner);
expect_redirect_work(is_array($result)&&!empty($result['work_id'])&&!empty($result['result']['id']),'public redirect write returns its real Rank Math identity',$result);
$work_id=$result['work_id'];
$redirect_id=$result['result']['id'];
$stored=PRSTUDIO_UC_Work_Session::get($work_id);
$target=$stored['checkpoint']['last_details']['redirect']??[];
expect_redirect_work(($target['redirect_id']??0)===$redirect_id && ($result['next_action']['arguments']['work_id']??'')===$work_id,'same-work verification is advertised with a persisted target',$stored);
$turn=PRSTUDIO_UC_Turn::normalize($result,'corr_'.str_repeat('a',32),'prstudio_command');
$wire=(new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'tool_success'))->invoke(null,$turn,'prstudio_command','',$owner);
expect_redirect_work($wire['structuredContent']['terminal']===false&&($wire['structuredContent']['next_action']['arguments']['work_id']??'')===$work_id,
    'terminal-state normalization preserves the executable redirect recovery continuation',$wire['structuredContent']);
$blocked=$call->invoke(null,'prstudio_command',array_replace($upsert,['objective'=>'A separate write','args'=>['source'=>$source.'-different','destination'=>$destination]]),$owner);
expect_redirect_work(is_wp_error($blocked)&&$blocked->get_error_code()==='prstudio_active_work_requires_verification'&&$blocked->get_error_data()['executed']===false,'other write is blocked before dispatch');
$request=['operation'=>'legacy.direct.prstudio-work-finalize','operation_kind'=>'capability','objective'=>'Finalize under a different objective',
    'args'=>['work_id'=>$work_id,'postcondition_verified'=>true,'connectivity_verified'=>true]];
$denied=$call->invoke(null,'prstudio_command',$request,$other);
expect_redirect_work(is_wp_error($denied)&&$denied->get_error_code()==='prstudio_work_missing'&&$http_calls===0,'different client cannot close protected work',$denied);
$read_only=$call->invoke(null,'prstudio_recover',['operation'=>'finalize_redirect','work_id'=>$work_id,'read_only'=>true],$owner);
expect_redirect_work(is_wp_error($read_only)&&$http_calls===0,'read-only scope cannot finalize');
$wrong=$call->invoke(null,'prstudio_command',$request,$owner);
expect_redirect_work(is_wp_error($wrong)&&$wrong->get_error_code()==='prstudio_redirect_public_mismatch'&&PRSTUDIO_UC_Work_Session::get($work_id),'legacy capability routes to existing work but a wrong Location keeps it open',$wrong);
$observed_destination=$destination;
$canonical_hop=true;
$snapshot=WPAIB_Enterprise::rank_math_redirects(['action'=>'get','id'=>$redirect_id]);
$done=$call->invoke(null,'prstudio_command',$request,$owner);
expect_redirect_work(is_array($done)&&!empty($done['verified'])&&!empty($done['work_released'])&&!PRSTUDIO_UC_Work_Session::get($work_id)&&
    ($done['post_finalize_consistency']['source_canonical_hop']['location']??'')===home_url($source.'/'),'two agreeing checks release the original work after a canonical slash',$done);
expect_redirect_work(WPAIB_Enterprise::rank_math_redirects(['action'=>'get','id'=>$redirect_id])===$snapshot,'finalization never replays the redirect write');
$replay=$call->invoke(null,'prstudio_recover',['operation'=>'finalize_redirect','work_id'=>$work_id],$owner);
expect_redirect_work(!empty($replay['idempotent_replay'])&&$http_calls===3,'lost finalization response is recoverable without new HTTP or redirect writes',$replay);

$legacy=PRSTUDIO_UC_Work_Session::begin(['objective'=>'before the fix','force'=>true]);
PRSTUDIO_UC_Work_Session::checkpoint_for($legacy['work_id'],'original_redirect','pending',[
    'capability'=>PRSTUDIO_UC_Work_Session::RANK_MATH_REDIRECT,'status'=>'execution_result_unverified','write_outcome'=>'executed_unverified',
]);
$legacy_request=['operation'=>'finalize_redirect','work_id'=>$legacy['work_id']];
$incomplete=$call->invoke(null,'prstudio_recover',$legacy_request,$owner);
expect_redirect_work(is_wp_error($incomplete)&&$incomplete->get_error_code()==='prstudio_redirect_target_required','legacy checkpoint requires the original exact target');
$legacy_done=$call->invoke(null,'prstudio_recover',$legacy_request+['args'=>$target],$owner);
expect_redirect_work(is_array($legacy_done)&&!empty($legacy_done['verified']),'an existing pre-upgrade redirect checkpoint can be verified and finalized',$legacy_done);
