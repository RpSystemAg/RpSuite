<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }

/**
 * Persistent state bridge for the standalone RpSuite MCP ingress.
 *
 * The public gateway lives in the plugin directory but deliberately does not
 * bootstrap WordPress. This helper is the only WordPress-side writer needed to
 * provision/synchronise its state and to hand off OAuth approval codes.
 */
final class PRSTUDIO_UC_Standalone_Gateway {
    public const VERSION = '2.0.0';
    private const DIRNAME = 'prstudio-unified-private';
    private const LEGACY_DIRNAME = 'rpsuite-private';
    private const STATE_FILE = 'gateway-state.php';
    private const STATE_PREFIX = "<?php http_response_code(404); exit; ?>\n";
    private const LOCK_FILE = 'gateway-state.lock';
    private const CODE_TTL = 300;
    private const PAIRING_GRACE_TTL = 180;
    private const PAIRING_TTL = 600;
    private const MAX_STATE_BYTES = 1048576; // hard stop: gateway state must never become an archive.
    private const MAX_OPERATIONAL_SCALAR_BYTES = 65536;

    /** Canonical public RpSuite URL. Keep the historical WordPress REST URL. */
    public static function gateway_url(): string {
        return rest_url( 'prstudio-unified/v1/mcp' );
    }

    /** Physical recovery microkernel URL. Never expose this as the user-facing connector URL. */
    public static function gateway_file_url(): string {
        return plugins_url( 'standalone-gateway/index.php', PRSTUDIO_UC_FILE );
    }

    /** Query-form WordPress REST URL used only by the standalone gateway to bypass its public pretty-path interception. */
    public static function wordpress_rest_url( string $route ): string {
        $route = '/prstudio-unified/v1/' . ltrim( $route, '/' );
        $base = home_url( '/' );
        return $base . ( str_contains( $base, '?' ) ? '&' : '?' ) . 'rest_route=' . rawurlencode( $route );
    }

    public static function protected_resource_metadata_url(): string {
        $mcp_path = (string) parse_url( self::gateway_url(), PHP_URL_PATH );
        $origin = self::origin_from_url( self::gateway_url() );
        return $origin . '/.well-known/oauth-protected-resource' . ( str_starts_with( $mcp_path, '/' ) ? $mcp_path : '/' . $mcp_path );
    }

    public static function authorization_server_metadata_url(): string {
        return self::origin_from_url( self::gateway_url() ) . '/.well-known/oauth-authorization-server';
    }

    private static function origin_from_url( string $url ): string {
        $parts = parse_url( $url );
        if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) { return untrailingslashit( home_url( '/' ) ); }
        $origin = strtolower( (string) $parts['scheme'] ) . '://' . (string) $parts['host'];
        if ( isset( $parts['port'] ) ) { $origin .= ':' . (int) $parts['port']; }
        return $origin;
    }

    public static function state_dir(): string {
        return trailingslashit( WP_CONTENT_DIR ) . self::DIRNAME;
    }

    private static function legacy_state_dir(): string {
        return trailingslashit( WP_CONTENT_DIR ) . self::LEGACY_DIRNAME;
    }

    private static function migrate_legacy_state(): void {
        $legacy_dir = self::legacy_state_dir();
        $legacy_state = trailingslashit( $legacy_dir ) . self::STATE_FILE;
        $target_state = self::state_path();
        if ( is_file( $target_state ) || ! is_file( $legacy_state ) ) { return; }
        $legacy_lock_path = trailingslashit( $legacy_dir ) . self::LOCK_FILE;
        $legacy_lock = @fopen( $legacy_lock_path, 'c+' );
        if ( ! is_resource( $legacy_lock ) || ! @flock( $legacy_lock, LOCK_EX ) ) {
            if ( is_resource( $legacy_lock ) ) { fclose( $legacy_lock ); }
            return;
        }
        $raw = @file_get_contents( $legacy_state );
        if ( is_string( $raw ) && str_starts_with( $raw, self::STATE_PREFIX ) ) {
            $payload = substr( $raw, strlen( self::STATE_PREFIX ) );
            $decoded = json_decode( $payload, true );
            if ( is_array( $decoded ) ) {
                // Normalize/whitelist/prune in memory first. Never create a second
                // multi-megabyte gateway-state.php during migration.
                $state = self::normalize( $decoded );
                $encoded = wp_json_encode( $state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
                if ( is_string( $encoded ) && strlen( $encoded ) <= self::MAX_STATE_BYTES ) {
                    $tmp = $target_state . '.migrate.' . bin2hex( random_bytes( 4 ) );
                    $ok = false !== @file_put_contents( $tmp, self::STATE_PREFIX . $encoded . "\n", LOCK_EX );
                    if ( $ok ) { @chmod( $tmp, 0600 ); $ok = @rename( $tmp, $target_state ); }
                    if ( $ok ) {
                        @chmod( $target_state, 0600 );
                        @flock( $legacy_lock, LOCK_UN );
                        fclose( $legacy_lock );
                        foreach ( array( self::STATE_FILE, self::LOCK_FILE, '.htaccess', 'web.config', 'index.php' ) as $name ) { @unlink( trailingslashit( $legacy_dir ) . $name ); }
                        @rmdir( $legacy_dir );
                        return;
                    }
                    @unlink( $tmp );
                }
            }
        }
        @flock( $legacy_lock, LOCK_UN );
        fclose( $legacy_lock );
    }

    public static function state_path(): string {
        return trailingslashit( self::state_dir() ) . self::STATE_FILE;
    }

    private static function lock_path(): string {
        return trailingslashit( self::state_dir() ) . self::LOCK_FILE;
    }

    private static function secure_dir(): bool {
        $dir = self::state_dir();
        if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) { return false; }
        self::migrate_legacy_state();
        @chmod( $dir, 0700 );
        $htaccess = $dir . '/.htaccess';
        if ( ! file_exists( $htaccess ) ) {
            @file_put_contents( $htaccess, "Require all denied\nDeny from all\n", LOCK_EX );
        }
        $webconfig = $dir . '/web.config';
        if ( ! file_exists( $webconfig ) ) {
            @file_put_contents( $webconfig, "<?xml version=\"1.0\" encoding=\"UTF-8\"?><configuration><system.webServer><security><authorization><remove users=\"*\" roles=\"\" verbs=\"\"/><add accessType=\"Deny\" users=\"*\"/></authorization></security></system.webServer></configuration>", LOCK_EX );
        }
        $index = $dir . '/index.php';
        if ( ! file_exists( $index ) ) { @file_put_contents( $index, "<?php http_response_code(404); exit;\n", LOCK_EX ); }
        return is_dir( $dir ) && is_writable( $dir );
    }

    private static function defaults(): array {
        return array(
            'schema' => 2,
            'gateway_version' => self::VERSION,
            'installation_id' => 'rps_' . bin2hex( random_bytes( 12 ) ),
            'secret' => bin2hex( random_bytes( 32 ) ),
            'generation' => 1,
            'created_at' => time(),
            'updated_at' => time(),
            'site_url' => home_url( '/' ),
            'wp_root' => ABSPATH,
            'wp_content_dir' => WP_CONTENT_DIR,
            'mcp_url' => self::gateway_url(),
            'standalone_file_url' => self::gateway_file_url(),
            'legacy_mcp_url' => self::wordpress_rest_url( 'mcp' ),
            'wordpress_token_url' => self::wordpress_rest_url( 'oauth/token' ),
            'pair_url' => self::wordpress_rest_url( 'pair' ),
            'protected_resource_metadata_url' => self::protected_resource_metadata_url(),
            'authorization_server_metadata_url' => self::authorization_server_metadata_url(),
            'resource_aliases' => array( self::gateway_url(), self::gateway_file_url() ),
            'issuer' => untrailingslashit( home_url() ),
            'authorization_endpoint' => admin_url( 'admin-post.php?action=prstudio_mcp_v5_authorize' ),
            'documentation_url' => admin_url( 'tools.php?page=prstudio-unified-browser' ),
            'clients' => array(),
            'codes' => array(),
            'tokens' => array(),
            'journal' => array(),
            'continuity' => array(),
            'pairing_generation' => 0,
            'pairing_current_verifier' => '',
            'pairing_previous_verifier' => '',
            'pairing_expires_at' => 0,
            'previous_valid_until' => 0,
            'pairing_rotated_at' => 0,
            'session_verifiers' => array(),
        );
    }

    private static function normalize( array $state ): array {
        $defaults = self::defaults();
        // Legacy gateway files could carry arbitrary historical buckets. Keep
        // only connectivity/authentication plus tightly bounded active state so
        // a migrated gateway-state.php cannot drag megabytes of dead history
        // into the unified private root.
        $allowed = array_fill_keys( array_merge( array_keys( $defaults ), array( 'pair_attempts','jobs','effects','resource_locks','leases','telemetry','backend_budget','storage_policy' ) ), true );
        $state = array_intersect_key( $state, $allowed );
        foreach ( $defaults as $key => $value ) {
            if ( ! array_key_exists( $key, $state ) ) { $state[ $key ] = $value; }
        }
        foreach ( array( 'clients','codes','tokens','journal','continuity','session_verifiers','resource_aliases','pair_attempts','jobs','effects','resource_locks','leases','telemetry','backend_budget' ) as $key ) {
            if ( ! is_array( $state[ $key ] ?? null ) ) { $state[ $key ] = array(); }
        }
        if ( ! preg_match( '/^[a-f0-9]{64}$/', (string) ( $state['secret'] ?? '' ) ) ) { $state['secret'] = bin2hex( random_bytes( 32 ) ); }
        $state['generation'] = max( 1, (int) ( $state['generation'] ?? 1 ) );
        $state['schema'] = max( 2, (int) ( $state['schema'] ?? 2 ) );
        $state['pairing_generation'] = max( 0, (int) ( $state['pairing_generation'] ?? 0 ) );
        foreach ( array( 'pairing_current_verifier', 'pairing_previous_verifier' ) as $key ) {
            $candidate = strtolower( trim( (string) ( $state[ $key ] ?? '' ) ) );
            $state[ $key ] = preg_match( '/^[a-f0-9]{64}$/', $candidate ) ? $candidate : '';
        }
        foreach ( array( 'pairing_expires_at', 'previous_valid_until', 'pairing_rotated_at' ) as $key ) { $state[ $key ] = max( 0, (int) ( $state[ $key ] ?? 0 ) ); }
        return self::compact_state( $state );
    }

    private static function bound_operational_value( $value, int $depth = 0 ) {
        if ( $depth > 8 ) { return '[DEPTH_LIMIT]'; }
        if ( is_string( $value ) ) { return strlen( $value ) > self::MAX_OPERATIONAL_SCALAR_BYTES ? substr( $value, 0, self::MAX_OPERATIONAL_SCALAR_BYTES ) . '[TRUNCATED]' : $value; }
        if ( ! is_array( $value ) ) { return $value; }
        $out = array(); $n = 0;
        foreach ( $value as $key => $item ) {
            if ( $n++ >= 128 ) { $out['_truncated_items'] = true; break; }
            $out[$key] = self::bound_operational_value( $item, $depth + 1 );
        }
        return $out;
    }

    /** Keep the standalone continuity bridge bounded; it is not a job/archive store. */
    private static function compact_state( array $state ): array {
        $now = time();
        foreach ( (array) $state['codes'] as $key => $row ) {
            if ( ! is_array( $row ) || (int) ( $row['expires_at'] ?? 0 ) <= $now ) { unset( $state['codes'][ $key ] ); }
        }
        foreach ( (array) $state['tokens'] as $key => $row ) {
            if ( ! is_array( $row ) ) { unset( $state['tokens'][ $key ] ); continue; }
            $expires = max( (int) ( $row['expires_at'] ?? 0 ), (int) ( $row['refresh_expires_at'] ?? 0 ) );
            if ( $expires > 0 && $expires <= $now ) { unset( $state['tokens'][ $key ] ); }
        }
        foreach ( (array) $state['continuity'] as $key => $row ) {
            if ( ! is_array( $row ) || (int) ( $row['updated_at'] ?? 0 ) < $now - 3600 ) { unset( $state['continuity'][ $key ] ); }
        }
        foreach ( (array) $state['session_verifiers'] as $key => $row ) {
            if ( ! is_array( $row ) || (int) ( $row['updated_at'] ?? 0 ) < $now - 3600 ) { unset( $state['session_verifiers'][ $key ] ); }
        }
        foreach ( array( 'resource_locks','leases' ) as $bucket ) {
            foreach ( (array) $state[ $bucket ] as $key => $row ) {
                if ( ! is_array( $row ) || (int) ( $row['expires_at'] ?? $row['until'] ?? 0 ) < $now ) { unset( $state[ $bucket ][ $key ] ); }
            }
        }
        foreach ( (array) $state['effects'] as $key => $row ) {
            $updated = is_array( $row ) ? (int) ( $row['updated_at'] ?? $row['created_at'] ?? 0 ) : 0;
            $raw_status = is_array( $row ) ? ( $row['state'] ?? $row['status'] ?? '' ) : '';
            $status = is_scalar( $raw_status ) ? strtolower( (string) $raw_status ) : '';
            if ( ! is_array( $row ) || ( in_array( $status, array( 'completed','failed','cancelled','done' ), true ) && $updated < $now - 300 ) ) { unset( $state['effects'][ $key ] ); }
        }
        // Recovery journal is not history: retain at most the single unresolved
        // reversible quarantine entry. Restored/settled rows are discarded.
        $pending_journal = array();
        foreach ( (array) $state['journal'] as $row ) {
            if ( is_array( $row ) && empty( $row['restored_at'] ) && ! empty( $row['quarantine'] ) ) { $pending_journal[] = $row; }
        }
        $state['journal'] = $pending_journal ? array( end( $pending_journal ) ) : array();
        foreach ( array( 'continuity','effects' ) as $bucket ) {
            $state[$bucket] = self::bound_operational_value( (array) $state[$bucket] );
        }

        foreach ( (array) $state['jobs'] as $key => $job ) {
            if ( ! is_array( $job ) ) { unset( $state['jobs'][ $key ] ); continue; }
            $raw_status = $job['status'] ?? '';
            $status = is_scalar( $raw_status ) ? strtolower( (string) $raw_status ) : '';
            $updated = (int) ( $job['updated_at'] ?? $job['created_at'] ?? 0 );
            if ( in_array( $status, array( 'completed','failed','cancelled','dead_letter' ), true ) ) {
                // Keep the first terminal result until the caller reads it. After delivery, retain only a tiny retry receipt.
                $heavy = ! empty( $job['delivered_at'] ) ? array( 'args','request','response','checkpoint','steps','observations' ) : array( 'request','response','checkpoint','steps','observations' );
                foreach ( $heavy as $field ) { unset( $job[ $field ] ); }
                $state['jobs'][ $key ] = $job;
            }
        }
        $caps = array( 'clients'=>20, 'codes'=>16, 'tokens'=>32, 'journal'=>1, 'continuity'=>4, 'session_verifiers'=>8, 'pair_attempts'=>8, 'resource_locks'=>16, 'leases'=>16, 'telemetry'=>0, 'backend_budget'=>4 );
        foreach ( $caps as $bucket => $limit ) {
            $rows = (array) ( $state[ $bucket ] ?? array() );
            if ( $limit <= 0 ) { $state[ $bucket ] = array(); continue; }
            if ( count( $rows ) <= $limit ) { continue; }
            if ( array_is_list( $rows ) ) { $state[ $bucket ] = array_slice( $rows, -$limit ); continue; }
            uasort( $rows, static function ( $a, $b ) {
                $ta = is_array( $a ) ? (int) ( $a['updated_at'] ?? $a['created_at'] ?? $a['issued_at'] ?? 0 ) : 0;
                $tb = is_array( $b ) ? (int) ( $b['updated_at'] ?? $b['created_at'] ?? $b['issued_at'] ?? 0 ) : 0;
                return $tb <=> $ta;
            } );
            $state[ $bucket ] = array_slice( $rows, 0, $limit, true );
        }
        // Telemetry is intentionally not durable in this bridge.
        $state['telemetry'] = array();
        $state['storage_policy'] = 'connectivity_plus_immutable_execution_receipts';
        return $state;
    }

    /** @return mixed */
    private static function with_state( callable $mutator, bool $write = true ) {
        if ( ! self::secure_dir() ) { return null; }
        $lock = @fopen( self::lock_path(), 'c+' );
        if ( ! is_resource( $lock ) ) { return null; }
        $mode = $write ? LOCK_EX : LOCK_SH;
        if ( ! @flock( $lock, $mode ) ) { fclose( $lock ); return null; }
        $state = array();
        $raw = @file_get_contents( self::state_path() );
        if ( is_string( $raw ) && str_starts_with( $raw, self::STATE_PREFIX ) ) { $raw = substr( $raw, strlen( self::STATE_PREFIX ) ); }
        if ( is_string( $raw ) && '' !== trim( $raw ) ) {
            $decoded = json_decode( $raw, true );
            if ( is_array( $decoded ) ) { $state = $decoded; }
        }
        $state = self::normalize( $state );
        $result = $mutator( $state );
        if ( $write ) {
            $state['updated_at'] = time();
            $state = self::compact_state( $state );
            // WordPress and standalone ingress share the same bounded state lock.
            // Archive fully verified terminal receipts before the size check.
            $receipt_module = dirname( __DIR__ ) . '/standalone-gateway/gateway-job-receipts.php';
            if ( ! is_file( $receipt_module ) ) { @flock( $lock, LOCK_UN ); fclose( $lock ); return null; }
            require_once $receipt_module;
            if ( ! rpsg_receipt_compact_jobs( $state, self::state_dir() ) ) { @flock( $lock, LOCK_UN ); fclose( $lock ); return null; }
            $encoded = wp_json_encode( $state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
            if ( ! is_string( $encoded ) ) { @flock( $lock, LOCK_UN ); fclose( $lock ); return null; }
            if ( strlen( $encoded ) > self::MAX_STATE_BYTES ) {
                // Preserve immutable execution identities and verification receipts.
                // Refuse the proposed write instead of silently destroying recovery state.
                @flock( $lock, LOCK_UN ); fclose( $lock ); return null;
            }
            $tmp = self::state_path() . '.tmp.' . bin2hex( random_bytes( 4 ) );
            $ok = false !== @file_put_contents( $tmp, self::STATE_PREFIX . $encoded . "\n", LOCK_EX );
            if ( $ok ) { @chmod( $tmp, 0600 ); $ok = @rename( $tmp, self::state_path() ); }
            if ( ! $ok ) { @unlink( $tmp ); @flock( $lock, LOCK_UN ); fclose( $lock ); return null; }
            @chmod( self::state_path(), 0600 );
        }
        @flock( $lock, LOCK_UN );
        fclose( $lock );
        return $result;
    }

    public static function ensure_installation(): bool {
        $result = self::with_state( static function ( array &$state ) {
            $state['gateway_version'] = self::VERSION;
            $state['site_url'] = home_url( '/' );
            $state['wp_root'] = ABSPATH;
            $state['wp_content_dir'] = WP_CONTENT_DIR;
            $state['mcp_url'] = self::gateway_url();
            $state['standalone_file_url'] = self::gateway_file_url();
            $state['legacy_mcp_url'] = self::wordpress_rest_url( 'mcp' );
            $state['wordpress_token_url'] = self::wordpress_rest_url( 'oauth/token' );
            $state['pair_url'] = self::wordpress_rest_url( 'pair' );
            $state['protected_resource_metadata_url'] = self::protected_resource_metadata_url();
            $state['authorization_server_metadata_url'] = self::authorization_server_metadata_url();
            $state['resource_aliases'] = array_values( array_unique( array_filter( array( self::gateway_url(), self::gateway_file_url() ) ) ) );
            $state['issuer'] = untrailingslashit( home_url() );
            $state['authorization_endpoint'] = admin_url( 'admin-post.php?action=prstudio_mcp_v5_authorize' );
            $state['documentation_url'] = admin_url( 'tools.php?page=prstudio-unified-browser' );
            return true;
        } );
        if ( true !== $result ) { return false; }
        // The public REST URL is intercepted before WordPress boot on Apache/LiteSpeed.
        // The generated router contains no secrets and only serves the canonical MCP/OAuth metadata paths.
        self::ensure_front_controller();
        return true;
    }

    private static function router_path(): string {
        return trailingslashit( ABSPATH ) . 'rpsuite-gateway-router.php';
    }

    private static function canonical_query_route(): string {
        parse_str((string)parse_url(self::gateway_url(), PHP_URL_QUERY), $query);
        return is_string($query['rest_route']??null) ? untrailingslashit($query['rest_route']) : '';
    }

    private static function canonical_paths(): array {
        $resource = (string) parse_url( self::gateway_url(), PHP_URL_PATH );
        $resource = '/' . ltrim( $resource, '/' );
        return array_values( array_unique( array(
            untrailingslashit( $resource ),
            '/.well-known/oauth-protected-resource',
            '/.well-known/oauth-protected-resource' . untrailingslashit( $resource ),
            '/.well-known/oauth-authorization-server',
        ) ) );
    }

    private static function write_router(): bool {
        $plugin_dir = defined( 'PRSTUDIO_UC_DIR' ) ? (string) PRSTUDIO_UC_DIR : dirname( (string) PRSTUDIO_UC_FILE ) . '/';
        $gateway_file = trailingslashit( $plugin_dir ) . 'standalone-gateway/index.php';
        $compactor_file = trailingslashit( $plugin_dir ) . 'standalone-gateway/gateway-compactor.php';
        $paths = self::canonical_paths();
        $resource = (string) parse_url( self::gateway_url(), PHP_URL_PATH );
        $resource = untrailingslashit( '/' . ltrim( $resource, '/' ) );
        $protected_full = '/.well-known/oauth-protected-resource' . $resource;
        $router = "<?php\n";
        $router .= "// Auto-generated by RpSuite. No credentials are stored here.\n";
        $router .= '$path=(string)(parse_url((string)($_SERVER[\'REQUEST_URI\']??\'\'),PHP_URL_PATH)??\'\');' . "\n";
        $router .= '$path=rtrim($path,\'/\'); if($path===\'\'){$path=\'/\';}' . "\n";
        $router .= '$allowed=' . var_export( $paths, true ) . ';' . "\n";
        $router .= 'if(!in_array($path,$allowed,true)){http_response_code(404);exit;}' . "\n";
        $router .= 'if($path===\'/.well-known/oauth-protected-resource\'||$path===' . var_export( $protected_full, true ) . '){$_GET[\'meta\']=\'protected\';}' . "\n";
        $router .= 'elseif($path===\'/.well-known/oauth-authorization-server\'){$_GET[\'meta\']=\'authorization\';}' . "\n";
        $router .= '$rpsuite_compactor=' . var_export( $compactor_file, true ) . ';if(is_file($rpsuite_compactor)){require_once $rpsuite_compactor;if(function_exists(\'rpsg_gateway_compact_once\')){try{rpsg_gateway_compact_once();}catch(Throwable $e){}}}' . "\n";
        $router .= 'require ' . var_export( $gateway_file, true ) . ';' . "\n";
        return self::atomic_write_plain_file( self::router_path(), $router, 0644 );
    }

    private static function relative_rewrite_path( string $absolute_path ): string {
        $home_path = (string) parse_url( home_url( '/' ), PHP_URL_PATH );
        $home_path = '/' . trim( $home_path, '/' );
        if ( '/' === $home_path ) { $home_path = ''; }
        if ( '' !== $home_path && str_starts_with( $absolute_path, $home_path . '/' ) ) {
            $absolute_path = substr( $absolute_path, strlen( $home_path ) );
        }
        return ltrim( $absolute_path, '/' );
    }

    private static function write_htaccess_rules(): bool {
        $path = trailingslashit( ABSPATH ) . '.htaccess';
        $existing = file_exists( $path ) ? @file_get_contents( $path ) : '';
        if ( false === $existing ) { return false; }
        $resource = untrailingslashit( '/' . ltrim( (string) parse_url( self::gateway_url(), PHP_URL_PATH ), '/' ) );
        $protected_full = '/.well-known/oauth-protected-resource' . $resource;
        $rules = array(
            '# BEGIN RpSuite Gateway',
            '<IfModule mod_rewrite.c>',
            'RewriteEngine On',
            'RewriteRule ^' . preg_quote( self::relative_rewrite_path( $resource ), '#' ) . '/?$ rpsuite-gateway-router.php [L,QSA]',
            'RewriteRule ^\\.well-known/oauth-protected-resource/?$ rpsuite-gateway-router.php [L,QSA]',
            'RewriteRule ^' . preg_quote( self::relative_rewrite_path( $protected_full ), '#' ) . '/?$ rpsuite-gateway-router.php [L,QSA]',
            'RewriteRule ^\\.well-known/oauth-authorization-server/?$ rpsuite-gateway-router.php [L,QSA]',
            '</IfModule>',
            '# END RpSuite Gateway',
        );
        $query_route = self::canonical_query_route();
        if ('' !== $query_route) {
            $query_pattern = str_replace('/', '(?:/|%2f)', preg_quote($query_route, '#'));
            array_splice($rules, 3, 0, array('RewriteCond %{QUERY_STRING} (^|&)rest_route=' . $query_pattern . '(?:/|%2f)?(?:&|$) [NC]'));
        }
        $block = implode( "\n", $rules ) . "\n";
        $clean = preg_replace( '/(?:^|\\n)# BEGIN RpSuite Gateway\\R.*?# END RpSuite Gateway\\R?/s', "\n", (string) $existing );
        if ( ! is_string( $clean ) ) { return false; }
        $clean = ltrim( $clean, "\r\n" );
        $next = $block . $clean;
        if ( hash_equals( (string) $existing, $next ) ) { return true; }
        $mode = file_exists( $path ) ? ( @fileperms( $path ) & 0777 ) : 0644;
        return self::atomic_write_plain_file( $path, $next, $mode ?: 0644 );
    }

    private static function write_index_guard(): bool {
        $path = trailingslashit( ABSPATH ) . 'index.php';
        if ( ! is_file( $path ) || ! is_readable( $path ) ) { return false; }
        $existing = @file_get_contents( $path );
        if ( ! is_string( $existing ) || '' === $existing || false === strpos( $existing, 'wp-blog-header.php' ) ) { return false; }
        $begin = '// BEGIN RpSuite Gateway Guard';
        $end = '// END RpSuite Gateway Guard';
        $clean = preg_replace( '/\\R?\\/\\/ BEGIN RpSuite Gateway Guard\\R.*?\\/\\/ END RpSuite Gateway Guard\\R?/s', "\n", $existing );
        if ( ! is_string( $clean ) ) { return false; }
        $open = strpos( $clean, '<?php' );
        if ( false === $open ) { return false; }
        $insert_at = $open + 5;
        $paths = self::canonical_paths();
        $guard = "\n" . $begin . "\n";
        $guard .= "// Auto-generated by RpSuite. Runs before WordPress only for the canonical MCP/OAuth paths.\n";
        $guard .= '$rpsuite_path=(string)(parse_url((string)($_SERVER[\'REQUEST_URI\']??\'\'),PHP_URL_PATH)??\'\');' . "\n";
        $guard .= '$rpsuite_path=rtrim($rpsuite_path,\'/\');if($rpsuite_path===\'\'){$rpsuite_path=\'/\';}' . "\n";
        $guard .= '$rpsuite_paths=' . var_export( $paths, true ) . ';' . "\n";
        $mcp_path = untrailingslashit('/' . ltrim((string)parse_url(self::gateway_url(),PHP_URL_PATH),'/'));
        $query_route = self::canonical_query_route();
        $guard .= '$rpsuite_query_matches=($rpsuite_path!==' . var_export($mcp_path,true) . '||' . var_export($query_route,true) . '===\'\'||(is_string($_GET[\'rest_route\']??null)&&rtrim($_GET[\'rest_route\'],\'/\')===' . var_export($query_route,true) . '));' . "\n";
        $guard .= 'if(in_array($rpsuite_path,$rpsuite_paths,true)&&$rpsuite_query_matches){$rpsuite_router=__DIR__.\'/rpsuite-gateway-router.php\';if(is_file($rpsuite_router)){require $rpsuite_router;exit;}http_response_code(503);header(\'Content-Type: application/json; charset=utf-8\');echo \'{"error":"gateway_router_unavailable"}\';exit;}' . "\n";
        $guard .= $end . "\n";
        $next = substr( $clean, 0, $insert_at ) . $guard . substr( $clean, $insert_at );
        if ( hash_equals( $existing, $next ) ) { return true; }
        $mode = @fileperms( $path ) & 0777;
        return self::atomic_write_plain_file( $path, $next, $mode ?: 0644 );
    }

    private static function atomic_write_plain_file( string $path, string $contents, int $mode ): bool {
        $dir = dirname( $path );
        if ( ! is_dir( $dir ) || ! is_writable( $dir ) ) { return false; }
        $tmp = $path . '.rpsuite-tmp-' . bin2hex( random_bytes( 4 ) );
        if ( false === @file_put_contents( $tmp, $contents, LOCK_EX ) ) { @unlink( $tmp ); return false; }
        @chmod( $tmp, $mode );
        if ( ! @rename( $tmp, $path ) ) { @unlink( $tmp ); return false; }
        @chmod( $path, $mode );
        return true;
    }

    public static function ensure_front_controller(): bool {
        $router = self::write_router();
        $htaccess = self::write_htaccess_rules();
        $index_guard = self::write_index_guard();
        // Apache/LiteSpeed can intercept in .htaccess; the tiny index guard also
        // covers front-controller deployments (including common Nginx/IIS WordPress
        // routing) without bootstrapping WordPress for RpSuite's canonical paths.
        return $router && ( $htaccess || $index_guard );
    }

    public static function state(): array {
        $result = self::with_state( static function ( array &$state ) { return $state; }, false );
        return is_array( $result ) ? $result : array();
    }

    public static function client( string $client_id ): ?array {
        $state = self::state();
        $record = $state['clients'][ $client_id ] ?? null;
        return is_array( $record ) ? $record : null;
    }

    private static function standalone_hash_with_state( array $state, string $value ): string {
        $secret = (string) ( $state['secret'] ?? '' );
        $key = preg_match( '/\A[0-9A-Fa-f]+\z/', $secret ) && 64 === strlen( $secret ) ? hex2bin( $secret ) : $secret;
        return hash_hmac( 'sha256', $value, is_string( $key ) ? $key : $secret );
    }

    /**
     * Rotate the single installation pairing identity using an atomic state-file
     * swap. Only HMAC verifiers are persisted; plaintext pairing codes never
     * enter the standalone state or telemetry. The immediately previous
     * verifier remains valid for a short grace window so an already-open
     * extension/session is not invalidated at the instant of rotation.
     */
    public static function rotate_pairing_verifier( string $pairing, int $ttl = self::PAIRING_TTL ): bool {
        $pairing = strtoupper( trim( $pairing ) );
        if ( '' === $pairing || strlen( $pairing ) > 512 ) { return false; }
        $ttl = max( 60, min( 3600, $ttl ) );
        $ok = self::with_state( static function ( array &$state ) use ( $pairing, $ttl ) {
            $now = time();
            $current = (string) ( $state['pairing_current_verifier'] ?? '' );
            $state['pairing_previous_verifier'] = $current;
            $state['previous_valid_until'] = '' !== $current ? $now + self::PAIRING_GRACE_TTL : 0;
            $state['pairing_current_verifier'] = self::standalone_hash_with_state( $state, 'pairing:' . $pairing );
            $state['pairing_generation'] = max( 0, (int) ( $state['pairing_generation'] ?? 0 ) ) + 1;
            $state['pairing_expires_at'] = $now + $ttl;
            $state['pairing_rotated_at'] = $now;
            return true;
        } );
        return true === $ok;
    }

    /** Constant-time verifier shared by WordPress and the standalone gateway. */
    public static function verify_pairing( string $pairing ): bool {
        $pairing = strtoupper( trim( $pairing ) );
        if ( '' === $pairing || strlen( $pairing ) > 512 ) { return false; }
        $result = self::with_state( static function ( array &$state ) use ( $pairing ) {
            $now = time();
            $actual = self::standalone_hash_with_state( $state, 'pairing:' . $pairing );
            $current = (string) ( $state['pairing_current_verifier'] ?? '' );
            if ( '' !== $current && (int) ( $state['pairing_expires_at'] ?? 0 ) >= $now && hash_equals( $current, $actual ) ) { return true; }
            $previous = (string) ( $state['pairing_previous_verifier'] ?? '' );
            return '' !== $previous && (int) ( $state['previous_valid_until'] ?? 0 ) >= $now && hash_equals( $previous, $actual );
        }, false );
        return true === $result;
    }

    public static function clear_pairing_verifier(): bool {
        $result = self::with_state( static function ( array &$state ) {
            $state['pairing_current_verifier'] = '';
            $state['pairing_previous_verifier'] = '';
            $state['pairing_expires_at'] = 0;
            $state['previous_valid_until'] = 0;
            return true;
        } );
        return true === $result;
    }

    /** Store only a verifier for an issued Browser device credential. */
    public static function record_session_verifier( string $device_id, string $device_key ): bool {
        $device_id = trim( $device_id ); $device_key = trim( $device_key );
        if ( '' === $device_id || '' === $device_key ) { return false; }
        $ok = self::with_state( static function ( array &$state ) use ( $device_id, $device_key ) {
            $key = substr( hash( 'sha256', $device_id ), 0, 40 );
            $state['session_verifiers'][ $key ] = array(
                'verifier' => self::standalone_hash_with_state( $state, 'device:' . $device_key ),
                'updated_at' => time(),
                'pairing_generation' => (int) ( $state['pairing_generation'] ?? 0 ),
            );
            if ( count( $state['session_verifiers'] ) > 16 ) {
                uasort( $state['session_verifiers'], static fn( $a, $b ) => (int) ( $b['updated_at'] ?? 0 ) <=> (int) ( $a['updated_at'] ?? 0 ) );
                $state['session_verifiers'] = array_slice( $state['session_verifiers'], 0, 16, true );
            }
            return true;
        } );
        return true === $ok;
    }

    public static function store_authorization_code( string $id, string $code, array $record ): bool {
        if ( '' === $id || '' === $code ) { return false; }
        $ok = self::with_state( static function ( array &$state ) use ( $id, $code, $record ) {
            $now = time();
            foreach ( $state['codes'] as $key => $candidate ) {
                if ( ! is_array( $candidate ) || (int) ( $candidate['expires_at'] ?? 0 ) <= $now ) { unset( $state['codes'][ $key ] ); }
            }
            $record['hash'] = self::standalone_hash_with_state( $state, $code );
            $record['generation'] = (int) $state['generation'];
            $record['created_at'] = $now;
            $record['expires_at'] = $now + self::CODE_TTL;
            $state['codes'][ $id ] = $record;
            return true;
        } );
        return true === $ok;
    }

    public static function store_continuity( string $client_id, array $record ): bool {
        $client_id = trim( $client_id );
        if ( '' === $client_id ) { return false; }
        $key = hash_hmac( 'sha256', $client_id, 'rpsuite-standalone-continuity-v1' );
        $ok = self::with_state( static function ( array &$state ) use ( $key, $record ) {
            $now = time();
            foreach ( (array) $state['continuity'] as $candidate_key=>$candidate ) {
                if ( ! is_array( $candidate ) || (int) ( $candidate['updated_at'] ?? 0 ) < $now - 3600 ) { unset( $state['continuity'][$candidate_key] ); }
            }
            $record['updated_at'] = (int) ( $record['updated_at'] ?? $now );
            if ( empty( $record['active'] ) ) { unset( $state['continuity'][$key] ); return true; }
            $state['continuity'][$key] = $record;
            if ( count( $state['continuity'] ) > 4 ) {
                uasort( $state['continuity'], static fn($a,$b)=>(int)($b['updated_at']??0)<=>(int)($a['updated_at']??0) );
                $state['continuity'] = array_slice( $state['continuity'], 0, 4, true );
            }
            return true;
        } );
        return true === $ok;
    }

    public static function continuity_for_client( string $client_id ): array {
        $client_id = trim( $client_id );
        if ( '' === $client_id ) { return array(); }
        $key = hash_hmac( 'sha256', $client_id, 'rpsuite-standalone-continuity-v1' );
        $state = self::state();
        $record = $state['continuity'][$key] ?? null;
        return is_array( $record ) ? $record : array();
    }

    public static function verify_internal_request( WP_REST_Request $request ): bool {
        $timestamp = trim( (string) $request->get_header( 'x-rpsuite-gateway-timestamp' ) );
        $nonce = trim( (string) $request->get_header( 'x-rpsuite-gateway-nonce' ) );
        $signature = strtolower( trim( (string) $request->get_header( 'x-rpsuite-gateway-signature' ) ) );
        $owner = trim( (string) $request->get_header( 'x-rpsuite-gateway-owner' ) );
        if ( ! preg_match( '/\A[0-9]+\z/', $timestamp ) || abs( time() - (int) $timestamp ) > 60 || 1 !== preg_match( '/^[A-Za-z0-9_-]{16,96}$/', $nonce ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $signature ) ) { return false; }
        if ( '' !== $owner && 1 !== preg_match( '/^gw_[a-f0-9]{48}$/', $owner ) ) { return false; }
        $state = self::state();
        if ( ! $state ) { return false; }
        $body_hash = hash( 'sha256', (string) $request->get_body() );
        $payload = $timestamp . "\n" . $nonce . "\n" . $owner . "\n" . $body_hash;
        $expected = self::standalone_hash_with_state( $state, $payload );
        if ( ! hash_equals( $expected, $signature ) ) { return false; }
        $replay_key = 'prstudio_gateway_nonce_' . substr( hash( 'sha256', $nonce ), 0, 32 );
        if ( false !== get_transient( $replay_key ) ) { return false; }
        return (bool) set_transient( $replay_key, 1, 90 );
    }

    public static function revoke_all(): bool {
        $result = self::with_state( static function ( array &$state ) {
            $state['generation'] = max( 1, (int) $state['generation'] ) + 1;
            $state['tokens'] = array();
            $state['codes'] = array();
            return true;
        } );
        return true === $result;
    }
}
