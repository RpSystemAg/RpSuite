<?php
// phpcs:ignore missing_direct_file_access_protection -- direct-access guard IS present on the line below; it uses `&& ! defined('PRSTUDIO_UC_TESTING')` for testability and Plugin Check's static pattern doesn't recognize that compound form.
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }

/**
 * WordPress 6.9+/7.1 Abilities API bridge.
 *
 * RpSuite keeps its MCP endpoint as the authoritative ChatGPT execution plane,
 * while also participating in WordPress' transport-neutral Abilities registry.
 * Read-only discovery abilities declare public intent for AI/MCP adapters but
 * explicitly remain hidden from wp-abilities REST. The generic native ability
 * executor is server-internal only and always delegates to WP_Ability::execute(),
 * preserving the original ability's schema validation and permission callback.
 */
final class PRSTUDIO_UC_Abilities {
    public const VERSION = '2.0.0';
    private const CATEGORY = 'pr-studio-observability';

    public static function register_category(): void {
        if ( ! function_exists( 'wp_register_ability_category' ) ) { return; }
        wp_register_ability_category( self::CATEGORY, array(
            'label' => __( 'PR STUDIO Observability', 'prstudio-unified-control' ),
            'description' => __( 'PR STUDIO runtime, registry and WordPress/WooCommerce ability discovery.', 'prstudio-unified-control' ),
        ) );
    }

    private static function read_meta(): array {
        return array(
            'annotations' => array(
                'readonly' => true,
                'destructive' => false,
                'idempotent' => true,
                'instructions' => 'Read-only discovery. Use RpSuite MCP prstudio_command for normal remote execution.',
            ),
            // WordPress 7.1 unified external-client intent. REST remains an
            // explicit opt-out so installing/upgrading RpSuite does not open a
            // new HTTP execution surface. Current/future MCP adapters may use
            // the public intent for read-only discovery.
            'public' => true,
            'show_in_rest' => false,
            'mcp' => array( 'public' => true, 'type' => 'tool' ),
        );
    }

    private static function internal_execute_meta(): array {
        return array(
            'annotations' => array(
                'readonly' => false,
                'destructive' => true,
                'idempotent' => false,
                'instructions' => 'Server-internal bridge. The target WP_Ability performs its own validation and permission check.',
            ),
            'public' => false,
            'show_in_rest' => false,
            'mcp' => array( 'public' => false, 'type' => 'tool' ),
        );
    }

    private static function object_schema(): array {
        return array( 'type' => 'object', 'additionalProperties' => true );
    }

    /**
     * Prepare an ability schema for external AI/protocol clients when WordPress
     * 7.1+ provides the transport-neutral Draft 4 compatibility helper. The
     * server-side WP_Ability object retains its original schema for validation
     * and execution; only discovery/description output is transformed.
     */
    private static function client_schema( $schema ): array {
        $schema = is_array( $schema ) ? $schema : array();
        if ( function_exists( 'wp_prepare_json_schema_for_client' ) ) {
            $prepared = wp_prepare_json_schema_for_client( $schema );
            if ( is_array( $prepared ) ) { return $prepared; }
        }
        return $schema;
    }

    public static function register(): void {
        if ( ! function_exists( 'wp_register_ability' ) ) { return; }
        $read_meta = self::read_meta();
        wp_register_ability( 'pr-studio/status', array(
            'label' => __( 'PR STUDIO status', 'prstudio-unified-control' ),
            'description' => __( 'Returns compact, read-only runtime, registry and native WordPress/WooCommerce ability status.', 'prstudio-unified-control' ),
            'category' => self::CATEGORY,
            'output_schema' => self::object_schema(),
            'execute_callback' => array( __CLASS__, 'status' ),
            'permission_callback' => array( __CLASS__, 'can_read' ),
            'meta' => $read_meta,
        ) );
        wp_register_ability( 'pr-studio/search-capabilities', array(
            'label' => __( 'Search PR STUDIO capabilities', 'prstudio-unified-control' ),
            'description' => __( 'Searches the unified local-authority operation index for PR STUDIO capabilities without executing a mutation.', 'prstudio-unified-control' ),
            'category' => self::CATEGORY,
            'input_schema' => array(
                'type' => 'object',
                'properties' => array(
                    'query' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 240 ),
                    'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 25 ),
                ),
                'required' => array( 'query' ),
                'additionalProperties' => false,
            ),
            'output_schema' => self::object_schema(),
            'execute_callback' => array( __CLASS__, 'search_capabilities' ),
            'permission_callback' => array( __CLASS__, 'can_read' ),
            'meta' => $read_meta,
        ) );
        wp_register_ability( 'pr-studio/describe-capability', array(
            'label' => __( 'Describe PR STUDIO capability', 'prstudio-unified-control' ),
            'description' => __( 'Returns the exact schema and execution metadata for one PR STUDIO capability.', 'prstudio-unified-control' ),
            'category' => self::CATEGORY,
            'input_schema' => array(
                'type' => 'object',
                'properties' => array( 'capability' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 200 ) ),
                'required' => array( 'capability' ),
                'additionalProperties' => false,
            ),
            'output_schema' => self::object_schema(),
            'execute_callback' => array( __CLASS__, 'describe_capability' ),
            'permission_callback' => array( __CLASS__, 'can_read' ),
            'meta' => $read_meta,
        ) );
        wp_register_ability( 'pr-studio/search-workflows', array(
            'label' => __( 'Search PR STUDIO workflows', 'prstudio-unified-control' ),
            'description' => __( 'Searches the unified local-authority operation index for PR STUDIO workflows without executing a workflow.', 'prstudio-unified-control' ),
            'category' => self::CATEGORY,
            'input_schema' => array(
                'type' => 'object',
                'properties' => array(
                    'query' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 240 ),
                    'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 25 ),
                ),
                'required' => array( 'query' ),
                'additionalProperties' => false,
            ),
            'output_schema' => self::object_schema(),
            'execute_callback' => array( __CLASS__, 'search_workflows' ),
            'permission_callback' => array( __CLASS__, 'can_read' ),
            'meta' => $read_meta,
        ) );
        wp_register_ability( 'pr-studio/search-native-abilities', array(
            'label' => __( 'Search WordPress abilities', 'prstudio-unified-control' ),
            'description' => __( 'Checks live availability of abilities registered by WordPress, WooCommerce and extensions. This is diagnostic availability, not an operation-routing authority.', 'prstudio-unified-control' ),
            'category' => self::CATEGORY,
            'input_schema' => array(
                'type' => 'object',
                'properties' => array(
                    'query' => array( 'type' => 'string', 'maxLength' => 240 ),
                    'namespace' => array( 'type' => 'string', 'maxLength' => 100 ),
                    'category' => array( 'type' => 'string', 'maxLength' => 100 ),
                    'public_only' => array( 'type' => 'boolean' ),
                    'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ),
                ),
                'additionalProperties' => false,
            ),
            'output_schema' => self::object_schema(),
            'execute_callback' => array( __CLASS__, 'search_native_abilities' ),
            'permission_callback' => array( __CLASS__, 'can_read' ),
            'meta' => $read_meta,
        ) );
        wp_register_ability( 'pr-studio/describe-native-ability', array(
            'label' => __( 'Describe WordPress ability', 'prstudio-unified-control' ),
            'description' => __( 'Returns canonical WordPress/WooCommerce ability schemas, annotations and exposure metadata.', 'prstudio-unified-control' ),
            'category' => self::CATEGORY,
            'input_schema' => array(
                'type' => 'object',
                'properties' => array( 'ability' => array( 'type' => 'string', 'minLength' => 3, 'maxLength' => 200 ) ),
                'required' => array( 'ability' ),
                'additionalProperties' => false,
            ),
            'output_schema' => self::object_schema(),
            'execute_callback' => array( __CLASS__, 'describe_native_ability' ),
            'permission_callback' => array( __CLASS__, 'can_read' ),
            'meta' => $read_meta,
        ) );
        wp_register_ability( 'pr-studio/execute-native-ability', array(
            'label' => __( 'Execute WordPress ability internally', 'prstudio-unified-control' ),
            'description' => __( 'Server-internal transport-neutral adapter that delegates to the target WP_Ability execute pipeline.', 'prstudio-unified-control' ),
            'category' => self::CATEGORY,
            'input_schema' => array(
                'type' => 'object',
                'properties' => array(
                    'ability' => array( 'type' => 'string', 'minLength' => 3, 'maxLength' => 200 ),
                    'input' => array(),
                ),
                'required' => array( 'ability' ),
                'additionalProperties' => false,
            ),
            'output_schema' => self::object_schema(),
            'execute_callback' => array( __CLASS__, 'execute_native_ability' ),
            'permission_callback' => array( __CLASS__, 'can_read' ),
            'meta' => self::internal_execute_meta(),
        ) );
    }

    public static function can_read( $input = null ): bool {
        return function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
    }

    private static function native_inventory(): array {
        $all = function_exists( 'wp_get_abilities' ) ? wp_get_abilities() : array();
        if ( ! is_array( $all ) ) { $all = array(); }
        $counts = array( 'total' => 0, 'public' => 0, 'woocommerce' => 0, 'core' => 0, 'other' => 0 );
        foreach ( $all as $key => $ability ) {
            if ( ! is_object( $ability ) ) { continue; }
            $name = method_exists( $ability, 'get_name' ) ? (string) $ability->get_name() : (string) $key;
            $meta = method_exists( $ability, 'get_meta' ) && is_array( $ability->get_meta() ) ? $ability->get_meta() : array();
            ++$counts['total'];
            if ( ! empty( $meta['public'] ) ) { ++$counts['public']; }
            if ( str_starts_with( $name, 'woocommerce/' ) ) { ++$counts['woocommerce']; }
            elseif ( str_starts_with( $name, 'core/' ) ) { ++$counts['core']; }
            else { ++$counts['other']; }
        }
        return $counts;
    }

    public static function status(): array {
        return array(
            'product' => 'PR STUDIO Unified Control Plane',
            'version' => defined( 'PRSTUDIO_UC_VERSION' ) ? PRSTUDIO_UC_VERSION : self::VERSION,
            'registry_hash' => class_exists( 'PRSTUDIO_UC_Complete_Runtime_Registry' ) ? (string) ( PRSTUDIO_UC_Complete_Runtime_Registry::unified_status()['index_hash'] ?? '' ) : '',
            'capability_counts' => class_exists( 'PRSTUDIO_UC_Complete_Runtime_Registry' ) ? (array) ( PRSTUDIO_UC_Complete_Runtime_Registry::unified_status()['counts'] ?? array() ) : array(),
            'knowledge_authority' => 'unified-operation-index-v1',
            'live_abilities_role' => 'runtime_availability_only',
            'abilities_bridge_version' => self::VERSION,
            'native_abilities' => self::native_inventory(),
            'mutation_surface' => 'mcp_only',
            'native_ability_execute_surface' => 'server_internal_only',
            'rest_exposed' => false,
        );
    }

    public static function search_capabilities( $input ): array {
        $input = is_array( $input ) ? $input : array();
        $query = sanitize_text_field( (string) ( $input['query'] ?? '' ) );
        $limit = max( 1, min( 25, (int) ( $input['limit'] ?? 12 ) ) );
        if ( ! class_exists( 'PRSTUDIO_UC_Complete_Runtime_Registry' ) ) { return array( 'query'=>$query, 'items'=>array(), 'count'=>0, 'error'=>'unified_registry_unavailable' ); }
        $result = PRSTUDIO_UC_Complete_Runtime_Registry::search_unified( $query, array( 'kinds'=>array('capabilities'), 'limit'=>$limit, 'per_kind_limit'=>$limit, 'hydrate_limit'=>max(12,$limit) ) );
        $items = array_values( (array) ( $result['grouped']['capabilities'] ?? array() ) );
        return array( 'query'=>$query, 'items'=>array_slice($items,0,$limit), 'count'=>min($limit,count($items)), 'source'=>'unified-operation-index-v1', 'index_hash'=>(string)($result['index_hash']??'') );
    }

    public static function describe_capability( $input ): array {
        $input = is_array( $input ) ? $input : array();
        $id = sanitize_text_field( (string) ( $input['capability'] ?? '' ) );
        if ( '' === $id || ! class_exists( 'PRSTUDIO_UC_Capability_Registry' ) ) { return array( 'ok' => false, 'capability' => $id, 'reason' => 'capability_registry_unavailable' ); }
        $item = PRSTUDIO_UC_Capability_Registry::describe( $id );
        return is_array( $item ) ? array( 'ok' => true, 'capability' => $item ) : array( 'ok' => false, 'capability' => $id, 'reason' => 'capability_not_found' );
    }

    public static function search_workflows( $input ): array {
        $input = is_array( $input ) ? $input : array();
        $query = sanitize_text_field( (string) ( $input['query'] ?? '' ) );
        $limit = max( 1, min( 25, (int) ( $input['limit'] ?? 12 ) ) );
        if ( ! class_exists( 'PRSTUDIO_UC_Complete_Runtime_Registry' ) ) { return array( 'query'=>$query, 'items'=>array(), 'count'=>0, 'error'=>'unified_registry_unavailable' ); }
        $result = PRSTUDIO_UC_Complete_Runtime_Registry::search_unified( $query, array( 'kinds'=>array('workflows'), 'limit'=>$limit, 'per_kind_limit'=>$limit, 'hydrate_limit'=>max(12,$limit) ) );
        $items = array_values( (array) ( $result['grouped']['workflows'] ?? array() ) );
        return array( 'query'=>$query, 'items'=>array_slice($items,0,$limit), 'count'=>min($limit,count($items)), 'source'=>'unified-operation-index-v1', 'index_hash'=>(string)($result['index_hash']??'') );
    }

    private static function ability_to_array( $ability, string $fallback_name = '' ): array {
        if ( ! is_object( $ability ) ) { return array(); }
        $call = static function ( $object, string $method, $default = null ) {
            return method_exists( $object, $method ) ? $object->{$method}() : $default;
        };
        $name = (string) $call( $ability, 'get_name', $fallback_name );
        $meta = $call( $ability, 'get_meta', array() );
        if ( ! is_array( $meta ) ) { $meta = array(); }
        return array(
            'name' => $name,
            'label' => (string) $call( $ability, 'get_label', $name ),
            'description' => (string) $call( $ability, 'get_description', '' ),
            'category' => (string) $call( $ability, 'get_category', '' ),
            'namespace' => false !== strpos( $name, '/' ) ? explode( '/', $name, 2 )[0] : '',
            'input_schema' => self::client_schema( $call( $ability, 'get_input_schema', array() ) ),
            'output_schema' => self::client_schema( $call( $ability, 'get_output_schema', array() ) ),
            'meta' => $meta,
            'public' => ! empty( $meta['public'] ),
            'mcp_public' => ! empty( $meta['mcp']['public'] ),
            'source' => str_starts_with( $name, 'woocommerce/' ) ? 'woocommerce_abilities_api' : ( str_starts_with( $name, 'core/' ) ? 'wordpress_core_abilities_api' : 'wordpress_abilities_api' ),
        );
    }

    private static function native_ability_objects(): array {
        if ( ! function_exists( 'wp_get_abilities' ) ) { return array(); }
        $items = wp_get_abilities();
        return is_array( $items ) ? $items : array();
    }

    public static function search_native_abilities( $input ): array {
        $input = is_array( $input ) ? $input : array();
        $query = strtolower( sanitize_text_field( (string) ( $input['query'] ?? '' ) ) );
        $namespace = strtolower( sanitize_text_field( (string) ( $input['namespace'] ?? '' ) ) );
        $category = strtolower( sanitize_text_field( (string) ( $input['category'] ?? '' ) ) );
        $public_only = array_key_exists( 'public_only', $input ) ? (bool) $input['public_only'] : true;
        $limit = max( 1, min( 100, (int) ( $input['limit'] ?? 25 ) ) );
        $rows = array();
        foreach ( self::native_ability_objects() as $key => $ability ) {
            $row = self::ability_to_array( $ability, is_string( $key ) ? $key : '' );
            if ( ! $row ) { continue; }
            if ( $public_only && empty( $row['public'] ) && empty( $row['mcp_public'] ) ) { continue; }
            if ( '' !== $namespace && $namespace !== strtolower( (string) $row['namespace'] ) ) { continue; }
            if ( '' !== $category && $category !== strtolower( (string) $row['category'] ) ) { continue; }
            if ( '' !== $query ) {
                $hay = strtolower( implode( ' ', array( (string)$row['name'], (string)$row['label'], (string)$row['description'], (string)$row['category'] ) ) );
                $tokens = array_values( array_filter( preg_split( '/[^a-z0-9_-]+/', $query ) ?: array() ) );
                $match = true; foreach ( $tokens as $token ) { if ( false === strpos( $hay, $token ) ) { $match = false; break; } }
                if ( ! $match ) { continue; }
            }
            $rows[] = $row;
            if ( count( $rows ) >= $limit ) { break; }
        }
        return array( 'query' => $query, 'namespace' => $namespace, 'category' => $category, 'public_only' => $public_only, 'count' => count( $rows ), 'items' => $rows, 'role'=>'runtime_availability_only', 'routing_authority'=>false );
    }

    private static function get_native_ability( string $name ) {
        foreach ( self::native_ability_objects() as $key => $ability ) {
            if ( ! is_object( $ability ) ) { continue; }
            $candidate = method_exists( $ability, 'get_name' ) ? (string) $ability->get_name() : (string) $key;
            if ( hash_equals( $candidate, $name ) ) { return $ability; }
        }
        return null;
    }

    public static function describe_native_ability( $input ): array {
        $input = is_array( $input ) ? $input : array();
        $name = sanitize_text_field( (string) ( $input['ability'] ?? '' ) );
        $ability = '' !== $name ? self::get_native_ability( $name ) : null;
        if ( ! $ability ) { return array( 'ok' => false, 'ability' => $name, 'reason' => 'ability_not_found' ); }
        return array( 'ok' => true ) + self::ability_to_array( $ability, $name );
    }

    public static function execute_native_ability( $input ) {
        $input = is_array( $input ) ? $input : array();
        $name = sanitize_text_field( (string) ( $input['ability'] ?? '' ) );
        if ( '' === $name || 'pr-studio/execute-native-ability' === $name ) { return new WP_Error( 'prstudio_ability_invalid', 'A non-recursive native ability name is required.' ); }
        $ability = self::get_native_ability( $name );
        if ( ! $ability || ! method_exists( $ability, 'execute' ) ) { return new WP_Error( 'prstudio_ability_not_found', 'The requested native WordPress ability is not registered.' ); }
        // WP_Ability::execute() performs input validation, permission_callback,
        // execution and output validation. RpSuite deliberately does not bypass
        // or replicate those checks.
        $result = $ability->execute( $input['input'] ?? null );
        if ( function_exists( 'is_wp_error' ) && is_wp_error( $result ) ) { return $result; }
        return array( 'ok' => true, 'ability' => $name, 'source' => 'wordpress_abilities_api', 'result' => $result );
    }
}
