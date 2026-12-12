<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }

/**
 * RpSuite 2.0.0 internal Hot Arsenal fallback behind the Command Compiler.
 *
 * The model never needs a capability/workflow/skill discovery round-trip for a
 * normal request.  This class keeps compact postings for all canonical
 * capabilities, workflows and skills in one warm cache.  The RpSuite 2.0.0 Single Execution Plane is primary. This resolver is used only inside the same
 * server call when an intent is not already a compiled canonical route; it never
 * requires model-side capability/workflow/skill discovery.
 */
final class PRSTUDIO_UC_Hot_Arsenal {
    public const VERSION = '2.0.0';
    private const CACHE_GROUP = 'prstudio_uc_contract';
    private const CACHE_KEY = 'hot_arsenal_rpsuite_2_0_0';
    private const CACHE_TTL = 86400;
    private static ?array $data = null;
    private static float $load_ms = 0.0;
    private static bool $cache_hit = false;
    private static array $resolution_cache = array();

    private static function root(): string {
        if ( defined( 'PRSTUDIO_UC_DIR' ) ) { return rtrim( (string) PRSTUDIO_UC_DIR, '/\\' ) . '/'; }
        return dirname( __DIR__ ) . '/';
    }

    private static function now_ns(): int {
        return function_exists( 'hrtime' ) ? (int) hrtime( true ) : (int) round( microtime( true ) * 1000000000 );
    }

    public static function warm( bool $force = false ): array {
        if ( null !== self::$data && ! $force ) { return self::$data; }
        $started = self::now_ns();
        self::$cache_hit = false;
        if ( ! $force && function_exists( 'wp_cache_get' ) ) {
            $found = false;
            $cached = wp_cache_get( self::CACHE_KEY, self::CACHE_GROUP, false, $found );
            if ( $found && is_array( $cached ) && ! empty( $cached['capabilities'] ) ) {
                self::$data = $cached;
                self::$cache_hit = true;
            }
        }
        if ( null === self::$data ) {
            $path = self::root() . 'contract/hot-arsenal.php';
            $loaded = is_readable( $path ) ? require $path : array();
            self::$data = is_array( $loaded ) ? $loaded : array();
            if ( self::$data && function_exists( 'wp_cache_set' ) ) {
                wp_cache_set( self::CACHE_KEY, self::$data, self::CACHE_GROUP, self::CACHE_TTL );
            }
        }
        self::$load_ms = round( ( self::now_ns() - $started ) / 1000000, 3 );
        return self::$data;
    }

    public static function invalidate(): void {
        self::$data = null;
        self::$cache_hit = false;
        self::$resolution_cache = array();
        if ( function_exists( 'wp_cache_delete' ) ) { wp_cache_delete( self::CACHE_KEY, self::CACHE_GROUP ); }
    }

    private static function normalize( string $value ): string {
        $value = trim( strtolower( $value ) );
        if ( function_exists( 'remove_accents' ) ) { $value = remove_accents( $value ); }
        else { $value = strtr( $value, array( 'à'=>'a','è'=>'e','é'=>'e','ì'=>'i','ò'=>'o','ù'=>'u' ) ); }
        $value = preg_replace( '/[^a-z0-9]+/', ' ', $value );
        return trim( preg_replace( '/\s+/', ' ', (string) $value ) );
    }

    private static function tokens( string $query ): array {
        $data = self::warm();
        $aliases = (array) ( $data['aliases'] ?? array() );
        $stop = array_flip( array(
            'the','a','an','to','on','in','of','for','this','that','please','now','il','lo','la','i','gli','le','un','una','di','da','per','su','con','del','della','mi','ti','si','e','ed','o','che','al','allo','alla','dei','delle','degli','nel','nella','nello','nei','nelle','and','or','with','from','by','is','are','be','as','any','every'
        ) );
        $out = array();
        foreach ( explode( ' ', self::normalize( $query ) ) as $token ) {
            if ( '' === $token || strlen( $token ) < 2 || isset( $stop[ $token ] ) ) { continue; }
            $token = (string) ( $aliases[ $token ] ?? $token );
            if ( '' !== $token && ! in_array( $token, $out, true ) ) { $out[] = $token; }
        }
        return $out;
    }

    /** @return array<int,array{id:string,score:int,meta:array}> */
    private static function rank( string $kind, string $query, int $limit = 8 ): array {
        $data = self::warm();
        $records_key = 'capability' === $kind ? 'capabilities' : ( 'workflow' === $kind ? 'workflows' : 'skills' );
        $records = (array) ( $data[ $records_key ] ?? array() );
        $exact = (array) ( $data['exact'][ $kind ] ?? array() );
        $normalized = self::normalize( $query );
        if ( isset( $exact[ $normalized ], $records[ $exact[ $normalized ] ] ) ) {
            $id = (string) $exact[ $normalized ];
            return array( array( 'id'=>$id, 'score'=>10000, 'meta'=>(array) $records[ $id ] ) );
        }
        $tokens = self::tokens( $query );
        if ( ! $tokens ) { return array(); }
        $postings = (array) ( $data['token_index'][ $kind ] ?? array() );
        $scores = array();
        $hits = array();
        foreach ( $tokens as $token ) {
            foreach ( (array) ( $postings[ $token ] ?? array() ) as $position => $id ) {
                if ( ! isset( $records[ $id ] ) ) { continue; }
                // Exact user-token coverage dominates position; earlier postings
                // add only a small deterministic tie-breaker.
                $scores[ $id ] = ( $scores[ $id ] ?? 0 ) + 100 + max( 0, 12 - (int) floor( $position / 50 ) );
                $hits[ $id ] = ( $hits[ $id ] ?? 0 ) + 1;
            }
        }
        $token_count = max( 1, count( $tokens ) );
        foreach ( $scores as $id => &$score ) {
            $hit_count = (int) ( $hits[ $id ] ?? 0 );
            $coverage = $hit_count / $token_count;
            $score += (int) round( 500 * $coverage );
            $nid = self::normalize( $id );
            if ( '' !== $normalized && str_contains( $nid, $normalized ) ) { $score += 1000; }
            $meta = (array) ( $records[ $id ] ?? array() );
            $label = self::normalize( (string) ( $meta['label'] ?? $meta['description'] ?? '' ) );
            if ( '' !== $normalized && str_contains( $label, $normalized ) ) { $score += 300; }

            // RpSuite 2.0.0 semantic tie-break: score the requested verb and entity
            // against each candidate itself.  The old global +160 write/action
            // bonus made unrelated candidates tie (for example update-core vs
            // update-plugins, or manage-categories vs taxonomy.assign) and the
            // final alphabetical sort could pick the wrong weapon.  ID matches
            // dominate generic prose because generated descriptions often name
            // several sibling resources in the same sentence.
            if ( 'capability' === $kind ) {
                $id_text = self::normalize( $id );
                $description = self::normalize( (string) ( $meta['description'] ?? '' ) );
                $action_terms = array( 'create','update','delete','assign','set','write','install','publish','navigate','click','fill','read','run','status','replace','upload','download','price','stock','activate','deactivate','screenshot' );
                $entity_terms = array( 'plugin','theme','core','category','tag','taxonomy','brand','product','file','filesystem','page','browser','media','order','customer','database','sql','post','option','user','seo','metadata' );
                foreach ( $action_terms as $term ) {
                    if ( ! preg_match( '/\b' . preg_quote( $term, '/' ) . '\b/', $normalized ) ) { continue; }
                    if ( preg_match( '/\b' . preg_quote( $term, '/' ) . '\b/', $id_text ) ) { $score += 600; }
                    elseif ( preg_match( '/\b' . preg_quote( $term, '/' ) . '\b/', $description ) ) { $score += 150; }
                }
                foreach ( $entity_terms as $term ) {
                    if ( ! preg_match( '/\b' . preg_quote( $term, '/' ) . 's?\b/', $normalized ) ) { continue; }
                    if ( preg_match( '/\b' . preg_quote( $term, '/' ) . 's?\b/', $id_text ) ) { $score += 180; }
                    elseif ( preg_match( '/\b' . preg_quote( $term, '/' ) . 's?\b/', $description ) ) { $score += 50; }
                }
            }
            if ( 'workflow' === $kind && self::workflowish( $normalized ) ) { $score += 220; }
        }
        unset( $score );
        uksort( $scores, static function ( string $a, string $b ) use ( $scores ): int {
            $cmp = $scores[ $b ] <=> $scores[ $a ];
            return 0 !== $cmp ? $cmp : strcmp( $a, $b );
        } );
        $out = array();
        foreach ( array_slice( $scores, 0, max( 1, min( 25, $limit ) ), true ) as $id => $score ) {
            $out[] = array( 'id'=>(string) $id, 'score'=>(int) $score, 'meta'=>(array) $records[ $id ] );
        }
        return $out;
    }

    private static function workflowish( string $normalized ): bool {
        if ( preg_match( '/\b(workflow|campaign|end to end|operating model|roadmap|strategy|orchestrat|all|complete|full)\b/', $normalized ) ) { return true; }
        return str_contains( $normalized, 'ottimizza tutto' ) || str_contains( $normalized, 'intero catalogo' ) || str_contains( $normalized, 'whole catalog' );
    }

    /**
     * Resolve a plain-language request to one executable target in the same MCP turn.
     * Skills are returned only as hints; they never become a prerequisite.
     */
    public static function resolve( string $query, array $options = array() ): array {
        $query = trim( $query );
        if ( '' === $query ) { return array( 'kind'=>'unresolved', 'id'=>'', 'confidence'=>'none', 'hot_arsenal'=>true ); }
        $normalized = self::normalize( $query );
        $cache_key = $normalized . '|' . ( ! empty( $options['prefer_workflow'] ) ? 'w' : 'a' );
        if ( isset( self::$resolution_cache[ $cache_key ] ) ) { return self::$resolution_cache[ $cache_key ]; }
        $caps = self::rank( 'capability', $query, 6 );
        $flows = self::rank( 'workflow', $query, 4 );
        $skills = self::rank( 'skill', $query, 3 );
        $cap = $caps[0] ?? null;
        $flow = $flows[0] ?? null;
        $choose_flow = false;
        if ( is_array( $flow ) && self::workflowish( $normalized ) ) {
            $flow_score = (int) ( $flow['score'] ?? 0 );
            $cap_score = is_array( $cap ) ? (int) ( $cap['score'] ?? 0 ) : 0;
            $choose_flow = $flow_score >= max( 450, $cap_score - 80 );
        }
        $picked = $choose_flow ? $flow : $cap;
        $kind = $choose_flow ? 'workflow' : 'capability';
        if ( ! is_array( $picked ) || (int) ( $picked['score'] ?? 0 ) < 260 ) {
            // Do not ask the model to perform registry discovery. Return compact
            // local suggestions so the caller can report an unresolved intent or
            // retry prstudio_do with a more concrete intent in the same plan.
            $unresolved = array(
                'kind'=>'unresolved','id'=>'','confidence'=>'none','hot_arsenal'=>true,
                'capability_candidates'=>array_slice( $caps, 0, 3 ),
                'workflow_candidates'=>array_slice( $flows, 0, 2 ),
                'skill_hints'=>array_slice( $skills, 0, 2 ),
            );
            if ( count( self::$resolution_cache ) > 256 ) { array_shift( self::$resolution_cache ); }
            self::$resolution_cache[ $cache_key ] = $unresolved;
            return $unresolved;
        }
        $second = $choose_flow ? ( $flows[1] ?? null ) : ( $caps[1] ?? null );
        $score = (int) $picked['score'];
        $gap = is_array( $second ) ? $score - (int) ( $second['score'] ?? 0 ) : $score;
        $resolved = array(
            'kind'=>$kind,
            'id'=>(string) $picked['id'],
            'score'=>$score,
            'confidence'=>$score >= 1500 || $gap >= 250 ? 'high' : ( $gap >= 60 ? 'medium' : 'deterministic_best' ),
            'meta'=>(array) $picked['meta'],
            'hot_arsenal'=>true,
            'skill_hints'=>array_map( static fn( array $x ): array => array( 'id'=>$x['id'], 'score'=>$x['score'], 'description'=>(string) ( $x['meta']['description'] ?? '' ) ), array_slice( $skills, 0, 3 ) ),
            'alternatives'=>array_map( static fn( array $x ): array => array( 'id'=>$x['id'], 'score'=>$x['score'] ), array_slice( $choose_flow ? $flows : $caps, 1, 3 ) ),
        );
        if ( count( self::$resolution_cache ) > 256 ) { array_shift( self::$resolution_cache ); }
        self::$resolution_cache[ $cache_key ] = $resolved;
        return $resolved;
    }

    public static function skill_hints( string $query, int $limit = 3 ): array {
        return array_map( static fn( array $x ): array => array( 'id'=>$x['id'], 'score'=>$x['score'], 'meta'=>$x['meta'] ), self::rank( 'skill', $query, $limit ) );
    }

    /**
     * Adapt common plain-language parameter names to the exact capability schema.
     * This runs server-side, after routing and before execution, so no describe
     * call is exposed to the model.
     */
    public static function adapt_capability_arguments( string $capability_id, array $params, $target = null ): array {
        if ( ! class_exists( 'PRSTUDIO_UC_Capability_Registry' ) ) { return $params; }
        $cap = PRSTUDIO_UC_Capability_Registry::get( $capability_id );
        if ( ! is_array( $cap ) ) { return $params; }
        $schema = (array) ( $cap['input_schema'] ?? array() );
        $props = (array) ( $schema['properties'] ?? array() );
        $out = $params;
        $aliases = array(
            'products'=>array('product_ids','ids','object_ids'), 'product_ids'=>array('product_ids','ids','object_ids'),
            'product_id'=>array('id','object_id'), 'ids'=>array('ids','product_ids','object_ids'),
            'objects'=>array('object_ids','ids'), 'object_ids'=>array('object_ids','ids'),
            'brand_id'=>array('brand_term_id','term_id','id'), 'brand_term_id'=>array('brand_term_id','term_id'),
            'term_id'=>array('term_id','brand_term_id'), 'terms'=>array('term_ids'),
            'category_id'=>array('category_ids','term_ids'), 'category_ids'=>array('category_ids','term_ids'),
            'tags'=>array('tag_ids','term_ids'), 'tag_ids'=>array('tag_ids','term_ids'),
            'price'=>array('regular_price','price'), 'qty'=>array('stock_quantity'), 'quantity'=>array('stock_quantity'),
        );
        foreach ( $aliases as $source => $destinations ) {
            if ( ! array_key_exists( $source, $out ) ) { continue; }
            foreach ( $destinations as $dest ) {
                if ( isset( $props[ $dest ] ) && ! array_key_exists( $dest, $out ) ) { $out[ $dest ] = $out[ $source ]; break; }
            }
            if ( ! isset( $props[ $source ] ) ) { unset( $out[ $source ] ); }
        }
        if ( null !== $target && '' !== $target ) {
            if ( is_numeric( $target ) ) {
                foreach ( array( 'id','object_id','product_id','term_id' ) as $key ) {
                    if ( isset( $props[ $key ] ) && ! array_key_exists( $key, $out ) ) { $out[ $key ] = (int) $target; break; }
                }
            } elseif ( isset( $props['target'] ) && ! array_key_exists( 'target', $out ) ) {
                $out['target'] = $target;
            } elseif ( isset( $props['url'] ) && filter_var( $target, FILTER_VALIDATE_URL ) && ! array_key_exists( 'url', $out ) ) {
                $out['url'] = $target;
            } elseif ( isset( $props['name'] ) && ! array_key_exists( 'name', $out ) ) {
                $out['name'] = (string) $target;
            }
        }
        // Never silently delete caller fields here. The generated catalog can lag
        // behind an executor (this previously dropped `changes`, `items` and lane
        // fields from valid write operations). Concrete executors remain the
        // authoritative validators and return explicit errors for invalid input.
        return $out;
    }

    public static function status(): array {
        $data = self::warm();
        return array(
            'version'=>self::VERSION,
            'hash'=>(string) ( $data['hot_arsenal_hash'] ?? '' ),
            'counts'=>(array) ( $data['counts'] ?? array() ),
            'load_ms'=>self::$load_ms,
            'cache_hit'=>self::$cache_hit,
            'normal_discovery_round_trips'=>0,
            'search_describe_role'=>'diagnostics_only',
        );
    }
}
