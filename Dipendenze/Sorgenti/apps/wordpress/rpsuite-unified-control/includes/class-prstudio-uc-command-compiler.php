<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }
require_once __DIR__ . '/class-prstudio-uc-local-capabilities.php';

/**
 * RpSuite 2.0.0 Single Execution Plane Command Compiler.
 *
 * ChatGPT sends one compositional Command IR. The server canonicalizes the IR,
 * resolves a prepared opcode/route, applies batch semantics, compiles compound
 * commands into a dependency DAG and keeps execution/readback inside the same
 * MCP turn. The full legacy/internal arsenal stays behind this compiler as an internal
 * exact-ID execution library; unknown IDs fail without executor substitution.
 */
final class PRSTUDIO_UC_Command_Compiler {
    public const VERSION = '2.0.0';
    private const CACHE_GROUP = 'prstudio_uc_contract';
    private const CACHE_KEY = 'command_routes_rpsuite_2_0_0_session06';
    private const CACHE_TTL = 86400;
    /** Maximum bounded registry pass for an unresolved request; never a network discovery. */
    public const DISCOVERY_BUDGET = 1;
    private static ?array $routes = null;

    private static function root(): string {
        if ( defined( 'PRSTUDIO_UC_DIR' ) ) { return rtrim( (string) PRSTUDIO_UC_DIR, '/\\' ) . '/'; }
        return dirname( __DIR__ ) . '/';
    }

    public static function warm(): array {
        if ( null !== self::$routes ) { return self::$routes; }
        if ( function_exists( 'wp_cache_get' ) ) {
            $found = false;
            $cached = wp_cache_get( self::CACHE_KEY, self::CACHE_GROUP, false, $found );
            if ( $found && is_array( $cached ) && ! empty( $cached['routes'] ) ) {
                self::$routes = $cached;
                return self::$routes;
            }
        }
        $path = self::root() . 'contract/command-routes.php';
        $data = is_readable( $path ) ? require $path : array();
        self::$routes = is_array( $data ) ? $data : array();
        if ( self::$routes && function_exists( 'wp_cache_set' ) ) {
            wp_cache_set( self::CACHE_KEY, self::$routes, self::CACHE_GROUP, self::CACHE_TTL );
        }
        return self::$routes;
    }

    // Keep the full warm() API for explicit catalog diagnostics. The normal
    // request uses only non-workflow routes and metadata; workflow opcodes
    // already have their own lossless, bounded exact index.
    private static ?array $compact_routes = null;
    private static function runtime_routes(): array {
        if ( null !== self::$compact_routes ) { return self::$compact_routes; }
        $path = self::root() . 'contract/command-routes-compact.json';
        if ( is_file( $path ) ) {
            $raw = file_get_contents( $path, false, null, 0, 2097153 );
            $data = is_string($raw) && strlen($raw) <= 2097152 ? json_decode($raw,true) : null;
            if ( ! is_array($data) || ! isset($data['routes'], $data['exact']['capability'], $data['exact']['tool'], $data['counts'], $data['command_routes_hash']) ) {
                throw new RuntimeException('compact_command_routes_invalid');
            }
        } else {
            $data = self::warm();
        }
        // The public manual names the typed tools. Their existing opcodes are
        // stored under canonical dotted routes in the prepared index.
        foreach (array('browser_baseline_audit'=>'browser.baseline.audit',
                      'browser_visual_baseline_create'=>'browser.visual_baseline.create') as $tool=>$route) {
            $definition = $data['routes'][$route] ?? null;
            if (!isset($data['exact']['tool'][$tool]) && ($definition['id'] ?? null) === $tool
                && ($definition['kind'] ?? '') === 'tool' && ($definition['executor_lane'] ?? '') === 'browser') {
                $data['exact']['tool'][$tool] = $definition;
            }
        }
        // Make typed extension operations reachable through prstudio_command.
        foreach (array(
            'browser.render.environment'=>'browser_render_environment',
            'browser.inspect.pseudo_state'=>'browser_inspect_pseudo_state',
        ) as $intent=>$tool) {
            $definition = array('id'=>$tool, 'kind'=>'tool', 'executor_lane'=>'browser',
                'read_only'=>false, 'mutation'=>true, 'destructive'=>false, 'opcode'=>0,
                'route_cost'=>5, 'runtime_effect'=>'session', 'site_effect'=>'read', 'verification'=>'executor_readback');
            $data['routes'][$intent] = $definition;
            $data['exact']['tool'][$tool] = $definition;
        }
        return self::$compact_routes = $data;
    }

    public static function invalidate(): void {
        self::$routes = null;
        self::$compact_routes = null;
        if ( function_exists( 'wp_cache_delete' ) ) { wp_cache_delete( self::CACHE_KEY, self::CACHE_GROUP ); }
    }

    private static function normalize_intent( string $intent ): string {
        $intent = trim( strtolower( $intent ) );
        if ( function_exists( 'remove_accents' ) ) { $intent = remove_accents( $intent ); }
        $intent = preg_replace( '/[^a-z0-9._-]+/', ' ', (string) $intent );
        return trim( preg_replace( '/\s+/', ' ', (string) $intent ) );
    }

    /**
     * Explicit observation-only language is an execution constraint, not a
     * semantic hint. It must be recognized before words such as "applicate",
     * "tema" or "plugin" can accidentally score a mutating route.
     */
    private static function objective_explicit_read_only_probe( string $objective ): bool {
        $text = self::normalize_intent( $objective );
        if ( '' === $text ) { return false; }
        $text = preg_replace('/\b(?:poi|dopo|infine|then|after)\s+(?:una\s+)?(?:verifica|verification|readback)\b[^.;]*\bread[ -]?only\b/iu','',$text);
        $positive=preg_replace('/\b(?:(?:non|senza)\s+(?:modificare|modifica|scrivere|cambiare|change|modify|edit|write)|do not\s+(?:write|modify|change|edit))\b/u','',$text);
        if(preg_match('/\b(?:read[ -]?only|readonly|sola lettura|solo lettura|non mutativ[oaie]*|nessuna modifica|no[ -]?write|inspection only|probe non mutativo)\b/u',$text))return true;
        if(preg_match('/\b(?:modifica|modificare|aggiorna|aggiornare|imposta|impostare|configura|configurare|porta|portare|porto|rendi|metti|converti|sposta|set|update|change|modify|edit|write|save)\b/u',$positive))return false;
        return (bool)preg_match('/\b(?:senza modificare|non modificare|do not modify|without modifying)\b/u',$text);
    }

    /**
     * A request that explicitly starts with inventory/inspection and then asks
     * for later mutations must enter the resident preflight instead of letting
     * mutation vocabulary in the later phase select the first executor.
     */
    private static function objective_staged_preflight( string $objective ): bool {
        $text = self::normalize_intent( $objective );
        if ( '' === $text ) { return false; }
        $inventory = (bool) preg_match('/\b(?:ricognizion|inventari|inventory|ownership|capabilit|skill|strument|tool|conosci.*te stess|know.*yourself)\w*/u', $text);
        $sequenced = (bool) preg_match('/\b(?:prima|inizial|poi|dopo|successivamente|infine|before|initial|then|after|finally)\w*/u', $text);
        $mutation = (bool) preg_match('/\b(?:modific|write|patch|implement|configur|crea|aggiung|aggiorn|attiv|disattiv|elimin|cancell|rimuov|post[ -]?write)\w*/u', $text);
        return $inventory && $sequenced && $mutation;
    }

    private static function segment( $value ): string {
        $value = self::normalize_intent( (string) $value );
        $value = str_replace( array(' ', '-'), '_', $value );
        return trim( $value, '._' );
    }

    /**
     * Convert a bounded simple command to argv without invoking a shell.
     * Quotes group literal text; backslashes are not C escapes. For literal
     * quotation marks, complex shell syntax or mixed quoting, use exact argv
     * or the explicitly selected shell script contract.
     */
    private static function local_command_argv( string $command ): array {
        $command = trim( $command );
        if ( '' === $command || preg_match( '/[\x00\r\n|;&><`]/', $command ) ) { return array(); }
        $argv = array(); $token = ''; $quote = ''; $started = false;
        for ( $i = 0, $n = strlen( $command ); $i < $n; $i++ ) {
            $ch = $command[$i];
            if ( '' !== $quote ) {
                if ( $ch === $quote ) { $quote = ''; }
                else { $token .= $ch; }
                continue;
            }
            if ( '"' === $ch || "'" === $ch ) {
                $quote = $ch; $started = true;
            } elseif ( ' ' === $ch || "\t" === $ch ) {
                if ( $started ) { $argv[] = $token; $token = ''; $started = false; }
            } else {
                $token .= $ch; $started = true;
            }
        }
        if ( '' !== $quote ) { return array(); }
        if ( $started ) { $argv[] = $token; }
        return $argv && '' !== $argv[0] ? $argv : array();
    }

    /** Build a deterministic Local Core handoff before semantic routing. */
    private const EXACT_LOCAL_READS = array(
        'local.status', 'local.analysis.file', 'local.archive.inspect',
        'local.process.read', 'local.process.status', 'local.process.list',
        'local.fs.read', 'local.fs.read_many', 'local.fs.stat', 'local.fs.hash', 'local.fs.list', 'local.fs.find',
        'local.fs.watch.list', 'local.fs.watch.poll',
        'local.fs.search.start', 'local.fs.search.results', 'local.fs.search.list', 'local.fs.search.cancel',
    );

    private const EXACT_LOCAL_PLAYWRIGHT = array(
        'local.playwright.launch', 'local.playwright.navigate', 'local.playwright.observe',
        'local.playwright.click', 'local.playwright.fill', 'local.playwright.press', 'local.playwright.close',
    );

    private static function structured_local_core_route( string $local_id, array $args, array $targets, bool $read_only, string $route_match ): array {
        $known_inventory = array(); $operation_contract = null;
        if ( class_exists( 'PRSTUDIO_UC_Complete_Runtime_Registry' ) ) {
            try {
                $exact = PRSTUDIO_UC_Complete_Runtime_Registry::unified_resolve_exact( $local_id, array( 'local_core_commands', 'local_core_services', 'mcp_tools_local_core' ) );
                $item = is_array( $exact['item'] ?? null ) ? (array) $exact['item'] : array();
                if ( $item ) {
                    $known_inventory[] = $item;
                    $contract_meta = PRSTUDIO_UC_Complete_Runtime_Registry::operation_contract_for_item( $item );
                    $operation_contract = $contract_meta['contract'] ?? null;
                }
            } catch ( Throwable $ignored ) {}
        }
        return array(
            'compiled'=>true, 'compiler_version'=>self::VERSION, 'kind'=>'local_core',
            'intent'=>$local_id, 'action'=>$local_id, 'known_inventory'=>$known_inventory, 'operation_contract'=>$operation_contract,
            'owner_runtime'=>'local_core', 'executor_lane'=>'local_core', 'targets'=>$targets, 'arguments'=>$args,
            'verification'=>'resident_contract_readback', 'read_only'=>$read_only, 'destructive'=>! $read_only,
            'route_match'=>$route_match, 'normal_discovery_round_trips'=>0, 'discovery_count'=>0, 'fallback_count'=>0,
            'route_resolution_calls'=>1, 'single_execution_plane'=>true,
        );
    }


    /**
     * Canonicalize stable public operation aliases without requiring a registry
     * search.  The route/action contract uses short filesystem actions such as
     * `read`, `list` and `search_name`, while ChatGPT-facing instructions and
     * older clients commonly send `read_file`, `list_files` and `find_file`.
     */
    private static function filesystem_operation_alias( string $operation ): string {
        $operation = self::segment( $operation );
        $aliases = array(
            'read_file'=>'read', 'read_files'=>'read',
            'list_file'=>'list', 'list_files'=>'list',
            'find_file'=>'search_name', 'find_files'=>'search_name',
            'search_file'=>'search_name', 'search_files'=>'search_name',
            'find_file_by_name'=>'search_name', 'search_file_by_name'=>'search_name',
            'find_content'=>'search_content', 'find_file_content'=>'search_content',
            'search_file_content'=>'search_content', 'search_files_content'=>'search_content',
        );
        return (string) ( $aliases[ $operation ] ?? $operation );
    }


    /** Extract a concrete filesystem target from ordinary human phrasing. */
    private static function filesystem_path_from_objective( string $objective ): string {
        $text = trim( $objective );
        if ( '' === $text ) { return ''; }
        $patterns = array(
            "~(?<![A-Za-z0-9_.-])((?:public_html|wp-content|wp-includes|wp-admin)(?:[\\/][^\\s,;:\"'`]+)*)~iu",
            "~(?<![A-Za-z0-9_])((?:[A-Za-z]:[\\/]|/|\\.\\.?[\\/])[^\\s,;:\"'`]+)~u",
            "~(?<![A-Za-z0-9_.-])((?:wp-config\\.php|\\.htaccess|[A-Za-z0-9_.-]+\\.(?:php|js|mjs|cjs|css|json|xml|html?|txt|md|ya?ml|ini|conf|log|sql|csv)))(?![A-Za-z0-9_.-])~iu",
        );
        foreach ( $patterns as $pattern ) {
            if ( preg_match( $pattern, $text, $m ) ) { return rtrim( trim( (string)$m[1], " \t\n\r\0\x0B\"'`" ), '.:)' ); }
        }
        return '';
    }

    /** Parse a bounded literal search/replace pair; never invent replacement text. */
    private static function filesystem_patch_literals( string $objective ): array {
        $patterns = array(
            "/\\b(?:sostituisci|sostituire|sostituendo|rimpiazza|replace|replacing)\\b\\s+[\"'`](.*?)[\"'`]\\s+\\b(?:con|with)\\b\\s+[\"'`](.*?)[\"'`]/iu",
            "/\\b(?:sostituisci|sostituire|sostituendo|rimpiazza|replace|replacing)\\b\\s+([^\\s,;]+)\\s+\\b(?:con|with)\\b\\s+([^\\s,;]+)(?=$|[\\s,;])/iu",
        );
        foreach ( $patterns as $pattern ) {
            if ( preg_match( $pattern, $objective, $m ) ) {
                $search = (string)$m[1]; $replace = (string)$m[2];
                if ( '' !== $search ) { return array( 'search'=>$search, 'replace'=>$replace ); }
            }
        }
        return array();
    }

    /** Parse explicit write content only when both content and destination are visible. */
    private static function filesystem_write_literal( string $objective ): ?string {
        $patterns = array(
            "/\\b(?:scrivi|write|salva)\\b\\s+[\"'`](.*?)[\"'`]\\s+\\b(?:nel|in|su|to)\\b\\s+(?:il\\s+|the\\s+)?file\\b/iu",
            "/\\b(?:scrivi|write|salva)\\b\\s+(.+?)\\s+\\b(?:nel|in|su|to)\\b\\s+(?:il\\s+|the\\s+)?file\\b/iu",
        );
        foreach ( $patterns as $pattern ) {
            if ( preg_match( $pattern, $objective, $m ) ) {
                $value = trim( (string)$m[1] );
                if ( '' !== $value ) { return trim( $value, " \t\n\r\0\x0B\"'`" ); }
            }
        }
        return null;
    }

    private static function filesystem_search_name_arguments( string $objective ): array {
        $out = array();
        if ( preg_match( "/\\b(?:trova|cerca|find|search)\\b(?:\\s+(?:il|the))?\\s+(?:file\\s+)?[\"'`]?([A-Za-z0-9_.-]+\\.[A-Za-z0-9]{1,16})[\"'`]?/iu", $objective, $m ) ) {
            $out['search'] = (string)$m[1];
        }
        if ( preg_match( "/\\b(?:dentro|sotto|under|inside|in)\\b\\s+[\"'`]?((?:public_html|wp-content|wp-includes|wp-admin|\\.?\\.?[\\/]|[A-Za-z]:[\\/])[^\\s,;:\"'`]*)/iu", $objective, $m ) ) {
            $out['path'] = rtrim( (string)$m[1], '.:)' );
        }
        if ( ! isset( $out['path'] ) ) { $out['path'] = '.'; }
        return $out;
    }

    private static function route_with_defaults( ?array $found, array $defaults ): ?array {
        if ( ! is_array( $found ) ) { return null; }
        $found['route']['defaults'] = array_merge( (array)($found['route']['defaults']??array()), $defaults );
        return $found;
    }

    /** Split natural language only at contrast/statement boundaries. */
    private static function objective_clauses( string $objective ): array {
        $text = trim( strtolower( $objective ) );
        if ( function_exists( 'remove_accents' ) ) { $text = remove_accents( $text ); }
        if ( '' === $text ) { return array(); }
        $parts = preg_split( '/(?:\b(?:ma|pero|però|tuttavia|but|however)\b|[;,\n]+)/iu', $text );
        return array_values( array_filter( array_map( 'trim', (array) $parts ), static fn($v)=>'' !== (string)$v ) );
    }

    private static function clause_has_destructive_term( string $clause ): bool {
        return (bool) preg_match( '/\b(?:elimina(?:re)?|cancella(?:re)?|rimuov(?:i|ere)|delete|remove|destroy|drop)\b/iu', $clause );
    }

    private static function clause_has_negated_destructive_term( string $clause ): bool {
        return (bool) preg_match(
            '/\b(?:non|senza|mai|no|never|without|do\s+not|don[’\']?t)\b.{0,64}\b(?:elimina(?:re)?|cancella(?:re)?|rimuov(?:i|ere)|delete|remove|destroy|drop)\b/iu',
            $clause
        );
    }

    /** A destructive natural-language route exists only in an affirmative clause. */
    private static function affirmative_destructive_clauses( string $objective ): array {
        $out = array();
        foreach ( self::objective_clauses( $objective ) as $clause ) {
            if ( ! self::clause_has_destructive_term( $clause ) ) { continue; }
            if ( self::clause_has_negated_destructive_term( $clause ) ) { continue; }
            $out[] = $clause;
        }
        return $out;
    }

    private static function destructive_constraint_only( string $objective ): bool {
        $has = false;
        foreach ( self::objective_clauses( $objective ) as $clause ) {
            if ( ! self::clause_has_destructive_term( $clause ) ) { continue; }
            $has = true;
            if ( ! self::clause_has_negated_destructive_term( $clause ) ) { return false; }
        }
        return $has;
    }

    /** Extract the explicit target from the same affirmative destructive clause. */
    private static function affirmative_destructive_target( string $objective ): string {
        foreach ( self::affirmative_destructive_clauses( $objective ) as $clause ) {
            if ( preg_match( '~\b(public_html(?:[\\/][^\s,;]+)?)\b~iu', $clause, $m ) ) { return trim( (string) $m[1] ); }
            if ( preg_match( '~(?<![A-Za-z0-9_])((?:[A-Za-z]:[\\/]|/|\.\.?[\\/])[^\s,;]+)~u', $clause, $m ) ) { return trim( (string) $m[1] ); }
            if ( preg_match( '/\b([A-Za-z0-9_.-]+\.[A-Za-z0-9]{1,16})\b/u', $clause, $m ) ) { return trim( (string) $m[1] ); }
            if ( preg_match( '/\b(?:elimina(?:re)?|cancella(?:re)?|rimuov(?:i|ere)|delete|remove|destroy|drop)\b\s+(?:(?:il|la|lo|i|le|the)\s+)?(?:(?:file|cartella|directory|path|percorso)\s+)?(?:(?:da|di|su|from)\s+)?([^\s,;]+)/iu', $clause, $m ) ) {
                $candidate = trim( (string) $m[1], " \t\n\r\0\x0B\"'`" );
                if ( ! in_array( strtolower($candidate), array('file','files','cartella','cartelle','directory','path','percorso'), true ) ) { return $candidate; }
            }
        }
        return '';
    }

    private static function ir_candidates( array $envelope ): array {
        $candidates = array();
        $intent = trim( (string) ( $envelope['intent'] ?? '' ) );
        if ( '' !== $intent ) { $candidates[] = $intent; }
        // Objective is audit context only; it never supplies a route candidate.
        $domain = self::segment( $envelope['domain'] ?? '' );
        $entity = self::segment( $envelope['entity'] ?? '' );
        $operation = self::segment( $envelope['operation'] ?? '' );
        $facet = self::segment( $envelope['facet'] ?? '' );
        $goal = self::segment( $envelope['goal'] ?? '' );
        $push = static function ( array $parts ) use ( &$candidates ): void {
            $parts = array_values( array_filter( $parts, static fn($v)=>'' !== (string)$v ) );
            if ( $parts ) { $candidates[] = implode( '.', $parts ); }
        };
        if ( '' !== $goal ) {
            $push( array($domain,$entity,$facet,$goal) );
            $push( array($domain,$entity,$goal) );
            $push( array($domain,$facet,$goal) );
            $push( array($domain,$goal) );
        }
        if ( '' !== $operation ) {
            // Current browser IR is domain.operation.facet (for example browser.tabs.switch).
            // Keep the older facet-before-operation candidates after it for compatibility.
            $push( array($domain,$entity,$operation,$facet) );
            $push( array($domain,$operation,$facet) );
            $push( array($entity,$operation,$facet) );
            $push( array($domain,$entity,$facet,$operation) );
            $push( array($domain,$entity,$operation) );
            $push( array($domain,$facet,$operation) );
            $push( array($domain,$operation) );
            $push( array($entity,$facet,$operation) );
            // A model that already knows the concrete operation must not need to
            // rediscover a capability name. The operation-only candidate allows
            // the resident contract to resolve a unique route/action directly.
            if ( '' === $entity && '' === $domain ) { $push( array($operation) ); }
        }
        return array_values( array_unique( array_filter( $candidates, static fn($v)=>'' !== trim((string)$v) ) ) );
    }

    private static function targets( $value ): array {
        if ( null === $value || '' === $value ) { return array(); }
        $items = is_array( $value ) ? $value : array( $value );
        $out = array();
        foreach ( $items as $item ) {
            if ( is_int( $item ) || ( is_string( $item ) && preg_match( '/\A[0-9]+\z/', $item ) ) ) { $item = (int) $item; }
            if ( is_scalar( $item ) && '' !== (string) $item && ! in_array( $item, $out, true ) ) { $out[] = $item; }
        }
        return $out;
    }

    private static function lookup_route_action_compat( string $intent, array $command_routes ): ?array {
        static $hot = null;
        static $tool_to_capability = null;
        if ( null === $hot ) {
            $path = self::root() . 'contract/action-hot-index.php';
            $loaded = is_readable( $path ) ? require $path : array();
            $hot = is_array( $loaded ) ? $loaded : array();
        }
        $raw = self::normalize_intent( $intent );
        if ( '' === $raw ) { return null; }
        foreach ( array( 'control.', 'wordpress.', 'woocommerce.' ) as $prefix ) {
            if ( 0 === strpos( $raw, $prefix ) ) { $raw = substr( $raw, strlen( $prefix ) ); break; }
        }
        $explicit = array(
            'term.create'=>'/taxonomy-manage|create', 'term.assign'=>'/taxonomy-manage|assign', 'term.update'=>'/taxonomy-manage|update',
            'product.update'=>'/products-manage|update', 'product.bulk_update'=>'/products-manage|bulk_update',
            'cache.flush_all'=>'/cache-manage|flush_all', 'database.execute'=>'/database-manage|execute',
            'files.patch_file'=>'/files-manage|patch_file', 'file.patch_file'=>'/files-manage|patch_file',
            'read_file'=>'/files-manage|read', 'file.read_file'=>'/files-manage|read', 'files.read_file'=>'/files-manage|read',
            'list_file'=>'/files-manage|list', 'list_files'=>'/files-manage|list', 'file.list_files'=>'/files-manage|list', 'files.list_files'=>'/files-manage|list',
            'find_file'=>'/files-manage|search_name', 'find_files'=>'/files-manage|search_name', 'search_file'=>'/files-manage|search_name', 'search_files'=>'/files-manage|search_name',
            'find_file_by_name'=>'/files-manage|search_name', 'search_file_by_name'=>'/files-manage|search_name',
            'find_content'=>'/files-manage|search_content', 'find_file_content'=>'/files-manage|search_content', 'search_file_content'=>'/files-manage|search_content',
            'list_plugins'=>'/plugins-manage|list', 'plugin.list_plugins'=>'/plugins-manage|list', 'plugins.list_plugins'=>'/plugins-manage|list', 'plugin.list'=>'/plugins-manage|list', 'plugins.list'=>'/plugins-manage|list',
            'list_themes'=>'/themes-manage|list', 'theme.list_themes'=>'/themes-manage|list', 'themes.list_themes'=>'/themes-manage|list', 'theme.list'=>'/themes-manage|list', 'themes.list'=>'/themes-manage|list',
            'seo.regenerate_sitemap'=>'/seo-manage|regenerate_sitemap'
        );
        $key = $explicit[ $raw ] ?? '';
        if ( '' === $key ) {
            $route_action = (array) ( $hot['route_action'] ?? array() );
            $candidate = str_replace( '.', '_', $raw );
            $routes = array_keys( (array) ( $hot['route_tools'] ?? array() ) );
            usort( $routes, static fn( $a, $b ) => strlen( (string) $b ) <=> strlen( (string) $a ) );
            foreach ( $routes as $route ) {
                $slug = str_replace( '-', '_', trim( (string) $route, '/' ) );
                if ( 0 === strpos( $candidate, $slug . '_' ) ) {
                    $action = substr( $candidate, strlen( $slug ) + 1 );
                    $probe = '/' . trim( (string) $route, '/' ) . '|' . $action;
                    if ( isset( $route_action[ $probe ] ) ) { $key = $probe; break; }
                }
            }
            // If the caller supplied an exact operation (for example
            // patch_plugin_file), resolve it directly when it exists on one and
            // only one canonical route. This is resident self-knowledge: the
            // model does not need a capability-search round trip just to learn a
            // name the server already owns.
            if ( '' === $key && '' !== $candidate ) {
                $matches = array();
                foreach ( $route_action as $probe => $_tool ) {
                    $parts = explode( '|', (string) $probe, 2 );
                    if ( 2 === count( $parts ) && $candidate === str_replace( '-', '_', (string) $parts[1] ) ) { $matches[] = (string) $probe; }
                }
                if ( 1 === count( $matches ) ) { $key = $matches[0]; }
            }
        }
        if ( '' === $key ) { return null; }
        $tool = (string) ( $hot['route_action'][ $key ] ?? '' );
        if ( '' === $tool ) { return null; }
        if ( null === $tool_to_capability ) { $tool_to_capability = array(); }
        // Every generated route/action tool has a deterministic legacy capability
        // id: legacy.<domain>.<route>.<action>. Derive it from the hot contract
        // first so control.* routing never depends on loading/searching a runtime
        // capability registry. Registry lookup remains compatibility-only.
        $meta = is_array( $hot['tools'][ $tool ] ?? null ) ? (array) $hot['tools'][ $tool ] : array();
        $domain_slug = str_replace( '_', '-', preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) ( $meta['domain'] ?? '' ) ) ) );
        $route_slug = str_replace( '_', '-', preg_replace( '/[^a-z0-9_\-]/', '', strtolower( trim( (string) ( $meta['route'] ?? '' ), '/' ) ) ) );
        $action_slug = str_replace( '_', '-', preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) ( $meta['action'] ?? '' ) ) ) );
        $derived = ( '' !== $domain_slug && '' !== $route_slug && '' !== $action_slug )
            ? 'legacy.' . $domain_slug . '.' . $route_slug . '.' . $action_slug
            : '';
        $capability = '' !== $derived && isset( $command_routes['exact']['capability'][ $derived ] ) ? $derived : '';
        // Compatibility-only direct tools are also resolved through the one
        // Unified Operation Index. The capability authority exports source.tool_name
        // as an exact alias, so no legacy Capability Registry materialization is needed.
        if ( '' === $capability && isset( $tool_to_capability[ $tool ] ) ) { $capability = (string) $tool_to_capability[ $tool ]; }
        if ( '' === $capability && class_exists( 'PRSTUDIO_UC_Complete_Runtime_Registry' ) ) {
            try {
                $u = PRSTUDIO_UC_Complete_Runtime_Registry::search_unified( $tool, array('kinds'=>array('capabilities'),'roles'=>array('execute'),'limit'=>4,'per_kind_limit'=>4,'hydrate_limit'=>8) );
                foreach ( (array) ( $u['grouped']['capabilities'] ?? array() ) as $candidate_cap ) {
                    if ( ! is_array( $candidate_cap ) || empty( $candidate_cap['id'] ) ) { continue; }
                    $candidate_id = (string) $candidate_cap['id'];
                    if ( (string)($candidate_cap['source']['tool_name']??'') === $tool && isset( $command_routes['exact']['capability'][ $candidate_id ] ) ) { $capability = $candidate_id; $tool_to_capability[ $tool ] = $candidate_id; break; }
                }
            } catch ( Throwable $ignored ) {}
        }
        $route = (array) ( $command_routes['exact']['capability'][ $capability ] ?? array() );
        if ( '' === $capability || ! $route ) { return null; }
        return array( 'intent'=>$capability, 'route'=>$route, 'match'=>'route_action_compat', 'route_action'=>$key, 'tool_name'=>$tool );
    }

    private static function lookup_complete_runtime_registry( string $intent ): ?array {
        if ( ! class_exists( 'PRSTUDIO_UC_Complete_Runtime_Registry' ) ) { return null; }
        $raw = trim( $intent );
        $normalized = self::normalize_intent( $raw );
        foreach ( array_values( array_unique( array_filter( array( $raw, $normalized ), static fn($v)=>'' !== trim((string)$v) ) ) ) as $candidate ) {
            if ( ! PRSTUDIO_UC_Complete_Runtime_Registry::has( 'commands', (string) $candidate ) ) { continue; }
            $meta = PRSTUDIO_UC_Complete_Runtime_Registry::routing( 'commands', (string) $candidate );
            $kind = (string) ( $meta['kind'] ?? '' );
            $operation_id = (string) ( $meta['operation_id'] ?? '' );
            if ( '' === $kind || '' === $operation_id ) { continue; }
            $route = array(
                'kind'=>$kind,
                'executor_lane'=>(string) ( $meta['executor'] ?? '' ),
                'opcode'=>(int) ( $meta['opcode'] ?? 0 ),
                'route_cost'=>(int) ( $meta['route_cost'] ?? 0 ),
                'verification'=>(string) ( $meta['verification'] ?? 'inline' ),
            );
            if ( null !== ( $meta['read_only'] ?? null ) ) { $route['read_only'] = (bool) $meta['read_only']; }
            if ( ! empty( $meta['target_arg'] ) ) { $route['target_arg'] = (string) $meta['target_arg']; }
            if ( 'builtin' === $kind ) { $route['handler'] = $operation_id; }
            elseif ( 'tool' === $kind ) { $route['tool'] = $operation_id; }
            elseif ( 'capability' === $kind ) { $route['capability'] = $operation_id; }
            elseif ( 'workflow' === $kind ) { $route['workflow_id'] = $operation_id; }
            else { $route['id'] = $operation_id; }
            return array( 'intent'=>(string)$candidate, 'route'=>$route, 'match'=>'complete_runtime_registry' );
        }
        return null;
    }

    private static function lookup( string $intent ): ?array {
        $data = self::runtime_routes();
        $raw = trim( $intent );
        $normalized = self::normalize_intent( $raw );
        $routes = (array) ( $data['routes'] ?? array() );
        if ( isset( $routes[ $raw ] ) ) { return array( 'intent'=>$raw, 'route'=>(array)$routes[$raw], 'match'=>'canonical' ); }
        if ( isset( $routes[ $normalized ] ) ) { return array( 'intent'=>$normalized, 'route'=>(array)$routes[$normalized], 'match'=>'canonical_normalized' ); }
        $aliases = (array) ( $data['aliases'] ?? array() );
        if ( isset( $aliases[ $normalized ], $routes[ $aliases[ $normalized ] ] ) ) {
            $canonical = (string) $aliases[ $normalized ];
            return array( 'intent'=>$canonical, 'route'=>(array)$routes[$canonical], 'match'=>'alias' );
        }
        foreach ( array( 'capability','workflow','tool' ) as $kind ) {
            $exact = (array) ( $data['exact'][ $kind ] ?? array() );
            if ( isset( $exact[ $raw ] ) ) { return array( 'intent'=>$raw, 'route'=>(array)$exact[$raw], 'match'=>'exact_'.$kind ); }
            if ( isset( $exact[ $normalized ] ) ) { return array( 'intent'=>$normalized, 'route'=>(array)$exact[$normalized], 'match'=>'exact_'.$kind.'_normalized' ); }
        }
        foreach (array_unique(array($raw,$normalized)) as $candidate) {
            $workflow=self::workflow_route($candidate,'workflow');
            if ($workflow) { return array('intent'=>$candidate,'route'=>$workflow,'match'=>'exact_workflow'); }
        }
        $complete = self::lookup_complete_runtime_registry( $raw );
        if ( null !== $complete ) { return $complete; }
        return self::lookup_route_action_compat( $normalized, $data );
    }

    private static function lookup_structured_operation( array $envelope ): ?array {
        $operation = self::segment( $envelope['operation'] ?? '' );
        if ( '' === $operation ) { return null; }
        $entity = self::segment( $envelope['entity'] ?? '' );
        $domain = self::segment( $envelope['domain'] ?? '' );
        // Structured entity ownership is generated from the Local Authority.
        // Do not maintain a second semantic entity map in PHP.
        static $entity_routes = null;
        if ( null === $entity_routes ) {
            $entity_routes = array();
            $map_path = self::root() . 'contract/unified-operation-index-v1/structured-entity-routes.json';
            $decoded = is_readable( $map_path ) ? json_decode( (string) file_get_contents( $map_path ), true ) : null;
            if ( is_array( $decoded ) && 'rpsuite.structured-entity-routes.v1' === (string) ( $decoded['schema_version'] ?? '' ) ) {
                foreach ( (array) ( $decoded['aliases'] ?? array() ) as $alias => $route ) {
                    $alias = self::segment( (string) $alias );
                    $route = '/' . trim( (string) $route, '/' );
                    if ( '' !== $alias && preg_match( '#^/[a-z0-9-]+-manage$#', $route ) ) { $entity_routes[ $alias ] = $route; }
                }
            }
        }
        $route_hint = (string) ( $entity_routes[ $entity ] ?? '' );
        if ( '/files-manage' === $route_hint ) { $operation = self::filesystem_operation_alias( $operation ); }
        if ( '' === $route_hint && isset( $entity_routes[ $entity ] ) ) { $route_hint = (string) $entity_routes[ $entity ]; }
        if ( '' === $route_hint ) { return null; }
        if ( '/files-manage' === $route_hint ) { $operation = self::filesystem_operation_alias( $operation ); }
        static $hot = null;
        if ( null === $hot ) {
            $path = self::root() . 'contract/action-hot-index.php';
            $loaded = is_readable( $path ) ? require $path : array();
            $hot = is_array( $loaded ) ? $loaded : array();
        }
        $probe = $route_hint . '|' . $operation;
        if ( ! isset( $hot['route_action'][ $probe ] ) ) { return null; }
        // Reuse the canonical route/action compatibility resolver so capability
        // IDs, opcodes and executor metadata stay generated from one contract.
        return self::lookup_route_action_compat( str_replace('-', '_', trim($route_hint,'/')) . '_' . $operation, self::runtime_routes() );
    }

    /**
     * An explicit operation id is authoritative structured input. Resolve it
     * before objective text or semantic compatibility so a caller that already
     * selected `legacy.browser.frontend-manage.playwright-new-page` cannot be
     * silently rerouted to a nearby action such as console_log. Family tools
     * also preserve their explicit `args.action` sub-action.
     */
    private static function lookup_explicit_operation( array $envelope ): ?array {
        $raw = trim( (string) ( $envelope['operation'] ?? '' ) );
        if ( '' === $raw ) { return null; }
        $workflow = self::workflow_route($raw, (string)($envelope['operation_kind'] ?? ''));
        if ($workflow) {
            return array('intent'=>$raw,'route'=>$workflow,'match'=>'explicit_operation_kind_workflow');
        }
        $data = self::runtime_routes();
        $normalized = self::normalize_intent( $raw );
        $declared=(string)($envelope['operation_kind']??'');if($declared&&isset($data['exact'][$declared][$raw]))return array('intent'=>$raw,'route'=>(array)$data['exact'][$declared][$raw],'match'=>'explicit_operation_kind_'.$declared);
        if ( preg_match('/^rpconnector_(.+_manage)$/', self::segment($raw), $family) ) {
            $family_args = (array)($envelope['args']??$envelope['params']??array());
            $family_action = self::segment((string)($family_args['action']??''));
            if ( '' === $family_action ) { return null; }
            $resolved = self::lookup_route_action_compat($family[1].'_'.$family_action, $data);
            if ( $resolved ) { $resolved['match']='explicit_family_action'; }
            return $resolved;
        }

        $routes = (array) ( $data['routes'] ?? array() );
        foreach ( array( $raw, $normalized ) as $candidate ) {
            if ( '' !== $candidate && isset( $routes[ $candidate ] ) ) {
                return array( 'intent'=>$candidate, 'route'=>(array)$routes[$candidate], 'match'=>'explicit_operation_route' );
            }
        }
        foreach ( array( 'capability', 'workflow', 'tool' ) as $kind ) {
            $exact = (array) ( $data['exact'][ $kind ] ?? array() );
            foreach ( array( $raw, $normalized ) as $candidate ) {
                if ( '' !== $candidate && isset( $exact[ $candidate ] ) ) {
                    return array( 'intent'=>$candidate, 'route'=>(array)$exact[$candidate], 'match'=>'explicit_operation_exact_' . $kind );
                }
            }
        }

        if ('' === $declared || 'workflow' === $declared) {
            foreach (array_unique(array($raw,$normalized)) as $candidate) {
                $workflow=self::workflow_route($candidate,'workflow');
                if ($workflow) { return array('intent'=>$candidate,'route'=>$workflow,'match'=>'explicit_operation_exact_workflow'); }
            }
        }

        // Public family tools such as rpconnector_frontend_manage carry the
        // concrete action in args.action. Derive the exact canonical
        // route/action instead of allowing objective similarity to pick the
        // first/nearest member of the family.
        $args = is_array( $envelope['args'] ?? null ) ? (array) $envelope['args'] : ( is_array( $envelope['params'] ?? null ) ? (array) $envelope['params'] : array() );
        $action = self::segment( (string) ( $args['action'] ?? '' ) );
        $operation = self::segment( $raw );
        if ( '' !== $action && preg_match( '/^rpconnector_(.+_manage)$/', $operation, $m ) ) {
            $route_slug = str_replace( '_', '-', (string) $m[1] );
            $compat = self::lookup_route_action_compat( str_replace( '-', '_', $route_slug ) . '_' . $action, $data );
            if ( null !== $compat ) {
                $compat['match'] = 'explicit_family_action';
                return $compat;
            }
        }
        return null;
    }

    private static function lookup_ir( array $envelope ): ?array {
        $explicit = self::lookup_explicit_operation( $envelope );
        if ( null !== $explicit ) { $explicit['ir_candidate'] = (string)($envelope['operation']??''); return $explicit; }
        $structured = self::lookup_structured_operation( $envelope );
        if ( null !== $structured ) { $structured['ir_candidate'] = (string)($envelope['operation']??''); return $structured; }
        if ( preg_match('/^rpconnector_.+_manage$/', self::segment((string)($envelope['operation']??''))) ) { return null; }
        foreach ( self::ir_candidates( $envelope ) as $candidate ) {
            $found = self::lookup( $candidate );
            if ( null !== $found ) { $found['ir_candidate'] = $candidate; return $found; }
        }
        return null;
    }

    /** Translate public filesystem alias argument names to the executor contract. */
    private static function normalize_filesystem_arguments( string $canonical, array $arguments ): array {
        if ( 'legacy.data-storage.files-manage.search-name' === $canonical ) {
            if ( ! array_key_exists( 'search', $arguments ) && array_key_exists( 'name', $arguments ) ) {
                $arguments['search'] = $arguments['name'];
            }
            unset( $arguments['name'] );
        } elseif ( 'legacy.data-storage.files-manage.search-content' === $canonical ) {
            if ( ! array_key_exists( 'search', $arguments ) ) {
                foreach ( array( 'query', 'needle' ) as $key ) {
                    if ( array_key_exists( $key, $arguments ) ) { $arguments['search'] = $arguments[$key]; unset( $arguments[$key] ); break; }
                }
            }
        }
        return $arguments;
    }

    private static function apply_targets( array $arguments, array $targets, array $route, string $canonical = '' ): array {
        if ( ! $targets ) { return $arguments; }
        $key = (string) ( $route['target_arg'] ?? '' );
        // Generated legacy filesystem capabilities use `path`, even when the
        // compatibility route does not repeat target_arg metadata. Falling back
        // to `id` makes strict read/write/patch schemas reject otherwise-valid
        // calls, which was reproducible in live use.
        if ( '' === $key && 0 === strpos( $canonical, 'legacy.data-storage.files-manage.' ) ) { $key = 'path'; }
        if ( '' !== $key && ! array_key_exists( $key, $arguments ) ) {
            $arguments[ $key ] = ! empty( $route['batch'] ) || count( $targets ) > 1 ? $targets : $targets[0];
            return $arguments;
        }
        if ( ! isset( $arguments['ids'] ) && ! isset( $arguments['id'] ) && ! isset( $arguments['object_ids'] ) && ! isset( $arguments['product_ids'] ) && !isset($arguments['post_id']) && !isset($arguments['object_id']) && !isset($arguments['term_id']) ) {
            if ( count( $targets ) > 1 ) { $arguments['ids'] = $targets; }
            else { $arguments['id'] = $targets[0]; }
        }
        return $arguments;
    }

    /** Route semantic/storage Agency actions through their actual WordPress executor. */
    private static function agency_action_route( string $action, string $strategy = '', array $meta = array() ): ?array {
        $action = strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', $action ) );
        $strategy = strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', $strategy ) );
        if ( '' === $action || ! in_array( $strategy, array( 'wordpress_backend_plan', 'wordpress_storage' ), true ) ) { return null; }
        $read_only = ! empty( $meta['read_only'] );
        $destructive = ! empty( $meta['destructive'] );
        return array(
            'intent'=>$action,
            'route'=>array(
                'kind'=>'builtin','handler'=>'agency_action_execute',
                'defaults'=>array('agency_action'=>$action,'execution_mode'=>'run'),
                'executor_lane'=>'wordpress_native','route_cost'=>18,
                'read_only'=>$read_only,'destructive'=>$destructive,
                'site_effect'=>$read_only?'read':($destructive?'delete':'write'),
                'runtime_effect'=>$read_only?'read':'write',
            ),
            'match'=>'unified_agency_action',
        );
    }

    private static function route_meta( array $route ): array {
        return array(
            'opcode'=>(int)($route['opcode']??0),
            'executor_lane'=>(string)($route['executor_lane']??'internal_resolver'),
            'route_cost'=>(int)($route['route_cost']??80),
            // Effect metadata must survive compilation. The MCP admission layer
            // uses this to enforce a caller's explicit read-only lock before a
            // primitive can execute, so a semantic routing mistake can never
            // promote an inspection request into a write.
            'read_only'=>(bool)($route['read_only']??false),
            'destructive'=>(bool)($route['destructive']??false),
            // Preserve the route's mutation contract separately from site_effect.
            // Browser session mutations such as opening/navigating a tab do not
            // mutate WordPress/site data, so their site_effect is intentionally
            // `read`; they are still replay-sensitive runtime mutations.
            'mutation'=>(bool)($route['mutation']??false),
            'site_effect'=>(string)($route['site_effect']??''),
            'runtime_effect'=>(string)($route['runtime_effect']??''),
        );
    }

    private const STEP_BINDING = '/\A\$steps\.(\d+)\.([^.]+(?:\.[^.]+)*)\z/';

    private static function build_dag( array $steps ): array {
        $nodes = array(); $node_ids = array();
        foreach ( array_keys(array_values($steps)) as $i ) { $node_ids['n'.$i] = true; }
        foreach ( array_values($steps) as $i=>$step ) {
            $deps = array();
            foreach ( (array)($step['bindings']??array()) as $expr ) {
                if ( ! is_string($expr) || ! preg_match(self::STEP_BINDING,$expr,$m) ) {
                    return array('valid'=>false,'error'=>'compound_binding_invalid','step'=>$i,'binding'=>(string)$expr,'nodes'=>$nodes,'waves'=>array());
                }
                $dep='n'.(int)$m[1];
                if ( ! isset($node_ids[$dep]) ) { return array('valid'=>false,'error'=>'compound_dependency_out_of_range','step'=>$i,'dependency'=>$dep,'nodes'=>$nodes,'waves'=>array()); }
                $deps[]=$dep;
            }
            foreach ( (array)($step['depends_on']??array()) as $dep ) {
                if ( is_int($dep) || preg_match( '/\A[0-9]+\z/', (string)$dep ) ) { $dep_id='n'.(int)$dep; }
                elseif ( preg_match('/^n\d+$/',(string)$dep) ) { $dep_id=(string)$dep; }
                else { return array('valid'=>false,'error'=>'compound_dependency_invalid','step'=>$i,'dependency'=>(string)$dep,'nodes'=>$nodes,'waves'=>array()); }
                if ( ! isset($node_ids[$dep_id]) ) { return array('valid'=>false,'error'=>'compound_dependency_out_of_range','step'=>$i,'dependency'=>$dep_id,'nodes'=>$nodes,'waves'=>array()); }
                $deps[]=$dep_id;
            }
            $deps=array_values(array_unique($deps));
            if ( in_array('n'.$i,$deps,true) ) { return array('valid'=>false,'error'=>'compound_dependency_self_cycle','step'=>$i,'nodes'=>$nodes,'waves'=>array()); }
            $nodes[] = array(
                'id'=>'n'.$i,'index'=>$i,'depends_on'=>$deps,
                'opcode'=>(int)($step['opcode']??0),'intent'=>(string)($step['intent']??''),
                'kind'=>(string)($step['kind']??''),'executor_lane'=>(string)($step['executor_lane']??'internal_resolver'),
                'route_cost'=>(int)($step['route_cost']??80),
            );
        }
        $waves = array(); $done = array(); $remaining = $nodes;
        while ( $remaining ) {
            $wave = array(); $next = array();
            foreach ( $remaining as $node ) {
                $ready = true;
                foreach ( $node['depends_on'] as $dep ) { if ( ! isset($done[$dep]) ) { $ready=false; break; } }
                if ( $ready ) { $wave[]=$node['id']; } else { $next[]=$node; }
            }
            if ( ! $wave ) { return array('valid'=>false,'error'=>'compound_dependency_cycle','nodes'=>$nodes,'waves'=>$waves); }
            foreach ( $wave as $id ) { $done[$id]=true; }
            $waves[]=$wave; $remaining=$next;
        }
        return array('valid'=>true,'nodes'=>$nodes,'waves'=>$waves,'parallelizable_waves'=>count(array_filter($waves,static fn($w)=>count($w)>1)));
    }

    /** Compile one RpSuite 2.0.0 Command IR without executing it. */
    private static function looks_like_browser_objective( string $objective ): bool {
        $text = self::normalize_intent( $objective );
        if ( '' === $text ) { return false; }
        // Native ownership must win even when a WordPress mutation mentions an
        // external product such as Search Console or Google Ads. In 2.0.0 this
        // check happened after browser-app detection, so "modify this plugin for
        // Search Console" was incorrectly stolen by the Browser Agent.
        // Determine ownership from affirmative clauses only. A protected native
        // object in "non modificare WooCommerce" is not the edit target.
        $ownership_clauses = preg_split('/[,;!?]+|\s+(?:e|ma|mentre|and|but)\s+/iu', $objective) ?: array($objective);
        $ownership_parts = array();
        foreach ( $ownership_clauses as $clause ) {
            $clause = self::normalize_intent( (string) $clause );
            $clause = (string) preg_replace('/\b(?:non|senza|do not|without)\s+(?:modificare|modifica|aggiornare|aggiorna|cambiare|cambia|eliminare|elimina|modify|change|edit|delete)\b.*$/u', '', $clause);
            if ( '' !== trim( $clause ) ) { $ownership_parts[] = trim( $clause ); }
        }
        $ownership_text = implode(' ', $ownership_parts);
        $native_markers = array('wordpress','woocommerce','plugin','tema','theme','prodotto','prodotti','ordine','ordini','coupon','seo','database','mysql','file','filesystem','cache','sitemap','robots.txt','backup','utente','post','articolo','pagina wordpress','tassonomia','taxonomy','marchio','brand','wp-content','wp-config');
        $native_verbs = array('modifica','modificare','aggiorna','aggiornare','scrivi','scrivere','salva','salvare','aggiungi','aggiungere','inserisci','inserire','patch','patcha','correggi','correggere','rendi permanente','mantieni','elimina','rimuovi','crea','leggi','ispeziona','verifica');
        $has_native = false; $has_native_verb = false;
        foreach ( $native_markers as $marker ) { if ( false !== strpos( $ownership_text, $marker ) ) { $has_native = true; break; } }
        foreach ( $native_verbs as $verb ) { if ( false !== strpos( $ownership_text, $verb ) ) { $has_native_verb = true; break; } }
        if ( $has_native && $has_native_verb ) { return false; }
        $browser_apps = array('ga4','google ads','ads google','google search console','search console','google analytics','analytics google','meta business suite','facebook ads','linkedin campaign manager','canva','shopify admin','stripe dashboard');
        foreach ( $browser_apps as $signal ) { if ( false !== strpos( $ownership_text, $signal ) ) { return true; } }
        // Native ownership also wins before generic URL/browser words. A WordPress,
        // WooCommerce, filesystem, database, SEO or cache command must not be
        // stolen merely because its objective also contains a URL or "pagina".
        if ( $has_native ) { return false; }
        $browser_strong = array('http ', 'https ', 'browser', 'pagina web', 'clicca', 'click', 'naviga', 'vai su', 'screenshot', 'schermata', 'snapshot', 'digita', 'compila il campo', 'scrivi testo nel campo', 'scrivi nel campo', 'apri il sito', 'apri sito', 'visita il sito', 'visita sito', 'premi', 'cerca sul web', 'ricerca sul web', 'web research');
        foreach ( $browser_strong as $signal ) { if ( false !== strpos( $text, $signal ) ) { return true; } }
        return false;
    }

    /** Preserve every caller-supplied precision hint when the browser is used as
     *  a contextualization/external-UI lane. The zero-context contract means the
     *  server may add context, never discard context the caller already supplied. */
    private static function browser_command_arguments( array $envelope, string $objective ): array {
        $out = array( 'objective'=>$objective, 'task_objective'=>$objective );
        foreach ( array( 'domain','entity','operation','facet','goal','intent','targets','target','args','params','commands','dry_run' ) as $key ) {
            if ( array_key_exists( $key, $envelope ) ) { $out[$key] = $envelope[$key]; }
        }
        // Browser tasks must not guess the site's frontend URL from the current
        // tab. Supply authoritative WordPress site identity to the resident
        // browser compiler so a request for Home/baseline opens the frontend
        // even when the agent currently owns an wp-admin tab.
        if ( function_exists( 'home_url' ) ) { $out['site_url'] = (string) home_url( '/' ); }
        return $out;
    }

    /** Build the durable acceptance contract for user-visible frontend changes. */
    private static function visual_change_contract( string $objective, array $targets = array() ): ?array {
        $text = self::normalize_intent( $objective );
        if ( '' === $text ) { return null; }
        $visual = (bool) preg_match('/\b(?:screenshot|schermata|visual|visiv|stile|style|css|layout|render|renderizz|aspetto)\w*/u', $text);
        $change = (bool) preg_match('/\b(?:deve\s+diventare|rend(?:i|ere)|uniforma|allinea|uguale\s+a|identic[oa]|come|sistema|corregg|modific|cambia|match)\w*/u', $text);
        if ( ! $visual || ! $change ) { return null; }

        $labels = array_values( array_filter( array_map( static fn($v)=>trim((string)$v), $targets ), static fn($v)=>'' !== $v ) );
        $target = (string) ( $labels[0] ?? '' );
        $reference = (string) ( $labels[1] ?? '' );
        if ( ( '' === $target || '' === $reference ) && preg_match('/(?:^|[,;.]\s*)([^,;.!?]{2,80}?)\s+(?:deve\s+diventare|deve\s+essere|rend(?:i|ere)[^,;.!?]{0,24}?|uniforma[^,;.!?]{0,24}?|allinea[^,;.!?]{0,24}?)\s+(?:come|uguale\s+a|identic[oa]\s+a)\s+([^,;.!?]{2,80})/iu', $objective, $m) ) {
            $target = trim( (string) $m[1], " \t\n\r\0\x0B\"'`" );
            $reference = trim( (string) $m[2], " \t\n\r\0\x0B\"'`" );
        }
        if ( ( '' === $target || '' === $reference ) && preg_match_all('/[\"“”«»]([^\"“”«»]{2,80})[\"“”«»]/u', $objective, $m) && count($m[1]) >= 2 ) {
            $target = '' !== $target ? $target : trim( (string) $m[1][0] );
            $reference = '' !== $reference ? $reference : trim( (string) $m[1][1] );
        }
        $target = preg_replace('/^(?:su\s+(?:home|homepage|pagina)\s+)?/iu','',(string)$target);
        return array(
            'type'=>'visual_change',
            'target_label'=>trim((string)$target),
            'reference_label'=>trim((string)$reference),
            'target_binding_required'=>true,
            'visual_evidence_required'=>true,
            'before_evidence_required'=>true,
            'after_evidence_required'=>true,
            'rendered_postcondition_required'=>true,
            'artifact_creation_is_not_verification'=>true,
            'content_vs_presentation_classification_required'=>true,
            'mutation_must_follow_target_binding'=>true,
            'completion_requires_postcondition_pass'=>true,
            'screenshot_strategy'=>'focused_region_then_viewport_then_full_page',
        );
    }

    /**
     * Visual change requests always begin with rendered evidence and target
     * resolution.  A mutation attempt is never used as a discovery mechanism.
     */
    private static function objective_visual_change_preflight_route( string $objective, array $args = array(), array $targets = array() ): ?array {
        $contract = self::visual_change_contract( $objective, $targets );
        if ( null === $contract ) { return null; }
        $context = array_replace( $args, array(
            'objective'=>$objective,
            'task_objective'=>$objective,
            'targets'=>$targets,
            'read_only'=>true,
            'visual_task_contract'=>$contract,
            'preflight_mode'=>'visual_change_target_binding',
            'continuation_mode'=>'visual_before_bind_mutate_verify',
        ) );
        return array(
            'compiled'=>true,'compiler_version'=>self::VERSION,'kind'=>'tool',
            'tool'=>'prstudio_resident_preflight','intent'=>'objective.preflight.visual_change',
            'arguments'=>$context,'opcode'=>0,'executor_lane'=>'wordpress_native','route_cost'=>3,
            'objective_fallback'=>true,'continuation_expected'=>true,
            'completion_contract'=>$contract,
            'verification'=>'visual_before_and_rendered_postcondition','read_only'=>true,'destructive'=>false,
            'route_match'=>'visual_change_preflight_first','normal_discovery_round_trips'=>0,'discovery_count'=>0,
            'fallback_count'=>0,'route_resolution_calls'=>1,'single_execution_plane'=>true,
        );
    }

    /**
     * Site implementation objectives need authoritative rendered context before a
     * source mutation can be chosen safely. They are therefore routed to a bounded
     * observation task instead of being rejected or lexically guessed into an
     * unrelated mutating capability. ChatGPT remains the reasoning orchestrator and
     * can issue the exact native mutation in the next same-tool call from evidence.
     */
    private static function looks_like_site_implementation_objective( string $objective ): bool {
        $text = self::normalize_intent( $objective );
        if ( '' === $text ) { return false; }
        $verbs = array( 'implementa','implementare','crea','creare','aggiungi','aggiungere','inserisci','inserire','modifica','modificare','aggiorna','aggiornare','costruisci','costruire','build','implement','add','create','insert','update','change' );
        // An explicitly named native source is already enough evidence to keep
        // WordPress ownership; do not detour through rendered-page context merely
        // because an external app name happens to contain a UI-looking substring.
        $native_sources = array( 'plugin','tema wordpress','theme wordpress','file php','file wordpress','wp-content','wp-config','database','mysql' );
        $has_native_source = false;
        foreach ( $native_sources as $v ) { if ( false !== strpos( $text, $v ) ) { $has_native_source = true; break; } }
        if ( $has_native_source ) { return false; }
        $ui = array( 'carosello','carousel','badge','card','cards','layout','responsive','frontend','front end','interfaccia','catalogo','catalog','hero','banner','slider','scheda prodotto','product page','pagina prodotto','css','stile','styles','template','componente','component' );
        $site = array( 'sito','site','pagina','page','wordpress','woocommerce','catalogo','prodotto','product','tema','theme','frontend','front end' );
        $has_verb = false; $has_ui = false; $has_site = false;
        foreach ( $verbs as $v ) { if ( false !== strpos( $text, $v ) ) { $has_verb = true; break; } }
        foreach ( $ui as $v ) { if ( false !== strpos( $text, $v ) ) { $has_ui = true; break; } }
        foreach ( $site as $v ) { if ( false !== strpos( $text, $v ) ) { $has_site = true; break; } }
        return $has_verb && $has_ui && $has_site;
    }

    /**
     * Large multi-domain objectives must not be collapsed onto the first loud
     * keyword (for example "checkout") and must not force the model to discover
     * internal tools one by one.  Route them through one resident, read-only
     * preflight that inventories relevant capabilities/workflows/skills and
     * current WordPress/WooCommerce context before any mutation is selected.
     */
    private static function objective_requires_resident_preflight( string $objective ): bool {
        $text = self::normalize_intent( $objective );
        if ( '' === $text ) { return false; }
        $groups = 0;
        $patterns = array(
            '/\b(?:spedizion|shipping|free shipping|flat rate|gratuit)\w*/',
            '/\b(?:offert|sale|scont|discount|prezzo scontato)\w*/',
            '/\b(?:badge|carosello|carousel|card|archive|single product|scheda prodotto|frontend|layout)\w*/',
            '/\b(?:sitemap|robots(?:\.txt)?|seo|schema\.org|google)\w*/',
            '/\b(?:checkout|lcp|inp|cls|lighthouse|performance|prestazioni|javascript|coverage)\w*/',
            '/\b(?:tema|theme|plugin|file|css|php|template)\w*/',
        );
        foreach ( $patterns as $pattern ) { if ( preg_match( $pattern, $text ) ) { ++$groups; } }
        $asks_self_inventory = (bool) preg_match('/\b(?:conosci|inventari|inventory|prima.*(?:tool|strument|capabilit|skill)|know.*(?:tool|capabilit|skill))\w*/u', $text);
        $sequenced = (bool) preg_match('/\b(?:prima|poi|dopo|infine|successivamente|before|then|after|finally)\b/u', $text);
        return $groups >= 3 || ( $groups >= 2 && ( $asks_self_inventory || $sequenced ) );
    }

    private static function objective_checkout_is_deferred( string $objective ): bool {
        $text = self::normalize_intent( $objective );
        if ( false === strpos( $text, 'checkout' ) ) { return false; }
        return (bool) preg_match('/(?:dopo|poi|successivamente|infine|after|then|later)[^.!?]{0,220}checkout/u', $text);
    }

    /**
     * Remove concrete runtime targets from the sentence used only for executor
     * selection. The original objective and all caller arguments remain intact.
     * IDs, URLs and file names are evidence/targets; treating them as capability
     * vocabulary used to dilute exact action+entity coverage.
     */
    private static function objective_routing_query( string $objective ): string {
        $text = $objective;
        $text = preg_replace( '~https?://[^\s]+~i', ' ', (string) $text );
        $text = preg_replace( '~\b(?:[a-z0-9_.-]+[\\/])+[a-z0-9_.-]+\b~i', ' file ', (string) $text );
        $text = preg_replace( '/\b[a-z0-9_-]+\.(?:php|js|mjs|cjs|css|json|xml|html?|txt|md|ya?ml|sql|csv|zip|log)\b/i', ' file ', (string) $text );
        $text = preg_replace( '/\b\d+\b/', ' ', (string) $text );
        return trim( preg_replace( '/\s+/', ' ', (string) $text ) );
    }

    /**
     * Single-authority semantic resolver. This is a bounded local lookup in the
     * generated Unified Operation Index. Skills/workflows are advisory and are
     * deliberately excluded from executor selection.
     */
    private static function objective_registry_route( string $objective, array $envelope ): ?array {
        if ( ! class_exists( 'PRSTUDIO_UC_Complete_Runtime_Registry' ) ) { return null; }
        $query = self::objective_routing_query( $objective );
        if ( '' === $query ) { return null; }

        // Require action+entity-level evidence before any semantic executor
        // choice. A one-concept objective remains unresolved/fail-closed.
        $concept_count = class_exists( 'PRSTUDIO_UC_Action_Lexicon' )
            ? count( PRSTUDIO_UC_Action_Lexicon::query_concepts( $query ) )
            : 0;
        if ( $concept_count < 2 ) { return null; }

        try {
            $result = PRSTUDIO_UC_Complete_Runtime_Registry::search_unified( $query, array(
                'kinds'=>array('capabilities','wordpress_woocommerce_operations','commands','browser_actions'),
                'roles'=>array('execute'), 'limit'=>32, 'per_kind_limit'=>10, 'hydrate_limit'=>64,
            ) );
        } catch ( Throwable $ignored ) { return null; }
        $items = array();
        $grouped = is_array( $result['grouped'] ?? null ) ? (array) $result['grouped'] : array();
        foreach ( array('capabilities','wordpress_woocommerce_operations','commands','browser_actions') as $candidate_kind ) {
            foreach ( (array) ( $grouped[ $candidate_kind ] ?? array() ) as $candidate_item ) { if ( is_array( $candidate_item ) ) { $items[] = $candidate_item; } }
        }
        usort( $items, static fn( $a, $b ) => (int)($b['score']??0) <=> (int)($a['score']??0) );
        if ( ! $items ) { return null; }

        $browser_objective = self::looks_like_browser_objective( $objective );
        foreach ( $items as $item ) {
            if ( ! is_array( $item ) || empty( $item['id'] ) ) { continue; }
            $matched = (int) ( $item['matched_tokens'] ?? 0 );
            if ( $matched < 2 ) { continue; }
            $kind = (string) ( $item['kind'] ?? '' );
            $id = (string) $item['id'];
            $domain = strtolower( (string) ( $item['domain'] ?? '' ) );

            // Native WordPress/data ownership wins unless the objective is
            // explicitly a Browser objective.
            if ( ! $browser_objective && ( 'browser_actions' === $kind || 'browser' === $domain || 'browser_dom' === $domain ) ) { continue; }

            if ( 'capabilities' === $kind ) {
                $route = (array) ( self::runtime_routes()['exact']['capability'][ $id ] ?? array() );
                if ( $route ) {
                    return array('intent'=>$id,'route'=>$route,'match'=>'objective_unified_registry','registry_score'=>(int)($item['score']??0),'registry_query'=>$query);
                }
                continue;
            }

            if ( 'wordpress_woocommerce_operations' === $kind ) {
                $action = (string) ( $item['action'] ?? $id );
                $found = self::lookup_route_action_compat( $action, self::runtime_routes() );
                if ( null === $found ) { $found = self::lookup_route_action_compat( $id, self::runtime_routes() ); }
                if ( null === $found ) {
                    $found = self::agency_action_route( $action, (string)($item['strategy']??''), $item );
                }
                if ( null !== $found ) {
                    $found['match'] = 'objective_unified_registry';
                    $found['registry_score'] = (int)($item['score']??0); $found['registry_query'] = $query;
                    return $found;
                }
                continue;
            }

            if ( 'commands' === $kind ) {
                $found = self::lookup_complete_runtime_registry( $id );
                if ( null !== $found ) {
                    $found['match'] = 'objective_unified_registry';
                    $found['registry_score'] = (int)($item['score']??0); $found['registry_query'] = $query;
                    return $found;
                }
                continue;
            }

            if ( 'browser_actions' === $kind ) { continue; }
        }
        return null;
    }

    /** Deterministic filesystem resolver. Exact file intent outranks semantic discovery. */
    private static function objective_filesystem_route( string $objective ): ?array {
        $text = self::normalize_intent( $objective );
        if ( '' === $text ) { return null; }
        $path = self::filesystem_path_from_objective( $objective );
        $explicit_file_context = (bool) preg_match('/\b(?:file|files|filesystem|cartella|directory|path|percorso|wp-content|public_html|wp-config\.php|\.htaccess)\b/iu', $objective);
        // Site-relative URL paths are common in Browser/Search Console work and
        // must never become filesystem authority merely because they start with '/'.
        $external_web_context = (bool) preg_match('/\b(?:google search console|search console|gsc|google ads|google analytics|browser|chrome|pagina web|page|url|frontend|lighthouse|core web vitals|web vitals)\b/iu', $objective);
        if ( $external_web_context && ! $explicit_file_context ) { return null; }
        $file_context = '' !== $path || $explicit_file_context;
        if ( ! $file_context ) { return null; }

        $defaults = array();
        if ( '' !== $path ) { $defaults['path'] = $path; }

        // Negated destructive language is handled earlier by compile() and may
        // never become a delete route here.
        $positive = self::affirmative_destructive_clauses( $objective );
        if ( $positive ) {
            $joined = implode(' ', $positive);
            if ( preg_match('/\b(?:file vuoti|cartelle vuote|directory vuote|zero byte|0 byte|empty files|empty directories)\b/iu', $joined) ) {
                return self::route_with_defaults( self::lookup('legacy.data-storage.files-manage.cleanup-empty'), $defaults );
            }
            $target = self::affirmative_destructive_target( $objective );
            if ( ! isset( $defaults['path'] ) && '' !== $target ) { $defaults['path'] = $target; }
            return self::route_with_defaults( self::lookup('legacy.data-storage.files-manage.delete'), $defaults );
        }

        if ( preg_match('/\b(?:sostituisci|sostituire|rimpiazza|replace|patcha|patch|modifica|edit)\b/iu', $objective) ) {
            $defaults = array_merge( $defaults, self::filesystem_patch_literals( $objective ) );
            return self::route_with_defaults( self::lookup('legacy.data-storage.files-manage.patch-file'), $defaults );
        }
        if ( preg_match('/\b(?:scrivi|write|salva)\b/iu', $objective) ) {
            $content = self::filesystem_write_literal( $objective );
            if ( null !== $content ) { $defaults['content'] = $content; }
            return self::route_with_defaults( self::lookup('legacy.data-storage.files-manage.write-file'), $defaults );
        }
        if ( preg_match('/\b(?:hash|sha256|sha-256)\b/iu', $objective) ) {
            return self::route_with_defaults( self::lookup('legacy.data-storage.files-manage.hash'), $defaults );
        }
        if ( preg_match('/\b(?:stat|metadata|metadati|informazioni|info)\b/iu', $objective) ) {
            return self::route_with_defaults( self::lookup('legacy.data-storage.files-manage.stat'), $defaults );
        }
        if ( preg_match('/\b(?:trova|cerca|find|search)\b/iu', $objective) ) {
            return self::route_with_defaults( self::lookup('legacy.data-storage.files-manage.search-name'), array_merge($defaults, self::filesystem_search_name_arguments($objective)) );
        }
        if ( preg_match('/\b(?:elenca|lista|list|browse)\b/iu', $objective) ) {
            if ( ! isset($defaults['path']) ) { $defaults['path']='.'; }
            return self::route_with_defaults( self::lookup('legacy.data-storage.files-manage.list'), $defaults );
        }
        if ( preg_match('/\b(?:leggi|read|apri|mostra|show|cat)\b/iu', $objective) ) {
            return self::route_with_defaults( self::lookup('files.read'), $defaults );
        }
        return null;
    }

    /** Fail closed for recognized filesystem intents; never defer missing fields to semantic fallback. */
    private static function filesystem_missing_arguments( string $canonical, array $arguments ): array {
        $required = array(
            'files.read'=>array('path'),
            'legacy.data-storage.files-manage.read'=>array('path'),
            'legacy.data-storage.files-manage.list'=>array('path'),
            'legacy.data-storage.files-manage.search-name'=>array('path','search'),
            'legacy.data-storage.files-manage.search-content'=>array('path','search'),
            'legacy.data-storage.files-manage.hash'=>array('path'),
            'legacy.data-storage.files-manage.stat'=>array('path'),
            'legacy.data-storage.files-manage.write-file'=>array('path','content'),
            'legacy.data-storage.files-manage.patch-file'=>array('path','search','replace'),
            'legacy.data-storage.files-manage.delete'=>array('path'),
            'legacy.data-storage.files-manage.cleanup-empty'=>array('path'),
        );
        if ( ! isset($required[$canonical]) ) { return array(); }
        $missing=array();
        foreach ( $required[$canonical] as $key ) {
            if ( ! array_key_exists($key,$arguments) || ('content' !== $key && null !== $arguments[$key] && '' === trim((string)$arguments[$key])) || null === $arguments[$key] ) { $missing[]=$key; }
        }
        return $missing;
    }

    /** Extract an entity id only when the noun and number are adjacent evidence. */
    private static function objective_entity_id( string $objective, array $nouns ): int {
        $alts = implode( '|', array_map( static fn($v)=>preg_quote((string)$v, '/'), $nouns ) );
        if ( '' === $alts ) { return 0; }
        if ( preg_match( '/\b(?:' . $alts . ')\b\s*(?:id\s*)?#?\s*(\d+)\b/iu', $objective, $m ) ) { return (int)$m[1]; }
        if ( preg_match( '/\bid\s*#?\s*(\d+)\b/iu', $objective, $m ) ) { return (int)$m[1]; }
        return 0;
    }

    /** Extract an explicit plugin/theme slug without guessing from generic prose. */
    private static function objective_entity_slug( string $objective, array $nouns ): string {
        $alts = implode( '|', array_map( static fn($v)=>preg_quote((string)$v, '/'), $nouns ) );
        if ( '' === $alts ) { return ''; }
        if ( ! preg_match( '/\b(?:' . $alts . ')\b\s+(?:slug\s+)?["\'`]?([A-Za-z0-9][A-Za-z0-9_.\/-]{1,190})["\'`]?/iu', $objective, $m ) ) { return ''; }
        $candidate = trim( (string)$m[1], " \t\n\r\0\x0B\"'`.,;:()" );
        $stop = array('attivo','attiva','attivare','corrente','current','active','nuovo','nuova','new','tutti','tutte','all','lista','list','aggiorna','update','elimina','delete','installa','install');
        return in_array( strtolower($candidate), $stop, true ) ? '' : $candidate;
    }

    private static function objective_price_value( string $objective ): ?string {
        if ( preg_match( '/\b(?:prezz[oi]|price)\b\s*(?:a|=|:)?\s*(?:€|eur|euro|\$)?\s*(\d+(?:[.,]\d{1,4})?)/iu', $objective, $m ) ) {
            return str_replace( ',', '.', (string)$m[1] );
        }
        return null;
    }

    /** Build a generated WordPress route/action with typed defaults. */
    private static function objective_entity_operation_route( string $route, string $operation, array $defaults = array() ): ?array {
        $intent = str_replace( '-', '_', trim( $route, '/' ) ) . '_' . str_replace( '-', '_', $operation );
        return self::route_with_defaults( self::lookup_route_action_compat( $intent, self::runtime_routes() ), $defaults );
    }

    /** Mutations that identify an existing object must never run without its target. */
    private static function mutation_missing_target( string $canonical, array $arguments ): array {
        $need = array();
        if ( preg_match( '/\.plugins-manage\.(?:activate|deactivate|update|delete)$/', $canonical ) ) {
            if ( empty($arguments['plugin']) && empty($arguments['slug']) ) { $need[] = 'plugin|slug'; }
        } elseif ( preg_match( '/\.themes-manage\.(?:activate|update|delete)$/', $canonical ) ) {
            if ( empty($arguments['stylesheet']) && empty($arguments['slug']) && empty($arguments['__explicit_active_theme']) ) { $need[] = 'stylesheet|slug'; }
        } elseif ( preg_match( '/\.products-manage\.(?:update|delete|get)$/', $canonical ) || 'commerce.product.update' === $canonical ) {
            if ( empty($arguments['id']) && empty($arguments['product_id']) ) { $need[] = 'id'; }
        } elseif ( preg_match( '/\.users-manage\.(?:update|delete|get)$/', $canonical ) ) {
            if ( empty($arguments['id']) && empty($arguments['user_id']) ) { $need[] = 'id'; }
        } elseif ( preg_match( '/\.orders-manage\.(?:update|delete|get|refund)$/', $canonical ) ) {
            if ( empty($arguments['id']) && empty($arguments['order_id']) ) { $need[] = 'id|order_id'; }
        } elseif ( preg_match( '/\.media-manage\.(?:update|delete|get)$/', $canonical ) ) {
            if ( empty($arguments['id']) && empty($arguments['attachment_id']) ) { $need[] = 'id|attachment_id'; }
        }
        return $need;
    }

    /**
     * Beginner-safe resolver for ordinary human phrasing.  It maps semantic
     * action/entity concepts rather than requiring the user to know RpSuite
     * capability names.  Vague site-problem language deliberately resolves to
     * a read-only health check instead of guessing a mutation.
     */
    private static function objective_beginner_route( string $objective ): ?array {
        if ( ! class_exists( 'PRSTUDIO_UC_Action_Lexicon' ) ) { return null; }
        $concepts = PRSTUDIO_UC_Action_Lexicon::query_concepts( $objective );
        $tokens = array();
        foreach ( $concepts as $concept ) { foreach ( (array) $concept as $token ) { $tokens[ (string) $token ] = true; } }
        $has = static function ( array $needles ) use ( $tokens ): bool { foreach ( $needles as $needle ) { if ( isset( $tokens[$needle] ) ) { return true; } } return false; };
        $text = self::normalize_intent( $objective );
        $plugin = $has(array('plugin','plugins')); $theme = $has(array('theme','themes')); $user = $has(array('user','users'));
        $order = $has(array('order','orders')); $product = $has(array('product','products')); $file = $has(array('file','files'));
        $cache = $has(array('cache','caches')); $backup = $has(array('backup')); $sitemap = $has(array('sitemap','sitemaps'));
        $settings = $has(array('setting','settings','configuration')); $site = $has(array('site','website'));
        $price = $has(array('price','prices')); $open = $has(array('navigate','open','goto','visit'));
        $looks_like_file_target = (bool) preg_match('/(?:^|\s)(?:wp-config\.php|\.?[a-z0-9_\/-]+\.(?:php|js|mjs|css|json|txt|md|html?|xml|yml|yaml|ini|conf|log))(?:\s|$)/i', $text);
        $list = $has(array('list','show','display','browse')); $read = $has(array('get','read','fetch','retrieve'));
        $install = $has(array('install')); $activate = $has(array('activate','enable')); $deactivate = $has(array('deactivate','disable'));
        $update = $has(array('update','edit','modify','set','change','configure'));
        if ( $update && preg_match('/\b(?:tema|theme|plugin|extension)\s+(?:attivo|attiva|attivi|attive|active|current)\b/iu', $objective) ) { $activate = false; }
        // Lexicon concepts intentionally ignore grammar.  Destructive routing may
        // not: a negated mention such as "NON eliminare public_html" is a
        // constraint, not an executable delete command.
        $delete = ! empty( self::affirmative_destructive_clauses( $objective ) );
        $destructive_target = $delete ? self::affirmative_destructive_target( $objective ) : '';
        $create = $has(array('create','add','insert','new')); $restore = $has(array('restore','rollback'));
        $flush = $has(array('purge','flush','clear')); $regenerate = $has(array('regenerate','rebuild'));
        $verify = $has(array('verify','validate','audit','check','inspect','status')); $repair = $has(array('repair','remediate','fix'));
        $looks_question = (bool) preg_match('/\b(?:quali|quale|vedi|mostra|elenca|lista|ci sono|ho|fammi vedere)\b/', $text);

        // Self-diagnostics remain reachable through the single public command
        // plane. No capability search is required just to inspect the registry.
        if ( preg_match('/\b(?:registry|registro|inventario)\b/', $text) && preg_match('/\b(?:audit|verifica|controlla|stato|status|health|diagnostica|diagnostic)\b/', $text) ) {
            $r = self::lookup('diagnostics.health');
            if ( is_array($r) ) { $r['route']['defaults'] = array_merge((array)($r['route']['defaults']??array()), array('detail'=>'full')); }
            return $r;
        }
        // A WordPress health/diagnostic objective is an exact native read. It
        // must not remain unresolved merely because the Action Lexicon did not
        // emit the generic `site` concept for the literal word WordPress.
        if ( preg_match('/\b(?:wordpress|wp)\b/', $text) && preg_match('/\b(?:diagnostica|diagnostic|diagnostics|health|salute|stato)\b/', $text) ) {
            return self::lookup('legacy.operations.system-manage.health');
        }

        // Concrete file paths outrank generic words such as "plugin" that may
        // merely be a directory segment (wp-content/plugins/...).
        $fs_path = self::filesystem_path_from_objective( $objective );
        $patch_literals = self::filesystem_patch_literals( $objective );
        $write_literal = self::filesystem_write_literal( $objective );
        // A site-relative URL such as /servizi/ is not a filesystem path.
        // Browser/Search Console/frontend objectives must stay in the web lane
        // unless the user explicitly names a file or a file-like target.
        $web_path_context = (bool) preg_match('/\b(?:google search console|search console|gsc|browser|chrome|pagina|page|url|frontend|sito|website|checkout|lighthouse|core web vitals|web vitals)\b/u', $text);
        $file_context = $file || $looks_like_file_target || ( '' !== $fs_path && ! $web_path_context );
        if ( $file_context && $patch_literals ) {
            $defaults = $patch_literals;
            if ( '' !== $fs_path ) { $defaults['path'] = $fs_path; }
            return self::route_with_defaults( self::lookup('legacy.data-storage.files-manage.patch-file'), $defaults );
        }
        if ( $file_context && preg_match('/\b(?:trova|cerca|find|search)\b/iu', $objective) ) {
            $search_args = self::filesystem_search_name_arguments( $objective );
            return self::route_with_defaults( self::lookup('legacy.data-storage.files-manage.search-name'), $search_args );
        }
        if ( $file_context && ( $read || $open || $looks_question ) && ! $update ) {
            $defaults = array(); if ( '' !== $fs_path ) { $defaults['path'] = $fs_path; }
            return self::route_with_defaults( self::lookup('files.read'), $defaults );
        }
        if ( $file_context && $list && ! $update ) {
            $defaults = array( 'path'=>'' !== $fs_path ? $fs_path : '.' );
            return self::route_with_defaults( self::lookup('legacy.data-storage.files-manage.list'), $defaults );
        }
        if ( $file_context && $update && null !== $write_literal ) {
            $defaults = array( 'content'=>$write_literal ); if ( '' !== $fs_path ) { $defaults['path'] = $fs_path; }
            return self::route_with_defaults( self::lookup('legacy.data-storage.files-manage.write-file'), $defaults );
        }

        if ( $plugin ) {
            $slug = self::objective_entity_slug( $objective, array('plugin','plugins') );
            $defaults = '' !== $slug ? array('plugin'=>$slug,'slug'=>$slug) : array();
            if ( $install ) return self::objective_entity_operation_route('/plugins-manage','install',$defaults);
            if ( $activate ) return self::objective_entity_operation_route('/plugins-manage','activate',$defaults);
            if ( $deactivate ) return self::objective_entity_operation_route('/plugins-manage','deactivate',$defaults);
            if ( $update ) return self::objective_entity_operation_route('/plugins-manage','update',$defaults);
            if ( $delete ) return self::objective_entity_operation_route('/plugins-manage','delete',$defaults);
            if ( $list || $read || $looks_question || count($concepts) <= 2 ) return self::objective_entity_operation_route('/plugins-manage','list');
        }
        if ( $theme ) {
            $slug = self::objective_entity_slug( $objective, array('theme','themes','tema','temi') );
            $explicit_active = (bool) preg_match('/\b(?:tema|theme)\s+(?:attivo|corrente|active|current)\b/iu', $objective);
            $defaults = '' !== $slug ? array('stylesheet'=>$slug,'slug'=>$slug) : ( $explicit_active ? array('__explicit_active_theme'=>true) : array() );
            if ( $activate ) return self::objective_entity_operation_route('/themes-manage','activate',$defaults);
            if ( $update ) return self::objective_entity_operation_route('/themes-manage','update',$defaults);
            if ( $delete ) return self::objective_entity_operation_route('/themes-manage','delete',$defaults);
            if ( $install ) return self::objective_entity_operation_route('/themes-manage','install',$defaults);
            if ( $list || $read || $looks_question || count($concepts) <= 2 ) return self::objective_entity_operation_route('/themes-manage','list');
        }
        if ( $user ) {
            $id = self::objective_entity_id( $objective, array('user','users','utente','utenti') );
            $defaults = $id > 0 ? array('id'=>$id,'user_id'=>$id) : array();
            if ( $create ) return self::objective_entity_operation_route('/users-manage','create',$defaults);
            if ( $update ) return self::objective_entity_operation_route('/users-manage','update',$defaults);
            if ( $delete ) return self::objective_entity_operation_route('/users-manage','delete',$defaults);
            if ( $read && $id > 0 ) return self::objective_entity_operation_route('/users-manage','get',$defaults);
            if ( $list || $read || $looks_question || count($concepts) <= 2 ) return self::objective_entity_operation_route('/users-manage','list');
        }
        if ( $order ) {
            $id = self::objective_entity_id( $objective, array('order','orders','ordine','ordini') );
            $defaults = $id > 0 ? array('id'=>$id,'order_id'=>$id) : array();
            $refund = (bool) preg_match('/\b(?:rimbors\w*|refund\w*)\b/iu', $objective);
            if ( $refund ) return self::objective_entity_operation_route('/orders-manage','refund',$defaults);
            if ( $create ) return self::objective_entity_operation_route('/orders-manage','create',$defaults);
            if ( $update ) return self::objective_entity_operation_route('/orders-manage','update',$defaults);
            if ( $delete ) return self::objective_entity_operation_route('/orders-manage','delete',$defaults);
            if ( $read && $id > 0 ) return self::objective_entity_operation_route('/orders-manage','get',$defaults);
            if ( $list || $read || $looks_question || count($concepts) <= 2 ) return self::objective_entity_operation_route('/orders-manage','list');
        }
        if ( $product ) {
            $id = self::objective_entity_id( $objective, array('product','products','prodotto','prodotti') );
            $defaults = $id > 0 ? array('id'=>$id,'product_id'=>$id) : array();
            $price_value = self::objective_price_value( $objective );
            $price_assignment = null !== $price_value && ( $update || (bool) preg_match('/\b(?:metti|imposta|cambia|aggiorna|set|change)\b/iu', $objective) || $id > 0 );
            if ( null !== $price_value ) { $defaults['regular_price'] = $price_value; }
            if ( $create ) return self::objective_entity_operation_route('/products-manage','create',$defaults);
            if ( $delete ) return self::objective_entity_operation_route('/products-manage','delete',$defaults);
            if ( $update || $price_assignment ) return self::objective_entity_operation_route('/products-manage','update',$defaults);
            if ( $read && $id > 0 ) return self::objective_entity_operation_route('/products-manage','get',$defaults);
            if ( $list || $read || $looks_question || count($concepts) <= 2 ) return self::objective_entity_operation_route('/products-manage','list');
        }
        // Cache/OPcache are administrative resources, not implicit filesystem
        // targets. Keep an explicit "file/cartella/path cache" command in the
        // filesystem lane, but route ordinary "cancella cache" to cache flush.
        if ( false !== strpos($text,'opcache') && ( $flush || $delete ) && ! $file && ! $looks_like_file_target ) return self::lookup('cache.opcache.flush');
        if ( $cache && ( $flush || $delete ) && ! $file && ! $looks_like_file_target ) return self::lookup('legacy.operations.cache-manage.flush-all');

        // File names are concrete targets even when the user never says "file".
        // "apri wp-config.php" is native read intent, not browser navigation.
        $empty_cleanup = (bool) preg_match('/\b(?:file|files|cartell[ae]|directory)\b.*\b(?:vuot[ioe]|empty)\b|\b(?:zero|0)\s*(?:byte|bytes)\b/i', $text);
        if ( $file_context && $delete && $empty_cleanup ) {
            $r = self::lookup('legacy.data-storage.files-manage.delete');
            if ( is_array($r) ) {
                $defaults = array('mode'=>'cleanup_empty');
                if ( '' !== $fs_path ) { $defaults['path'] = $fs_path; } elseif ( '' !== $destructive_target ) { $defaults['path'] = $destructive_target; }
                $r['route']['defaults'] = array_merge( (array)($r['route']['defaults']??array()), $defaults );
            }
            return $r;
        }
        if ( $file_context && $delete ) {
            $r = self::lookup('legacy.data-storage.files-manage.delete');
            if ( is_array($r) && ( '' !== $fs_path || '' !== $destructive_target ) ) {
                $r['route']['defaults'] = array_merge( (array)($r['route']['defaults']??array()), array('path'=>'' !== $fs_path ? $fs_path : $destructive_target) );
            }
            return $r;
        }
        if ( ( $file || $looks_like_file_target ) && ( $read || $open || $looks_question ) ) {
            $defaults = array(); if ( '' !== $fs_path ) { $defaults['path'] = $fs_path; }
            return self::route_with_defaults( self::lookup('files.read'), $defaults );
        }
        if ( $backup || false !== strpos($text,'salva copia') ) {
            if ( $restore ) return self::lookup('legacy.data-storage.backup-manage.restore');
            if ( $verify ) return self::lookup('legacy.data-storage.backup-manage.verify');
            // Observation language wins over the colloquial imperative "fammi":
            // "fammi vedere backup" must never create a backup by accident.
            if ( $list || $read || $looks_question ) return self::lookup('legacy.data-storage.backup-manage.list');
            if ( $create || (bool) preg_match('/\b(?:fami|fammi|fai|crea|salva)\b.*\b(?:backup|bakup|copia)\b/', $text) ) return self::lookup('legacy.data-storage.backup-manage.create');
            // Bare "backup wordpress" means "tell me the backup state", never "create one".
            return self::lookup('legacy.data-storage.backup-manage.status');
        }
        if ( $sitemap ) {
            if ( $regenerate || false !== strpos($text,'di nuovo') ) return self::lookup('legacy.content-seo.seo-manage.regenerate-sitemap');
            if ( $repair || false !== strpos($text,'non va') || false !== strpos($text,'non funziona') || false !== strpos($text,'problema') || false !== strpos($text,'rotta') ) return self::lookup('legacy.content-seo.seo-manage.audit-sitemap-coverage');
            if ( $list || $read || $looks_question || $verify ) return self::lookup('legacy.content-seo.seo-manage.get-sitemap');
        }
        if ( $settings && ( $list || $read || $looks_question ) ) return self::lookup('legacy.security-identity.settings-manage.get-settings');
        $specialized_site_objective = (bool) preg_match('/\b(?:checkout|performance|prestazioni|velocita|core web vitals|web vitals|lcp|cls|inp|profil|javascript|ajax|gateway|pagamento|coverage)\b/', $text);
        if ( $site && ! $specialized_site_objective && $verify && ! $repair ) {
            return self::lookup('legacy.operations.system-manage.health');
        }
        // Only genuinely vague breakage language gets the safe health fallback.
        // A request to "repair/fix" is a mutation objective and must retain its
        // semantics or fail closed rather than pretending a health check solved it.
        if ( preg_match('/\b(?:sito non va|wordpress non va|aiuto wordpress)\b/', $text) ) {
            return self::lookup('legacy.operations.system-manage.health');
        }
        return null;
    }

    /**
     * Atomic responsive journey audit for frontend repair requests. The Browser
     * Agent owns page traversal, viewport batching, visual stabilization and
     * screenshot/defect collection inside ONE task. Persistent fixes are a
     * separate native phase so the model-visible workflow stays observe -> fix
     * -> verify rather than exploding into per-page/per-viewport calls.
     */
    private static function objective_visual_journey_route( string $objective, array $args = array() ): ?array {
        $text = self::normalize_intent( $objective );
        if ( '' === $text ) { return null; }
        $visual = (bool) preg_match('/\b(?:screenshot|responsive|viewport|css|layout|visual|wishlist|sidebar|overlay|fouc|flash|stile|stylesheet)\w*/u', $text);
        $journey = (bool) preg_match('/\b(?:checkout|carrello|cart|prodotto|product|cocktail|home)\w*/u', $text);
        $matrix = (bool) preg_match('/\b(?:desktop|tablet|mobile|responsive|viewport)\w*/u', $text);
        $audit_or_fix = (bool) preg_match('/\b(?:audit|verific|controll|difett|problema|rotto|sistem|corregg|fix|ripar|rimuov|dead\s+css)\w*/u', $text);
        if ( ! $visual || ! $journey || ! $matrix || ! $audit_or_fix ) { return null; }

        $viewports = array();
        if ( preg_match_all('/\b(\d{3,4})\s*[x×]\s*(\d{3,4})\b/u', $objective, $matches, PREG_SET_ORDER) ) {
            $seen=array(); foreach($matches as $m){$w=(int)$m[1];$h=(int)$m[2];if($w<240||$w>7680||$h<240||$h>7680)continue;$k=$w.'x'.$h;if(isset($seen[$k]))continue;$seen[$k]=true;$viewports[]=array('width'=>$w,'height'=>$h,'name'=>$k);if(count($viewports)>=12)break;}
        }
        if ( ! $viewports ) {
            $viewports = array(
                array('width'=>1440,'height'=>1000,'name'=>'desktop'),
                array('width'=>834,'height'=>1112,'name'=>'tablet'),
                array('width'=>390,'height'=>844,'name'=>'mobile'),
            );
        }
        $url=''; if(preg_match('~https?://[^\s\]\)<>]+~i',$objective,$m))$url=rtrim((string)$m[0], '.,;');
        if(''===$url && function_exists('home_url'))$url=(string)home_url('/');
        $cart_url=function_exists('wc_get_cart_url')?(string)wc_get_cart_url():'';
        $checkout_url=function_exists('wc_get_checkout_url')?(string)wc_get_checkout_url():'';
        $common=array_replace($args,array(
            'objective'=>$objective,'url'=>$url,'viewports'=>$viewports,
            'journey_mode'=>'home_to_checkout','discover_journey'=>true,'cart_url'=>$cart_url,'checkout_url'=>$checkout_url,
            'visual_stability'=>true,'collect_visual_defects'=>true,
            'probe_transient_css'=>(bool)preg_match('/\b(?:cocktail|fouc|flash|per\s+un\s+secondo|stile\s+rotto)\b/u',$text),
            'probe_wishlist'=>(bool)preg_match('/\b(?:wishlist|cuore|heart|sidebar)\w*/u',$text),
            'browser_target'=>(string)($args['browser_target']??'live'),
            'read_only'=>true,'model_visible_phase'=>'observe','model_visible_call_budget'=>3,
        ));
        return array(
            'compiled'=>true,'compiler_version'=>self::VERSION,'kind'=>'tool','tool'=>'browser_action',
            'intent'=>'browser.visual.journey.audit','arguments'=>array('action'=>'playwright_baseline_audit','arguments'=>$common),
            'opcode'=>0,'executor_lane'=>'browser','route_cost'=>5,
            'verification'=>'artifact_viewport_layout_and_stability_readback','read_only'=>true,'destructive'=>false,
            'route_match'=>'resident_visual_journey_atomic','normal_discovery_round_trips'=>0,'discovery_count'=>0,
            'fallback_count'=>0,'route_resolution_calls'=>1,'single_execution_plane'=>true,
        );
    }

    /** Direct high-confidence browser effects that must never need registry search. */
    private static function objective_browser_atomic_route( string $objective, array $args = array() ): ?array {
        $text = self::normalize_intent( $objective );
        if ( '' === $text ) { return null; }
        $viewports = array();
        if ( preg_match_all('/\b(\d{3,4})\s*[x×]\s*(\d{3,4})\b/u', $objective, $matches, PREG_SET_ORDER) ) {
            $seen=array();
            foreach($matches as $m){ $w=(int)$m[1];$h=(int)$m[2]; if($w<240||$w>7680||$h<240||$h>7680)continue; $k=$w.'x'.$h; if(isset($seen[$k]))continue; $seen[$k]=true;$viewports[]=array('width'=>$w,'height'=>$h,'name'=>$k); if(count($viewports)>=24)break; }
        }
        if ( ! $viewports ) { return null; }
        $clean=(bool)preg_match('/\b(?:incognito|sessione\s+(?:anonima\s+)?(?:realmente\s+)?pulita|clean\s+(?:session|context)|nuov[oa]\s+(?:browser\s+)?context)\b/u',$text);
        $url=''; if(preg_match('~https?://[^\s\]\)<>]+~i',$objective,$m))$url=rtrim((string)$m[0], '.,;');
        $common=array_replace($args,array('objective'=>$objective,'verify_viewport'=>true,'artifact_required'=>true,'browser_target'=>$clean?'local':(string)($args['browser_target']??'live')));
        if(''!==$url)$common['url']=$url;
        if((false!==strpos($text,'responsive') && (false!==strpos($text,'matrix')||count($viewports)>1)) || false!==strpos($text,'matrice')){
            $common['viewports']=$viewports;
            return array('compiled'=>true,'compiler_version'=>self::VERSION,'kind'=>'tool','tool'=>'browser_action','intent'=>'browser.responsive.matrix','arguments'=>array('action'=>'playwright_responsive_matrix','arguments'=>$common),'opcode'=>0,'executor_lane'=>'browser','route_cost'=>5,'verification'=>'artifact_and_viewport_readback','route_match'=>'resident_browser_atomic','normal_discovery_round_trips'=>0,'discovery_count'=>0,'fallback_count'=>0,'route_resolution_calls'=>1,'single_execution_plane'=>true);
        }
        $first=$viewports[0];
        if((false!==strpos($text,'screenshot')||false!==strpos($text,'schermata'))){
            $common['viewport']=array('width'=>$first['width'],'height'=>$first['height']);$common['exact_viewport']=true;
            return array('compiled'=>true,'compiler_version'=>self::VERSION,'kind'=>'tool','tool'=>'browser_action','intent'=>'browser.screenshot.viewport','arguments'=>array('action'=>'playwright_screenshot_page','arguments'=>$common),'opcode'=>0,'executor_lane'=>'browser','route_cost'=>5,'verification'=>'artifact_and_viewport_readback','route_match'=>'resident_browser_atomic','normal_discovery_round_trips'=>0,'discovery_count'=>0,'fallback_count'=>0,'route_resolution_calls'=>1,'single_execution_plane'=>true);
        }
        if(false!==strpos($text,'viewport')||false!==strpos($text,'resize')||false!==strpos($text,'dimension')||false!==strpos($text,'risoluzion')){
            $common['width']=$first['width'];$common['height']=$first['height'];$common['verify']=true;
            return array('compiled'=>true,'compiler_version'=>self::VERSION,'kind'=>'tool','tool'=>'browser_action','intent'=>'browser.viewport.set','arguments'=>array('action'=>'playwright_set_viewport','arguments'=>$common),'opcode'=>0,'executor_lane'=>'browser','route_cost'=>5,'verification'=>'viewport_readback','route_match'=>'resident_browser_atomic','normal_discovery_round_trips'=>0,'discovery_count'=>0,'fallback_count'=>0,'route_resolution_calls'=>1,'single_execution_plane'=>true);
        }
        return null;
    }

    /**
     * Deterministic baseline/audit route.  A long, already-scoped frontend
     * baseline prompt must not enter generic semantic discovery.  Extract the
     * concrete viewport matrix once and hand the complete objective to the
     * browser runtime as one atomic read-only operation.
     */
    private static function objective_browser_baseline_route( string $objective, array $args = array() ): ?array {
        $text = self::normalize_intent( $objective );
        if ( '' === $text || false === strpos( $text, 'baseline' ) ) { return null; }
        $has_visual = (bool) preg_match('/\b(?:screenshot|viewport|responsive|frontend|visual|first paint|waterfall|rotazion|orientation)\w*/', $text);
        $has_audit = (bool) preg_match('/\b(?:audit|inventario|inventory|verific|document|mapp|baseline)\w*/', $text);
        if ( ! $has_visual || ! $has_audit ) { return null; }

        $viewports = array();
        if ( preg_match_all('/\b(\d{3,4})\s*[x×]\s*(\d{3,4})\b/u', $objective, $matches, PREG_SET_ORDER) ) {
            $seen = array();
            foreach ( $matches as $m ) {
                $w = (int) $m[1]; $h = (int) $m[2];
                if ( $w < 240 || $w > 7680 || $h < 240 || $h > 7680 ) { continue; }
                $key = $w . 'x' . $h;
                if ( isset( $seen[$key] ) ) { continue; }
                $seen[$key] = true;
                $viewports[] = array( 'width'=>$w, 'height'=>$h, 'name'=>$key );
                if ( count($viewports) >= 24 ) { break; }
            }
        }
        if ( ! $viewports ) { $viewports[] = array('width'=>390,'height'=>844,'name'=>'390x844'); }

        $url = '';
        if ( preg_match('~https?://[^\s\]\)<>]+~i', $objective, $m) ) { $url = rtrim((string)$m[0], '.,;'); }
        if ( '' === $url && function_exists('home_url') ) { $url = (string) home_url('/'); }
        $clean = (bool) preg_match('/\b(?:incognito|sessione\s+(?:anonima\s+)?(?:realmente\s+)?pulita|clean\s+(?:session|context)|nuov[oa]\s+(?:browser\s+)?context|nessun\s+login|anonymous\s+clean)\b/u', $text);
        $performance = (bool) preg_match('/\b(?:first paint|waterfall|performance|prestazioni|core web vitals|lcp|inp|cls|asset|css critico)\b/u', $text);

        $arguments = array_replace($args, array(
            'objective'=>$objective,
            'url'=>$url,
            'viewports'=>$viewports,
            'clean_context'=>$clean,
            'collect_performance'=>$performance,
            'read_only'=>true,
            'verify_viewport'=>true,
            'artifact_required'=>true,
            // A clean/isolated baseline must bypass the extension and use the
            // resident Playwright worker, where BrowserContext isolation and
            // page.screenshot() dimensions are real and deterministic.
            'browser_target'=>$clean ? 'local' : (string)($args['browser_target'] ?? 'local'),
        ));
        return array(
            'compiled'=>true, 'compiler_version'=>self::VERSION, 'kind'=>'tool',
            'tool'=>'browser_action', 'intent'=>'browser.baseline.audit',
            'arguments'=>array('action'=>'playwright_baseline_audit','arguments'=>$arguments),
            'opcode'=>0, 'executor_lane'=>'browser', 'route_cost'=>5,
            'verification'=>'artifact_and_viewport_readback',
            'route_match'=>'resident_baseline_direct',
            'normal_discovery_round_trips'=>0, 'discovery_count'=>0, 'fallback_count'=>0,
            'route_resolution_calls'=>1, 'single_execution_plane'=>true,
        );
    }

    /** High-confidence natural objectives that map to installed resident workflows. */
    private static function objective_resident_workflow_commands( string $objective ): array {
        $text = self::normalize_intent( $objective );
        if ( '' === $text ) { return array(); }
        $steps = array();
        if ( preg_match('/\bcheckout\b/', $text) && ! self::objective_checkout_is_deferred( $objective ) && ! self::objective_requires_resident_preflight( $objective ) ) {
            $diagnose = (bool) preg_match('/\b(?:diagnos|analizz|analys|profil|problema|bottleneck|collo|performance|prestazioni|lcp|inp|cls|javascript|coverage)\w*/', $text);
            $mutate = (bool) preg_match('/\b(?:corregg|ripar|ottimizz|optimiz|fix|repair|remediat)\w*/', $text);
            $verify = (bool) preg_match('/\b(?:verific|valid|before|after|prima|dopo|confront|compare)\w*/', $text);
            if ( $mutate ) { $diagnose = true; $verify = true; }
            if ( $diagnose ) { $steps[] = array('intent'=>'atlas_ecommerce_woocommerce_diagnose_checkout'); }
            if ( $diagnose && preg_match('/\b(?:performance|prestazioni|profil|lcp|inp|cls|javascript|coverage|misura|measure)\w*/', $text) ) {
                $steps[] = array('intent'=>'atlas_ecommerce_woocommerce_measure_checkout');
            }
            if ( $mutate ) { $steps[] = array('intent'=>'atlas_ecommerce_woocommerce_optimize_checkout'); }
            if ( $verify ) { $steps[] = array('intent'=>'atlas_ecommerce_woocommerce_verify_checkout'); }
        } elseif ( preg_match('/\b(?:wcag|accessibilit|accessibility)\w*/', $text) ) {
            $audit = (bool) preg_match('/\b(?:audit|verific|check|scan|controll|diagnos)\w*/', $text);
            $mutate = (bool) preg_match('/\b(?:corregg|ripar|fix|remediat|sistem)\w*/', $text);
            if ( $mutate ) { $audit = true; }
            if ( $audit ) { $steps[] = array('intent'=>'browser_accessibility_audit'); }
            if ( $mutate ) {
                $steps[] = array('intent'=>'ux_accessibility_remediation');
                $steps[] = array('intent'=>'browser_accessibility_audit');
            }
        }
        foreach ( $steps as $i => &$step ) { if ( $i > 0 ) { $step['depends_on'] = array($i-1); } }
        unset( $step );
        return $steps;
    }

    private static function objective_compound_commands( string $objective ): array {
        $text = self::normalize_intent( $objective );
        if ( '' === $text ) { return array(); }
        $commands = array();
        $maintenance_verb = (bool) preg_match('/\b(?:elimina|rimuovi|pulisci|pulizia|svuota|flush|reset|ottimizza|optimize|cleanup|clean)\b/', $text);
        $empty_fs = $maintenance_verb && (
            (bool) preg_match('/\b(?:file|files|cartell[ae]|directory)\b.*\b(?:vuot[ioe]|empty)\b/', $text) ||
            (bool) preg_match('/\b(?:zero|0)\s*(?:byte|bytes)\b/', $text)
        );
        if ( $empty_fs ) {
            $args = array( 'mode'=>'cleanup_empty' );
            if ( preg_match('/(?:^|\s)(public_html(?:\/[^\s,;]+)?)/i', $text, $m) ) { $args['path'] = $m[1]; }
            $commands[] = array( 'intent'=>'filesystem.cleanup.empty', 'args'=>$args );
        }
        $db_maintenance = (bool) preg_match('/\b(?:database|db|mysql)\b/', $text) && (bool) preg_match('/\b(?:pulizia|pulisci|ottimizza|optimize|cleanup|clean)\b/', $text);
        if ( $db_maintenance ) { $commands[] = array( 'intent'=>'legacy.data-storage.database-manage.optimize' ); }
        $ordinary_cache = (bool) preg_match('/\b(?:svuota|pulisci|flush|purge|reset)\s+(?:la\s+)?cache\b(?!\s*opcache)/', $text);
        if ( $ordinary_cache ) { $commands[] = array( 'intent'=>'cache.flush_all' ); }
        $opcache = false !== strpos( $text, 'opcache' ) && (bool) preg_match('/\b(?:svuota|pulisci|flush|purge|reset)\b/', $text);
        if ( $opcache ) { $commands[] = array( 'intent'=>'cache.opcache.flush' ); }
        $backup_create_verify = false !== strpos( $text, 'backup' )
            && (bool) preg_match('/\b(?:crea|create|fai|genera|salva)\b/', $text)
            && (bool) preg_match('/\b(?:verifica|verify|valida|validate|controlla)\b/', $text);
        if ( $backup_create_verify ) {
            $commands[] = array( 'intent'=>'legacy.data-storage.backup-manage.create', 'args'=>array('scope'=>'site') );
            $commands[] = array( 'intent'=>'legacy.data-storage.backup-manage.verify', 'bindings'=>array('backup_id'=>'$steps.0.result.backup_id') );
        }
        // Only auto-compose when the objective unambiguously contains at least
        // two independent operations. Maintenance mutations are intentionally
        // serialized so final cache invalidation cannot race earlier filesystem/database work.
        if ( count( $commands ) < 2 ) { return array(); }
        foreach ( $commands as $i => &$command ) { if ( $i > 0 ) { $command['depends_on'] = array( $i - 1 ); } }
        unset( $command );
        return $commands;
    }

    private static function objective_family_route( string $objective ): ?array {
        $text = self::normalize_intent( $objective );
        if ( '' === $text ) { return null; }
        $has = static fn( string $v ): bool => false !== strpos( $text, $v );
        // Deliberately narrow, deterministic families used only when the caller
        // supplied objective text but no structured IR. Native ownership wins.
        if ( $has('wordpress') && ( $has('pagina') || $has('page') ) && ( $has('cambia') || $has('modifica') || $has('aggiorna') || $has('update') ) ) {
            return self::lookup( 'wordpress.page.update' );
        }
        if ( $has('woocommerce') && ( $has('ordini') || $has('orders') ) ) {
            return self::lookup( 'orders_manage.list' );
        }
        if ( $has('woocommerce') && ( $has('vendite') || $has('sales') || $has('report') ) ) {
            return self::lookup( 'commerce_settings_manage.get_reports' );
        }
        if ( $has('wordpress') && $has('seo') && ( $has('controlla') || $has('audit') || $has('verifica') ) ) {
            return self::lookup( 'seo_manage.audit_site' );
        }
        return null;
    }

    private static function invalid_ir(string $code,array $request,array $resolved=array()): array {
        return array('compiled'=>false,'kind'=>'invalid','compiler_version'=>self::VERSION,'error'=>$code,'intent'=>(string)($resolved['intent']??$request['operation']??''),'arguments'=>(array)($request['args']??array()),'targets'=>(array)($request['targets']??array()),'resolved_plan'=>$resolved,'executed'=>false,'mutated'=>false,'verification'=>'none','corrective_action'=>'correct_structured_contract_without_changing_operation');
    }
    private static function workflow_route(string $id, string $kind): ?array {
        if ($kind !== 'workflow' || !class_exists('PRSTUDIO_UC_Enterprise_Workflows')) { return null; }
        return PRSTUDIO_UC_Enterprise_Workflows::exact_command_route($id);
    }

    public static function is_browser_studio_page_operation(string $operation): bool {
        return in_array($operation, array('page_health','debug_capture','inspect_element','responsive_matrix','site_scan'), true);
    }

    public static function compile(array $envelope): array {
        if(isset($envelope['command'])&&is_array($envelope['command']))$envelope=(array)$envelope['command'];
        $entity=self::segment((string)($envelope['entity']??''));$domain=self::segment((string)($envelope['domain']??''));
        $args=(array)($envelope['args']??$envelope['params']??array());
        if(in_array($entity,array('category','categories','product_category','product_categories'),true)){
            $envelope['entity']='taxonomy';
            if(in_array($domain,array('woocommerce','commerce','catalog_commerce'),true)){
                if(isset($args['taxonomy'])&&'product_cat'!==$args['taxonomy'])return self::invalid_ir('command_taxonomy_domain_conflict',$envelope);
                $args['taxonomy']='product_cat';
            }elseif(in_array($domain,array('wordpress','content_seo'),true)){$args['taxonomy']=$args['taxonomy']??'category';}
        }
        if(in_array($entity,array('redirect','redirects'),true)){
            $envelope['entity']='seo';
            $op=self::segment((string)($envelope['operation']??''));
            $map=array('create'=>'create_redirect_map','get'=>'export_redirect_map','verify'=>'http.verify');
            if(isset($map[$op]))$envelope['operation']=$map[$op];
            if('verify'===$op)$envelope['entity']='http';
        }
        $id_key=in_array($entity,array('product','products','woocommerce_product'),true)?'id':(in_array($entity,array('seo','redirect','redirects'),true)?'post_id':(in_array($entity,array('taxonomy','term','category','categories','product_category','product_categories'),true)?'id':''));
        if(in_array($entity,array('taxonomy','term','category','categories','product_category','product_categories'),true)&&in_array(self::segment((string)($envelope['operation']??'')),array('assign','assign_terms','unassign','replace_term_assignments'),true))$id_key='object_id';
        if($id_key){
            $aliases='object_id'===$id_key?array('object_id','id'): ('post_id'===$id_key?array('post_id','object_id','id'):('id'===$id_key&&in_array($entity,array('product','products','woocommerce_product'),true)?array('id','product_id'):array('id','term_id')));
            $ids=array();foreach($aliases as $k){if(array_key_exists($k,$args)){if(!is_scalar($args[$k])||!preg_match('/^[1-9][0-9]*$/',(string)$args[$k]))return self::invalid_ir('command_target_invalid',$envelope);$ids[]=(int)$args[$k];}}
            if(count(array_unique($ids))>1)return self::invalid_ir('command_target_conflict',$envelope);
            $targets=self::targets($envelope['targets']??$envelope['target']??array());
            if($ids&&$targets&&array_values(array_map('strval',$targets))!==array((string)$ids[0]))return self::invalid_ir('command_target_conflict',$envelope);
            if($ids){foreach($aliases as $k)unset($args[$k]);$args[$id_key]=$ids[0];$envelope['targets']=array($ids[0]);}
            elseif(count($targets)===1){$args[$id_key]=$targets[0];}
        }
        $envelope['args']=$args;unset($envelope['params']);
        $raw=trim((string)($envelope['operation']??''));
        $declared=(string)($envelope['operation_kind']??'');
        $workflow=self::workflow_route($raw,$declared);
        $registry=$workflow ? array('exact'=>array('workflow'=>array($raw=>$workflow))) : self::runtime_routes();
        if (!$workflow && '' === $declared && $raw && !isset($registry['routes'][$raw])
            && !isset($registry['exact']['capability'][$raw]) && !isset($registry['exact']['tool'][$raw])) {
            $workflow=self::workflow_route($raw,'workflow');
            if($workflow) $registry['exact']['workflow'][$raw]=$workflow;
        }
        $kinds=array();
        if($raw&&!isset($registry['routes'][$raw]))foreach(array('capability','workflow','tool') as $kind){if(isset($registry['exact'][$kind][$raw]))$kinds[$kind]=$registry['exact'][$kind][$raw];}
        if($declared&&isset($registry['routes'][$raw])&&$registry['routes'][$raw]['kind']!==$declared){
            // One exact historical ID, browser.navigate, exists in both
            // registries. Route TOOL has the stronger browser-session mutation
            // guard. Normalize only this provably identical canonical owner;
            // do not weaken general kind-collision protection.
            if($raw==='browser.navigate'&&$declared==='capability'
                && isset($registry['exact']['capability'][$raw])
                && ($registry['routes'][$raw]['kind']??'')==='tool'
                && ($registry['routes'][$raw]['executor_lane']??'')==='browser'
                && ($registry['exact']['capability'][$raw]['executor_lane']??'')==='browser'){
                $declared='tool';$envelope['operation_kind']='tool';
            }else return self::invalid_ir('command_operation_kind_conflict',$envelope);
        }
        if(count($kinds)>1&&!$declared)return self::invalid_ir('command_operation_ownership_ambiguous',$envelope,array('candidates'=>$kinds));
        $local_tool = 'tool' === $declared && (in_array($raw, self::EXACT_LOCAL_READS, true)
            || in_array($raw, array('local.fs.write', 'local.process.start'), true)
            || in_array($raw, self::EXACT_LOCAL_PLAYWRIGHT, true));
        $local_registry = in_array($declared, array('tool','capability'), true)
            && '' !== PRSTUDIO_UC_Local_Capabilities::action_for($raw);
        if($declared&&!isset($kinds[$declared])&&!isset($registry['routes'][$raw])&&!$local_tool&&!$local_registry)return self::invalid_ir('command_operation_kind_conflict',$envelope);
        $resolved=self::compile_resolved($envelope);
        if(!empty($resolved['compiled'])&&!empty($envelope['operation'])&&!empty($envelope['intent'])){
            $claim=$envelope;unset($claim['operation'],$claim['operation_kind']);$claimed=self::compile_resolved($claim);
            $identity=static fn($r)=>array_intersect_key($r,array_flip(array('kind','capability','tool','workflow_id','handler','action')));
            if(empty($claimed['compiled'])||$identity($claimed)!==$identity($resolved))return self::invalid_ir('command_structured_intent_conflict',$envelope,$resolved);
        }
        if(empty($resolved['compiled'])||'compound'===($resolved['kind']??''))return $resolved;
        $intent=(string)($resolved['intent']??'');$lane=(string)($resolved['executor_lane']??$resolved['owner_runtime']??'');
        $contract_domain=self::segment((string)($resolved['operation_contract']['domain']??''));
        // Legacy exact capabilities retain domain in their canonical identifier.
        // Compatibility routes may omit operation_contract; absence is not permission
        // to ignore a caller's explicit domain.
        if(!$contract_domain&&preg_match('/^legacy\.([a-z0-9_-]+)\.[a-z0-9_-]+\./',$intent,$m))$contract_domain=self::segment($m[1]);
        $allowed=array();
        if('http.verify'===$intent)$allowed=array('http','wordpress','seo','content_seo');
        elseif(str_contains($intent,'seo-manage.'))$allowed=array('seo','wordpress','content_seo');
        elseif(str_contains($intent,'orders-manage.'))$allowed=array('woocommerce','commerce','catalog_commerce','orders_customers','wordpress');
        elseif(str_contains($intent,'products-manage.')||str_starts_with($intent,'commerce.'))$allowed=array('woocommerce','commerce','catalog_commerce','wordpress');
        elseif(str_contains($intent,'taxonomy-manage.'))$allowed=array('wordpress','woocommerce','commerce','catalog_commerce','content_seo','taxonomy');
        elseif(str_starts_with($intent,'browser')||'browser'===$lane)$allowed=array('browser','browser_dom');
        elseif(str_starts_with($intent,'local.')||'local_core'===$lane)$allowed=array('local','local_core','local_process_state','data_storage');
        elseif('builtin'===($resolved['kind']??'')&&'structured_wp_cli_agency_native_owner'===($resolved['route_match']??'')&&in_array($intent,array('wordpress.agency.run','wordpress.agency.status'),true)&&in_array((string)($resolved['handler']??''),array('agency_runner_execute','agency_runner_status'),true))$allowed=array('local','local_core','local_process_state');
        elseif($contract_domain)$allowed=array($contract_domain,'wordpress');
        // A small set of canonical capability namespaces contains exact IDs
        // but no generated operation_contract.domain. Rejecting every explicit
        // domain then makes 227 advertised operations unusable. Bind only to
        // the namespace's proven domain and only if the exact capability
        // exists in the authoritative registry; never guess a free-form route.
        if(!$allowed && ($resolved['kind']??'')==='capability'
            && ($resolved['route_match']??'')==='explicit_operation_kind_capability'
            && isset($registry['exact']['capability'][$intent])
            && ''!==$intent && $raw===$intent) {
            $exactDomains=array(
                'agency.'=>array('operations'),
                'engineering.'=>array('operations'),
                'legacy.direct.'=>array('operations'),
                'database.'=>array('data_storage'),
                'seo.'=>array('content_seo','seo')
            );
            foreach($exactDomains as $prefix=>$domains){
                if(str_starts_with($intent,$prefix)){$allowed=$domains;break;}
            }
        }
        // For a canonical native WordPress capability, discovery owns the
        // semantic domain. This never changes the selected executor or effect.
        if ($domain && !$allowed && 'wordpress_native' === $lane
            && 'capability' === $declared && ($resolved['route_match'] ?? '') === 'explicit_operation_kind_capability'
            && $raw === $intent && isset($registry['exact']['capability'][$intent])
            && class_exists('PRSTUDIO_UC_Capability_Registry')) {
            $known = PRSTUDIO_UC_Capability_Registry::get($intent);
            if (($known['id'] ?? '') === $intent && ($known['source']['kind'] ?? '') === 'native'
                && self::segment((string)($known['domain'] ?? '')) === $domain) {
                $allowed[] = $domain;
            }
        }
        // The unified metadata catalog contains exact capability IDs with
        // logical domains that sometimes differ from their internal
        // execution lane. Only aliases audited against the real backend owner
        // may resolve. Browser-owned legacy tools are deliberately excluded.
        if($domain&&(!$allowed||!in_array($domain,$allowed,true))
            && ($resolved['kind']??'')==='capability'
            && ($resolved['route_match']??'')==='explicit_operation_kind_capability'
            && $raw===$intent && isset($registry['exact']['capability'][$intent])){
            static $catalogExactDomainAliases=null;
            if(null===$catalogExactDomainAliases){
                $mapPath=self::root().'contract/s56-exact-domain-compat.php';
                $catalogExactDomainAliases=is_readable($mapPath)?(array)require $mapPath:array();
            }
            $exactAlias=(array)($catalogExactDomainAliases[$intent]??array());
            if(($exactAlias['domain']??null)===$domain
                && ($exactAlias['lane']??null)===$lane){
                $allowed[]=$domain;
            }
        }
        if($domain&&!$allowed)return self::invalid_ir('command_domain_route_unproven',$envelope,$resolved);
        if($domain&&$allowed&&!in_array($domain,$allowed,true))return self::invalid_ir('command_domain_route_conflict',$envelope,$resolved);
        // The explicit entity must also agree with exact operation IDs/family tools.
        if(in_array($entity,array('browser','browser_dom'),true)&&!str_starts_with($intent,'browser')&&'browser'!==$lane)return self::invalid_ir('command_entity_route_conflict',$envelope,$resolved);
        if($entity&&('browser'===$lane||str_starts_with($intent,'browser'))&&!in_array($entity,array('browser','browser_dom'),true))return self::invalid_ir('command_entity_route_conflict',$envelope,$resolved);
        if($entity){
            static $ownership=null;if(null===$ownership){$d=json_decode((string)file_get_contents(self::root().'contract/unified-operation-index-v1/structured-entity-routes.json'),true);$ownership=(array)($d['aliases']??array());}
            $declared_entity=self::segment((string)($envelope['entity']??$entity));$expected_route=(string)($ownership[$declared_entity]??'');
            $actual_route=(string)($resolved['operation_contract']['route']??'');
            if(!$actual_route&&preg_match('/([a-z]+(?:-[a-z]+)*-manage)(?:\.|$)/',str_replace('_','-',$intent),$m))$actual_route='/'.$m[1];
            if($actual_route&&$expected_route!==$actual_route)return self::invalid_ir('command_entity_route_conflict',$envelope,$resolved);
        }
        // Keep the historic Browser domain and entity admission for these
        // capabilities, then report the execution lane of their concrete owner.
        if ( 'browser' === $lane && 'capability' === ( $resolved['kind'] ?? '' )
            && self::has_native_frontend_owner( (string) ( $resolved['capability'] ?? '' ) ) ) {
            $resolved['executor_lane'] = 'wordpress_native';
        }
        $resolved['request_domain']=$domain;$resolved['request_entity']=$entity;
        if(empty($resolved['targets'])&&$id_key&&isset($args[$id_key]))$resolved['targets']=array($args[$id_key]);
        return $resolved;
    }

    private static function has_native_frontend_owner( string $capability ): bool {
        $prefix = 'legacy.browser.frontend-manage.';
        if ( ! str_starts_with( $capability, $prefix )
            || ! class_exists( 'PRSTUDIO_UC_Complete_Runtime_Registry' )
            || ! class_exists( 'PRSTUDIO_UC_Backend_Executability' ) ) { return false; }

        $action = str_replace( '-', '_', substr( $capability, strlen( $prefix ) ) );
        $resolution = PRSTUDIO_UC_Complete_Runtime_Registry::browser_action_resolution( 'rpconnector_frontend_manage_' . $action );
        if ( ( $resolution['resolution'] ?? '' ) !== 'canonical_action'
            || ( $resolution['protocol_executable'] ?? null ) !== false
            || ( $resolution['canonical_action'] ?? '' ) !== $action ) { return false; }

        $binding = PRSTUDIO_UC_Backend_Executability::binding_for( '/frontend-manage', $action );
        return ! empty( $binding['implemented'] )
            && in_array( $binding['provider'], array( 'wordpress_native', 'prstudio_complete_native' ), true );
    }

    private static function compile_resolved( array $envelope ): array {
        if ( isset( $envelope['command'] ) && is_array( $envelope['command'] ) ) { $envelope = (array) $envelope['command']; }
        $commands = $envelope['commands'] ?? null;
        if ( ! (is_array($commands) && $commands) && '' === trim((string)($envelope['operation']??'')) && '' === trim((string)($envelope['intent']??'')) && '' === trim((string)($envelope['goal']??'')) ) {
            return array('compiled'=>false,'kind'=>'invalid','error'=>'structured_operation_required','executed'=>false,'retryable'=>false,'normal_discovery_round_trips'=>0,'fallback_count'=>0,'message'=>'ChatGPT must select an exact operation/intent and arguments. objective is audit context only; inspect the catalog explicitly when the operation is unknown.');
        }
        if ( is_array( $commands ) && $commands ) {
            $steps = array();
            foreach ( array_values( $commands ) as $i=>$command ) {
                if ( ! is_array( $command ) ) {
                    return array('compiled'=>false,'compiler_version'=>self::VERSION,'kind'=>'invalid','intent'=>'compound','error'=>'compound_step_invalid','step'=>$i,'normal_discovery_round_trips'=>0,'single_execution_plane'=>true);
                }
                // Parent structured constraints apply to every step. A compound
                // request must not bypass ownership by moving fields to its root.
                foreach(array('domain','entity') as $constraint){
                    if(!empty($envelope[$constraint])){
                        if(!empty($command[$constraint])&&self::segment((string)$command[$constraint])!==self::segment((string)$envelope[$constraint]))return self::invalid_ir('compound_parent_'.$constraint.'_conflict',$envelope);
                        $command[$constraint]=$envelope[$constraint];
                    }
                }
                if (!empty($command['commands']) || !empty($command['command']['commands'])) {
                    return self::invalid_ir('compound_nested_unsupported', $envelope);
                }
                $compiled = self::compile( $command );
                if ('compound' === ($compiled['kind'] ?? '')) {
                    return self::invalid_ir('compound_nested_unsupported', $envelope);
                }
                if ( empty($compiled['compiled']) ) {
                    return array('compiled'=>false,'compiler_version'=>self::VERSION,'kind'=>'invalid','intent'=>'compound','error'=>'compound_step_compile_failed','step'=>$i,'step_error'=>$compiled,'normal_discovery_round_trips'=>0,'single_execution_plane'=>true);
                }
                if ( isset($command['bindings']) && is_array($command['bindings']) ) { $compiled['bindings']=(array)$command['bindings']; }
                if ( isset($command['depends_on']) && is_array($command['depends_on']) ) { $compiled['depends_on']=(array)$command['depends_on']; }
                $steps[] = $compiled;
            }
            // A caller-provided command list is an ordered program unless it
            // explicitly supplies dependency/binding metadata. This keeps
            // navigate -> viewport -> verify -> state -> screenshot pipelines
            // out of the same parallel wave and avoids semantic reordering.
            $has_explicit_dependencies = false;
            foreach ( $steps as $step ) { if ( ! empty($step['depends_on']) || ! empty($step['bindings']) ) { $has_explicit_dependencies = true; break; } }
            if ( ! $has_explicit_dependencies ) {
                foreach ( $steps as $i => &$step ) { if ( $i > 0 ) { $step['depends_on'] = array($i - 1); } }
                unset($step);
            }
            $dag=self::build_dag($steps);
            if ( empty($dag['valid']) ) {
                return array('compiled'=>false,'compiler_version'=>self::VERSION,'kind'=>'invalid','intent'=>'compound','error'=>(string)($dag['error']??'compound_dag_invalid'),'dag'=>$dag,'normal_discovery_round_trips'=>0,'single_execution_plane'=>true);
            }
            $all_read_only = true; $any_destructive = false;
            foreach ( $steps as $step ) {
                if ( empty( $step['read_only'] ) ) { $all_read_only = false; }
                if ( ! empty( $step['destructive'] ) ) { $any_destructive = true; }
            }
            return array(
                'compiled'=>true, 'compiler_version'=>self::VERSION, 'kind'=>'compound',
                'intent'=>'compound', 'steps'=>$steps, 'dag'=>$dag, 'verification'=>'inline',
                'read_only'=>$all_read_only, 'destructive'=>$any_destructive,
                'normal_discovery_round_trips'=>0, 'single_execution_plane'=>true,
            );
        }

        $pre_domain = self::normalize_intent( (string) ( $envelope['domain'] ?? '' ) );
        $pre_entity = self::normalize_intent( (string) ( $envelope['entity'] ?? '' ) );
        $pre_operation = self::normalize_intent( (string) ( $envelope['operation'] ?? '' ) );
        if ( ( 'browser' === $pre_domain || 'browser' === $pre_entity ) && in_array( $pre_operation, array('resize','set viewport size','set_viewport_size','set viewport','set_viewport'), true ) ) {
            $envelope['domain'] = 'browser';
            $envelope['operation'] = 'viewport';
            if ( empty( $envelope['facet'] ) ) { $envelope['facet'] = 'set'; }
        }
        $args = is_array( $envelope['args'] ?? null ) ? (array) $envelope['args'] : ( is_array( $envelope['params'] ?? null ) ? (array) $envelope['params'] : array() );
        // Browser evaluate has historically been addressed through several equivalent
        // field names by model clients and internal adapters. Canonicalize them here
        // so the public prstudio_command contract cannot silently drop JavaScript
        // source before the Browser Agent sees it.
        $eval_operation = self::normalize_intent( (string) ( $envelope['operation'] ?? '' ) );
        $eval_intent = self::normalize_intent( (string) ( $envelope['intent'] ?? '' ) );
        $eval_domain = self::normalize_intent( (string) ( $envelope['domain'] ?? '' ) );
        $eval_entity = self::normalize_intent( (string) ( $envelope['entity'] ?? '' ) );
        $is_browser_evaluate = in_array( $eval_intent, array('browser.evaluate','playwright_evaluate','browser_evaluate'), true )
            || ( in_array( $eval_operation, array('evaluate','playwright_evaluate','browser_evaluate','javascript_exec','javascript'), true )
                && ( 'browser' === $eval_domain || 'browser' === $eval_entity ) );
        if ( $is_browser_evaluate && ( ! isset( $args['expression'] ) || '' === trim( (string) $args['expression'] ) ) ) {
            foreach ( array('script','source','code','function') as $alias ) {
                if ( isset( $args[$alias] ) && '' !== trim( (string) $args[$alias] ) ) {
                    $args['expression'] = (string) $args[$alias];
                    break;
                }
            }
        }
        $targets = self::targets( $envelope['targets'] ?? ( $envelope['target'] ?? array() ) );
        // Keep the caller's objective in the envelope for audit only. Legacy
        // semantic compatibility code below receives no executable prose.
        $objective = '';

        // Exact structured Browser reads must beat semantic fallback. In particular,
        // domain=browser + operation=tabs previously drifted to files-manage.list.
        $structured_browser_domain = self::segment( (string) ( $envelope['domain'] ?? '' ) );
        $structured_browser_entity = self::segment( (string) ( $envelope['entity'] ?? '' ) );
        $structured_browser_operation = self::segment( (string) ( $envelope['operation'] ?? '' ) );
        $studio_id = strtolower(trim((string)($envelope['operation'] ?? '')));
        if ($studio_id==='media.image.read') {
            $id=filter_var($args['attachment_id']??null,FILTER_VALIDATE_INT,array('options'=>array('min_range'=>1)));
            if (!$id) return array('compiled'=>false,'error'=>'prstudio_media_attachment_id_required','missing_fields'=>array('attachment_id'));
            $variant=$args['variant']??'original';
            if (!in_array($variant,array('original','preview'),true)) return array('compiled'=>false,'error'=>'prstudio_media_variant_invalid');
            return array('compiled'=>true,'compiler_version'=>self::VERSION,'kind'=>'builtin','handler'=>'media_image_read',
                'intent'=>'media.image.read','arguments'=>array('attachment_id'=>$id,'variant'=>$variant),'targets'=>array($id),'executor_lane'=>'wordpress_native',
                'read_only'=>true,'destructive'=>false,'verification'=>'original_image_hash','route_match'=>'structured_media_image');
        }
        $studio_action = str_starts_with($studio_id, 'browser.studio.') ? substr($studio_id, 15) : '';
        if (self::is_browser_studio_page_operation($studio_action)) {
            $payload = array_intersect_key($args, array_flip(array('url','query','role','limit','reload')));
            $tab = filter_var($args['tab_id'] ?? null, FILTER_VALIDATE_INT, array('options'=>array('min_range'=>1))) ?: null;
            if (isset($payload['url']) && (!is_string($payload['url']) || !preg_match('#^https?://#i',$payload['url']))) {
                return array('compiled'=>false, 'error'=>'browser_studio_url_invalid');
            }
            if ($tab === null && empty($payload['url'])) {
                return array('compiled'=>false, 'error'=>'browser_studio_target_required', 'missing_fields'=>array('tab_id|url'));
            }
            if ($studio_action === 'inspect_element' && (!is_string($payload['query'] ?? null) || trim($payload['query']) === '')) {
                return array('compiled'=>false, 'error'=>'browser_studio_query_required', 'missing_fields'=>array('query'));
            }
            if (isset($payload['reload']) && !is_bool($payload['reload'])) {
                return array('compiled'=>false, 'error'=>'browser_studio_reload_must_be_boolean');
            }
            $arguments = array('operation'=>$studio_action, 'payload'=>$payload);
            if ($tab !== null) $arguments['tab_id'] = $tab;
            if (!empty($args['device_id'])) $arguments['device_id'] = $args['device_id'];
            if (isset($args['browser_family'])) {
                $family = is_string($args['browser_family']) ? strtolower(trim($args['browser_family'])) : '';
                if (!in_array($family,array('chrome','edge'),true)) return array('compiled'=>false,'error'=>'browser_studio_family_invalid');
                $arguments['browser_family']=$family;
            }
            return array(
                'compiled'=>true, 'compiler_version'=>self::VERSION, 'kind'=>'tool', 'tool'=>'local_studio', 'intent'=>$studio_id,
                'arguments'=>$arguments, 'targets'=>$targets, 'executor_lane'=>'browser', 'verification'=>'executor_readback',
                'read_only'=>true, 'destructive'=>false, 'route_match'=>'structured_browser_studio',
                'normal_discovery_round_trips'=>0, 'discovery_count'=>0, 'fallback_count'=>0, 'single_execution_plane'=>true,
            );
        }
        if ( ( 'browser' === $structured_browser_domain || 'browser' === $structured_browser_entity ) && in_array( $structured_browser_operation, array( 'tabs', 'list_tabs', 'tabs_list' ), true ) ) {
            return array(
                'compiled'=>true, 'compiler_version'=>self::VERSION, 'kind'=>'tool', 'tool'=>'browser_tabs', 'intent'=>'browser_tabs',
                'arguments'=>$args, 'targets'=>$targets, 'executor_lane'=>'browser', 'verification'=>'inline',
                'read_only'=>true, 'destructive'=>false, 'route_match'=>'structured_browser_tabs_owner',
                'normal_discovery_round_trips'=>0, 'discovery_count'=>0, 'fallback_count'=>0, 'single_execution_plane'=>true,
            );
        }

        // Structured local filesystem requests must retain Local Core ownership.
        // Never remap them to the legacy WordPress /files-manage capability merely
        // because the operation name is compatible.  The WordPress compiler can
        // identify the exact Local Core command, but execution belongs to the
        // declared owner runtime and must be handed off unchanged.
        $local_domain = self::segment( (string) ( $envelope['domain'] ?? '' ) );
        $local_entity = self::segment( (string) ( $envelope['entity'] ?? '' ) );
        $local_status_operation = self::normalize_intent( (string) ( $envelope['operation'] ?? '' ) );
        $local_owner = in_array( $local_domain, array( 'local', 'local_core', 'local_process_state' ), true );
        if ( in_array( $local_status_operation, self::EXACT_LOCAL_READS, true ) ) {
            return self::structured_local_core_route( $local_status_operation, $args, $targets, true, 'structured_exact_local_read' );
        }
        if ( 'local.fs.write' === $local_status_operation ) {
            if ( ! empty( $envelope['read_only'] ) ) {
                return self::invalid_ir( 'read_only_intent_cannot_escalate_to_mutation', $envelope );
            }
            $route = self::structured_local_core_route( 'local.fs.write', $args, $targets, false, 'structured_exact_local_write' );
            $route['mutation'] = true;
            return $route;
        }
        if ( $local_owner && 'filesystem' === $local_entity && 'read_many' === $local_status_operation ) {
            return self::structured_local_core_route( 'local.fs.read_many', $args, $targets, true, 'structured_local_filesystem_read' );
        }
        $local_browser_id = $local_status_operation !== '' ? $local_status_operation : self::normalize_intent((string)($envelope['intent']??''));
        $canonical_browser = str_starts_with($local_browser_id,'local.playwright.');
        if ( $canonical_browser || ( $local_owner && 'playwright' === $local_entity ) ) {
            if ($canonical_browser && ((!$local_owner && $local_domain!=='') || ($local_entity!=='' && $local_entity!=='playwright') || !empty($envelope['facet']))) {
                return self::invalid_ir('local_playwright_owner_conflict',$envelope);
            }
            $operation = $canonical_browser ? substr($local_browser_id,strlen('local.playwright.')) : (string)($envelope['operation']??'');
            if ( ! in_array( 'local.playwright.'.$operation, self::EXACT_LOCAL_PLAYWRIGHT, true ) ) {
                return array( 'compiled'=>false, 'error'=>'local_playwright_operation_unknown', 'operation'=>$operation );
            }
            if ($operation!=='observe' && !empty($envelope['read_only'])) return self::invalid_ir('read_only_intent_cannot_escalate_to_mutation',$envelope);
            $route = self::structured_local_core_route( 'local.playwright.' . $operation, $args, $targets, 'observe' === $operation, 'structured_local_playwright' );
            $route['destructive'] = false;
            $route['mutation'] = 'observe' !== $operation;
            return $route;
        }
        if ( in_array( $local_entity, array( 'local', 'local_core' ), true ) && in_array( $local_status_operation, array( 'task status','task_status','status','poll','continue' ), true ) && ! empty( $args['task_id'] ) ) {
            return array(
                'compiled'=>true, 'compiler_version'=>self::VERSION, 'kind'=>'local_task_status',
                'intent'=>'local.task.status', 'arguments'=>array( 'task_id'=>(string)$args['task_id'] ),
                'executor_lane'=>'local_core', 'route_cost'=>1, 'verification'=>'status_readback',
                'read_only'=>true, 'destructive'=>false, 'normal_discovery_round_trips'=>0, 'single_execution_plane'=>true,
            );
        }
        // Session 20: the Local runtime implements durable skill and workflow
        // opcodes but the WordPress bridge previously exposed none of them.
        // Route typed requests to the existing Local executor, never PHP stubs.
        // Exact operation identifiers also work without an entity alias.
        $raw_registry_operation = strtolower(trim((string)($envelope['operation']??'')));
        $registry_action = PRSTUDIO_UC_Local_Capabilities::action_for($raw_registry_operation);
        if ('' === $registry_action && $local_owner && in_array($local_entity, array('skill','workflow','subtask'), true)) {
            $verb = self::segment($raw_registry_operation);
            if ('workflow' === $local_entity && 'run' === $verb) $verb = 'execute';
            $registry_action = PRSTUDIO_UC_Local_Capabilities::action_for('local.' . $local_entity . '.' . $verb);
        }
        if ('' === $registry_action && in_array($local_domain, array('local','local_core'), true)) {
            $registry_action = PRSTUDIO_UC_Local_Capabilities::action_for('local.' . $raw_registry_operation);
        }
        if ('' !== $registry_action) {
            if (!isset($args['skill_id']) && in_array($registry_action,array('skill.get','skill.delete'),true) && count($targets)===1) $args['skill_id']=(string)$targets[0];
            if (!isset($args['workflow_id']) && in_array($registry_action,array('workflow.get','workflow.delete','workflow.plan','workflow.execute','workflow.resume'),true) && count($targets)===1) $args['workflow_id']=(string)$targets[0];
            $registry_read_only=in_array($registry_action,array('skill.list','skill.get','skill.match','workflow.list','workflow.get','subtask.list'),true);
            if (!$registry_read_only && !empty($envelope['read_only'])) {
                return self::invalid_ir('read_only_intent_cannot_escalate_to_mutation', $envelope);
            }
            return self::structured_local_core_route($registry_action,$args,$targets,$registry_read_only,'structured_local_registry_owner');
        }
        // Desktop observation -> exact window binding -> one UI action -> re-observe.
        // No natural language/content-derived control action is compiled here.
        if ( $local_owner && 'desktop' === $local_entity ) {
            $desktop_operation = strtolower(trim((string)($envelope['operation']??'')));
            $desktop_reads = array(
                'observe'=>'desktop.observe', 'desktop.observe'=>'desktop.observe',
                'windows'=>'desktop.windows.list', 'monitors'=>'desktop.monitors.list',
                'uia_tree'=>'desktop.uia.tree', 'uia_find'=>'desktop.uia.find',
                'clipboard_get'=>'desktop.clipboard.get',
            );
            if ( isset($desktop_reads[$desktop_operation]) ) {
                if ( in_array($desktop_operation,array('uia_tree','uia_find'),true) && empty($args['hwnd']) )
                    return self::invalid_ir('desktop_window_handle_required',$envelope);
                return self::structured_local_core_route($desktop_reads[$desktop_operation],$args,$targets,true,'structured_desktop_read_only');
            }
            if ( in_array($desktop_operation,array('control','desktop.bound'),true) ) {
                $allowed = array('window.focus','window.move_resize','mouse','drag','hotkey',
                                 'type','uia.invoke','uia.set_value','uia.select','uia.scroll');
                $name = strtolower(trim((string)($args['action']??'')));
                if ( ! in_array($name,$allowed,true) ) return self::invalid_ir('desktop_bound_action_not_supported',$envelope);
                if ( empty($args['hwnd']) || !is_numeric($args['hwnd'])
                    || (int)$args['hwnd']<=0 || !preg_match('/^[a-f0-9]{64}$/',(string)($args['expected_window_fingerprint']??'')) )
                    return self::invalid_ir('desktop_bound_fingerprint_or_window_required',$envelope);
                if ( str_starts_with($name,'uia.') && !preg_match('/^[0-9]+(?:,[0-9]+)*$/',(string)($args['expected_uia_runtime_id']??'')) )
                    return self::invalid_ir('desktop_uia_runtime_id_required',$envelope);
                $args['action']=$name;
                return self::structured_local_core_route('desktop.bound',$args,$targets,false,'structured_desktop_bound_control');
            }
            // Screenshots/recordings write local files and require an explicit
            // operation; they are NOT silently classified as read-only probes.
            if ( in_array($desktop_operation,array('screenshot','record'),true) ) {
                $action = 'desktop.'.$desktop_operation;
                return self::structured_local_core_route($action,$args,$targets,false,'structured_desktop_artifact');
            }
            return self::invalid_ir('desktop_operation_not_supported',$envelope);
        }
        $exact_process_start = 'local.process.start' === $local_status_operation;
        if ( $exact_process_start || ( $local_owner && in_array( $local_entity, array( 'process', 'shell', 'terminal', 'command', 'local_core', 'local' ), true ) ) ) {
            $op = $exact_process_start ? 'start' : self::segment( (string) ( $envelope['operation'] ?? '' ) );
            $local_args = $args;

            // `wp prstudio agency ...` is a WordPress-host WP-CLI command, not a
            // desktop Local Agent command. The Local Agent may be paired from a
            // workstation where `wp` and the site filesystem do not exist. Lower
            // this exact maintenance command to the same native Agency runtime.
            $agency_argv = array();
            if ( isset( $local_args['command'] ) && is_string( $local_args['command'] ) ) {
                $agency_argv = self::local_command_argv( (string) $local_args['command'] );
            } elseif ( isset( $local_args['command'] ) && is_array( $local_args['command'] ) ) {
                $agency_argv = array_values( array_map( 'strval', $local_args['command'] ) );
            } elseif ( isset( $local_args['argv'] ) && is_array( $local_args['argv'] ) ) {
                $agency_argv = array_values( array_map( 'strval', $local_args['argv'] ) );
            }
            if ( count( $agency_argv ) >= 4 ) {
                $wp_bin = strtolower( basename( str_replace( '\\', '/', (string) $agency_argv[0] ) ) );
                if ( in_array( $wp_bin, array( 'wp', 'wp.bat', 'wp.cmd', 'wp.phar' ), true )
                    && 'prstudio' === strtolower( (string) $agency_argv[1] )
                    && 'agency' === strtolower( (string) $agency_argv[2] ) ) {
                    $subcommand = strtolower( (string) $agency_argv[3] );
                    if(!in_array($op,array('run','exec','execute','command'),true))return self::invalid_ir('command_operation_route_conflict',$envelope);
                    if(!in_array($subcommand,array('run','status'),true))return self::invalid_ir('command_cli_contract_invalid',$envelope);
                    $seen_flags=array();
                    for($i=4,$n=count($agency_argv);$i<$n;$i++){
                        if('status'===$subcommand)return self::invalid_ir('command_cli_contract_invalid',$envelope);
                        $token=(string)$agency_argv[$i];
                        if(!preg_match('/^--(limit|job)(?:=(.*))?$/',$token,$flag))return self::invalid_ir('command_cli_contract_invalid',$envelope);
                        $key=$flag[1];$value=array_key_exists(2,$flag)?$flag[2]:(string)($agency_argv[++$i]??'');
                        if(isset($seen_flags[$key])||('limit'===$key&&(!preg_match('/^[1-9][0-9]*$/',$value)||(int)$value>100))||('job'===$key&&!preg_match('/^[a-zA-Z0-9_.:-]{1,256}$/',$value)))return self::invalid_ir('command_cli_contract_invalid',$envelope);
                        $seen_flags[$key]=true;
                    }

                    if ( 'run' === $subcommand ) {
                        $limit = 20; $job = '';
                        for ( $i = 4, $n = count( $agency_argv ); $i < $n; $i++ ) {
                            $token = (string) $agency_argv[$i];
                            if ( str_starts_with( $token, '--limit=' ) ) { $limit = (int) substr( $token, 8 ); continue; }
                            if ( '--limit' === $token && isset( $agency_argv[$i+1] ) ) { $limit = (int) $agency_argv[++$i]; continue; }
                            if ( str_starts_with( $token, '--job=' ) ) { $job = (string) substr( $token, 6 ); continue; }
                            if ( '--job' === $token && isset( $agency_argv[$i+1] ) ) { $job = (string) $agency_argv[++$i]; continue; }
                        }
                        return array(
                            'compiled'=>true, 'compiler_version'=>self::VERSION, 'kind'=>'builtin', 'handler'=>'agency_runner_execute',
                            'intent'=>'wordpress.agency.run', 'arguments'=>array( 'limit'=>max(1,min(100,$limit)), 'job'=>$job ),
                            'executor_lane'=>'wordpress_native', 'verification'=>'inline_runtime_result', 'read_only'=>false, 'destructive'=>false,
                            'route_match'=>'structured_wp_cli_agency_native_owner', 'normal_discovery_round_trips'=>0,
                            'discovery_count'=>0, 'fallback_count'=>0, 'single_execution_plane'=>true,
                        );
                    }
                    if ( 'status' === $subcommand ) {
                        return array(
                            'compiled'=>true, 'compiler_version'=>self::VERSION, 'kind'=>'builtin', 'handler'=>'agency_runner_status',
                            'intent'=>'wordpress.agency.status', 'arguments'=>array(), 'executor_lane'=>'wordpress_native',
                            'verification'=>'inline_runtime_result', 'read_only'=>true, 'destructive'=>false,
                            'route_match'=>'structured_wp_cli_agency_native_owner', 'normal_discovery_round_trips'=>0,
                            'discovery_count'=>0, 'fallback_count'=>0, 'single_execution_plane'=>true,
                        );
                    }
                }
            }

            // RP Local Agent 2.0 accepts an executable argument vector in `command`.
            // Older compiler builds emitted `argv`, which the installed agent ignored.
            $embedded_shell = strtolower((string)($local_args['shell_name'] ?? ''));
            if (in_array($embedded_shell, array('powershell','pwsh'), true)) {
                if (isset($local_args['argv']) || (isset($local_args['command']) && !is_string($local_args['command']))) {
                    return self::invalid_ir('local_powershell_requires_script_text', $envelope);
                }
            } elseif ( ! isset( $local_args['command'] ) && isset( $local_args['argv'] ) && is_array( $local_args['argv'] ) ) {
                $local_args['command'] = array_values( array_map( 'strval', $local_args['argv'] ) );
                unset( $local_args['argv'] );
            } elseif ( isset( $local_args['command'] ) && is_string( $local_args['command'] ) ) {
                $argv = self::local_command_argv( (string) $local_args['command'] );
                if ( $argv ) { $local_args['command'] = $argv; }
            }
            if ( in_array( $local_entity, array( 'local_core', 'local' ), true ) && in_array( $op, array( 'status', 'health', 'inspect' ), true ) ) {
                return self::structured_local_core_route( 'local.status', $local_args, $targets, true, 'structured_local_core_status_owner' );
            }
            if ( 'list' === $op && 'process' === $local_entity ) {
                return self::structured_local_core_route( 'local.process.list', $local_args, $targets, true, 'structured_local_process_list_owner' );
            }
            if ( 'status' === $op && ! empty( $local_args['process_id'] ) ) {
                return self::structured_local_core_route( 'local.process.status', $local_args, $targets, true, 'structured_local_process_status_owner' );
            }
            if ( in_array( $op, array( 'read', 'poll', 'continue' ), true ) && ! empty( $local_args['process_id'] ) ) {
                return self::structured_local_core_route( 'local.process.read', $local_args, $targets, true, 'structured_local_process_read_owner' );
            }
            if ( in_array( $op, array( 'write', 'stdin', 'input' ), true ) && ! empty( $local_args['process_id'] ) ) {
                return self::structured_local_core_route( 'local.process.write', $local_args, $targets, false, 'structured_local_process_write_owner' );
            }
            if ( in_array( $op, array( 'terminate', 'kill', 'stop', 'cancel' ), true ) && ! empty( $local_args['process_id'] ) ) {
                return self::structured_local_core_route( 'local.process.terminate', $local_args, $targets, false, 'structured_local_process_terminate_owner' );
            }
            if ( in_array( $op, array( 'start', 'launch', 'spawn' ), true ) ) {
                if ( ! empty( $envelope['read_only'] ) ) {
                    return self::invalid_ir( 'read_only_intent_cannot_escalate_to_mutation', $envelope );
                }
                if ( ! isset( $local_args['cwd'] ) ) { $local_args['cwd'] = '.'; }
                return self::structured_local_core_route( 'local.process.start', $local_args, $targets, false, 'structured_local_process_start_owner' );
            }
            if ( in_array( $op, array( 'run', 'exec', 'execute', 'command' ), true ) ) {
                if ( ! isset( $local_args['cwd'] ) ) { $local_args['cwd'] = '.'; }
                return self::structured_local_core_route( 'local.shell.exec', $local_args, $targets, false, 'structured_local_shell_exec_owner' );
            }
        }
        if ( $local_owner && in_array( $local_entity, array( 'filesystem', 'files', 'file', 'fs' ), true ) ) {
            $local_operation = self::filesystem_operation_alias( (string) ( $envelope['operation'] ?? '' ) );
            $local_operation_map = array(
                'list'=>'list', 'read'=>'read', 'stat'=>'stat', 'info'=>'stat',
                'find'=>'find', 'search'=>'find', 'search_name'=>'find', 'search_content'=>'find',
                'hash'=>'hash', 'write'=>'write', 'patch'=>'patch', 'edit'=>'patch', 'replace'=>'patch',
                'delete'=>'delete', 'remove'=>'delete', 'cleanup_empty'=>'cleanup_empty', 'cleanup'=>'cleanup_empty',
            );
            if ( isset( $local_operation_map[ $local_operation ] ) ) {
                $local_id = 'local.fs.' . $local_operation_map[ $local_operation ];
                $known_inventory = array();
                $operation_contract = null;
                if ( class_exists( 'PRSTUDIO_UC_Complete_Runtime_Registry' ) ) {
                    try {
                        $exact = PRSTUDIO_UC_Complete_Runtime_Registry::unified_resolve_exact(
                            $local_id,
                            array( 'local_core_commands', 'local_core_services', 'mcp_tools_local_core' )
                        );
                        $item = is_array( $exact['item'] ?? null ) ? (array) $exact['item'] : array();
                        if ( $item ) {
                            $known_inventory[] = $item;
                            $contract_meta = PRSTUDIO_UC_Complete_Runtime_Registry::operation_contract_for_item( $item );
                            $operation_contract = $contract_meta['contract'] ?? null;
                        }
                    } catch ( Throwable $ignored ) {}
                }
                $local_args = $args;
                if ( ! isset( $local_args['path'] ) && $targets ) { $local_args['path'] = (string) $targets[0]; }
                $read_only = in_array( $local_operation_map[ $local_operation ], array( 'list','read','stat','find','hash' ), true );
                return array(
                    'compiled'=>true,
                    'compiler_version'=>self::VERSION,
                    'kind'=>'local_core',
                    'intent'=>$local_id,
                    'action'=>$local_id,
                    'known_inventory'=>$known_inventory,
                    'operation_contract'=>$operation_contract,
                    'owner_runtime'=>'local_core',
                    'executor_lane'=>'local_core',
                    'targets'=>$targets,
                    'arguments'=>$local_args,
                    'verification'=>'resident_contract_readback',
                    'read_only'=>$read_only,
                    'destructive'=>! $read_only,
                    'route_match'=>'structured_local_filesystem_owner',
                    'normal_discovery_round_trips'=>0,
                    'discovery_count'=>0,
                    'fallback_count'=>0,
                    'route_resolution_calls'=>1,
                    'single_execution_plane'=>true,
                );
            }
        }
        // Public continuation path for Browser Agent tasks. RpSuite exposes only
        // prstudio_command, so queued task follow-up must itself be encodable as
        // prstudio_command rather than pointing the model at hidden browser_status.
        $entity_hint = self::normalize_intent( (string) ( $envelope['entity'] ?? '' ) );
        $operation_hint = self::normalize_intent( (string) ( $envelope['operation'] ?? '' ) );
        $task_args = is_array( $envelope['args'] ?? null ) ? (array) $envelope['args'] : array();
        if ( ( 'browser' === $entity_hint || isset($task_args['task_id']) ) && in_array( $operation_hint, array('status','task status','task_status','poll','continue'), true ) && ! empty($task_args['task_id']) ) {
            return array(
                'compiled'=>true, 'compiler_version'=>self::VERSION, 'kind'=>'tool',
                'tool'=>'browser_action', 'intent'=>'browser.task.status',
                'arguments'=>array('action'=>'playwright_status','arguments'=>array('task_id'=>(string)$task_args['task_id'])),
                'opcode'=>0, 'executor_lane'=>'browser', 'route_cost'=>10,
                'verification'=>'status_readback', 'read_only'=>true, 'destructive'=>false, 'normal_discovery_round_trips'=>0, 'single_execution_plane'=>true,
            );
        }
        if ( 'job' === $entity_hint && in_array( $operation_hint, array('status','job status','job_status','poll','continue'), true ) && ! empty($task_args['job_id']) ) {
            return array(
                'compiled'=>true, 'compiler_version'=>self::VERSION, 'kind'=>'tool',
                'tool'=>'prstudio_job_get', 'intent'=>'job.status',
                'arguments'=>array('job_id'=>(string)$task_args['job_id'],'wait_seconds'=>max(0,min(25,(int)($task_args['wait_seconds']??5)))),
                'opcode'=>0, 'executor_lane'=>'wordpress_native', 'route_cost'=>5,
                'verification'=>'status_readback', 'read_only'=>true, 'destructive'=>false, 'normal_discovery_round_trips'=>0, 'single_execution_plane'=>true,
            );
        }
        $domain_hint = self::normalize_intent( (string) ( $envelope['domain'] ?? '' ) );
        // Profile APIs retain the same Browser execution plane and public command
        // envelope. Exact family/operation routing precedes registry discovery.
        if ( 'browser' === $domain_hint || 'browser' === $entity_hint ) {
            $profile_ops = array(
                'history'=>array('search','visits','add','delete_url'),
                'bookmarks'=>array('children','get','search','create','update','move','remove'),
                'downloads'=>array('search','start','status','pause','resume','cancel'),
            );
            $family = (string) ( $envelope['operation'] ?? '' );
            $facet = (string) ( $envelope['facet'] ?? '' );
            if ( isset($profile_ops[$family]) && in_array($facet,$profile_ops[$family],true) ) {
                $read_only = in_array($family.'.'.$facet,array('history.search','history.visits','bookmarks.children','bookmarks.get','bookmarks.search','downloads.search','downloads.status'),true);
                return array(
                    'compiled'=>true,'compiler_version'=>self::VERSION,'kind'=>'tool','tool'=>'browser_action',
                    'intent'=>'browser.'.$family.'.'.$facet,
                    'arguments'=>array('action'=>'prstudio_command','arguments'=>self::browser_command_arguments($envelope,$objective)),
                    'opcode'=>0,'executor_lane'=>'browser','route_cost'=>5,'verification'=>'resident_profile_readback',
                    'read_only'=>$read_only,'destructive'=>!$read_only,'route_match'=>'structured_browser_profile_owner',
                    'normal_discovery_round_trips'=>0,'discovery_count'=>0,'fallback_count'=>0,'single_execution_plane'=>true,
                );
            }
            if ( 'snapshot' === $operation_hint && isset($task_args['observation_mode']) && in_array($task_args['observation_mode'],array('full','diff'),true) ) {
                $observe = self::browser_command_arguments($envelope,$objective);
                unset($observe['args'],$observe['params']);
                $observe = array_replace($observe,$task_args);
                return array(
                    'compiled'=>true,'compiler_version'=>self::VERSION,'kind'=>'tool','tool'=>'browser_action','intent'=>'browser.snapshot.semantic',
                    'arguments'=>array('action'=>'playwright_locator_snapshot','arguments'=>$observe),
                    'opcode'=>0,'executor_lane'=>'browser','route_cost'=>5,'verification'=>'semantic_observation_readback',
                    'read_only'=>true,'destructive'=>false,'route_match'=>'structured_browser_semantic_snapshot',
                    'normal_discovery_round_trips'=>0,'single_execution_plane'=>true,
                );
            }
        }
        $visual_entities = array('browser','homepage','home','page','site','frontend','wordpress');
        if ( ( 'browser' === $domain_hint || in_array( $entity_hint, $visual_entities, true ) ) && in_array( $operation_hint, array('snapshot','observe','verify','verification'), true ) ) {
            $observe = self::browser_command_arguments( $envelope, $objective );
            // The browser protocol expects observation options at the action
            // argument root. Do not let browser_command_arguments() re-nest an
            // envelope `args` object and hide visualComparison/evidence flags.
            unset( $observe['args'], $observe['params'] );
            $observe = array_replace( $observe, $task_args );
            $observe['includeScreenshot'] = true;
            $observe['detail'] = (string) ( $task_args['detail'] ?? 'compact' );
            return array(
                'compiled'=>true, 'compiler_version'=>self::VERSION, 'kind'=>'tool',
                'tool'=>'browser_action', 'intent'=>'browser.verify',
                'arguments'=>array('action'=>'playwright_observation_bundle','arguments'=>$observe),
                'opcode'=>0, 'executor_lane'=>'browser', 'route_cost'=>15,
                'verification'=>'inline_observation', 'read_only'=>true, 'destructive'=>false, 'normal_discovery_round_trips'=>0, 'single_execution_plane'=>true,
            );
        }
        // A persisted visual-change plan resolves the technical owner before
        // any mutation. This is a deterministic read-only lane, never a failed
        // write used as target discovery.
        if ( in_array( $entity_hint, array('homepage','page','site','wordpress'), true ) && in_array( $operation_hint, array('resolve_target','resolve_implementation_target','implementation_context'), true ) ) {
            $context = self::browser_command_arguments( $envelope, $objective );
            unset( $context['args'], $context['params'] );
            $context = array_replace( $context, $task_args );
            $context['read_only'] = true;
            $context['target_binding_required'] = true;
            $context['continuation_mode'] = 'visual_target_binding_before_mutation';
            return array(
                'compiled'=>true, 'compiler_version'=>self::VERSION, 'kind'=>'tool',
                'tool'=>'prstudio_site_implementation_context', 'intent'=>'objective.target.resolve',
                'arguments'=>$context, 'opcode'=>0, 'executor_lane'=>'wordpress_native', 'route_cost'=>4,
                'objective_fallback'=>false, 'continuation_expected'=>true,
                'verification'=>'target_binding_readback', 'read_only'=>true, 'destructive'=>false,
                'route_match'=>'visual_target_binding_before_mutation',
                'normal_discovery_round_trips'=>0, 'discovery_count'=>0, 'fallback_count'=>0,
                'route_resolution_calls'=>1, 'single_execution_plane'=>true,
            );
        }
        if ( '' !== $objective && '' === trim((string)($envelope['intent']??'')) && '' === trim((string)($envelope['operation']??'')) && self::destructive_constraint_only( $objective ) ) {
            return array(
                'compiled'=>false, 'compiler_version'=>self::VERSION, 'kind'=>'constraint_only',
                'error'=>'command_constraint_only', 'message'=>'The objective contains only negated destructive language; no mutation was compiled.',
                'targets'=>$targets, 'arguments'=>$args, 'verification'=>'none', 'retryable'=>false,
                'normal_discovery_round_trips'=>0, 'discovery_count'=>0, 'fallback_count'=>0,
                'route_resolution_calls'=>0, 'single_execution_plane'=>true,
            );
        }
        // Canonical command IDs and configured aliases are stronger evidence
        // than semantic/natural-language families. Promote an exact objective
        // to structured intent before baseline/accessibility/checkout heuristics
        // so a known capability can never be reinterpreted as a different DAG.
        if ( '' !== $objective && '' === trim((string)($envelope['intent']??'')) && '' === trim((string)($envelope['operation']??'')) ) {
            $objective_exact = self::lookup( $objective );
            if ( null !== $objective_exact ) { $envelope['intent'] = (string) $objective_exact['intent']; }
        }
        if ( '' !== $objective && '' === trim((string)($envelope['intent']??'')) && '' === trim((string)($envelope['operation']??'')) ) {
            $objective_text = self::normalize_intent( $objective );
            $visual_change_route = self::objective_visual_change_preflight_route( $objective, $args, $targets );
            if ( $visual_change_route ) { return $visual_change_route; }
            $visual_journey_route = self::objective_visual_journey_route( $objective, $args );
            if ( $visual_journey_route ) { return $visual_journey_route; }
            $baseline_route = self::objective_browser_baseline_route( $objective, $args );
            if ( $baseline_route ) { return $baseline_route; }
            $atomic_browser_route = self::objective_browser_atomic_route( $objective, $args );
            if ( $atomic_browser_route ) { return $atomic_browser_route; }
            // Plain page-screenshot language without an explicit viewport is
            // still deterministic. Resolve it before the generic browser lane
            // so `take page screenshot` and `screenshot pagina` converge.
            if ( preg_match('/\b(?:take\s+(?:a\s+)?(?:page\s+)?screenshot|screenshot\s+(?:the\s+)?page|cattura\s+(?:uno\s+)?screenshot|screenshot\s+pagina)\b/', $objective_text) ) {
                return self::compile( array('intent'=>'browser.screenshot','args'=>$args) );
            }
            if ( self::objective_requires_resident_preflight( $objective ) ) {
                $context = self::browser_command_arguments( $envelope, $objective );
                $context['zero_context'] = true;
                $context['preflight_mode'] = 'resident_multi_domain';
                $context['continuation_mode'] = 'resident_discover_inspect_plan_execute';
                return array(
                    'compiled'=>true, 'compiler_version'=>self::VERSION, 'kind'=>'tool',
                    'tool'=>'prstudio_resident_preflight', 'intent'=>'objective.preflight.multi_domain',
                    'arguments'=>$context, 'opcode'=>0, 'executor_lane'=>'wordpress_native', 'route_cost'=>20,
                    'objective_fallback'=>true, 'continuation_expected'=>true,
                    'verification'=>'resident_self_knowledge_and_runtime_context_before_mutation', 'read_only'=>true, 'destructive'=>false,
                    'route_match'=>'resident_multi_domain_preflight',
                    'normal_discovery_round_trips'=>0, 'discovery_count'=>1, 'fallback_count'=>0,
                    'route_resolution_calls'=>1, 'single_execution_plane'=>true,
                );
            }
            if ( self::objective_explicit_read_only_probe( $objective ) || self::objective_staged_preflight( $objective ) ) {
                $context = self::browser_command_arguments( $envelope, $objective );
                $context['zero_context'] = true;
                $context['preflight_mode'] = self::objective_explicit_read_only_probe( $objective ) ? 'explicit_read_only_probe' : 'resident_staged_preflight';
                $context['continuation_mode'] = 'resident_discover_inspect_plan_execute';
                $context['read_only'] = true;
                return array(
                    'compiled'=>true, 'compiler_version'=>self::VERSION, 'kind'=>'tool',
                    'tool'=>'prstudio_resident_preflight', 'intent'=>'objective.preflight.read_only',
                    'arguments'=>$context, 'opcode'=>0, 'executor_lane'=>'wordpress_native', 'route_cost'=>5,
                    'objective_fallback'=>true, 'continuation_expected'=>true,
                    'verification'=>'resident_read_only_preflight_before_any_mutation', 'read_only'=>true, 'destructive'=>false,
                    'route_match'=>'explicit_read_only_or_staged_preflight',
                    'normal_discovery_round_trips'=>0, 'discovery_count'=>1, 'fallback_count'=>0,
                    'route_resolution_calls'=>1, 'single_execution_plane'=>true,
                );
            }
            $resident_workflows = self::objective_resident_workflow_commands( $objective );
            if ( $resident_workflows ) {
                if ( 1 === count( $resident_workflows ) ) { return self::compile( $resident_workflows[0] ); }
                return self::compile( array('commands'=>$resident_workflows) );
            }
            // Checkout is a dedicated browser/commerce objective. Never collapse it
            // to order listing, generic health, or a plugin operation. The Browser
            // Agent owns the live session and performs a current-state E2E audit.
            if ( preg_match('/\bcheckout\b/', $objective_text) ) {
                return array(
                    'compiled'=>true, 'compiler_version'=>self::VERSION, 'kind'=>'tool',
                    'tool'=>'browser_action', 'intent'=>'browser.checkout.e2e_diagnostic',
                    'arguments'=>array('action'=>'playwright_checkout_smoke_test','arguments'=>array_replace($args,array(
                        'objective'=>$objective,
                        'diagnostic_mode'=>'enterprise_e2e',
                        'verify_ajax'=>true,
                        'verify_payment_gateways'=>true,
                        'collect_core_web_vitals'=>true,
                        'collect_js_coverage'=>true,
                        'collect_network_summary'=>true,
                    ))),
                    'opcode'=>0, 'executor_lane'=>'browser', 'route_cost'=>10,
                    'verification'=>'checkout_e2e_current_session', 'read_only'=>true, 'destructive'=>false, 'normal_discovery_round_trips'=>0, 'single_execution_plane'=>true,
                );
            }
            $compound_commands = self::objective_compound_commands( $objective );
            if ( $compound_commands ) { return self::compile( array( 'commands'=>$compound_commands ) ); }
        }
        $candidates = self::ir_candidates($envelope);
        if ( ! $candidates ) {
            return array( 'compiled'=>false, 'kind'=>'invalid', 'error'=>'command_ir_required', 'verification'=>'inline', 'normal_discovery_round_trips'=>0 );
        }
        // Exact/generated routes and deterministic high-frequency families are
        // free resident lookups. Only the semantic registry search consumes the
        // single bounded fallback budget.
        $discovery_budget = self::DISCOVERY_BUDGET;
        $found = self::lookup_ir( $envelope );
        if ( null === $found && '' !== $objective ) {
            $found = self::objective_filesystem_route( $objective );
        }
        // Exact installed identifiers are resolved by the same Unified Authority
        // before generic semantic/browser heuristics. Preserve owner and contract;
        // never rediscover a merely similar operation after an argument error.
        if ( null === $found && '' !== $objective && class_exists('PRSTUDIO_UC_Complete_Runtime_Registry') ) {
            $exact = PRSTUDIO_UC_Complete_Runtime_Registry::unified_resolve_exact( trim($objective), array('browser_actions','browser_action_shadow','local_core_commands','local_core_services','mcp_tools_wordpress','mcp_tools_local_core','wordpress_woocommerce_operations','routes') );
            $exact_item = is_array($exact['item']??null) ? (array)$exact['item'] : array();
            if ( $exact_item ) {
                $ek=(string)($exact_item['kind']??''); $eid=(string)($exact_item['id']??'');
                $contract=PRSTUDIO_UC_Complete_Runtime_Registry::operation_contract_for_item($exact_item);
                if('browser_actions'===$ek){
                    $resolution=PRSTUDIO_UC_Complete_Runtime_Registry::browser_action_resolution($eid);
                    if(!empty($resolution['protocol_executable']))return array('compiled'=>true,'compiler_version'=>self::VERSION,'kind'=>'tool','tool'=>'browser_action','intent'=>$eid,'arguments'=>array('action'=>(string)($resolution['canonical_action']??$eid),'arguments'=>$args),'opcode'=>0,'executor_lane'=>'browser','route_cost'=>100,'verification'=>'inline','operation_contract'=>$contract['contract']??null,'route_match'=>'unified_exact_browser_action','normal_discovery_round_trips'=>0,'discovery_count'=>0,'fallback_count'=>0,'route_resolution_calls'=>1,'single_execution_plane'=>true);
                }
                if('browser_action_shadow'===$ek){
                    return array('compiled'=>false,'compiler_version'=>self::VERSION,'kind'=>'known_inventory_item','intent'=>$eid,'error'=>'browser_shadow_reowned','message'=>'This historical Browser identifier is known but is not protocol-executable. Preserve the identifier and use its declared native owner; do not send it to Browser.','known_inventory'=>array($exact_item),'operation_contract'=>$contract['contract']??null,'owner_runtime'=>(string)($exact_item['owner_runtime']??'non_browser_declared_owner'),'targets'=>$targets,'arguments'=>$args,'verification'=>'resident_contract_readback','retryable'=>true,'next_action'=>'execute_same_exact_identifier_through_declared_owner_runtime','route_match'=>'unified_exact_non_browser_shadow','normal_discovery_round_trips'=>0,'discovery_count'=>0,'fallback_count'=>0,'route_resolution_calls'=>1,'single_execution_plane'=>true);
                }
                if('local_core_commands'===$ek && str_starts_with($eid,'local.')){
                    return array('compiled'=>true,'compiler_version'=>self::VERSION,'kind'=>'local_core','intent'=>$eid,'action'=>$eid,'known_inventory'=>array($exact_item),'operation_contract'=>$contract['contract']??null,'owner_runtime'=>'local_core','targets'=>$targets,'arguments'=>$args,'verification'=>'resident_contract_readback','read_only'=>(bool)($exact_item['read_only']??false),'destructive'=>(bool)($exact_item['mutation']??false),'route_match'=>'unified_exact_local_agent','normal_discovery_round_trips'=>0,'discovery_count'=>0,'fallback_count'=>0,'route_resolution_calls'=>1,'single_execution_plane'=>true);
                }
                if('mcp_tools_local_core'===$ek){
                    $legacy_local_map=array(
                        'prstudio_fs_cleanup_empty'=>'local.fs.cleanup_empty','prstudio_fs_delete'=>'local.fs.delete','prstudio_fs_find'=>'local.fs.find','prstudio_fs_hash'=>'local.fs.hash','prstudio_fs_list'=>'local.fs.list','prstudio_fs_patch'=>'local.fs.patch','prstudio_fs_read'=>'local.fs.read','prstudio_fs_stat'=>'local.fs.stat','prstudio_fs_write'=>'local.fs.write',
                        'prstudio_local_status'=>'local.status','prstudio_shell_exec'=>'local.shell.exec','prstudio_process_start'=>'local.process.start','prstudio_process_read'=>'local.process.read','prstudio_process_write'=>'local.process.write','prstudio_process_terminate'=>'local.process.terminate'
                    );
                    if(isset($legacy_local_map[$eid])){
                        $local_action=$legacy_local_map[$eid];
                        return array('compiled'=>true,'compiler_version'=>self::VERSION,'kind'=>'local_core','intent'=>$eid,'action'=>$local_action,'legacy_operation_id'=>$eid,'known_inventory'=>array($exact_item),'operation_contract'=>$contract['contract']??null,'owner_runtime'=>'local_core','targets'=>$targets,'arguments'=>$args,'verification'=>'resident_contract_readback','read_only'=>(bool)($exact_item['read_only']??false),'destructive'=>(bool)($exact_item['mutation']??false),'route_match'=>'unified_exact_local_agent_compat','normal_discovery_round_trips'=>0,'discovery_count'=>0,'fallback_count'=>0,'route_resolution_calls'=>1,'single_execution_plane'=>true);
                    }
                }
                if(in_array($ek,array('local_core_commands','local_core_services','mcp_tools_wordpress','mcp_tools_local_core'),true)){
                    $owner=str_starts_with($ek,'local_core')||'mcp_tools_local_core'===$ek?'local_core':'wordpress';
                    return array('compiled'=>false,'compiler_version'=>self::VERSION,'kind'=>'known_inventory_item','intent'=>$eid,'error'=>'exact_identifier_owner_runtime_required','message'=>'Exact installed identifier resolved deterministically. Preserve this identifier and its declared owner; do not perform semantic rediscovery.','known_inventory'=>array($exact_item),'operation_contract'=>$contract['contract']??null,'owner_runtime'=>$owner,'targets'=>$targets,'arguments'=>$args,'verification'=>'resident_contract_readback','retryable'=>true,'next_action'=>'execute_same_exact_identifier_through_declared_owner_runtime','route_match'=>'unified_exact_owner','normal_discovery_round_trips'=>0,'discovery_count'=>0,'fallback_count'=>0,'route_resolution_calls'=>1,'single_execution_plane'=>true);
                }
            }
        }
        // A known exact/alias route always wins. Generic Browser delegation is
        // considered only after resident exact routing and filesystem authority.
        if ( null === $found && '' !== $objective && self::looks_like_browser_objective( $objective ) && '' === trim((string)($envelope['intent']??'')) && '' === trim((string)($envelope['operation']??'')) ) {
            return array(
                'compiled'=>true, 'compiler_version'=>self::VERSION, 'kind'=>'tool',
                'tool'=>'browser_action', 'intent'=>'browser.command',
                'arguments'=>array('action'=>'prstudio_command','arguments'=>self::browser_command_arguments($envelope,$objective)),
                'opcode'=>0, 'executor_lane'=>'browser', 'route_cost'=>100,
                'verification'=>'inline', 'normal_discovery_round_trips'=>0, 'single_execution_plane'=>true,
            );
        }
        if ( null === $found && '' !== $objective ) {
            $found = self::objective_beginner_route( $objective );
        }
        if ( null === $found && '' !== $objective ) {
            $found = self::objective_family_route( $objective );
        }
        if ( null === $found && '' !== $objective && $discovery_budget > 0 ) {
            $discovery_budget--;
            $found = self::objective_registry_route( $objective, $envelope );
        }
        if ( null === $found && '' !== $objective && self::looks_like_site_implementation_objective( $objective ) ) {
            $context = self::browser_command_arguments( $envelope, $objective );
            $context['zero_context'] = true;
            $context['continuation_mode'] = 'native_site_implementation_context';
            return array(
                'compiled'=>true, 'compiler_version'=>self::VERSION, 'kind'=>'tool',
                'tool'=>'prstudio_site_implementation_context', 'intent'=>'objective.contextualize.site_implementation',
                'arguments'=>$context,
                'opcode'=>0, 'executor_lane'=>'wordpress_native', 'route_cost'=>35,
                'objective_fallback'=>true, 'continuation_expected'=>true,
                'verification'=>'wordpress_runtime_context_before_native_mutation', 'read_only'=>true, 'destructive'=>false, 'normal_discovery_round_trips'=>0, 'single_execution_plane'=>true,
            );
        }
        if ( null === $found && '' !== $objective && class_exists( 'PRSTUDIO_UC_Complete_Runtime_Registry' ) ) {
            $known = PRSTUDIO_UC_Complete_Runtime_Registry::resolve_known( trim( $objective ) );
            if ( ! $known ) { $known = PRSTUDIO_UC_Complete_Runtime_Registry::resolve_known( self::normalize_intent( $objective ) ); }
            // If the same identifier exists in WordPress and Browser inventories,
            // the declared native owner wins. Browser is considered only after
            // all native operation candidates have been exhausted.
            foreach ( $known as $item ) {
                if ( 'wordpress_woocommerce_operations' !== (string) ( $item['kind'] ?? '' ) ) { continue; }
                $id = (string) ( $item['id'] ?? '' );
                $detail = PRSTUDIO_UC_Complete_Runtime_Registry::detail( 'wordpress_woocommerce_operations', $id );
                if ( ! is_array($detail) || 'wordpress' !== strtolower((string)($detail['executor']??'')) ) { continue; }
                $action = (string)($detail['action']??$id);
                $native = self::lookup_route_action_compat( $action, self::runtime_routes() );
                if ( null === $native ) { $native = self::lookup_route_action_compat( $id, self::runtime_routes() ); }
                if ( null === $native ) {
                    $unified = PRSTUDIO_UC_Complete_Runtime_Registry::unified_object( 'wordpress_woocommerce_operations', $id );
                    $agency_meta = $unified ? array_replace( $detail, $unified ) : $detail;
                    $native = self::agency_action_route( $action, (string)($agency_meta['strategy']??''), $agency_meta );
                }
                if ( null !== $native ) { $found = $native; $found['match']='complete_runtime_registry_native_owner'; break; }
            }
            if ( null === $found ) {
                foreach ( $known as $item ) {
                    if ( 'browser_actions' !== (string) ( $item['kind'] ?? '' ) ) { continue; }
                    $id = (string) ( $item['id'] ?? '' );
                    $resolution = PRSTUDIO_UC_Complete_Runtime_Registry::browser_action_resolution( $id );
                    if ( empty( $resolution['protocol_executable'] ) ) { continue; }
                    $action = (string) ( $resolution['canonical_action'] ?? $id );
                    return array(
                        'compiled'=>true,'compiler_version'=>self::VERSION,'kind'=>'tool','tool'=>'browser_action',
                        'intent'=>$id,'arguments'=>array('action'=>$action,'arguments'=>$args),
                        'opcode'=>0,'executor_lane'=>'browser','route_cost'=>100,'verification'=>'inline',
                        'route_match'=>'complete_runtime_registry_browser_action_canonical','normal_discovery_round_trips'=>0,'single_execution_plane'=>true,
                    );
                }
            }
            if ( $known && null === $found ) {
                $first=is_array($known[0]??null)?(array)$known[0]:array();
                $uitem=$first?PRSTUDIO_UC_Complete_Runtime_Registry::unified_object((string)($first['kind']??''),(string)($first['id']??'')):array();
                $contract=$uitem?PRSTUDIO_UC_Complete_Runtime_Registry::operation_contract_for_item($uitem):array();
                return array(
                    'compiled'=>false,'compiler_version'=>self::VERSION,'kind'=>'known_inventory_item',
                    'error'=>'command_known_but_not_executable_on_wordpress_runtime',
                    'message'=>'The requested identifier is present in the installed inventory. Preserve the exact operation and declared owner; correct arguments or execution runtime without semantic rediscovery.',
                    'known_inventory'=>$known,'operation_contract'=>$contract['contract']??null,'targets'=>$targets,'arguments'=>$args,'verification'=>'resident_contract_readback','retryable'=>true,
                    'next_action'=>'use_declared_owner_runtime_same_exact_operation','normal_discovery_round_trips'=>0,'discovery_count'=>self::DISCOVERY_BUDGET-$discovery_budget,
                    'fallback_count'=>0,'route_resolution_calls'=>1+(self::DISCOVERY_BUDGET-$discovery_budget),'single_execution_plane'=>true,
                );
            }
        }
        if ( null === $found ) {
            return array(
                'compiled'=>false, 'compiler_version'=>self::VERSION, 'kind'=>'invalid',
                'error'=>'command_route_unresolved',
                'message'=>'No executor route could be proven from the supplied objective. Preserve the objective and add only any concrete target/path/entity evidence already available; do not perform capability discovery.',
                'targets'=>$targets, 'arguments'=>$args, 'verification'=>'inline',
                'retryable'=>false, 'next_action'=>'supply_supported_domain_entity_operation',
                'normal_discovery_round_trips'=>0, 'discovery_count'=>self::DISCOVERY_BUDGET - $discovery_budget, 'fallback_count'=>0,
                'route_resolution_calls'=>1 + (self::DISCOVERY_BUDGET - $discovery_budget), 'single_execution_plane'=>true,
            );
        }
        $canonical = (string) $found['intent'];
        $route = (array) $found['route'];
        $kind = (string) ( $route['kind'] ?? '' );

        // Audited fast path: if an executor is intentionally single-target, expand
        // multiple independent targets into one server-side parallelizable DAG.
        // This preserves the one MCP call without passing an invalid array to a
        // scalar-only capability contract.
        if ( ! empty( $route['expand_targets'] ) && count( $targets ) > 1 ) {
            $steps = array();
            foreach ( $targets as $target ) {
                $child = $envelope;
                $child['targets'] = array( $target );
                unset( $child['commands'] );
                $steps[] = self::compile( $child );
            }
            foreach ( $steps as $i=>$step ) {
                if ( empty($step['compiled']) ) { return array('compiled'=>false,'compiler_version'=>self::VERSION,'kind'=>'invalid','intent'=>$canonical,'error'=>'expanded_target_compile_failed','step'=>$i,'step_error'=>$step,'normal_discovery_round_trips'=>0,'single_execution_plane'=>true); }
            }
            $dag=self::build_dag($steps);
            if ( empty($dag['valid']) ) { return array('compiled'=>false,'compiler_version'=>self::VERSION,'kind'=>'invalid','intent'=>$canonical,'error'=>(string)($dag['error']??'compound_dag_invalid'),'dag'=>$dag,'normal_discovery_round_trips'=>0,'single_execution_plane'=>true); }
            $all_read_only = true; $any_destructive = false;
            foreach ( $steps as $step ) {
                if ( empty( $step['read_only'] ) ) { $all_read_only = false; }
                if ( ! empty( $step['destructive'] ) ) { $any_destructive = true; }
            }
            return array(
                'compiled'=>true,'compiler_version'=>self::VERSION,'kind'=>'compound','intent'=>$canonical,
                'steps'=>$steps,'dag'=>$dag,'verification'=>'inline','read_only'=>$all_read_only,'destructive'=>$any_destructive,
                'normal_discovery_round_trips'=>0,'single_execution_plane'=>true,'expanded_targets'=>count($targets),
            );
        }

        // RpSuite 2.0.0 fuses the common ensure+assign brand goal into one WordPress native primitive.
        if ( 'builtin' === $kind && 'commerce_product_brand_ensure_and_assign' === (string) ( $route['handler'] ?? '' ) ) {
            $arguments = array(
                'product_ids'=>$targets,
                'brand_name'=>(string)($args['brand_name']??$args['name']??$args['brand']??''),
                'brand_slug'=>(string)($args['brand_slug']??$args['slug']??''),
                'append'=>array_key_exists('append',$args)?(bool)$args['append']:true,
            );
            return array_merge(array(
                'compiled'=>true,'compiler_version'=>self::VERSION,'kind'=>'builtin','handler'=>'commerce_product_brand_ensure_and_assign',
                'intent'=>$canonical,'arguments'=>$arguments,'verification'=>'inline','normal_discovery_round_trips'=>0,
                'route_match'=>(string)$found['match'],'batch'=>count($targets)>1,'single_execution_plane'=>true,
            ),self::route_meta($route));
        }

        if ( 'builtin' === $kind && 'wordpress_plugin_update' === (string) ( $route['handler'] ?? '' ) ) {
            $plugins = $targets ?: self::targets( $args['plugins'] ?? array() );
            return array_merge(array(
                'compiled'=>true,'compiler_version'=>self::VERSION,'kind'=>'builtin','handler'=>'wordpress_plugin_update',
                'intent'=>$canonical,'arguments'=>array('plugins'=>$plugins),'verification'=>'inline','normal_discovery_round_trips'=>0,
                'route_match'=>(string)$found['match'],'batch'=>count($plugins)>1,'single_execution_plane'=>true,
            ),self::route_meta($route));
        }

        $arguments = array_merge( (array) ( $route['defaults'] ?? array() ), $args );
        $arguments = self::normalize_filesystem_arguments( $canonical, $arguments );
        $arguments = self::apply_targets( $arguments, $targets, $route, $canonical );
        $missing_filesystem = self::filesystem_missing_arguments( $canonical, $arguments );
        if ( $missing_filesystem ) {
            $contract=class_exists('PRSTUDIO_UC_Complete_Runtime_Registry')?PRSTUDIO_UC_Complete_Runtime_Registry::operation_contract_exact($canonical,array('routes','capabilities')):array();
            $c=is_array($contract['contract']??null)?(array)$contract['contract']:array();
            return array(
                'compiled'=>false,'compiler_version'=>self::VERSION,'kind'=>'invalid','intent'=>$canonical,
                'error'=>'filesystem_arguments_required','missing'=>$missing_filesystem,'missing_fields'=>$missing_filesystem,'arguments'=>$arguments,
                'required_fields'=>(array)($c['required_fields']??array()),'optional_fields'=>(array)($c['optional_fields']??array()),'input_schema'=>(array)($c['input_schema']??array()),'example'=>(array)($c['example']??array()),'operation_contract'=>$c?:null,
                'corrective_action'=>'supply_missing_fields_and_retry_same_operation_without_rediscovery','verification'=>'none','retryable'=>true,'normal_discovery_round_trips'=>0,'discovery_count'=>0,
                'fallback_count'=>0,'route_resolution_calls'=>1,'single_execution_plane'=>true,
            );
        }
        $missing_target = self::mutation_missing_target( $canonical, $arguments );
        if ( $missing_target ) {
            $contract=class_exists('PRSTUDIO_UC_Complete_Runtime_Registry')?PRSTUDIO_UC_Complete_Runtime_Registry::operation_contract_exact($canonical,array('routes','capabilities','wordpress_woocommerce_operations')):array();
            $c=is_array($contract['contract']??null)?(array)$contract['contract']:array();
            return array(
                'compiled'=>false,'compiler_version'=>self::VERSION,'kind'=>'invalid','intent'=>$canonical,
                'error'=>'mutation_target_required','missing'=>$missing_target,'missing_fields'=>$missing_target,'arguments'=>$arguments,
                'required_fields'=>(array)($c['required_fields']??array()),'optional_fields'=>(array)($c['optional_fields']??array()),'input_schema'=>(array)($c['input_schema']??array()),'example'=>(array)($c['example']??array()),'operation_contract'=>$c?:null,
                'corrective_action'=>'resolve_or_supply_target_and_retry_same_operation_without_rediscovery','verification'=>'none','retryable'=>true,'normal_discovery_round_trips'=>0,'discovery_count'=>0,
                'fallback_count'=>0,'route_resolution_calls'=>1,'single_execution_plane'=>true,
            );
        }
        unset( $arguments['__explicit_active_theme'] );
        $used_registry_fallback = 'objective_unified_registry' === (string) ( $found['match'] ?? '' ) ? 1 : 0;
        $out = array_merge(array(
            'compiled'=>true, 'compiler_version'=>self::VERSION, 'kind'=>$kind,
            'intent'=>$canonical, 'arguments'=>$arguments,
            'verification'=>(string)($route['verification']??'inline'),
            'normal_discovery_round_trips'=>0, 'discovery_count'=>$used_registry_fallback, 'fallback_count'=>$used_registry_fallback,
            'route_resolution_calls'=>1 + $used_registry_fallback, 'route_match'=>(string)$found['match'],
            'batch'=>!empty($route['batch']) || count($targets)>1, 'single_execution_plane'=>true,
        ),self::route_meta($route));
        if ( isset($found['registry_score']) ) { $out['registry_score']=(int)$found['registry_score']; }
        if ( isset($found['registry_query']) ) { $out['registry_query']=(string)$found['registry_query']; }
        if ( class_exists('PRSTUDIO_UC_Complete_Runtime_Registry') ) {
            $contract=PRSTUDIO_UC_Complete_Runtime_Registry::operation_contract_exact($canonical,array('routes','capabilities','commands','wordpress_woocommerce_operations'));
            if(!empty($contract['found'])){$out['operation_contract_ref']=(string)($contract['contract']['key']??'');$out['operation_contract']=$contract['contract'];}
        }
        if ( isset($envelope['bindings']) && is_array($envelope['bindings']) ) { $out['bindings']=(array)$envelope['bindings']; }
        if ( 'capability' === $kind ) { $out['capability'] = (string) ( $route['capability'] ?? $route['id'] ?? '' ); }
        elseif ( 'workflow' === $kind ) { $out['workflow_id'] = (string) ( $route['workflow_id'] ?? $route['id'] ?? '' ); }
        elseif ( 'tool' === $kind ) { $out['tool'] = (string) ( $route['tool'] ?? $route['id'] ?? '' ); }
        elseif ( 'builtin' === $kind ) { $out['handler'] = (string) ( $route['handler'] ?? '' ); }
        // The multiplexed static capability remains conservative (schedule
        // can write). Only the reviewed native run reads the persisted model.
        // Never reclassify another capability or a registered adapter.
        $native_record_reads = array(
            'legacy.direct.marketplace-onboarding'=>'marketplace_onboarding',
            'legacy.direct.affiliate-program-manage'=>'affiliate_program_manage',
            'legacy.direct.influencer-collab-track'=>'influencer_collab_track',
            'legacy.direct.vendor-contract-manage'=>'vendor_contract_manage',
        );
        $native_action=$native_record_reads[$canonical]??null;
        $payload=$arguments['payload']??null;
        $is_native_escalation_read='legacy.direct.escalation-handle'===$canonical&&is_array($payload)&&'list'===($payload['operation']??null)
            && function_exists('has_filter')&&!has_filter('prstudio_ai_bridge_execute_escalation_handle')
            && class_exists('PRSTUDIO_Agency');
        $is_native_record_read=$native_action!==null && is_array($payload)
            && in_array($payload['operation']??null,array('get','list'),true)
            && function_exists('has_filter') && !has_filter('prstudio_ai_bridge_execute_'.$native_action)
            && class_exists('PRSTUDIO_UC_Agency_Action_Executor')
            && PRSTUDIO_UC_Agency_Action_Executor::supports($native_action);
        if ( ( 'legacy.direct.recommendation-engine-serve' === $canonical || $is_native_record_read || $is_native_escalation_read )
            && 'capability' === $kind && $out['capability'] === $canonical
            && 'wordpress_native' === $out['executor_lane']
            && 'run' === ($arguments['execution_mode'] ?? '')
            && class_exists('PRSTUDIO_Agency') && function_exists('has_filter')
            && ( $is_native_record_read || $is_native_escalation_read || ( !has_filter('prstudio_ai_bridge_execute_recommendation_engine_serve')
                && class_exists('PRSTUDIO_UC_Agency_Action_Executor') && PRSTUDIO_UC_Agency_Action_Executor::supports('recommendation_engine_serve') ) ) ) {
            $out['read_only'] = true;
            $out['mutation'] = false;
            $out['destructive'] = false;
            $out['site_effect'] = 'read';
            $out['runtime_effect'] = 'read';
            if (is_array($out['operation_contract'] ?? null)) {
                $out['operation_contract']['read_only'] = true;
                $out['operation_contract']['mutation'] = false;
                $out['operation_contract']['destructive'] = false;
                $out['operation_contract']['effect_scope'] = 'native_run_only';
            }
        }
        return $out;
    }

    /** Bind only the declared path. A missing value must stop the caller. */
    public static function bind_step( array $step, array $step_results ): array|WP_Error {
        foreach ( (array) ( $step['bindings'] ?? array() ) as $argument => $expr ) {
            if ( ! is_string( $expr ) || ! preg_match( self::STEP_BINDING, $expr, $match ) ) {
                return new WP_Error('compound_binding_invalid', 'Malformed compound binding.', array('status'=>400,'argument'=>$argument));
            }
            $value = $step_results[(int)$match[1]] ?? null;
            foreach ( explode( '.', $match[2] ) as $key ) {
                if ( is_object( $value ) ) $value = get_object_vars( $value );
                $value = is_array( $value ) ? ($value[$key] ?? null) : null;
                if ( $value === null ) {
                    return new WP_Error('compound_binding_result_missing', 'The exact dependency field is missing or null.', array(
                        'status'=>409, 'argument'=>$argument, 'binding'=>$expr, 'retryable'=>false,
                    ));
                }
            }
            $step['arguments'][(string)$argument] = $value;
        }
        return $step;
    }

    private static function ensure_taxonomy_term( string $taxonomy, string $name, string $slug='' ) {
        $taxonomy = function_exists('sanitize_key') ? sanitize_key($taxonomy) : $taxonomy;
        $name = trim($name); $slug=trim($slug);
        if ( '' === $taxonomy || '' === $name ) {
            return class_exists('WP_Error') ? new WP_Error('prstudio_command_term_args_required','taxonomy and name are required.',array('status'=>400)) : array('error'=>'taxonomy_and_name_required');
        }
        if ( function_exists('taxonomy_exists') && ! taxonomy_exists($taxonomy) ) { return new WP_Error('prstudio_command_taxonomy_missing','Taxonomy not found.',array('status'=>404,'taxonomy'=>$taxonomy)); }
        $cache_key='r10_entity_'.md5($taxonomy.'|'.strtolower($slug?:$name));
        if ( function_exists('wp_cache_get') ) {
            $cached=wp_cache_get($cache_key,self::CACHE_GROUP);
            if ( is_array($cached) && !empty($cached['term_id']) && function_exists('get_term') && get_term((int)$cached['term_id'],$taxonomy) ) { return $cached+array('cache_hit'=>true); }
        }
        $term=false;
        if ( function_exists('get_term_by') ) {
            if ( ''!==$slug ) { $term=get_term_by('slug',$slug,$taxonomy); }
            if ( !$term ) { $term=get_term_by('name',$name,$taxonomy); }
        }
        $created=false;
        if ( !$term ) {
            $insert_args=array(); if ( ''!==$slug ) { $insert_args['slug']=$slug; }
            $result=wp_insert_term($name,$taxonomy,$insert_args); if ( is_wp_error($result) ) { return $result; }
            $term_id=(int)($result['term_id']??0); $term=get_term($term_id,$taxonomy); $created=true;
        }
        $term_id=(int)($term->term_id??0);
        $out=array('ok'=>(bool)$term_id,'term_id'=>$term_id,'taxonomy'=>$taxonomy,'name'=>(string)($term->name??$name),'created'=>$created,'verified'=>(bool)$term_id);
        if ( function_exists('wp_cache_set') && $term_id ) { wp_cache_set($cache_key,$out,self::CACHE_GROUP,self::CACHE_TTL); }
        return $out;
    }

    /** Resolve user plugin targets to exact installed plugin basenames. Never broadens a named target to all plugins. */
    private static function resolve_plugin_files( array $targets ): array {
        if ( ! function_exists( 'get_plugins' ) && defined( 'ABSPATH' ) ) {
            $plugin_api = rtrim( ABSPATH, '/\\' ) . '/wp-admin/includes/plugin.php';
            if ( is_readable( $plugin_api ) ) { require_once $plugin_api; }
        }
        if ( ! function_exists( 'get_plugins' ) ) { return array( 'files'=>array(), 'missing'=>$targets, 'ambiguous'=>array() ); }
        $installed = (array) get_plugins();
        $files = array(); $missing = array(); $ambiguous = array();
        foreach ( $targets as $target ) {
            $raw = trim( (string) $target );
            if ( '' === $raw ) { continue; }
            if ( isset( $installed[ $raw ] ) ) { $files[] = $raw; continue; }
            $needle = self::segment( $raw );
            $matches = array();
            foreach ( $installed as $file => $meta ) {
                $file_norm = self::segment( (string) $file );
                $dir = dirname( (string) $file );
                $dir_norm = '.' === $dir ? '' : self::segment( $dir );
                $base_norm = self::segment( pathinfo( (string) $file, PATHINFO_FILENAME ) );
                $name_norm = self::segment( (string) ( $meta['Name'] ?? '' ) );
                if ( $needle === $dir_norm || $needle === $base_norm || $needle === $name_norm || $needle === $file_norm ) { $matches[] = (string) $file; }
            }
            $matches = array_values( array_unique( $matches ) );
            if ( 1 === count( $matches ) ) { $files[] = $matches[0]; }
            elseif ( count( $matches ) > 1 ) { $ambiguous[ $raw ] = $matches; }
            else { $missing[] = $raw; }
        }
        return array( 'files'=>array_values(array_unique($files)), 'missing'=>$missing, 'ambiguous'=>$ambiguous );
    }

    /** RpSuite 2.0.0 fused primitives: one PHP call, no intermediate MCP/model yield. */
    public static function execute_builtin( string $handler, array $arguments ) {
        if ('media_image_read'===$handler) {
            $image=PRSTUDIO_UC_Artifacts::read_attachment_image((int)$arguments['attachment_id'],(string)$arguments['variant']);
            if (is_wp_error($image)) return $image;
            unset($image['raw']);
            return array('status'=>'completed','terminal'=>true,'executed'=>true,'mutated'=>false,'verified'=>true,'media_image'=>$image);
        }
        if ( 'ensure_taxonomy_term' === $handler ) {
            return self::ensure_taxonomy_term((string)($arguments['taxonomy']??''),(string)($arguments['name']??''),(string)($arguments['slug']??''));
        }
        if ( 'commerce_product_brand_ensure_and_assign' === $handler ) {
            $ids=self::targets($arguments['product_ids']??array());
            $term=self::ensure_taxonomy_term('product_brand',(string)($arguments['brand_name']??''),(string)($arguments['brand_slug']??''));
            if ( is_wp_error($term) ) { return $term; }
            $term_id=(int)($term['term_id']??0); if(!$term_id) return new WP_Error('prstudio_command_brand_term_missing','Brand term could not be resolved.',array('status'=>500));
            if ( ! function_exists('wp_set_object_terms') ) return new WP_Error('prstudio_command_term_api_missing','WordPress term assignment API unavailable.',array('status'=>500));
            $append=array_key_exists('append',$arguments)?(bool)$arguments['append']:true;
            $changed=array(); $errors=array();
            if ( function_exists('wp_defer_term_counting') ) { wp_defer_term_counting(true); }
            try {
                foreach($ids as $id){
                    $r=wp_set_object_terms((int)$id,array($term_id),'product_brand',$append);
                    if(is_wp_error($r)){$errors[(string)$id]=$r->get_error_message();}else{$changed[]=(int)$id;}
                }
            } finally {
                if ( function_exists('wp_defer_term_counting') ) { wp_defer_term_counting(false); }
            }
            if(function_exists('wp_update_term_count_now')){wp_update_term_count_now(array($term_id),'product_brand');}
            $verified_ids=array();
            if($changed && function_exists('wp_get_object_terms')){
                $terms=wp_get_object_terms($changed,'product_brand',array('fields'=>'all_with_object_id'));
                if(!is_wp_error($terms)) foreach((array)$terms as $t){ if((int)($t->term_id??0)===$term_id && isset($t->object_id)) $verified_ids[]=(int)$t->object_id; }
                $verified_ids=array_values(array_unique($verified_ids));
            }
            $verified=count($verified_ids)===count($changed) && !$errors;
            return array('ok'=>!$errors,'term'=>$term,'term_id'=>$term_id,'changed_ids'=>$changed,'changed'=>count($changed),'errors'=>$errors,'verified_ids'=>$verified_ids,'verified'=>$verified,'degraded'=>!$verified,'verification'=>'inline_bulk_readback');
        }
        if ( 'agency_runner_execute' === $handler ) {
            if ( ! class_exists( 'PRSTUDIO_UC_Agency_Runtime' ) ) {
                return new WP_Error('prstudio_agency_runtime_unavailable','The RpSuite Agency runtime is unavailable.',array('status'=>503,'retryable'=>true));
            }
            $limit=max(1,min(100,(int)($arguments['limit']??20)));
            $job=sanitize_text_field((string)($arguments['job']??''));
            if ( class_exists( 'PRSTUDIO_UC_Site_Sentinel' ) && method_exists( 'PRSTUDIO_UC_Site_Sentinel', 'record_execution_heartbeat' ) ) {
                PRSTUDIO_UC_Site_Sentinel::record_execution_heartbeat('mcp_native');
            }
            return ''!==$job
                ? PRSTUDIO_UC_Agency_Runtime::run_one($job,'mcp-native',30.0)
                : PRSTUDIO_UC_Agency_Runtime::run_batch($limit,'mcp-native',30.0);
        }
        if ( 'agency_runner_status' === $handler ) {
            if ( ! class_exists( 'PRSTUDIO_UC_Agency_Runtime' ) ) {
                return new WP_Error('prstudio_agency_runtime_unavailable','The RpSuite Agency runtime is unavailable.',array('status'=>503,'retryable'=>true));
            }
            return PRSTUDIO_UC_Agency_Runtime::status();
        }
        if ( 'agency_action_execute' === $handler ) {
            $action = sanitize_key( (string) ( $arguments['agency_action'] ?? '' ) );
            unset( $arguments['agency_action'] );
            if ( '' === $action || ! class_exists( 'PRSTUDIO_Agency' ) ) {
                return new WP_Error('prstudio_command_agency_executor_unavailable','The RpSuite Agency executor is unavailable.',array('status'=>503,'action'=>$action));
            }
            $catalog = PRSTUDIO_Agency::actions();
            if ( ! isset( $catalog[$action] ) ) {
                return new WP_Error('prstudio_command_agency_action_unknown','The requested Agency action is not registered in the WordPress runtime.',array('status'=>404,'action'=>$action));
            }
            // prstudio_command means execute unless the caller explicitly chose
            // preview/queue/schedule. The normal command path is admitted for
            // read/write/delete before this builtin is invoked.
            if ( empty( $arguments['execution_mode'] ) ) { $arguments['execution_mode'] = 'run'; }
            return PRSTUDIO_Agency::execute( $action, $arguments );
        }
        if ( 'wordpress_plugin_update' === $handler ) {
            $targets = self::targets( $arguments['plugins'] ?? array() );
            if ( ! $targets ) { return new WP_Error('prstudio_command_plugin_targets_required','At least one plugin target is required.',array('status'=>400)); }
            $resolved = self::resolve_plugin_files( $targets );
            if ( ! empty( $resolved['missing'] ) || ! empty( $resolved['ambiguous'] ) ) {
                return new WP_Error('prstudio_command_plugin_target_unresolved','One or more plugin targets could not be resolved exactly.',array('status'=>404,'missing'=>$resolved['missing'],'ambiguous'=>$resolved['ambiguous']));
            }
            $context = PRSTUDIO_UC_Admin_Upgrader::load( 'Plugin_Upgrader' );
            if ( is_wp_error( $context ) ) { return $context; }
            if ( function_exists( 'wp_update_plugins' ) ) { wp_update_plugins(); }
            $updates = function_exists('get_site_transient') ? get_site_transient('update_plugins') : false;
            $before = function_exists('get_plugins') ? (array)get_plugins() : array();
            $items = array(); $updated = array(); $errors = array(); $performed_upgrade = false;
            foreach ( (array) $resolved['files'] as $file ) {
                $before_version = (string) ( $before[$file]['Version'] ?? '' );
                $update = is_object($updates) && isset($updates->response[$file]) ? $updates->response[$file] : null;
                $target_version = is_object($update) ? (string)($update->new_version ?? '') : '';
                if ( ! $update ) {
                    $items[] = array('plugin'=>$file,'status'=>'up_to_date','before_version'=>$before_version,'after_version'=>$before_version,'verified'=>true);
                    continue;
                }
                $result = (new Plugin_Upgrader(new Automatic_Upgrader_Skin()))->upgrade($file, array( 'clear_update_cache' => false ));
                $performed_upgrade = $performed_upgrade || true === $result;
                if ( is_wp_error($result) || ! $result ) {
                    $message = is_wp_error($result) ? $result->get_error_message() : 'upgrade_failed';
                    $errors[$file] = $message;
                    $items[] = array('plugin'=>$file,'status'=>'failed','before_version'=>$before_version,'target_version'=>$target_version,'verified'=>false,'error'=>$message);
                    continue;
                }
                $after_plugins = function_exists('get_plugins') ? (array)get_plugins() : array();
                $after_version = (string)($after_plugins[$file]['Version'] ?? '');
                $verified = '' !== $after_version && version_compare($after_version,$before_version,'>') && ( '' === $target_version || version_compare($after_version,$target_version,'>=') );
                if ( $verified ) { $updated[] = $file; } else { $errors[$file] = 'version_readback_mismatch'; }
                $items[] = array('plugin'=>$file,'status'=>$verified?'updated':'degraded','before_version'=>$before_version,'target_version'=>$target_version,'after_version'=>$after_version,'verified'=>$verified);
            }
            if ( $performed_upgrade ) { delete_site_transient( 'update_plugins' ); }
            $verified = empty($errors);
            return array('ok'=>$verified,'plugins'=>$resolved['files'],'updated_plugins'=>$updated,'items'=>$items,'errors'=>$errors,'verified'=>$verified,'degraded'=>!$verified,'verification'=>'inline_plugin_version_readback');
        }
        return class_exists('WP_Error') ? new WP_Error('prstudio_command_builtin_unknown','Unknown RpSuite 2.0.0 command builtin.',array('status'=>500,'handler'=>$handler)) : array('error'=>'builtin_unknown');
    }

    public static function status(): array {
        $data = self::runtime_routes();
        return array(
            'version'=>self::VERSION,'release'=>'RpSuite 2.0.0-NATIVE-FIRST','hash'=>(string)($data['command_routes_hash']??''),
            'counts'=>(array)($data['counts']??array()),'primary_execution_tool'=>'prstudio_command',
            'model_facing_tools'=>array('prstudio_command'),'single_execution_plane'=>true,
            'normal_discovery_round_trips'=>0,'verification'=>'inline','command_ir'=>(array)($data['command_ir']??array()),
            'native_first'=>true,
            'self_knowledge'=>array('contract'=>'resident','structured_operation_resolution'=>true,'native_wordpress_ownership'=>true),
            'complete_runtime_registry'=>class_exists('PRSTUDIO_UC_Complete_Runtime_Registry') ? PRSTUDIO_UC_Complete_Runtime_Registry::status() : array('inventory_complete'=>false,'degraded'=>true,'errors'=>array('registry_class_unavailable')),
            'browser_fallback_policy'=>'external_ui_or_rendered_verification_only','wordpress_native_unavailable_policy'=>'fail_closed_preserve_rpsuite_provider',
        );
    }
}
