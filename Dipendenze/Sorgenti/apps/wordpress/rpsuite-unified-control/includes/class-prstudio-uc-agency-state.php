<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }
/** Request-scoped agency state; no operational state is persisted on WordPress. */
final class PRSTUDIO_UC_Agency_State {
    public const VERSION='2.0.0';
    private static array $request_states=array();
    private static function safe_name(string $name):string{$name=strtolower(trim($name));return preg_match('/^[a-z0-9][a-z0-9_-]{1,63}$/',$name)?$name:'invalid';}
    private static function clean($value,string $key='',int $depth=0){if($depth>8)return'[MAX_DEPTH]';if(preg_match('/password|passwd|secret|token|api[_-]?key|credential|authorization|cookie|session|oauth|code_verifier|private_key/i',$key))return'[REDACTED]';if(is_object($value))$value=get_object_vars($value);if(is_array($value)){$o=array();$n=0;foreach($value as $k=>$v){if($n++>=250){$o['_truncated']=true;break;}$o[$k]=self::clean($v,(string)$k,$depth+1);}return$o;}if(is_string($value))return strlen($value)>8192?substr($value,0,8192).'[TRUNCATED]':$value;return$value;}
    private static function all():array{return self::$request_states;}
    private static function store(array $all):bool{self::$request_states=$all;return true;}
    public static function read(string $name,array $defaults=array()):array{$name=self::safe_name($name);if('invalid'===$name)return$defaults;$all=self::all();$row=$all[$name]??null;return is_array($row)?array_replace_recursive($defaults,array_diff_key($row,array('_expires_at'=>1,'_updated_at'=>1))):$defaults;}
    public static function mutate(string $name,array $defaults,callable $callback){$name=self::safe_name($name);if('invalid'===$name)return null;$all=self::all();$state=self::read($name,$defaults);$result=$callback($state);$state=self::clean($state);$state['_state']=array('version'=>self::VERSION,'updated_gmt'=>gmdate('c'),'site'=>class_exists('PRSTUDIO_UC_Memory')?PRSTUDIO_UC_Memory::site_identity()['key']:'local');$state['_updated_at']=time();$all[$name]=$state;self::store($all);return$result;}
    public static function purge():bool{self::$request_states=array();if(function_exists('delete_option'))delete_option('prstudio_uc_agency_state_ephemeral');return true;}
}
