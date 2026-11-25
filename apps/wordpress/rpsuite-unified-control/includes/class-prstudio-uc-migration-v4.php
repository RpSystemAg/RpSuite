<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }
/**
 * Compatibility migration. Essential auth/configuration is preserved in place;
 * operational history and rollback snapshots are not persisted on WordPress.
 */
final class PRSTUDIO_UC_Migration_V4 {
    public const VERSION = '4.0.1';
    private const OPTION = 'prstudio_uc_migration_v4';
    private const ROLLBACK_OPTION = 'prstudio_uc_migration_v4_rollback';

    private static function state(): array {
        $v = function_exists('get_option') ? get_option(self::OPTION, array()) : array();
        return is_array($v) ? $v : array();
    }
    private static function write_state(array $state): void {
        if ( function_exists('update_option') ) { update_option(self::OPTION, $state, false); }
    }
    private static function write_rollback_snapshot(): void {
        // Durable migration snapshots on WordPress are forbidden by the 2.0.0
        // storage policy. Essential configuration is left untouched in place.
        if ( function_exists( 'delete_option' ) ) { delete_option( self::ROLLBACK_OPTION ); }
    }
    public static function run(): array {
        $state = self::state();
        if ( ($state['version'] ?? '') === self::VERSION && ! empty($state['completed']) ) { return $state; }
        self::write_rollback_snapshot();
        try {
            $registry = PRSTUDIO_UC_Capability_Registry::consistency();
            if ( empty($registry['ok']) ) { throw new RuntimeException('capability_registry_inconsistent'); }
            $memory = PRSTUDIO_UC_Memory::site_identity();
            $state = array(
                'version' => self::VERSION,
                'completed' => true,
                'completed_gmt' => gmdate('c'),
                'from_v3_supported' => true,
                'direct_v2_supported_via_v3_migration' => true,
                'wordpress_installation_contract' => 'same_folder_same_bootstrap_standard_plugin_zip',
                'browser_installation_contract' => 'same_folder_same_manifest_permissions_same_storage_keys',
                'browser_pairing_preserved' => true,
                'browser_repair_required' => false,
                'gpt_actions_keys_preserved' => true,
                'configuration_preserved' => true,
                'gsc_oauth_preserved' => true,
                'jobs_preserved' => false,
                'logs_preserved' => false,
                'memory_namespace' => (string)($memory['key'] ?? ''),
                'legacy_mcp_required' => false,
                'capability_registry' => array('count'=>$registry['count'], 'hash'=>$registry['registry_hash']),
                'rollback_snapshot' => null,
            );
            self::write_state($state);
            return $state;
        } catch (Throwable $e) {
            $state = array(
                'version'=>self::VERSION,
                'completed'=>false,
                'failed_gmt'=>gmdate('c'),
                'error'=>substr($e->getMessage(),0,240),
                'rollback_safe'=>true,
                'rollback_snapshot'=>null,
            );
            self::write_state($state);
            return $state;
        }
    }
}
