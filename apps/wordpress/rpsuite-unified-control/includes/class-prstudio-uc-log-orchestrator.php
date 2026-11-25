<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }

/**
 * Ephemeral logger facade.
 *
 * RpSuite 2.0.0 no longer keeps log generations, NDJSON streams or browser
 * ingestion history under wp-content. The API remains for compatibility, while
 * durable logs belong to Local Core / the caller.
 */
final class PRSTUDIO_UC_Log_Orchestrator {
    public const VERSION = '2.0.0';

    public static function root(): string {
        return PRSTUDIO_UC_Storage::root();
    }

    public static function log( string $component, string $event, array $context = array(), string $level = 'info', string $source_file = '' ): void {
        // Deliberately no persistent WordPress log. Avoid error_log too: hosts
        // often keep it indefinitely and that would recreate the same problem.
    }

    public static function ingest_extension( array $events, string $device_id = '' ): array {
        $accepted = 0;
        foreach ( array_slice( $events, 0, 100 ) as $event ) {
            if ( is_array( $event ) ) { $accepted++; }
        }
        return array(
            'ok' => true,
            'accepted' => $accepted,
            'duplicates' => 0,
            'persisted' => false,
            'policy' => 'ephemeral_wordpress',
        );
    }

    public static function rotate_generation( string $reason, string $work_id = '' ): array {
        $removed = 0;
        $legacy = trailingslashit( PRSTUDIO_UC_Storage::root() ) . 'logs';
        if ( is_dir( $legacy ) && method_exists( 'PRSTUDIO_UC_Storage', 'remove_tree_private' ) ) {
            $removed = PRSTUDIO_UC_Storage::remove_tree_private( $legacy ) ? 1 : 0;
        }
        return array(
            'ok' => true,
            'rotated' => false,
            'persisted' => false,
            'legacy_removed' => $removed,
            'reason' => $reason,
            'work_id' => $work_id,
        );
    }

    public static function integrity_snapshot( string $root, string $component = 'plugin' ): array {
        $root = rtrim( $root, '/\\' );
        if ( '' === $root || ! is_dir( $root ) ) {
            return array( 'ok'=>false, 'component'=>$component, 'root'=>$root, 'error'=>'root_unavailable' );
        }
        $files = array();
        $iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
        foreach ( $iterator as $item ) {
            if ( ! $item->isFile() || $item->isLink() ) { continue; }
            $path = $item->getPathname();
            $rel = ltrim( str_replace( '\\', '/', substr( $path, strlen( $root ) ) ), '/' );
            $files[ $rel ] = hash_file( 'sha256', $path );
            if ( count( $files ) >= 10000 ) { break; }
        }
        ksort( $files, SORT_STRING );
        return array(
            'ok' => true,
            'component' => $component,
            'files' => count( $files ),
            'tree_sha256' => hash( 'sha256', json_encode( $files, JSON_UNESCAPED_SLASHES ) ),
            'log_persistence' => false,
        );
    }
}
