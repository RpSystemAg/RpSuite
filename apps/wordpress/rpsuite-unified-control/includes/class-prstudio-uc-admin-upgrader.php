<?php
/** WordPress upgrader dependencies for requests that do not bootstrap wp-admin. */

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class PRSTUDIO_UC_Admin_Upgrader {
    public static function load( string $upgrader ): ?WP_Error {
        $modules = array( 'file.php', 'class-wp-upgrader.php' );
        if ( in_array( $upgrader, array( 'Core_Upgrader', 'Plugin_Upgrader' ), true ) ) {
            $modules[] = 'plugin.php';
        }
        if ( 'Core_Upgrader' === $upgrader ) {
            $modules[] = 'update.php';
        }
        foreach ( $modules as $module ) {
            $path = ABSPATH . 'wp-admin/includes/' . $module;
            if ( ! is_readable( $path ) ) {
                return new WP_Error( 'prstudio_upgrader_context_unavailable', 'WordPress upgrader dependency is unavailable.',
                    array( 'status' => 503, 'dependency' => $module ) );
            }
            require_once $path;
        }

        $required = array( 'request_filesystem_credentials', 'WP_Filesystem', 'get_filesystem_method',
            'download_url', 'unzip_file', 'copy_dir', 'wp_tempnam' );
        if ( 'Core_Upgrader' === $upgrader ) {
            $required[] = 'get_core_updates';
        }
        $missing = array_values( array_filter( $required, static fn( $name ) => ! function_exists( $name ) ) );
        foreach ( array( $upgrader, 'Automatic_Upgrader_Skin' ) as $class ) {
            if ( ! class_exists( $class, false ) ) {
                $missing[] = $class;
            }
        }
        if ( $missing ) {
            return new WP_Error( 'prstudio_upgrader_context_unavailable', 'WordPress upgrader dependencies are incomplete.',
                array( 'status' => 503, 'missing' => $missing ) );
        }
        return null;
    }
}
