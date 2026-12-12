<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }
final class PRSTUDIO_UC_Evidence_Memory {
    public const VERSION='2.0.0'; private static array $rows=array(); private static ?string $test_dir=null;
    public static function set_dir_for_test(string $dir):void{self::$test_dir=rtrim($dir,'/');}
    public static function dir():string{return '';}
    public static function remember(string $decision_id,array $entry):array{$row=array('decision_id'=>substr(sanitize_text_field($decision_id),0,160),'entry'=>class_exists('PRSTUDIO_UC_Memory')?PRSTUDIO_UC_Memory::redact($entry):$entry,'gmt'=>gmdate('c'),'persisted'=>false);self::$rows[]=$row;self::$rows=array_slice(self::$rows,-100);return array('ok'=>true,'remembered'=>true,'sequence'=>count(self::$rows),'persisted'=>false);}
    public static function recall(string $query,int $limit=20):array{$q=strtolower(trim($query));$rows=array_values(array_filter(self::$rows,static fn($r)=>''===$q||str_contains(strtolower(wp_json_encode($r)),$q)));return array('ok'=>true,'items'=>array_slice(array_reverse($rows),0,max(1,min(100,$limit))),'count'=>min(count($rows),max(1,min(100,$limit))),'storage'=>'request_scope');}
    public static function diagnose(string $decision_id):array{$rows=array_values(array_filter(self::$rows,static fn($r)=>(string)($r['decision_id']??'')===$decision_id));return array('ok'=>true,'decision_id'=>$decision_id,'items'=>$rows,'count'=>count($rows),'persisted'=>false);}
    public static function export(int $limit=100):array{return array('ok'=>true,'items'=>array_slice(array_reverse(self::$rows),0,max(1,min(100,$limit))),'persisted'=>false);}
}
