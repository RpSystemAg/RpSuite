<?php
declare(strict_types=1);
// Fast-path regression; actual WordPress/MariaDB/Chromium effects are tested separately.
define('ABSPATH', __DIR__);
define('PRSTUDIO_UC_TESTING', true);
define('HOUR_IN_SECONDS', 3600);
function wp_json_encode($v,$flags=0) { return json_encode($v,$flags); }
function sanitize_key($v): string { return preg_replace('/[^a-z0-9_-]/','',strtolower((string)$v)); }
function wp_salt($scheme): string { return 'fixture-salt'; }
function get_current_user_id(): int { return 73; }
function is_wp_error($v): bool { return $v instanceof WP_Error; }
class WP_Error {
    public function __construct(public string $code,public string $message,public array $data=[]) {}
    public function get_error_code(): string {return $this->code;}
}
function get_option($key,$default=null) { return $GLOBALS['fixture_options'][$key]??$default; }
function add_option($key,$value,$unused='',$autoload=false): bool {
    if(array_key_exists($key,$GLOBALS['fixture_options']))return false;
    $GLOBALS['fixture_options'][$key]=$value;return true;
}
function get_transient($key) {return $GLOBALS['fixture_transients'][$key]??false;}
function set_transient($key,$value,$ttl): bool {$GLOBALS['fixture_transients'][$key]=$value;return true;}
$GLOBALS['fixture_options']=[];
$GLOBALS['fixture_transients']=[];
class PRSTUDIO_UC_Performance_Budget {
    public static function wordpress_guard(...$args) {return true;}
    public static function plan_arguments(...$args): array {return [];}
}
function expect_frontend($value,string $label): void {
    if(!$value)throw new RuntimeException($label);
    echo "PASS $label\n";
}
class FixtureFrontendExecutor {
    public static array $calls=[];
    public static int $effects=0;
    public static function execute(array $args,array $cap) {
        self::$calls[]=$args;
        $route=$cap['source']['route'];
        $action=$cap['source']['action'];
        $cached=PRSTUDIO_UC_Request_Guard::lookup($route,$action,$args);
        if($cached!==null)return $cached;
        self::$effects++;
        $result=['executed'=>true,'mutated'=>true,'verified'=>true,'effect_number'=>self::$effects];
        PRSTUDIO_UC_Request_Guard::remember($route,$action,$args,$result);
        return $result;
    }
}
foreach (['idempotency','request-guard','execution-gateway'] as $name) {
    require $argv[1].'/includes/class-prstudio-uc-'.$name.'.php';
}
$method=new ReflectionMethod(PRSTUDIO_UC_Execution_Gateway::class,'execute_inline_cap');
foreach(['set_custom_css','append_custom_css','patch_asset','patch_template','inject_script','remove_injected_script','purge_cache'] as $action){
    $cap=['id'=>'legacy.browser.frontend-manage.'.str_replace('_','-',$action),'read_only'=>false,'executor'=>'FixtureFrontendExecutor::execute','source'=>['kind'=>'legacy_action','route'=>'/frontend-manage','action'=>$action]];
    $request=['request_id'=>'same-top-level-request','_owner_client_id'=>'owner-A'];
    $args=['fixture'=>'original'];
    $before=FixtureFrontendExecutor::$effects;
    $first=$method->invoke(null,$cap,$args,$request,[],microtime(true));
    $second=$method->invoke(null,$cap,$args,$request,[],microtime(true));
    expect_frontend($first['verification']['ok'] && $second['verification']['ok'] && $second['result']['idempotent_replay'] && FixtureFrontendExecutor::$effects===$before+1,$action.' preserves explicit request identity and replays the original receipt');
    $bad=$method->invoke(null,$cap,['fixture'=>'changed'],$request,[],microtime(true));
    expect_frontend(is_wp_error($bad)&&$bad->get_error_code()==='prstudio_idempotency_payload_conflict'&&FixtureFrontendExecutor::$effects===$before+1,$action.' rejects the same identity with a different payload');
    $other=$method->invoke(null,$cap,$args,array_replace($request,['_owner_client_id'=>'owner-B']),[],microtime(true));
    expect_frontend($other['verification']['ok'] && FixtureFrontendExecutor::$effects===$before+2,$action.' scopes identities to the authenticated owner');
    $dry=$method->invoke(null,$cap,$args,array_replace($request,['dry_run'=>true]),[],microtime(true));
    expect_frontend($dry['dry_run']===true&&FixtureFrontendExecutor::$effects===$before+2,$action.' dry-run never mutates');
}
$cap=['id'=>'legacy.browser.frontend-manage.append-custom-css','read_only'=>false,'executor'=>'FixtureFrontendExecutor::execute','source'=>['kind'=>'legacy_action','route'=>'/frontend-manage','action'=>'append_custom_css']];
$args=['fixture'=>'explicit-key','_idempotency_key'=>'nested-spoof'];
$first=$method->invoke(null,$cap,$args,['idempotency_key'=>'trusted-explicit-key','request_id'=>'first','_owner_client_id'=>'owner-C'],[],microtime(true));
$before=FixtureFrontendExecutor::$effects;
$second=$method->invoke(null,$cap,$args,['idempotency_key'=>'trusted-explicit-key','request_id'=>'second','_owner_client_id'=>'owner-C'],[],microtime(true));
expect_frontend($second['result']['idempotent_replay'] && FixtureFrontendExecutor::$effects===$before,'top-level explicit key takes precedence and survives a changed request ID');
$call=end(FixtureFrontendExecutor::$calls);
expect_frontend($call['_idempotency_key']==='trusted-explicit-key','nested identity cannot override the explicit top-level key');
