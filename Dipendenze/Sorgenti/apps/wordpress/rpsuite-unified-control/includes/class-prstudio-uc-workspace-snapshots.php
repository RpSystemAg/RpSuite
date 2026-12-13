<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }
/** Workspace snapshots are request-scoped on WordPress. Durable checkpoints are not stored by this request-scoped class. */
final class PRSTUDIO_UC_Workspace_Snapshots {
    public const VERSION='2.0.0';
    private static array $rows=array();
    private static ?string $test_dir=null;
    public static function set_dir_for_test(string $dir):void{self::$test_dir=rtrim($dir,'/');}
    public static function schema_sql():string{return '/* RpSuite 2.0.0: durable workspace snapshots disabled on WordPress */';}
    public static function save(string $correlation_id,array $state,array $options=array()):array{
        $id=substr(sanitize_text_field($correlation_id),0,160);if(''===$id)return array('ok'=>false,'snapshot_id'=>'','version'=>0,'digest'=>'','backend'=>'request_memory','replaced'=>false);
        $v=max(1,(int)($options['version']??0));if(empty($options['version']))foreach((array)(self::$rows[$id]??array()) as $r)$v=max($v,(int)($r['version']??0)+1);
        $payload=wp_json_encode($state,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);$digest=hash('sha256',(string)$payload);
        $row=array('snapshot_id'=>'mem_'.substr(hash('sha256',$id.'|'.$v.'|'.$digest),0,20),'correlation_id'=>$id,'version'=>$v,'lane_handle'=>substr(sanitize_text_field((string)($options['lane_handle']??'')),0,160),'timestep_gmt'=>(string)($options['timestep_gmt']??gmdate('c')),'state_digest'=>$digest,'payload'=>(string)$payload,'created_gmt'=>gmdate('c'));
        self::$rows[$id]=array_values(array_filter((array)(self::$rows[$id]??array()),static fn($x)=>(int)($x['version']??0)!==$v));self::$rows[$id][]=$row;self::$rows[$id]=array_slice(self::$rows[$id],-5);
        return array('ok'=>true,'snapshot_id'=>$row['snapshot_id'],'version'=>$v,'digest'=>$digest,'backend'=>'request_memory','replaced'=>false,'persisted'=>false);
    }
    public static function restore(string $correlation_id,?int $version=null):array{$rows=(array)(self::$rows[$correlation_id]??array());if(!$rows)return array('ok'=>false,'state'=>null,'version'=>0,'digest_verified'=>false,'backend'=>'request_memory','reason'=>'no_request_snapshot');$row=null;if(null===$version)$row=end($rows);else foreach($rows as $r)if((int)($r['version']??0)===$version){$row=$r;break;}if(!is_array($row))return array('ok'=>false,'state'=>null,'version'=>(int)$version,'digest_verified'=>false,'backend'=>'request_memory','reason'=>'version_not_found');$state=json_decode((string)$row['payload'],true);$digest=hash('sha256',(string)wp_json_encode($state,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));$ok=is_array($state)&&hash_equals((string)$row['state_digest'],$digest);return array('ok'=>$ok,'state'=>$ok?$state:null,'version'=>(int)$row['version'],'digest_verified'=>$ok,'backend'=>'request_memory','reason'=>$ok?'restored':'digest_mismatch_fail_closed');}
    public static function list(string $correlation_id):array{$out=array();foreach((array)(self::$rows[$correlation_id]??array()) as $r)$out[]=array('version'=>(int)$r['version'],'snapshot_id'=>(string)$r['snapshot_id'],'lane_handle'=>(string)$r['lane_handle'],'timestep_gmt'=>(string)$r['timestep_gmt'],'state_digest'=>(string)$r['state_digest'],'created_gmt'=>(string)$r['created_gmt'],'persisted'=>false);return$out;}
    public static function prune(string $correlation_id,int $keep=5):int{$rows=(array)(self::$rows[$correlation_id]??array());$keep=max(0,$keep);$n=max(0,count($rows)-$keep);self::$rows[$correlation_id]=$keep?array_slice($rows,-$keep):array();return$n;}
}
