<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }

/** Deterministic static Agent Skill registry. Workflow/capability bodies remain canonical elsewhere. */
final class PRSTUDIO_UC_Agent_Skill_Registry {
    public const VERSION = '2.0.0';
    private static ?array $cache = null;

    private static function path(): string {
        return ( defined( 'PRSTUDIO_UC_DIR' ) ? PRSTUDIO_UC_DIR : dirname( __DIR__ ) . '/' ) . 'agent-skills/skill-registry.json';
    }

    private static function load(): array {
        if ( is_array( self::$cache ) ) { return self::$cache; }
        $path = self::path();
        if ( ! is_readable( $path ) ) { return self::$cache = array( 'skills'=>array(), 'counts'=>array() ); }
        $raw = (string) file_get_contents( $path );
        $doc = json_decode( $raw, true );
        if ( ! is_array( $doc ) || ! is_array( $doc['skills'] ?? null ) ) { return self::$cache = array( 'skills'=>array(), 'counts'=>array() ); }
        $doc['registry_hash'] = hash( 'sha256', $raw );
        return self::$cache = $doc;
    }

    public static function status(): array {
        $d = self::load();
        return array(
            'available'=>! empty( $d['skills'] ),
            'version'=>(string) ( $d['schema_version'] ?? self::VERSION ),
            'total'=>count( (array) ( $d['skills'] ?? array() ) ),
            'counts'=>(array) ( $d['counts'] ?? array() ),
            'registry_hash'=>(string) ( $d['registry_hash'] ?? '' ),
            'workflow_registry_hash'=>(string) ( $d['workflow_registry_hash'] ?? '' ),
            'capability_registry_hash'=>(string) ( $d['capability_registry_hash'] ?? '' ),
        );
    }

    private static function tokens( string $value ): array {
        return array_values( array_unique( array_filter( preg_split( '/[^a-z0-9]+/', strtolower( $value ) ) ?: array(), static fn( $x ) => strlen( $x ) >= 2 ) ) );
    }

    public static function search( string $query, int $limit = 12 ): array {
        $q = self::tokens( $query ); $rows = array();
        foreach ( (array) ( self::load()['skills'] ?? array() ) as $skill ) {
            if ( ! is_array( $skill ) ) { continue; }
            $hay = self::tokens( implode( ' ', array( (string) ( $skill['id'] ?? '' ), (string) ( $skill['kind'] ?? '' ), (string) ( $skill['domain'] ?? '' ) ) ) );
            $score = 0;
            foreach ( $q as $token ) { foreach ( $hay as $h ) { if ( $h === $token ) { $score += 10; break; } if ( strlen( $token ) >= 4 && ( str_starts_with( $h, $token ) || str_starts_with( $token, $h ) ) ) { $score += 2; break; } } }
            if ( $score > 0 ) { $rows[] = array( 'score'=>$score ) + $skill; }
        }
        usort( $rows, static fn( $a, $b ) => (int) $b['score'] <=> (int) $a['score'] ?: strcmp( (string) $a['id'], (string) $b['id'] ) );
        return array( 'query'=>$query, 'items'=>array_slice( $rows, 0, max( 1, min( 50, $limit ) ) ), 'registry_hash'=>(string) ( self::load()['registry_hash'] ?? '' ) );
    }

    public static function domain( string $domain ): ?array {
        $domain = sanitize_key( $domain );
        foreach ( (array) ( self::load()['skills'] ?? array() ) as $skill ) {
            if ( 'domain' === (string) ( $skill['kind'] ?? '' ) && $domain === sanitize_key( (string) ( $skill['domain'] ?? '' ) ) ) { return $skill; }
        }
        return null;
    }
}
