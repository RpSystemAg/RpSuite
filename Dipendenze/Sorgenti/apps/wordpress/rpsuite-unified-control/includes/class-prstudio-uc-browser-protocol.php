<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }
/**
 * Browser execution telemetry. Product/Agent/protocol versions are descriptive only:
 * they never force a re-pair, block dispatch, or require synchronized upgrades.
 */
final class PRSTUDIO_UC_Browser_Protocol {
    public const EXECUTOR_PROTOCOL = '3.0.0';
    public const REFERENCE_GSC_DIMENSION_SESSION_VERSION = '4.0.0';
    public const REFERENCE_CAPABILITY_CONTRACT_SHA256 = '0565673e5bfec96009bf5454ddc6581073b19ba8c1bd8b36bc6412e8890bc1d1';

    /** A durable Browser acknowledgement is pending, never a read receipt. */
    public static function pending_result( $result ): bool {
        return null !== self::pending_payload( $result );
    }

    /**
     * Some native-first capabilities return a completed *dispatch wrapper* whose
     * nested browser receipt is still queued. Never promote that acknowledgement
     * to a verified browser result; unwrap only explicitly owned browser tasks.
     * The depth is bounded to avoid recursively trusting arbitrary provider data.
     */
    public static function pending_payload( $result ): ?array {
        for ( $depth = 0; $depth < 5 && is_array( $result ); $depth++ ) {
            $status = strtolower( (string) ( $result['status'] ?? $result['task']['status'] ?? '' ) );
            $task_id = trim( (string) ( $result['task_id'] ?? $result['task']['task_uuid'] ?? '' ) );
            $control = is_array( $result['_control_outcome'] ?? null ) ? $result['_control_outcome'] : array();
            if ( true === ( $result['ok'] ?? null ) && empty( $result['terminal'] ) && empty( $result['error'] )
                && '' !== $task_id && in_array( $status, array( 'queued', 'leased', 'running', 'waiting_for_browser' ), true )
                && 'prstudio_chrome_extension' === (string) ( $result['provider'] ?? '' )
                && ! in_array( strtolower( (string) ( $control['status'] ?? '' ) ), array( 'technical_error', 'failed', 'cancelled', 'expired' ), true ) ) {
                return $result;
            }
            // A failed, explicitly unverified or cancelled wrapper is never a
            // pending success even if it happens to contain an earlier task ID.
            if ( false === ( $result['ok'] ?? true ) || ! empty( $result['error'] )
                || in_array( $status, array( 'technical_error', 'failed', 'cancelled', 'expired' ), true ) ) { return null; }
            $result = is_array( $result['result'] ?? null ) ? $result['result'] : null;
        }
        return null;
    }

    private static function nonnegative_int( $value ): ?int {
        if ( is_int( $value ) ) {
            return max( 0, $value );
        }
        if ( is_float( $value ) && is_finite( $value ) && $value >= 0 && floor( $value ) === $value && $value <= PHP_INT_MAX ) {
            return (int) $value;
        }
        if ( is_string( $value ) ) {
            $value = trim( $value );
            $parsed = filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
            return false === $parsed ? null : (int) $parsed;
        }
        return null;
    }

    private static function boolean_flag( $value ): ?bool {
        if ( is_bool( $value ) ) {
            return $value;
        }
        if ( 0 === $value || '0' === $value ) {
            return false;
        }
        if ( 1 === $value || '1' === $value ) {
            return true;
        }
        if ( is_string( $value ) ) {
            $value = strtolower( trim( $value ) );
            if ( 'false' === $value ) { return false; }
            if ( 'true' === $value ) { return true; }
        }
        return null;
    }

    private static function feature_support( array $capabilities ): array {
        $isolated = self::boolean_flag( $capabilities['isolatedAgentWindow'] ?? $capabilities['isolated_agent_window'] ?? false ) === true;
        $dedicated = self::boolean_flag( $capabilities['dedicatedAgentWindow'] ?? $capabilities['dedicated_agent_window'] ?? false ) === true;
        $strict_raw = $capabilities['visualStrict'] ?? $capabilities['visual_strict'] ?? array();
        $strict = is_array( $strict_raw )
            ? self::boolean_flag( $strict_raw['supported'] ?? false ) === true && self::boolean_flag( $strict_raw['failClosed'] ?? $strict_raw['fail_closed'] ?? false ) === true
            : self::boolean_flag( $strict_raw ) === true;
        $lease_raw = $capabilities['visualSessionLease'] ?? $capabilities['visual_session_lease'] ?? array();
        $lease = is_array( $lease_raw )
            ? self::boolean_flag( $lease_raw['supported'] ?? false ) === true && self::boolean_flag( $lease_raw['bounded'] ?? false ) === true
            : false;
        $taxonomy = self::boolean_flag( $capabilities['deterministicFailureTaxonomy'] ?? $capabilities['deterministic_failure_taxonomy'] ?? false ) === true;
        return array(
            'isolated_agent_window'=>$isolated && $dedicated,
            'visual_strict'=>$strict,
            'visual_session_lease'=>$lease,
            'deterministic_failure_taxonomy'=>$taxonomy,
        );
    }

    public static function supports_feature( array $capabilities, string $feature ): bool {
        $key = strtolower( preg_replace( '/[^a-z0-9]+/', '_', $feature ) );
        $features = self::feature_support( $capabilities );
        return true === ( $features[ $key ] ?? false );
    }

    private static function build_identity_telemetry( array $capabilities ): array {
        $build = sanitize_text_field( (string) ( $capabilities['agentBuild'] ?? $capabilities['agent_build'] ?? '' ) );
        $timestamp = sanitize_text_field( (string) ( $capabilities['buildTimestamp'] ?? $capabilities['build_timestamp'] ?? '' ) );
        $suite = sanitize_text_field( (string) ( $capabilities['suiteVersion'] ?? $capabilities['suite_version'] ?? $capabilities['componentVersion'] ?? '' ) );
        $build_match = array();
        $build_bound = 1 === preg_match( '/^prstudio-browser-([^+\s]+)\+(?:git|zip)\.[0-9a-f]{12}$/', $build, $build_match );
        $build_version = $build_bound ? (string) ( $build_match[1] ?? '' ) : '';
        $binding = str_contains( $build, '+zip.' ) ? 'zip' : ( str_contains( $build, '+git.' ) ? 'git' : 'unbound' );
        $timestamp_bound = '' !== $timestamp && 'UNSTAMPED' !== strtoupper( $timestamp ) && false !== strtotime( $timestamp );
        return array(
            'build_id'=>$build,
            'build_id_bound'=>$build_bound,
            'binding'=>$binding,
            'build_timestamp'=>$timestamp,
            'build_timestamp_bound'=>$timestamp_bound,
            'suite_version'=>$suite,
            'build_product_version'=>$build_version,
            'suite_version_match'=>'' !== $suite && '' !== $build_version ? hash_equals( $build_version, $suite ) : null,
            'blocking'=>false,
        );
    }

    public static function compatibility( array $capabilities ): array {
        $executor_value = $capabilities['executorProtocolVersion'] ?? $capabilities['executor_protocol_version'] ?? '';
        $executor = is_string( $executor_value ) ? sanitize_text_field( $executor_value ) : '';
        $runtime_value = $capabilities['runtimeOperationCount'] ?? $capabilities['runtime_operation_count'] ?? 0;
        $runtime_count = self::nonnegative_int( $runtime_value );
        $runtime_valid = null !== $runtime_count;
        if ( ! $runtime_valid ) { $runtime_count = 0; }
        $catalog_present = array_key_exists( 'wordpressCapabilityCatalog', $capabilities ) || array_key_exists( 'wordpress_capability_catalog', $capabilities );
        $catalog_value = $capabilities['wordpressCapabilityCatalog'] ?? $capabilities['wordpress_capability_catalog'] ?? false;
        $catalog_exposed = self::boolean_flag( $catalog_value );
        $catalog_valid = ! $catalog_present || null !== $catalog_exposed;
        if ( null === $catalog_exposed ) { $catalog_exposed = false; }

        $capability_hash = strtolower( sanitize_text_field( (string) ( $capabilities['capabilityHash'] ?? $capabilities['capability_hash'] ?? '' ) ) );
        $capability_hash_match = '' !== $capability_hash && hash_equals( self::REFERENCE_CAPABILITY_CONTRACT_SHA256, $capability_hash );
        $gsc_session = sanitize_text_field( (string) ( $capabilities['gscDimensionSessionVersion'] ?? $capabilities['gsc_dimension_session_version'] ?? '' ) );
        $gsc_session_match = '' !== $gsc_session && hash_equals( self::REFERENCE_GSC_DIMENSION_SESSION_VERSION, $gsc_session );
        $identity = self::build_identity_telemetry( $capabilities );
        $features = self::feature_support( $capabilities );

        return array(
            'compatible'=>true,
            'pairing_compatible'=>true,
            'repair_required'=>false,
            'upgrade_recommended'=>false,
            'mode'=>'capability_runtime_nonblocking',
            'policy'=>'versions_hashes_and_build_identity_are_telemetry_only',
            'executor_protocol'=>$executor,
            'preferred_executor_protocol'=>self::EXECUTOR_PROTOCOL,
            'runtime_operation_count'=>$runtime_count,
            'runtime_operation_count_valid'=>$runtime_valid,
            'execution_surface_advertised'=>$runtime_valid && $runtime_count > 0,
            'wordpress_capability_catalog'=>$catalog_exposed,
            'wordpress_capability_catalog_value_valid'=>$catalog_valid,
            'capability_hash_match'=>$capability_hash_match,
            'reference_capability_hash'=>self::REFERENCE_CAPABILITY_CONTRACT_SHA256,
            'received_capability_hash'=>$capability_hash,
            'gsc_dimension_session_match'=>$gsc_session_match,
            'reference_gsc_dimension_session_version'=>self::REFERENCE_GSC_DIMENSION_SESSION_VERSION,
            'received_gsc_dimension_session_version'=>$gsc_session,
            'build_identity'=>$identity,
            'features'=>$features,
            'feature_handshake_explicit'=>true,
            'wire_protocol_stable'=>true,
            'blocking_checks'=>array(),
        );
    }

    public static function negotiated_protocol(array $capabilities): string {
        $reported = sanitize_text_field( (string) ( $capabilities['executorProtocolVersion'] ?? $capabilities['executor_protocol_version'] ?? '' ) );
        return '' !== $reported ? $reported : self::EXECUTOR_PROTOCOL;
    }
}
