<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }

/**
 * In-request observability only.
 *
 * RpSuite 2.0.0 intentionally does not persist traces, metrics or replay
 * payloads on WordPress. Callers still receive timing/fingerprint data, but
 * durable observability belongs to Local Core / external infrastructure.
 */
final class PRSTUDIO_UC_Observability {
    public const VERSION = '2.0.0';

    private static function id( string $prefix, int $length = 32 ): string {
        try { $seed = random_bytes( 32 ); } catch ( Throwable $e ) { $seed = uniqid( '', true ); }
        return $prefix . substr( hash( 'sha256', $seed . microtime( true ) ), 0, $length );
    }

    public static function start( string $name, array $a = array() ): array {
        $context = is_array( $a['context'] ?? null ) ? $a['context'] : array();
        $trace = (string) ( $a['trace_id'] ?? $context['trace_id'] ?? '' );
        if ( ! preg_match( '/^trace_[a-f0-9]{32}$/', $trace ) ) { $trace = self::id( 'trace_', 32 ); }
        $parent = (string) ( $a['parent_span_id'] ?? $context['span_id'] ?? '' );
        if ( ! preg_match( '/^span_[a-f0-9]{20}$/', $parent ) ) { $parent = ''; }
        unset( $a['context'], $a['trace_id'], $a['parent_span_id'] );
        return array(
            'trace_id' => $trace,
            'span_id' => self::id( 'span_', 20 ),
            'parent_span_id' => $parent,
            'name' => substr( function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $name ) : $name, 0, 96 ),
            'started_at' => gmdate( 'c' ),
            'ns' => function_exists( 'hrtime' ) ? hrtime( true ) : (int) ( microtime( true ) * 1e9 ),
            'mem' => memory_get_usage( true ),
            'attributes' => $a,
        );
    }

    public static function finish( array $s, string $status = 'ok', array $a = array() ): array {
        $now = function_exists( 'hrtime' ) ? hrtime( true ) : (int) ( microtime( true ) * 1e9 );
        $attributes = array_merge( (array) ( $s['attributes'] ?? array() ), $a );
        foreach ( array( 'job_uuid','mission_id','step_id','state_from','state_to','progress_signature' ) as $field ) {
            if ( ! array_key_exists( $field, $attributes ) ) { $attributes[ $field ] = ''; }
        }
        return array(
            'trace_id' => (string) ( $s['trace_id'] ?? '' ),
            'span_id' => (string) ( $s['span_id'] ?? '' ),
            'parent_span_id' => (string) ( $s['parent_span_id'] ?? '' ),
            'name' => (string) ( $s['name'] ?? '' ),
            'started_at' => (string) ( $s['started_at'] ?? '' ),
            'finished_at' => gmdate( 'c' ),
            'gmt' => gmdate( 'c' ),
            'status' => function_exists( 'sanitize_key' ) ? sanitize_key( $status ) : preg_replace( '/[^a-z0-9_-]/i', '', $status ),
            'duration_ms' => round( ( $now - (int) ( $s['ns'] ?? $now ) ) / 1e6, 3 ),
            'memory_delta_bytes' => memory_get_usage( true ) - (int) ( $s['mem'] ?? 0 ),
            'attributes' => $attributes,
            'persisted' => false,
        );
    }

    public static function metric( string $name, float $value, array $labels = array() ): void {
        // Intentionally in-request only. No filesystem/DB telemetry history.
    }

    public static function anomaly( string $name, int $limit = 50 ): array {
        return array( 'ok' => true, 'anomaly' => false, 'reason' => 'persistent_history_disabled', 'samples' => 0 );
    }

    public static function replay( string $job, array $request, array $response ): array {
        $payload = array(
            'version' => self::VERSION,
            'job_id' => $job,
            'request_hash' => PRSTUDIO_UC_Memory::fingerprint( $request ),
            'response_hash' => PRSTUDIO_UC_Memory::fingerprint( $response ),
        );
        return array(
            'ok' => true,
            'path' => null,
            'persisted' => false,
            'sha256' => hash( 'sha256', json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ),
        );
    }

    public static function offline_replay( array $original, array $replayed ): array {
        $keys = array( 'sequence','event_type','job_uuid','step_id','logical_attempt','state_from','state_to','input_hash','output_hash','effect_id','idempotency_key','executed','evidence_id','verified','strength','source','observation_hash','recorded_payload_or_artifact_hash','final_verdict' );
        $count = max( count( $original ), count( $replayed ) );
        for ( $i = 0; $i < $count; $i++ ) {
            $left = array_intersect_key( (array) ( $original[ $i ] ?? array() ), array_flip( $keys ) );
            $right = array_intersect_key( (array) ( $replayed[ $i ] ?? array() ), array_flip( $keys ) );
            if ( $left !== $right ) {
                return array( 'ok'=>false, 'replay_mode'=>'offline', 'mutation_forbidden'=>true, 'first_divergent_event'=>$i, 'original'=>$left, 'replayed'=>$right );
            }
        }
        return array( 'ok'=>true, 'replay_mode'=>'offline', 'mutation_forbidden'=>true, 'events'=>$count, 'first_divergent_event'=>null );
    }

    public static function snapshot(): array {
        return array(
            'ok' => true,
            'version' => self::VERSION,
            'persistence' => 'disabled_on_wordpress',
            'trace_file' => null,
            'metric_file' => null,
            'replay_files' => false,
        );
    }
}
