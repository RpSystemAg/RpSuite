<?php
/**
 * RpSuite 2.0 complete installed-inventory registry.
 *
 * Closed-world truth is complete, but WordPress never materializes the full
 * 18+ MiB registry in a request. The resident boot manifest is small and exact
 * lookups load one bounded gzip shard. This keeps self-awareness complete while
 * respecting low-memory WordPress/WooCommerce installations.
 */
final class PRSTUDIO_UC_Complete_Runtime_Registry {
    public const SCHEMA_VERSION = 'rpsuite.complete-runtime-boot-map.v3';
    private const MANIFEST_MAX_BYTES = 262144;       // 256 KiB resident input.
    private const SHARD_MAX_BYTES = 524288;          // 512 KiB decompressed hard cap.
    private const SHARD_CACHE_MAX = 2;               // Request-local LRU only.

    private static ?array $boot = null;
    private static array $errors = array();
    private static bool $warmed = false;
    private static array $cache = array();
    private static array $cache_order = array();
    private static int $boot_memory_delta = 0;
    private static int $shard_peak_delta = 0;
    private static ?array $unified = null;
    private static ?array $browser_action_map = null;
    private static ?array $operation_contract_manifest = null;
    private static array $operation_contract_cache = array();

    private static function root(): string {
        return defined( 'PRSTUDIO_UC_DIR' ) ? (string) PRSTUDIO_UC_DIR : dirname( __DIR__ ) . DIRECTORY_SEPARATOR;
    }

    private static function contract_root(): string {
        return self::root() . 'contract' . DIRECTORY_SEPARATOR;
    }

    private static function safe_rel_path( string $rel ): ?string {
        $rel = str_replace( '\\', '/', trim( $rel ) );
        if ( '' === $rel || str_starts_with( $rel, '/' ) || false !== strpos( $rel, '../' ) || false !== strpos( $rel, "\0" ) ) { return null; }
        return self::contract_root() . str_replace( '/', DIRECTORY_SEPARATOR, $rel );
    }

    private static function decode_json_file( string $path, int $max_uncompressed ): ?array {
        if ( ! is_readable( $path ) ) { self::$errors[] = 'registry_file_unreadable:' . basename( $path ); return null; }
        $size = @filesize( $path );
        if ( false !== $size && $size > max( $max_uncompressed, self::SHARD_MAX_BYTES ) ) {
            self::$errors[] = 'registry_file_too_large:' . basename( $path ); return null;
        }
        $before = memory_get_usage( true );
        $raw = @file_get_contents( $path );
        if ( false === $raw ) { self::$errors[] = 'registry_file_read_failed:' . basename( $path ); return null; }
        if ( str_ends_with( $path, '.gz' ) ) {
            if ( ! function_exists( 'gzdecode' ) ) { self::$errors[] = 'gzip_unavailable:' . basename( $path ); return null; }
            $decoded = @gzdecode( $raw );
            unset( $raw );
            if ( false === $decoded ) { self::$errors[] = 'gzip_decode_failed:' . basename( $path ); return null; }
            if ( strlen( $decoded ) > $max_uncompressed ) { self::$errors[] = 'registry_shard_uncompressed_limit:' . basename( $path ); return null; }
            $raw = $decoded;
            unset( $decoded );
        } elseif ( strlen( $raw ) > $max_uncompressed ) {
            self::$errors[] = 'registry_json_limit:' . basename( $path ); return null;
        }
        try {
            $value = json_decode( $raw, true, 512, JSON_THROW_ON_ERROR );
        } catch ( Throwable $e ) {
            self::$errors[] = 'registry_json_invalid:' . basename( $path );
            return null;
        } finally {
            unset( $raw );
        }
        $delta = max( 0, memory_get_usage( true ) - $before );
        self::$shard_peak_delta = max( self::$shard_peak_delta, $delta );
        return is_array( $value ) ? $value : null;
    }

    private static function manifest(): ?array {
        $path = self::contract_root() . 'rpsuite-complete-runtime-boot-map.json';
        return self::decode_json_file( $path, self::MANIFEST_MAX_BYTES );
    }

    private static function fallback_boot(): array {
        // Startup remains available, as requested, but incompleteness is explicit.
        // No large legacy registry is decoded merely to make the status look green.
        self::$errors[] = 'complete_runtime_index_unavailable';
        return array(
            'schema_version'=>self::SCHEMA_VERSION,
            'suite_version'=>defined('PRSTUDIO_UC_VERSION') ? (string) PRSTUDIO_UC_VERSION : '2.0.0',
            'source_registry_hash'=>'', 'boot_map_hash'=>'',
            'boot_policy'=>array('startup_blocked_on_incomplete_index'=>false,'missing_entries_are_never_silent'=>true,'resident_manifest_only'=>true),
            'coverage'=>array('expected'=>array(),'indexed'=>array(),'missing'=>array(),'inventory_complete'=>false,'coverage_percent'=>0.0),
            'known_id_count'=>0,'index_object_count'=>0,'categories'=>array(),'locator'=>array('bucket_count'=>1,'count'=>0,'shards'=>array()),
            'catalogs'=>array(),'fallback_policies'=>array(),'federation'=>array(),'aliases'=>array(),
            'resource_policy'=>array('suite_incremental_soft_cap_bytes'=>16*1024*1024,'registry_boot_peak_cap_bytes'=>2*1024*1024,'registry_lookup_peak_cap_bytes'=>8*1024*1024,'registry_single_shard_uncompressed_cap_bytes'=>self::SHARD_MAX_BYTES,'runtime_shard_cache_entries'=>self::SHARD_CACHE_MAX,'never_raise_php_memory_limit'=>true),
        );
    }

    private static function validate_boot( array $boot ): array {
        $issues = array();
        if ( self::SCHEMA_VERSION !== (string) ( $boot['schema_version'] ?? '' ) ) { $issues[] = 'schema_version_mismatch'; }
        $build_info = self::decode_json_file( self::root() . 'BUILD-INFO.json', 65536 );
        $expected_runtime_version = is_array( $build_info ) ? trim( (string) ( $build_info['product_version'] ?? '' ) ) : '';
        if ( '' === $expected_runtime_version || $expected_runtime_version !== (string) ( $boot['suite_version'] ?? '' ) ) { $issues[] = 'suite_version_mismatch'; }
        $coverage = is_array( $boot['coverage'] ?? null ) ? (array) $boot['coverage'] : array();
        $expected = is_array( $coverage['expected'] ?? null ) ? (array) $coverage['expected'] : array();
        $indexed = is_array( $coverage['indexed'] ?? null ) ? (array) $coverage['indexed'] : array();
        if ( ! $expected || $expected !== $indexed ) { $issues[] = 'coverage_expected_indexed_mismatch'; }
        if ( empty( $coverage['inventory_complete'] ) || 100.0 !== (float) ( $coverage['coverage_percent'] ?? 0.0 ) ) { $issues[] = 'inventory_not_complete'; }
        $categories = is_array( $boot['categories'] ?? null ) ? (array) $boot['categories'] : array();
        foreach ( $expected as $kind => $count ) {
            $meta = is_array( $categories[ $kind ] ?? null ) ? (array) $categories[ $kind ] : array();
            if ( (int) $count !== (int) ( $meta['count'] ?? -1 ) ) { $issues[] = 'category_count_mismatch:' . (string) $kind; }
            if ( (int) ( $meta['max_route_shard_uncompressed_bytes'] ?? 0 ) > self::SHARD_MAX_BYTES ) { $issues[] = 'route_shard_budget:' . (string) $kind; }
            if ( (int) ( $meta['max_detail_shard_uncompressed_bytes'] ?? 0 ) > self::SHARD_MAX_BYTES ) { $issues[] = 'detail_shard_budget:' . (string) $kind; }
        }
        if ( empty( $boot['source_registry_hash'] ) || empty( $boot['boot_map_hash'] ) ) { $issues[] = 'registry_hash_missing'; }
        $policy = is_array( $boot['resource_policy'] ?? null ) ? (array) $boot['resource_policy'] : array();
        if ( empty( $policy['never_raise_php_memory_limit'] ) ) { $issues[] = 'memory_policy_missing'; }
        return array_values( array_unique( $issues ) );
    }

    public static function warm(): array {
        if ( self::$warmed ) { return self::status(); }
        self::$warmed = true;
        $before = memory_get_usage( true );
        $boot = self::manifest();
        if ( ! is_array( $boot ) ) { $boot = self::fallback_boot(); }
        foreach ( self::validate_boot( $boot ) as $issue ) { self::$errors[] = 'boot_map_validation:' . $issue; }
        self::$boot = $boot;
        self::$boot_memory_delta = max( 0, memory_get_usage( true ) - $before );
        $cap = (int) ( $boot['resource_policy']['registry_boot_peak_cap_bytes'] ?? 2*1024*1024 );
        if ( self::$boot_memory_delta > $cap ) { self::$errors[] = 'registry_boot_memory_budget_exceeded'; }
        return self::status();
    }

    private static function bucket( string $key, int $count, string $namespace ): string {
        $count = max( 1, $count );
        $raw = hash( 'sha256', $namespace . "\0" . $key, true );
        $u = unpack( 'Nvalue', substr( $raw, 0, 4 ) );
        $num = is_array( $u ) ? (int) ( $u['value'] ?? 0 ) : 0;
        if ( $num < 0 ) { $num += 4294967296; }
        return sprintf( '%02d', $num % $count );
    }

    /** Unified authority shards use fixed three-digit IDs (000..127). */
    private static function unified_bucket( string $key, int $count, string $namespace ): string {
        $count = max( 1, $count );
        $raw = hash( 'sha256', $namespace . "\0" . $key, true );
        $u = unpack( 'Nvalue', substr( $raw, 0, 4 ) );
        $num = is_array( $u ) ? (int) ( $u['value'] ?? 0 ) : 0;
        if ( $num < 0 ) { $num += 4294967296; }
        return sprintf( '%03d', $num % $count );
    }

    private static function cache_get( string $key ): ?array {
        if ( ! array_key_exists( $key, self::$cache ) ) { return null; }
        self::$cache_order = array_values( array_filter( self::$cache_order, static fn($v)=>$v !== $key ) );
        self::$cache_order[] = $key;
        return self::$cache[ $key ];
    }

    private static function cache_put( string $key, array $value ): array {
        self::$cache[ $key ] = $value;
        self::$cache_order = array_values( array_filter( self::$cache_order, static fn($v)=>$v !== $key ) );
        self::$cache_order[] = $key;
        while ( count( self::$cache_order ) > self::SHARD_CACHE_MAX ) {
            $drop = array_shift( self::$cache_order );
            if ( is_string( $drop ) ) { unset( self::$cache[ $drop ] ); }
        }
        return $value;
    }

    private static function load_meta_shard( array $meta ): ?array {
        $rel = (string) ( $meta['path'] ?? '' );
        $path = self::safe_rel_path( $rel );
        if ( null === $path ) { self::$errors[] = 'registry_shard_path_invalid'; return null; }
        $cache_key = (string) ( $meta['sha256'] ?? $rel );
        $cached = self::cache_get( $cache_key );
        if ( is_array( $cached ) ) { return $cached; }
        if ( ! is_readable( $path ) ) { self::$errors[] = 'registry_shard_missing:' . $rel; return null; }
        $compressed = (int) @filesize( $path );
        if ( ! empty( $meta['compressed_bytes'] ) && $compressed !== (int) $meta['compressed_bytes'] ) { self::$errors[] = 'registry_shard_size_mismatch:' . $rel; return null; }
        if ( ! empty( $meta['sha256'] ) && ! hash_equals( (string) $meta['sha256'], (string) @hash_file( 'sha256', $path ) ) ) { self::$errors[] = 'registry_shard_hash_mismatch:' . $rel; return null; }
        $max = min( self::SHARD_MAX_BYTES, max( 1, (int) ( $meta['uncompressed_bytes'] ?? self::SHARD_MAX_BYTES ) ) );
        $value = self::decode_json_file( $path, $max );
        return is_array( $value ) ? self::cache_put( $cache_key, $value ) : null;
    }

    // Historical registry files may remain until regeneration; never resolve or advertise native operations.
    private static function supported_kind( string $kind ): bool {
        return !in_array($kind,array('local_core_commands','local_core_services','mcp_tools_local_core'),true);
    }
    private static function supported_row( array $row ): bool {
        if (!self::supported_kind((string)($row['kind']??''))) return false;
        foreach (array('executor_lane','owner_runtime','preferred_executor','peer') as $field) {
            if (in_array((string)($row[$field]??''),array('local_core','local_agent','local_playwright'),true)) return false;
        }
        return true;
    }
    private static function category_meta( string $kind ): ?array {
        if (!self::supported_kind($kind)) return null;
        if ( ! self::$warmed ) { self::warm(); }
        $meta = self::$boot['categories'][ $kind ] ?? null;
        return is_array( $meta ) ? (array) $meta : null;
    }

    private static function category_shard( string $kind, string $id, string $plane ): ?array {
        $meta = self::category_meta( $kind );
        if ( ! is_array( $meta ) ) { return null; }
        $count = max( 1, (int) ( $meta['bucket_count'] ?? 1 ) );
        $bid = self::bucket( $id, $count, $kind );
        $group = 'detail' === $plane ? 'detail_shards' : 'route_shards';
        $shard_meta = $meta[ $group ][ $bid ] ?? null;
        return is_array( $shard_meta ) ? self::load_meta_shard( (array) $shard_meta ) : null;
    }

    public static function status(): array {
        if ( ! self::$warmed ) { self::warm(); }
        $coverage = is_array( self::$boot['coverage'] ?? null ) ? (array) self::$boot['coverage'] : array();
        $complete = ! empty( $coverage['inventory_complete'] ) && (array) ( $coverage['expected'] ?? array() ) === (array) ( $coverage['indexed'] ?? array() );
        return array(
            'schema_version'=>(string) ( self::$boot['schema_version'] ?? '' ),
            'suite_version'=>(string) ( self::$boot['suite_version'] ?? '' ),
            'inventory_complete'=>$complete && ! self::$errors,
            'coverage_percent'=>(float) ( $coverage['coverage_percent'] ?? 0.0 ),
            'expected'=>(array) ( $coverage['expected'] ?? array() ),
            'indexed'=>(array) ( $coverage['indexed'] ?? array() ),
            'missing'=>(array) ( $coverage['missing'] ?? array() ),
            'registry_hash'=>(string) ( self::$boot['source_registry_hash'] ?? '' ),
            'boot_map_hash'=>(string) ( self::$boot['boot_map_hash'] ?? '' ),
            'known_id_count'=>(int) ( self::$boot['known_id_count'] ?? 0 ),
            'index_object_count'=>(int) ( self::$boot['index_object_count'] ?? 0 ),
            'shard_file_count'=>(int) ( self::$boot['shard_file_count'] ?? 0 ),
            'degraded'=>! $complete || ! empty( self::$errors ),
            'errors'=>array_values( array_unique( self::$errors ) ),
            'startup_blocked'=>false,
            'runtime_availability_separate'=>true,
            'model_side_discovery_required'=>false,
            'resident_manifest_only'=>true,
            'full_registry_decode_in_wordpress_requests'=>false,
            'shard_cache_entries'=>count( self::$cache ),
            'boot_memory_delta_bytes'=>self::$boot_memory_delta,
            'shard_peak_delta_bytes'=>self::$shard_peak_delta,
            'resource_policy'=>(array) ( self::$boot['resource_policy'] ?? array() ),
            'federation_mode'=>(string) ( self::$boot['federation']['mode'] ?? '' ),
            'permanent_master'=>self::$boot['federation']['permanent_master'] ?? null,
            'knowledge_authority'=>self::unified_status(),
            'semantic_discovery_system'=>'unified-operation-index-v1',
            'legacy_parallel_registry_searches_enabled'=>false,
        );
    }

    public static function federation(): array {
        if ( ! self::$warmed ) { self::warm(); }
        $fed = is_array( self::$boot['federation'] ?? null ) ? (array) self::$boot['federation'] : array();
        foreach ((array)($fed['execution_lanes']??array()) as $lane=>$meta) {
            if (in_array($lane,array('local_core','local_agent','local_playwright'),true) || !self::supported_row((array)$meta)) unset($fed['execution_lanes'][$lane]);
        }
        return $fed;
    }

    private static function lane_peer( string $lane ): string {
        $fed = self::federation();
        $meta = $fed['execution_lanes'][ $lane ] ?? null;
        return is_array( $meta ) ? (string) ( $meta['peer'] ?? '' ) : '';
    }

    public static function execution_plan( string $kind, string $id, array $peer_health = array() ): array {
        $detail = self::detail( $kind, $id );
        if ( ! is_array( $detail ) ) {
            return array( 'known'=>! empty( self::resolve_known( $id ) ), 'available'=>false, 'kind'=>$kind, 'id'=>$id, 'execution_chain'=>array(), 'selected_lane'=>null, 'selected_peer'=>null, 'unavailable_reasons'=>array('object_not_present_in_requested_category') );
        }
        $health = array_intersect_key(array_merge(array('wordpress'=>true,'browser_extension'=>false),$peer_health),array('wordpress'=>true,'browser_extension'=>true));
        $chain = array_values( array_filter( array_map( 'strval', (array) ( $detail['execution_chain'] ?? array() ) ) ) );
        $selected_lane = null; $selected_peer = null; $reasons = array();
        foreach ( $chain as $lane ) {
            $peer = self::lane_peer( $lane );
            if (!in_array($peer,array('wordpress','browser_extension','federated'),true)) continue;
            $ok = 'federated' === $peer ? in_array( true, array_map( 'boolval', $health ), true ) : ! empty( $health[ $peer ] );
            if ( $ok && null === $selected_lane ) { $selected_lane = $lane; $selected_peer = $peer; break; }
            $reasons[] = 'peer_unavailable:' . ( $peer ?: 'unknown' );
        }
        return array(
            'known'=>true, 'available'=>null !== $selected_lane, 'kind'=>$kind, 'id'=>$id,
            'authority_domain'=>(string) ( $detail['authority_domain'] ?? '' ), 'execution_chain'=>$chain,
            'selected_lane'=>$selected_lane, 'selected_peer'=>$selected_peer,
            'unavailable_reasons'=>null === $selected_lane ? $reasons : array(),
            'selection_algorithm'=>'first_declared_healthy_lane_with_satisfied_preconditions', 'undeclared_lane_guessing'=>false,
        );
    }

    public static function has( string $kind, string $id ): bool {
        $id = trim( $id );
        if ( '' === $id ) { return false; }
        $shard = self::category_shard( $kind, $id, 'route' );
        return is_array( $shard ) && array_key_exists( $id, $shard );
    }

    public static function routing( string $kind, string $id ): array {
        $id = trim( $id );
        if ( '' === $id ) { return array(); }
        $meta = self::category_meta( $kind );
        if ( ! is_array( $meta ) ) { return array(); }
        $shard = self::category_shard( $kind, $id, 'route' );
        $values = is_array( $shard ) ? ( $shard[ $id ] ?? null ) : null;
        if ( ! is_array( $values ) ) { return array(); }
        $out = array();
        foreach ( (array) ( $meta['routing_fields'] ?? array() ) as $i => $field ) { $out[ (string) $field ] = $values[ $i ] ?? null; }
        return $out;
    }

    public static function resolve_known( string $id ): array {
        if ( ! self::$warmed ) { self::warm(); }
        $id = trim( $id ); if ( '' === $id ) { return array(); }
        $loc = is_array( self::$boot['locator'] ?? null ) ? (array) self::$boot['locator'] : array();
        $count = max( 1, (int) ( $loc['bucket_count'] ?? 1 ) );
        $bid = self::bucket( $id, $count, 'locator' );
        $meta = $loc['shards'][ $bid ] ?? null;
        $shard = is_array( $meta ) ? self::load_meta_shard( (array) $meta ) : null;
        $kinds = is_array( $shard ) && is_array( $shard[ $id ] ?? null ) ? (array) $shard[ $id ] : array();
        $out = array();
        foreach ( $kinds as $kind ) {
            if (!self::supported_kind((string)$kind)) continue;
            $out[] = array( 'id'=>$id, 'kind'=>(string)$kind, 'routing'=>self::routing( (string)$kind, $id ), 'detail_locator'=>(string)$kind . ':' . $id );
        }
        return $out;
    }

    public static function detail( string $kind, string $id ): ?array {
        if ( ! self::has( $kind, $id ) ) { return null; }
        $shard = self::category_shard( $kind, $id, 'detail' );
        $row = is_array( $shard ) ? ( $shard[ $id ] ?? null ) : null;
        return is_array( $row ) ? (array) $row : null;
    }

    public static function catalog( string $catalog, string $hash ): mixed {
        if ( ! self::$warmed ) { self::warm(); }
        $meta = self::$boot['catalogs'][ $catalog ] ?? null;
        if ( ! is_array( $meta ) || '' === $hash ) { return null; }
        $count = max( 1, (int) ( $meta['bucket_count'] ?? 1 ) );
        $bid = self::bucket( $hash, $count, $catalog );
        $shard_meta = $meta['shards'][ $bid ] ?? null;
        $shard = is_array( $shard_meta ) ? self::load_meta_shard( (array) $shard_meta ) : null;
        return is_array( $shard ) && array_key_exists( $hash, $shard ) ? $shard[ $hash ] : null;
    }

    public static function detail_expanded( string $kind, string $id ): ?array {
        $row = self::detail( $kind, $id );
        if ( ! is_array( $row ) ) { return null; }
        $map = array(
            'input_schema_ref'=>'schema_catalog','output_schema_ref'=>'schema_catalog','permissions_ref'=>'permission_catalog',
            'preconditions_ref'=>'precondition_catalog','dependencies_ref'=>'dependency_catalog',
        );
        foreach ( $map as $ref_key => $catalog ) {
            $ref = (string) ( $row[ $ref_key ] ?? '' );
            if ( '' !== $ref ) { $row[ substr( $ref_key, 0, -4 ) ] = self::catalog( $catalog, $ref ); }
        }
        return $row;
    }


    /**
     * Generated replica of the one local static authority. This manifest is the
     * only semantic discovery index consulted by WordPress. Legacy capability,
     * workflow, skill and Ability registries remain install artefacts and
     * diagnostics, never parallel routing authorities.
     */
    private static function unified_manifest(): ?array {
        if ( null !== self::$unified ) { return self::$unified; }
        $path = self::contract_root() . 'unified-operation-index-v1' . DIRECTORY_SEPARATOR . 'manifest.json';
        $value = self::decode_json_file( $path, self::MANIFEST_MAX_BYTES );
        if ( ! is_array( $value ) || 'rpsuite.unified-operation-index.v1' !== (string) ( $value['schema_version'] ?? '' ) ) {
            self::$errors[] = 'unified_operation_index_unavailable';
            self::$unified = array();
            return null;
        }
        self::$unified = $value;
        return $value;
    }

    private static function unified_shard( string $plane, string $bucket ): ?array {
        $manifest = self::unified_manifest();
        if ( ! is_array( $manifest ) ) { return null; }
        $groups = array('tokens'=>'token_index','exact'=>'exact_index','objects'=>'object_store');
        $group = (string) ( $groups[ $plane ] ?? 'object_store' );
        $meta = $manifest[ $group ]['shards'][ $bucket ] ?? null;
        if ( ! is_array( $meta ) ) { return null; }
        $meta['path'] = 'unified-operation-index-v1/' . ltrim( (string) ( $meta['path'] ?? '' ), '/' );
        return self::load_meta_shard( $meta );
    }

    private static function unified_exact_key( string $query ): string {
        $query = trim( $query );
        if ( '' === $query ) { return ''; }
        if ( function_exists( 'remove_accents' ) ) { $query = remove_accents( $query ); }
        $query = function_exists( 'mb_strtolower' ) ? mb_strtolower( $query, 'UTF-8' ) : strtolower( $query );
        $query = preg_replace( '/\s+/u', ' ', $query );
        return substr( trim( (string) $query ), 0, 240 );
    }

    private static function unified_query_tokens( string $query ): array {
        $query = trim( $query );
        if ( '' === $query ) { return array(); }
        if ( function_exists( 'remove_accents' ) ) { $query = remove_accents( $query ); }
        $query = function_exists( 'mb_strtolower' ) ? mb_strtolower( $query, 'UTF-8' ) : strtolower( $query );
        $parts = preg_split( '/[^\\p{L}\\p{N}]+/u', $query );
        $stop = array_fill_keys( array('a','ad','al','allo','ai','agli','all','alla','alle','anche','che','chi','con','da','dal','dallo','dai','dagli','dall','dalla','dalle','de','del','dello','dei','degli','dell','della','delle','di','e','ed','essere','for','from','gli','i','il','in','la','le','lo','ma','of','on','o','or','per','su','sul','sulla','the','to','tra','un','una','uno','and','into','by','as','is','are','be','this','that','site','website','system','execution','objective','operating','outcome','wave','business','agency','current','after','before','then','later'), true );
        $out = array();
        foreach ( (array) $parts as $part ) {
            $part = trim( (string) $part );
            if ( strlen( $part ) < 2 || preg_match( '/\A[0-9]+\z/', $part ) || isset( $stop[ $part ] ) ) { continue; }
            $out[ $part ] = true;
            if ( count( $out ) >= 16 ) { break; }
        }
        return array_keys( $out );
    }

    /**
     * Single resident semantic resolver over every installed knowledge class.
     * One call can return executable operations, workflows and advisory skills;
     * callers decide by role, so a skill can never become an executor merely by
     * scoring highly. Runtime availability is explicitly separate from knowledge.
     */
    public static function search_unified( string $query, array $options = array() ): array {
        $manifest = self::unified_manifest();
        if ( ! is_array( $manifest ) ) { return array('items'=>array(),'grouped'=>array(),'query'=>$query,'tokens'=>array(),'authority'=>'unavailable'); }
        $tokens = self::unified_query_tokens( $query );
        if ( ! $tokens ) { return array('items'=>array(),'grouped'=>array(),'query'=>$query,'tokens'=>array(),'authority'=>'canonical_resident_registry'); }
        $kind_filter = array_values( array_filter( array_map( 'strval', (array) ( $options['kinds'] ?? array() ) ) ) );
        $role_filter = array_values( array_filter( array_map( 'strval', (array) ( $options['roles'] ?? array() ) ) ) );
        $allowed_kinds = $kind_filter ? array_fill_keys( $kind_filter, true ) : array();
        $scores = array(); $matches = array(); $specific_matches = array(); $exact_matches = array();
        // Exact IDs, actions, routes and aliases are resolved before semantic
        // postings. This makes exact_id_before_semantic_search an executable
        // invariant rather than documentation only.
        $exact_key = self::unified_exact_key( $query );
        $exact_meta = (array) ( $manifest['exact_index'] ?? array() );
        if ( '' !== $exact_key && ! empty( $exact_meta['shards'] ) ) {
            $exact_bucket_count = max( 1, (int) ( $exact_meta['bucket_count'] ?? 1 ) );
            $exact_bid = self::unified_bucket( $exact_key, $exact_bucket_count, (string) ( $exact_meta['namespace'] ?? 'unified-exact' ) );
            $exact_shard = self::unified_shard( 'exact', $exact_bid );
            foreach ( (array) ( is_array( $exact_shard ) ? ( $exact_shard[ $exact_key ] ?? array() ) : array() ) as $ref ) {
                $ref = (string) $ref; $sep = strpos( $ref, '|' ); $kind = false === $sep ? '' : substr( $ref, 0, $sep );
                if (!self::supported_kind($kind) || ($allowed_kinds && !isset($allowed_kinds[$kind]))) continue;
                $scores[ $ref ] = max( (int) ( $scores[ $ref ] ?? 0 ), 1000000 );
                $matches[ $ref ] = max( 1, (int) ( $matches[ $ref ] ?? 0 ) );
                $exact_matches[ $ref ] = true;
            }
        }
        $token_meta = (array) ( $manifest['token_index'] ?? array() );
        $bucket_count = max( 1, (int) ( $token_meta['bucket_count'] ?? 1 ) );
        $per_token = max( 16, min( 512, (int) ( $options['per_token_limit'] ?? 256 ) ) );
        foreach ( $tokens as $token ) {
            $bid = self::unified_bucket( $token, $bucket_count, (string) ( $token_meta['namespace'] ?? 'unified-token' ) );
            $shard = self::unified_shard( 'tokens', $bid );
            $posting = is_array( $shard ) ? (array) ( $shard[ $token ] ?? array() ) : array();
            $position = 0;
            // A one-token match is allowed only when that token is selective in
            // the installed authority. This preserves concrete nouns such as
            // screenshot while rejecting broad words such as css as sole proof.
            $specific_posting_limit = min( 256, max( 32, (int) ceil( (int) ( $manifest['object_count'] ?? 0 ) * 0.01 ) ) );
            $token_is_specific = count( $posting ) <= $specific_posting_limit;
            foreach ( $posting as $ref ) {
                if ( $position++ >= $per_token ) { break; }
                $ref = (string) $ref;
                $sep = strpos( $ref, '|' );
                $kind = false === $sep ? '' : substr( $ref, 0, $sep );
                if (!self::supported_kind($kind) || ($allowed_kinds && !isset($allowed_kinds[$kind]))) continue;
                $scores[ $ref ] = (int) ( $scores[ $ref ] ?? 0 ) + 100 + max( 0, 30 - intdiv( $position, 8 ) );
                $matches[ $ref ] = (int) ( $matches[ $ref ] ?? 0 ) + 1;
                if ( $token_is_specific ) { $specific_matches[ $ref ] = (int) ( $specific_matches[ $ref ] ?? 0 ) + 1; }
            }
        }
        if ( ! $scores ) { return array('items'=>array(),'grouped'=>array(),'query'=>$query,'tokens'=>$tokens,'authority'=>'canonical_resident_registry'); }
        arsort( $scores, SORT_NUMERIC );
        $per_kind_limit = max( 1, min( 12, (int) ( $options['per_kind_limit'] ?? 5 ) ) );
        $hydrate_limit = max( 12, min( 96, (int) ( $options['hydrate_limit'] ?? 64 ) ) );
        $selected = array(); $kind_counts = array();
        foreach ( array_keys( $scores ) as $ref ) {
            $kind = strstr( (string) $ref, '|', true );
            if ( false === $kind ) { $kind = ''; }
            if ( (int) ( $kind_counts[ $kind ] ?? 0 ) >= $per_kind_limit ) { continue; }
            $selected[] = (string) $ref; $kind_counts[ $kind ] = (int) ( $kind_counts[ $kind ] ?? 0 ) + 1;
            if ( count( $selected ) >= $hydrate_limit ) { break; }
        }
        $object_meta = (array) ( $manifest['object_store'] ?? array() );
        $object_bucket_count = max( 1, (int) ( $object_meta['bucket_count'] ?? 1 ) );
        $namespace = (string) ( $object_meta['namespace'] ?? 'unified-object' );
        $by_bucket = array();
        foreach ( $selected as $ref ) { $by_bucket[ self::unified_bucket( $ref, $object_bucket_count, $namespace ) ][] = $ref; }
        $items = array();
        foreach ( $by_bucket as $bid => $refs ) {
            $shard = self::unified_shard( 'objects', (string) $bid );
            if ( ! is_array( $shard ) ) { continue; }
            foreach ( $refs as $ref ) {
                $row = $shard[ $ref ] ?? null;
                if ( ! is_array( $row ) || !self::supported_row($row) ) { continue; }
                if ( $role_filter && ! in_array( (string) ( $row['role'] ?? '' ), $role_filter, true ) ) { continue; }
                $matched=(int)($matches[$ref]??0);
                $specific_matched=(int)($specific_matches[$ref]??0);
                // For articulated objectives, a single *generic* shared token is
                // insufficient evidence. One selective token (for example
                // screenshot) is still meaningful; exact IDs/aliases are exempt.
                if(count($tokens)>=4 && $matched<2 && $specific_matched<1 && empty($exact_matches[$ref])){continue;}
                $row['score'] = (int) ( $scores[ $ref ] ?? 0 ) + (int) ( $row['priority'] ?? 0 );
                $row['matched_tokens'] = $matched;
$row['matched_specific_concepts']=$specific_matched;
                $row['query_concept_count']=count($tokens);
                $row['coverage']=count($tokens)?round($matched/count($tokens),4):0.0;
                unset( $row['priority'] );
                $items[] = $row;
            }
        }
        usort( $items, static function( $a, $b ) {
            $score = (int) ( $b['score'] ?? 0 ) <=> (int) ( $a['score'] ?? 0 );
            return 0 !== $score ? $score : strcmp( (string) ( $a['id'] ?? '' ), (string) ( $b['id'] ?? '' ) );
        } );
        // Group before applying the global item limit. Callers that need a
        // particular knowledge class (operations/workflows/skills/availability)
        // therefore receive its bounded top candidates even when execute-class
        // objects have much higher base priority.
        $grouped = array();
        foreach ( $items as $item ) { $grouped[ (string) ( $item['kind'] ?? 'unknown' ) ][] = $item; }
        $limit = max( 1, min( 50, (int) ( $options['limit'] ?? 20 ) ) );
        $items = array_slice( $items, 0, $limit );
        return array(
            'items'=>$items,'grouped'=>$grouped,'query'=>$query,'tokens'=>$tokens,
            'authority'=>'canonical_resident_registry','index_hash'=>(string) ( $manifest['index_hash'] ?? '' ),
            'object_count'=>(int) ( $manifest['object_count'] ?? 0 ),'semantic_searches'=>1,
            'exact_matches'=>count($exact_matches),
        );
    }

    /** Resolve an exact ID/action/route/alias inside the same Unified Authority. */
    public static function unified_resolve_exact( string $identifier, array $kinds = array() ): array {
        $manifest = self::unified_manifest();
        $exact_key = self::unified_exact_key( $identifier );
        if ( ! is_array( $manifest ) || '' === $exact_key ) { return array('found'=>false,'item'=>array(),'resolver'=>'unified-operation-index-v1'); }
        $meta = (array) ( $manifest['exact_index'] ?? array() );
        $count = max( 1, (int) ( $meta['bucket_count'] ?? 1 ) );
        $bid = self::unified_bucket( $exact_key, $count, (string) ( $meta['namespace'] ?? 'unified-exact' ) );
        $shard = self::unified_shard( 'exact', $bid );
        $refs = (array) ( is_array($shard) ? ( $shard[ $exact_key ] ?? array() ) : array() );
        $allowed = $kinds ? array_fill_keys( array_map('strval',$kinds), true ) : array();
        foreach ( $refs as $ref ) {
            $ref=(string)$ref; $sep=strpos($ref,'|'); if(false===$sep)continue;
            $kind=substr($ref,0,$sep); $id=substr($ref,$sep+1);
            if(!self::supported_kind($kind) || ($allowed && !isset($allowed[$kind])))continue;
            $row=self::unified_object($kind,$id);
            if($row)return array('found'=>true,'item'=>$row,'match'=>'exact_or_alias','resolver'=>'unified-operation-index-v1','search_systems_used'=>1);
        }
        return array('found'=>false,'item'=>array(),'resolver'=>'unified-operation-index-v1','search_systems_used'=>1);
    }

    private static function operation_contract_manifest(): array {
        if ( is_array(self::$operation_contract_manifest) ) return self::$operation_contract_manifest;
        $path=self::contract_root().'operation-contracts-v1'.DIRECTORY_SEPARATOR.'manifest.json';
        $m=self::decode_json_file($path,self::MANIFEST_MAX_BYTES);
        self::$operation_contract_manifest=is_array($m)?$m:array();
        return self::$operation_contract_manifest;
    }

    private static function operation_contract_shard( string $contract_key ): array {
        $m=self::operation_contract_manifest(); if(!$m)return array();
        $count=max(1,(int)($m['bucket_count']??512));
        $unsigned=(int)sprintf('%u',crc32('doc'."\0".$contract_key));
        $bucket=sprintf('%02d',$unsigned%$count);
        if(isset(self::$operation_contract_cache[$bucket]))return self::$operation_contract_cache[$bucket];
        $meta=(array)($m['doc_shards'][$bucket]??array());
        $rel=(string)($meta['path']??('docs/'.$bucket.'.json.gz'));
        $path=self::contract_root().'operation-contracts-v1'.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$rel);
        $max=max(self::SHARD_MAX_BYTES,(int)($meta['uncompressed_bytes']??0)+1024);
        $row=self::decode_json_file($path,$max);
        if(count(self::$operation_contract_cache)>=2)array_shift(self::$operation_contract_cache);
        self::$operation_contract_cache[$bucket]=is_array($row)?$row:array();
        return self::$operation_contract_cache[$bucket];
    }

    public static function operation_contract_for_item( array $item ): array {
        if(!self::supported_row($item))return array('found'=>false,'contract'=>null,'resolver'=>'unified-operation-index-v1');
        $ref=(string)($item['operation_contract_ref']??'');
        if(preg_match('/^(?:local_core_command:|local_core_service:|mcp_tool:local_core:)/D',$ref))return array('found'=>false,'contract'=>null,'resolver'=>'unified-operation-index-v1');
        if(''===$ref){
            $kind=(string)($item['kind']??'');
            $map=array('commands'=>'command','capabilities'=>'capability','wordpress_woocommerce_operations'=>'wordpress_operation','browser_actions'=>'browser_action','browser_action_shadow'=>'browser_action','routes'=>'route');
            if('mcp_tools_wordpress'===$kind && !empty($item['id']))$ref='mcp_tool:wordpress:'.(string)$item['id'];
            else { $ck=(string)($map[$kind]??''); if($ck&& !empty($item['id']))$ref=$ck.':'.(string)$item['id']; }
        }
        if(''===$ref)return array('found'=>false,'contract'=>null,'resolver'=>'unified-operation-index-v1');
        $shard=self::operation_contract_shard($ref); $contract=$shard[$ref]??null;
        return array('found'=>is_array($contract),'contract'=>is_array($contract)?$contract:null,'ref'=>$ref,'resolver'=>'unified-operation-index-v1','search_systems_used'=>1);
    }

    public static function operation_contract_exact( string $identifier, array $kinds = array() ): array {
        $resolved=self::unified_resolve_exact($identifier,$kinds);
        $item=(array)($resolved['item']??array());
        if(!$item)return array('found'=>false,'item'=>array(),'contract'=>null,'resolver'=>'unified-operation-index-v1');
        $contract=self::operation_contract_for_item($item);
        return array('found'=>!empty($contract['found']),'item'=>$item,'contract'=>$contract['contract']??null,'match'=>$resolved['match']??'','resolver'=>'unified-operation-index-v1','search_systems_used'=>1);
    }

    /** Direct exact lookup in the generated unified object store. */
    public static function unified_object( string $kind, string $id ): array {
        if (!self::supported_kind($kind)) return array();
        $manifest = self::unified_manifest();
        if ( ! is_array( $manifest ) || '' === $kind || '' === $id ) { return array(); }
        $ref = $kind . '|' . $id;
        $meta = (array) ( $manifest['object_store'] ?? array() );
        $count = max( 1, (int) ( $meta['bucket_count'] ?? 1 ) );
        $bid = self::unified_bucket( $ref, $count, (string) ( $meta['namespace'] ?? 'unified-object' ) );
        $shard = self::unified_shard( 'objects', $bid );
        $row = is_array( $shard ) ? ( $shard[ $ref ] ?? null ) : null;
        return is_array($row) && self::supported_row($row) ? $row : array();
    }

    public static function unified_status(): array {
        $manifest = self::unified_manifest();
        if ( ! is_array( $manifest ) ) { return array('available'=>false,'authority_mode'=>'unavailable'); }
        return array(
            'available'=>true,'schema_version'=>(string)($manifest['schema_version']??''),
            'authority_mode'=>(string)($manifest['authority']['mode']??'canonical_resident_registry'),
            'authority_folder'=>(string)($manifest['authority']['folder']??'RpSuite/RpConnectorSystem:contract'),
            'index_hash'=>(string)($manifest['index_hash']??''),'object_count'=>(int)($manifest['object_count']??0),
            'token_count'=>(int)($manifest['token_count']??0),'counts'=>(array)($manifest['counts']??array()),
            'exact_key_count'=>(int)($manifest['exact_index']['key_count']??0),'role_policy'=>(array)($manifest['role_policy']??array()),
            'orchestrator_contract'=>(array)($manifest['orchestrator_contract']??array()),'selection_policy'=>(array)($manifest['selection_policy']??array()),
            'peer_registries'=>(string)($manifest['authority']['peer_registries']??'derived_non_authoritative'),
            'dynamic_availability_is_not_knowledge'=>!empty($manifest['authority']['dynamic_availability_is_not_knowledge']),
        );
    }

    /** Resolve a registry alias to the Browser protocol's canonical action. */
    public static function browser_action_resolution( string $id ): array {
        if ( null === self::$browser_action_map ) {
            $path = self::contract_root() . 'browser-action-canonical-map.json';
            $loaded = self::decode_json_file( $path, self::MANIFEST_MAX_BYTES );
            self::$browser_action_map = is_array( $loaded ) ? (array) ( $loaded['actions'] ?? array() ) : array();
        }
        $row = self::$browser_action_map[ $id ] ?? null;
        if ( ! is_array( $row ) ) {
            $detail = self::detail( 'browser_actions', $id );
            if ( ! is_array( $detail ) ) { return array(); }
            return array('canonical_action'=>(string)($detail['action']??$id),'protocol_executable'=>false,'resolution'=>'runtime_detail_unverified');
        }
        return $row;
    }

    public static function availability(): array {
        return array(
            'wordpress'=>true,
            'woocommerce'=>class_exists( 'WooCommerce' ) || function_exists( 'WC' ),
            'browser'=>'dynamic_pairing_state',
        );
    }
}
