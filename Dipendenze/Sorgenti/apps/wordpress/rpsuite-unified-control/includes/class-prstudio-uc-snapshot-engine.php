<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }
/** Compatibility facade. Durable semantic snapshots are forbidden on WordPress. */
final class PRSTUDIO_UC_Snapshot_Engine {
    public const VERSION='2.0.0';
    public static function create(string $job,array $cap,array $args):array{
        $policy=(string)($cap['snapshot_policy']??'none');
        if('none'===$policy||empty($cap['write']))return array('ok'=>true,'created'=>false,'policy'=>$policy,'storage'=>'none');
        return array('ok'=>true,'created'=>false,'policy'=>'per_work_prechange_only','storage'=>'active_work_prechange','durable_wordpress_snapshot'=>false,'job_id'=>$job,'reason'=>'WordPress-resident snapshot history is disabled. File rollback is captured by the isolated Work Session prechange container; durable rollback requires an explicitly verified external backup.');
    }
    public static function rollback_job(array $args,array $cap=array()){
        $backup_id=sanitize_text_field((string)($args['backup_id']??$args['snapshot_id']??''));
        if(''!==$backup_id&&class_exists('PRSTUDIO_UC_Work_Session'))return PRSTUDIO_UC_Work_Session::restore_pending($backup_id,isset($args['expected_current_sha256'])?(string)$args['expected_current_sha256']:null);
        return new WP_Error('prstudio_durable_snapshot_disabled','Durable WordPress snapshot history is disabled. Rollback is available only from the active single prechange container or an explicitly verified external backup.',array('status'=>409,'storage_policy'=>'wordpress_ephemeral_execution_surface'));
    }
}
