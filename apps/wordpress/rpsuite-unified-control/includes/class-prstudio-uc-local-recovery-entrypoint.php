<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }
/**
 * WP-CLI-only capability bridge used by Local Core when WordPress HTTP is down.
 *
 * This does not make a second capability implementation. It invokes the same
 * canonical capability registry/executor inside a CLI WordPress bootstrap.
 * Remote web requests cannot enter this path: WP_CLI is mandatory.
 */
final class PRSTUDIO_UC_Local_Recovery_Entrypoint {
    public static function execute( array $request ) {
        if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
            return new WP_Error( 'prstudio_local_recovery_cli_only', 'Local recovery capability bridge is WP-CLI only.', array( 'status'=>403 ) );
        }
        $cap_id = strtolower( trim( (string) ( $request['capability'] ?? '' ) ) );
        $args = is_array( $request['arguments'] ?? null ) ? $request['arguments'] : array();
        if ( '' === $cap_id ) {
            return new WP_Error( 'prstudio_local_recovery_capability_required', 'capability is required.', array( 'status'=>400 ) );
        }
        $cap = PRSTUDIO_UC_Capability_Registry::get( $cap_id );
        if ( ! is_array( $cap ) ) {
            return new WP_Error( 'prstudio_local_recovery_capability_unknown', 'Capability is not present in the canonical registry.', array( 'status'=>404, 'capability'=>$cap_id ) );
        }
        $schema_errors = PRSTUDIO_UC_Schema_Validator::validate( $args, (array) ( $cap['input_schema'] ?? array() ) );
        if ( ! empty( $schema_errors ) ) {
            return new WP_Error( 'prstudio_local_recovery_schema_invalid', 'Capability arguments are invalid.', array( 'status'=>400, 'errors'=>$schema_errors ) );
        }
        $executor = (string) ( $cap['executor'] ?? '' );
        if ( ! str_contains( $executor, '::' ) ) {
            return new WP_Error( 'prstudio_local_recovery_executor_invalid', 'Capability executor is invalid.', array( 'status'=>500, 'capability'=>$cap_id ) );
        }
        [ $class, $method ] = explode( '::', $executor, 2 );
        if ( ! class_exists( $class ) || ! is_callable( array( $class, $method ) ) ) {
            return new WP_Error( 'prstudio_local_recovery_executor_missing', 'Capability executor is unavailable in the recovery bootstrap.', array( 'status'=>503, 'capability'=>$cap_id, 'executor'=>$executor ) );
        }
        // A paired Local Core is the authenticated local execution identity.
        // Legacy adapters need a stable client id to create their runtime lane.
        $args['_client_id'] = 'local-core-recovery';
        try {
            $rm = new ReflectionMethod( $class, $method );
            return $rm->getNumberOfParameters() >= 2 ? $class::$method( $args, $cap ) : $class::$method( $args );
        } catch ( Throwable $e ) {
            return new WP_Error( 'prstudio_local_recovery_execution_exception', 'Capability failed in the local WP-CLI recovery bridge.', array( 'status'=>500, 'capability'=>$cap_id, 'exception_class'=>get_class( $e ), 'message'=>$e->getMessage() ) );
        }
    }
}
