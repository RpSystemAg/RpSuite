<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }
/**
 * Bounded ephemeral runtime memory. No filesystem chain, summary, replay or
 * historical memory is written on WordPress. The Local Authority remains the
 * knowledge source; this option only bridges short-lived execution state.
 */
final class PRSTUDIO_UC_Memory {
    public const VERSION = '2.0.0';
    private static ?array $request_state = null;
    private const MAX_RESOURCES = 64;
    private const MAX_MISSIONS = 16;
    private const MAX_VALUE_BYTES = 2048;
    private const MAX_STATE_BYTES = 524288;
    private static function day(): int { return defined('DAY_IN_SECONDS')?(int)DAY_IN_SECONDS:86400; }
    public static function root(): string { return PRSTUDIO_UC_Storage::root(); }
    public static function installation_identity(): string { $o='prstudio_uc_installation_identity'; if(function_exists('get_option')){$e=(string)get_option($o,'');if(preg_match('/^[a-f0-9]{32,64}$/',$e))return$e;try{$c=bin2hex(random_bytes(24));}catch(Throwable $x){$c=hash('sha256',uniqid('prstudio-install-',true));}update_option($o,$c,false);return$c;}return substr(hash('sha256',(defined('ABSPATH')?ABSPATH:__DIR__).'|prstudio-installation'),0,48); }
    public static function legacy_site_identity(): array { $url=function_exists('home_url')?(string)home_url('/'):(function_exists('site_url')?(string)site_url('/'):'local://wordpress/');$parts=function_exists('wp_parse_url')?wp_parse_url($url):parse_url($url);$parts=is_array($parts)?$parts:array();$host=strtolower((string)($parts['host']??'wordpress'));$path='/'.trim((string)($parts['path']??'/'),'/');if('//'===$path)$path='/';$blog=function_exists('get_current_blog_id')?(int)get_current_blog_id():1;$canonical=$host.'|'.$path.'|'.$blog;$slug=trim((string)preg_replace('/[^a-z0-9.-]+/','-',$host),'-.');return array('key'=>($slug?substr($slug,0,50).'-':'').substr(hash('sha256',$canonical),0,16),'host'=>$host,'path'=>$path,'blog_id'=>$blog,'canonical_hash'=>hash('sha256',$canonical)); }
    public static function site_identity(): array { $l=self::legacy_site_identity();$i=self::installation_identity();$c=$l['host'].'|'.$l['path'].'|'.$l['blog_id'].'|'.$i;$slug=trim((string)preg_replace('/[^a-z0-9.-]+/','-',(string)$l['host']),'-.');return array('key'=>($slug?substr($slug,0,50).'-':'').substr(hash('sha256',$c),0,20),'host'=>$l['host'],'path'=>$l['path'],'blog_id'=>$l['blog_id'],'installation_id_hash'=>hash('sha256',$i),'canonical_hash'=>hash('sha256',$c)); }
    public static function site_dir(): string { return self::root(); }
    public static function summary_path(): string { return ''; }
    private static function defaults(): array { return array('version'=>5,'sequence'=>0,'last_hash'=>str_repeat('0',64),'resources'=>array(),'missions'=>array(),'metrics'=>array(),'context'=>array(),'context_expires'=>0,'updated_gmt'=>gmdate('c')); }
    private static function clean($value,string $key='',int $depth=0){if($depth>6)return'[MAX_DEPTH]';if(preg_match('/password|secret|token|api[_-]?key|credential|authorization|cookie|session|oauth|code_verifier|private_key/i',$key))return'[REDACTED]';if(is_object($value))$value=get_object_vars($value);if(is_array($value)){$o=array();$n=0;foreach($value as $k=>$v){if($n++>=60){$o['_truncated']=true;break;}$o[$k]=self::clean($v,(string)$k,$depth+1);}return$o;}if(is_string($value)){$value=(string)preg_replace('/\\bBearer\\s+\\S+/i','Bearer [REDACTED]',$value);$value=(string)preg_replace('/([?&](?:access_token|refresh_token|token|api[_-]?key|secret|password|code|code_verifier)=)[^&#\\s]+/i','$1[REDACTED]',$value);return strlen($value)>self::MAX_VALUE_BYTES?substr($value,0,self::MAX_VALUE_BYTES).'[TRUNCATED]':$value;}return$value;}
    private static function redact_transport($value, string $key = '', int $depth = 0) {
        if ($depth > 64) return '[MAX_TRANSPORT_DEPTH]';
        if (preg_match('/password|secret|token|api[_-]?key|credential|authorization|cookie|session|oauth|code_verifier|private_key/i', $key)) {
            return '[REDACTED]';
        }
        // A schema properties map can be empty. It still has an object wire type.
        if ($value instanceof stdClass && get_object_vars($value) === array()) return $value;
        if (is_object($value)) $value = get_object_vars($value);
        if (is_array($value)) {
            $clean = array();
            foreach ($value as $name => $item) {
                $clean[$name] = self::redact_transport($item, (string)$name, $depth + 1);
            }
            if (($value['encoding'] ?? null) === 'utf-8' && is_string($value['path'] ?? null)
                && is_string($value['content'] ?? null) && is_string($clean['content'] ?? null)
                && $value['content'] !== $clean['content'] && is_string($value['delivered_sha256'] ?? null)
                && hash_equals($value['delivered_sha256'], hash('sha256', $value['content']))) {
                // Preserve the original page checksum, but describe the text
                // that the post-redaction response actually delivers.
                $clean['redacted'] = true;
                $clean['delivered_sha256'] = hash('sha256', $clean['content']);
            }
            return $clean;
        }
        if (is_string($value)) {
            $value = (string)preg_replace('/\bBearer\s+\S+/i', 'Bearer [REDACTED]', $value);
            $value = (string)preg_replace('/((?:[?&]|&amp;)(?:access_token|refresh_token|id_token|token|api[_-]?key|client_secret|secret|password|code|code_verifier)=)[^&#\s<>\x22\x27]+/i', '$1[REDACTED]', $value);
        }
        return $value;
    }
    public static function redact($value){return self::redact_transport($value);}
    private static function fingerprint_value($value,int $depth=0){if($depth>128)throw new RuntimeException('Fingerprint structure exceeds maximum depth.');if(is_object($value))$value=get_object_vars($value);if(is_array($value)){$o=array();foreach($value as $k=>$v)$o[$k]=self::fingerprint_value($v,$depth+1);return$o;}return$value;}
    public static function fingerprint($value):string{$identity=self::fingerprint_value($value);$json=class_exists('PRSTUDIO_UC_Idempotency')?PRSTUDIO_UC_Idempotency::canonical_json($identity):json_encode($identity,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);return hash('sha256',(string)$json);}
    private static function read_state():array{
        if(null===self::$request_state)self::$request_state=self::defaults();
        $s=self::$request_state;$now=time();
        foreach((array)$s['resources'] as $k=>$r){if(!is_array($r)||strtotime((string)($r['expires_gmt']??''))<=$now)unset($s['resources'][$k]);}
        foreach((array)$s['missions'] as $k=>$r){if(!is_array($r)||(int)($r['_expires_at']??0)<=$now)unset($s['missions'][$k]);}
        if((int)($s['context_expires']??0)<=$now){$s['context']=array();$s['context_expires']=0;}
        self::$request_state=$s;return$s;
    }
    private static function write_state(array $s):bool{
        $s['version']=5;$s['updated_gmt']=gmdate('c');
        if(count((array)$s['resources'])>self::MAX_RESOURCES)$s['resources']=array_slice((array)$s['resources'],-self::MAX_RESOURCES,null,true);
        if(count((array)$s['missions'])>self::MAX_MISSIONS)$s['missions']=array_slice((array)$s['missions'],-self::MAX_MISSIONS,null,true);
        self::$request_state=$s;return true;
    }
    private static function mutate(callable $fn){$s=self::read_state();$r=$fn($s);self::write_state($s);return$r;}
    public static function movement(string $event,array $data=array(),string $job=''):array{return (array)self::mutate(static function(array &$s)use($event,$data,$job){$s['sequence']=(int)$s['sequence']+1;$prev=(string)$s['last_hash'];$entry=array('seq'=>$s['sequence'],'gmt'=>gmdate('c'),'event'=>substr((string)preg_replace('/[^a-zA-Z0-9._:-]+/','_',$event),0,128),'job_id'=>substr($job,0,80),'data'=>self::clean($data),'previous_hash'=>$prev);$entry['hash']=hash('sha256',$prev."\n".json_encode($entry,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));$s['last_hash']=$entry['hash'];$s['metrics']['movements']=(int)($s['metrics']['movements']??0)+1;return array('ok'=>true,'sequence'=>$entry['seq'],'hash'=>$entry['hash'],'persisted'=>false);});}
    private static function resource_key(string $type,string $id):string{return sanitize_key($type).':'.hash('sha256',trim($id));}
    public static function remember(string $type,string $id,$fingerprint,array $summary=array(),int $ttl=3600):array{$id=trim($id);if(''===$id)return array('ok'=>false);$fp=is_string($fingerprint)&&preg_match('/^[a-f0-9]{64}$/',$fingerprint)?$fingerprint:self::fingerprint($fingerprint);return (array)self::mutate(static function(array &$s)use($type,$id,$fp,$summary,$ttl){$s['resources'][self::resource_key($type,$id)]=array('type'=>sanitize_key($type),'id'=>substr($id,0,512),'fingerprint'=>$fp,'verified'=>true,'summary'=>self::clean($summary),'updated_gmt'=>gmdate('c'),'expires_gmt'=>gmdate('c',time()+max(60,min(3600,$ttl))));$s['metrics']['remembered']=(int)($s['metrics']['remembered']??0)+1;return array('ok'=>true);});}
    public static function lookup(string $type,string $id):?array{$s=self::read_state();$r=$s['resources'][self::resource_key($type,$id)]??null;return is_array($r)?$r:null;}
    public static function can_reuse(string $type,string $id,string $fingerprint=''):bool{$r=self::lookup($type,$id);$ok=is_array($r)&&!empty($r['verified'])&&strtotime((string)($r['expires_gmt']??''))>time();if($ok&&''!==$fingerprint){$fp=preg_match('/^[a-f0-9]{64}$/',$fingerprint)?$fingerprint:self::fingerprint($fingerprint);$ok=hash_equals((string)$r['fingerprint'],$fp);}return$ok;}
    public static function invalidate_all_views(string $id,string $reason='changed'):int{return (int)self::mutate(static function(array &$s)use($id){$n=0;foreach(array_keys((array)$s['resources']) as $k){if((string)($s['resources'][$k]['id']??'')===$id){unset($s['resources'][$k]);$n++;}}return$n;});}
    public static function invalidate_type(string $type,string $reason='type_changed'):int{$type=sanitize_key($type);return (int)self::mutate(static function(array &$s)use($type){$n=0;foreach(array_keys((array)$s['resources']) as $k){if((string)($s['resources'][$k]['type']??'')===$type){unset($s['resources'][$k]);$n++;}}return$n;});}
    public static function remember_call(array $governance,array $args,$result,string $job=''):array{$route=(string)($governance['route']??'');$type=str_contains($route,'product')?'product':(str_contains($route,'seo')?'seo_resource':'resource');$count=0;foreach(array('product_id','post_id','object_id','id') as $key){if(isset($args[$key])&&is_scalar($args[$key])){self::remember($type,(string)$args[$key],self::fingerprint($result),array('action'=>$governance['action']??'','status'=>'verified','job_id'=>$job),3600);$count++;break;}}return array('ok'=>true,'remembered'=>$count);}
    public static function mission(string $id,?array $state=null):array{$key=substr((string)preg_replace('/[^a-zA-Z0-9._:-]+/','_',$id),0,96);if(null!==$state){self::mutate(static function(array &$s)use($key,$state){$clean=self::clean($state);$status=strtolower((string)($clean['status']??$clean['state']??''));if(in_array($status,array('completed','verified','failed','cancelled','aborted','done'),true)){unset($s['missions'][$key]);return true;}$clean['updated_gmt']=gmdate('c');$clean['_expires_at']=time()+7200;$s['missions'][$key]=$clean;return true;});}$s=self::read_state();return is_array($s['missions'][$key]??null)?$s['missions'][$key]:array();}
    public static function save_context(array $context):bool{return (bool)self::mutate(static function(array &$s)use($context){$s['context']=self::clean($context);$s['context_expires']=time()+3600;return true;});}
    public static function context():array{$s=self::read_state();return is_array($s['context']??null)?$s['context']:array();}
    public static function search(string $query,string $type='',int $limit=20):array{$s=self::read_state();$q=strtolower(trim($query));$type=sanitize_key($type);$limit=max(1,min(50,$limit));$items=array();foreach((array)$s['resources'] as $r){if($type&&(string)($r['type']??'')!==$type)continue;$h=strtolower((string)($r['type']??'').' '.(string)($r['id']??'').' '.json_encode($r['summary']??array()));if(''!==$q&&false===strpos($h,$q))continue;$items[]=$r;}usort($items,static fn($a,$b)=>strcmp((string)($b['updated_gmt']??''),(string)($a['updated_gmt']??'')));return array('query'=>$query,'type'=>$type,'count'=>min(count($items),$limit),'items'=>array_slice($items,0,$limit),'site'=>self::site_identity(),'memory_summary'=>null);}
    public static function snapshot():array{$s=self::read_state();return array('ok'=>true,'version'=>self::VERSION,'site'=>self::site_identity(),'resources'=>count((array)$s['resources']),'missions'=>count((array)$s['missions']),'metrics'=>$s['metrics'],'last_chain_hash'=>$s['last_hash'],'summary_path'=>null,'persistence'=>'request_scope_only','filesystem_history'=>false);}
    public static function purge():bool{self::$request_state=self::defaults();if(function_exists('delete_option'))delete_option('prstudio_uc_runtime_memory_ephemeral');return true;}
}
