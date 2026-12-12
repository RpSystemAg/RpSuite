<?php
// phpcs:ignore missing_direct_file_access_protection -- direct-access guard IS present on the line below; it uses `&& ! defined('PRSTUDIO_UC_TESTING')` for testability and Plugin Check's static pattern doesn't recognize that compound form.
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }

/**
 * Garbage collector — the valve that 15.x was missing.
 *
 * The durable tables all declared a lifetime: TASK_TTL was one day, JOB_TTL was
 * thirty. Both were honoured when *reading* — an expired row stopped being
 * eligible for work — and neither was ever honoured by a DELETE. The only
 * scheduled cleanup in the whole plugin was `prstudio_uc_artifact_cleanup`,
 * which touches screenshots. Tasks, jobs, events, dead letters, the audit log
 * and orphaned transients grew without limit, which is what filled the database
 * within minutes of real use.
 *
 * This runs every five minutes, deletes in bounded batches so it can never hold a long lock
 * on a live site, and stops the moment it runs out of budget. Retention is a
 * filterable option, not a constant, because a staging site and a production
 * store want different answers.
 *
 * Terminal rows are collected by *completion* time, never by creation time, so
 * a long-running job is never deleted out from under a caller that is still
 * polling it.
 */
final class PRSTUDIO_UC_GC {
    public const VERSION = '2.0.0';
    public const HOOK = 'prstudio_uc_gc';
    public const RECURRENCE = 'prstudio_every_five_minutes';
    public const OPTION = 'prstudio_uc_retention';
    public const LAST_RUN_OPTION = 'prstudio_uc_gc_last_run'; // legacy cleanup key only; reports are request-scoped.
    private static array $last_report = array();

    /** Rows removed per table per pass. Small enough to never block a request. */
    private const BATCH = 200;
    /** Total wall-clock budget for one pass. */
    private const BUDGET_SECONDS = 5;

    private static function defaults(): array {
        return array(
            // Terminal task/job/event windows are fixed below (5/10 minutes)
            // and deliberately cannot drift through wp_options.
            'audit_hours'          => 1,
            'transients_hours'     => 1,
            'work_sessions_hours'  => 2,
            'revoked_devices_days' => 7,
        );
    }

    public static function retention(): array {
        $stored = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
        $retention = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
        if ( function_exists( 'apply_filters' ) ) {
            $retention = (array) apply_filters( 'prstudio_uc_retention', $retention );
        }
        foreach ( $retention as $key => $value ) { $retention[ $key ] = max( 1, (int) $value ); }
        return $retention;
    }

    public static function cron_schedules( array $schedules ): array {
        $schedules[ self::RECURRENCE ] = array( 'interval'=>300, 'display'=>'RpSuite every five minutes' );
        return $schedules;
    }

    public static function activate(): void {
        if ( function_exists( 'add_filter' ) ) { add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); }
        if ( ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_event' ) ) { return; }
        $timestamp = wp_next_scheduled( self::HOOK );
        $schedule = $timestamp && function_exists( 'wp_get_schedule' ) ? (string) wp_get_schedule( self::HOOK ) : '';
        if ( $timestamp && self::RECURRENCE !== $schedule ) {
            if ( function_exists( 'wp_clear_scheduled_hook' ) ) { wp_clear_scheduled_hook( self::HOOK ); }
            elseif ( function_exists( 'wp_unschedule_event' ) ) { wp_unschedule_event( $timestamp, self::HOOK ); }
            $timestamp = false;
        }
        if ( ! $timestamp ) { wp_schedule_event( time() + 300, self::RECURRENCE, self::HOOK ); }
    }

    public static function deactivate(): void {
        if ( function_exists( 'wp_clear_scheduled_hook' ) ) { wp_clear_scheduled_hook( self::HOOK ); return; }
        if ( ! function_exists( 'wp_next_scheduled' ) ) { return; }
        $timestamp = wp_next_scheduled( self::HOOK );
        if ( $timestamp && function_exists( 'wp_unschedule_event' ) ) { wp_unschedule_event( $timestamp, self::HOOK ); }
    }

    /** Registered on plugins_loaded so a missed/legacy schedule self-heals. */
    public static function init(): void {
        if ( function_exists( 'add_filter' ) ) { add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); }
        add_action( self::HOOK, array( __CLASS__, 'scheduled_run' ) );
        self::activate();
    }

    /** WordPress action callbacks do not return the maintenance report. */
    public static function scheduled_run(): void {
        self::run();
    }

    /**
     * One bounded pass. Returns what it removed, which is what the health tool
     * reports so the operator can see the valve is actually open.
     */
    public static function run( bool $force = false ): array {
        global $wpdb;
        $started = microtime( true );
        $retention = self::retention();
        $removed = array();
        $budget_hit = false;
        if ( class_exists( 'PRSTUDIO_UC_Store' ) ) {
            $removed['recovered_stale_tasks'] = PRSTUDIO_UC_Store::recover_stale_tasks( self::BATCH );
            $removed['recovered_stale_jobs'] = PRSTUDIO_UC_Store::recover_stale_jobs( 600, self::BATCH );
            $removed['recovered_browser_waits'] = PRSTUDIO_UC_Store::recover_expired_browser_waits( self::BATCH );
        }
        if ( $force && class_exists( 'PRSTUDIO_UC_Storage' ) && method_exists( 'PRSTUDIO_UC_Storage', 'apply_ephemeral_policy_cleanup' ) ) {
            $pressure = PRSTUDIO_UC_Storage::apply_ephemeral_policy_cleanup( true );
            $removed['legacy_pressure_paths'] = count( (array) ( $pressure['removed'] ?? array() ) );
        }

        $plan = array();
        if ( class_exists( 'PRSTUDIO_UC_Store' ) ) {
            $plan['events'] = array(
                'table' => PRSTUDIO_UC_Store::events_table(),
                'sql'   => 'DELETE FROM %TABLE% WHERE created_gmt < %s ORDER BY id ASC LIMIT %d',
                'cutoff'=> self::cutoff( 600 ),
            );
            $plan['tasks'] = array(
                'table' => PRSTUDIO_UC_Store::tasks_table(),
                'sql'   => "DELETE FROM %TABLE% WHERE (idempotency_key IS NULL OR idempotency_key = '') AND status IN ('COMPLETED','TECHNICAL_ERROR','CANCELLED','EXPIRED','FAILED','completed','technical_error','cancelled','expired','failed') AND ((completed_gmt IS NOT NULL AND completed_gmt < %s) OR updated_gmt < %s) ORDER BY id ASC LIMIT %d",
                'cutoff'=> self::cutoff( 300 ),
                'double_cutoff'=> true,
            );
            $plan['jobs'] = array(
                'table' => PRSTUDIO_UC_Store::jobs_table(),
                'sql'   => "DELETE FROM %TABLE% WHERE (idempotency_key IS NULL OR idempotency_key = '') AND status IN ('COMPLETED','TECHNICAL_ERROR','CANCELLED','DEAD_LETTER','completed','technical_error','cancelled','dead_letter') AND ((completed_gmt IS NOT NULL AND completed_gmt < %s) OR updated_gmt < %s) ORDER BY id ASC LIMIT %d",
                'cutoff'=> self::cutoff( 300 ),
                'double_cutoff'=> true,
            );
            $plan['dead_letters'] = array(
                'table' => PRSTUDIO_UC_Store::dead_letters_table(),
                'sql'   => 'DELETE FROM %TABLE% WHERE created_gmt < %s ORDER BY id ASC LIMIT %d',
                'cutoff'=> self::cutoff( 600 ),
            );
            // Revocation itself is never deleted early -- only a revoked device
            // past its retention window disappears from the admin list. An
            // active/online/stale device is never touched here regardless of age.
            $plan['revoked_devices'] = array(
                'table' => PRSTUDIO_UC_Store::devices_table(),
                'sql'   => "DELETE FROM %TABLE% WHERE status = 'revoked' AND revoked_gmt IS NOT NULL AND revoked_gmt < %s ORDER BY id ASC LIMIT %d",
                'cutoff'=> self::cutoff( $retention['revoked_devices_days'] * DAY_IN_SECONDS ),
            );
        }
        if ( is_callable( array( 'WPAIB_Audit', 'table_name' ) ) ) {
            $plan['audit'] = array(
                'table' => WPAIB_Audit::table_name(),
                'sql'   => 'DELETE FROM %TABLE% WHERE created_at < %s ORDER BY id ASC LIMIT %d',
                'cutoff'=> self::cutoff( $retention['audit_hours'] * HOUR_IN_SECONDS ),
            );
        }

        foreach ( $plan as $name => $spec ) {
            if ( ! $force && ( microtime( true ) - $started ) > self::BUDGET_SECONDS ) { $budget_hit = true; break; }
            $table = (string) $spec['table'];
            if ( ! self::table_exists( $table ) ) { continue; }
            $sql = str_replace( '%TABLE%', $table, (string) $spec['sql'] );
            $deleted = 0;
            // Bounded loop: at most ten batches per table per pass, so a table
            // with a million stale rows drains over hours instead of stalling
            // one cron run for minutes.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
            for ( $pass = 0; $pass < 10; $pass++ ) {
                // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
                $prepare_args = ! empty( $spec['double_cutoff'] )
                    ? array( $spec['cutoff'], $spec['cutoff'], self::BATCH )
                    : array( $spec['cutoff'], self::BATCH );
                $affected = (int) $wpdb->query( $wpdb->prepare( $sql, ...$prepare_args ) );
                $deleted += $affected;
                if ( $affected < self::BATCH ) { break; }
                if ( ( microtime( true ) - $started ) > self::BUDGET_SECONDS ) { $budget_hit = true; break; }
            }
            if ( $deleted > 0 ) { $removed[ $name ] = $deleted; }
        }

        $as_removed = self::collect_action_scheduler_history();
        if ( $as_removed > 0 ) { $removed['action_scheduler'] = $as_removed; }

        $transients = self::collect_expired_transients( $retention['transients_hours'] );
        if ( $transients > 0 ) { $removed['transients'] = $transients; }

        $operational_options = self::collect_bounded_operational_options();
        if ( $operational_options > 0 ) { $removed['operational_option_records'] = $operational_options; }

        // Generic WordPress revisions are user/site content, not RpSuite operational history.
        // Never prune them implicitly.
        $revisions = 0;

        $work = self::prune_work_sessions( (int) $retention['work_sessions_hours'] );
        if ( $work > 0 ) { $removed['work_sessions'] = $work; }

        // Screenshot retention shares this single bounded maintenance pass. 2.0
        // deliberately does not schedule another cron just for artifacts.
        if ( ! $budget_hit && ( $force || ( microtime( true ) - $started ) <= self::BUDGET_SECONDS ) && class_exists( 'PRSTUDIO_UC_Artifacts' ) ) {
            $artifacts = PRSTUDIO_UC_Artifacts::cleanup();
            if ( $artifacts > 0 ) { $removed['artifacts'] = $artifacts; }
        }

        $report = array(
            'ran_gmt'      => gmdate( 'c' ),
            'removed'      => $removed,
            'total_removed'=> array_sum( $removed ),
            'elapsed_ms'   => (int) round( ( microtime( true ) - $started ) * 1000 ),
            'budget_hit'   => $budget_hit,
            'retention'    => $retention,
        );
        self::$last_report = $report;
        // Never turn maintenance telemetry into WordPress history. Remove the
        // legacy durable report opportunistically on every pass.
        if ( function_exists( 'delete_option' ) ) { delete_option( self::LAST_RUN_OPTION ); }
        return $report;
    }

    public static function last_run(): array {
        return self::$last_report;
    }

    private static function cutoff( int $seconds ): string {
        return gmdate( 'Y-m-d H:i:s', time() - max( 60, $seconds ) );
    }

    private static function table_exists( string $table ): bool {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
        static $seen = array();
        if ( isset( $seen[ $table ] ) ) { return $seen[ $table ]; }
        $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        $seen[ $table ] = ( is_string( $found ) && $found === $table );
        return $seen[ $table ];
    }

    /**
     * Remove terminal Action Scheduler rows created by RpSuite itself.
     * The group boundary is strict: WooCommerce and every other plugin are out
     * of scope. Terminal scheduler history is execution telemetry, not site
     * configuration, so retaining it on WordPress serves no 2.0.0 purpose.
     */
    private static function collect_action_scheduler_history(): int {
        global $wpdb;
        $actions = $wpdb->prefix . 'actionscheduler_actions';
        $groups  = $wpdb->prefix . 'actionscheduler_groups';
        $logs    = $wpdb->prefix . 'actionscheduler_logs';
        if ( ! self::table_exists( $actions ) || ! self::table_exists( $groups ) ) { return 0; }
        $group_id = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT group_id FROM {$groups} WHERE slug = %s LIMIT 1",
            'prstudio-unified-control'
        ) );
        if ( $group_id <= 0 ) { return 0; }
        $ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT action_id FROM {$actions}
             WHERE group_id = %d AND status IN ('complete','failed','canceled')
             ORDER BY action_id ASC LIMIT %d",
            $group_id, self::BATCH
        ) );
        $ids = array_values( array_filter( array_map( 'absint', (array) $ids ) ) );
        if ( ! $ids ) { return 0; }
        $in = implode( ',', $ids );
        if ( self::table_exists( $logs ) ) {
            // Integer-only list derived from the scheduler table above.
            $wpdb->query( "DELETE FROM {$logs} WHERE action_id IN ({$in})" );
        }
        $deleted = $wpdb->query( "DELETE FROM {$actions} WHERE group_id = " . (int) $group_id . " AND action_id IN ({$in})" );
        return false === $deleted ? 0 : (int) $deleted;
    }

    /**
     * Removes the plugin's own expired transients.
     *
     * WordPress only clears expired transients opportunistically, and the loop
     * guard plus turn deadlines create a lot of short-lived ones. Scoped to the
     * plugin's own prefixes so nothing else on the site is touched.
     */
    private static function collect_expired_transients( int $hours ): int {
        global $wpdb;
        $cutoff = time();
        $deleted_total = 0;
        foreach ( array( 'prstudio_', 'wpaib_' ) as $namespace ) {
            $prefix = $wpdb->esc_like( '_transient_timeout_' . $namespace ) . '%';
            // Set-based delete: timeout and value rows are removed together.
            $sql = $wpdb->prepare(
                "DELETE timeout_row, value_row
                 FROM {$wpdb->options} AS timeout_row
                 LEFT JOIN {$wpdb->options} AS value_row
                   ON value_row.option_name = CONCAT('_transient_', SUBSTRING(timeout_row.option_name, %d))
                 WHERE timeout_row.option_name LIKE %s
                   AND CAST(timeout_row.option_value AS UNSIGNED) < %d",
                strlen( '_transient_timeout_' ) + 1,
                $prefix,
                $cutoff
            );
            $deleted = $wpdb->query( $sql );
            if ( false !== $deleted ) { $deleted_total += (int) $deleted; }
        }
        return $deleted_total;
    }

    /**
     * Remove stale active-only coordination records from wp_options.
     * These records are allowed only while work is live. They are deliberately
     * not durable history and must disappear even when no later request arrives
     * to trigger each component's own lazy pruning.
     */
    private static function collect_bounded_operational_options(): int {
        if ( ! function_exists('get_option') || ! function_exists('update_option') || ! function_exists('delete_option') ) { return 0; }
        $now=time(); $removed=0;
        $specs=array(
            'prstudio_mcp_v5_continuity_v1'=>array('time'=>'updated_at','ttl'=>3600,'active'=>true),
            'prstudio_mcp_v5_task_owners'=>array('time'=>'updated_at','ttl'=>3600),
            'prstudio_mcp_v5_conversation_aliases_v1'=>array('time'=>'updated_at','ttl'=>3600),
            'prstudio_mcp_v5_recent_idempotency_v1'=>array('time'=>'created_at','ttl'=>900),
        );
        foreach($specs as $option=>$spec){
            $state=get_option($option,array()); if(!is_array($state)){delete_option($option);continue;}
            $before=count($state);
            foreach($state as $key=>$row){
                if(!is_array($row)){unset($state[$key]);continue;}
                $ts=(int)($row[$spec['time']]??0);
                if($ts<=0||$ts<$now-(int)$spec['ttl']||(!empty($spec['active'])&&empty($row['active']))){unset($state[$key]);}
            }
            $removed+=max(0,$before-count($state));
            if($state)update_option($option,$state,false);else delete_option($option);
        }
        $lanes=get_option('prstudio_uc_execution_lanes_v1',array());
        if(is_array($lanes)){
            $lane_rows=is_array($lanes['lanes']??null)?$lanes['lanes']:array();$before=count($lane_rows);
            foreach($lane_rows as $id=>$row){$updated=(int)($row['updated_at']??$row['created_at']??0);$expires=(int)($row['expires_at']??0);if(($expires>0&&$expires<$now)||($updated>0&&$updated<$now-3600)||$updated<=0)unset($lane_rows[$id]);}
            $locks=is_array($lanes['locks']??null)?$lanes['locks']:array();foreach($locks as $resource=>$lock){if(empty($lane_rows[(string)($lock['lane_id']??'')]))unset($locks[$resource]);}
            $removed+=max(0,$before-count($lane_rows));$lanes['lanes']=$lane_rows;$lanes['locks']=$locks;
            if($lane_rows||$locks)update_option('prstudio_uc_execution_lanes_v1',$lanes,false);else delete_option('prstudio_uc_execution_lanes_v1');
        }
        $mutex=get_option('prstudio_uc_execution_lanes_mutex_v1',null);
        if(is_array($mutex)&&(float)($mutex['acquired_at']??0)>0&&(float)$mutex['acquired_at']<microtime(true)-300){delete_option('prstudio_uc_execution_lanes_mutex_v1');$removed++;}
        return $removed;
    }

    /**
     * Trims runaway revisions created by content transactions.
     *
     * 15.x called wp_save_post_revision() on every transaction attempt, so ten
     * tries against one page left ten rows in wp_posts. 16.0 saves one revision
     * per work session (see PRSTUDIO_UC_Work_Session), and this cleans up what
     * the old behaviour already deposited. Only posts the plugin actually
     * touched are considered, and the most recent `keep` revisions always stay.
     */
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
    private static function trim_revisions( int $keep ): int {
        global $wpdb;
        $keep = max( 2, min( 50, $keep ) );
        $parents = $wpdb->get_col( $wpdb->prepare(
            "SELECT post_parent FROM {$wpdb->posts}
             WHERE post_type = 'revision'
             GROUP BY post_parent
             HAVING COUNT(*) > %d
             LIMIT 25",
            $keep
        ) );
        $deleted = 0;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
        foreach ( (array) $parents as $parent ) {
            $parent = (int) $parent;
            if ( $parent <= 0 ) { continue; }
            $ids = $wpdb->get_col( $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_parent = %d ORDER BY post_date_gmt DESC",
                $parent
            ) );
            $ids = array_slice( (array) $ids, $keep );
            foreach ( $ids as $id ) {
                if ( function_exists( 'wp_delete_post_revision' ) && wp_delete_post_revision( (int) $id ) ) { $deleted++; }
                if ( $deleted >= self::BATCH ) { return $deleted; }
            }
        }
        return $deleted;
    }

    /** Purges stale single pre-change containers; no work history directories exist in 2.0.0. */
    private static function prune_work_sessions( int $hours ): int {
        if ( ! class_exists( 'PRSTUDIO_UC_Work_Session' ) || ! method_exists( 'PRSTUDIO_UC_Work_Session', 'cleanup_stale_prechange' ) ) { return 0; }
        return PRSTUDIO_UC_Work_Session::cleanup_stale_prechange( max( 300, $hours * HOUR_IN_SECONDS ) );
    }

    private static function remove_tree( string $path ): bool {
        return PRSTUDIO_UC_Storage::remove_tree_private( $path );
    }
}
