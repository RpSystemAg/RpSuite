<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }

/**
 * RpSuite 2.0.0 WordPress storage policy.
 *
 * WordPress is an execution surface, not the durable RpSuite archive. Durable
 * operational history belongs to Local Core. WordPress may keep configuration,
 * active queue state and exactly one temporary pre-change rollback container.
 * Verified procedural knowledge is a bounded exception: it is reusable knowledge,
 * not an execution/audit history, and is stored under the protected private root.
 */
final class PRSTUDIO_UC_Storage {
    public const VERSION = '2.0.0';
    public const POLICY_VERSION = '2.0.0-ephemeral-wp-11';
    private const ROOT_NAME = 'prstudio-unified-private';
    private const POLICY_OPTION = 'prstudio_uc_storage_policy_version';
    private const AREAS = array(
        'logs','audit','steps','work','backups','cache','screenshots','artifacts',
        'memory','runtime','browser-runtime','legacy-files','quarantine','tmp','downloads','procedural-skills'
    );

    public static function root(): string {
        $base = defined( 'WP_CONTENT_DIR' ) ? (string) WP_CONTENT_DIR : dirname( __DIR__, 4 );
        $root = rtrim( str_replace( '\\', '/', $base ), '/' ) . '/' . self::ROOT_NAME;
        self::ensure_dir( $root );
        self::protect( $root );
        return $root;
    }

    /** Root only. Subdirectories are deliberately lazy. */
    public static function ensure(): string { return self::root(); }

    public static function area( string $name ): string {
        $name = strtolower( trim( $name ) );
        if ( ! in_array( $name, self::AREAS, true ) ) { throw new InvalidArgumentException( 'RpSuite storage area non valida.' ); }
        $dir = self::root() . '/' . $name;
        self::ensure_dir( $dir );
        return $dir;
    }

    /**
     * System-temp namespace for screenshots, wait signals and browser runtime.
     * It deliberately lives outside wp-content/account quota where possible.
     */
    public static function ephemeral_root(): string {
        $base = function_exists( 'get_temp_dir' ) ? (string) get_temp_dir() : (string) sys_get_temp_dir();
        $seed = ( function_exists( 'home_url' ) ? (string) home_url( '/' ) : ( defined( 'ABSPATH' ) ? (string) ABSPATH : __DIR__ ) );
        $root = rtrim( str_replace( '\\', '/', $base ), '/' ) . '/rpsuite-' . substr( hash( 'sha256', $seed ), 0, 16 );
        self::ensure_dir( $root );
        return $root;
    }

    public static function ephemeral_area( string $name ): string {
        $name = preg_replace( '/[^a-z0-9._-]+/i', '-', strtolower( trim( $name ) ) );
        if ( '' === $name || '.' === $name || '..' === $name ) { throw new InvalidArgumentException( 'Area temporanea RpSuite non valida.' ); }
        $dir = self::ephemeral_root() . '/' . $name;
        self::ensure_dir( $dir );
        return $dir;
    }

    public static function child( string $area, string ...$segments ): string {
        $path = self::area( $area );
        foreach ( $segments as $segment ) {
            $segment = trim( str_replace( '\\', '/', $segment ), '/' );
            if ( '' === $segment || '.' === $segment || '..' === $segment || false !== strpos( $segment, '../' ) || false !== strpos( $segment, '/..' ) || false !== strpos( $segment, "\0" ) ) { throw new InvalidArgumentException( 'Segmento storage RpSuite non valido.' ); }
            foreach ( explode( '/', $segment ) as $part ) {
                if ( '' === $part || '.' === $part || '..' === $part ) { throw new InvalidArgumentException( 'Segmento storage RpSuite non valido.' ); }
                $path .= '/' . $part;
            }
        }
        self::ensure_dir( $path );
        return $path;
    }

    public static function remove_tree_private( string $path ): bool {
        $root_real = realpath( self::root() );
        $path_real = realpath( $path );
        if ( false === $root_real || false === $path_real ) { return ! file_exists( $path ) && ! is_link( $path ); }
        $norm = static function ( string $value ): string { $value = rtrim( str_replace( '\\', '/', $value ), '/' ); return '\\' === DIRECTORY_SEPARATOR ? strtolower( $value ) : $value; };
        $root = $norm( $root_real ); $target = $norm( $path_real );
        if ( $target === $root || 0 !== strpos( $target, $root . '/' ) ) { return false; }
        return self::remove_tree_exact( $path );
    }

    public static function remove_tree_ephemeral( string $path ): bool {
        $root_real = realpath( self::ephemeral_root() );
        $path_real = realpath( $path );
        if ( false === $path_real ) { return true; }
        if ( false === $root_real ) { return false; }
        $root = rtrim( str_replace( '\\', '/', $root_real ), '/' );
        $target = rtrim( str_replace( '\\', '/', $path_real ), '/' );
        if ( '\\' === DIRECTORY_SEPARATOR ) { $root = strtolower( $root ); $target = strtolower( $target ); }
        if ( $target === $root || 0 !== strpos( $target, $root . '/' ) ) { return false; }
        return self::remove_tree_exact( $path );
    }

    /** Exact-path remover used only for RpSuite-owned, explicitly allowlisted paths. */
    private static function remove_tree_exact( string $path ): bool {
        if ( is_link( $path ) ) { return @unlink( $path ); }
        if ( ! file_exists( $path ) ) { return true; }
        if ( is_file( $path ) ) { return @unlink( $path ); }
        if ( ! is_dir( $path ) ) { return false; }
        try {
            $it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
            foreach ( $it as $file ) {
                $p = $file->getPathname();
                if ( $file->isLink() || $file->isFile() ) { if ( ! @unlink( $p ) ) { return false; } }
                elseif ( $file->isDir() && ! @rmdir( $p ) ) { return false; }
            }
        } catch ( Throwable $e ) { return false; }
        return @rmdir( $path );
    }

    public static function temp( string $prefix = 'prstudio-' ): string|false {
        $prefix = preg_replace( '/[^a-zA-Z0-9._-]+/', '-', $prefix ); $prefix = substr( (string) $prefix, 0, 48 );
        if ( '' === $prefix ) { $prefix = 'prstudio-'; }
        return @tempnam( self::ephemeral_root(), $prefix );
    }

    private static function purge_operational_tables(): array {
        if ( ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) ) { return array(); }
        global $wpdb; $removed = array();
        $tables = array(
            'events' => $wpdb->prefix . 'prstudio_uc_events',
            'dead_letters' => $wpdb->prefix . 'prstudio_uc_dead_letters',
            'tasks' => $wpdb->prefix . 'prstudio_uc_tasks',
            'jobs' => $wpdb->prefix . 'prstudio_uc_jobs',
        );
        foreach ( array( 'events', 'dead_letters' ) as $name ) {
            $table = $tables[$name]; $exists=(string)$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table));
            if ( $exists === $table ) { $wpdb->query( 'TRUNCATE TABLE `' . str_replace('`','``',$table) . '`' ); $removed[]='db-history:'.$table; }
        }
        $terminal = array(
            'tasks' => "status IN ('COMPLETED','TECHNICAL_ERROR','CANCELLED','EXPIRED','FAILED','completed','technical_error','cancelled','expired','failed')",
            'jobs'  => "status IN ('COMPLETED','TECHNICAL_ERROR','CANCELLED','DEAD_LETTER','completed','technical_error','cancelled','dead_letter')",
        );
        foreach ( $terminal as $name=>$where ) {
            $table=$tables[$name];$exists=(string)$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table));
            if($exists===$table){$wpdb->query('DELETE FROM `'.str_replace('`','``',$table).'` WHERE '.$where);$removed[]='db-terminal:'.$table;}
        }
        return $removed;
    }

    /**
     * Migration from old durable-on-WordPress behavior. Only RpSuite-owned
     * operational material is removed. Updraft, Media Library, themes, plugin
     * code and unrelated application data are never touched.
     */
    public static function apply_ephemeral_policy_cleanup( bool $force = false ): array {
        $already = function_exists( 'get_option' ) ? (string) get_option( self::POLICY_OPTION, '' ) : '';
        if ( ! $force && self::POLICY_VERSION === $already ) { return array( 'ok'=>true, 'skipped'=>true, 'policy'=>self::POLICY_VERSION, 'removed'=>array() ); }
        $root = self::root(); $removed = array(); $failed = array();
        // Site-safe hardening: preserve site-owned bounded diagnostics and manual rollback backups.
        // RpSuite 2.0 does not create durable history in these areas, so keeping pre-existing
        // logs/backups cannot reintroduce the historical file-growth behavior.
        foreach ( array( 'audit','steps','work','cache','screenshots','artifacts','memory','runtime','browser-runtime','legacy-files','tmp','downloads' ) as $area ) {
            $path = $root . '/' . $area;
            if ( ! file_exists( $path ) ) { continue; }
            if ( self::remove_tree_private( $path ) ) { $removed[] = $path; } else { $failed[] = $path; }
        }
        foreach ( array( $root . '/site-knowledge-graph.json' ) as $file ) { if ( is_file($file) && @unlink($file) ) { $removed[]=$file; } }
        if ( defined( 'WP_CONTENT_DIR' ) ) {
            $base = rtrim( str_replace( '\\', '/', (string) WP_CONTENT_DIR ), '/' );
            foreach ( array( $base . '/cache/rp-page-cache', $base . '/prstudio-browser-runtime-data', $base . '/wp-ai-bridge-private' ) as $path ) {
                if ( file_exists( $path ) && self::remove_tree_exact( $path ) ) { $removed[] = $path; }
                elseif ( file_exists( $path ) ) { $failed[] = $path; }
            }
            $legacy_gateway = $base . '/rpsuite-private';
            if ( is_file( $root . '/gateway-state.php' ) && is_dir( $legacy_gateway ) ) {
                if ( self::remove_tree_exact( $legacy_gateway ) ) { $removed[]=$legacy_gateway; } else { $failed[]=$legacy_gateway; }
            }
            $uploads = $base . '/uploads';
            if ( is_dir( $uploads ) ) {
                $hour = defined('HOUR_IN_SECONDS') ? HOUR_IN_SECONDS : 3600;
                foreach ( glob( $uploads . '/prstudio-unified-control-*.zip' ) ?: array() as $zip ) {
                    if ( is_file( $zip ) && (int)@filemtime( $zip ) < time() - $hour && @unlink( $zip ) ) { $removed[] = $zip; }
                }
                $exports = $uploads . '/prstudio';
                if ( is_dir( $exports ) ) {
                    try {
                        $it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $exports, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
                        foreach ( $it as $item ) {
                            $path = $item->getPathname();
                            if ( $item->isFile() && (int) @filemtime( $path ) < time() - $hour ) { if ( @unlink( $path ) ) { $removed[]=$path; } }
                            elseif ( $item->isDir() ) { @rmdir( $path ); }
                        }
                    } catch ( Throwable $e ) { /* bounded legacy export cleanup is best effort */ }
                    @rmdir( $exports );
                }
            }
        }
        $option_names = array(
            'prstudio_uc_work_history','prstudio_uc_active_work','prstudio_uc_active_works','prstudio_uc_gc_last_run','prstudio_agency_jobs',
            'prstudio_agency_job_purge_backups','prstudio_agency_job_purge_lock','prstudio_uc_runtime_memory_ephemeral','prstudio_uc_agency_state_ephemeral',
            'prstudio_report_outbox','prstudio_uc_anti_crash_attestations','prstudio_uc_anti_crash_attestations_v1',
            'prstudio_uc_confidence_calibration','prstudio_uc_migration_v3_rollback','prstudio_uc_migration_v4_rollback',
            'wpaib_enterprise_state','wpaib_enterprise_locks','wpaib_last_mcp_trace',
            'prstudio_mcp_v5_task_owners','prstudio_mcp_v5_conversation_aliases_v1','prstudio_mcp_v5_continuity_v1','prstudio_mcp_v5_recent_idempotency_v1',
            'prstudio_uc_style_drift_baselines','prstudio_uc_editorial_autonomy_v2','prstudio_uc_editorial_autonomy_mutex_v1','prstudio_uc_execution_lanes_v1','prstudio_uc_execution_lanes_mutex_v1',
            'prstudio_uc_execution_heartbeat','prstudio_uc_maintenance_completion','prstudio_uc_one_guard_migration_last_error','prstudio_uc_work_generation'
        );
        foreach ( $option_names as $option ) { if ( function_exists( 'delete_option' ) ) { delete_option( $option ); } }
        if ( function_exists('get_option') && function_exists('update_option') ) {
            $runtime = get_option('prstudio_uc_complete_runtime', array());
            if ( is_array($runtime) ) { foreach(array('replace_journals','file_audits','style_versions') as $section){unset($runtime[$section]);} update_option('prstudio_uc_complete_runtime',$runtime,false); }
        }
        // Keep only actual site configuration from the legacy Agency semantic state;
        // synthetic operational records/history stay request-scoped in 2.0.0.
        if ( class_exists('PRSTUDIO_UC_Agency_Action_Executor') && method_exists('PRSTUDIO_UC_Agency_Action_Executor','compact_persistent_state') ) {
            PRSTUDIO_UC_Agency_Action_Executor::compact_persistent_state();
        }
        if ( isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) ) {
            global $wpdb;
            foreach ( array( $wpdb->prefix . 'prstudio_uc_workspace_snapshots', $wpdb->prefix . 'wpaib_audit_log', $wpdb->prefix . 'prstudio_uc_interventions', $wpdb->prefix . 'prstudio_uc_seo_campaign_entities' ) as $table ) {
                $exists=(string)$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$table));
                if($exists===$table){$wpdb->query('DROP TABLE `'.str_replace('`','``',$table).'`');$removed[]='db-history-table:'.$table;}
            }
            $removed = array_merge( $removed, self::purge_operational_tables() );
            // Remove only EXPIRED RpSuite/WPAIB transients. Active OAuth,
            // pairing and in-flight execution transients survive an update.
            foreach ( array( 'prstudio_', 'wpaib_' ) as $namespace ) {
                $timeout_like = $wpdb->esc_like('_transient_timeout_' . $namespace) . '%';
                $wpdb->query($wpdb->prepare(
                    "DELETE timeout_row, value_row FROM {$wpdb->options} AS timeout_row
                     LEFT JOIN {$wpdb->options} AS value_row
                       ON value_row.option_name = CONCAT('_transient_', SUBSTRING(timeout_row.option_name, %d))
                     WHERE timeout_row.option_name LIKE %s
                       AND CAST(timeout_row.option_value AS UNSIGNED) < %d",
                    strlen('_transient_timeout_') + 1, $timeout_like, time()
                ));
            }
        }
        if ( class_exists('WPAIB_Audit') && method_exists('WPAIB_Audit','purge_all') ) { WPAIB_Audit::purge_all(); }
        // System-temp artifacts are not quota-bearing, but clear stale leftovers
        // during policy migration as well.
        $ephemeral = self::ephemeral_root();
        foreach ( array('screenshots','browser-runtime','wait','database','media-upload') as $area ) { $p=$ephemeral.'/'.$area; if(is_dir($p))self::remove_tree_ephemeral($p); }
        if ( empty( $failed ) && function_exists( 'update_option' ) ) { update_option( self::POLICY_OPTION, self::POLICY_VERSION, false ); }
        return array( 'ok'=>empty($failed), 'skipped'=>false, 'policy'=>self::POLICY_VERSION, 'removed'=>$removed, 'failed'=>$failed );
    }

    public static function migrate_legacy(): void { self::apply_ephemeral_policy_cleanup(); }

    public static function policy(): array {
        return array(
            'version'=>self::POLICY_VERSION,
            'mode'=>'wordpress_ephemeral_execution_surface',
            'durable_operational_history_on_wordpress'=>false,
            'per_work_prechange_containers'=>'wp-content/prstudio-unified-private/work/{work_id}/prechange.json','single_prechange_container'=>null,
            'prechange_deleted_after'=>'postcondition+visual_if_required+connectivity',
            'screenshots'=>'system_temp_ephemeral',
            'terminal_task_retention_seconds'=>300,
            'terminal_failed_state_gc'=>true,
            'standalone_terminal_consume_on_delivery'=>true,
            'gc_interval_seconds'=>300,
            'gc_report_persistence'=>false,
            'heartbeat_persistence'=>'expiring_transient_only',
            'browser_runtime'=>'system_temp_ephemeral',
            'wait_signals'=>'system_temp_ephemeral',
            'terminal_jobs'=>'consume_on_read_then_gc',
            'post_verified_retention'=>'zero',
            'legacy_cleanup'=>array('rp_page_cache'=>true,'database_snapshots'=>true,'screenshots'=>true,'legacy_backups'=>false,'legacy_jobs_sessions'=>true,'suite_transients'=>true),
            'recovery_quarantine'=>'single_unresolved_reversible_item_under_private_root',
            'standalone_gateway_state_exception'=>'single_compacted_connectivity_file_with_active_continuations_only',
            'gateway_compactor'=>'bundled_and_loaded_by_generated_router_before_microkernel',
            'gateway_compactor_fail_open'=>true,
            'gateway_compactor_warning_safe_status'=>true,
            'gateway_unknown_legacy_keys'=>'discard_on_normalize',
            'agency_semantic_persistence'=>'configuration_only',
            'action_scheduler_history'=>'rpstudio_group_terminal_actions_removed_by_gc',
            'durable_exceptions'=>array('essential_auth_configuration','explicit_user_content','scheduled_configuration','paired_devices','bounded_verified_procedural_knowledge'),
            'procedural_skill_storage'=>'protected_private_root/procedural-skills; max_100; verified_only; expiring; no_hidden_chain_of_thought',
            'site_owned_private_areas_preserved'=>array('logs','backups'),
            'internal_history'=>array('logs'=>false,'audit'=>false,'screenshots'=>false,'jobs'=>false,'snapshots'=>false,'procedural_learning'=>'bounded_verified_knowledge_not_execution_history','business_journal'=>false,'interventions'=>false),
        );
    }

    private static function ensure_dir( string $dir ): void {
        if ( is_dir( $dir ) ) { return; }
        if ( function_exists( 'wp_mkdir_p' ) ) { @wp_mkdir_p( $dir ); } else { @mkdir( $dir, 0750, true ); }
    }

    private static function protect( string $root ): void {
        if ( ! is_dir( $root ) ) { return; }
        if ( ! is_file( $root . '/index.php' ) ) { @file_put_contents( $root . '/index.php', "<?php\n// Silence is golden.\n" ); }
        if ( ! is_file( $root . '/.htaccess' ) ) { @file_put_contents( $root . '/.htaccess', "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" ); }
        if ( ! is_file( $root . '/web.config' ) ) { @file_put_contents( $root . '/web.config', "<?xml version=\"1.0\" encoding=\"UTF-8\"?><configuration><system.webServer><security><authorization><deny users=\"*\" /></authorization><directoryBrowse enabled=\"false\" /></system.webServer></configuration>\n" ); }
    }
}
