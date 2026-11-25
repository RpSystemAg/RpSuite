<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }

/**
 * Runtime budgets for the WordPress execution plane.
 *
 * Official baselines considered by RpSuite (reference date 2026-09-15):
 * - WordPress default front-end request target: 40 MiB single-site / 64 MiB multisite.
 * - WordPress normal backend max target: 256 MiB.
 * - WooCommerce server recommendation: WordPress memory limit >= 256 MiB.
 * - WordPress/WooCommerce collection APIs: at most 100 records per page.
 *
 * RpSuite never raises PHP memory itself. The budget layer is advisory for load:
 * when pressure is detected it recommends smaller chunks/checkpoints/offload and
 * execution continues. Only real semantic/runtime errors may block execution.
 */
final class PRSTUDIO_UC_Performance_Budget {
    public const WP_FRONTEND_REFERENCE_BYTES = 41943040;   // 40 MiB.
    public const WP_MULTISITE_REFERENCE_BYTES = 67108864;  // 64 MiB.
    public const WP_BACKEND_REFERENCE_BYTES = 268435456;   // 256 MiB.
    public const WC_REFERENCE_BYTES = 268435456;           // 256 MiB.
    public const SUITE_INCREMENTAL_SOFT_CAP_BYTES = 16777216; // 16 MiB ordinary operation.
    public const MIN_FREE_RESERVE_BYTES = 16777216;        // Never intentionally consume final 16 MiB.
    public const MAX_FREE_RESERVE_BYTES = 67108864;        // Keep up to 64 MiB for WP/WC/other plugins.
    public const PREFERRED_PAGE_SIZE = 25;
    public const HARD_PAGE_SIZE = 100;
    public const PREFERRED_WC_BATCH = 25;
    public const HARD_WC_BATCH = 100;

    private static function bounded_int($value,int $default,int $min,int $max):int{
        if(is_int($value))$number=$value;
        elseif(is_float($value)&&is_finite($value))$number=(int)$value;
        elseif(is_string($value)&&is_numeric(trim($value)))$number=(int)$value;
        else return $default;
        return max($min,min($max,$number));
    }

    /** Compatibility planner budget; hard WordPress guards are separate. */
    public static function normalize(array $input=array()):array{return array(
        'max_operations'=>self::bounded_int($input['max_operations']??250,250,1,2000),
        'max_duration'=>self::bounded_int($input['max_duration']??20,20,1,120),
        'max_concurrency'=>self::bounded_int($input['max_concurrency']??2,2,1,4),
        'max_network_requests'=>self::bounded_int($input['max_network_requests']??100,100,0,500),
        'max_retries'=>self::bounded_int($input['max_retries']??2,2,0,5),
        'max_memory'=>self::bounded_int($input['max_memory']??16,16,4,64),
    );}

    private static function number($value,float $default):float{if(is_int($value)||is_float($value))return is_nan((float)$value)?$default:(float)$value;if(is_string($value)&&is_numeric(trim($value)))return (float)$value;return $default;}
    private static function active_signal($value):bool{return true===$value||(is_int($value)&&$value>0)||(is_float($value)&&is_finite($value)&&$value>0);}

    public static function exceeded(array $budget,array $metrics):array{
        $budget=self::normalize($budget);$checks=array('operations'=>'max_operations','duration'=>'max_duration','network_requests'=>'max_network_requests','retries'=>'max_retries');$reasons=array();
        foreach($checks as $metric=>$limit){if(array_key_exists($metric,$metrics)&&self::number($metrics[$metric],0.0)>(float)$budget[$limit])$reasons[]=$metric;}
        // memory_mb in historical callers is total process memory, not RpSuite
        // incremental memory. Do not compare it with max_memory; hard headroom is
        // enforced by wordpress_guard() against the real PHP limit.
        return array('exceeded'=>!empty($reasons),'reasons'=>$reasons,'budget'=>$budget,'metrics'=>$metrics,'advisory'=>!empty($reasons)?'checkpoint_or_compact':'none','blocking'=>false);
    }

    public static function adaptive_concurrency(int $current,array $signals,int $max=4):int{
        $current=max(1,$current);$latency=self::number($signals['latency_ratio']??1,1.0);$stress=self::number($signals['server_stress']??0,0.0);$degrade=self::active_signal($signals['http_429']??false)||self::active_signal($signals['http_5xx']??false)||self::active_signal($signals['timeouts']??false)||$latency>1.35||$stress>0.70;
        if($degrade)return max(1,(int)floor($current/2));
        if($latency<1.05&&$stress<0.45)return min(max(1,$max),$current+1);
        return $current;
    }

    public static function bytes_from_ini($value): int {
        $raw=trim((string)$value); if(''===$raw)return 0; if('-1'===$raw)return PHP_INT_MAX;
        if(is_numeric($raw))return max(0,(int)$raw);
        $unit=strtolower(substr($raw,-1)); $num=(float)substr($raw,0,-1);
        $mul='g'===$unit?1073741824:('m'===$unit?1048576:('k'===$unit?1024:1));
        return max(0,(int)floor($num*$mul));
    }

    public static function php_memory_limit_bytes(): int {
        return self::bytes_from_ini(ini_get('memory_limit'));
    }

    private static function reserve_for(int $limit): int {
        if($limit<=0||PHP_INT_MAX===$limit)return self::MAX_FREE_RESERVE_BYTES;
        return max(self::MIN_FREE_RESERVE_BYTES,min(self::MAX_FREE_RESERVE_BYTES,(int)floor($limit*0.25)));
    }

    public static function profile(): array {
        $limit=self::php_memory_limit_bytes(); $usage=memory_get_usage(true); $peak=memory_get_peak_usage(true); $reserve=self::reserve_for($limit);
        $remaining=PHP_INT_MAX===$limit?PHP_INT_MAX:max(0,$limit-$usage);
        return array(
            'php_memory_limit_bytes'=>$limit,'usage_bytes'=>$usage,'peak_bytes'=>$peak,'remaining_bytes'=>$remaining,
            'reserved_for_wordpress_woocommerce_bytes'=>$reserve,
            'suite_incremental_soft_cap_bytes'=>self::SUITE_INCREMENTAL_SOFT_CAP_BYTES,
            'preferred_page_size'=>self::PREFERRED_PAGE_SIZE,'hard_page_size'=>self::HARD_PAGE_SIZE,
            'preferred_wc_batch'=>self::PREFERRED_WC_BATCH,'hard_wc_batch'=>self::HARD_WC_BATCH,
            'never_raise_php_memory_limit'=>true,
            'reference'=>array('wordpress_frontend_bytes'=>self::WP_FRONTEND_REFERENCE_BYTES,'wordpress_multisite_bytes'=>self::WP_MULTISITE_REFERENCE_BYTES,'wordpress_backend_bytes'=>self::WP_BACKEND_REFERENCE_BYTES,'woocommerce_bytes'=>self::WC_REFERENCE_BYTES),
        );
    }

    /**
     * Hard request guard. Does not modify memory_limit.
     * $estimated_extra may exceed the ordinary 16 MiB cap only when explicitly
     * marked heavy (e.g. WordPress image editor); headroom reserve still applies.
     */
    public static function can_allocate(int $estimated_extra=0,bool $heavy=false): array {
        $estimated_extra=max(0,$estimated_extra); $limit=self::php_memory_limit_bytes(); $usage=memory_get_usage(true); $reserve=self::reserve_for($limit);
        $ordinary_cap=self::SUITE_INCREMENTAL_SOFT_CAP_BYTES;
        if(!$heavy&&$estimated_extra>$ordinary_cap)return array('ok'=>false,'reason'=>'suite_incremental_cap','estimated_extra_bytes'=>$estimated_extra,'cap_bytes'=>$ordinary_cap,'profile'=>self::profile());
        if(PHP_INT_MAX!==$limit&&$limit>0&&($usage+$estimated_extra+$reserve)>$limit)return array('ok'=>false,'reason'=>'insufficient_php_memory_headroom','estimated_extra_bytes'=>$estimated_extra,'required_with_reserve_bytes'=>$usage+$estimated_extra+$reserve,'profile'=>self::profile());
        return array('ok'=>true,'reason'=>'within_budget','estimated_extra_bytes'=>$estimated_extra,'profile'=>self::profile());
    }

    /**
     * Advisory load planner. Resource pressure NEVER denies an otherwise valid
     * operation. Callers use the returned plan to split/checkpoint/offload work.
     */
    public static function wordpress_guard(string $operation,int $estimated_extra=0,bool $heavy=false){
        $check=self::can_allocate($estimated_extra,$heavy); if(!empty($check['ok']))return true;
        $ratio=self::SUITE_INCREMENTAL_SOFT_CAP_BYTES>0 ? max(1.0,$estimated_extra/self::SUITE_INCREMENTAL_SOFT_CAP_BYTES) : 1.0;
        $recommended=max(1,min(self::PREFERRED_PAGE_SIZE,(int)floor(self::PREFERRED_PAGE_SIZE/$ratio)));
        return array(
            'ok'=>true,
            'within_budget'=>false,
            'operation'=>$operation,
            'resource_budget'=>$check,
            'blocking'=>false,
            'execution_denied'=>false,
            'advise_split'=>true,
            'continue'=>true,
            'recommended_chunk_size'=>$recommended,
            'strategy'=>$heavy?'offload_or_continue':'split_and_continue',
            'suggested_action'=>$heavy?'offload_large_substep_when_available_else_continue_with_checkpoint':'split_into_smaller_chunks_and_continue',
        );
    }

    /**
     * Convert advisory pressure into a lossless chunk plan for common batch
     * arguments. No target is discarded: chunks together contain the full input.
     */
    public static function plan_arguments(array $args,array $advice=array()):array{
        $chunk=max(1,min(self::HARD_PAGE_SIZE,(int)($advice['recommended_chunk_size']??self::PREFERRED_PAGE_SIZE)));
        $keys=array('ids','product_ids','post_ids','media_ids','order_ids','user_ids','term_ids','urls','targets','items');
        $source='';$values=array();
        foreach($keys as $key){if(isset($args[$key])&&is_array($args[$key])&&count($args[$key])>$chunk){$source=$key;$values=array_values($args[$key]);break;}}
        $planned=$args;
        $chunks=array();
        if(''!==$source){
            $chunks=array_chunk($values,$chunk);
            $planned['batch_size']=min((int)($planned['batch_size']??$chunk),$chunk);
            if(isset($planned['limit']))$planned['limit']=min(max(1,(int)$planned['limit']),$chunk);
            if(isset($planned['per_page']))$planned['per_page']=min(max(1,(int)$planned['per_page']),$chunk);
        }
        return array(
            'blocking'=>false,'continue'=>true,'source_key'=>$source,'chunk_size'=>$chunk,
            'chunks'=>$chunks,'arguments'=>$planned,'advice'=>$advice,
        );
    }

    public static function page_size($requested=null,int $preferred=self::PREFERRED_PAGE_SIZE): int {
        $default=max(1,min(self::HARD_PAGE_SIZE,$preferred));
        return self::bounded_int($requested??$default,$default,1,self::HARD_PAGE_SIZE);
    }

    public static function wc_batch($requested=null,int $preferred=self::PREFERRED_WC_BATCH): int {
        $default=max(1,min(self::HARD_WC_BATCH,$preferred));
        return self::bounded_int($requested??$default,$default,1,self::HARD_WC_BATCH);
    }

    public static function estimate_image_working_set(int $width,int $height): int {
        $pixels=max(0,$width)*max(0,$height);
        // Conservative estimate for decoded RGBA + intermediate resize buffers.
        return 16*1024*1024 + $pixels*12;
    }

    public static function image_guard(int $width,int $height){
        return self::wordpress_guard('media_image_finalize',self::estimate_image_working_set($width,$height),true);
    }
}
