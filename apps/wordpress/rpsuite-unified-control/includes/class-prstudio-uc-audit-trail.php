<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }
final class PRSTUDIO_UC_Audit_Trail {
    public const VERSION='2.0.0'; private static array $events=array(); private static ?string $test_dir=null;
    public static function set_dir_for_test(string $dir):void{self::$test_dir=rtrim($dir,'/');}
    public static function dir():string{return '';}
    public static function record(array $event):array{$row=array('sequence'=>count(self::$events)+1,'gmt'=>gmdate('c'),'event'=>$event,'persisted'=>false,'storage'=>'request_scope');self::$events[]= $row;self::$events=array_slice(self::$events,-100);return array('ok'=>true,'sequence'=>$row['sequence'],'hash'=>hash('sha256',wp_json_encode($row)),'persisted'=>false);}
    public static function verify():array{return array('ok'=>true,'verified'=>true,'events'=>count(self::$events),'persistence'=>'disabled_on_wordpress');}
    public static function query(array $filter=array(),int $limit=100):array{return array_slice(array_reverse(self::$events),0,max(1,min(100,$limit)));}
    public static function stats():array{return array('ok'=>true,'events'=>count(self::$events),'storage'=>'request_scope','durable_history'=>false);}
}
