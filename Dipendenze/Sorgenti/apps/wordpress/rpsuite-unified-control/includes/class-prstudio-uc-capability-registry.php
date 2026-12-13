<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }
require_once __DIR__ . '/class-prstudio-uc-action-lexicon.php';
require_once __DIR__ . '/class-prstudio-uc-indexed-records.php';
/** Central, bounded discovery layer over native 4.0 capabilities and the mapped 2.0 catalog. */
final class PRSTUDIO_UC_Capability_Registry {
    public const VERSION = '2.0.0';
    private const DEFAULT_LIMIT = 12;
    private const MAX_LIMIT = 25;
    private static ?array $cache = null;
    private static ?array $search_index = null;
    private static ?array $compact_document = null;
    private static ?array $legacy_direct_contracts = null;
    private static ?array $enterprise_contracts = null;
    private static ?array $lookup_offsets = null;

    private static function path(): string {
        return ( defined( 'PRSTUDIO_UC_DIR' ) ? PRSTUDIO_UC_DIR : dirname( __DIR__ ) . '/' ) . 'capabilities/capability-registry.json';
    }
    private static function compact_path(): string {
        return ( defined( 'PRSTUDIO_UC_DIR' ) ? PRSTUDIO_UC_DIR : dirname( __DIR__ ) . '/' ) . 'capabilities/capability-search-index.json';
    }
    private static function overlay_path(): string {
        return ( defined( 'PRSTUDIO_UC_DIR' ) ? PRSTUDIO_UC_DIR : dirname( __DIR__ ) . '/' ) . 'capabilities/agency-capabilities.json';
    }
    private static function enterprise_contract_path(): string {
        return ( defined( 'PRSTUDIO_UC_DIR' ) ? PRSTUDIO_UC_DIR : dirname( __DIR__ ) . '/' ) . 'capabilities/enterprise-capability-contracts.json';
    }
    private static function overlay(): array {
        $raw=is_readable(self::overlay_path())?(string)file_get_contents(self::overlay_path()):'';
        $decoded=''!==$raw?json_decode($raw,true):array();
        return is_array($decoded)?array_values((array)($decoded['capabilities']??array())):array();
    }
    /** Capability-specific semantic contract migrations keyed by canonical capability id. */
    private static function enterprise_contracts(): array {
        if ( is_array( self::$enterprise_contracts ) ) { return self::$enterprise_contracts; }
        $raw=is_readable(self::enterprise_contract_path())?(string)file_get_contents(self::enterprise_contract_path()):'';
        $decoded=''!==$raw?json_decode($raw,true):array();
        if(!is_array($decoded)){self::$enterprise_contracts=array();return self::$enterprise_contracts;}
        $dialect=(string)($decoded['json_schema_dialect']??'');$out=array();
        foreach((array)($decoded['contracts']??array()) as $id=>$contract){
            if(!is_array($contract))continue;
            $contract['json_schema_dialect']=$dialect;$out[strtolower((string)$id)]=$contract;
        }
        self::$enterprise_contracts=$out;
        return self::$enterprise_contracts;
    }
    /** Canonical runtime annotations for the old direct-tool compatibility set. */
    private static function legacy_direct_contracts(): array {
        if ( is_array( self::$legacy_direct_contracts ) ) { return self::$legacy_direct_contracts; }
        $map = array();
        if ( class_exists( 'WPAIB_MCP' ) ) {
            try {
                $tools = is_callable( array( 'WPAIB_MCP', 'all_tools' ) ) ? WPAIB_MCP::all_tools() : WPAIB_MCP::tools();
            } catch ( Throwable $ignored ) {
                try { $tools = WPAIB_MCP::tools(); } catch ( Throwable $also_ignored ) { $tools = array(); }
            }
            try {
                foreach ( (array) $tools as $tool ) {
                    if ( ! is_array( $tool ) || empty( $tool['name'] ) ) { continue; }
                    $annotations = is_array( $tool['annotations'] ?? null ) ? $tool['annotations'] : array();
                    $map[ (string) $tool['name'] ] = array(
                        'read_only'  => (bool) ( $annotations['readOnlyHint'] ?? false ),
                        'destructive'=> (bool) ( $annotations['destructiveHint'] ?? false ),
                        'idempotent' => (bool) ( $annotations['idempotentHint'] ?? false ),
                        'open_world'=> (bool) ( $annotations['openWorldHint'] ?? false ),
                        'input_schema'=> is_array( $tool['inputSchema'] ?? null ) ? $tool['inputSchema'] : array( 'type'=>'object', 'additionalProperties'=>true ),
                        'output_schema'=> is_array( $tool['outputSchema'] ?? null ) ? $tool['outputSchema'] : array( 'type'=>'object', 'additionalProperties'=>true ),
                    );
                }
            } catch ( Throwable $ignored ) {
                // Missing callable mappings return a typed technical execution error below.
            }
        }
        self::$legacy_direct_contracts = $map;
        return $map;
    }
    /**
     * Correct generated compatibility metadata at the runtime authority.
     * Generated JSON remains an index; executable WPAIB_MCP annotations are the
     * source of truth for auth, lane and risk decisions.
     */
    private static function normalize_capability( array $cap ): array {
        $source = is_array( $cap['source'] ?? null ) ? $cap['source'] : array();
        if ( 'legacy_direct_tool' === (string) ( $source['kind'] ?? '' ) ) {
            $tool_name = (string) ( $source['tool_name'] ?? '' );
            $contract = null;
            if ( is_callable( array('WPAIB_MCP','base_tool_definition') ) ) {
                $base = WPAIB_MCP::base_tool_definition( $tool_name );
                if ( is_array( $base ) ) {
                    $annotations = (array) ( $base['annotations'] ?? array() );
                    $contract = array(
                        'read_only'=>(bool)($annotations['readOnlyHint']??false),
                        'destructive'=>(bool)($annotations['destructiveHint']??false),
                        'idempotent'=>(bool)($annotations['idempotentHint']??false),
                        'open_world'=>(bool)($annotations['openWorldHint']??false),
                        'input_schema'=>is_array($base['inputSchema']??null)?$base['inputSchema']:array('type'=>'object','additionalProperties'=>true),
                        'output_schema'=>is_array($base['outputSchema']??null)?$base['outputSchema']:array('type'=>'object','additionalProperties'=>true),
                    );
                }
            }
            if ( null === $contract ) { $contract = self::legacy_direct_contracts()[ $tool_name ] ?? null; }
            if ( is_array( $contract ) ) {
                $cap['read_only'] = $contract['read_only'];
                $cap['destructive'] = $contract['destructive'];
                $cap['idempotent'] = $contract['idempotent'];
                $cap['open_world'] = $contract['open_world'];
                $cap['risk_level'] = $contract['read_only'] ? 'low' : ( $contract['destructive'] ? 'critical' : 'medium' );
                $cap['write'] = ! $contract['read_only'];
                $cap['concurrency_policy'] = $contract['read_only'] ? 'parallel_read' : 'exclusive_resource';
                $cap['input_schema'] = $contract['input_schema'];
                $cap['output_schema'] = $contract['output_schema'];
            } else {
                // Unknown compatibility mappings must never inherit a stale
                // read-only green light.
                $cap['read_only'] = false;
                $cap['risk_level'] = 'high';
                $cap['write'] = true;
                $cap['concurrency_policy'] = 'exclusive_resource';
            }
        }

        if ( 'legacy_action' === (string) ( $source['kind'] ?? '' ) && class_exists( 'PRSTUDIO_Agency' ) ) {
            try {
                $contract = PRSTUDIO_Agency::control_action_by_route(
                    (string) ( $source['route'] ?? '' ),
                    (string) ( $source['action'] ?? '' )
                );
            } catch ( Throwable $ignored ) {
                $contract = null;
            }
            if ( is_array( $contract ) ) {
                $read_only = ! empty( $contract['read_only'] );
                $destructive = ! empty( $contract['destructive'] );
                $risk = strtolower( (string) ( $contract['risk'] ?? '' ) );
                if ( ! in_array( $risk, array( 'low', 'medium', 'high', 'critical' ), true ) ) {
                    $risk = $read_only ? 'low' : ( $destructive ? 'critical' : 'medium' );
                }
                $cap['read_only'] = $read_only;
                $cap['risk_level'] = $risk;
                $cap['destructive'] = $destructive;
                $cap['idempotent'] = ! empty( $contract['idempotent'] );
                // PRSTUDIO_Agency advertises these actions as open-world: an
                // action may call WordPress/provider/browser executors beyond
                // the local catalog even when a particular invocation does not.
                $cap['open_world'] = true;
                $cap['write'] = ! $read_only;
                $cap['concurrency_policy'] = $read_only ? 'parallel_read' : 'exclusive_resource';
                if ( is_array( $contract['input_schema'] ?? null ) ) { $cap['input_schema'] = $contract['input_schema']; }
                if ( is_array( $contract['output_schema'] ?? null ) ) { $cap['output_schema'] = $contract['output_schema']; }
            }
        }
        $id = strtolower( (string) ( $cap['id'] ?? '' ) );
        // Navigation changes the owned browser session and follows the
        // interactive route's admission and replay rules.
        if ( 'browser.navigate' === $id ) {
            $cap['read_only'] = false;
            $cap['write'] = true;
            $cap['idempotent'] = false;
            $cap['risk_level'] = 'medium';
            $cap['concurrency_policy'] = 'exclusive_resource';
        }
        $enterprise = self::enterprise_contracts()[ $id ] ?? null;
        if ( is_array( $enterprise ) ) {
            foreach ( array( 'description', 'input_schema', 'output_schema' ) as $field ) {
                if ( array_key_exists( $field, $enterprise ) ) { $cap[ $field ] = $enterprise[ $field ]; }
            }
            $cap['enterprise_contract_version'] = (string) ( $enterprise['contract_version'] ?? '' );
            $cap['json_schema_dialect'] = (string) ( $enterprise['json_schema_dialect'] ?? '' );
            $cap['error_contract'] = array_values( array_filter( (array) ( $enterprise['error_contract'] ?? array() ), 'is_array' ) );
            $cap['tool_annotations'] = is_array( $enterprise['annotations'] ?? null ) ? $enterprise['annotations'] : array();
        }
        if ( ! array_key_exists( 'open_world', $cap ) ) {
            $preferred = strtolower( (string) ( $cap['preferred_executor'] ?? '' ) );
            $cap['open_world'] = ! empty( $cap['browser_required'] )
                || ! empty( $cap['gsc_required'] )
                || in_array( $preferred, array( 'browser', 'external' ), true );
        }
        $cap['input_schema'] = self::schema_for_transport(
            array_key_exists( 'input_schema', $cap ) ? $cap['input_schema'] : array( 'type'=>'object', 'additionalProperties'=>true )
        );
        $cap['output_schema'] = self::schema_for_transport(
            array_key_exists( 'output_schema', $cap ) ? $cap['output_schema'] : array( 'type'=>'object', 'additionalProperties'=>true )
        );
        if ( class_exists( 'PRSTUDIO_UC_Execution_Router' ) ) { $cap = PRSTUDIO_UC_Execution_Router::annotate_capability( $cap ); }
        return $cap;
    }

    /**
     * Preserve JSON Schema objects/booleans across PHP's array/object boundary.
     *
     * json_decode(..., true) turns an empty schema object (`{}` = accept any
     * value) into an empty PHP array. Serializing that value again would emit
     * `[]`, which is not a JSON Schema. Capability contracts travel through MCP
     * as data, so schema positions must be restored to objects before encoding.
     *
     * @return array<string,mixed>|stdClass|bool
     */
    private static function schema_for_transport( $schema ) {
        if ( is_bool( $schema ) ) { return $schema; }
        if ( ! is_array( $schema ) ) { return new stdClass(); }
        return self::schema_node_for_transport( $schema, true );
    }

    private static function schema_node_for_transport( $node, bool $schema_position ) {
        if ( ! is_array( $node ) ) { return $node; }
        if ( $schema_position && array() === $node ) { return new stdClass(); }

        $schema_maps = array( 'properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas' );
        $schema_values = array( 'items', 'contains', 'additionalProperties', 'unevaluatedProperties', 'propertyNames', 'not', 'if', 'then', 'else' );
        $schema_lists = array( 'allOf', 'anyOf', 'oneOf', 'prefixItems' );
        $out = array();
        foreach ( $node as $key => $value ) {
            if ( in_array( $key, $schema_maps, true ) && is_array( $value ) ) {
                if ( array() === $value ) { $out[ $key ] = new stdClass(); continue; }
                $map = array();
                foreach ( $value as $name => $child ) { $map[ $name ] = self::schema_node_for_transport( $child, true ); }
                $out[ $key ] = $map;
                continue;
            }
            if ( in_array( $key, $schema_values, true ) && is_array( $value ) ) {
                $out[ $key ] = self::schema_node_for_transport( $value, true );
                continue;
            }
            if ( in_array( $key, $schema_lists, true ) && is_array( $value ) ) {
                $out[ $key ] = array_map( static fn( $child ) => self::schema_node_for_transport( $child, true ), $value );
                continue;
            }
            $out[ $key ] = $value;
        }
        return $out;
    }

    private static function title( array $cap ): string {
        $title = trim( (string) ( $cap['title'] ?? '' ) );
        if ( '' !== $title ) { return $title; }
        $id = trim( (string) ( $cap['id'] ?? '' ) );
        $title = trim( preg_replace( '/\s+/', ' ', str_replace( array( '.', '_', '-' ), ' ', $id ) ) );
        return '' !== $title ? ucwords( $title ) : 'PR Studio capability';
    }

    /** Safety metadata synthesized from the executable runtime authority. */
    private static function annotations( array $cap ): array {
        $declared = is_array( $cap['tool_annotations'] ?? null ) ? $cap['tool_annotations'] : array();
        return array(
            'readOnlyHint' => (bool) ( $cap['read_only'] ?? false ),
            'destructiveHint' => (bool) ( $cap['destructive'] ?? false ),
            'idempotentHint' => (bool) ( $cap['idempotent'] ?? false ),
            'openWorldHint' => array_key_exists( 'openWorldHint', $declared )
                ? (bool) $declared['openWorldHint']
                : (bool) ( $cap['open_world'] ?? false ),
        );
    }

    private static function catalog_cursor_encode( int $offset, string $registry_hash, string $filter_hash ): string {
        $raw = (string) json_encode( array( 'offset'=>$offset, 'registry'=>$registry_hash, 'filter'=>$filter_hash ), JSON_UNESCAPED_SLASHES );
        return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
    }

    private static function catalog_cursor_decode( string $cursor, string $registry_hash, string $filter_hash ) {
        if ( '' === $cursor || ! preg_match( '/^[A-Za-z0-9_-]{8,512}$/', $cursor ) ) {
            return new WP_Error( 'capability_catalog_cursor_invalid', 'Capability catalog cursor is invalid.', array( 'status'=>400 ) );
        }
        $padding = ( 4 - strlen( $cursor ) % 4 ) % 4;
        $raw = base64_decode( strtr( $cursor, '-_', '+/' ) . str_repeat( '=', $padding ), true );
        $decoded = false !== $raw ? json_decode( $raw, true ) : null;
        if ( ! is_array( $decoded )
            || ! is_int( $decoded['offset'] ?? null )
            || (int) $decoded['offset'] < 0
            || ! hash_equals( $registry_hash, (string) ( $decoded['registry'] ?? '' ) )
            || ! hash_equals( $filter_hash, (string) ( $decoded['filter'] ?? '' ) ) ) {
            return new WP_Error( 'capability_catalog_cursor_stale', 'Capability catalog cursor is invalid, stale or belongs to different filters.', array( 'status'=>400 ) );
        }
        return (int) $decoded['offset'];
    }
    private static function supported_capability( array $cap ): bool {
        $id = strtolower((string)($cap['id']??''));
        $executor = strtolower((string)($cap['executor']??''));
        if (str_starts_with($id,'local.') || str_starts_with($executor,'prstudio_uc_local_capabilities::')) return false;
        foreach (array('executor_lane','preferred_executor','owner_runtime') as $field) {
            if (in_array((string)($cap[$field]??''),array('local_core','local_agent','local_playwright'),true)) return false;
        }
        return true;
    }
    private static function compact_document(): array {
        if ( is_array( self::$compact_document ) ) { return self::$compact_document; }
        $raw=is_readable(self::compact_path())?(string)file_get_contents(self::compact_path()):'';
        $decoded=''!==$raw?json_decode($raw,true):array();
        self::$compact_document=is_array($decoded)?$decoded:array('items'=>array());
        $items=array();
        foreach((array)(self::$compact_document['items']??array()) as $cap){if(is_array($cap)&&!empty($cap['id'])){$cap=self::normalize_capability($cap);$items[(string)$cap['id']]=$cap;}}
        foreach(self::overlay() as $cap){
            if(!is_array($cap)||empty($cap['id']))continue;
            $cap=self::normalize_capability($cap);
            $items[(string)$cap['id']]=array_intersect_key($cap,array_flip(array('id','version','domain','description','read_only','risk_level','browser_required','gsc_required','estimated_cost','source','executor','execution_class','preferred_executor','estimated_work','supports_flow','can_execute_inline','minimal_verification')));
        }
        $items=array_filter($items, array(self::class,'supported_capability'));
        self::$compact_document['items']=array_values($items);
        self::$compact_document['count']=count($items);
        self::$compact_document['suite_version']=self::VERSION;
        self::$compact_document['registry_hash']=hash('sha256',json_encode(self::$compact_document['items'],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
        return self::$compact_document;
    }
    public static function document(): array {
        if ( is_array( self::$cache ) ) { return self::$cache; }
        $raw = is_readable( self::path() ) ? (string) file_get_contents( self::path() ) : '';
        $decoded = '' !== $raw ? json_decode( $raw, true ) : array();
        self::$cache = is_array( $decoded ) ? $decoded : array( 'capabilities'=>array(), 'counts'=>array() );
        $capabilities=array();
        foreach((array)(self::$cache['capabilities']??array()) as $cap){if(is_array($cap)&&!empty($cap['id'])){$cap=self::normalize_capability($cap);$capabilities[(string)$cap['id']]=$cap;}}
        foreach(self::overlay() as $cap){if(is_array($cap)&&!empty($cap['id'])){$cap=self::normalize_capability($cap);$capabilities[(string)$cap['id']]=$cap;}}
        $capabilities=array_filter($capabilities, array(self::class,'supported_capability'));
        self::$cache['capabilities']=array_values($capabilities);
        $native=count(array_filter($capabilities,static fn($cap)=>'native'===(string)($cap['source']['kind']??'')));
        self::$cache['counts']=array('capabilities'=>count($capabilities),'native'=>$native,'legacy_mapped'=>count($capabilities)-$native);
        self::$cache['suite_version']=self::VERSION;
        self::$cache['registry_hash']=hash('sha256',json_encode(self::$cache['capabilities'],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
        return self::$cache;
    }
    public static function all(): array { return array_values( (array) ( self::document()['capabilities'] ?? array() ) ); }
    public static function counts(): array { return (array) ( self::document()['counts'] ?? array() ); }
    public static function hash(): string { return (string) ( self::document()['registry_hash'] ?? '' ); }
    /** Count and digest of the canonical JSON Lines archive used by exact discovery. */
    public static function exact_lookup_metadata(): array {
        $dir = dirname(self::path());
        $raw = is_readable($dir . '/lookup-metadata.json') ? file_get_contents($dir . '/lookup-metadata.json', false, null, 0, 4097) : false;
        $metadata = is_string($raw) && strlen($raw) <= 4096 ? json_decode($raw, true) : null;
        if (!is_array($metadata) || !is_int($metadata['total_capabilities'] ?? null) || $metadata['total_capabilities'] < 1
            || !preg_match('/^[a-f0-9]{64}$/D', (string)($metadata['registry_hash'] ?? ''))
            || !is_readable($dir . '/lookup-records.jsonl') || !hash_equals($metadata['registry_hash'], (string)hash_file('sha256', $dir . '/lookup-records.jsonl'))) {
            throw new RuntimeException('runtime_record_metadata_invalid');
        }
        return $metadata;
    }
    private static function normalize( string $value ): string {
        return PRSTUDIO_UC_Action_Lexicon::normalize_text( $value );
    }

    /** Raw catalog words used only while building field posting lists. */
    private static function index_tokens( string $value ): array {
        $tokens = array_values( array_unique( array_filter( explode( ' ', str_replace( '.', ' ', self::normalize( $value ) ) ), static fn( $x ) => strlen( (string) $x ) >= 2 ) ) );
        return array_slice( $tokens, 0, 32 );
    }
    /**
     * What a query means, as units of intent rather than as words.
     *
     * PRSTUDIO_UC_Action_Lexicon groups words by meaning across both languages,
     * so "elimina un file" and "delete a file" arrive here as the same list of
     * concepts. Everything below scores concepts, never the raw words, and that
     * is the whole reason the two languages return the same rows in the same
     * order instead of merely similar ones.
     *
     * @param string $value Normalised query.
     * @return array<int,array<int,string>>
     */
    private static function query_concepts( string $value ): array {
        return array_slice( PRSTUDIO_UC_Action_Lexicon::query_concepts( $value ), 0, 32 );
    }
    /**
     * Whether one unit of intent is satisfied by one field of a capability.
     *
     * A concept holds every catalog token that satisfies it, so any single hit
     * settles it. Counting the hits instead would let a concept that happens to
     * name four tokens outweigh one that names a single token, which would make
     * a capability's rank depend on how richly this vocabulary happens to
     * describe the word the operator used.
     *
     * @param array<string,bool>  $field_tokens Token set of id, tool name or description.
     * @param array<int,string>   $concept      Catalog tokens for one meaning.
     * @return bool
     */
    private static function concept_matches( array $field_tokens, array $concept ): bool {
        foreach ( $concept as $token ) {
            if ( isset( $field_tokens[ $token ] ) ) { return true; }
        }
        return false;
    }
    private static function executor_name_available( string $executor ): bool {
        if(''===$executor||!str_contains($executor,'::'))return false;
        [$class,$method]=explode('::',$executor,2);
        return class_exists($class) && is_callable(array($class,$method));
    }
    private static function executor_available( array $cap ): bool {
        return self::executor_name_available((string)($cap['executor']??''));
    }
    public static function is_executable( string $id ): bool { $cap=self::get($id); return is_array($cap) && self::executor_available($cap); }
    public static function get( string $id ): ?array {
        $id = strtolower( trim( $id ) );
        if ( '' === $id ) { return null; }
        $directory = dirname(self::path());
        $index = $directory . '/lookup-offsets.json.gz';
        if (self::$cache === null && is_readable($index)) {
            $row = PRSTUDIO_UC_Indexed_Records::get($directory . '/lookup-records.jsonl', $index, $id);
            $cap = $row ? self::normalize_capability($row) : null;
            return is_array($cap) && self::supported_capability($cap) ? $cap : null;
        }
        $rows = self::all();
        if ( null === self::$lookup_offsets ) {
            $canonical = array();
            $aliases = array();
            foreach ( $rows as $offset => $cap ) {
                $canonical[ strtolower( $cap['id'] ) ] = $offset;
                $alias = strtolower( trim( (string) ( $cap['source']['tool_name'] ?? '' ) ) );
                if ( '' !== $alias ) {
                    $aliases[ $alias ] = array_key_exists( $alias, $aliases ) ? null : $offset;
                }
            }
            // Canonical IDs always win. A shared executor alias cannot select a capability.
            self::$lookup_offsets = $canonical + $aliases;
        }
        $offset = self::$lookup_offsets[ $id ] ?? null;
        return null === $offset ? null : $rows[ $offset ];
    }
    /**
     * Tokens that identify the concrete executable, excluding broad taxonomy
     * prefixes from generated legacy IDs.  For example
     * `legacy.orders-customers.customers-manage.list` must not satisfy the
     * concept `orders` merely because orders and customers share one domain.
     */
    private static function identity_text( array $cap, string $id, string $source ): string {
        if ( '' !== $source ) { return $source; }
        $src = is_array( $cap['source'] ?? null ) ? (array) $cap['source'] : array();
        $route = trim( (string) ( $src['route'] ?? '' ), '/' );
        $action = trim( (string) ( $src['action'] ?? '' ) );
        if ( '' !== $route || '' !== $action ) { return self::normalize( $route . ' ' . $action ); }
        return $id;
    }

    private static function search_index(): array {
        if ( is_array( self::$search_index ) ) { return self::$search_index; }
        $rows=array(); $postings=array();
        foreach((array)(self::compact_document()['items']??array()) as $i=>$cap){
            $id=self::normalize((string)($cap['id']??'')); $desc=self::normalize((string)($cap['description']??'')); $source=self::normalize((string)($cap['source']['tool_name']??'')); $identity=self::identity_text((array)$cap,$id,$source); $text=$id.' '.$source.' '.$desc;
            $rows[$i]=array(
                'cap'=>$cap, 'id'=>$id, 'desc'=>$desc, 'source'=>$source, 'identity'=>$identity, 'text'=>$text,
                'id_tokens'=>array_fill_keys(self::index_tokens($id),true),
                'identity_tokens'=>array_fill_keys(self::index_tokens($identity),true),
                'desc_tokens'=>array_fill_keys(self::index_tokens($desc),true),
                'source_tokens'=>array_fill_keys(self::index_tokens($source),true),
            );
            foreach(self::index_tokens($text) as $token){$postings[$token][$i]=true;}
        }
        self::$search_index=array('rows'=>$rows,'postings'=>$postings); return self::$search_index;
    }
    public static function search( string $query, array $filters = array() ): array {
        $q = self::normalize( $query ); $concepts = self::query_concepts( $q );
        $limit = max( 1, min( self::MAX_LIMIT, (int) ( $filters['limit'] ?? self::DEFAULT_LIMIT ) ) );
        $domain = strtolower( trim( (string) ( $filters['domain'] ?? '' ) ) );
        $include_legacy = array_key_exists( 'include_legacy', $filters ) ? (bool) $filters['include_legacy'] : true;
        $index=self::search_index(); $candidate_ids=array();
        if(''===$q){$candidate_ids=array_fill_keys(array_keys($index['rows']),true);}else{foreach(PRSTUDIO_UC_Action_Lexicon::catalog_tokens_for($concepts) as $token){if(isset($index['postings'][$token])){$candidate_ids += $index['postings'][$token];}}}
        $scored = array();
        foreach ( array_keys($candidate_ids) as $idx ) { $row=$index['rows'][$idx]??null; if(!$row)continue; $cap=$row['cap'];
            if ( ! $include_legacy && 'native' !== (string) ( $cap['source']['kind'] ?? '' ) ) { continue; }
            if ( '' !== $domain && strtolower( (string) ( $cap['domain'] ?? '' ) ) !== $domain ) { continue; }
            if(!self::executor_name_available((string)($cap['executor']??''))){continue;}
            $score = 0; $covered_specific = 0; $covered_any = 0; $source_matches = 0;
            if ( '' === $q ) { $score += 1; }
            foreach ( $concepts as $concept ) {
                $in_id     = self::concept_matches( $row['identity_tokens'], $concept );
                $in_source = self::concept_matches( $row['source_tokens'], $concept );
                $in_desc   = self::concept_matches( $row['desc_tokens'], $concept );
                if ( $in_id ) { $score += 16; }
                elseif ( $in_source ) { $score += 12; }
                elseif ( $in_desc ) { $score += 4; }
                if ( $in_id || $in_source ) { ++$covered_specific; ++$covered_any; }
                elseif ( $in_desc ) { ++$covered_any; }
                if ( $in_source ) { ++$source_matches; }
            }
            // Answering the whole request beats answering part of it loudly.
            //
            // This replaces a bonus for containing the query as a literal
            // phrase, which could only ever fire for the language the catalog
            // happens to be written in: "list orders" matched the id
            // legacy.direct.list-orders and collected 100 points, while
            // "elenca gli ordini" -- the same request -- collected none, and
            // the two languages ranked differently for a reason that had
            // nothing to do with what was being asked. Coverage asks the same
            // question of both: is every unit of intent accounted for.
            $total = count( $concepts );
            if ( 0 < $total && $covered_specific === $total ) { $score += 100; }
            elseif ( 0 < $total && $covered_any === $total ) { $score += 60; }
            if ( $score <= 0 ) { continue; }
            $kind = (string) ( $cap['source']['kind'] ?? '' );
            $specific_tokens = $row['identity_tokens'];
            $specific_matches = 0;
            foreach ( $concepts as $concept ) {
                if ( self::concept_matches( $specific_tokens, $concept ) ) { ++$specific_matches; }
            }
            $scored[] = array(
                'score'=>$score,
                'native'=>'native' === $kind,
                'legacy_action'=>'legacy_action' === $kind,
                'source_matches'=>$source_matches,
                'matched_specific_concepts'=>$covered_specific,
                'matched_any_concepts'=>$covered_any,
                'query_concept_count'=>$total,
                'extra_tokens'=>max( 0, count( $specific_tokens ) - $specific_matches ),
                'cap'=>$cap,
            );
        }
        usort( $scored, static function ( array $a, array $b ): int {
            $cmp = (int) $b['score'] <=> (int) $a['score'];
            if ( 0 !== $cmp ) { return $cmp; }
            $native_cmp = (int) $b['native'] <=> (int) $a['native'];
            if ( 0 !== $native_cmp ) { return $native_cmp; }
            $source_cmp = (int) $b['source_matches'] <=> (int) $a['source_matches'];
            if ( 0 !== $source_cmp ) { return $source_cmp; }
            $canonical_cmp = (int) $b['legacy_action'] <=> (int) $a['legacy_action'];
            if ( 0 !== $canonical_cmp ) { return $canonical_cmp; }
            $specificity_cmp = (int) $a['extra_tokens'] <=> (int) $b['extra_tokens'];
            return 0 !== $specificity_cmp ? $specificity_cmp : strcmp( (string) $a['cap']['id'], (string) $b['cap']['id'] );
        } );
        $items = array();
        foreach ( array_slice( $scored, 0, $limit ) as $row ) {
            $c = $row['cap'];
            // The compact posting index intentionally omits large contracts,
            // but safety annotations must come from the full runtime authority.
            // Otherwise overlay/native capabilities silently lose idempotent,
            // destructive and open-world flags in search results even though
            // catalog/describe report them correctly.
            $contract = self::get( (string) ( $c['id'] ?? '' ) ) ?? $c;
            $items[] = array(
                'id'=>(string)$c['id'], 'title'=>self::title( $c ), 'version'=>(string)$c['version'], 'domain'=>(string)$c['domain'],
                'description'=>(string)$c['description'], 'read_only'=>(bool)$c['read_only'], 'risk_level'=>(string)$c['risk_level'],
                'browser_required'=>(bool)$c['browser_required'], 'gsc_required'=>(bool)$c['gsc_required'],
                'estimated_cost'=>(string)$c['estimated_cost'], 'annotations'=>self::annotations( $contract ), 'score'=>(int)$row['score'],
                'matched_specific_concepts'=>(int)($row['matched_specific_concepts']??0),
                'matched_any_concepts'=>(int)($row['matched_any_concepts']??0),
                'query_concept_count'=>(int)($row['query_concept_count']??0),
            );
        }
        return array( 'query'=>$query, 'count'=>count($items), 'items'=>$items, 'registry_hash'=>(string)(self::compact_document()['registry_hash']??self::hash()), 'total_capabilities'=>(int)(self::compact_document()['count']??self::counts()['capabilities']??0) );
    }

    /**
     * Lossless, deterministic, cursor-paginated catalog for hosts that cannot
     * place the complete capability registry into their initial tool context.
     * Every page carries the exact input/output schemas; no capability is
     * excluded because it is verbose, legacy, mutating or currently unpopular.
     */
    public static function catalog( array $args = array() ) {
        $domain = strtolower( trim( (string) ( $args['domain'] ?? '' ) ) );
        $include_schemas = ! array_key_exists( 'include_schemas', $args ) || ! empty( $args['include_schemas'] );
        $page_size = max( 1, min( 25, (int) ( $args['page_size'] ?? 10 ) ) );
        $rows = array_values( array_filter(
            self::all(),
            static fn( $cap ): bool => is_array( $cap ) && ( '' === $domain || $domain === strtolower( (string) ( $cap['domain'] ?? '' ) ) )
        ) );
        usort( $rows, static fn( array $a, array $b ): int => strcmp( (string) ( $a['id'] ?? '' ), (string) ( $b['id'] ?? '' ) ) );

        $registry_hash = self::hash();
        $filter_hash = hash( 'sha256', $domain . '|' . ( $include_schemas ? 'schemas' : 'metadata' ) . '|' . $page_size );
        $offset = 0;
        $cursor = trim( (string) ( $args['cursor'] ?? '' ) );
        if ( '' !== $cursor ) {
            $offset = self::catalog_cursor_decode( $cursor, $registry_hash, $filter_hash );
            if ( is_wp_error( $offset ) ) { return $offset; }
        }
        if ( $offset > count( $rows ) ) {
            return new WP_Error( 'capability_catalog_cursor_range', 'Capability catalog cursor is outside the current catalog.', array( 'status'=>400 ) );
        }

        $items = array();
        foreach ( array_slice( $rows, $offset, $page_size ) as $cap ) {
            $item = array(
                'name'=>(string) $cap['id'],
                'title'=>self::title( $cap ),
                'description'=>(string) $cap['description'],
                'domain'=>(string) $cap['domain'],
                'version'=>(string) $cap['version'],
                'annotations'=>self::annotations( $cap ),
                'risk_level'=>(string) $cap['risk_level'],
                'executor'=>(string) $cap['executor'],
            );
            if ( $include_schemas ) {
                $item['inputSchema'] = $cap['input_schema'];
                $item['outputSchema'] = $cap['output_schema'];
            }
            $items[] = $item;
        }

        $next_offset = $offset + count( $items );
        $final_page = $next_offset >= count( $rows );
        return array(
            'items'=>$items,
            'page'=>array(
                'offset'=>$offset,
                'count'=>count( $items ),
                'total'=>count( $rows ),
                'nextCursor'=>$next_offset < count( $rows )
                    ? self::catalog_cursor_encode( $next_offset, $registry_hash, $filter_hash )
                    : '',
            ),
            'registryHash'=>$registry_hash,
            'complete'=>$final_page,
            'catalogLossless'=>true,
            'schemasIncluded'=>$include_schemas,
        );
    }

    public static function describe( string $id ): ?array {
        $cap = self::get( $id ); if ( ! $cap || ! self::executor_available($cap) ) { return null; }
        return array(
            'id'=>$cap['id'], 'name'=>$cap['id'], 'title'=>self::title( $cap ), 'version'=>$cap['version'], 'domain'=>$cap['domain'], 'description'=>$cap['description'],
            'input_schema'=>$cap['input_schema'], 'output_schema'=>$cap['output_schema'], 'read_only'=>$cap['read_only'], 'risk_level'=>$cap['risk_level'],
            'destructive'=>$cap['destructive'], 'idempotent'=>$cap['idempotent'], 'dependencies'=>$cap['dependencies'],
            'browser_required'=>$cap['browser_required'], 'gsc_required'=>$cap['gsc_required'], 'memory_policy'=>$cap['memory_policy'],
            'cache_policy'=>$cap['cache_policy'], 'verification_policy'=>$cap['verification_policy'], 'evidence_policy'=>$cap['evidence_policy'],
            'snapshot_policy'=>$cap['snapshot_policy'], 'rollback_capability'=>$cap['rollback_capability'], 'estimated_cost'=>$cap['estimated_cost'],
            'concurrency_policy'=>$cap['concurrency_policy'],
            'execution_class'=>(string)($cap['execution_class']??''), 'preferred_executor'=>(string)($cap['preferred_executor']??''),
            'estimated_work'=>(string)($cap['estimated_work']??''), 'supports_flow'=>!empty($cap['supports_flow']), 'can_execute_inline'=>!empty($cap['can_execute_inline']),
            'minimal_verification'=>(string)($cap['minimal_verification']??''),
            'enterprise_contract_version'=>(string)($cap['enterprise_contract_version']??''),
            'json_schema_dialect'=>(string)($cap['json_schema_dialect']??''),
            'error_contract'=>array_values((array)($cap['error_contract']??array())),
            'tool_annotations'=>self::annotations( $cap ),
            'prerequisites'=>array_values( array_filter( array( !empty($cap['browser_required'])?'browser_agent_paired':'', !empty($cap['gsc_required'])?'gsc_provider_available':'' ) ) ),
        );
    }
    public static function consistency(): array {
        $ids=array(); $duplicates=array(); $missing_executor=array(); $bad=array();
        foreach ( self::all() as $cap ) {
            $id=(string)($cap['id']??''); if(isset($ids[$id])){$duplicates[]=$id;} $ids[$id]=true;
            $executor=(string)($cap['executor']??''); if(''===$executor||!self::executor_available($cap)){$missing_executor[]=$id;}
            foreach(array('id','version','domain','description','input_schema','output_schema','executor','read_only','risk_level','destructive','idempotent','dependencies','browser_required','gsc_required','memory_policy','cache_policy','verification_policy','evidence_policy','snapshot_policy','rollback_capability','estimated_cost','concurrency_policy') as $key){if(!array_key_exists($key,$cap)){$bad[]=$id.':'.$key;}}
        }
        return array('ok'=>empty($duplicates)&&empty($missing_executor)&&empty($bad),'count'=>count($ids),'duplicate_ids'=>$duplicates,'missing_executor'=>$missing_executor,'missing_fields'=>$bad,'registry_hash'=>self::hash());
    }
}
