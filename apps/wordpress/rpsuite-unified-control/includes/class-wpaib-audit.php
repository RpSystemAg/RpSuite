<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Compatibility facade for the retired WordPress-resident audit history.
 * Durable auditing belongs to Local Core/external infrastructure. RpSuite keeps
 * no per-action history in the WordPress database.
 */
final class WPAIB_Audit {
    public static function table_name(): string { global $wpdb; return $wpdb->prefix . 'wpaib_audit_log'; }
    public static function install(): void { /* Do not create a durable audit table on new installs. */ }
    public static function log_fast( string $action, string $status, string $target = '', array $details = array(), string $token_id = '' ): void {}
    public static function log( string $action, string $status, string $target = '', array $details = array(), string $token_id = '' ): void {}
    public static function recent( int $limit = 50, string $prefix = '' ): array {
        return array( 'items'=>array(), 'count'=>0, 'persistence'=>'disabled_on_wordpress' );
    }
    public static function purge_older_than( string $gmt ): int {
        global $wpdb;
        $table=self::table_name();
        $exists=(string)$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table));
        if($exists!==$table)return 0;
        $timestamp=strtotime($gmt); if(!$timestamp)return 0;
        $cutoff=gmdate('Y-m-d H:i:s',$timestamp);
        $result=$wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE created_at < %s",$cutoff));
        return false===$result?0:(int)$result;
    }
    public static function purge_all(): int {
        global $wpdb;
        $table=self::table_name();
        $exists=(string)$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table));
        if($exists!==$table)return 0;
        $count=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$table}");
        $wpdb->query("TRUNCATE TABLE {$table}");
        return $count;
    }
}
