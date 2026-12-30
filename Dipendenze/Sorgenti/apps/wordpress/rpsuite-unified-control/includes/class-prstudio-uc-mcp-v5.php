<?php
if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }

/**
 * PR STUDIO 17.0 tool-only MCP server for ChatGPT Plugins/Apps.
 * Small explicit surface, Browser-first execution, typed common operations.
 */
require_once dirname(__DIR__) . '/standalone-gateway/mcp-http.php';
require_once __DIR__.'/class-prstudio-uc-public-tool-contracts.php';
require_once __DIR__.'/class-prstudio-uc-execution-guard.php';
require_once __DIR__.'/class-prstudio-uc-outcome.php';
require_once __DIR__.'/class-prstudio-uc-http-verifier.php';
require_once __DIR__.'/class-prstudio-uc-flow-continuation.php';
final class PRSTUDIO_UC_MCP_V5 {
    public const VERSION = '2.0.0';
    public const MCP_PROTOCOL = '2026-07-28';
    private const LEGACY_DEFAULT_PROTOCOL = '2025-11-25';
    private const ACCEPTED_MCP_PROTOCOLS = array( '2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26' );
    private const TASK_OWNERS_OPTION = 'prstudio_mcp_v5_task_owners';
    private const CONVERSATION_ALIASES_OPTION = 'prstudio_mcp_v5_conversation_aliases_v1';
    private const CONTINUITY_OPTION = 'prstudio_mcp_v5_continuity_v1';
    private const RECENT_IDEMPOTENCY_OPTION = 'prstudio_mcp_v5_recent_idempotency_v1';
    private const CONTINUITY_TTL = 3600;
    private static string $response_protocol = self::LEGACY_DEFAULT_PROTOCOL;
    private static string $request_method_header = '';
    private static ?string $request_name_header = '';
    private static array $r89_internal_vars = array();
    private const MAX_BODY = 1048576;
    private const MAX_RESULT_CHARS = 180000;

    public static function register_routes(): void {
        register_rest_route( 'prstudio-unified/v1', '/mcp', array(
            'methods' => array( 'POST', 'GET', 'DELETE' ),
            'callback' => array( __CLASS__, 'handle' ),
            'permission_callback' => '__return_true',
        ) );
        register_rest_route( 'prstudio-unified/v1', '/oauth/register', array(
            'methods' => 'POST', 'callback' => array( __CLASS__, 'register_client' ), 'permission_callback' => '__return_true',
        ) );
        register_rest_route( 'prstudio-unified/v1', '/oauth/token', array(
            'methods' => 'POST', 'callback' => array( 'PRSTUDIO_UC_MCP_Auth_V5', 'token_exchange' ), 'permission_callback' => '__return_true',
        ) );
    }

    public static function register_client( WP_REST_Request $request ) {
        $payload = $request->get_json_params();
        if ( ! is_array( $payload ) ) { $payload = $request->get_params(); }
        return PRSTUDIO_UC_MCP_Auth_V5::register_client( is_array( $payload ) ? $payload : array() );
    }

    private static function headers( WP_REST_Response $response ): WP_REST_Response {
        $response->header( 'Cache-Control', 'no-store' );
        $response->header( 'X-Content-Type-Options', 'nosniff' );
        $response->header( 'MCP-Protocol-Version', self::$response_protocol );
        return $response;
    }

    private static function auth_error( WP_Error $error ): WP_REST_Response {
        $data = (array) $error->get_error_data();
        $status = max( 400, (int) ( $data['status'] ?? 401 ) );
        $payload = array( 'error'=>$error->get_error_code(), 'error_description'=>$error->get_error_message() );
        $response = self::headers( new WP_REST_Response( $payload, $status ) );
        if ( 401 === $status ) {
            $response->header( 'WWW-Authenticate', 'Bearer resource_metadata="' . esc_url_raw( PRSTUDIO_UC_MCP_Auth_V5::protected_resource_metadata_url() ) . '", scope="prstudio.read prstudio.write offline_access"' );
        }
        return $response;
    }

    private static function canonical_origin( string $origin ): ?string {
        $origin = trim( $origin );
        if ( '' === $origin || 'null' === strtolower( $origin ) ) { return null; }
        $parts = wp_parse_url( $origin );
        if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) { return null; }
        if ( ! empty( $parts['user'] ) || ! empty( $parts['pass'] ) || ! empty( $parts['query'] ) || ! empty( $parts['fragment'] ) ) { return null; }
        $path = (string) ( $parts['path'] ?? '' );
        if ( '' !== $path && '/' !== $path ) { return null; }
        $scheme = strtolower( (string) $parts['scheme'] );
        if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) { return null; }
        $host = strtolower( rtrim( (string) $parts['host'], '.' ) );
        if ( '' === $host ) { return null; }
        $port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );
        if ( $port < 1 || $port > 65535 ) { return null; }
        return $scheme . '://' . $host . ':' . $port;
    }

    private static function origin_allowed( string $origin ): bool {
        if ( '' === trim( $origin ) ) { return true; }
        $canonical = self::canonical_origin( $origin );
        if ( null === $canonical ) { return false; }
        $site_origin = self::canonical_origin( home_url( '/' ) );
        if ( null !== $site_origin && hash_equals( $site_origin, $canonical ) ) { return true; }
        // Preserve the existing RpSuite origin configuration rather than
        // introducing a second installation/configuration mechanism.
        $configured = array( 'https://chatgpt.com', 'https://chat.openai.com', 'https://platform.openai.com' );
        if ( class_exists( 'WPAIB_Auth' ) && method_exists( 'WPAIB_Auth', 'settings' ) ) {
            $settings = WPAIB_Auth::settings();
            $configured = array_merge( $configured, is_array( $settings['allowed_origins'] ?? null ) ? $settings['allowed_origins'] : array() );
        }
        $configured = (array) apply_filters( 'prstudio_uc_mcp_allowed_origins', $configured );
        foreach ( $configured as $candidate ) {
            $allowed = self::canonical_origin( (string) $candidate );
            if ( null !== $allowed && hash_equals( $allowed, $canonical ) ) { return true; }
        }
        return false;
    }

    public static function handle( WP_REST_Request $request ) {
        $origin = trim( (string) $request->get_header( 'origin' ) );
        if ( ! self::origin_allowed( $origin ) ) {
            self::$response_protocol = self::MCP_PROTOCOL;
            return self::headers( new WP_REST_Response( self::rpc_error( null, -32001, 'Origin non consentita.' ), 403 ) );
        }
        $requested_protocol = sanitize_text_field( (string) $request->get_header( 'mcp-protocol-version' ) );
        $unsupported_protocol = '' !== $requested_protocol && ! in_array( $requested_protocol, self::ACCEPTED_MCP_PROTOCOLS, true );
        self::$response_protocol = in_array( $requested_protocol, self::ACCEPTED_MCP_PROTOCOLS, true )
            ? $requested_protocol
            : self::LEGACY_DEFAULT_PROTOCOL;
        self::$request_method_header = (string) $request->get_header( 'mcp-method' );
        $raw_name_header = (string) $request->get_header( 'mcp-name' );
        self::$request_name_header = PRSTUDIO_UC_MCP_HTTP::decode_name( $raw_name_header );
        $method = strtoupper( (string) $request->get_method() );
        if ( '2026-07-28' === $requested_protocol && in_array( $method, array( 'GET', 'DELETE' ), true ) ) {
            $response = self::headers( new WP_REST_Response( array( 'error'=>'method_not_allowed' ), 405 ) );
            $response->header( 'Allow', 'POST' );
            return $response;
        }
        if ( 'GET' === $method ) {
            $auth = PRSTUDIO_UC_MCP_Auth_V5::permission( false, $request );
            if ( is_wp_error( $auth ) ) { return self::auth_error( $auth ); }
            return self::headers( new WP_REST_Response( array(
                'ok'=>true, 'server'=>'RP Studio Connector', 'version'=>self::VERSION,
                'transport'=>'streamable_http_stateless', 'endpoint'=>PRSTUDIO_UC_MCP_Auth_V5::mcp_url(),
                'supported_protocols'=>self::ACCEPTED_MCP_PROTOCOLS,
            ), 200 ) );
        }
        if ( 'DELETE' === $method ) {
            $auth = PRSTUDIO_UC_MCP_Auth_V5::permission( false, $request );
            if ( is_wp_error( $auth ) ) { return self::auth_error( $auth ); }
            return self::headers( new WP_REST_Response( null, 204 ) );
        }
        $raw = (string) $request->get_body();
        if ( strlen( $raw ) > self::MAX_BODY ) { return self::headers( new WP_REST_Response( array( 'error'=>'payload_too_large' ), 413 ) ); }
        $auth = PRSTUDIO_UC_MCP_Auth_V5::permission( false, $request );
        if ( is_wp_error( $auth ) ) { return self::auth_error( $auth ); }
        $payload = $request->get_json_params();
        if ( ! is_array( $payload ) ) { return self::headers( new WP_REST_Response( self::rpc_error( null, -32700, 'Parse error' ), 400 ) ); }
        $id = $payload['id'] ?? null;
        $body_meta = is_array( $payload['params']['_meta'] ?? null ) ? $payload['params']['_meta'] : array();
        $body_protocol_hint = is_string( $body_meta['io.modelcontextprotocol/protocolVersion'] ?? null ) ? (string)$body_meta['io.modelcontextprotocol/protocolVersion'] : '';
        if ( '2026-07-28' === $body_protocol_hint && '2026-07-28' !== $requested_protocol ) {
            self::$response_protocol = self::MCP_PROTOCOL;
            return self::headers( new WP_REST_Response( self::rpc_error( $id, -32020, 'MCP-Protocol-Version header is required and must match request _meta protocolVersion.' ), 400 ) );
        }
        if ( $unsupported_protocol ) {
            self::$response_protocol = self::MCP_PROTOCOL;
            return self::headers( new WP_REST_Response( self::rpc_error( $id, -32022, 'Unsupported protocol version', array(
                'supported'=>self::ACCEPTED_MCP_PROTOCOLS,
                'requested'=>$requested_protocol,
            ) ), 400 ) );
        }
        if ( '2026-07-28' === self::$response_protocol ) {
            $invalid = PRSTUDIO_UC_MCP_HTTP::validate_request( $payload );
            if ( null !== $invalid ) { return self::headers( new WP_REST_Response( $invalid, 400 ) ); }
            $meta_error = self::validate_modern_request_meta( $payload, $requested_protocol );
            if ( null !== $meta_error ) { return self::headers( new WP_REST_Response( $meta_error, 400 ) ); }
        }
        $is_batch = self::is_list( $payload );
        if ( $is_batch && in_array( self::$response_protocol, array( '2026-07-28', '2025-11-25', '2025-06-18' ), true ) ) {
            // MCP 2025-06-18 removed JSON-RPC batching. Reject it explicitly
            // instead of silently accepting a protocol shape the client no
            // longer expects.
            return self::headers( new WP_REST_Response( self::rpc_error( null, -32600, 'JSON-RPC batching is not supported by this MCP protocol revision' ), 400 ) );
        }
        $requests = $is_batch ? $payload : array( $payload );
        if ( count( $requests ) > 25 ) { return self::headers( new WP_REST_Response( self::rpc_error( null, -32600, 'Batch too large' ), 400 ) ); }
        $responses = array();
        foreach ( $requests as $rpc ) {
            if ( ! is_array( $rpc ) ) { $responses[] = self::rpc_error( null, -32600, 'Invalid Request' ); continue; }
            PRSTUDIO_UC_Execution_Guard::enter_authorization($auth);
            PRSTUDIO_UC_Execution_Guard::enter(array('read_only'=>!in_array('prstudio.write',preg_split('/\s+/',(string)($auth['scope']??'')),true)));
            try { $result = self::dispatch_rpc( $rpc, $auth ); }
            finally { PRSTUDIO_UC_Execution_Guard::leave(); PRSTUDIO_UC_Execution_Guard::leave_authorization(); }
            if ( null !== $result ) { $responses[] = $result; }
        }
        if ( ! $responses ) { return self::headers( new WP_REST_Response( null, 202 ) ); }
        $body = $is_batch ? $responses : $responses[0];
        $status = 200;
        if ( ! $is_batch && '2026-07-28' === self::$response_protocol && isset( $body['error']['code'] ) ) {
            $code = (int) $body['error']['code'];
            if ( -32601 === $code ) { $status = 404; }
            elseif ( in_array( $code, array( -32020, -32021, -32022 ), true ) ) { $status = 400; }
        }
        return self::headers( new WP_REST_Response( $body, $status ) );
    }

    private static function validate_modern_request_meta( array $payload, string $header_protocol ): ?array {
        $id = $payload['id'] ?? null;
        $params = is_array( $payload['params'] ?? null ) ? $payload['params'] : array();
        $meta = is_array( $params['_meta'] ?? null ) ? $params['_meta'] : null;
        if ( null === $meta ) { return self::rpc_error( $id, -32602, 'MCP 2026 request params._meta is required.' ); }
        $body_protocol = is_string( $meta['io.modelcontextprotocol/protocolVersion'] ?? null )
            ? sanitize_text_field( (string) $meta['io.modelcontextprotocol/protocolVersion'] ) : '';
        if ( '' === $body_protocol ) { return self::rpc_error( $id, -32602, 'MCP 2026 request _meta protocolVersion is required.' ); }
        if ( ! hash_equals( $header_protocol, $body_protocol ) ) {
            return self::rpc_error( $id, -32020, 'MCP-Protocol-Version header does not match request _meta protocolVersion.' );
        }
        if ( ! array_key_exists( 'io.modelcontextprotocol/clientCapabilities', $meta ) || ! is_array( $meta['io.modelcontextprotocol/clientCapabilities'] ) ) {
            return self::rpc_error( $id, -32602, 'MCP 2026 request _meta clientCapabilities object is required.' );
        }
        if ( array_key_exists( 'io.modelcontextprotocol/clientInfo', $meta ) ) {
            $client = $meta['io.modelcontextprotocol/clientInfo'];
            if ( ! is_array( $client ) || ! is_string( $client['name'] ?? null ) || '' === trim( $client['name'] ) || ! is_string( $client['version'] ?? null ) || '' === trim( $client['version'] ) ) {
                return self::rpc_error( $id, -32602, 'MCP 2026 clientInfo must contain non-empty name and version when supplied.' );
            }
        }
        return null;
    }

    private static function normalize_tool_arguments(string $name, array $args): array {
        if (isset($args['dry_run']) && !is_bool($args['dry_run'])) {
            $args['dry_run'] = filter_var($args['dry_run'], FILTER_VALIDATE_BOOLEAN);
        }
        // Workflow discovery uses execution_mode as an optional catalogue filter.
        if ($name !== 'prstudio_workflow' && (!isset($args['execution_mode']) || $args['execution_mode'] === '')) {
            $args['execution_mode'] = 'sync';
        }
        return $args;
    }

    private static function dispatch_rpc( array $rpc, array $auth ) {
        $id = $rpc['id'] ?? null;
        if ( '2.0' !== (string) ( $rpc['jsonrpc'] ?? '' ) || empty( $rpc['method'] ) ) { return self::rpc_error( $id, -32600, 'Invalid Request' ); }
        $method = (string) $rpc['method'];
        $params = is_array( $rpc['params'] ?? null ) ? $rpc['params'] : array();
        if ( '2026-07-28' === self::$response_protocol ) {
            if ( '' === self::$request_method_header || ! hash_equals( $method, self::$request_method_header ) ) {
                return self::rpc_error( $id, -32020, 'Mcp-Method header does not match the JSON-RPC method.' );
            }
            $field = PRSTUDIO_UC_MCP_HTTP::name_field( $method );
            if ( null !== $field ) {
                $body_name = is_string( $params[$field] ?? null ) ? $params[$field] : '';
                if ( '' === self::$request_name_header || null === self::$request_name_header || ! hash_equals( $body_name, self::$request_name_header ) ) {
                    return self::rpc_error( $id, -32020, 'Mcp-Name header does not match the routed request name/URI.' );
                }
            }
        }
        if ( 'notifications/cancelled' === $method ) {
            self::handle_cancelled_notification( $params, $auth );
            return null;
        }
        if ( str_starts_with( $method, 'notifications/' ) ) { return null; }
        if ( 'server/discover' === $method && '2026-07-28' === self::$response_protocol ) {
            return self::rpc_result( $id, array(
                'supportedVersions' => self::ACCEPTED_MCP_PROTOCOLS,
                'capabilities' => self::capabilities(),
                'instructions' => self::operator_instructions(),
                'ttlMs' => 300000,
                'cacheScope' => 'private',
            ) );
        }
        if ( 'initialize' === $method ) {
            if ( '2026-07-28' === self::$response_protocol ) { return self::rpc_error( $id, -32601, 'initialize is not part of MCP 2026-07-28; use server/discover or call tools directly.' ); }
            $client_protocol = sanitize_text_field( (string) ( $params['protocolVersion'] ?? '' ) );
            $legacy_protocols = array( '2025-11-25', '2025-06-18', '2025-03-26' );
            $negotiated = in_array( $client_protocol, $legacy_protocols, true ) ? $client_protocol : self::LEGACY_DEFAULT_PROTOCOL;
            self::$response_protocol = $negotiated;
            return self::rpc_result( $id, array(
                'protocolVersion' => $negotiated,
                'capabilities' => self::capabilities(),
                'serverInfo' => array( 'name'=>'RP Studio Connector', 'version'=>self::VERSION ),
                'instructions' => self::operator_instructions(),
                // Used only by the bundled standalone gateway to migrate an
                // already-authorized legacy bearer without silently widening scope.
                '_meta' => array( 'rpsuite/oauthScope' => (string) ( $auth['scope'] ?? 'prstudio.read' ) )
                    + ( empty( $auth['internal_gateway'] ) ? array(
                        'rpsuite/oauthClientId' => (string) ( $auth['client_id'] ?? '' ),
                        'rpsuite/oauthAccessExpiresAt' => (int) ( $auth['access_exp'] ?? 0 ),
                    ) : array() ),
            ) );
        }
        if ( 'ping' === $method ) {
            if ( '2026-07-28' === self::$response_protocol ) { return self::rpc_error( $id, -32601, 'Method not found: ping' ); }
            return self::rpc_result( $id, new stdClass() );
        }
        if ('resources/read'===$method && is_string($params['uri']??null) && preg_match('#^rpsuite://browser-evidence/([a-f0-9]{32})$#D',$params['uri'],$match)) {
            $evidence=class_exists('PRSTUDIO_UC_Artifacts')?PRSTUDIO_UC_Artifacts::read_browser_evidence($match[1],static fn(array $meta):bool=>self::browser_evidence_owned($meta,$auth)):null;
            if(!is_array($evidence)) return self::rpc_error($id,'2026-07-28'===self::$response_protocol?-32602:-32002,'Browser evidence unavailable.');
            $content=array('uri'=>$params['uri'],'mimeType'=>$evidence['mime_type']);
            if('application/json'===$evidence['mime_type']) $content['text']=$evidence['raw']; else $content['blob']=base64_encode($evidence['raw']);
            $result=array('contents'=>array($content));
            if('2026-07-28'===self::$response_protocol) $result+=array('ttlMs'=>0,'cacheScope'=>'private');
            return self::rpc_result($id,$result);
        }
        if ( in_array( $method, array( 'resources/list', 'resources/templates/list', 'resources/read' ), true ) ) {
            $resource = PRSTUDIO_UC_MCP_HTTP::resource_response( $method, $params, self::$response_protocol, $id );
            return isset( $resource['error'] ) ? $resource : self::rpc_result( $id, $resource['result'] );
        }
        if ( 'prompts/list' === $method ) {
            $prompts = PRSTUDIO_UC_MCP_HTTP::prompts_list( $params, self::$response_protocol, $id );
            return isset( $prompts['error'] ) ? $prompts : self::rpc_result( $id, $prompts['result'] );
        }
        if ( 'prompts/get' === $method ) { return self::rpc_error( $id, -32602, 'Unknown prompt.' ); }
        if ( 'tools/list' === $method ) {
            $budgeted = self::tools_within_budget( $params['cursor'] ?? '' );
            if ( is_wp_error( $budgeted ) ) {
                return self::rpc_error( $id, -32602, $budgeted->get_error_message(), array( 'code'=>$budgeted->get_error_code() ) );
            }
            $result = array( 'tools'=>$budgeted['tools'] );
            if ( '' !== $budgeted['nextCursor'] ) { $result['nextCursor'] = $budgeted['nextCursor']; }
            if ( $budgeted['withheld'] > 0 || $budgeted['offset'] > 0 ) {
                $result['_prstudio_surface'] = array(
                    'advertised' => count( $budgeted['tools'] ),
                    'remaining_after_page' => $budgeted['withheld'],
                    'offset' => $budgeted['offset'],
                    'total' => $budgeted['total'],
                    'reason' => 'paginated_tools_list_token_budget',
                    'approx_tokens' => $budgeted['tokens'],
                    'budget_tokens' => self::TOOLS_LIST_TOKEN_BUDGET,
                    'all_tools_reachable' => true,
                    'normal_route' => 'one prstudio_command Command IR -> RpSuite 2.0.0 Single Execution Plane -> prepared opcode/route -> executor',
                    'diagnostic_registry_tools' => array( 'prstudio_capability_catalog', 'prstudio_capability_search', 'prstudio_capability_describe', 'prstudio_workflow' ),
                );
            }
            if ( '2026-07-28' === self::$response_protocol ) { $result['ttlMs'] = 300000; $result['cacheScope'] = 'private'; }
            return self::rpc_result( $id, $result );
        }
        if ( 'tools/call' === $method ) {
            $name = sanitize_key( (string) ( $params['name'] ?? '' ) );
            $args = is_array( $params['arguments'] ?? null ) ? $params['arguments'] : array();
            // Bounded public control plane. prstudio_command is the single
            // operational router; lifecycle and contract introspection remain public. Internal
            // executors are selected explicitly through exact Command IR.
            if ( ! in_array( $name, self::SURFACE_ESSENTIAL, true ) ) {
                return self::rpc_error( $id, -32602, 'Tool is not part of the public RpSuite control plane.' );
            }
            $tool = self::tool_by_name( $name );
            if ( ! $tool ) { return self::rpc_error( $id, -32602, 'Unknown tool: ' . $name ); }
            $correlation_id = self::correlation_id( $id, $args, $auth );
            $validation = self::validate_basic( $args, (array) $tool['inputSchema'] );
            if ( is_wp_error( $validation ) ) { return self::rpc_result( $id, self::tool_error( $validation, $correlation_id ) ); }

            $annotations = (array) ( $tool['annotations'] ?? array() );
            $owner = self::owner_hash( $auth );

            // RpSuite 2.0.0 transport write-auth validates connector identity only. No internal
            // anti-crash, risk, preview, work-session or human-confirmation gate
            // is inserted before an authenticated Command Compiler execution.
            $args = self::normalize_tool_arguments($name, $args);

            $args['_prstudio_correlation_id'] = $correlation_id;
            $attempt = (int) ( $args['_prstudio_attempt'] ?? 1 );
            try {
                $value = self::call_tool( $name, $args, $auth );
                if ( is_wp_error( $value ) ) {
                    return self::rpc_result( $id, self::tool_error( $value, $correlation_id ) );
                }
                $handle=(string)($args['job_id']??$args['task_id']??$args['args']['task_id']??'');
                if($handle&&is_array($value)){$records=get_option(self::TASK_OWNERS_OPTION,array());$record=$records[$handle]??array();if(hash_equals((string)($record['owner']??''),self::owner_hash($auth))&&!empty($record['operation_context']))$value['_operation_context']=$record['operation_context']+array('correlation_id'=>$correlation_id);}
                if($handle&&is_array($value)&&empty($value['_operation_context'])){$context=self::durable_public_context($handle,$auth);if($context)$value['_operation_context']=$context;}
                if(empty($value['simulation']))self::remember_owned_tasks( $value, $auth, $id );

                // 3. Terminal-state contract. Whatever the executor returned,
                //    the caller receives either a settled outcome or a
                //    continuation carrying an observational horizon and next call.
                //    Normalization, redaction and result serialization belong
                //    to the same guarded operation: a post-processing failure
                //    must become a typed MCP error, never an HTTP/transport
                //    crash after the real tool already returned.
                $turn = !empty($value['simulation']) ? $value : PRSTUDIO_UC_Turn::normalize( $value, $correlation_id, $name, $attempt );
                return self::rpc_result( $id, self::tool_success( $turn, $name, $correlation_id, $auth, $args ) );
            } catch ( Throwable $e ) {
                return self::rpc_result( $id, self::tool_exception( $e, $correlation_id ) );
            }
        }
        return self::rpc_error( $id, -32601, 'Method not found' );
    }

    private static function is_list( array $value ): bool { $i=0; foreach($value as $key=>$_){ if($key!==$i++) return false; } return true; }

    private static function rpc_result( $id, $result ): array {
        if ( '2026-07-28' === self::$response_protocol ) {
            if ( ! is_array( $result ) ) { $result = array( 'value' => $result ); }
            $result['resultType'] = is_string( $result['resultType'] ?? null ) ? $result['resultType'] : 'complete';
            $meta = is_array( $result['_meta'] ?? null ) ? $result['_meta'] : array();
            if ( ! isset( $meta['io.modelcontextprotocol/serverInfo'] ) ) { $meta['io.modelcontextprotocol/serverInfo'] = array( 'name' => 'RP Studio Connector', 'version' => self::VERSION ); }
            $result['_meta'] = $meta;
        }
        return array( 'jsonrpc'=>'2.0', 'id'=>$id, 'result'=>$result );
    }
    private static function rpc_error( $id, int $code, string $message, array $data=array() ): array {
        $error = array( 'code'=>$code, 'message'=>$message ); if ( $data ) { $error['data']=$data; }
        return array( 'jsonrpc'=>'2.0', 'id'=>$id, 'error'=>$error );
    }

    private static function capabilities(): array {
        return array( 'tools'=>array('listChanged'=>false), 'resources'=>array('listChanged'=>false), 'prompts'=>array('listChanged'=>false) );
    }



    /**
     * Compact model-facing operating contract.
     *
     * The text itself lives in PRSTUDIO_UC_Agent_Model, which is the single
     * source of truth for the suite's self-model: the constitution, the intent
     * routing table and the live runtime block are compiled there so the MCP
     * handshake, AGENTS.md and the per-tool help cannot drift apart. This
     * method only supplies the runtime tool count and keeps a static fallback
     * for the case where the model class is unavailable.
     */
    private static function operator_instructions(): string {
        if ( class_exists( 'PRSTUDIO_UC_Agent_Model' ) ) {
            try {
                $tool_count = 0;
                try { $tool_count = count( self::tools() ); } catch ( Throwable $ignored ) { $tool_count = 0; }
                $compiled = PRSTUDIO_UC_Agent_Model::instructions( $tool_count );
                if ( '' !== $compiled ) { return PRSTUDIO_UC_MCP_HTTP::ORCHESTRATION . $compiled; }
            } catch ( Throwable $ignored ) { /* fall through to the static contract below */ }
        }
        return PRSTUDIO_UC_MCP_HTTP::ORCHESTRATION . self::operator_instructions_fallback();
    }

    /** Static contract used only when the compiled self-model is unavailable. */
    private static function operator_instructions_fallback(): string {
        return 'ChatGPT is the sole semantic orchestrator. Select the exact runtime, operation or workflow, target, arguments, sequence and verification. prstudio_command validates and executes that structured IR; objective is audit context only. Use prstudio_capability_search, prstudio_capability_describe, prstudio_workflow or prstudio_tool_manual when the exact contract is unknown. No backend objective routing or substitution is allowed. WordPress connection does not prove Browser availability. List tabs with domain=browser/entity=browser/operation=tabs, preserve tab_id and bind every later Browser primitive to it. Continue pending work using its returned next_action and same job/task, respecting poll_after_ms/not_before. Schema errors require correcting arguments for the same operation, not asking the user to translate schemas. After uncertain navigation or mutation inspect actual URL and effect before any retry; never replay blindly. Native WordPress handles SEO, metadata, redirects and products; verify persisted provider fields and public output. Discovery, HTTP reachability and screenshots alone do not complete work. Finish at verified terminal evidence or a concrete human-action blocker. Authorized writes use existing authentication and schema boundaries. ' . self::seo_policy_activation();
    }

    /**
     * The SEO activation line, on whichever instruction path is taken.
     *
     * The compiled self-model carries this already. The fallback did not, and
     * the fallback is not a hypothetical branch -- it is what any bootstrap
     * without the model class receives, which is how the assertion covering it
     * failed from the moment it was written. A global operating policy that
     * silently disappears on one of two paths is worse than no policy: the
     * operator cannot tell which one they got.
     *
     * Guarded rather than inlined so the fallback keeps its real job of
     * answering even when the surrounding classes are unavailable.
     */
    private static function seo_policy_activation(): string {
        return class_exists( 'PRSTUDIO_UC_SEO_Operating_Policy' )
            ? PRSTUDIO_UC_SEO_Operating_Policy::instruction_fragment()
            : '';
    }

    /** Small progressive-disclosure map returned by context_open. */
    private static function operator_bootstrap(): array {
        static $bootstrap = null;
        if ( is_array( $bootstrap ) ) { return $bootstrap; }
        $bootstrap = array(
            'version' => '3.0.0',
            'strategy' => 'r10_single_execution_plane_command_ir',
            'loop' => array(
                'step_1_execute' => 'ChatGPT selects the exact operation and schema, then sends structured Command IR; objective is audit context only.',
                'step_2_verify'  => 'Collect readback only when useful; it never gates execution.',
                'step_3_verify'  => 'Observe post-execution evidence. If evidence is incomplete, keep executed=true and return degraded without blocking.',
                'step_4_record'  => 'prstudio_intervention_record so the same work is never proposed twice.',
            ),
            'turn_contract' => array(
                'terminal_states' => array( 'completed', 'technical_error', 'cancelled' ),
                'pending_carries' => array( 'next_action', 'poll_after_ms', 'deadline_gmt', 'deadline_enforced', 'deadline_exceeded_observed' ),
                'promise' => 'Every call resolves to a terminal state or to a continuation with an observational deadline_gmt horizon. Elapsed time alone never terminalizes valid work. A bare job/task id is never returned.',
            ),
            'session_opener' => 'prstudio_backlog',
            'routing_precedence' => array( 'model_selected_exact_ir', 'exact_prepared_opcode_route', 'explicit_compiled_dag_or_batch', 'fail_closed_on_unresolved_ir' ),
            'fast_paths' => array(
                'what_should_i_do'=>'prstudio_backlog', 'read_before_writing'=>'prstudio_observe',
                'run_a_complete_intent'=>'prstudio_command', 'full_guidance_for_a_tool'=>'prstudio_tool_manual',
                'change_known_page_content'=>'prstudio_command(intent=content.edit.*, targets=[...], args={...}) [single compiled execution call]' ,
                'inspect_then_change_page_content'=>'prstudio_observe only when content must inform the decision; otherwise execute directly',
                'wait_for_durable_job'=>'prstudio_job(job_id)',
                'snapshot'=>'browser_snapshot', 'screenshot_only'=>'browser_screenshot', 'open_page'=>'browser_open', 'navigate'=>'browser_navigate', 'click'=>'browser_click',
                'deterministic_multi_step_browser'=>'browser_batch(steps=[{type:...}|{action:playwright_...,arguments:{...}}])',
                'fill'=>'browser_fill', 'tabs'=>'browser_tabs', 'adopt_tabs'=>'browser_adopt_tabs', 'browser_health'=>'browser_status',
                'visual_baseline'=>'browser_capture_baseline -> browser_compare_baseline', 'repo_map'=>'engineering_repo_map',
                'validate_code'=>'engineering_validate', 'bounded_terminal'=>'engineering_terminal',
            ),
            'discovery' => array(
                'complete_command'=>'prstudio_command [only normal model-facing execution tool]',
                'full_guidance_for_a_tool'=>'prstudio_tool_manual',
                'advanced_browser'=>'prstudio_capability_search then prstudio_capability_describe; select exact Browser action',
                'server_capability'=>'ChatGPT selects exact capability -> prstudio_command -> exact executor',
                'learned_procedure'=>'Explicitly inspect the selected workflow contract before submitting its exact ID',
            ),
            'selection_rules' => array(
                'encode_domain_entity_operation_facet_goal_targets_args_in_one_prstudio_command',
                'do_not_choose_low_level_tools_when_the_command_envelope_is_sufficient',
                'use_composite_prstudio_do_for_known_content_edits_or_observe_first_when_decision_needs_content',
                'record_every_verified_change_in_the_ledger',
                'one_compiled_command_beats_multiple_low_level_calls',
                'batch_deterministic_browser_micro_actions_into_one_browser_batch',
                'agent_created_tabs_are_lane_owned_not_task_owned_and_never_require_readoption',
                'preserve_lane_handle_for_the_whole_conversation',
                'a_repeated_identical_call_means_change_approach_not_try_harder',
            ),
            'sequential_thinking_role' => 'reasoning_notes_only_not_tool_discovery',
            'latency_intent' => array( 'normal_model_yields_target'=>1, 'command_compiler_lookup_target_ms'=>2, 'hot_arsenal_fallback_target_ms'=>5, 'healthy_direct_action_target_ms'=>2000, 'synchronous_response_budget_ms'=>10000, 'slow_work_returns_continuation_with_observational_horizon'=>true ),
            'direct_tool_count' => count( self::tools() ),
            'note' => 'RpSuite 2.0.0 exposes one model-facing execution plane: prstudio_command. ChatGPT selects exact tools and arguments using public introspection when needed. Backend validates and executes the exact IR, without semantic objective routing or alternative-operation fallback.',
        );
        return $bootstrap;
    }

    private static function owner_hash( array $auth ): string {
        $client = (string) ( $auth['client_id'] ?? '' );
        return '' === $client ? '' : hash_hmac( 'sha256', $client, wp_salt( 'auth' ) . '|prstudio-mcp-task-owner' );
    }

    private static function request_key( $request_id, array $auth ): string {
        if ( null === $request_id || ( ! is_string( $request_id ) && ! is_int( $request_id ) ) ) { return ''; }
        $owner = self::owner_hash( $auth );
        if ( '' === $owner ) { return ''; }
        return hash_hmac( 'sha256', (string) $request_id, $owner . '|prstudio-mcp-request' );
    }

    /** Active cross-chat continuity only; completed work is never retained as WordPress history. */
    private static function continuity_scope_key( array $auth ): string {
        $client = trim( (string) ( $auth['client_id'] ?? '' ) );
        if ( '' === $client ) { return ''; }
        return hash_hmac( 'sha256', $client, wp_salt( 'auth' ) . '|prstudio-continuity-v1' );
    }

    private static function bound_active_continuity_value( $value, int $depth = 0 ) {
        if ( $depth > 7 ) { return '[DEPTH_LIMIT]'; }
        if ( is_string($value) ) { return strlen($value)>16384 ? substr($value,0,16384).'[TRUNCATED]' : $value; }
        if ( is_object($value) ) { $value=get_object_vars($value); }
        if ( ! is_array($value) ) { return $value; }
        $out=array(); $count=0; foreach($value as $key=>$item){ if($count++>=64)break; $out[$key]=self::bound_active_continuity_value($item,$depth+1); }
        return $out;
    }

    private static function continuation_only_request( array $args ): bool {
        foreach ( array( 'domain','entity','operation','facet','goal','intent','capability_id','workflow_id','engine_id','skill_id' ) as $key ) {
            if ( isset( $args[$key] ) && '' !== trim( (string) $args[$key] ) ) { return false; }
        }
        if ( ! empty( $args['targets'] ) || ! empty( $args['commands'] ) || ! empty( $args['args'] ) ) { return false; }
        $objective = trim( (string) ( $args['objective'] ?? '' ) );
        if ( '' === $objective || strlen( $objective ) > 2000 ) { return false; }
        // A continuation may add constraints ("continua finché non completi",
        // "continue, but verify screenshots"). It must not be reinterpreted as
        // a new objective merely because text follows the continuation verb.
        return 1 === preg_match( '/^(?:ok[,.! ]*)?(?:procedi|continua|continuare|riprendi|riprendere|prosegui|proseguire|vai avanti|avanti|continue|resume|proceed|go on)\b/iu', $objective );
    }

    private static function continuity_read( array $auth ): ?array {
        $scope = self::continuity_scope_key( $auth );
        if ( '' === $scope ) { return null; }
        $all = get_option( self::CONTINUITY_OPTION, array() );
        if ( ! is_array( $all ) ) { return null; }
        $record = $all[$scope] ?? null;
        if ( ! is_array( $record ) ) { return null; }
        if ( (int) ( $record['updated_at'] ?? 0 ) < time() - self::CONTINUITY_TTL ) { return null; }
        return $record;
    }

    private static function continuity_result_summary( $result ): array {
        if ( is_wp_error( $result ) ) {
            return array(
                'ok'=>false,
                'status'=>'technical_error',
                'error'=>array(
                    'code'=>$result->get_error_code(),
                    'message'=>$result->get_error_message(),
                    'data'=>(array) $result->get_error_data(),
                ),
            );
        }
        if ( ! is_array( $result ) ) { return array( 'ok'=>true, 'status'=>'completed' ); }
        $summary = array();
        foreach ( array( 'ok','status','terminal','context_only','continuation_required','job_id','task_id','waiting_for_browser','poll_after_ms','not_before','poll_policy','deadline_gmt','deadline_enforced','degraded','objective','next_action','resident_preflight','woocommerce_sale_context','active_theme','render_source','evidence','error','write_outcome','do_not_repeat_mutation','readback_required_before_retry','mutation_blocked','guard','work_id','checkpoint' ) as $key ) {
            if ( array_key_exists( $key, $result ) ) { $summary[$key] = $result[$key]; }
        }
        if ( isset( $result['_r10_command'] ) ) { $summary['_r10_command'] = $result['_r10_command']; }
        return $summary;
    }

    private static function continuity_is_active( $result ): bool {
        if ( is_wp_error( $result ) ) {
            $data = (array) $result->get_error_data();
            return ! empty( $data['retryable'] );
        }
        if ( ! is_array( $result ) ) { return false; }
        if ( ! empty( $result['continuation_required'] ) || ! empty( $result['context_only'] ) || ! empty( $result['waiting_for_browser'] ) ) { return true; }
        if ( array_key_exists( 'terminal', $result ) && false === $result['terminal'] ) { return true; }
        $status = strtolower( (string) ( $result['status'] ?? '' ) );
        return in_array( $status, array( 'queued','running','waiting','waiting_for_browser','ready','resumed_context' ), true );
    }

    private static function continuity_save( array $auth, array $args, array $compiled, $result ): void {
        $scope = self::continuity_scope_key( $auth );
        if ( '' === $scope ) { return; }
        $active = self::continuity_is_active( $result );
        $objective = trim( (string) ( $args['objective'] ?? '' ) );
        $clean_args = array();
        foreach ( array( 'objective','domain','entity','operation','facet','goal','targets','args','commands','intent','request_id','idempotency_key','mode','read_only','work_id','dry_run' ) as $key ) {
            if ( array_key_exists( $key, $args ) ) { $clean_args[$key] = self::bound_active_continuity_value($args[$key]); }
        }
        $record = array(
            'schema'=>1,
            'active'=>$active,
            'objective'=>$objective,
            'args'=>$clean_args,
            'compiled'=>array(
                'intent'=>(string) ( $compiled['intent'] ?? '' ),
                'kind'=>(string) ( $compiled['kind'] ?? '' ),
                'tool'=>(string) ( $compiled['tool'] ?? '' ),
                'capability'=>(string) ( $compiled['capability'] ?? '' ),
                'workflow_id'=>(string) ( $compiled['workflow_id'] ?? '' ),
                'route_match'=>(string) ( $compiled['route_match'] ?? '' ),
                'verification'=>(string) ( $compiled['verification'] ?? '' ),
            ),
            'last_result'=>self::continuity_result_summary( $result ),
            'updated_at'=>time(),
        );
        $all = get_option( self::CONTINUITY_OPTION, array() );
        if ( ! is_array( $all ) ) { $all = array(); }
        foreach ( $all as $key=>$candidate ) {
            if ( ! is_array( $candidate ) || empty( $candidate['active'] ) || (int) ( $candidate['updated_at'] ?? 0 ) < time() - self::CONTINUITY_TTL ) { unset( $all[$key] ); }
        }
        if ( $active ) {
            $record=self::bound_active_continuity_value($record);
            $encoded=wp_json_encode($record,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
            if(is_string($encoded)&&strlen($encoded)<=131072){$all[$scope]=$record;}
            else {$record['args']=array('objective'=>substr($objective,0,4096),'work_id'=>(string)($args['work_id']??''));$record['last_result']=self::bound_active_continuity_value($record['last_result']??array());$all[$scope]=$record;}
        } else { unset( $all[$scope] ); }
        if ( count( $all ) > 4 ) {
            uasort( $all, static fn($a,$b)=>(int)($b['updated_at']??0)<=>(int)($a['updated_at']??0) );
            $all = array_slice( $all, 0, 4, true );
        }
        if ( $all ) { update_option( self::CONTINUITY_OPTION, $all, false ); } else { delete_option( self::CONTINUITY_OPTION ); }
        if ( class_exists( 'PRSTUDIO_UC_Standalone_Gateway' ) && method_exists( 'PRSTUDIO_UC_Standalone_Gateway', 'store_continuity' ) ) {
            try { PRSTUDIO_UC_Standalone_Gateway::store_continuity( (string) ( $auth['client_id'] ?? '' ), $record ); } catch ( Throwable $ignored ) {}
        }
    }

    private static function continuity_resume( array $auth, array $resume_args = array() ) {
        $record = self::continuity_read( $auth );
        if ( ! is_array( $record ) || empty( $record['active'] ) ) {
            return new WP_Error( 'rpsuite_no_active_continuity', 'Nessun lavoro RpSuite attivo da riprendere per questa connessione.', array( 'status'=>409, 'retryable'=>false ) );
        }
        $last = is_array( $record['last_result'] ?? null ) ? $record['last_result'] : array();
        $continuation_text=trim((string)($resume_args['objective']??''));
        $constraints='';
        if(''!==$continuation_text){
            $constraints=preg_replace('/^(?:ok[,.! ]*)?(?:procedi|continua|continuare|riprendi|riprendere|prosegui|proseguire|vai avanti|avanti|continue|resume|proceed|go on)\b[\s,.:;!-]*/iu','',$continuation_text);
            $constraints=trim((string)$constraints);
        }
        // If the previous call was waiting on an active execution job, resume it server-side
        // without forcing the new ChatGPT conversation to reconstruct the job id.
        $next = $last['next_action'] ?? null;
        $next_tool = is_array( $next ) ? (string) ( $next['tool'] ?? '' ) : ( is_string( $next ) ? $next : '' );
        $job_id = (string) ( $last['job_id'] ?? '' );
        if ( '' !== $job_id && in_array( $next_tool, array( 'prstudio_job','prstudio_job_get','job_get' ), true ) ) {
            $resumed = self::read_job( $job_id, $auth, 10 );
            if ( ! is_wp_error( $resumed ) ) {
                $compiled = is_array( $record['compiled'] ?? null ) ? $record['compiled'] : array();
                $args = is_array( $record['args'] ?? null ) ? $record['args'] : array( 'objective'=>(string)($record['objective']??'') );
                self::continuity_save( $auth, $args, $compiled, $resumed );
                if ( is_array( $resumed ) ) { $resumed['_rpsuite_continuity'] = array( 'resumed'=>true, 'source'=>'durable_server_state', 'cross_chat'=>true ); }
                return $resumed;
            }
        }
        return array(
            'ok'=>true,
            'status'=>'resumed_context',
            'terminal'=>false,
            'continuation_required'=>true,
            'resumed_from_server_state'=>true,
            'cross_chat'=>true,
            'objective'=>(string) ( $record['objective'] ?? '' ),
            'compiled'=>(array) ( $record['compiled'] ?? array() ),
            'last_result'=>$last,
            'resident_preflight'=>(array) ( $last['resident_preflight'] ?? array() ),
            'continuation_constraints'=>$constraints,
            'next_action'=>(static function($last,$constraints){
                $next=is_array($last['next_action']??null)?$last['next_action']:array();
                if('prstudio_command'===(string)($next['tool']??'')&&is_array($next['arguments']??null)){
                    if(''!==$constraints){if(!isset($next['arguments']['args'])||!is_array($next['arguments']['args']))$next['arguments']['args']=array();$next['arguments']['args']['continuation_constraints']=$constraints;}
                    $next['instruction']=trim((string)($next['instruction']??'').' Continue from the preserved checkpoint; do not repeat completed discovery.'.(''!==$constraints?' Additional constraints: '.$constraints:''));
                    return $next;
                }
                return array('tool'=>'prstudio_command','instruction'=>'Continue from this active RpSuite server checkpoint. Do not repeat completed discovery or restart the task. Use the preserved objective, workstreams, checkpoint/job ids and last result to issue the next exact native operation.'.(''!==$constraints?' Additional constraints: '.$constraints:''));
            })($last,$constraints),
            'continuity_note'=>'ChatGPT conversation attachment is not authoritative. Only active RpSuite continuity is kept server-side for this authorized connector; terminal work is removed rather than archived on WordPress.',
        );
    }

    private static function durable_public_context(string $handle,array $auth): array {
        if(!$handle||!class_exists('PRSTUDIO_UC_Store'))return array();
        $job=self::job_for_auth($handle,$auth);
        if(is_array($job)){
            $context=(array)($job['constraints']['public_context']??array());
            if(empty($context['correlation_id'])&&preg_match('/^corr_[a-f0-9]{32}$/',(string)($job['request_id']??'')))$context['correlation_id']=$job['request_id'];
            return $context;
        }
        $task=self::browser_task_for_auth($handle,$auth);
        return is_array($task)?(array)($task['arguments']['_mcp_operation_context']??array()):array();
    }
    private static function correlation_id( $rpc_id, array $args, array $auth ): string {
        // MCP 2026-07-28 requests are stateless. JSON-RPC id correlates one
        // request/response exchange; it is not an idempotency key and may be
        // reused by clients after reconnects. Only an explicit request/idempotency
        // key may intentionally stabilize RpSuite correlation across invocations.
        $handle=(string)($args['job_id']??$args['task_id']??$args['args']['task_id']??'');
        if($handle&&function_exists('get_option')){$records=get_option(self::TASK_OWNERS_OPTION,array());$record=is_array($records)?($records[$handle]??array()):array();if(!empty($record['correlation_id'])&&hash_equals((string)($record['owner']??''),self::owner_hash($auth)))return (string)$record['correlation_id'];}
        $persisted=self::durable_public_context($handle,$auth);if(!empty($persisted['correlation_id']))return (string)$persisted['correlation_id'];
        $linked=(string)($args['correlation_id']??'');if(preg_match('/^corr_[a-f0-9]{32}$/',$linked))return $linked;
        $explicit = $args['request_id'] ?? $args['requestId'] ?? $args['idempotency_key'] ?? null;
        if ( is_scalar( $explicit ) && '' !== trim( (string) $explicit ) ) {
            $candidate = 'request:' . trim( (string) $explicit );
        } else {
            try { $candidate = 'nonce:' . bin2hex( random_bytes( 16 ) ); }
            catch ( Throwable $error ) { $candidate = 'nonce:' . wp_generate_uuid4(); }
        }
        $owner = self::owner_hash( $auth );
        $key = ( '' !== $owner ? $owner : wp_salt( 'auth' ) ) . '|prstudio-correlation-v2';
        return 'corr_' . substr( hash_hmac( 'sha256', (string) $candidate, $key ), 0, 32 );
    }

    private static function handle_cancelled_notification( array $params, array $auth ): void {
        $request_key = self::request_key( $params['requestId'] ?? null, $auth );
        if ( '' === $request_key ) { return; }
        $owner = self::owner_hash( $auth );
        $client = (string) ( $auth['client_id'] ?? '' );
        $records = get_option( self::TASK_OWNERS_OPTION, array() );
        if ( ! is_array( $records ) ) { return; }
        $reason = substr( sanitize_text_field( (string) ( $params['reason'] ?? 'mcp_request_cancelled' ) ), 0, 190 );
        foreach ( $records as $task_id => $record ) {
            if ( ! is_array( $record ) ) { continue; }
            if ( ! hash_equals( (string) ( $record['owner'] ?? '' ), $owner ) ) { continue; }
            if ( ! hash_equals( (string) ( $record['request_key'] ?? '' ), $request_key ) ) { continue; }
            $type = (string) ( $record['type'] ?? '' );
            if ( 'job' === $type ) {
                $job = PRSTUDIO_UC_Store::get_job( (string) $task_id );
                if ( $job && '' !== $client && hash_equals( (string) ( $job['owner_client_id'] ?? '' ), $client ) ) {
                    PRSTUDIO_UC_Store::cancel_job( (string) $task_id, $reason );
                }
            } elseif ( 'browser_task' === $type ) {
                PRSTUDIO_UC_Job_Engine::cancel_browser_task( (string) $task_id, '', array( 'code'=>'mcp_request_cancelled', 'message'=>$reason, 'retryable'=>false ) );
            }
        }
    }

    private static function collect_task_refs( $value, array &$refs, int $depth = 0 ): void {
        if ( $depth > 10 || count( $refs ) >= 50 ) { return; }
        if ( is_object( $value ) ) { $value = get_object_vars( $value ); }
        if ( ! is_array( $value ) ) { return; }
        foreach ( array( 'job_id'=>'job', 'task_id'=>'browser_task' ) as $key=>$type ) {
            if ( isset( $value[$key] ) && is_scalar( $value[$key] ) ) {
                $candidate = strtolower( trim( (string) $value[$key] ) );
                if ( preg_match( '/^[a-f0-9-]{20,64}$/', $candidate ) ) { $refs[$candidate] = $type; }
            }
        }
        foreach ( $value as $child ) { self::collect_task_refs( $child, $refs, $depth + 1 ); }
    }

    private static function remember_owned_tasks( $value, array $auth, $request_id = null ): void {
        $owner = self::owner_hash( $auth );
        $client = (string) ( $auth['client_id'] ?? '' );
        if ( '' === $owner || '' === $client ) { return; }
        $request_key = self::request_key( $request_id, $auth );
        $context=PRSTUDIO_UC_Outcome::normalize(array('result'=>$value));
        $refs = array();
        self::collect_task_refs( $value, $refs );
        if ( ! $refs ) { return; }
        foreach ( $refs as $task_id=>$type ) {
            if ( 'job' === $type && ! PRSTUDIO_UC_Store::claim_job_owner( $task_id, $client ) ) { unset( $refs[$task_id] ); }
            if ( 'browser_task' === $type && ! PRSTUDIO_UC_Store::get_task( $task_id ) ) { unset( $refs[$task_id] ); }
        }
        if ( ! $refs ) { return; }
        global $wpdb;
        for ( $attempt=0; $attempt<5; $attempt++ ) {
            $stored=get_option(self::TASK_OWNERS_OPTION,null);
            $exists=is_array($stored);$records=$exists?$stored:array();$now=time();
            foreach($records as $rid=>$rrow){if(!is_array($rrow)||(int)($rrow['updated_at']??0)<$now-3600)unset($records[$rid]);}
            $next=$records;
            foreach($refs as $task_id=>$type){
                if(isset($next[$task_id]['owner'])&&!hash_equals((string)$next[$task_id]['owner'],$owner)){continue;}
                $prior=$next[$task_id]??array();$next[$task_id]=array('owner'=>$owner,'type'=>$type,'request_key'=>$request_key,'created_at'=>(int)($prior['created_at']??$now),'updated_at'=>$now,'correlation_id'=>(string)($prior['correlation_id']??$context['correlation_id']??''),'operation_context'=>$prior['operation_context']??array('intent'=>$context['resolved_operation'],'executor_lane'=>$context['executor'],'targets'=>$context['target']['ids'],'read_only'=>($context['effect']['requested']??'read')==='read'));
            }
            uasort($next,static fn($a,$b):int=>(int)($b['updated_at']??0)<=>(int)($a['updated_at']??0));
            $next=array_slice($next,0,32,true);
            if($next===$records)return;
            if(!$exists){if(add_option(self::TASK_OWNERS_OPTION,$next,'',false))return;wp_cache_delete(self::TASK_OWNERS_OPTION,'options');continue;}
            $updated=$wpdb->query($wpdb->prepare(
                'UPDATE '.$wpdb->options.' SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s',
                maybe_serialize($next),self::TASK_OWNERS_OPTION,maybe_serialize($records)
            ));
            wp_cache_delete(self::TASK_OWNERS_OPTION,'options');
            if(1===(int)$updated)return;
        }
    }

    private static function conversation_alias_scope_key( array $auth, string $lane_id ): string {
        $owner = self::owner_hash( $auth );
        if ( '' === $owner || '' === trim( $lane_id ) ) { return ''; }
        return hash_hmac( 'sha256', $owner . '|' . trim( $lane_id ), wp_salt( 'auth' ) . '|prstudio-conversation-alias-v1' );
    }

    private static function conversation_alias_candidates( array $records, int $limit = 10 ): array {
        $out = array();
        foreach ( array_slice( array_values( $records ), 0, max( 1, min( 20, $limit ) ) ) as $index => $record ) {
            if ( ! is_array( $record ) ) { continue; }
            $out[] = array(
                'alias' => 'P' . $index,
                'task_id' => (string) ( $record['task_id'] ?? '' ),
                'type' => (string) ( $record['type'] ?? '' ),
                'objective' => (string) ( $record['objective'] ?? '' ),
                'target' => (string) ( $record['target'] ?? '' ),
                'intent' => (string) ( $record['intent'] ?? '' ),
                'status' => (string) ( $record['status'] ?? '' ),
                'updated_at' => (int) ( $record['updated_at'] ?? 0 ),
            );
        }
        return $out;
    }

    /**
     * Resolve P0/P1... only inside the current execution lane. P0 is the most
     * recently observed task in that lane. When MCP-Session-Id is unavailable,
     * the OAuth fallback lane may contain more than one chat; in that case we
     * fail closed and return candidates instead of guessing which chat owns P0.
     */
    private static function resolve_conversation_aliases( array $args, array $auth, string $lane_id, string $bootstrap_scope ) {
        $objective = trim( (string) ( $args['objective'] ?? '' ) );
        $explicit_ref = trim( (string) ( $args['task_ref'] ?? $args['reference'] ?? '' ) );
        $haystack = trim( $explicit_ref . ' ' . $objective );
        if ( ! preg_match_all( '/\bP(\d{1,2})\b/i', $haystack, $matches ) || empty( $matches[1] ) ) { return $args; }
        $indexes = array_values( array_unique( array_map( 'intval', $matches[1] ) ) );
        if ( count( $indexes ) !== 1 ) {
            return new WP_Error( 'conversation_alias_ambiguous', 'Più riferimenti conversazionali sono presenti nello stesso comando.', array( 'status'=>409, 'retryable'=>false, 'aliases'=>array_map( static fn( $i ) => 'P' . $i, $indexes ) ) );
        }
        $scope_key = self::conversation_alias_scope_key( $auth, $lane_id );
        $all = get_option( self::CONVERSATION_ALIASES_OPTION, array() );
        $records = '' !== $scope_key && is_array( $all ) && is_array( $all[ $scope_key ]['records'] ?? null )
            ? array_values( $all[ $scope_key ]['records'] ) : array();
        usort( $records, static fn( $a, $b ): int => (int) ( $b['updated_at'] ?? 0 ) <=> (int) ( $a['updated_at'] ?? 0 ) );
        $candidates = self::conversation_alias_candidates( $records );
        if ( 'oauth_client_fallback' === $bootstrap_scope && count( $records ) > 1 ) {
            return new WP_Error(
                'conversation_alias_ambiguous',
                'P0 non può essere attribuito con sicurezza a una singola chat senza MCP-Session-Id o lane_handle.',
                array( 'status'=>409, 'retryable'=>false, 'reference'=>'P' . $indexes[0], 'candidates'=>$candidates, 'recovery'=>array( 'mode'=>'select_candidate_or_supply_lane_handle' ) )
            );
        }
        $index = $indexes[0];
        if ( ! isset( $records[ $index ] ) || ! is_array( $records[ $index ] ) ) {
            return new WP_Error(
                'conversation_alias_unresolved',
                'Il riferimento conversazionale non è presente nel registry della lane corrente.',
                array( 'status'=>404, 'retryable'=>false, 'reference'=>'P' . $index, 'candidates'=>$candidates )
            );
        }
        $record = $records[ $index ];
        $task_id = strtolower( trim( (string) ( $record['task_id'] ?? '' ) ) );
        if ( ! preg_match( '/^[a-f0-9-]{20,64}$/', $task_id ) ) {
            return new WP_Error( 'conversation_alias_corrupt', 'Il riferimento conversazionale punta a un task id non valido.', array( 'status'=>500, 'reference'=>'P' . $index ) );
        }
        $continuation = preg_match( '/\b(?:continua|continuare|riprendi|riprendere|prosegui|resume|continue|poll|checkpoint)\b/i', $objective ) === 1;
        $args['operation'] = $continuation ? 'continue' : 'status';
        $args['args'] = is_array( $args['args'] ?? null ) ? $args['args'] : array();
        if ( 'job' === (string) ( $record['type'] ?? '' ) ) {
            $args['entity'] = 'job';
            $args['args']['job_id'] = $task_id;
        } else {
            $args['entity'] = 'browser';
            $args['args']['task_id'] = $task_id;
        }
        unset( $args['task_ref'], $args['reference'] );
        return $args;
    }

    /** Persist a bounded, lane-scoped task alias registry using option CAS. */
    private static function remember_conversation_aliases( $value, array $auth, array $args, array $compiled, string $lane_id, string $bootstrap_scope ): array {
        $scope_key = self::conversation_alias_scope_key( $auth, $lane_id );
        if ( '' === $scope_key ) { return array(); }
        $refs = array();
        self::collect_task_refs( $value, $refs );
        if ( ! $refs ) { return array(); }
        $target = '';
        if ( is_array( $args['targets'] ?? null ) && isset( $args['targets'][0] ) && is_scalar( $args['targets'][0] ) ) { $target = (string) $args['targets'][0]; }
        elseif ( is_scalar( $args['target'] ?? null ) ) { $target = (string) $args['target']; }
        elseif ( is_scalar( $args['args']['path'] ?? null ) ) { $target = (string) $args['args']['path']; }
        $now = time();
        $new_records = array();
        foreach ( $refs as $task_id => $type ) {
            $status = '';
            if ( 'job' === $type && class_exists( 'PRSTUDIO_UC_Store' ) ) {
                $row = PRSTUDIO_UC_Store::get_job( $task_id ); $status = is_array( $row ) ? (string) ( $row['status'] ?? '' ) : '';
            } elseif ( 'browser_task' === $type && class_exists( 'PRSTUDIO_UC_Store' ) ) {
                $row = PRSTUDIO_UC_Store::get_task( $task_id ); $status = is_array( $row ) ? (string) ( $row['status'] ?? '' ) : '';
            }
            $new_records[] = array(
                'task_id'=>$task_id, 'type'=>$type,
                'objective'=>substr( sanitize_text_field( (string) ( $args['objective'] ?? '' ) ), 0, 500 ),
                'target'=>substr( sanitize_text_field( $target ), 0, 500 ),
                'intent'=>substr( sanitize_text_field( (string) ( $compiled['intent'] ?? '' ) ), 0, 240 ),
                'executor_lane'=>substr( sanitize_key( (string) ( $compiled['executor_lane'] ?? '' ) ), 0, 80 ),
                'status'=>substr( sanitize_key( $status ), 0, 64 ),
                'bootstrap_scope'=>$bootstrap_scope,
                'updated_at'=>$now,
            );
        }
        if ( ! $new_records ) { return array(); }
        global $wpdb;
        for ( $attempt = 0; $attempt < 5; $attempt++ ) {
            $stored = get_option( self::CONVERSATION_ALIASES_OPTION, null );
            $exists = is_array( $stored );
            $state = $exists ? $stored : array();
            foreach($state as $skey=>$srow){if(!is_array($srow)||(int)($srow['updated_at']??0)<$now-3600)unset($state[$skey]);}
            $records = is_array( $state[ $scope_key ]['records'] ?? null ) ? array_values( $state[ $scope_key ]['records'] ) : array();
            foreach ( array_reverse( $new_records ) as $record ) {
                $records = array_values( array_filter( $records, static fn( $old ) => ! is_array( $old ) || ! hash_equals( (string) ( $old['task_id'] ?? '' ), (string) $record['task_id'] ) ) );
                array_unshift( $records, $record );
            }
            usort( $records, static fn( $a, $b ): int => (int) ( $b['updated_at'] ?? 0 ) <=> (int) ( $a['updated_at'] ?? 0 ) );
            $state[ $scope_key ] = array( 'lane_id_hash'=>hash( 'sha256', $lane_id ), 'updated_at'=>$now, 'records'=>array_slice( $records, 0, 4 ) );
            uasort( $state, static fn( $a, $b ): int => (int) ( $b['updated_at'] ?? 0 ) <=> (int) ( $a['updated_at'] ?? 0 ) );
            $state = array_slice( $state, 0, 8, true );
            if ( ! $exists ) {
                if ( function_exists( 'add_option' ) && add_option( self::CONVERSATION_ALIASES_OPTION, $state, '', false ) ) { break; }
                if ( function_exists( 'wp_cache_delete' ) ) { wp_cache_delete( self::CONVERSATION_ALIASES_OPTION, 'options' ); }
                continue;
            }
            if ( isset( $wpdb ) && is_object( $wpdb ) && function_exists( 'maybe_serialize' ) ) {
                $updated = $wpdb->query( $wpdb->prepare(
                    'UPDATE ' . $wpdb->options . ' SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s',
                    maybe_serialize( $state ), self::CONVERSATION_ALIASES_OPTION, maybe_serialize( $stored )
                ) );
                if ( function_exists( 'wp_cache_delete' ) ) { wp_cache_delete( self::CONVERSATION_ALIASES_OPTION, 'options' ); }
                if ( 1 === (int) $updated ) { break; }
            } elseif ( function_exists( 'update_option' ) ) {
                update_option( self::CONVERSATION_ALIASES_OPTION, $state, false ); break;
            } else { break; }
        }
        $latest = get_option( self::CONVERSATION_ALIASES_OPTION, array() );
        $records = is_array( $latest[ $scope_key ]['records'] ?? null ) ? $latest[ $scope_key ]['records'] : $new_records;
        return self::conversation_alias_candidates( $records, 10 );
    }

    /** Return at most $max_bytes without ever cutting a valid UTF-8 sequence. */
    private static function utf8_byte_prefix( string $value, int $max_bytes ): string {
        if ( $max_bytes <= 0 || '' === $value ) { return ''; }
        if ( strlen( $value ) <= $max_bytes ) { return $value; }
        $prefix = substr( $value, 0, $max_bytes );
        // A prefix of valid UTF-8 can be invalid only at its final code point,
        // so this loop removes at most three continuation bytes. It deliberately
        // uses PCRE rather than mbstring because minimal PHP/WordPress runtimes
        // are required to serialize oversized MCP results safely too.
        while ( '' !== $prefix && 1 !== preg_match( '//u', $prefix ) ) {
            $prefix = substr( $prefix, 0, -1 );
        }
        return $prefix;
    }

    private static function clean_result( $value, array $auth = array(), bool $stored_readback = false, array $manual_schemas = array() ) {
        if ( class_exists( 'PRSTUDIO_UC_Memory' ) ) {
            // The authenticated reader returns a slice of a document already
            // redacted before storage. Redacting arbitrary JSON fragments
            // again can change their byte lengths and their checksum.
            $stored_page = $stored_readback && is_array($value)
                && true === ($value['result']['readback_only'] ?? false)
                ? ($value['result']['json_page'] ?? null) : null;
            if (is_string($stored_page)) unset($value['result']['json_page']);
            $value = PRSTUDIO_UC_Memory::redact( $value );
            if (is_string($stored_page)) $value['result']['json_page'] = $stored_page;
            if ($manual_schemas) $value = array_replace($value, $manual_schemas);
        }
        // Context-leakage gauge: invariant BLOCKING (The Model's Tell, arXiv
        // week 2026-08-13..19). Un segreto non può mai uscire in una risposta
        // MCP: se il gauge rileva fuga dopo la redazione, la risposta viene
        // sostituita da un errore tecnico `context_leak_blocked`.
        if ( is_array( $value ) && class_exists( 'PRSTUDIO_UC_Context_Leak_Gauge' ) ) {
            $verdict = PRSTUDIO_UC_Context_Leak_Gauge::blocking_verdict( $value, array( 'known_secrets' => self::known_secrets_for_gauge() ) );
            if ( ! empty( $verdict['blocked'] ) ) {
                return array(
                    'ok' => false,
                    'status' => 'error',
                    'result' => array( 'available' => false ),
                    'provider' => '',
                    'task_id' => '',
                    'job_id' => '',
                    'correlation_id' => '',
                    'error' => array(
                        'code' => 'context_leak_blocked',
                        'message' => 'Response redaction guard blocked a context leak.',
                        'retryable' => false,
                        'details' => array( 'findings' => $verdict['findings'] ),
                    ),
                );
            }
        }
        $json = wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        // File/document results carry their own paging contract. Applying the
        // generic summary budget here would silently mutilate content while
        // leaving bytes/complete/hash metadata untouched. WPAIB_Files::read_file
        // bounds normal pages to 96 KiB; this exemption also preserves legacy
        // or extension-provided file pages rather than lying about completeness.
        $is_document_payload = is_array( $value )
            && array_key_exists( 'content', $value )
            && isset( $value['path'], $value['bytes'] )
            && ( array_key_exists( 'complete', $value ) || array_key_exists( 'next_offset', $value ) );
        if ( ! $is_document_payload && false !== $json && strlen( $json ) > self::MAX_RESULT_CHARS ) {
            $owner=self::owner_hash($auth);
            if(''===$owner||strlen($json)>524288||!function_exists('set_transient'))return array('ok'=>false,'status'=>'degraded','terminal'=>true,'complete'=>false,'verified'=>false,'do_not_replay'=>true,'error'=>array('code'=>'result_readback_limit_exceeded','message'=>'Risultato oltre il budget leggibile: restringere la sorgente o usare le pagine native; non ripetere una mutazione.','retryable'=>false,'details'=>array('original_bytes'=>strlen($json),'max_buffer_bytes'=>524288)));
            $id='rb_'.bin2hex(random_bytes(16));$index_key='prstudio_readbacks_'.substr($owner,0,32);$index=get_transient($index_key);if(!is_array($index))$index=array();
            foreach($index as $old=>$expiry){if((int)$expiry<=time()){delete_transient('prstudio_readback_'.$old);unset($index[$old]);}}
            while(count($index)>=2){$old=array_key_first($index);delete_transient('prstudio_readback_'.$old);unset($index[$old]);}
            $row=array('owner'=>$owner,'json'=>$json,'sha256'=>hash('sha256',$json),'expires_at'=>time()+300);
            if(!set_transient('prstudio_readback_'.$id,$row,300))return array('ok'=>false,'status'=>'degraded','terminal'=>true,'complete'=>false,'verified'=>false,'do_not_replay'=>true,'error'=>array('code'=>'result_readback_store_failed','message'=>'Readback temporaneo non persistito. Non ripetere una mutazione.','retryable'=>false,'details'=>array()));
            $index[$id]=$row['expires_at'];set_transient($index_key,$index,300);
            return self::read_result_page(array('result_ref'=>$id),$auth);
        }
        return $value;
    }

    private static function is_result_readback_call(string $name, array $args): bool {
        return 'prstudio_command' === $name && 'result' === ($args['entity'] ?? '') && 'read' === ($args['operation'] ?? '');
    }

    /** Authenticated, byte-bounded readback of an already executed result. */
    private static function read_result_page(array $args,array $auth): array {
        $id=(string)($args['result_ref']??'');$owner=self::owner_hash($auth);
        $row=preg_match('/^rb_[a-f0-9]{32}$/',$id)&&function_exists('get_transient')?get_transient('prstudio_readback_'.$id):false;
        if(!is_array($row)||''===$owner||!hash_equals((string)$row['owner'],$owner)||(int)$row['expires_at']<=time())return array('ok'=>false,'status'=>'technical_error','terminal'=>true,'do_not_replay'=>true,'error'=>array('code'=>'result_readback_unavailable','message'=>'Readback scaduto, rimosso o non appartenente al chiamante. Non rieseguire una mutazione.','retryable'=>false,'details'=>array()));
        $source=(string)$row['json'];$offset=max(0,min(strlen($source),(int)($args['offset']??0)));
        if($offset>0&&$offset<strlen($source)&&(ord($source[$offset])&0xC0)===0x80)return array('ok'=>false,'status'=>'technical_error','terminal'=>true,'error'=>array('code'=>'readback_offset_invalid','message'=>'Usare next_offset: offset nel mezzo di un carattere UTF-8.','retryable'=>false,'details'=>array()));
        $page=self::utf8_byte_prefix(substr($source,$offset),max(1024,min(16384,(int)($args['length']??16384))));$next=$offset+strlen($page);$complete=$next>=strlen($source);
        $result=array('result_ref'=>$id,'encoding'=>'json_utf8','json_page'=>$page,'offset_unit'=>'utf8_bytes','offset'=>$offset,'total_bytes'=>strlen($source),'sha256'=>$row['sha256'],'complete'=>$complete,'has_more'=>!$complete,'next_offset'=>$complete?null:$next,'expires_at'=>$row['expires_at'],'readback_only'=>true,'do_not_replay'=>true);
        $response=array('ok'=>true,'status'=>$complete?'completed':'pending','terminal'=>$complete,'verified'=>false,'result'=>$result);
        if(!$complete)$response['next_action']=array('tool'=>'prstudio_command','arguments'=>array('objective'=>'Leggi la pagina successiva del risultato già eseguito','entity'=>'result','operation'=>'read','read_only'=>true,'args'=>array('result_ref'=>$id,'offset'=>$next)));
        return $response;
    }

    /**
     * Segreti noti del sistema per il gauge di context-leakage.
     *
     * In produzione: valori reali delle opzioni OAuth (prstudio_mcp_v5_tokens,
     * prstudio_mcp_v5_clients). La lista vive solo in memoria per la durata
     * del confronto e non viene mai serializzata nella risposta.
     *
     * @return array<int,string>
     */
    private static function known_secrets_for_gauge(): array {
        $secrets = array();
        if ( ! function_exists( 'get_option' ) ) { return $secrets; }
        $tokens = get_option( 'prstudio_mcp_v5_tokens', array() );
        if ( is_array( $tokens ) ) {
            foreach ( $tokens as $row ) {
                if ( ! is_array( $row ) ) { continue; }
                foreach ( array( 'access_token', 'refresh_token', 'id_token' ) as $key ) {
                    if ( isset( $row[ $key ] ) && is_string( $row[ $key ] ) ) { $secrets[] = $row[ $key ]; }
                }
            }
        }
        $clients = get_option( 'prstudio_mcp_v5_clients', array() );
        if ( is_array( $clients ) ) {
            foreach ( $clients as $row ) {
                if ( is_array( $row ) && isset( $row['client_secret'] ) && is_string( $row['client_secret'] ) ) { $secrets[] = $row['client_secret']; }
            }
        }
        return array_values( array_unique( $secrets ) );
    }
    private static function strip_snapshot_inline_images( &$value ): void {
        if ( ! is_array( $value ) ) { return; }
        if ( isset( $value['dataUrl'] ) && is_string( $value['dataUrl'] ) && str_starts_with( $value['dataUrl'], 'data:image/' ) ) {
            unset( $value['dataUrl'] );
            $value['inlineImageOmitted'] = true;
        }
        foreach ( $value as &$child ) {
            if ( ! is_array( $child ) ) { continue; }
            self::strip_snapshot_inline_images( $child );
        }
        unset( $child );
    }
    private static function find_visual_receipt( $value, int $depth = 0 ): array {
        if (!is_array($value) || $depth>12) return array();
        foreach (array('artifact','screenshot','media_image') as $key) {
            $entry=$value[$key]??null;
            if (is_array($entry) && (!empty($entry['artifact_id']) || isset($entry['attachment_id'])
                || (isset($entry['filename'],$entry['sha256']) && preg_match('/\.(?:png|jpe?g|webp)$/i',(string)$entry['filename']))
                || (isset($entry['width'],$entry['height']) && (isset($entry['persisted']) || isset($entry['delivery']))))) return $entry;
        }
        foreach (array('result','partial','payload','observation','data','results','steps','last_result','checkpoint') as $key) {
            $child=$value[$key]??null;
            if (!is_array($child)) continue;
            foreach (array_is_list($child)?array_slice($child,0,20):array($child) as $row) {
                $match=self::find_visual_receipt($row,$depth+1);
                if ($match) return $match;
            }
        }
        return array();
    }
    private static function result_object( $value ) {
        if ( is_array( $value ) ) {
            return self::is_list( $value ) ? array( 'items'=>$value ) : $value;
        }
        if ( is_object( $value ) ) { return $value; }
        return array( 'value'=>$value );
    }
    private static function envelope_from_value( $value, string $correlation_id = '' ): array {
        $result = self::result_object( $value );
        $source = is_array( $result ) ? $result : array();
        $status = isset( $source['status'] ) && is_scalar( $source['status'] ) ? (string) $source['status'] : 'completed';
        $provider = '';
        foreach ( array( 'provider', 'provider_used', 'source' ) as $key ) {
            if ( isset( $source[$key] ) && is_scalar( $source[$key] ) ) { $provider=(string)$source[$key]; break; }
        }
        $envelope = array(
            'ok'=>!array_key_exists('ok',$source)||false!==$source['ok'],
            'status'=>$status,
            'result'=>$result,
            'provider'=>$provider,
            'task_id'=>isset($source['task_id'])&&is_scalar($source['task_id'])?(string)$source['task_id']:'',
            'job_id'=>isset($source['job_id'])&&is_scalar($source['job_id'])?(string)$source['job_id']:'',
            'correlation_id'=>$correlation_id,
        );
        // Turn-contract fields are lifted to the top of the envelope. Buried one
        // level down inside `result` they were easy for a client to overlook,
        // and the whole point of the contract is that the caller cannot miss
        // whether this is finished and, if not, exactly what to call next.
        foreach ( array( 'terminal', 'poll_after_ms', 'not_before', 'poll_policy', 'deadline_gmt', 'deadline_enforced', 'deadline_exceeded_observed', 'next_action', 'attempt', 'evidence', 'human_action' ) as $key ) {
            if ( isset( $source[$key] ) ) { $envelope[$key] = $source[$key]; }
        }
        if ( ! isset( $envelope['terminal'] ) && class_exists( 'PRSTUDIO_UC_Turn' ) ) {
            $envelope['terminal'] = PRSTUDIO_UC_Turn::is_terminal( $status );
        }
        if ( isset( $source['error'] ) && is_array( $source['error'] ) && ! empty( $source['error'] ) ) {
            $envelope['ok'] = false;
            $source_error = $source['error'];
            $envelope['error'] = array(
                'code'=>(string) ( $source_error['code'] ?? 'executor_reported_error' ),
                'message'=>(string) ( $source_error['message'] ?? 'Executor reported an error.' ),
                'retryable'=>(bool) ( $source_error['retryable'] ?? false ),
                'details'=>self::result_object( array_diff_key( $source_error, array_flip( array( 'code', 'message', 'retryable' ) ) ) ),
            );
        }
        return PRSTUDIO_UC_Outcome::normalize($envelope);
    }
    /** Evidence owner is derived at upload from the assigned server-side task, never from browser input. */
    private static function browser_evidence_owned(array $meta,array $auth,string $expected_task=''):bool {
        $task_id=(string)($meta['task_id']??'');$owner=self::owner_hash($auth);
        if(''===$task_id||''===$owner||($expected_task!==''&&$task_id!==$expected_task))return false;
        $stored=(string)($meta['owner_hash']??'');
        if($stored!=='')return hash_equals($stored,$owner);
        $task=self::browser_task_for_auth($task_id,$auth);
        return $task&&!empty($task['device_uuid'])&&hash_equals((string)$task['device_uuid'],(string)($meta['device_uuid']??''));
    }
    private static function find_browser_evidence_receipts($value,int $depth=0):array {
        if(!is_array($value)||$depth>12)return array();
        $out=array();
        foreach(array('recordingArtifact','traceArtifact','pdfArtifact') as $key){
            $r=$value[$key]??null;
            if(is_array($r)&&true===($r['verified']??false)&&true===($r['persisted']??false)&&preg_match('/^[a-f0-9]{32}$/D',(string)($r['artifact_id']??'')))$out[(string)$r['artifact_id']]=$r;
        }
        foreach(array('result','partial','payload','observation','data','results','steps','last_result','checkpoint') as $key){
            $child=$value[$key]??null;if(!is_array($child))continue;
            foreach(array_is_list($child)?array_slice($child,0,20):array($child) as $row){$out+=self::find_browser_evidence_receipts($row,$depth+1);if(count($out)>=4)return array_slice($out,0,4,true);}
        }
        return $out;
    }

    private static function tool_success( $value, string $tool_name = '', string $correlation_id = '', array $auth = array(), array $request_args = array() ): array {
        $receipt=array();$evidence_receipts=array();
        if (in_array($tool_name,array('browser_screenshot','browser_screenshot_element','browser_snapshot','browser_observation_bundle','browser_pdf','prstudio_command','prstudio_job','prstudio_job_get','prstudio_recover'),true)) {
            $receipt=self::find_visual_receipt($value);
            $evidence_receipts=self::find_browser_evidence_receipts($value);
        }
        if ( 'browser_snapshot' === $tool_name ) {
            self::strip_snapshot_inline_images( $value );
        }
        $manual_schemas = array();
        if ('prstudio_tool_manual' === $tool_name && !empty($value['found'])) {
            // These are static server descriptors. Sensitive property names in
            // the schema describe the input contract and are not user data.
            $known = self::tool_manual($request_args);
            if ($value === $known) {
                $manual_schemas = array_intersect_key($known, array('input_schema'=>true, 'output_schema'=>true));
            }
        }
        $value = self::clean_result( $value, $auth, self::is_result_readback_call($tool_name, $request_args), $manual_schemas );
        $structured = self::envelope_from_value( $value, $correlation_id );
        $structured=PRSTUDIO_UC_Outcome::normalize($structured);
        $image=null;
        if ($receipt && ($structured['error']['code']??'')!=='context_leak_blocked' && empty($structured['effect']['simulation']) && class_exists('PRSTUDIO_UC_Artifacts')) {
            if ('prstudio_command'===$tool_name && 'media.image.read'===($request_args['operation']??'') && empty($request_args['commands']) && isset($receipt['attachment_id'])) {
                $image=PRSTUDIO_UC_Artifacts::read_attachment_image((int)$receipt['attachment_id'],(string)$receipt['variant']);
            } elseif (!empty($receipt['artifact_id'])) {
                $expected_task=(string)($request_args['task_id']??$request_args['args']['task_id']??'');
                if ($expected_task==='') $expected_task=(string)($structured['task_id']??'');
                $image=PRSTUDIO_UC_Artifacts::read_for_mcp((string)$receipt['artifact_id'],8388608,static function(array $meta)use($auth,$expected_task):bool {
                    $task_id=(string)($meta['task_id']??'');
                    if ($expected_task!=='' && $task_id!==$expected_task) return false;
                    $task=$task_id!==''?self::browser_task_for_auth($task_id,$auth):null;
                    return $task && !empty($task['device_uuid']) && hash_equals((string)$task['device_uuid'],(string)($meta['device_uuid']??''));
                });
            } elseif (!empty($receipt['filename']) && self::owner_hash($auth)!=='' && class_exists('PRSTUDIO_Browser_Runtime')) {
                $image=PRSTUDIO_Browser_Runtime::instance()->read_image_artifact($receipt);
            }
            $available=is_array($image) && isset($image['raw']) && (int)($receipt['bytes']??0)===$image['bytes']
                && hash_equals((string)($receipt['sha256']??''),$image['sha256']);
            $structured['image_delivery']=array('available'=>$available,'status'=>$available?'mcp_image_block':'unavailable',
                'mime_type'=>$available?$image['mime_type']:($receipt['mime_type']??null),'width'=>$available?$image['width']:($receipt['width']??null),'height'=>$available?$image['height']:($receipt['height']??null),
                'bytes'=>$receipt['bytes']??null,'sha256'=>$receipt['sha256']??null);
            if (!$available) {
                $structured['image_delivery']['reason']=is_wp_error($image)?$image->get_error_code():(string)($receipt['persistence']['code']??'image_receipt_mismatch');
                $image=null;
            }
        }
        $links=array();
        if($evidence_receipts&&($structured['error']['code']??'')!=='context_leak_blocked'&&empty($structured['effect']['simulation'])&&class_exists('PRSTUDIO_UC_Artifacts')){
            $expected_task=(string)($request_args['task_id']??$request_args['args']['task_id']??'');
            if($expected_task==='')$expected_task=(string)($structured['task_id']??'');
            foreach($evidence_receipts as $artifact_id=>$r){
                $evidence=PRSTUDIO_UC_Artifacts::read_browser_evidence($artifact_id,static fn(array $meta):bool=>self::browser_evidence_owned($meta,$auth,$expected_task));
                $available=is_array($evidence)&&$evidence['mime_type']===($r['mime_type']??null)&&$evidence['bytes']===(int)($r['bytes']??0)&&hash_equals($evidence['sha256'],(string)($r['sha256']??''));
                $delivery=array('artifact_id'=>$artifact_id,'available'=>$available,'status'=>$available?'mcp_authenticated_resource':'unavailable');
                if($available){
                    $uri='rpsuite://browser-evidence/'.$artifact_id;
                    $delivery+=array('uri'=>$uri,'mime_type'=>$evidence['mime_type'],'bytes'=>$evidence['bytes'],'sha256'=>$evidence['sha256']);
                    $links[]=array('type'=>'resource_link','uri'=>$uri,'name'=>'RpSuite browser evidence','mimeType'=>$evidence['mime_type'],'size'=>$evidence['bytes']);
                }
                $structured['browser_evidence_delivery'][]=$delivery;
            }
        }
        $text = wp_json_encode( $structured, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        $content = array( array( 'type'=>'text', 'text'=>false === $text ? '{"ok":true,"status":"completed","result":{}}' : $text ) );
        if ($image) $content[]=array('type'=>'image','data'=>base64_encode($image['raw']),'mimeType'=>$image['mime_type']);
        if('2025-03-26'!==self::$response_protocol)foreach($links as $link)$content[]=$link;
        return array( 'content'=>$content, 'structuredContent'=>$structured, 'isError'=>PRSTUDIO_UC_Outcome::is_mcp_error($structured) );
    }
    /**
     * Last-resort result for exceptions raised after dispatch, including
     * redaction, turn normalization, artifact extraction and JSON encoding.
     * This path intentionally avoids clean_result()/tool_error(): either may be
     * the component that threw, and invoking it again would recreate the crash.
     */
    private static function tool_exception( Throwable $error, string $correlation_id = '' ): array {
        $structured = array(
            'ok'=>false,
            'status'=>'technical_error',
            'result'=>array('available'=>false),
            'provider'=>'',
            'task_id'=>'',
            'job_id'=>'',
            'correlation_id'=>$correlation_id,
            'terminal'=>true,
            'error'=>array(
                'code'=>'prstudio_tool_exception',
                'message'=>'Tool execution or response processing failed safely.',
                'retryable'=>false,
                'details'=>array('exception_class'=>get_class($error)),
            ),
        );
        $structured=PRSTUDIO_UC_Outcome::normalize($structured);
        $text = wp_json_encode( $structured, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        if ( false === $text ) {
            $text = '{"ok":false,"status":"technical_error","result":{"available":false},"provider":"","task_id":"","job_id":"","correlation_id":"","terminal":true,"error":{"code":"prstudio_tool_exception","message":"Tool execution or response processing failed safely.","retryable":false,"details":{}}}';
        }
        return array(
            'content'=>array(array('type'=>'text','text'=>$text)),
            'structuredContent'=>$structured,
            'isError'=>true,
        );
    }
    private static function tool_error( WP_Error $error, string $correlation_id = '' ): array {
        $data = (array) $error->get_error_data();
        $code = (string) $error->get_error_code();
        $status_code = (int) ( $data['status'] ?? 0 );
        $failure_class = sanitize_key( (string) ( $data['failure_class'] ?? '' ) );
        if ( '' === $failure_class ) {
            if ( 401 === $status_code || preg_match('/(?:auth|credential|oauth|unauthorized)/', $code) ) {
                $failure_class = 'authentication_failure';
            } elseif ( 403 === $status_code || false !== strpos( $code, 'permission' ) || false !== strpos( $code, 'forbidden' ) ) {
                $failure_class = 'permission_failure';
            } elseif ( 400 === $status_code && preg_match('/(?:invalid_arguments|schema|_required$|_invalid$|argument|input)/', $code) ) {
                $failure_class = 'schema_failure';
            } elseif ( false !== strpos( $code, 'unsupported' ) || false !== strpos( $code, 'not_supported' ) ) {
                $failure_class = 'unsupported_capability';
            } elseif ( 404 === $status_code || false !== strpos( $code, 'not_found' ) ) {
                $failure_class = 'not_found';
            } elseif ( 409 === $status_code || false !== strpos( $code, 'conflict' ) || false !== strpos( $code, 'precondition' ) || false !== strpos( $code, 'ambiguous' ) ) {
                $failure_class = 'precondition_or_semantic_failure';
            } elseif ( 502 === $status_code && false !== strpos( $code, 'not_executed' ) ) {
                $failure_class = 'executor_no_effect';
            } elseif ( 502 === $status_code && ( false !== strpos( $code, 'transport' ) || false !== strpos( $code, 'network' ) ) ) {
                $failure_class = 'upstream_transport';
            } elseif ( 502 === $status_code && false !== strpos( $code, 'provider' ) ) {
                $failure_class = 'upstream_provider';
            } elseif ( 502 === $status_code ) {
                $failure_class = 'upstream_bad_gateway';
            } elseif ( 503 === $status_code || preg_match('/(?:unavailable|missing|not_reachable|disconnected|offline)$/', $code) ) {
                $failure_class = 'unavailable';
            } elseif ( $status_code >= 500 ) {
                $failure_class = 'internal_error';
            } elseif ( $status_code >= 400 ) {
                $failure_class = 'semantic_failure';
            } else {
                $failure_class = 'execution_error';
            }
        }
        if ( $status_code > 0 ) { $data['http_status'] = $status_code; }
        $data['failure_class'] = $failure_class;
        if ( ! array_key_exists( 'retryable', $data ) ) {
            $data['retryable'] = in_array( $status_code, array( 408, 429, 502, 503, 504 ), true );
        }
        if ( ! array_key_exists( 'user_action_required', $data ) ) {
            $data['user_action_required'] = in_array( $failure_class, array( 'authentication_failure', 'permission_failure', 'schema_failure', 'not_found', 'precondition_or_semantic_failure', 'unsupported_capability' ), true );
        }
        if ( 'unavailable' === $failure_class ) {
            $data['execution_owner'] = $data['execution_owner'] ?? 'rpsuite';
            $data['external_connector_fallback_allowed'] = false;
            $data['recovery'] = $data['recovery'] ?? 'retry_same_objective_via_prstudio_command_after_rpsuite_reconnect';
            $data['preserve_provider'] = true;
        }
        $structured = array(
            'ok'=>false,
            'status'=>'error',
            'result'=>array('available'=>false),
            'provider'=>'',
            'task_id'=>'',
            'job_id'=>'',
            'correlation_id'=>$correlation_id,
            'error'=>array(
                'code'=>$code,
                'message'=>(string)$error->get_error_message(),
                'retryable'=>(bool)$data['retryable'],
                'details'=>self::result_object( $data ),
            ),
        );
        if($code==='invalid_arguments'){$structured['error']['details']['executed']=false;$structured['error']['details']['mutated']=false;$structured['error']['details']['committed']=false;}
        if ($code === 'prstudio_browser_executor_ambiguous') {
            $structured['next_action'] = array( 'tool'=>'prstudio_command', 'arguments'=>array(
                'domain'=>'browser', 'entity'=>'browser', 'operation'=>'browser_status', 'operation_kind'=>'tool',
                'read_only'=>true, 'args'=>array( 'limit'=>10 ),
            ) );
            $structured['terminal'] = true;
            $structured['error']['details']['executed'] = $structured['error']['details']['mutated'] = $structured['error']['details']['committed'] = false;
        }
        if ($code==='prstudio_media_image_size' && ($data['variant']??null)==='original' && !empty($data['attachment_id'])) {
            $structured['next_action']=array('tool'=>'prstudio_command','arguments'=>array('operation'=>'media.image.read','read_only'=>true,
                'args'=>array('attachment_id'=>$data['attachment_id'],'variant'=>'preview')));
        }
        if ($code === 'prstudio_active_work_requires_verification' && !empty($data['work_id'])) {
            $structured['work_id'] = (string) $data['work_id'];
            $structured['next_action'] = array('tool'=>'prstudio_recover','arguments'=>array(
                'operation'=>'work_status','work_id'=>$structured['work_id'],'read_only'=>true,
            ));
            $structured['terminal'] = true;
            $structured['error']['details']['executed'] = $structured['error']['details']['mutated'] = $structured['error']['details']['committed'] = false;
        }
        $structured = self::clean_result( $structured );
        $structured=PRSTUDIO_UC_Outcome::normalize($structured);
        return array( 'content'=>array( array( 'type'=>'text', 'text'=>wp_json_encode( $structured, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE ) ) ), 'structuredContent'=>$structured, 'isError'=>true );
    }

    private static function obj( array $properties=array(), array $required=array(), bool $additional=false ): array {
        $schema=array('type'=>'object','properties'=>empty($properties)?new stdClass():$properties,'additionalProperties'=>$additional);
        if($required)$schema['required']=$required; return $schema;
    }
    private static function str( string $description='', array $extra=array() ): array { return array_merge(array('type'=>'string','description'=>$description),$extra); }
    private static function integer( string $description='', int $min=0, ?int $max=null ): array { $s=array('type'=>'integer','description'=>$description,'minimum'=>$min); if(null!==$max)$s['maximum']=$max; return $s; }
    private static function bool( string $description='' ): array { return array('type'=>'boolean','description'=>$description); }
    /** Fractional values -- animation seconds are 0.6, not 1. */
    private static function number( string $description='', ?float $min=null, ?float $max=null ): array { $s=array('type'=>'number','description'=>$description); if(null!==$min)$s['minimum']=$min; if(null!==$max)$s['maximum']=$max; return $s; }
    private static function any_object( string $description='' ): array { return array('type'=>'object','description'=>$description,'properties'=>new stdClass(),'additionalProperties'=>true); }
    private static function output_schema( ?array $result_schema = null ): array {
        if ( null === $result_schema ) {
            $result_schema = self::any_object('Structured tool result. Tool-specific fields are preserved inside this object.');
        } else {
            // MCP error results carry the same structured envelope. Their
            // `result` is deliberately minimal, while `error` holds the stable
            // failure contract; include that branch so error structuredContent
            // is just as schema-valid as a successful tool-specific response.
            $result_schema = array( 'anyOf'=>array(
                $result_schema,
                self::obj(array('available'=>self::bool('False when the tool did not produce a result.')),array('available'),false),
            ) );
        }
        return self::obj(array(
            'ok'=>array('type'=>'boolean'),
            'status'=>self::str('Execution status.'),
            'result'=>self::any_object('Legacy nested result retained for compatibility; read canonical data for the payload.'),
            'provider'=>self::str('Provider/source when applicable.'),
            'task_id'=>self::str('Browser task ID when applicable.'),
            'job_id'=>self::str('Active execution job ID when applicable.'),
            'correlation_id'=>self::str('Opaque request correlation ID; never a client secret.'),
            'terminal'=>self::bool('Whether this result is terminal.'),
            'poll_after_ms'=>self::integer('Minimum delay before the documented next action.',0),
            'deadline_gmt'=>self::str('Observational continuation horizon in ISO-8601 form; elapsed time alone never terminalizes valid work.'),
            'deadline_enforced'=>self::bool('Always false for RpSuite application continuations; deadline_gmt is telemetry only.'),
            'deadline_exceeded_observed'=>self::bool('Whether the observational horizon has elapsed while durable work remains valid.'),
            // Kept deliberately compact because this envelope is repeated in
            // every direct descriptor on tools/list. The shape remains exact:
            // both keys are required and no third continuation key is allowed.
            'next_action'=>self::obj(array(
                'tool'=>array('type'=>'string'),
                // JSON Schema already defaults additionalProperties to true.
                'arguments'=>array('type'=>'object'),
                'instruction'=>self::str(), 'target'=>self::any_object(), 'prior_operation'=>self::str(),
            ),array('tool','arguments'),false),
            'schema_version'=>self::str('Canonical public outcome schema.'),
            'resolved_operation'=>self::str('Exact resolved operation.'),
            'executor'=>self::str('Selected executor lane.'),
            'target'=>self::any_object('Exact object IDs and browser tab.'),
            'effect'=>self::any_object('Executed, mutated and committed are boolean or null when unknown.'),
            'verified'=>array('type'=>array('boolean','null')),
            'verification'=>self::any_object('Verification status and independent evidence.'),
            'phase'=>self::str('Observed lifecycle phase; cancellation does not imply rollback.'),
            'data'=>new stdClass(),
            'trace'=>self::any_object('Original correlation, route, executor, job and task.'),
            'do_not_repeat_mutation'=>self::bool(),
            'readback_required_before_retry'=>self::bool(),
            'attempt'=>self::integer('Current execution attempt.',0),
            'evidence'=>new stdClass(),
            'human_action'=>new stdClass(),
            'error'=>self::obj(array(
                'code'=>self::str('Stable error code.'),
                'message'=>self::str('Safe error message.'),
                'retryable'=>self::bool('Whether retry is safe.'),
                'details'=>self::any_object('Redacted structured error details.'),
            ),array('code','message','retryable','details'),false),
            'not_before'=>array('type'=>'integer','minimum'=>0),
            'deduplicated'=>array('type'=>'boolean'),
            'site_calls'=>array('type'=>'integer','minimum'=>0),
            'effect_id'=>array('type'=>'string'),
            'work_id'=>array('type'=>'string'),
            'image_delivery'=>array('type'=>'object','additionalProperties'=>true),
            'poll_policy'=>new stdClass(),
            'browser_evidence_delivery'=>array('type'=>'array','maxItems'=>4,'items'=>self::obj(array(
                'artifact_id'=>array('type'=>'string','pattern'=>'^[a-f0-9]{32}$'),
                'available'=>array('type'=>'boolean'),
                'status'=>array('type'=>'string','enum'=>array('mcp_authenticated_resource','unavailable')),
                'uri'=>array('type'=>'string'), 'mime_type'=>array('type'=>'string'),
                'bytes'=>array('type'=>'integer','minimum'=>0),
                'sha256'=>array('type'=>'string','pattern'=>'^[a-f0-9]{64}$'),
            ),array('artifact_id','available','status'),false)),
            'compatibility_tool'=>array('type'=>'boolean'),
        ),array('ok','status','result','provider','task_id','job_id','correlation_id','schema_version','resolved_operation','executor','target','effect','verified','verification','phase','data','trace'),false);
    }
    private static function annotations(bool $read=true,bool $destructive=false,bool $idempotent=true,bool $open_world=false): array { return array('readOnlyHint'=>$read,'destructiveHint'=>$destructive,'idempotentHint'=>$idempotent,'openWorldHint'=>$open_world); }
    private static function requires_lane(string $name,array $annotations): bool {
        // A lane coordinates live/browser concurrency; it is not a prerequisite
        // for a deterministic WordPress/DB/filesystem mutation. This removes an
        // otherwise mandatory extra MCP round-trip from the universal fast path.
        return ('prstudio_context_open' !== $name) && (
            (str_starts_with($name,'browser_') && 'browser_status' !== $name)
            || str_starts_with($name,'gsc_')
            || 'local_studio' === $name
        );
    }
    /**
     * Full guidance text per tool, kept out of tools/list.
     *
     * The 15.x catalogue shipped every word of operating guidance inside the
     * tool listing. With 111 tools that made the listing large enough that
     * ChatGPT truncated or summarised it, which is precisely why the connector
     * "did not know its own functions". Nothing is lost here: the complete
     * original text is retained and returned on demand by prstudio_tool_manual.
     */
    private static array $manual = array();

    /** Count Unicode code points without making mbstring a runtime dependency. */
    private static function utf8_length(string $value): int {
        if ('' === $value) { return 0; }
        $count = preg_match_all('/./us', $value, $matches);
        // Invalid legacy byte strings must remain processable as well. The byte
        // count can overestimate their visual length, but it cannot crash the
        // MCP handshake or let an oversized descriptor through.
        return false === $count ? strlen($value) : $count;
    }

    /** Return a Unicode-safe prefix, with a conservative byte fallback. */
    private static function utf8_prefix(string $value, int $length): string {
        if ($length <= 0 || '' === $value) { return ''; }
        $matched = preg_match_all('/./us', $value, $characters);
        if (false === $matched) { return substr($value, 0, $length); }
        return implode('', array_slice($characters[0], 0, $length));
    }

    /** Compact one-line description for the listing; the rest goes to the manual. */
    private static function compact_description(string $description): string {
        $description = trim(preg_replace('/\s+/', ' ', $description));
        if ('' === $description) { return ''; }
        // Keep whole sentences up to the cap, not just the first one.
        //
        // The rule used to stop at the first sentence, and the descriptions in
        // this file are written with the subject in sentence one and the
        // guidance in sentence two. So the model was shown "Capture verified
        // visual evidence." and never "Storage is preflighted, oversized
        // full-page captures are bounded instead of retried in loops"; it was
        // shown "Read an active RpSuite execution job to completion." and never "Pass
        // wait_seconds to have the server hold the request". The advice was
        // being written and then discarded, and every tool looked equally
        // uninformative from where the model sits.
        //
        // The 180-character cap is unchanged. What changed is that the budget
        // is now spent rather than abandoned after the first full stop.
        if (self::utf8_length($description) <= 180) { return $description; }
        if (preg_match_all('/.*?[.!?](?:\s|$)/u', $description, $sentences)) {
            $kept = '';
            foreach ($sentences[0] as $sentence) {
                $candidate = $kept . $sentence;
                if (self::utf8_length(rtrim($candidate)) > 180) { break; }
                $kept = $candidate;
            }
            $kept = trim($kept);
            if (self::utf8_length($kept) >= 20) { return $kept; }
        }
        // Reserve one code point for the terminal full stop so the documented
        // 180-character ceiling is true for the serialized descriptor too.
        $cut = self::utf8_prefix($description, 179);
        $space = strrpos($cut, ' ');
        $word_prefix = false !== $space ? substr($cut, 0, $space) : '';
        return rtrim(false !== $space && self::utf8_length($word_prefix) > 60 ? $word_prefix : $cut, " ,;:") . '.';
    }

    private static function tool(string $name,string $title,string $description,array $input,array $annotations,?array $result_schema=null): array {
        if ('prstudio_command'===$name) {
            // Some MCP hosts project anyOf into a union and retain only the
            // branch properties. Each branch must therefore be a complete
            // object, including shared arguments and the nested-command type.
            // Explicit object types also make runtime required checks apply.
            $shared=$input;
            unset($shared['anyOf']);
            $input['anyOf']=array();
            foreach(array('operation','intent','goal','commands') as $selector){
                $branch=$shared;
                $branch['type']='object';
                $branch['required']=array($selector);
                $constraint='commands'===$selector?array('minItems'=>1):array('minLength'=>1);
                $branch['properties'][$selector]=array_merge($shared['properties'][$selector],$constraint);
                $input['anyOf'][]=$branch;
            }
        }

        if ( class_exists( 'PRSTUDIO_UC_Public_Tool_Contracts' ) ) {
            [ $description, $input, $annotations ] = PRSTUDIO_UC_Public_Tool_Contracts::refine( $name, $description, $input, $annotations );
        }
        $requires_lane = self::requires_lane($name,$annotations);
        if ($requires_lane && isset($input['properties']) && (is_array($input['properties']) || is_object($input['properties']))) {
            if(is_object($input['properties']))$input['properties']=(array)$input['properties'];
            // One optional handle, short description, no anyOf branch.
            // lane_token stays fully accepted at call time for backward
            // compatibility (see COMPAT_ARGS in validate_basic) but is no
            // longer advertised: it is internal and redacted by contract, and
            // publishing it in ~85 schemas cost ~25 KB of the listing to
            // describe something callers are told not to use.
            unset($input['properties']['lane_token']);
            $handle_schema=is_array($input['properties']['lane_handle']??null)?$input['properties']['lane_handle']:array();
            $input['properties']['lane_handle']=array_merge($handle_schema,self::str('Optional OAuth-bound lane handle; omit it so the server creates or reuses the execution lane automatically.'));
            $required=is_array($input['required']??null)?$input['required']:array();
            $input['required']=array_values(array_diff($required,array('lane_handle','lane_token')));
            if(!$input['required'])unset($input['required']);
        }
        foreach ( array( 'readOnlyHint', 'destructiveHint', 'idempotentHint', 'openWorldHint' ) as $hint ) {
            $annotations[ $hint ] = (bool) ( $annotations[ $hint ] ?? false );
        }
        $output_schema = self::output_schema( $result_schema );
        $scopes = ! empty( $annotations['readOnlyHint'] )
            ? array( 'prstudio.read' )
            : array( 'prstudio.read', 'prstudio.write' );
        $security = array( array( 'type'=>'oauth2', 'scopes'=>$scopes ) );
        self::$manual[$name]=array('title'=>$title,'guidance'=>trim($description));
        $tool=array(
            'name'=>$name,
            'title'=>$title,
            'description'=>self::compact_description($description),
            'inputSchema'=>$input,
            'outputSchema'=>$output_schema,
            'securitySchemes'=>$security,
            'annotations'=>$annotations,
            '_meta'=>array( 'securitySchemes'=>$security, 'ui'=>array( 'visibility'=>array( 'model', 'app' ) ) ),
        );
        return $tool;
    }

    /** Full operating guidance for one tool, or the index when no name is given. */
    public static function tool_manual(array $args): array {
        self::tools();
        $name=sanitize_key((string)($args['tool']??''));
        if(''===$name){
            $index=array();
            foreach(self::$manual as $tool_name=>$entry){$index[$tool_name]=(string)$entry['title'];}
            return array(
                'tools'=>$index,
                'count'=>count($index),
                'usage'=>'Call prstudio_tool_manual with tool="<name>" for the complete guidance, argument notes and safety annotations for that tool.',
            );
        }
        if(!isset(self::$manual[$name])){
            $known=array_keys(self::$manual);
            $near=array_values(array_filter($known,static fn(string $candidate):bool=>str_contains($candidate,$name)||str_contains($name,$candidate)));
            return array('found'=>false,'tool'=>$name,'did_you_mean'=>array_slice($near,0,8));
        }
        $entry=self::$manual[$name];
        $definition=self::$tools_by_name[$name];
        $direct = in_array($name,self::SURFACE_ESSENTIAL,true);
        $replacement = array('prstudio_introspect'=>'prstudio_capability_search','prstudio_submit'=>'prstudio_command')[$name] ?? null;
        $manual = array(
            'found'=>true,
            'tool'=>$name,
            'public_entry'=>$direct ? $name : ($replacement ?? 'prstudio_command'),
            'direct_public_tool'=>$direct,
            'title'=>(string)$entry['title'],
            'guidance'=>(string)$entry['guidance'],
            'annotations'=>$definition['annotations'],
            'input_schema'=>$definition['inputSchema'],
            'output_schema'=>$definition['outputSchema'],
        );
        if ($replacement !== null) {
            $manual['guidance'] = 'Legacy compatibility tool. Read the contract of ' . $replacement . ' for the supported public call.';
        } elseif (!$direct) {
            $manual['command_binding'] = array('operation'=>$name,'operation_kind'=>'tool','parameter_location'=>'args');
        }
        return $manual;
    }

    /** Memoized listing + name index. Rebuilding 116 schemas per call was pure latency. */
    private static ?array $tools_cache = null;
    private static ?array $tools_by_name = null;

    public static function tools(): array {
        if (null !== self::$tools_cache) { return self::$tools_cache; }
        self::$tools_cache = self::build_tools();
        self::$tools_by_name = array();
        foreach (self::$tools_cache as $tool) { self::$tools_by_name[$tool['name']] = $tool; }
        return self::$tools_cache;
    }

    private static function capability_annotations_schema(): array {
        return self::obj(array(
            'readOnlyHint'=>self::bool('True only when the capability cannot create, update, delete or send data.'),
            'destructiveHint'=>self::bool('Whether the capability may delete or overwrite user data.'),
            'idempotentHint'=>self::bool('Whether identical repeated calls have no additional effect.'),
            'openWorldHint'=>self::bool('Whether the capability may reach outside the current account.'),
        ),array('readOnlyHint','destructiveHint','idempotentHint','openWorldHint'),false);
    }

    private static function capability_catalog_result_schema(): array {
        $item = self::obj(array(
            'name'=>self::str('Canonical capability ID.'),
            'title'=>self::str('Human-readable capability title.'),
            'description'=>self::str('What the capability does and when to use it.'),
            'domain'=>self::str('Capability domain.'),
            'version'=>self::str('Capability contract version.'),
            'annotations'=>self::capability_annotations_schema(),
            'risk_level'=>self::str('Runtime risk classification.'),
            'executor'=>self::str('Bound server-side executor.'),
            'inputSchema'=>self::any_object('Exact capability input JSON Schema when requested.'),
            'outputSchema'=>self::any_object('Exact capability output JSON Schema when requested.'),
        ),array('name','title','description','domain','version','annotations','risk_level','executor'),false);
        return self::obj(array(
            'items'=>array('type'=>'array','items'=>$item),
            'page'=>self::obj(array(
                'offset'=>self::integer('Zero-based catalog offset.',0),
                'count'=>self::integer('Items returned in this page.',0,25),
                'total'=>self::integer('Total matching capability count.',0),
                'nextCursor'=>self::str('Opaque cursor; empty on the final page.'),
            ),array('offset','count','total','nextCursor'),false),
            'registryHash'=>self::str('SHA-256 of the complete capability registry.'),
            'complete'=>self::bool('True only on the final page, when nextCursor is empty.'),
            'catalogLossless'=>self::bool('True: following nextCursor reaches every matching capability without truncation.'),
            'schemasIncluded'=>self::bool('Whether each item includes inputSchema and outputSchema.'),
        ),array('items','page','registryHash','complete','catalogLossless','schemasIncluded'),false);
    }

    private static function capability_search_result_schema(): array {
        $item = self::obj(array(
            'id'=>self::str('Canonical capability ID.'), 'title'=>self::str('Human-readable title.'),
            'version'=>self::str('Capability version.'), 'domain'=>self::str('Capability domain.'),
            'description'=>self::str('Capability purpose.'), 'read_only'=>self::bool('Whether the capability is read-only.'),
            'risk_level'=>self::str('Runtime risk classification.'), 'browser_required'=>self::bool('Whether Browser Agent is required.'),
            'gsc_required'=>self::bool('Whether the GSC provider is required.'), 'estimated_cost'=>self::str('Estimated execution cost.'),
            'annotations'=>self::capability_annotations_schema(), 'score'=>self::integer('Deterministic relevance score.',0),
        ),array('id','title','version','domain','description','read_only','risk_level','browser_required','gsc_required','estimated_cost','annotations','score'),false);
        return self::obj(array(
            'query'=>self::str('Original search query.'), 'count'=>self::integer('Returned match count.',0,25),
            'items'=>array('type'=>'array','items'=>$item), 'registry_hash'=>self::str('Capability registry SHA-256.'),
            'total_capabilities'=>self::integer('Complete capability count.',0),
        ),array('query','count','items','registry_hash','total_capabilities'),false);
    }

    private static function capability_describe_result_schema(): array {
        $properties = array(
            'id'=>self::str('Canonical capability ID.'), 'name'=>self::str('Canonical capability ID.'),
            'title'=>self::str('Human-readable title.'), 'version'=>self::str('Capability version.'),
            'domain'=>self::str('Capability domain.'), 'description'=>self::str('Capability purpose and use boundary.'),
            'input_schema'=>self::any_object('Exact input JSON Schema.'), 'output_schema'=>self::any_object('Exact output JSON Schema.'),
            'read_only'=>self::bool('Whether the capability is read-only.'), 'risk_level'=>self::str('Runtime risk level.'),
            'destructive'=>self::bool('Whether execution may delete or overwrite data.'), 'idempotent'=>self::bool('Whether identical retries have no extra effect.'),
            'dependencies'=>array('type'=>'array','items'=>new stdClass()), 'browser_required'=>self::bool('Whether Browser Agent is required.'),
            'gsc_required'=>self::bool('Whether GSC provider is required.'), 'memory_policy'=>new stdClass(),
            'cache_policy'=>new stdClass(), 'verification_policy'=>new stdClass(), 'evidence_policy'=>new stdClass(),
            'snapshot_policy'=>new stdClass(), 'rollback_capability'=>new stdClass(), 'estimated_cost'=>self::str('Estimated execution cost.'),
            'concurrency_policy'=>self::str('Concurrency policy.'), 'execution_class'=>self::str('Execution class.'),
            'preferred_executor'=>self::str('Preferred executor family.'), 'estimated_work'=>self::str('Estimated work.'),
            'supports_flow'=>self::bool('Whether prstudio_flow can invoke it.'), 'can_execute_inline'=>self::bool('Whether it can execute inline.'),
            'minimal_verification'=>self::str('Minimum verification strategy.'), 'enterprise_contract_version'=>self::str('Enterprise contract version when migrated.'),
            'json_schema_dialect'=>self::str('Declared JSON Schema dialect.'), 'error_contract'=>array('type'=>'array','items'=>new stdClass()),
            'tool_annotations'=>self::capability_annotations_schema(), 'prerequisites'=>array('type'=>'array','items'=>self::str('Runtime prerequisite.')),
        );
        return self::obj($properties,array_keys($properties),false);
    }

    private static function build_tools(): array {
        $tab = array(
            'tab_id'=>self::integer('ID della tab posseduta/adottata dal Browser Agent.',1),
            'device_id'=>self::str('Device Browser Agent opzionale.'),
            'sync_wait_seconds'=>self::integer('Secondi da attendere il risultato sincrono.',0,20),
            'lane_token'=>self::str('Optional compatibility lane token. Normal stateful browser calls auto-create or reuse the OAuth-bound lane server-side; do not add a context_open round-trip.'),
            'execution_mode'=>self::str('Browser execution mode. Use visual_strict for screenshot/coordinate/keyboard/scroll-only fail-closed execution.',array('enum'=>array('normal','visual_strict'))),
            'visual_strict'=>self::bool('Explicit alias for execution_mode=visual_strict. When true, DOM/evaluate/accessibility/page-text fallbacks are forbidden.'),
            'visual_lease_ttl_ms'=>self::integer('Bounded Visual Session Lease TTL in milliseconds.',30000,900000),
            'mission_id'=>self::str('Optional mission identity bound into the Visual Session Lease.'),
            'observe_after'=>self::bool('After a Browser action, request one bounded read-only DOM observation in the same execution turn. In visual_strict the DOM readback is unavailable. A post-read failure never authorizes replay of a mutation.'),
            'profile_interaction'=>self::bool('Measure a click, double-click, fill, key press or scroll and its effect readback with bounded Chromium runtime counters. An unavailable sample never authorizes repeating the action.'),
            'observation_max_bytes'=>self::integer('Optional post-action observation byte budget.',4096,16000),
            'observation_max_chars'=>self::integer('Optional post-action observation text character cap.',256,8000),
            'observation_max_items'=>self::integer('Optional post-action interactive element cap.',1,30),
            'read_only'=>self::bool('Visual Session Lease read-only flag. Defaults true unless the requested primitive is an allowed visible input action.')
        );
        $selector = array_merge($tab,array(
            'target_ref'=>self::str('Reusable reference returned by browser_find or browser_snapshot. Prefer it over a selector whenever you have one: it addresses the exact element that was listed.'),
            'selector'=>self::str('Selettore CSS/auto; fallback dopo i locator semantici.'), 'selector_type'=>self::str('auto, css, text, role, label o xpath.'),
            'text'=>self::str('Testo visibile/valore.'), 'role'=>self::str('ARIA role.'), 'name'=>self::str('Accessible name.'),
            'label'=>self::str('Label del controllo.'), 'xpath'=>self::str('XPath.'),
            'coordinates'=>self::obj(array('x'=>array('type'=>'number'),'y'=>array('type'=>'number')),array('x','y'),false), // Ultima risorsa dopo target_ref/semantica/CSS/XPath.
            'capture_id'=>self::str('Required when coordinates are used. Exact capture_id returned by browser_screenshot/browser_snapshot; stale or cross-tab captures are rejected.'),
            'coordinate_space'=>self::str('Coordinate space for coordinates: screenshot_pixel or css_viewport.',array('enum'=>array('screenshot_pixel','css_viewport'))),
        ));
        $observation=array('selector'=>self::str('Restrict extraction to the exact target/container.'),'frame_id'=>self::integer('Explicit frame; default main frame.',0),'max_bytes'=>self::integer('Serialized observation page budget.',4096,96000),'max_chars'=>self::integer('Maximum text characters per page.',32,24000),'max_items'=>self::integer('Interactive targets/nodes per page.',1,100),'offset'=>self::integer('Text offset returned by the previous page.',0),'interactive_offset'=>self::integer('Next descriptor offset.',0),'expected_fingerprint'=>self::str('Source fingerprint returned by previous page; changes fail closed.'));
        $tools=array();
        $tools[]=self::tool('prstudio_health','PR STUDIO Health','Use this when you need Control, Browser, registry, memory, OAuth and recovery health. Compact mode avoids returning large job/task payloads unless explicitly requested.',self::obj(array('detail'=>self::str('compact or full.',array('enum'=>array('compact','full'))),'recent_limit'=>self::integer('Recent job/task rows in full mode.',1,20))),self::annotations(true));
        $tools[]=self::tool('prstudio_capability_catalog','Capability catalog','Diagnostic/admin registry inspection only. Normal execution uses one prstudio_command Command IR and never needs catalog pagination.',self::obj(array('cursor'=>self::str('Opaque nextCursor from the previous page.'),'domain'=>self::str('Optional exact domain filter.'),'page_size'=>self::integer('Capabilities per page.',1,25),'include_schemas'=>self::bool('Include exact inputSchema and outputSchema for each capability. Default true.'))),self::annotations(true),self::capability_catalog_result_schema());
        $tools[]=self::tool('prstudio_capability_search','Search capabilities','Find candidate capabilities before execution when the exact ID is unknown. Inspect the selected candidate with prstudio_capability_describe; search itself does not execute or complete the task.',self::obj(array('query'=>self::str('Capability intent or keywords in Italian or English.'),'domain'=>self::str('Optional domain filter.'),'limit'=>self::integer('Maximum results.',1,25),'include_legacy'=>self::bool('Include 2.x compatibility mappings. Default true; set false only to restrict discovery to native capabilities.')),array('query')),self::annotations(true),self::capability_search_result_schema());
        $tools[]=self::tool('prstudio_capability_describe','Describe capability','Read the exact capability input/output schema before constructing Command IR. Select and validate arguments yourself; the backend does not infer them from objective prose.',self::obj(array('capability'=>self::str('Capability ID.')),array('capability')),self::annotations(true),self::capability_describe_result_schema());
        $tools[]=self::tool('prstudio_execute','Execute capability','Compatibility/direct-debug surface for an exact known capability ID. For normal user work, use one prstudio_command Command IR; ChatGPT selects the exact capability and inspects its schema when needed.',self::obj(array('capability'=>self::str('Capability ID.'),'arguments'=>self::any_object('Exact arguments from capability describe.'),'request_id'=>self::str('Correlation ID.'),'idempotency_key'=>self::str('Stable retry key.'),'dry_run'=>self::bool('Preview a supported write without applying it.'),'execution_mode'=>self::str('sync, async or controlled.',array('enum'=>array('sync','async','controlled'))),'mission_id'=>self::str('Optional mission ID.'),'lane_handle'=>self::str('Optional public lane handle returned by prstudio_context_open when collision isolation is needed.'),'budget'=>self::any_object('Execution budget.')),array('capability','arguments')),self::annotations(false,true,false,true));
        $tools[]=self::tool('prstudio_job_get','Get job','Read an active RpSuite execution job to completion. Pass wait_seconds to have the server hold the request until the job reaches a terminal state, so one call replaces a polling loop. The response always states whether the job is terminal; when it is not, it carries poll_after_ms and an observational deadline_gmt horizon that never terminalizes valid work.',self::obj(array('job_id'=>self::str('Job UUID.'),'wait_seconds'=>self::integer('Hold the request until the job settles.',0,25)),array('job_id')),self::annotations(true));
        $tools[]=self::tool('prstudio_job_control','Control job','Use this to cancel, interrupt or request recovery of an active RpSuite execution job.',self::obj(array('job_id'=>self::str('Job UUID.'),'action'=>self::str('cancel, interrupt, recover or retry.',array('enum'=>array('cancel','interrupt','recover','retry'))), 'reason'=>self::str('Reason.')),array('job_id','action')),self::annotations(false,false,true));
        $tools[]=self::tool('prstudio_memory_search','Search memory','Use this before repeating expensive analysis. Returns persistent site-scoped observations and reuse evidence.',self::obj(array('query'=>self::str('Entity, URL, product or topic.'),'type'=>self::str('Optional memory type.'),'limit'=>self::integer('Maximum matches.',1,100)),array('query')),self::annotations(true));
        $tools[]=self::tool('prstudio_context_open','Open isolated work context','Optional explicit lane isolation/recovery tool. Normal browser/GSC calls create or reuse an OAuth-bound lane server-side, so do not call this as a prerequisite. Use it only when the user/workflow explicitly needs a separate named context.',self::obj(array('label'=>self::str('Human-readable objective.'),'chat_key'=>self::str('Optional stable caller-generated per-chat key. Reusing it makes context_open idempotent after an ambiguous timeout.'),'ttl_seconds'=>self::integer('Lane lifetime.',900,43200))),self::annotations(false,false,true));
        $tools[]=self::tool('prstudio_context_status','Context status','Check which execution lanes this client owns. Use this when a browser or job call reports a lane conflict.',self::obj(),self::annotations(true));
        $tools[]=self::tool('prstudio_context_heartbeat','Renew isolated work context','Extend a lane while a long mission is still active.',self::obj(array('lane_handle'=>self::str('Public lane handle.'),'ttl_seconds'=>self::integer('New lifetime.',900,43200),'resource_ttl_seconds'=>self::integer('Renew active resource leases for this many seconds.',60,1800)),array('lane_handle')),self::annotations(false,false,true));
        $tools[]=self::tool('prstudio_context_close','Close isolated work context','Release all entity/tab leases for one ChatGPT workstream.',self::obj(array('lane_handle'=>self::str('Public lane handle.')),array('lane_handle')),self::annotations(false,false,true));

        $tools[]=self::tool('gsc_sites','GSC sites','Use this to inspect Search Console properties through the authenticated Browser Agent. This build is Browser-only for live Search Console work.',self::obj(array('provider_preference'=>self::str('Compatibility option; this Browser-only build always executes through the Browser Agent.',array('enum'=>array('browser_first','api_first'))),'device_id'=>self::str(),'sync_wait_seconds'=>self::integer('',0,20),'lane_token'=>self::str('Execution lane token for GSC tab/session isolation.'))),self::annotations(true,false,true,true));
        $tools[]=self::tool('gsc_search_analytics','GSC Search Analytics','Use this for typed Search Console performance through the authenticated Browser Agent. Requested date ranges and dimensions must be verified against the live UI before data is accepted.',self::obj(array('site_url'=>self::str('GSC property URL.'),'start_date'=>self::str('YYYY-MM-DD.',array('pattern'=>'^\d{4}-\d{2}-\d{2}$')),'end_date'=>self::str('YYYY-MM-DD.',array('pattern'=>'^\d{4}-\d{2}-\d{2}$')),'dimensions'=>array('type'=>'array','items'=>self::str('query, page, country, device, date or searchAppearance. Hourly grouping is not exposed by the Browser-only collector because the 24-hour Search Console view has no dimension table to verify.'),'minItems'=>1,'maxItems'=>6),'row_limit'=>self::integer('Rows.',1,25000),'type'=>self::str('Optional search type.'),'provider_preference'=>self::str('Compatibility option; this Browser-only build always executes through the Browser Agent.',array('enum'=>array('browser_first','api_first'))),'device_id'=>self::str(),'sync_wait_seconds'=>self::integer('',0,20),'lane_token'=>self::str('Execution lane token for GSC tab/session isolation.')),array('site_url','start_date','end_date','dimensions')),self::annotations(true,false,true,true));
        $tools[]=self::tool('gsc_sitemaps','GSC sitemaps','Use this to read Search Console sitemap evidence through the authenticated Browser Agent.',self::obj(array('site_url'=>self::str('GSC property URL.'),'provider_preference'=>self::str('Compatibility option; this Browser-only build always executes through the Browser Agent.',array('enum'=>array('browser_first','api_first'))),'device_id'=>self::str(),'sync_wait_seconds'=>self::integer('',0,20),'lane_token'=>self::str('Execution lane token for GSC tab/session isolation.')),array('site_url')),self::annotations(true,false,true,true));
        $tools[]=self::tool('gsc_url_inspection','GSC URL inspection','Use this for a verified URL Inspection result through the authenticated Browser Agent.',self::obj(array('site_url'=>self::str('GSC property URL.'),'inspection_url'=>self::str('URL to inspect.'),'language_code'=>self::str('Language, e.g. it-IT.'),'provider_preference'=>self::str('Compatibility option; this Browser-only build always executes through the Browser Agent.',array('enum'=>array('browser_first','api_first'))),'device_id'=>self::str(),'sync_wait_seconds'=>self::integer('',0,20),'lane_token'=>self::str('Execution lane token for GSC tab/session isolation.')),array('site_url','inspection_url')),self::annotations(true,false,true,true));
        $tools[]=self::tool('gsc_request_indexing','Request GSC indexing','Use this only after URL Inspection for a normal page that is not indexed or has changed. It uses the authenticated Search Console UI and verifies the visible request confirmation; it never misuses the restricted Google Indexing API.',self::obj(array('site_url'=>self::str('Exact GSC property URL, including sc-domain: for Domain properties.'),'inspection_url'=>self::str('URL to inspect and request.'),'language_code'=>self::str('Language, e.g. it-IT.'),'force_request'=>self::bool('Request even when the inspection appears indexed.'),'request_timeout_ms'=>self::integer('Bounded UI confirmation timeout in milliseconds.',5000,90000),'device_id'=>self::str(),'sync_wait_seconds'=>self::integer('',0,20),'lane_token'=>self::str('Execution lane token for GSC tab/session isolation.')),array('site_url','inspection_url')),self::annotations(false,false,true,true));
        $tools[]=self::tool('wordpress_content_transaction','Safe WordPress content transaction','Use this instead of Gutenberg/browser editing for deterministic existing-page content changes. Uses a locally bound optimistic snapshot, exact anchor count, DB readback, idempotency and optional public rendering verification; callers may supply an explicit precondition but do not need a separate read/echo round-trip.',self::obj(array('id'=>self::integer('Existing post/page ID.',1),'operation'=>self::str('replace_exact, insert_before, insert_after or append_once.',array('enum'=>array('replace_exact','insert_before','insert_after','append_once'))),'search'=>self::str('Exact anchor for all operations except append_once.'),'replacement'=>self::str('HTML/text to insert or replace.'),'expected_before_sha256'=>self::str('Optional SHA-256 concurrency precondition; omitted values bind to the state read locally in the same call.'),'expected_modified_gmt'=>self::str('Alternative optimistic-lock timestamp.'),'expected_occurrences'=>self::integer('Exact anchor count expected.',1,100),'write_token'=>self::str('Signed precondition token returned by prstudio_observe. Preferred over manually supplying hashes/counts.'),'idempotency_marker'=>self::str('Unique marker that makes replays a verified no-op.'),'public_verify'=>self::bool('Verify rendered public page after DB persistence.'),'verify_contains'=>self::str('Text/marker expected in the public rendering.'),'lane_token'=>self::str('Execution lane token. Required for collision-free concurrent chat mutations.')),array('id','operation','replacement')),self::annotations(false,false,true,true));
        $tools[]=self::tool('commerce_product_audit','Product audit','Use this for the deterministic WooCommerce product audit orchestrator with evidence and memory reuse. When a Rank Math target is part of the user acceptance criteria, pass rank_math_target_score/min_focus_keywords: issue_count=0 without those target checks is not completion.',self::obj(array('id'=>self::integer('Product ID.',1),'ids'=>array('type'=>'array','items'=>array('type'=>'integer','minimum'=>1),'maxItems'=>500),'force'=>self::bool('Ignore valid memory and recompute.'),'browser_verify'=>self::bool('Request live Browser frontend evidence.'),'rank_math_target_score'=>self::integer('Optional Rank Math score acceptance target. The audit reads Rank Math\'s stored editor score; it never writes or fabricates this value.',0,100),'min_focus_keywords'=>self::integer('Optional minimum number of relevant Rank Math focus keywords for this audit.',0,20)),array(),false),self::annotations(true));

        $tools[]=self::tool('sequential_thinking','Sequential Thinking','Record one explicit structured reasoning note using the native durable wrapper and, when available, the pinned official MCP sidecar. Hidden chain-of-thought is never persisted.',self::obj(array('thought'=>self::str('Explicit reasoning note.'),'nextThoughtNeeded'=>self::bool('Whether another note is needed.'),'thoughtNumber'=>self::integer('1-based thought number.',1,128),'totalThoughts'=>self::integer('Expected total thoughts.',1,128),'session_id'=>self::str('Optional durable session ID.'),'isRevision'=>self::bool('Revision flag.'),'revisesThought'=>self::integer('Thought number revised.',1,128),'branchFromThought'=>self::integer('Thought number branched from.',1,128),'branchId'=>self::str('Branch ID.'),'needsMoreThoughts'=>self::bool('Allow extension beyond initial total.'),'prefer_sidecar'=>self::bool('Try the official sequential-thinking MCP sidecar first.')),array('thought','nextThoughtNeeded','thoughtNumber','totalThoughts'),false),self::annotations(false,false,true,false));
        $tools[]=self::tool('sequential_thinking_session','Sequential Thinking session','Read an explicit structured Sequential Thinking session.',self::obj(array('session_id'=>self::str('Session ID.')),array('session_id'),false),self::annotations(true));
        $tools[]=self::tool('sequential_thinking_status','Sequential Thinking status','Inspect native/sidecar readiness and bounded session metrics.',self::obj(),self::annotations(true));
        $tools[]=self::tool('procedural_skill_search','Search learned procedures','Search verified procedural skills before retrying a known task.',self::obj(array('query'=>self::str('Task/capability/action intent.'),'kind'=>self::str('Optional capability or browser kind.'),'limit'=>self::integer('Maximum matches.',1,12)),array('query'),false),self::annotations(true));
        $tools[]=self::tool('procedural_skill_get','Get learned procedure','Read one verified skill and its progressive-disclosure SKILL.md.',self::obj(array('id'=>self::str('Skill ID.')),array('id'),false),self::annotations(true));
        $tools[]=self::tool('procedural_skill_status','Procedural skill status','Inspect learned, reused, stale and invalidated procedure counts.',self::obj(),self::annotations(true));
        $tools[]=self::tool('procedural_skill_invalidate','Invalidate learned procedure','Expire a procedure after environment or application behavior changes; history remains preserved.',self::obj(array('id'=>self::str('Skill ID.'),'reason'=>self::str('Why it is no longer valid.')),array('id'),false),self::annotations(false,false,true));
        $tools[]=self::tool('procedural_skill_curate','Curate learned procedures','Analyze stale, failed-only and overlapping learned procedures; optionally archive them without deleting history or automatically merging variants.',self::obj(array('apply'=>self::bool('Apply conservative archival state changes.'),'force'=>self::bool('Run even if the weekly curator is not due.')),array(),false),self::annotations(false,false,true));

        $tools[]=self::tool('prstudio_seo_autopilot_status','SEO Autopilot compatibility status','Read-only stateless compatibility status. WordPress does not retain campaign progress; the caller owns scope, cursor and completion state.',self::obj(array('campaign_id'=>self::str('Optional. Defaults to the active campaign.')),array(),false),self::annotations(true));
        $tools[]=self::tool('prstudio_seo_autopilot_next','Select next SEO campaign entity','Stateless selector. Persist cursor/scope in caller state; WordPress keeps no SEO campaign ledger. If the user supplied a report containing multiple product URLs/IDs, initialize an explicit campaign scope first and then claim one entity at a time; the server will not declare campaign_complete until the entire denominator is closed.',self::obj(array('campaign_id'=>self::str('Optional caller-owned campaign identifier.'),'cursor'=>self::integer('Caller-owned zero-based cursor.',0,1000000),'entity_ids'=>array('type'=>'array','items'=>array('type'=>'integer','minimum'=>1),'maxItems'=>5000),'worker_id'=>self::str('Optional caller identity; not persisted on WordPress.'),'skip_reconcile'=>self::bool('Compatibility field; no durable WordPress reconcile state exists.')),array(),false),self::annotations(false,false,false));
        $tools[]=self::tool('prstudio_seo_autopilot_control','Control SEO campaign entity','Stateless compatibility acknowledgement. Campaign state and acceptance progress must be retained by the caller, not WordPress. For "intero report", pass every report product ID/URL on init. complete is rejected while strict report issues remain, required focus-keyword count is unmet, Rank Math score is below target/not live-observed, media review is missing, or verification is required but absent.',self::obj(array('action'=>self::str('init, reconcile, converge, mark_applied_unverified, complete, block or release.',array('enum'=>array('init','reconcile','converge','mark_applied_unverified','complete','block','release'))),'campaign_id'=>self::str('Optional caller-owned campaign identifier; not persisted on WordPress.'),'scope_mode'=>self::str('For init: catalog or explicit.',array('enum'=>array('catalog','explicit'))),'entity_ids'=>array('type'=>'array','items'=>array('type'=>'integer','minimum'=>1),'maxItems'=>5000),'entity_urls'=>array('type'=>'array','items'=>array('type'=>'string'),'maxItems'=>5000),'source_report_id'=>self::str('Optional stable report/file identifier.'),'source_report_hash'=>self::str('Optional hexadecimal fingerprint of the source report.'),'rank_math_target_score'=>self::integer('Optional per-product Rank Math editor score target, 0 disables the gate.',0,100),'min_focus_keywords'=>self::integer('Optional minimum number of relevant focus keywords per product.',0,20),'media_policy'=>self::str('preserve, review_if_available, or require_image.',array('enum'=>array('preserve','review_if_available','require_image'))),'strict_scope'=>self::bool('If true, complete is rejected while remaining_issues is non-empty.'),'require_verified'=>self::bool('If true, complete requires verified=true.'),'require_live_rank_math_score'=>self::bool('If true, complete requires rank_math_score_observed from the live Rank Math editor in addition to the stored score.'),'rotation_cooldown_days'=>self::integer('Cross-session cooldown for historical/manual SEO reviews before they become eligible again. Default 120 days.',1,3650),'entity_type'=>self::str('Defaults to product.'),'entity_id'=>self::str('Required for entity-level actions.'),'claim_token'=>self::str('Required for entity-level actions; returned by prstudio_seo_autopilot_next.'),'resolved_issues'=>array('type'=>'array','items'=>array('type'=>'string'),'maxItems'=>50),'remaining_issues'=>array('type'=>'array','items'=>array('type'=>'string'),'maxItems'=>50),'rank_math_score_observed'=>array('type'=>'number','minimum'=>0,'maximum'=>100),'media_decision'=>self::str('For per-product media review: updated, kept_relevant, or none_available.',array('enum'=>array('updated','kept_relevant','none_available'))),'media_search_performed'=>self::bool('Required by review_if_available: confirms that available product/media-library candidates were actually reviewed.'),'media_candidates_found'=>self::integer('Number of relevant media candidates found during the product-specific review.',0,1000),'media_changed'=>self::bool('Set true only when the product media/ALT/gallery was actually changed; required when media_decision=updated.'),'verified'=>self::bool('Whether the applied change was verified.'),'degraded'=>self::bool('Explicit degraded flag; defaults to !verified.'),'reason'=>self::str('Required for block: the genuine technical/business impossibility.')),array('action'),false),self::annotations(false,false,false));

        $tools[]=self::tool('engineering_status','Engineering workbench status','Inspect the bounded no-arbitrary-shell engineering workbench and its anti-crash operation catalogue.',self::obj(),self::annotations(true));
        $tools[]=self::tool('engineering_repo_map','Engineering repo map','Build a bounded symbol/hash repo map for context-efficient code work inside the PR STUDIO plugin root.',self::obj(array('path'=>self::str('Relative path inside the plugin root.'),'limit'=>self::integer('Maximum files.',1,5000)),array(),false),self::annotations(true));
        $tools[]=self::tool('engineering_validate','Engineering validation','Run fixed validation profiles (matrix, php_lint, json_validate, no_stub_scan) without accepting arbitrary commands.',self::obj(array('profile'=>self::str('matrix, php_lint, json_validate or no_stub_scan.',array('enum'=>array('matrix','php_lint','json_validate','no_stub_scan'))),'path'=>self::str('Relative path inside the plugin root.')),array(),false),self::annotations(true));
        $tools[]=self::tool('engineering_terminal','Bounded engineering terminal','Run one fixed operation or a set-based batch_flow. In-process inventory/search/SHA/JSON/PHP parse are preferred; arbitrary Bash strings are rejected.',self::obj(array('operation'=>self::str('Fixed operation.',array('enum'=>array('php_version','php_lint','json_validate','test_matrix','repo_map','inventory','sha256','search','archive_inspect','batch_flow'))),'path'=>self::str('Relative path inside the plugin root.'),'query'=>self::str('Literal search query for search.'),'limit'=>self::integer('Maximum files/results.',1,5000),'operations'=>array('type'=>'array','minItems'=>1,'maxItems'=>32,'items'=>self::any_object('Fixed batch operation object.'))),array('operation'),false),self::annotations(true));
        $tools[]=self::tool('motion_animate','Animate the site with Motion','Apply a Motion (motion.dev) animation to elements on the live front end, or list/remove what is applied. The library is loaded from CDN and the animation renders on every page; re-applying the same selector replaces its animation rather than stacking. Honours prefers-reduced-motion. Verify with browser_open plus browser_screenshot.',self::obj(array('action'=>self::str('apply, list or remove. Default apply.',array('enum'=>array('apply','list','remove'))),'selector'=>self::str('CSS selector, e.g. ".hero h1" or "#pricing .card". Omit with action=remove to clear everything.'),'preset'=>self::str('Animation preset.',array('enum'=>array('fade_in','slide_up','slide_left','slide_right','scale_in','blur_in','stagger_children','parallax','hover_lift'))),'duration'=>self::number('Seconds, 0.1-4.0. Default 0.6.'),'delay'=>self::number('Seconds before it starts, 0-4. Default 0.'),'distance'=>self::integer('Travel/offset in pixels, 0-400. Default 24.',0,400),'once'=>self::bool('Animate only the first time it enters view. Default true.')),array()),self::annotations(false,false,true));
        $tools[]=self::tool('browser_task_control','Control browser task','Cancel or requeue a browser task. Use this when one is stuck: cancel clears it, requeue drops its lease so the next agent poll can claim it again. attempt_count is preserved so you can still tell whether the agent ever tried.',self::obj(array('task_id'=>self::str('Browser task ID.'),'action'=>self::str('cancel or requeue.',array('enum'=>array('cancel','requeue'))),'reason'=>self::str('Operator reason.')),array('task_id','action')),self::annotations(false,false,true));
        $tools[]=self::tool('browser_status','Browser status','Inspect the Browser Agent, or read one browser task to completion by passing task_id with wait_seconds. Defaults to compact active-device output; request history only for diagnostics.',self::obj(array('task_id'=>self::str('Optional Browser task ID.'),'wait_seconds'=>self::integer('Hold the request until the task settles.',0,25),'include_history'=>self::bool('Include revoked/offline device history. Default false. Paged: read page.has_more and pass offset.'),'limit'=>self::integer('Devices per page, 1-16. Default 10, with offset pagination.',1,16),'offset'=>self::integer('Skip this many devices.',0),'device_status'=>self::str('Filter by status or connection status, e.g. active, revoked, online, offline, stale.'),'device_id'=>self::str('Return only this device.')),array(),false),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_tabs','List or activate browser tabs','Use this to see every Agent-owned tab in the current lane, or pass activate with a tab_id to select one explicitly. Multiple owned tabs are supported; browser_open may be called repeatedly and each returned tab_id remains addressable. Activation matters for capture: a tab that is not in the foreground has no compositor surface.',self::obj(array_merge($tab,array('activate'=>self::bool('Bring tab_id to the front instead of listing.')))),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_adopt_tabs','Adopt already-open tabs','Use this when an already-open HTTP(S) tab (for example Search Console, Trends, AnswerThePublic or WordPress) is reported not-controlled/not-owned, or when the user explicitly asks to use tabs they already opened. Preserve the current lane: adopt the narrowest exact tab/filter and continue; do not context_open/rebind/reconnect merely because ownership metadata is missing.',self::obj(array('lane_token'=>self::str('Optional compatibility token; omitted values auto-bind to the server-created OAuth lane.'),'tab_ids'=>array('type'=>'array','items'=>array('type'=>'integer'),'maxItems'=>12),'origin'=>self::str('Exact origin, e.g. https://merchants.google.com.'),'url_contains'=>self::str('Optional URL substring.'),'title_contains'=>self::str('Optional title substring.'),'limit'=>self::integer('Maximum tabs to adopt.',1,12),'device_id'=>self::str(),'sync_wait_seconds'=>self::integer('',0,20)),array()),self::annotations(false,false,true,true));
        $tools[]=self::tool('local_studio','Remote Browser Studio','Use allowlisted Browser Studio workflows, monitors, baselines, recorder, diagnostics, responsive tests and scheduled checks. Use the lane-owned tab_id or payload.url for a new suite tab. Inspect an element with payload.query. The OAuth-bound lane is bootstrapped server-side.',self::obj(array('lane_token'=>self::str('Optional compatibility token; normal calls auto-bind to the server-created OAuth lane.'),'tab_id'=>self::integer('Lane-owned browser tab.',1),'operation'=>self::str('Browser Studio operation.',array('enum'=>array('status','page_health','debug_capture','inspect_element','bug_report','responsive_matrix','site_scan','workflow_list','workflow_run','workflow_import','workflow_delete','recorder_start','recorder_stop','workspace_save','workspace_list','workspace_restore','workspace_delete','baseline_capture','baseline_compare','schedule_upsert','schedule_list','schedule_delete','set_origin_profile','recovery_ack','export_state','cancel'))),'payload'=>self::any_object('Operation-specific bounded payload.'),'device_id'=>self::str(),'sync_wait_seconds'=>self::integer('',0,20)),array('operation')),self::annotations(false,false,true,true));
        $tools[]=self::tool('browser_open','Open browser tab','Open one additional Agent-owned tab and return its tab_id.',self::obj(array_merge($tab,array('url'=>self::str('Absolute URL.'),'expected_final_url'=>self::str('Optional exact, approved HTTP(S) destination after a redirect.'),'wait_until'=>self::str('complete, interactive or none.'))),array('url')),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_close','Close browser tab','Use this to close a specific Agent-owned tab.',self::obj($tab,array('tab_id')),self::annotations(false,false,true,true));
        $tools[]=self::tool('browser_navigate','Navigate browser','Navigate one owned tab. Keep its device_id and tab_id together.',self::obj(array_merge($tab,array('url'=>self::str('Absolute URL.'),'expected_final_url'=>self::str('Optional exact, approved HTTP(S) destination after a redirect.'),'wait_until'=>self::str('complete, interactive or none.'))),array('url')),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_back','Browser back','Use this to go back in the current/selected tab.',self::obj($tab),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_forward','Browser forward','Use this to go forward in the current/selected tab.',self::obj($tab),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_reload','Reload or stop the browser tab','Reload the authorized tab and verify the replacement document, or stop an active load and check tab state.',self::obj(array_merge($tab,array(
            'action'=>self::str('reload or stop. Default reload.',array('enum'=>array('reload','stop'))),
            'ignore_cache'=>self::bool('Bypass the cache for reload.')
        ))),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_wait','Wait in browser','Wait for a selector, URL or load state without re-navigating.',self::obj(array_merge($selector,array(
            'mode'=>self::str('selector, hidden, text, url or load.',array('enum'=>array('selector','hidden','text','url','load'))),'url'=>self::str('Expected URL/pattern.'),
            'expected_text'=>array_merge(self::str('With mode=text, wait for this visible text within one exact CSS selector.'),array('minLength'=>1,'maxLength'=>512)),
            'state'=>self::str('With mode=load use interactive, complete or network_idle. The latter watches same-origin requests newly seen on the main target.'),
            'quiet_ms'=>self::integer('Consecutive quiet time for network_idle. Default 500.',250,3000),
            'timeout_ms'=>self::integer('Maximum wait in milliseconds.',1,120000)
        )),array('mode')),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_snapshot','Browser interactive snapshot','Read a bounded focused page with reusable target_ref and screenshot evidence. Follow next_arguments until complete; never act on a truncated JSON preview.',self::obj(array_merge($selector,$observation)),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_find','Find elements by description','Ask which elements match a plain description, and get back candidates with their roles, accessible names and a reusable target_ref. Read them, choose, then act with that target_ref. Use this before clicking on an unfamiliar page: a catalogue returns two dozen buttons whose names differ only by product, and picking from a list is reliable where a single silent guess is not.',self::obj(array_merge($tab,array('query'=>self::str('Plain description of the element, for example: add to cart button for the first product.'),'role'=>self::str('Optional ARIA role filter, for example button or link.'),'limit'=>self::number('How many candidates to return. Default 20.'))),array('query')),self::annotations(true,false,true,false));
        // Direct page execution and raw CDP are first-class Browser Agent tools.
        // They are normal operator primitives, not discovery-only compatibility paths.
        $tools[]=self::tool('browser_evaluate','Execute JavaScript in the page','Execute JavaScript in the selected live page through Chrome DevTools Protocol Runtime.evaluate. Use it for direct page reads or mutations when that is the most reliable way to complete the user request. Returns the serialised result.',self::obj(array_merge($tab,array(
            'script'=>self::str('JavaScript expression or program evaluated in the page. For a result_ref readback this is not executed again.'),
            'result_ref'=>self::str('Read the cached JavaScript result without re-executing the script. Bound to the exact owned tab, expires after 300 seconds.'),
            'offset'=>self::integer('Readback text offset returned by next_arguments.',0),
            'expected_fingerprint'=>self::str('Consistency fingerprint returned by the first result page.'),
            'max_bytes'=>self::integer('Maximum serialised response bytes.',4096,96000),
            'max_chars'=>self::integer('Maximum JSON text chunk length.',1,24000)
        ))),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_cdp','Send Chrome DevTools Protocol command','Send one CDP command directly to the selected owned tab through chrome.debugger. Use this for native Input, Runtime, DOM, Accessibility, Page, Network and other protocol domains without capability discovery.',self::obj(array_merge($tab,array(
            'method'=>self::str('Exact Chrome DevTools Protocol method, for example Input.dispatchMouseEvent or Runtime.evaluate.'),
            'params'=>self::any_object('Method parameters passed unchanged to chrome.debugger.sendCommand.')
        )),array('method')),self::annotations(false,false,false,true));
        $upload_schema=self::obj(array_merge($selector,array(
            'paths'=>array('type'=>'array','items'=>array('type'=>'string'),'description'=>'Absolute paths available to the Browser Agent host.')
        )),array('paths'));
        $tools[]=self::tool('browser_upload_file','Attach a file to a file input','Set the files of a file input, addressed by target_ref or selector, the way an operator would through the picker. No capability search is required.', $upload_schema,self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_upload','Upload file in browser','Ergonomic alias of browser_upload_file. Set one or more files on a file input without capability discovery.', $upload_schema,self::annotations(false,false,false,true));
        // Recording remains an explicit review artifact, independent from the removed live-streaming surface.
        $tools[]=self::tool('browser_video','Record the browser session','Start or stop a video recording of the controlled tab so a run can be reviewed after it finishes.',self::obj(array_merge($tab,array(
            'action'=>self::str('start or stop.')
        )),array('action')),self::annotations(false,false,false,true));
        // A viewport width is not a phone. Device emulation also sets the user
        // agent, the touch points and mouse-to-touch translation, so hover stops
        // producing hover states -- a responsive layout can pass a narrow
        // viewport and fail a real device.
        $tools[]=self::tool('browser_emulate_device','Emulate a device','Emulate a real device rather than only resizing: user agent, touch points and pointer translation together. Use this to test a phone or tablet layout honestly.',self::obj(array_merge($tab,array(
            'device'=>self::str('Device name, for example iPhone 15 or Pixel 8.')
        )),array('device')),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_color_scheme','Set the colour scheme','Render the page as light or dark so both themes can be observed.',self::obj(array_merge($tab,array(
            'scheme'=>self::str('light, dark or no-preference.')
        )),array('scheme')),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_render_environment','Emulate the tab rendering environment','Apply temporary media, accessibility and CPU overrides to an authorized Chrome tab. Capture a PNG before cleanup if requested.',self::obj(array_merge($tab,array(
            'media'=>self::str('screen, print, or empty to reset.'),
            'color_scheme'=>self::str('light, dark, or no-preference to reset.'),
            'reduced_motion'=>self::str('reduce or no-preference.'),
            'forced_colors'=>self::str('active or none.'),
            'contrast'=>self::str('more, less, custom, or no-preference.'),
            'vision'=>self::str('none, blurredVision, reducedContrast, achromatopsia, deuteranopia, protanopia, or tritanopia.'),
            'cpu_rate'=>self::number('CPU slowdown factor from 1 to 20.'),
            'capture'=>self::bool('Capture the emulated page inside the same task.')
        ))),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_inspect_pseudo_state','Inspect a temporary CSS pseudo-state','Apply temporary Chrome pseudo-classes to a selected node, inspect the matching rules, then restore the node.',self::obj(array_merge($selector,array(
            'pseudo_states'=>array('type'=>'array','items'=>array('type'=>'string','enum'=>array('hover','active','focus','focus-visible','focus-within')),'minItems'=>1,'maxItems'=>5),
            'properties'=>array('type'=>'array','items'=>self::str('CSS property name.'),'maxItems'=>100)
        )),array('pseudo_states'),false),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_dom','Browser DOM snapshot','Read sanitized HTML or paginated same-origin DOM topology and layout. Follow next_arguments; changed source requires a fresh observation.',self::obj(array_merge($tab,$observation,array(
            'view'=>self::str('structure for nodes, parent links, Shadow roots, document boxes and computed CSS.'),
            'properties'=>array('type'=>'array','items'=>self::str('Computed CSS property name.'),'maxItems'=>12)
        ))),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_accessibility','Browser accessibility tree','Read the live AX tree in bounded pages. Capture failure does not prove controls absent.',self::obj(array_merge($tab,$observation)),self::annotations(true,false,true,true));
        // button and click_count instead of separate right-click and triple-click
        // tools. The reference tooling exposes one pointer action with a mode
        // rather than one tool per gesture, and the input layer here has always
        // supported both -- nothing carried them through the schema, so a
        // context menu and a select-whole-field were unreachable.
        $tools[]=self::tool('browser_click','Browser click','Use this to click a visible/semantic target exactly as a human operator would. Set button=right to open a context menu, or click_count=2 or 3 to double-click or select a whole value before replacing it.',self::obj(array_merge($selector,array(
            'button'=>self::str('left, right or middle. Defaults to left.'),
            'click_count'=>self::number('1, 2 or 3. Three selects the whole value of a field.')
        ))),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_double_click','Browser double click','Use this for a double-click on a visible/semantic target.',self::obj($selector),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_hover','Browser hover','Use this to hover a target and reveal menus/tooltips.',self::obj($selector),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_focus','Browser focus','Use this to focus a field/control before typing or keyboard interaction.',self::obj($selector),self::annotations(false,false,false,true));
        $tools[]=self::tool('http_verify','Verify HTTP page or redirect','Read a bounded redirect chain with HTTP status, Location, final URL and independent evidence.',self::obj(array('url'=>self::str('HTTP(S) source URL.'),'expected_status'=>self::integer('Expected first HTTP status.',100,599),'expected_final_url'=>self::str('Expected exact final URL.'),'max_redirects'=>self::integer('Maximum redirect hops.',0,5)),array('url')),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_fill','Browser fill','Use this to replace the value of an input/textarea/content field.',self::obj(array_merge($selector,array('value'=>self::str('Value to fill.'))),array('value')),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_select_text','Browser select text','Select an exact unique text range in a bound node and verify the selection.',self::obj(array_merge($selector,array('text'=>self::str('Exact unique text to select.'))),array('text')),self::annotations(false,false,true,true));
        $tools[]=self::tool('browser_type','Browser type','Use this to type/append text into a focused or selected control.',self::obj(array_merge($selector,array('value'=>self::str('Text to type.'))),array('value')),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_press','Browser key press','Use this for Enter, Tab, Escape, arrows and other keyboard interactions.',self::obj(array_merge($selector,array('key'=>self::str('Keyboard key, e.g. Enter.'))),array('key')),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_select','Browser select option','Use this to choose an option in a select/list control.',self::obj(array_merge($selector,array('value'=>self::str('Option value or visible label. Use browser_action for advanced multi-select.'))),array('value')),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_check','Browser checkbox','Use this to check or uncheck a checkbox/radio-like control.',self::obj(array_merge($selector,array('checked'=>self::bool('True to check, false to uncheck.'))),array('checked')),self::annotations(false,false,true,true));
        $tools[]=self::tool('browser_scroll','Browser scroll','Scroll the owned tab or set the absolute offsets of one exact container in the main document.',self::obj(array_merge($selector,array(
            'mode'=>self::str('Use container with one exact CSS selector and at least one absolute offset.',array('enum'=>array('container'))),
            'scroll_left'=>self::number('Absolute container scrollLeft in CSS pixels. Omit to keep the current value.',-10000000,10000000),
            'scroll_top'=>self::number('Absolute container scrollTop in CSS pixels. Omit to keep the current value.',-10000000,10000000),
            'x'=>array('type'=>'number'),'y'=>array('type'=>'number'),'to'=>self::str('top, bottom or position.'),'progressive'=>self::bool('Progressive human-like scroll.')
        )),array(),false),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_screenshot','Browser screenshot','Photograph the tab. Returns a capture_id and explicit coordinate transform that must be reused for any coordinate-based mutation; stale/cross-tab captures are rejected. Storage is preflighted, oversized full-page captures are bounded instead of retried, and large ones may use JPEG.',self::obj(array_merge($tab,array('region'=>self::obj(array('x'=>array('type'=>'number'),'y'=>array('type'=>'number'),'width'=>array('type'=>'number'),'height'=>array('type'=>'number')),array('width','height'),false),'scale'=>self::number('Magnify the region, 0.1 to 4. Use with region to inspect fine detail.'),'full_page'=>self::bool('Capture full page when safely bounded.'),'annotate'=>self::bool('Add numbered interactive targets to the viewport screenshot.'),'max_marks'=>self::integer('Maximum number of visible targets to mark.',1,80),'format'=>self::str('auto, png, jpeg or webp.',array('enum'=>array('auto','png','jpeg','webp'))),'quality'=>self::integer('JPEG quality when used.',0,100),'comparison'=>self::obj(array('mode'=>self::str('Capture a baseline or compare two viewport PNGs.',array('enum'=>array('baseline','compare'))),'reference'=>self::str('UUID returned by the baseline on the same authorized tab.'),'threshold'=>self::number('Allowed maximum RGBA channel difference as a fraction.',0,1)),array('mode'),false),'max_pixels'=>self::integer('Hard output pixel budget.',1000000,28000000),'ocr'=>self::bool('Extract visible pixel text only when needed.'),'ocr_language'=>self::str('OCR languages.'))),array(),false),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_extract','Browser extract text','Read text from the narrowest target in bounded pages; follow next_arguments until complete.',self::obj(array_merge($selector,$observation)),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_network','Browser network','Inspect live network activity or sample same-origin TLS, WebSocket and SSE metadata in the selected tab.',self::obj(array_merge($tab,array(
            'view'=>self::str('connections for a bounded metadata sample; resources for loaded same-origin assets; omit for the standard network log.'),
            'resource_id'=>self::str('An exact Image, Font or Media ID from the current resource inventory. Stylesheet entries are metadata only.'),
            'include_bytes'=>self::bool('Return up to 32 KiB of the selected resource as base64 alongside its SHA-256.'),
            'sample_ms'=>self::number('Connection observation window from 250 to 5000 ms.')
        ))),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_console','Browser console','Use this to inspect console output from the live tab.',self::obj($tab),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_page_errors','Browser page errors','Use this to inspect runtime page errors from the live tab.',self::obj($tab),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_launch','Browser launch/connect','Use this to establish the Browser Agent human-work context. It reuses the already-running personal Chrome and its existing normal window; Agent-created tabs open in that same window and remain isolated by lane/ownership registry. It does not create a dedicated browser window.',self::obj(array('device_id'=>self::str('Optional paired Browser Agent device.')),array(),false),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_tap','Browser tap','Use this for touch-style interaction on a target.',self::obj($selector),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_blur','Browser blur','Use this to remove focus from the current target when UI behavior depends on blur/change events.',self::obj($selector),self::annotations(false,false,true,true));
        $tools[]=self::tool('browser_drag','Browser drag and drop','Use this to drag a source element onto a destination element in the live browser.',self::obj(array_merge($tab,array('source'=>self::str('Source CSS/auto selector.'),'target'=>self::str('Destination CSS/auto selector.'),'source_text'=>self::str('Optional source visible text.'),'target_text'=>self::str('Optional destination visible text.'))),array('source','target'),false),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_screenshot_element','Browser element screenshot','Use this to capture visual evidence of one element/control instead of the whole page.',self::obj($selector),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_computed_styles','Browser computed styles','Inspect one live DOM node with layout fragments, ARIA, control state, computed CSS, matched rules, pseudo-elements, font usage or event listener metadata.',self::obj(array_merge($selector,array(
            'properties'=>array('type'=>'array','items'=>self::str('CSS property name.'),'maxItems'=>100),
            'view'=>self::str('node for layout fragments, ARIA, control state and selected layout CSS; matched for rules and pseudo-elements; listeners for registrations; fonts for rendered font usage. Omit for computed values.')
        )),array(),false),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_headers','Browser document headers','Use this to inspect response/document headers observed from the live browser tab.',self::obj($tab),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_accessibility_scan','Browser accessibility scan','Use this for a deterministic live accessibility scan of the rendered page.',self::obj($tab),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_core_web_vitals','Browser Core Web Vitals','Read Core Web Vitals or sample Chrome runtime, navigation, paint and main-thread timings in the controlled tab.',self::obj(array_merge($tab,array(
            'view'=>self::str('runtime for a Chromium performance sample, memory for aggregate heap trends. Omit for Core Web Vitals.'),
            'sample_ms'=>self::integer('Runtime or heap observation window in milliseconds.',250,3000)
        ))),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_service_workers','Browser service workers','Use this to inspect service-worker targets visible to the owned browser tab.',self::obj($tab),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_dialog','Browser dialog','Use this to accept or dismiss a JavaScript dialog in the owned tab.',self::obj(array_merge($tab,array('action'=>self::str('accept or dismiss.',array('enum'=>array('accept','dismiss'))),'prompt_text'=>self::str('Optional prompt response when accepting.'))),array('action'),false),self::annotations(false,false,false,true));
        $screen_orientation=self::obj(array(
            'type'=>array('type'=>'string','enum'=>array('portraitPrimary','portraitSecondary','landscapePrimary','landscapeSecondary')),
            'angle'=>array('type'=>'integer','enum'=>array(0,90,180,270))
        ),array('type','angle'),false);
        $viewport_spec=array(
            'width'=>self::integer('Viewport width.',240,7680),'height'=>self::integer('Viewport height.',240,7680),
            'device_scale_factor'=>array('type'=>'number','minimum'=>0.5,'maximum'=>4),
            'mobile'=>self::bool('Emulate mobile viewport.'),'screen_orientation'=>$screen_orientation
        );
        $tools[]=self::tool('browser_viewport','Browser viewport','Apply and verify CSS viewport dimensions, pixel ratio and optional screen orientation.',self::obj(array_merge($tab,$viewport_spec),array('width','height'),false),self::annotations(false,false,true,true));
        $tools[]=self::tool('browser_verify_url','Browser verify URL','Use this to independently verify the current live URL after navigation or interaction.',self::obj(array_merge($tab,array('url'=>self::str('Expected URL.'))),array('url'),false),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_capture_baseline','Browser capture visual baseline','Use this to record a verified visual baseline for later comparison.',self::obj(array_merge($tab,array('name'=>self::str('Baseline name.'))),array(),false),self::annotations(false,false,true,true));
        $tools[]=self::tool('browser_compare_baseline','Browser compare visual baseline','Use this to compare the current rendered page against a stored visual baseline.',self::obj(array_merge($tab,array('name'=>self::str('Baseline name.'))),array(),false),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_baseline_audit','Browser read-only baseline audit','Run the Browser Agent baseline audit without mutating the site. It captures verification evidence across requested viewports and never depends on JS coverage.',self::obj(array_merge($tab,array('url'=>self::str('Optional URL to audit.'),'viewports'=>array('type'=>'array','items'=>self::any_object('Viewport with width and height.'),'maxItems'=>12))),array(),false),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_visual_baseline_create','Browser create visual baseline','Create or replace a Browser Agent visual-baseline artifact for later comparison. This mutates only RpSuite evidence state, never the site.',self::obj(array_merge($tab,array('name'=>self::str('Optional baseline name.'),'url'=>self::str('Optional URL to capture.'))),array(),false),self::annotations(false,false,true,true));
        $pdf_margins=array_fill_keys(array('top','right','bottom','left'),self::number('Margin in inches.',0,2));
        $tools[]=self::tool('browser_pdf','Browser PDF','Print a bounded PDF of the controlled tab and read the authorized binary evidence resource from the completed job.',self::obj(array_merge($tab,array(
            'landscape'=>self::bool('Landscape orientation.'),'print_background'=>self::bool('Include backgrounds.'),
            'scale'=>self::number('Output scale.',0.1,2),'margins'=>self::obj($pdf_margins,array(),false),
            'header'=>array_merge(self::str('Plain text header.'),array('maxLength'=>200)),
            'footer'=>array_merge(self::str('Plain text footer.'),array('maxLength'=>200)),
            'max_pages'=>self::integer('Print from page 1 up to this limit. Default 20.',1,50)
        )),array(),false),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_wait_network','Browser wait for network','Use this to wait for a matching live request or response without reloading the page.',self::obj(array_merge($tab,array('kind'=>self::str('request or response.',array('enum'=>array('request','response'))),'pattern'=>self::str('URL wildcard/pattern.'),'timeout_ms'=>self::integer('Timeout milliseconds.',1,120000))),array('kind','pattern'),false),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_geolocation','Browser geolocation','Use this to emulate a geolocation in the owned tab for local/UI verification.',self::obj(array_merge($tab,array('latitude'=>array('type'=>'number','minimum'=>-90,'maximum'=>90),'longitude'=>array('type'=>'number','minimum'=>-180,'maximum'=>180),'accuracy'=>array('type'=>'number','minimum'=>0,'maximum'=>100000))),array('latitude','longitude'),false),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_locale','Browser locale','Use this to emulate a locale in the owned tab.',self::obj(array_merge($tab,array('locale'=>self::str('Locale such as it-IT.'))),array('locale'),false),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_timezone','Browser timezone','Use this to emulate an IANA timezone in the owned tab.',self::obj(array_merge($tab,array('timezone'=>self::str('IANA timezone such as Europe/Rome.'))),array('timezone'),false),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_offline','Browser offline mode','Use this to toggle offline emulation for resilience testing on an owned tab.',self::obj(array_merge($tab,array('offline'=>self::bool('True for offline, false to restore network.'))),array('offline'),false),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_trace','Browser trace','Use this to start or stop a DevTools trace for performance/debug evidence.',self::obj(array_merge($tab,array('action'=>self::str('start or stop.',array('enum'=>array('start','stop'))),'categories'=>self::str('Optional CDP tracing categories.'),'settle_ms'=>self::integer('Settle time after stop.',0,5000),'session_id'=>self::str('Session ID returned by start; recommended on stop to bind the exact durable runtime session.'))),array('action'),false),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_har','Browser HAR','Use this to start or stop a HAR-compatible network capture on the owned tab.',self::obj(array_merge($tab,array('action'=>self::str('start or stop.',array('enum'=>array('start','stop'))),'session_id'=>self::str('Session ID returned by start; recommended on stop to bind the exact durable runtime session.'))),array('action'),false),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_lighthouse','Browser live audit','Use this for a Browser/CDP performance plus accessibility audit of the rendered page without requiring an external Lighthouse binary.',self::obj($tab),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_link_crawl','Browser link crawl','Use this to crawl links as rendered in the personal browser when runtime DOM behavior matters.',self::obj(array_merge($tab,array('url'=>self::str('Optional start URL.'),'max_pages'=>self::integer('Maximum pages.',1,500),'same_origin'=>self::bool('Stay on same origin.'))),array(),false),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_sitemap_crawl','Browser sitemap crawl','Use this to inspect sitemap URLs through the Browser Agent when live browser evidence is required.',self::obj(array_merge($tab,array('url'=>self::str('Sitemap URL.'),'max_urls'=>self::integer('Maximum URLs.',1,5000))),array('url'),false),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_responsive_matrix','Browser responsive matrix','Use this to render and hash the live page across mobile, tablet and desktop viewport sizes.',self::obj(array_merge($tab,array('viewports'=>array('type'=>'array','maxItems'=>12,'items'=>self::obj(array_merge($viewport_spec,array('name'=>self::str('Label.'))),array('width','height'),false)))),array(),false),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_actions_search','Search advanced browser actions','Diagnostic compatibility tool only. Normal browser execution must use prstudio_command or a typed browser_* tool and must not perform action discovery first.',self::obj(array('query'=>self::str('Browser intent/action keyword in Italian or English.'),'limit'=>self::integer('',1,50)),array('query')),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_batch','Browser batch in one controlled lane','Execute already-determined browser micro-actions in one resident lane. The sequence may open multiple Agent-owned tabs; each remains owned after the task and later tools can address it by tab_id. One external call and one final checkpoint. Each step may be native form {type:click,...} or ergonomic form {action:playwright_click,arguments:{...}}; no syntax-discovery call is required.',self::obj(array('steps'=>array('type'=>'array','minItems'=>1,'maxItems'=>200,'items'=>self::any_object('Ordered deterministic browser step.')),'tab_id'=>self::integer('Optional owned tab id.')) ,array('steps')),self::annotations(false,true,false,true));
        $tools[]=self::tool('browser_agent_prompt','Legacy browser-agent compatibility alias (disabled)','Compatibility-only alias retained for older clients. RpSuite Durable Objective Supervisor is the sole planner; autonomous BrowserKing execution is disabled and the alias fails closed with browser_autonomous_agent_disabled. Use prstudio_command or typed browser_* tools for browser work.',self::obj(array('prompt'=>self::str('Legacy prompt retained only for schema compatibility; execution is disabled.'),'provider'=>self::str('Legacy compatibility field; ignored because autonomous execution is disabled.',array('enum'=>array('openai_compatible','anthropic'))),'model'=>self::str('Legacy compatibility field; autonomous model execution is disabled.'),'max_steps'=>self::integer('Legacy compatibility field; autonomous execution is disabled.',1,40),'tab_id'=>self::integer('Optional already-owned tab id.',1),'postcondition'=>self::any_object('Explicit expected application state; not merely input delivery.'),'verify_persistence'=>self::bool('Reload the exact owned tab before the objective postcondition check.'),'sync_wait_seconds'=>self::integer('Seconds to wait synchronously before returning pending.',0,20)),array('prompt')),self::annotations(false,true,false,true));
        $tools[]=self::tool('browser_action','Advanced browser action','Use this only when the exact Browser Agent action is already known. For the authenticated resident Browser route pass arguments.observe_after=true to obtain a bounded post-action page observation and an agent turn receipt; keep tab_id and lane identity between calls and never replay unknown mutations. For 2+ deterministic UI steps already known from current evidence, call action=playwright_flow directly with arguments.steps. Normal natural-language execution uses prstudio_command and never needs model-side action discovery.',self::obj(array('action'=>self::str('Exact Browser Agent action name.'),'arguments'=>self::any_object('Action arguments including target, selector, browser, tab_id, dimensions, etc.')),array('action','arguments')),self::annotations(false,true,false,true));
        $tools[]=self::tool('agency_status','Agency mission control status','Inspect durable queues, schedules, dead letters, Browser availability and scheduler/queue health without a dedicated external runner.',self::obj(),self::annotations(true));
        $tools[]=self::tool('agency_submit','Submit deterministic agency playbook','Queue a durable, checkpointed playbook. Supported playbooks: site_guardian, social_growth, commerce_growth, browser_deep_audit.',self::obj(array('playbook'=>self::str('Playbook ID.'),'objective'=>self::str('Mission objective.'),'context'=>self::any_object('Bounded playbook context.'),'occurrence_key'=>self::str('Stable idempotency occurrence key.'),'priority'=>self::integer('Queue priority.',1,1000)),array('playbook')),self::annotations(false,false,false));
        $tools[]=self::tool('agency_control','Control agency mission','Retry or cancel a durable agency job.',self::obj(array('job_id'=>self::str('Durable agency job UUID.'),'action'=>self::str('retry or cancel.',array('enum'=>array('retry','cancel'))),'reason'=>self::str('Operator reason.')),array('job_id','action')),self::annotations(false,true,false));
        $tools[]=self::tool('twin_sync','Sync operational twin','Refresh a bounded, provenance-labelled slice of site, content and commerce facts. Bodies, customers and orders are excluded.',self::obj(array('scope'=>array('type'=>'array','maxItems'=>3,'items'=>self::str('site, content or commerce.')),'limit'=>self::integer('Maximum entities per scope.',10,1000))),self::annotations(false,false,true));
        $tools[]=self::tool('twin_query','Query operational twin','Search compact site/content/commerce facts with explicit provenance.',self::obj(array('query'=>self::str('Search text.'),'type'=>self::str('Optional entity type.'),'limit'=>self::integer('Maximum results.',1,200))),self::annotations(true));
        $tools[]=self::tool('social_metrics_ingest','Ingest normalized social metrics','Store provider-exported or browser-observed aggregate metrics with source and timestamp. This does not claim provider OAuth.',self::any_object('Normalized platform/account/source/metrics/content payload.'),self::annotations(false,false,true,true));
        $tools[]=self::tool('social_insights','Social performance insights','Calculate engagement, share, save, completion, CTR, conversion and virality trends from ingested evidence.',self::obj(array('platform'=>self::str('Optional platform.'),'account'=>self::str('Optional account.'),'limit'=>self::integer('Snapshot limit.',1,500))),self::annotations(true,false,true,true));
        $tools[]=self::tool('opportunity_rank','Rank evidence-backed opportunities','Rank deterministic opportunities by confidence, impact, effort and urgency.',self::obj(array('domains'=>array('type'=>'array','maxItems'=>10,'items'=>self::str('social, site or commerce.')),'limit'=>self::integer('Maximum opportunities.',1,100),'signals'=>array('type'=>'array','maxItems'=>100,'items'=>self::any_object('Additional labelled signal.')))),self::annotations(true));
        $tools[]=self::tool('sentinel_scan','Run bounded site sentinel','Scan durable schema, runner heartbeat, queues and content backlog. Repair is never implicit, but findings/resolution state is persisted internally.',self::obj(array('scope'=>array('type'=>'array','maxItems'=>3,'items'=>self::str('health, queue or content.')),'limit'=>self::integer('Bounded scan limit.',1,500))),self::annotations(false,false,true));
        $tools[]=self::tool('browser_observation_bundle','Capture secure browser observation bundle','Collect page, accessibility, network and console observations from an owned tab. Secrets are redacted and content is marked untrusted.',self::obj(array_merge($tab,array('url'=>self::str('Optional URL opened in an owned tab.'),'include_screenshot'=>self::bool('Include a verified screenshot artifact.')))),self::annotations(true,false,true,true));
        $tools[]=self::tool('browser_social_snapshot','Capture social page snapshot','Capture best-effort visible social metrics from an owned signed-in tab without private API claims.',self::obj(array_merge($tab,array('url'=>self::str('Optional social URL.'),'include_screenshot'=>self::bool('Include a screenshot artifact.')))),self::annotations(true,false,true,true));
        $sequence_item=self::any_object('Native input event with type, coordinates/key and bounded delay.');
        $tools[]=self::tool('browser_pointer_sequence','Native pointer sequence','Move, click, drag, wheel or touch through Chrome DevTools native input in an owned tab. Every pointer sequence is bound to a current screenshot capture; reuse capture_id and coordinate_space from browser_screenshot/browser_snapshot. Stale, cross-tab or out-of-bounds coordinates are rejected.',self::obj(array_merge($tab,array('events'=>array('type'=>'array','minItems'=>1,'maxItems'=>200,'items'=>$sequence_item),'capture_id'=>self::str('Exact capture_id returned by the observation used to choose these coordinates.'),'coordinate_space'=>self::str('screenshot_pixel or css_viewport.',array('enum'=>array('screenshot_pixel','css_viewport'))))),array('events','capture_id','coordinate_space')),self::annotations(false,false,false,true));
        $tools[]=self::tool('browser_keyboard_sequence','Native keyboard sequence','Press keys or insert text through Chrome DevTools native input in an owned tab. Executes directly inside the authorized Browser Agent session; no app-level pre-mutation or side-panel approval gate exists.',self::obj(array_merge($tab,array('events'=>array('type'=>'array','minItems'=>1,'maxItems'=>200,'items'=>$sequence_item))),array('events')),self::annotations(false,false,false,true));

        /* ------------------------------------------------------------------
         * 16.0 execution primitives.
         *
         * These are additions, not replacements: every tool above stays listed
         * and directly callable. What they add is the short path — read an
         * entity and get the preconditions to change it, run an intent without
         * choosing among a hundred names, and ask what is actually left to do.
         * ---------------------------------------------------------------- */
        $tools[]=self::tool('prstudio_observe','Observe entity','Read one entity when its current content is needed for judgment or evidence. Observation is not a mutation prerequisite. Targets: post, page, product, url, option, term, site; anchors[] can measure exact occurrences.',self::obj(array('target'=>self::str('post, page, product, url, option, term or site.',array('enum'=>array('post','page','product','url','option','term','site'))),'id'=>self::integer('Entity ID for post/page/product/term.',1),'url'=>self::str('URL for target=url, or a local URL to resolve to a post.'),'name'=>self::str('Option name for target=option.'),'anchors'=>array('type'=>'array','maxItems'=>25,'items'=>self::str('Exact text whose occurrences should be counted.')),'include_content'=>self::bool('Return the body text. Default true.'),'limit'=>self::integer('Backlog rows for target=site.',1,100)),array(),false),self::annotations(true,false,true,false));
        $tools[]=self::tool('prstudio_command','RpSuite exact structured execution','Execute exact structured operations in the authorized paired browser extension or WordPress. PC filesystem, desktop, shell and isolated browser execution are outside the supported scope. Use browser.studio.page_health, browser.studio.debug_capture, browser.studio.inspect_element, browser.studio.responsive_matrix or browser.studio.site_scan for diagnostics. For repeatable work search prstudio_workflow. Continue the original job handle. ChatGPT is the sole semantic orchestrator. Select the exact tool/capability/operation, domain, entity, targets, arguments, order and verification yourself. If an identifier or argument contract is unknown, use prstudio_capability_search then prstudio_capability_describe before execution. objective is audit context only. Backend validates and executes the exact structured operation; unresolved commands fail without selecting another action. For paired browser discovery use domain=browser/entity=browser/operation=tabs through this command. WordPress connected does not prove Browser online: verify browser evidence. Preserve the returned tab_id and bind subsequent snapshot/find/input to it. For pending results follow the returned next_action on the same task/job and respect poll_after_ms; pending is not failure. On schema errors correct arguments for the same operation; do not ask the user to translate the tool schema. On navigation errors inspect actual URL/tab state/screenshot and diagnose redirect, auth, network or readiness. Never replay an uncertain mutation; read back its effect first. Use native WordPress executors for SEO/metadata/redirects/products and verify persisted provider fields and public output. Creating a product requires its own explicit name; SEO or redirect requests cannot create blank products. Discovery and diagnostics do not complete the requested work. Stop only at a verified terminal result or a concrete user-action blocker.',self::obj(array('objective'=>self::str('Audit context only.'),'domain'=>self::str('Domain of the exact operation.'),'entity'=>self::str('Primary entity.'),'correlation_id'=>self::str('Correlation ID for independent readback.',array('pattern'=>'^corr_[a-f0-9]{32}$')),'operation_kind'=>self::str('Namespace for ambiguous IDs.',array('enum'=>array('capability','workflow','tool'))),'operation'=>self::str('Exact operation ID.'),'facet'=>self::str('Optional specialization hint.'),'goal'=>self::str('Compound goal ID.'),'targets'=>array('type'=>'array','description'=>'Exact IDs, names, URLs or paths.','items'=>array('type'=>array('string','integer','number')),'maxItems'=>5000),'args'=>self::any_object('Arguments from the schema for this operation.'),'commands'=>array('type'=>'array','description'=>'Ordered exact child commands.','items'=>self::any_object('Nested command.'),'maxItems'=>100),'intent'=>self::str('Exact canonical intent.'),'request_id'=>self::str('Reuse the request ID only for a retry.'),'idempotency_key'=>self::str('Same key for a retry of the same mutation.'),'mode'=>self::str('Use read_only for an explicit no-write request.',array('enum'=>array('auto','read_only','inspect','probe','execute'))),'read_only'=>self::bool('Hard no-write lock.'),'work_id'=>self::str('Existing durable work ID.'),'dry_run'=>self::bool('Preview when requested.')),array(),false),self::annotations(false,true,false,true));

        $tools[]=self::tool('prstudio_introspect','RpSuite resident introspection','Diagnostic-only inspection of the single unified local-authority registry. Normal operational requests must use prstudio_command directly; introspection is not a prerequisite and never calls the site.',self::obj(array('query'=>self::str('Optional unified-registry diagnostic query.'),'limit'=>self::integer('Maximum resident matches.',1,100))),self::annotations(true));
        $tools[]=self::tool('prstudio_submit','Submit durable RpSuite work','Persist a complete objective and its resident multi-domain plan without model-side executor discovery. Returns a durable work handle and the next prstudio_command action.',self::obj(array('objective'=>self::str('Complete objective; preserve every workstream and deferred phase.'),'domain'=>self::str('Optional domain hint.'),'entity'=>self::str('Optional entity hint.'),'operation'=>self::str('Optional operation hint.'),'targets'=>array('type'=>'array','items'=>array('type'=>array('string','integer','number')),'maxItems'=>5000),'args'=>self::any_object('Operation arguments.'),'mode'=>self::str('auto, read_only, inspect, probe or execute.',array('enum'=>array('auto','read_only','inspect','probe','execute'))),'read_only'=>self::bool('Hard no-site-write lock.'),'request_id'=>self::str('Optional request identity.'),'idempotency_key'=>self::str('Optional retry identity.')),array('objective'),false),self::annotations(false,true,false,true));
        $tools[]=self::tool('prstudio_job','Read active RpSuite work','Read the current state of the original job, work or resident task without creating new work.',self::obj(array('job_id'=>self::str('Original job UUID, work_* handle or resident task_id returned by an asynchronous call.')),array('job_id')),self::annotations(true));
        $tools[]=self::tool('prstudio_cancel','Cancel RpSuite job/task','Request cancellation of the original identifier. Does not undo effects already dispatched.',self::obj(array('job_id'=>self::str('Job or work identifier.'),'task_id'=>self::str('Browser task identifier.')),array(),false),self::annotations(false,false,true));
        $tools[]=self::tool('prstudio_recover','Inspect or reconcile interrupted RpSuite work','Use workflow_status with args.request_id to inspect a workflow across chats, or workflow_resume to continue it. Use work_status for work_id and finalize_redirect for pending Rank Math redirects.',self::obj(array('job_id'=>self::str('Original job identifier.'),'task_id'=>self::str('Original browser task identifier.'),'work_id'=>self::str('Original work handle.'),'objective'=>self::str('Audit context only.'),'operation'=>self::str('Exact lifecycle/inspection operation.'),'domain'=>self::str(),'entity'=>self::str(),'args'=>self::any_object(),'read_only'=>self::bool('No write lock.')),array(),false),self::annotations(false,true,false,true));
        $tools[]=self::tool('prstudio_do','Do / Hot Arsenal','RpSuite 2.0.0 compatibility dispatcher behind prstudio_command. Give it the user intent and arguments: it resolves the precompiled action/capability/workflow/skill arsenal server-side and executes the selected target in this same MCP turn. No capability/workflow/skill search or describe round-trip is required. It may create, update, publish, overwrite or delete according to the resolved authorized operation.',self::obj(array('intent'=>self::str('What to do, e.g. screenshot, navigate, replace_text, backlog.'),'target'=>self::str('Main object: a URL, a selector or an ID.'),'params'=>self::any_object('Extra arguments passed to the resolved tool.'),'lane_handle'=>self::str('Lane handle from prstudio_context_open.'),'write_token'=>self::str('Optional compatibility precondition token; never required by prstudio_do routing.'),'dry_run'=>self::bool('Preview without applying.')),array(),false),self::annotations(false,true,false,true));
        $tools[]=self::tool('prstudio_backlog','What is left to do','List work that is genuinely outstanding on this site, drawn from the interventions ledger. Items already applied or previously rejected are excluded on purpose, which is what stops a session from re-proposing the same optimisations on the same pages. Use it at the start of a session instead of a cold audit.',self::obj(array('entity_key'=>self::str('Optional prefix filter, e.g. post: or url:example.com.'),'impact'=>self::str('Optional impact filter.',array('enum'=>array('critical','high','medium','low','unknown'))),'limit'=>self::integer('Maximum rows.',1,200)),array(),false),self::annotations(true));
        $tools[]=self::tool('prstudio_intervention_record','Record an intervention','Write one entry into the interventions ledger so this work is not proposed again. Record applied after a verified change, rejected when the user declines, reverted when a change is undone. This is what gives the site a memory of what has been done, as opposed to what has been seen.',self::obj(array('entity_type'=>self::str('post, url, product, option, term or site.'),'entity_id'=>self::str('ID or URL of the entity.'),'intervention_key'=>self::str('Stable slug for the change, e.g. meta_description or image_alt_text.'),'state'=>self::str('applied, rejected, reverted, superseded, failed or proposed.',array('enum'=>array('applied','rejected','reverted','superseded','failed','proposed'))),'summary'=>self::str('One line describing the change.'),'impact'=>self::str('critical, high, medium, low or unknown.',array('enum'=>array('critical','high','medium','low','unknown'))),'evidence_ref'=>self::str('Artifact, job or correlation reference proving the effect.')),array('entity_type','entity_id','intervention_key','state'),false),self::annotations(false,false,true));
        $tools[]=self::tool('prstudio_flow','PR Studio flow','Execute an ordered deterministic sequence of typed tools and/or capability IDs locally in one MCP turn. It may create, update, publish, overwrite or delete according to its steps; no app-level risk/anti-crash/human-confirmation gate is inserted.',self::obj(array('steps'=>array('type'=>'array','minItems'=>1,'maxItems'=>100,'items'=>self::any_object('Step: tool or capability, arguments, optional save_as.')),'stop_on_error'=>self::bool('Stop at first failed step. Default true.'),'lane_handle'=>self::str('Lane handle reused by every step.'),'work_id'=>self::str('Optional compatibility work/session correlation ID; not an execution prerequisite.')),array('steps'),false),self::annotations(false,true,false,true));
        $tools[]=self::tool('prstudio_workflow','Workflow contract discovery','Inspect cataloged workflow contracts. To execute an exact selected workflow use prstudio_command with operation equal to its workflow ID and operation_kind=workflow; there is no second public execution entry. Catalog membership does not prove every phase works in the installed environment. ChatGPT chooses the sequence, preserves original handles, and verifies each effect before the next dependent write. Unknown or uncertain outcomes must stop continuation; never replay a mutation to discover its effect.',self::obj(array('action'=>self::str('search, describe, catalog or validate. Execution always uses prstudio_command.',array('enum'=>array('search','describe','catalog','validate'))),'query'=>self::str('Search text for action=search.'),'workflow_id'=>self::str('Canonical workflow id for describe/validate.'),'domain'=>self::str('Optional domain filter.'),'wave'=>self::integer('Optional workflow wave.',1,10),'risk_class'=>self::str('Optional risk filter, e.g. low, medium, high or critical.'),'browser_requirement'=>self::str('Optional browser filter, e.g. none, optional or required.'),'execution_mode'=>self::str('Optional execution-mode filter.'),'offset'=>self::integer('Pagination offset for catalog/search.',0),'limit'=>self::integer('Maximum search/catalog results per page.',1,100),'inputs'=>self::any_object('Workflow inputs shared with compatible phase schemas.'),'phase_arguments'=>self::any_object('Per-phase argument overrides keyed by phase id.'),'dry_run'=>self::bool('Compile and return the plan without executing.'),'continue_after_decision'=>self::bool('Deprecated compatibility flag. RpSuite 2.0.0 treats decision metadata as advisory and does not pause an authenticated requested run for a second model turn.'),'stop_on_error'=>self::bool('Stop after the first failed phase. Default true.'),'lane_handle'=>self::str('Optional existing lane handle.'),'work_id'=>self::str('Optional compatibility correlation/session id; not a mutation prerequisite.')),array('action'),false),self::annotations(true,false,true,false));
        $tools[]=self::tool('prstudio_tool_manual','Tool manual','Return the complete operating guidance for one tool: full description, argument notes, safety annotations and input schema. Tool descriptions in the listing are deliberately one line so the whole surface fits in context; this is where the detail lives. Call with no arguments for the index.',self::obj(array('tool'=>self::str('Exact tool name. Omit for the index.')),array(),false),self::annotations(true));

        /* ------------------------------------------------------------------
         * Research radar (2026-08-19, arXiv week 13-19 August).
         * ~40 token sul Law 9 budget; ammesso in tools_within_budget dopo i
         * router essenziali. Classifica i paper arXiv recenti sui 6
         * sottosistemi della suite e propone i contributi migliori.
         * ---------------------------------------------------------------- */
        $tools[]=self::tool('prstudio_research_radar','Research radar','Scan recent arXiv work and propose suite contributions.',self::obj(array('category'=>self::str('arXiv category.'),'window_days'=>self::integer('Lookback days.'),'limit'=>self::integer('Max papers.')),array(),false),self::annotations(true));
        foreach($tools as &$definition){if(($definition['name']??'')==='prstudio_cancel')$definition['inputSchema']['anyOf']=array(array('required'=>array('job_id')),array('required'=>array('task_id')));if(($definition['name']??'')==='prstudio_recover')$definition['inputSchema']['anyOf']=array(array('required'=>array('job_id')),array('required'=>array('task_id')),array('required'=>array('work_id')),array('required'=>array('operation')));}unset($definition);
        return $tools;
    }

    private static function tool_by_name(string $name): ?array {
        self::tools();
        return self::$tools_by_name[$name] ?? null;
    }

    /**
     * Arguments accepted at call time but not advertised in the listing.
     *
     * These are compatibility and transport concerns, not part of any tool's
     * contract. Schemas here are strict (additionalProperties=false), so
     * without this allowlist a 15.x client passing lane_token would be rejected
     * with "Unknown argument" — an upgrade must never break a working client.
     */
    private const COMPAT_ARGS = array(
        'lane_token', 'request_id', 'requestId',
        'write_token', 'wait_seconds', 'idempotency_key', 'dry_run', '_prstudio_correlation_id',
    );

    private static function validate_basic(array $args,array $schema) {
        // Compatibility and transport arguments are validated by their own
        // handlers, not by the per-tool schema, so they are set aside first.
        foreach ( self::COMPAT_ARGS as $key ) { unset( $args[ $key ] ); }
        foreach ( array_keys( $args ) as $key ) {
            if ( is_string( $key ) && str_starts_with( $key, '_prstudio_' ) ) { unset( $args[ $key ] ); }
        }
        $error = self::validate_schema_value( $args, $schema, '$' );
        return $error ?: true;
    }

    private static function validate_schema_value( $value, array $schema, string $path ) {
        if ( isset( $schema['anyOf'] ) && is_array( $schema['anyOf'] ) ) {
            $matched = false;
            foreach ( $schema['anyOf'] as $branch ) {
                if ( ! is_array( $branch ) ) { continue; }
                if ( null === self::validate_schema_value( $value, $branch, $path ) ) { $matched = true; break; }
            }
            if ( ! $matched ) {
                return new WP_Error( 'invalid_arguments', 'Arguments at ' . $path . ' must match one permitted schema.', array( 'status'=>400, 'path'=>$path, 'constraint'=>'anyOf' ) );
            }
        }
        $type_raw = $schema['type'] ?? '';
        $types = array();
        if ( is_string( $type_raw ) && '' !== $type_raw ) {
            $types = array( $type_raw );
        } elseif ( is_array( $type_raw ) ) {
            foreach ( $type_raw as $candidate ) {
                if ( is_string( $candidate ) && '' !== $candidate ) { $types[] = $candidate; }
            }
            $types = array_values( array_unique( $types ) );
        }
        if ( $types ) {
            $ok = false;
            foreach ( $types as $type ) {
                $type_ok = match ( $type ) {
                    'object' => is_array( $value ) && ( array() === $value || ! self::is_list( $value ) ),
                    'array' => is_array( $value ) && ( array() === $value || self::is_list( $value ) ),
                    'string' => is_string( $value ),
                    'integer' => is_int( $value ),
                    'number' => is_int( $value ) || is_float( $value ),
                    'boolean' => is_bool( $value ),
                    'null' => null === $value,
                    default => true,
                };
                if ( $type_ok ) { $ok = true; break; }
            }
            if ( ! $ok ) {
                $expected = implode( '|', $types );
                return new WP_Error( 'invalid_arguments', 'Invalid type at ' . $path . '; expected ' . $expected . '.', array( 'status'=>400, 'path'=>$path, 'expected_type'=>$types ) );
            }
        }
        if ( isset( $schema['enum'] ) && is_array( $schema['enum'] ) && ! in_array( $value, $schema['enum'], true ) ) {
            return new WP_Error( 'invalid_arguments', 'Invalid enum value at ' . $path . '.', array( 'status'=>400, 'path'=>$path, 'allowed'=>$schema['enum'] ) );
        }
        if ( is_string( $value ) ) {
            if ( isset( $schema['minLength'] ) && strlen( $value ) < (int) $schema['minLength'] ) { return new WP_Error( 'invalid_arguments', 'String too short at ' . $path . '.', array( 'status'=>400, 'path'=>$path ) ); }
            if ( isset( $schema['maxLength'] ) && strlen( $value ) > (int) $schema['maxLength'] ) { return new WP_Error( 'invalid_arguments', 'String too long at ' . $path . '.', array( 'status'=>400, 'path'=>$path ) ); }
            if ( isset( $schema['pattern'] ) && is_string( $schema['pattern'] ) && @preg_match( '/' . str_replace( '/', '\\/', $schema['pattern'] ) . '/u', $value ) !== 1 ) { return new WP_Error( 'invalid_arguments', 'String pattern mismatch at ' . $path . '.', array( 'status'=>400, 'path'=>$path ) ); }
        }
        if ( is_int( $value ) || is_float( $value ) ) {
            if ( isset( $schema['minimum'] ) && $value < $schema['minimum'] ) { return new WP_Error( 'invalid_arguments', 'Value below minimum at ' . $path . '.', array( 'status'=>400, 'path'=>$path ) ); }
            if ( isset( $schema['maximum'] ) && $value > $schema['maximum'] ) { return new WP_Error( 'invalid_arguments', 'Value above maximum at ' . $path . '.', array( 'status'=>400, 'path'=>$path ) ); }
        }
        if ( in_array( 'array', $types, true ) && is_array( $value ) && ( array() === $value || self::is_list( $value ) ) ) {
            if ( isset( $schema['minItems'] ) && count( $value ) < (int) $schema['minItems'] ) { return new WP_Error( 'invalid_arguments', 'Too few items at ' . $path . '.', array( 'status'=>400, 'path'=>$path ) ); }
            if ( isset( $schema['maxItems'] ) && count( $value ) > (int) $schema['maxItems'] ) { return new WP_Error( 'invalid_arguments', 'Too many items at ' . $path . '.', array( 'status'=>400, 'path'=>$path ) ); }
            $item_schema = is_array( $schema['items'] ?? null ) ? $schema['items'] : array();
            if ( $item_schema ) { foreach ( $value as $i=>$item ) { $e=self::validate_schema_value( $item, $item_schema, $path . '[' . $i . ']' ); if ( $e ) return $e; } }
        }
        if ( ( !$types || in_array( 'object', $types, true ) ) && is_array( $value ) && ( array() === $value || ! self::is_list( $value ) ) ) {
            $properties = is_array( $schema['properties'] ?? null ) ? $schema['properties'] : array();
            foreach ( (array) ( $schema['required'] ?? array() ) as $required ) { if ( ! array_key_exists( $required, $value ) ) return new WP_Error( 'invalid_arguments', 'Missing required argument: ' . $path . '.' . $required, array( 'status'=>400, 'path'=>$path . '.' . $required ) ); }
            if ( false === ( $schema['additionalProperties'] ?? true ) ) { foreach ( array_keys( $value ) as $key ) { if ( ! array_key_exists( $key, $properties ) ) return new WP_Error( 'invalid_arguments', 'Unknown argument: ' . $path . '.' . $key, array( 'status'=>400, 'path'=>$path . '.' . $key ) ); } }
            foreach ( $properties as $key=>$property_schema ) { if ( array_key_exists( $key, $value ) && is_array( $property_schema ) ) { $e=self::validate_schema_value( $value[$key], $property_schema, $path . '.' . $key ); if ( $e ) return $e; } }
        }
        return null;
    }

    private static function canonical_browser_action(string $action): string {
        $action=trim($action);
        if('puppeteer_screenshot'===$action||'puppeteer_page_screenshot'===$action)return 'playwright_screenshot_page';
        if('puppeteer_screenshot_element'===$action)return 'playwright_screenshot_element';
        if('puppeteer_new_page'===$action)return 'playwright_new_page';
        if(in_array($action,array('resize','set_viewport_size','set_viewport','viewport','browser_viewport'),true))return 'playwright_set_viewport';
        if(in_array($action,array('capture_baseline','visual_baseline'),true))return 'playwright_capture_baseline';
        if('responsive_matrix'===$action)return 'playwright_responsive_matrix';
        if('baseline_audit'===$action)return 'playwright_baseline_audit';
        if(str_starts_with($action,'puppeteer_'))return 'playwright_'.substr($action,10);
        return $action;
    }

    private static function browser_dispatch(string $action,array $args=array()) {
        $requested_action=$action;$action=self::canonical_browser_action($action);
        $restricted_emulation=in_array($action,array('playwright_set_locale','playwright_set_timezone'),true);
        $mixed_environment='playwright_emulate_media'===$action&&'render_environment'===($args['mode']??'')
            && (array_key_exists('locale',$args)||array_key_exists('timezone',$args)||array_key_exists('timezone_id',$args));
        if($restricted_emulation||$mixed_environment){
            return new WP_Error('emulation_internationalization_unavailable','Chromium reserves locale and time zone overrides for trusted DevTools clients.',array('status'=>409,'retryable'=>false,'executed'=>false,'mutated'=>false));
        }
        // S25: browser.navigate's public `target` is an URL, not a Browser
        // provider token. Translate it before provider selection and before the
        // Bridge strips its own provider hint, otherwise the request returns null.
        if('playwright_goto'===$action && empty($args['url']) && is_string($args['target']??null)
            && preg_match('#^https?://#i',$args['target']) && filter_var($args['target'],FILTER_VALIDATE_URL)){
            $args['url']=$args['target'];
            unset($args['target']);
        }
        if(!empty($args['_client_id']))$args['_mcp_owner_hash']=self::owner_hash(array('client_id'=>$args['_client_id']));
        if($requested_action!==$action)$args['_prstudio_action_alias']=$requested_action;

        $target=sanitize_key((string)($args['browser_target']??($args['target']??'')));
        $studio_page = 'local_studio_run' === $action && PRSTUDIO_UC_Command_Compiler::is_browser_studio_page_operation((string)($args['operation'] ?? ''));
        if (in_array($target,array('lab','local','playwright','isolated'),true) || ('local_studio_run' === $action && !$studio_page)) {
            return new WP_Error('prstudio_browser_local_retired','Use the paired RpSuite browser extension for browser actions.',array('status'=>409,'action'=>$action,'allowed_target'=>'live'));
        }

        if(!class_exists('PRSTUDIO_UC_Bridge'))return new WP_Error('browser_unavailable','Browser bridge unavailable.',array('status'=>503));
        if ('' === $target || $studio_page) $args['browser_target'] = $target ?: 'live';
        if(!isset($args['sync_wait_seconds']))$args['sync_wait_seconds']=in_array($action,array('prstudio_command','playwright_flow','browserking_agent_prompt'),true)?9:5;
        return PRSTUDIO_UC_Bridge::dispatch(null,$args,$studio_page ? array('action'=>$action,'read_only'=>true) : array('action'=>$action));
    }
    private static function typed_browser_tool_for_action(string $action): string {
        $action=self::canonical_browser_action($action);
        $map=array(
            'playwright_adopt_tabs'=>'browser_adopt_tabs','local_studio_run'=>'local_studio','playwright_new_page'=>'browser_open','playwright_close_page'=>'browser_close',
            'playwright_goto'=>'browser_navigate','playwright_go_back'=>'browser_back','playwright_go_forward'=>'browser_forward','playwright_reload'=>'browser_reload',
            'playwright_wait_for_selector'=>'browser_wait','playwright_wait_for_url'=>'browser_wait','playwright_wait_for_load_state'=>'browser_wait',
            'playwright_locator_snapshot'=>'browser_snapshot','playwright_dom_snapshot'=>'browser_dom','playwright_accessibility_snapshot'=>'browser_accessibility',
            'playwright_click'=>'browser_click','playwright_double_click'=>'browser_double_click','playwright_hover'=>'browser_hover','playwright_focus'=>'browser_focus',
            'playwright_select_text'=>'browser_select_text','playwright_fill'=>'browser_fill','playwright_type'=>'browser_type','playwright_press'=>'browser_press','playwright_select_option'=>'browser_select',
            'playwright_check'=>'browser_check','playwright_uncheck'=>'browser_check','playwright_scroll'=>'browser_scroll','playwright_screenshot_page'=>'browser_screenshot',
            'playwright_content'=>'browser_extract','playwright_network_idle_report'=>'browser_network','playwright_console_report'=>'browser_console','playwright_page_errors'=>'browser_page_errors',
            'playwright_launch_chrome'=>'browser_launch','playwright_launch_chromium'=>'browser_launch','playwright_tap'=>'browser_tap','playwright_blur'=>'browser_blur',
            'playwright_drag_and_drop'=>'browser_drag','playwright_screenshot_element'=>'browser_screenshot_element','computed_styles'=>'browser_computed_styles','headers'=>'browser_headers',
            'playwright_accessibility_scan'=>'browser_accessibility_scan','playwright_core_web_vitals'=>'browser_core_web_vitals','playwright_service_workers'=>'browser_service_workers',
            'playwright_dialog_accept'=>'browser_dialog','playwright_dialog_dismiss'=>'browser_dialog','playwright_set_viewport'=>'browser_viewport','verify_url'=>'browser_verify_url',
            'playwright_capture_baseline'=>'browser_capture_baseline','playwright_compare_baseline'=>'browser_compare_baseline','playwright_pdf'=>'browser_pdf',
            'playwright_wait_for_response'=>'browser_wait_network','playwright_wait_for_request'=>'browser_wait_network','playwright_set_geolocation'=>'browser_geolocation',
            'playwright_set_locale'=>'browser_locale','playwright_set_timezone'=>'browser_timezone','playwright_set_offline'=>'browser_offline','playwright_start_trace'=>'browser_trace',
            'playwright_stop_trace'=>'browser_trace','playwright_start_har'=>'browser_har','playwright_stop_har'=>'browser_har','playwright_lighthouse_audit'=>'browser_lighthouse',
            'playwright_link_crawl'=>'browser_link_crawl','playwright_sitemap_crawl'=>'browser_sitemap_crawl','playwright_responsive_matrix'=>'browser_responsive_matrix',
            'playwright_observation_bundle'=>'browser_observation_bundle','playwright_social_snapshot'=>'browser_social_snapshot','playwright_pointer_sequence'=>'browser_pointer_sequence',
            'playwright_keyboard_sequence'=>'browser_keyboard_sequence'
        );
        return (string)($map[$action]??'');
    }

    private static function browser_contract(string $action): ?array {
        $action=self::canonical_browser_action($action);
        if(str_starts_with($action,'search_console_')) return array('action'=>$action,'executor'=>'browser_agent','route'=>'/frontend-manage','description'=>'Search Console Browser Agent operation');
        // Composite baseline audit is a resident Browser Agent action even when
        // an older generated contract shard predates it. Keep it executable from
        // the single public command plane without forcing model-side discovery.
        if('playwright_baseline_audit'===$action) return array('action'=>$action,'executor'=>'browser_agent','route'=>'/frontend-manage','description'=>'Atomic read-only visual/performance baseline audit');
        return class_exists('PRSTUDIO_UC_Contract')?PRSTUDIO_UC_Contract::by_action('/frontend-manage',$action):null;
    }
    private static function browser_actions_search(array $args): array {
        $raw=strtolower(trim((string)($args['query']??'')));
        // Puppeteer is a technical compatibility spelling, not a natural-language
        // translation. Human-language equivalence belongs to the shared lexicon.
        $q=str_replace('puppeteer','playwright',$raw);
        $limit=max(1,min(50,(int)($args['limit']??20)));$scored=array();$seen=array();
        if(!class_exists('PRSTUDIO_UC_Action_Lexicon')){
            $lexicon_path=defined('PRSTUDIO_UC_DIR')?rtrim((string)PRSTUDIO_UC_DIR,"/\\").'/includes/class-prstudio-uc-action-lexicon.php':__DIR__.'/class-prstudio-uc-action-lexicon.php';
            if(is_readable($lexicon_path))require_once $lexicon_path;
        }
        $lexicon_ready=class_exists('PRSTUDIO_UC_Action_Lexicon');
        $query_normalized=$lexicon_ready?PRSTUDIO_UC_Action_Lexicon::normalize_text($q):trim(str_replace(array('_','-'),' ',$q));
        $query_concepts=$lexicon_ready?PRSTUDIO_UC_Action_Lexicon::query_concepts($q):array();
        $query_keys=$lexicon_ready?PRSTUDIO_UC_Action_Lexicon::concept_keys($query_concepts):array();
        foreach(PRSTUDIO_UC_Contract::domain_actions('browser') as $meta){
            if('browser_agent'!==(string)($meta['executor']??''))continue;
            $action=self::canonical_browser_action((string)($meta['action']??''));
            if(isset($seen[$action]))continue;
            $desc=(string)($meta['description']??'');$tool=(string)($meta['tool_name']??'');$score=0;
            $typed_tool=self::typed_browser_tool_for_action($action);
            if(''===$raw){
                $score=1;
            }elseif($lexicon_ready){
                $action_normalized=PRSTUDIO_UC_Action_Lexicon::normalize_text($action);
                $tool_normalized=PRSTUDIO_UC_Action_Lexicon::normalize_text($tool);
                $typed_normalized=PRSTUDIO_UC_Action_Lexicon::normalize_text($typed_tool);
                if($query_normalized===$action_normalized||(''!==$tool_normalized&&$query_normalized===$tool_normalized)||(''!==$typed_normalized&&$query_normalized===$typed_normalized)){
                    $score=120;
                }elseif($query_concepts){
                    $action_concepts=PRSTUDIO_UC_Action_Lexicon::query_concepts($action);
                    $description_concepts=PRSTUDIO_UC_Action_Lexicon::query_concepts($desc);
                    $tool_concepts=PRSTUDIO_UC_Action_Lexicon::query_concepts(trim($tool.' '.$typed_tool));
                    $candidate_concepts=array_merge($action_concepts,$description_concepts,$tool_concepts);
                    $candidate_keys=PRSTUDIO_UC_Action_Lexicon::concept_keys($candidate_concepts);
                    if(PRSTUDIO_UC_Action_Lexicon::equivalent($action_concepts,$query_concepts)||PRSTUDIO_UC_Action_Lexicon::equivalent($tool_concepts,$query_concepts)){
                        $score=105;
                    }elseif(PRSTUDIO_UC_Action_Lexicon::covers($action_concepts,$query_concepts)||PRSTUDIO_UC_Action_Lexicon::covers($tool_concepts,$query_concepts)){
                        $score=90;
                    }elseif(PRSTUDIO_UC_Action_Lexicon::covers($description_concepts,$query_concepts)){
                        $score=70;
                    }elseif(PRSTUDIO_UC_Action_Lexicon::covers($candidate_concepts,$query_concepts)){
                        $score=60;
                    }else{
                        $overlap=count(array_intersect($query_keys,$candidate_keys));
                        if($overlap>0)$score=20+(int)round(35*$overlap/max(1,count($query_keys)));
                    }
                }
            }
            if($score<1)continue;
            if(''!==$typed_tool)$score+=5;
            $aliases=str_starts_with($action,'playwright_')?array('puppeteer_'.substr($action,11)):array();
            $item=array('action'=>$action,'aliases'=>$aliases,'description'=>$desc,'read_only'=>(bool)($meta['read_only']??false),'destructive'=>(bool)($meta['destructive']??false),'input_schema'=>$meta['input_schema']??array(),'executor'=>'browser_agent');
            if(''!==$typed_tool){$item['tier']='typed';$item['canonical_tool']=$typed_tool;}else{$item['tier']='advanced';}$item['generic_dispatch_supported']=true;
            $scored[]=array('score'=>$score,'item'=>$item);$seen[$action]=true;
        }
        // Preserve the Search Console fallback: GSC/Google/Search Console are
        // technical provider aliases and remain independent from language scoring.
        foreach(array('search_console_sites','search_console_search_analytics','search_console_sitemaps','search_console_url_inspection','search_console_request_indexing') as $action){
            if(isset($seen[$action]))continue;$score=(''===$q||str_contains($action,$q)||str_contains($q,'google')||str_contains($q,'gsc')||str_contains($q,'search console'))?20:0;
            if($score)$scored[]=array('score'=>$score,'item'=>array('action'=>$action,'aliases'=>array(),'description'=>'Browser-first Google Search Console operation.','read_only'=>'search_console_request_indexing'!==$action,'destructive'=>false,'executor'=>'browser_agent'));
        }
        usort($scored,static fn($a,$b)=>$b['score']<=>$a['score'] ?: strcmp((string)$a['item']['action'],(string)$b['item']['action']));
        $items=array_map(static fn($row)=>$row['item'],array_slice($scored,0,$limit));
        return array('count'=>count($items),'items'=>$items,'query'=>$raw,'query_normalized'=>$query_normalized,'browser_first'=>true,'puppeteer_aliases_normalized_to_playwright'=>true,'generic_dispatch_roundtrip_required'=>false);
    }



    private static function flow_value($value,array $vars){
        if(is_array($value)){foreach($value as $k=>$v)$value[$k]=self::flow_value($v,$vars);return $value;}
        if(!is_string($value)||!preg_match('/^\$\{([A-Za-z0-9_.-]+)\}$/',$value,$m))return $value;
        $parts=explode('.',$m[1]);$root=array_shift($parts);if(!array_key_exists($root,$vars))return $value;$current=$vars[$root];
        foreach($parts as $part){if(is_array($current)&&array_key_exists($part,$current)){$current=$current[$part];continue;}return $value;}
        return $current;
    }
    private static function flow_error_row(int $index,string $name,WP_Error $error,float $started,int $attempt=1):array{
        return array('index'=>$index,'name'=>$name,'ok'=>false,'attempt'=>$attempt,'duration_ms'=>round((microtime(true)-$started)*1000,3),'error'=>array('code'=>$error->get_error_code(),'message'=>$error->get_error_message(),'data'=>$error->get_error_data()));
    }
    /** Normalize the control outcome without pretending that "a tool returned" means success. */
    private static function flow_result_status($value): string {
        if(is_wp_error($value))return 'technical_error';
        if(!is_array($value))return '';
        foreach(array('_control_outcome','control_outcome') as $key){if(is_array($value[$key]??null)&&isset($value[$key]['status']))return strtolower((string)$value[$key]['status']);}
        if(isset($value['status'])&&is_scalar($value['status']))return strtolower((string)$value['status']);
        if(is_array($value['result']??null))return self::flow_result_status($value['result']);
        return '';
    }
    private static function flow_result_has_evidence($value): bool {
        if(!is_array($value)||empty($value)||is_wp_error($value))return false;
        if(array_key_exists('ok',$value)&&false===$value['ok'])return false;
        if(!empty($value['error'])||!empty($value['degraded']))return false;
        if(!empty($value['continuation_required']))return false;
        $status=self::flow_result_status($value);
        if(in_array($status,array('queued','running','waiting','waiting_external','failed','error','blocked','degraded'),true))return false;
        // Transport handles, counts, control flags and arbitrary data envelopes
        // are never independent evidence of execution effects.
        $artifact=is_array($value['artifact']??null)?$value['artifact']:array();
        if(!empty($artifact['artifact_id'])&&preg_match('/^[a-f0-9]{64}$/i',(string)($artifact['sha256']??'')))return true;
        foreach(array('dom','html','snapshot','visual_evidence','metrics','screenshot') as $key){
            if(array_key_exists($key,$value)&&is_array($value[$key])&&!empty($value[$key]))return true;
            if(in_array($key,array('dom','html'),true)&&isset($value[$key])&&is_string($value[$key])&&''!==trim($value[$key]))return true;
        }
        if(!empty($value['evidence'])&&is_array($value['evidence'])){
            $e=$value['evidence'];
            if(!empty($e['artifact_id'])&&preg_match('/^[a-f0-9]{64}$/i',(string)($e['sha256']??'')))return true;
        }
        if(is_array($value['result']??null)&&self::flow_result_has_evidence($value['result']))return true;
        if(is_array($value['data']??null)&&self::flow_result_has_evidence($value['data']))return true;
        return false;
    }
    /** Evidence from the exact trusted native read result, never from an arbitrary verified flag.
     * These narrow adapters attest a read observation, not a workflow's business outcome. */
    private static function flow_native_read_evidence(array $step,$value): bool {
        if(($step['kind']??'')!=='capability'||($step['write']??null)!==false||($step['read_only']??null)!==true||!is_array($value))return false;
        $targets=array(
            'legacy.data-storage.files-manage.read'=>array('/files-manage','read'),
            'legacy.content-seo.global-search.search-files'=>array('/global-search','search_files'),
            'legacy.data-storage.files-manage.audit-verify'=>array('/files-manage','audit_verify'),
            'legacy.data-storage.files-manage.audit-status'=>array('/files-manage','audit_status'),
        );
        $target=$targets[$step['name']??'']??null;
        if(!$target||($value['ok']??null)!==true||($value['terminal']??null)!==true||($value['status']??'')!=='completed'||($value['fast_path']??null)!==true||($value['verification']['ok']??null)!==true)return false;
        $receipt=$value['result']??null;
        if(!is_array($receipt)||($receipt['route']??'')!==$target[0]||($receipt['action']??'')!==$target[1]||
           !in_array($receipt['provider']??'',array('wordpress_native','prstudio_complete_native'),true)||
           ($receipt['executed']??null)!==true||($receipt['mutated']??null)!==false||($receipt['verified']??null)!==true||
           ($receipt['verification_receipt']['ok']??null)!==true)return false;
        $data=$receipt['result']??null;$args=$step['arguments']??null;
        if(!is_array($data)||!is_array($args))return false;
        foreach(array($value,$receipt,$data) as $node){
            foreach(array('dry_run','simulation','degraded','continuation_required','client_continuation','error') as $flag){
                if(!empty($node[$flag]))return false;
            }
        }
        if($target[1]==='audit_status'){
            return ($receipt['provider']??'')==='prstudio_complete_native'
                && is_string($args['audit_id']??null)
                && class_exists('PRSTUDIO_UC_File_Audit_State')
                && PRSTUDIO_UC_File_Audit_State::verify_status_receipt($args['audit_id'],$data);
        }
        if($target[1]==='audit_verify'){
            $control=$data['_control_outcome']??array();
            return ($receipt['provider']??'')==='prstudio_complete_native'
                && is_string($args['audit_id']??null)&&$args['audit_id']!==''&&($data['audit_id']??null)===$args['audit_id']
                && ($data['verified']??null)===true&&($data['added']??null)===array()
                && ($data['removed']??null)===array()&&($data['changed']??null)===array()
                && ($control['executed']??null)===true&&($control['mutated']??null)===false
                && ($control['verified']??null)===true&&($control['reason']??'')==='file_audit_verify';
        }
        // Deliberately fail closed for paged, redacted, aliased or inconsistent reads.
        // For search, independently derive every match from a full single-file read.
        $path=$args['path']??null;
        if(!is_string($path)||$path===''||!class_exists('WPAIB_Files'))return false;
        try{
            $page=$target[1]==='read'?$data:WPAIB_Files::read_file($path,0,98304);
            if(!is_array($page)||($page['path']??null)!==$path||($page['complete']??null)!==true||
               ($page['consistent']??null)!==true||($page['redacted']??null)!==false||($page['encoding']??null)!=='utf-8'||
               ($page['offset']??null)!==0||!is_string($page['content']??null))return false;
            $content=$page['content'];$digest=hash('sha256',$content);
            if(($page['size']??null)!==strlen($content)||($page['bytes']??null)!==strlen($content)||
               ($page['sha256']??null)!==$digest||($page['page_sha256']??null)!==$digest||($page['delivered_sha256']??null)!==$digest)return false;
            $actual=WPAIB_Files::hash_path($path);
            if(!is_array($actual)||($actual['path']??null)!==$path||($actual['sha256']??null)!==$digest||($actual['is_link']??null)!==false)return false;
            if($target[1]==='read'){
                return (int)($args['offset']??0)===0&&($args['length']??strlen($content))>=strlen($content);
            }
            $query=$args['search']??null;$limit=$args['limit']??100;
            if(!is_string($query)||trim($query)===''||($data['query']??null)!==trim($query)||
               !array_key_exists('next_cursor',$data)||$data['next_cursor']!==null||!is_array($data['matches']??null)||
               !is_int($limit)||$limit<1||(int)($args['cursor']??0)!==0)return false;
            // Accept only an explicitly allowed extension and complete, bounded search.
            $extensions=$args['extensions']??array();$ext=strtolower(pathinfo($path,PATHINFO_EXTENSION));
            if(!is_array($extensions)||!in_array($ext,$extensions,true))return false;
            $expected=array();$query=trim($query);
            foreach(explode("\n",$content) as $i=>$line){
                if(stripos($line,$query)===false)continue;
                $expected[]=array('path'=>$path,'line'=>$i+1,'excerpt'=>trim(function_exists('mb_substr')?mb_substr($line,0,500):substr($line,0,500)));
            }
            return count($expected)<min(300,$limit)&&$expected===$data['matches'];
        }catch(Throwable $e){return false;}
    }

    private static function flow_retryable($value): bool {
        if(is_wp_error($value)){
            $data=(array)$value->get_error_data();if(!empty($data['retryable']))return true;
            $hay=strtolower($value->get_error_code().' '.$value->get_error_message());return (bool)preg_match('/(?:timeout|timed out|temporar|429|rate.?limit|connection|network|busy|locked|unavailable|gateway)/',$hay);
        }
        if(!is_array($value))return false;
        if(!empty($value['retryable']))return true;
        if(is_array($value['error']??null)&&!empty($value['error']['retryable']))return true;
        $status=self::flow_result_status($value);return in_array($status,array('technical_error','timeout','temporarily_unavailable','rate_limited'),true);
    }
    private static function flow_phase_invalid_reason($value): string {
        if(is_wp_error($value))return 'technical_error';
        if(null===$value||false===$value)return 'empty_or_false_result';
        if(is_array($value)){
            if(empty($value))return 'empty_result';
            if(array_key_exists('ok',$value)&&false===$value['ok'])return 'explicit_ok_false';
            if(!empty($value['degraded']))return 'degraded_result';
            if(!empty($value['continuation_required']))return 'continuation_required';
            if(array_key_exists('terminal',$value)&&false===$value['terminal'])return 'non_terminal_result';
            if(array_key_exists('complete',$value)&&false===$value['complete'])return 'incomplete_result';
            foreach(array('verified','effectVerified','effect_verified','application_effect_verified','postcondition_verified') as $key){
                if(array_key_exists($key,$value)&&false===$value[$key])return 'verification_false:'.$key;
            }
            if(is_array($value['verification']??null)&&array_key_exists('ok',$value['verification'])&&false===$value['verification']['ok'])return 'verification_false:verification.ok';
            if(is_array($value['_control_outcome']??null)){
                $control=$value['_control_outcome'];
                if(array_key_exists('executed',$control)&&false===$control['executed'])return 'control_not_executed';
                if(array_key_exists('verified',$control)&&false===$control['verified'])return 'verification_false:control.verified';
                if(!empty($control['continuation_required']))return 'control_continuation_required';
            }
            if(is_array($value['control_outcome']??null)){
                $control=$value['control_outcome'];
                if(array_key_exists('executed',$control)&&false===$control['executed'])return 'control_not_executed';
                if(array_key_exists('verified',$control)&&false===$control['verified'])return 'verification_false:control.verified';
            }
            if(is_array($value['result']??null)){
                $nested=self::flow_phase_invalid_reason($value['result']);
                if(''!==$nested)return 'nested:'.$nested;
            }
        }
        return '';
    }
    private static function flow_pending_handle($value): array {
        if(!is_array($value))return array();
        foreach(array('task_id'=>'browser_task','job_id'=>'gateway_job') as $key=>$kind){
            if(isset($value[$key])&&is_scalar($value[$key])){
                $id=trim((string)$value[$key]);
                if(preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{7,127}$/',$id))
                    return array('kind'=>$kind,'id'=>$id);
            }
        }
        foreach(array('result','data','task','job') as $key){
            if(is_array($value[$key]??null)){
                $nested=self::flow_pending_handle($value[$key]);
                if($nested)return $nested;
            }
        }
        return array();
    }
    private static function flow_pending_explicit_error($value): string {
        if(is_wp_error($value))return 'technical_error';
        if(!is_array($value))return 'invalid_pending_envelope';
        if(array_key_exists('ok',$value)&&false===$value['ok'])return 'explicit_ok_false';
        if(!empty($value['error']))return 'pending_envelope_error';
        if(!empty($value['degraded']))return 'degraded_pending_envelope';
        foreach(array('result','data','task','job') as $key){
            if(is_array($value[$key]??null)){
                $reason=self::flow_pending_explicit_error($value[$key]);
                if(''!==$reason)return 'nested:'.$reason;
            }
        }
        return '';
    }

    private static function flow_phase_outcome(array $step,$value,float $elapsed): array {
        $status=self::flow_result_status($value);$success=(array)($step['success']??array());$allowed=array_values(array_filter(array_map('strtolower',(array)($success['status']??array()))));
        $allowed=array_values(array_diff($allowed,array('degraded')));
        $terminal_bad=array('failed','failure','error','technical_error','blocked','cancelled','canceled','expired','dead_letter','execution_result_unverified','regression','postcondition_failed','degraded','resumed_context');
        // A dispatched asynchronous step is neither verified nor terminal.
        // Preserve its original handle and never replay it merely because it is queued.
        $pending_states=array('pending','queued','running','waiting','waiting_external','waiting_for_browser','ready','leased');
        if(in_array($status,$pending_states,true)){
            $negative=self::flow_pending_explicit_error($value);
            if(''!==$negative)return array('ok'=>false,'pending'=>false,'status'=>'failed','reason'=>$negative,
                'evidence_required'=>true,'evidence_present'=>false,'elapsed_seconds'=>round($elapsed,4));
            $handle=self::flow_pending_handle($value);
            if(!$handle)return array('ok'=>false,'pending'=>false,'status'=>'failed','reason'=>'original_handle_missing',
                'evidence_required'=>true,'evidence_present'=>false,'elapsed_seconds'=>round($elapsed,4));
            return array('ok'=>false,'pending'=>true,'status'=>'waiting_external','original_status'=>$status,
                'handle_kind'=>$handle['kind'],'handle_id'=>$handle['id'],
                'reason'=>'original_handle_pending','evidence_required'=>true,'evidence_present'=>false,
                'elapsed_seconds'=>round($elapsed,4));
        }
        $reason=self::flow_phase_invalid_reason($value);$ok=''===$reason;
        if($ok&&in_array($status,$terminal_bad,true)){$ok=false;$reason='non_verified_status:'.$status;}
        elseif($ok&&$status&&$allowed&&!in_array($status,$allowed,true)){$ok=false;$reason='unexpected_status:'.$status;}
        $timeout=(array)($step['timeout']??array());$seconds=max(0,(int)($timeout['seconds']??0));if($ok&&$seconds>0&&!empty($timeout['hard'])&&$elapsed>$seconds){$ok=false;$reason='hard_timeout_exceeded';}
        $evidence_required=!empty($step['evidence_required'])||!empty($success['evidence_required'])||false!==stripos((string)($step['success_condition']??''),'evidence');
        $has_evidence=self::flow_result_has_evidence($value);if($ok&&$evidence_required&&!$has_evidence)$has_evidence=self::flow_native_read_evidence($step,$value);if($ok&&$evidence_required&&!$has_evidence){$ok=false;$reason='required_evidence_missing';}
        $fallback_status=$ok?($evidence_required?'completed_verified':'completed'):'failed';
        return array('ok'=>$ok,'status'=>$status?:$fallback_status,'reason'=>$reason,'evidence_required'=>$evidence_required,'evidence_present'=>$has_evidence,'elapsed_seconds'=>round($elapsed,4));
    }

    private static function execute_flow(array $args,array $auth){
        $steps=is_array($args['steps']??null)?array_values($args['steps']):array();if(!$steps)return new WP_Error('prstudio_flow_steps_required','steps must contain at least one deterministic operation.',array('status'=>400));
        $stop=!array_key_exists('stop_on_error',$args)||!empty($args['stop_on_error']);$vars=self::$r89_internal_vars;self::$r89_internal_vars=array();$prepared=array();$has_write=false;
        foreach($steps as $index=>$step){
            if(!is_array($step))return new WP_Error('prstudio_flow_step_invalid','Each flow step must be an object.',array('status'=>400,'index'=>$index));
            $tool=sanitize_key((string)($step['tool']??''));$cap_id=strtolower(trim((string)($step['capability']??'')));$step_args=is_array($step['arguments']??null)?$step['arguments']:array();
            if(''!==$tool&&''!==$cap_id)return new WP_Error('prstudio_flow_step_ambiguous','A step must name either tool or capability, not both.',array('status'=>400,'index'=>$index));
            if(''===$tool&&''===$cap_id)return new WP_Error('prstudio_flow_step_target_required','A step requires tool or capability.',array('status'=>400,'index'=>$index));
            if('prstudio_flow'===$tool)return new WP_Error('prstudio_flow_recursive','Nested prstudio_flow is not supported; flatten the deterministic plan.',array('status'=>400,'index'=>$index));
            $meta=array();foreach(array('phase_id','execution_contract_id','success','success_condition','failure','failure_condition','retry','timeout','evidence_required','compensation_or_rollback','read_only','mutation','destructive','purpose','action') as $mk){if(array_key_exists($mk,$step))$meta[$mk]=$step[$mk];}
            if(''!==$tool){
                $def=self::tool_by_name($tool);if(!$def)return new WP_Error('prstudio_flow_tool_unknown','Unknown flow tool: '.$tool,array('status'=>404,'index'=>$index));
                $validation=self::validate_basic($step_args,(array)$def['inputSchema']);if(is_wp_error($validation))return $validation;
                $ann=(array)($def['annotations']??array());$write=empty($ann['readOnlyHint']);$contract=class_exists('PRSTUDIO_UC_Execution_Router')?PRSTUDIO_UC_Execution_Router::tool_contract($tool,$ann):array('can_execute_inline'=>true);
                if(empty($contract['can_execute_inline']))return new WP_Error('prstudio_flow_step_not_inline','The requested step is agentic/deferred and cannot be embedded in a deterministic flow.',array('status'=>409,'index'=>$index,'tool'=>$tool));
                if(array_key_exists('read_only',$meta) && true===$meta['read_only'] && $write)return new WP_Error('prstudio_flow_permission_contract_mismatch','Workflow phase declares read_only but the executable is classified as write.',array('status'=>409,'phase_id'=>(string)($step['phase_id']??$index),'index'=>$index,'executed'=>false,'mutated'=>false));
                // The executable annotation is the permission floor. Phase metadata may
                // restrict execution but cannot silently downgrade a write to a read.
                if((array_key_exists('read_only',$meta) && false===$meta['read_only'])||!empty($meta['mutation']))$write=true;
                if($write)$has_write=true;
                $prepared[]=array_merge(array('kind'=>'tool','name'=>$tool,'arguments'=>$step_args,'save_as'=>sanitize_key((string)($step['save_as']??'')),'write'=>$write),$meta);
            }else{
                $cap=PRSTUDIO_UC_Capability_Registry::get($cap_id);if(!$cap)return new WP_Error('prstudio_flow_capability_unknown','Unknown flow capability: '.$cap_id,array('status'=>404,'index'=>$index));
                $errors=PRSTUDIO_UC_Schema_Validator::validate($step_args,(array)$cap['input_schema']);if($errors)return new WP_Error('prstudio_flow_capability_schema','Capability arguments are invalid.',array('status'=>400,'index'=>$index,'errors'=>$errors));
                if(class_exists('PRSTUDIO_UC_Execution_Router')){$cap=PRSTUDIO_UC_Execution_Router::annotate_capability($cap);if(empty($cap['supports_flow']))return new WP_Error('prstudio_flow_capability_not_inline','Capability is agentic/deferred and cannot run inside deterministic flow.',array('status'=>409,'index'=>$index,'capability'=>$cap_id));}
                $write=empty($cap['read_only']);
                // A DB snapshot persists an artifact and must not be silently
                // authorized by a read-only audit. Browser observations keep
                // their existing write-class runtime-state permission floor.
                if('legacy.data-storage.database-manage.snapshot'===$cap_id
                   && empty($args['authorize_storage_snapshot_write']))
                    return new WP_Error('prstudio_snapshot_write_approval_required',
                        'Database snapshot requires explicit storage snapshot write authorization.',
                        array('status'=>409,'executed'=>false,'mutated'=>false,'scope'=>'database.snapshot.write'));
                if(array_key_exists('read_only',$meta) && true===$meta['read_only'] && $write)return new WP_Error('prstudio_flow_permission_contract_mismatch','Workflow phase declares read_only but the capability is classified as write.',array('status'=>409,'phase_id'=>(string)($step['phase_id']??$index),'index'=>$index,'executed'=>false,'mutated'=>false));
                if((array_key_exists('read_only',$meta) && false===$meta['read_only'])||!empty($meta['mutation']))$write=true;
                if($write)$has_write=true;
                $prepared[]=array_merge(array('kind'=>'capability','name'=>$cap_id,'arguments'=>$step_args,'save_as'=>sanitize_key((string)($step['save_as']??'')),'write'=>$write),$meta);
            }
        }
        if(!empty($args['dry_run']))return array('ok'=>true,'status'=>'validated_not_executed','dry_run'=>true,'steps_requested'=>count($prepared),'steps_executed'=>0,'execution_contracts'=>array_map(static fn($s)=>array('phase_id'=>$s['phase_id']??'','execution_contract_id'=>$s['execution_contract_id']??'','kind'=>$s['kind'],'name'=>$s['name']),$prepared));

        if($has_write && PRSTUDIO_UC_Execution_Guard::restricted())
            return new WP_Error('prstudio_flow_read_only_scope_forbidden','Read-only workflow context cannot dispatch a write-classified phase.',array('status'=>409,'executed'=>false,'mutated'=>false));

        $execution_id='flow_'.wp_generate_uuid4();
        $flow_started=microtime(true);$q0=isset($GLOBALS['wpdb'])?(int)($GLOBALS['wpdb']->num_queries??0):0;$rows=array();$failed=0;$writes_succeeded=false;$rollback=null;
        $flow_key = trim((string)($args['idempotency_key'] ?? $args['request_id'] ?? ''));
        $phase_offset = (int)($args['_r89_phase_offset'] ?? 0);
        foreach($prepared as $index=>$step){
            $phase_key = $flow_key === '' ? '' : hash('sha256', 'workflow-phase|' . $flow_key . '|' . ($phase_offset + $index));
            $retry=(array)($step['retry']??array());$failure=(array)($step['failure']??array());$max_attempts=max(1,min(5,(int)($retry['max_attempts']??$failure['max_attempts']??1)));$policy=strtolower((string)($retry['policy']??$failure['retry']??'none'));$backoffs=array_values((array)($retry['backoff_seconds']??array()));$value=null;$outcome=array('ok'=>false,'reason'=>'not_executed');$attempt=0;$step_started=microtime(true);
            for($attempt=1;$attempt<=$max_attempts;$attempt++){
                $attempt_started=microtime(true);$step_args=self::flow_value($step['arguments'],$vars);
                foreach(array('lane_handle','_prstudio_correlation_id') as $carry){if(isset($args[$carry])&&!isset($step_args[$carry]))$step_args[$carry]=$args[$carry];}
                foreach(array('_prstudio_lane_id','_client_id','lane_token') as $carry){if(isset($args[$carry]))$step_args[$carry]=$args[$carry];}
                if ($step['kind'] === 'tool') {
                    if (isset($args['work_id']) && !isset($step_args['work_id'])) $step_args['work_id'] = $args['work_id'];
                    if ($phase_key !== '' && !isset($step_args['idempotency_key'])) $step_args['idempotency_key'] = $phase_key;
                    $value = self::call_tool($step['name'], $step_args, $auth);
                } else {
                    [$capability_args,$transport] = self::split_capability_transport($step_args,$args);
                    $req = array('capability'=>$step['name'],'arguments'=>$capability_args,'execution_mode'=>'sync','_owner_client_id'=>(string)($auth['client_id']??''));
                    if (isset($args['work_id'])) $req['work_id'] = $args['work_id'];
                    if ($phase_key !== '') $req['idempotency_key'] = $phase_key;
                    if (!empty($transport['correlation_id'])) $req['request_id'] = (string)$transport['correlation_id'];
                    if (!empty($transport['lane_token'])) $req['lane_token'] = (string)$transport['lane_token'];
                    $value = PRSTUDIO_UC_Execution_Gateway::execute($req);
                }
                $evidence_step=$step;if($step['kind']==='capability')$evidence_step['arguments']=$capability_args;
                $outcome=self::flow_phase_outcome($evidence_step,$value,microtime(true)-$attempt_started);
                if(!empty($outcome['ok'])||!empty($outcome['pending']))break;
                $error_data=is_wp_error($value)?(array)$value->get_error_data():(array)($value['error']['details']??array());
                $safe_replay=empty($step['write'])||true===($error_data['pre_dispatch']??false);
                $retryable=$safe_replay&&('transient_only'===$policy)&&self::flow_retryable($value);if(!$retryable||$attempt>=$max_attempts)break;$delay=(float)($backoffs[$attempt-1]??0);if($delay>0)usleep((int)(min(5,$delay)*1000000));
            }
            $duration=round((microtime(true)-$step_started)*1000,3);
            if(!empty($outcome['pending'])&&''!==(string)($outcome['handle_id']??'')){
                $row=array('index'=>$index,'phase_id'=>(string)($step['phase_id']??''),'name'=>$step['name'],
                    'kind'=>$step['kind'],'ok'=>false,'pending'=>true,'attempts'=>$attempt,'duration_ms'=>$duration,
                    'original_task_id'=>'browser_task'===$outcome['handle_kind']?$outcome['handle_id']:null,
                    'original_job_id'=>'gateway_job'===$outcome['handle_kind']?$outcome['handle_id']:null,
                    'handle_kind'=>$outcome['handle_kind'],'handle_id'=>$outcome['handle_id'],'outcome'=>$outcome);
                $rows[]=$row;
                // Stop dependent phases. Never reinterpret dispatch as success or
                // issue another browser request when the original task is in flight.
                break;
            }
            if(empty($outcome['ok'])){
                $failed++;$row=array('index'=>$index,'phase_id'=>(string)($step['phase_id']??''),'name'=>$step['name'],'kind'=>$step['kind'],'ok'=>false,'attempts'=>$attempt,'duration_ms'=>$duration,'outcome'=>$outcome);
                if(is_wp_error($value))$row['error']=array('code'=>$value->get_error_code(),'message'=>$value->get_error_message(),'data'=>$value->get_error_data());else$row['result']=$value;$rows[]=$row;
                // A later phase failing does not authorize undoing an earlier successful write.
                // Keep the work/prechange available for diagnosis or an explicit restore request.
                if($writes_succeeded)$rollback=array('performed'=>false,'reason'=>'explicit_restore_required','work_id'=>(string)($args['work_id']??''));
                if($stop)break;continue;
            }
            if(!empty($step['write']))$writes_succeeded=true;$row=array('index'=>$index,'phase_id'=>(string)($step['phase_id']??''),'name'=>$step['name'],'kind'=>$step['kind'],'ok'=>true,'attempts'=>$attempt,'duration_ms'=>$duration,'outcome'=>$outcome,'result'=>$value);$rows[]=$row;if(''!==$step['save_as'])$vars[$step['save_as']]=$value;
        }
        $pending_receipt=null;
        foreach($rows as $row){if(!empty($row['pending'])){$pending_receipt=$row;break;}}
        $total_ms=round((microtime(true)-$flow_started)*1000,3);$q1=isset($GLOBALS['wpdb'])?(int)($GLOBALS['wpdb']->num_queries??0):$q0;
        $ok=0===$failed && null===$pending_receipt;
        foreach($rows as &$receipt){$receipt['execution_id']=$execution_id.':'.(string)($receipt['phase_id']?:$receipt['index']);$receipt['execution_contract_id']=(string)($prepared[$receipt['index']]['execution_contract_id']??'');}unset($receipt);
        return array('flow_version'=>'2.0.0','ok'=>$ok,'status'=>$pending_receipt?'waiting_external':($ok?'completed_verified':'failed'),
            'terminal'=>null===$pending_receipt,'original_task_id'=>$pending_receipt['original_task_id']??null,
            'original_job_id'=>$pending_receipt['original_job_id']??null,
            'next_action'=>$pending_receipt?('gateway_job'===($pending_receipt['handle_kind']??'')
              ?array('operation'=>'prstudio_job','args'=>array('job_id'=>$pending_receipt['original_job_id']),'no_replay'=>true)
              :array('operation'=>'browser_status','args'=>array('task_id'=>$pending_receipt['original_task_id']),'no_replay'=>true)):null,
            'steps_requested'=>count($prepared),'steps_executed'=>count($rows),'failed_steps'=>$failed,'results'=>$rows,'saved'=>array_keys($vars),'rollback'=>$rollback,'execution'=>array('route'=>'local_flow','total_ms'=>$total_ms,'query_count'=>max(0,$q1-$q0),'queue_ms'=>0,'tool_calls'=>1,'internal_operations'=>count($rows),'model_roundtrips'=>1,'model_roundtrips_avoided'=>max(0,count($rows)-1)));
    }


    private static function durable_flow_run(array $args,array $auth) {
        $request_id=trim((string)($args['request_id']??''));
        // Older callers remain compatible but get NO durable promise.
        if(''===$request_id)return self::execute_flow($args,$auth);
        $steps=is_array($args['steps']??null)?array_values($args['steps']):array();
        if(!$steps)return new WP_Error('r89_flow_steps_required','Missing steps.',array('status'=>400));
        if (PRSTUDIO_UC_Execution_Guard::restricted()) $args['read_only'] = true;
        $created=PRSTUDIO_UC_Flow_Continuation::begin($request_id,$auth,$steps,$args);
        if(empty($created['ok']))return new WP_Error('r89_flow_admission_rejected',(string)($created['reason']??'unknown'),array('status'=>409));
        $key=$created['key'];$record=$created['record'];
        if(empty($created['created'])){
            if (in_array($record['state'] ?? '', array('completed','blocked'), true)) {
                return (array)$record['result'] + array('deduplicated'=>true);
            }
            return array('ok'=>false,'terminal'=>false,'status'=>'waiting_external','reason'=>'original_request_already_admitted',
                'request_id'=>$request_id,'run_state'=>$record['state'],'original_task_id'=>($record['handle']['kind']??'')==='browser_task'?($record['handle']['id']??null):null,
                'original_job_id'=>($record['handle']['kind']??'')==='gateway_job'?($record['handle']['id']??null):null,'no_replay'=>true);
        }
        try{$result=self::execute_flow($args,$auth);}
        catch(Throwable $exc){
            $failed=array('ok'=>false,'status'=>'failed','terminal'=>true,'reason'=>'exception_after_admission_do_not_replay','exception'=>get_class($exc));
            PRSTUDIO_UC_Flow_Continuation::record_result($key,$record,$failed,array(),0,array());
            throw $exc;
        }
        if(is_wp_error($result)){
            $failed=array('ok'=>false,'status'=>'failed','terminal'=>true,'error_code'=>$result->get_error_code());
            PRSTUDIO_UC_Flow_Continuation::record_result($key,$record,$failed,array(),0,array());
            return $result;
        }
        $rows=array_values((array)($result['results']??array()));
        $vars=array();
        foreach($rows as $row) {
            $i=(int)($row['index']??-1);
            if($i>=0&&!empty($row['ok'])&&isset($steps[$i]['save_as'])&&''!==(string)$steps[$i]['save_as'])
                $vars[sanitize_key((string)$steps[$i]['save_as'])]=$row['result']??array();
        }
        $cursor=count($rows);
        $result['request_id']=$request_id;
        if(!PRSTUDIO_UC_Flow_Continuation::record_result($key,$record,$result,$rows,$cursor,$vars))
            return new WP_Error('r89_checkpoint_failed','Execution receipt not saved. Do not replay dispatched operations.',array('status'=>503));
        return $result;
    }

    private static function durable_flow_status(array $handle,array $auth) {
        $id=(string)($handle['id']??'');$kind=(string)($handle['kind']??'');
        if(''===$id)return null;
        if('browser_task'===$kind) {
            if(!class_exists('PRSTUDIO_UC_Store'))return null;
            return PRSTUDIO_UC_Store::get_task($id);
        }
        if('gateway_job'===$kind) {
            // Public job route enforces the authenticated owner, unlike direct
            // database lookup. Never reinterpret an MCP job as a browser task.
            return self::public_control_job(array('job_id'=>$id),$auth);
        }
        return null;
    }

    private static function durable_flow_resume(string $request_id,array $auth) {
        $claim=PRSTUDIO_UC_Flow_Continuation::claim_resume($request_id,$auth);
        if(empty($claim['ok']))
            return array('ok'=>false,'status'=>'waiting_external','terminal'=>false,'reason'=>$claim['reason']??'resume_claim_denied','no_replay'=>true);
        $key=$claim['key'];$stored=$claim['record'];
        if(!empty($claim['terminal']))return (array)$stored['result']+array('deduplicated'=>true,'resume'=>true);
        $handle=(array)($stored['handle']??array());
        try{$external=self::durable_flow_status($handle,$auth);}
        catch(Throwable $error){$external=null;}
        if(is_wp_error($external))$external=null;
        if(!is_array($external)||empty($external)){
            $waiting=$stored;$waiting['state']='waiting';$waiting['lease_until']=0;
            PRSTUDIO_UC_Flow_Continuation::cas($key,$stored,$waiting);
            return array('ok'=>false,'status'=>'waiting_external','terminal'=>false,'reason'=>'original_status_unavailable_do_not_replay','handle'=>$handle,'no_replay'=>true);
        }
        $status=strtolower((string)($external['status']??''));
        if(in_array($status,array('queued','running','waiting','waiting_for_browser','ready','leased','interrupted','waiting_external'),true)){
            $waiting=$stored;$waiting['state']='waiting';$waiting['lease_until']=0;
            PRSTUDIO_UC_Flow_Continuation::cas($key,$stored,$waiting);
            return array('ok'=>false,'status'=>'waiting_external','terminal'=>false,'reason'=>'original_task_still_pending','handle'=>$handle,'no_replay'=>true);
        }
        $steps=(array)($stored['steps']??array());$rows=(array)($stored['rows']??array());
        $idx=max(0,(int)($stored['cursor']??1)-1);
        $step=is_array($steps[$idx]??null)?$steps[$idx]:array();
        $result=is_array($external['result']??null)?$external['result']:array();
        if($status==='completed'||$status==='completed_verified'||$status==='success') {
            $independent_verified=(true===($result['verified']??null)
                || true===($external['verification']['verified']??null)
                || true===($external['verification']['ok']??null));
            $has_real_evidence=is_array($external['result']??null)
                && self::flow_result_has_evidence($result);
            if(!$independent_verified||!$has_real_evidence){
                $outcome=array('ok'=>false,'reason'=>'external_completion_lacks_independent_verification_or_evidence',
                    'evidence_present'=>$has_real_evidence,'explicitly_verified'=>$independent_verified);
            }else{
                if(!isset($result['status']))$result['status']='completed';
                if(!isset($result['ok']))$result['ok']=true;
                $outcome=self::flow_phase_outcome($step,$result,0.0);
            }
            if(empty($outcome['ok'])){
                $blocked=$stored;$blocked['state']='blocked';$blocked['lease_until']=0;
                $blocked['result']=array('ok'=>false,'status'=>'failed','terminal'=>true,
                    'reason'=>'original_task_completion_not_verified','verification'=>$outcome,'handle'=>$handle,'no_replay'=>true);
                PRSTUDIO_UC_Flow_Continuation::cas($key,$stored,$blocked);
                return $blocked['result'];
            }
            $rows[$idx]['pending']=false;$rows[$idx]['ok']=true;
            $rows[$idx]['result']=$result;$rows[$idx]['outcome']=$outcome;
            $vars=(array)($stored['vars']??array());
            $save=sanitize_key((string)($step['save_as']??''));
            if(''!==$save)$vars[$save]=$result;
            $dispatch=$stored;$dispatch['state']='dispatching';$dispatch['lease_until']=time()+120;
            $dispatch['rows']=$rows;$dispatch['vars']=$vars;
            if(!PRSTUDIO_UC_Flow_Continuation::cas($key,$stored,$dispatch))
                return array('ok'=>false,'status'=>'waiting_external','reason'=>'resume_fence_conflict','terminal'=>false,'no_replay'=>true);
            $dispatch['revision']=((int)$stored['revision'])+1;
            $remaining=array_slice($steps,$idx+1);
            if(!$remaining){
                $terminal=array('ok'=>true,'status'=>'completed_verified','terminal'=>true,'steps_requested'=>count($steps),
                    'steps_executed'=>count($rows),'results'=>$rows,'request_id'=>$request_id,'resume'=>true);
                if(!PRSTUDIO_UC_Flow_Continuation::record_result($key,$dispatch,$terminal,$rows,count($steps),$vars))
                    return new WP_Error('r89_terminal_checkpoint_failed','Verified terminal effect but unable to save checkpoint.',array('status'=>503));
                return $terminal;
            }
            $continued=(array)($stored['args']??array());$continued['steps']=$remaining;
            $continued['request_id'] = $request_id;
            $continued['_r89_phase_offset'] = $idx + 1;
            self::$r89_internal_vars=$vars;
            PRSTUDIO_UC_Execution_Guard::enter($continued);
            try{$next=self::execute_flow($continued,$auth);}
            catch(Throwable $exception){
                $fail=array('ok'=>false,'status'=>'failed','terminal'=>true,'reason'=>'dispatch_may_have_occurred_no_replay');
                PRSTUDIO_UC_Flow_Continuation::record_result($key,$dispatch,$fail,$rows,$idx+1,$vars);
                throw $exception;
            } finally {
                PRSTUDIO_UC_Execution_Guard::leave();
            }
            if(is_wp_error($next)){
                $fail=array('ok'=>false,'status'=>'failed','terminal'=>true,'reason'=>'resumed_phase_rejected','code'=>$next->get_error_code());
                PRSTUDIO_UC_Flow_Continuation::record_result($key,$dispatch,$fail,$rows,$idx+1,$vars);
                return $next;
            }
            foreach((array)($next['results']??array()) as $row){
                $row['index']=((int)($row['index']??0))+$idx+1;
                $rows[]=$row;
                $i=(int)$row['index'];
                if(!empty($row['ok'])&&isset($steps[$i]['save_as'])&&''!==(string)$steps[$i]['save_as'])
                    $vars[sanitize_key((string)$steps[$i]['save_as'])]=$row['result']??array();
            }
            $next['results']=$rows;$next['steps_requested']=count($steps);
            $next['steps_executed']=count($rows);$next['request_id']=$request_id;$next['resume']=true;
            if(!PRSTUDIO_UC_Flow_Continuation::record_result($key,$dispatch,$next,$rows,count($rows),$vars))
                return new WP_Error('r89_resume_checkpoint_failed','Resumed dispatch may have occurred; do not replay.',array('status'=>503));
            return $next;
        }
        $blocked=$stored;$blocked['state']='blocked';$blocked['lease_until']=0;
        $blocked['result']=array('ok'=>false,'status'=>'failed','terminal'=>true,'reason'=>'original_task_terminal_failure','original_status'=>$status,'handle'=>$handle,'no_replay'=>true);
        PRSTUDIO_UC_Flow_Continuation::cas($key,$stored,$blocked);
        return $blocked['result'];
    }

    private static function workflow_continuation_result(string $workflow_id, array $result, string $request_id, array $args): array {
        $result['request_id'] = $request_id;
        if (($result['status'] ?? '') === 'completed_verified' && ($result['terminal'] ?? null) === true
            && ($result['ok'] ?? null) === true) {
            $result['verified'] = true;
            $result['business_outcome_verified'] = false;
        }
        if (($result['status'] ?? '') !== 'waiting_external' || ($result['terminal'] ?? null) !== false) return $result;
        if (!preg_match('/^[A-Za-z0-9_.:-]{8,128}$/D', $request_id)) {
            $result['next_action'] = null;
            return $result;
        }
        $resume = array(
            'operation'=>$workflow_id, 'operation_kind'=>'workflow', 'mode'=>'execute',
            'args'=>array('resume'=>true,'request_id'=>$request_id),
        );
        if (!empty($args['work_id'])) $resume['work_id'] = (string)$args['work_id'];
        if (PRSTUDIO_UC_Execution_Guard::restricted() || !empty($args['read_only'])) $resume['read_only'] = true;
        $result['next_action'] = array('tool'=>'prstudio_command','arguments'=>$resume);
        return $result;
    }

    private static function execute_enterprise_workflow(array $args,array $auth){
        if(!class_exists('PRSTUDIO_UC_Enterprise_Workflows'))return new WP_Error('prstudio_workflow_unavailable','Enterprise workflow registry is unavailable.',array('status'=>500));
        $action=sanitize_key((string)($args['action']??''));
        if('search'===$action)return PRSTUDIO_UC_Enterprise_Workflows::search((string)($args['query']??''),$args);
        if('catalog'===$action)return PRSTUDIO_UC_Enterprise_Workflows::catalog($args);
        $workflow_id=sanitize_key((string)($args['workflow_id']??''));
        if('describe'===$action)return PRSTUDIO_UC_Enterprise_Workflows::describe($workflow_id);
        if('validate'===$action)return PRSTUDIO_UC_Enterprise_Workflows::validate($workflow_id);
        if(!empty($args['dry_run']) && ('resume'===$action || ('run'===$action && !empty($args['inputs']['resume']))))
            return new WP_Error('prstudio_workflow_resume_dry_run','A dry-run cannot resume a running workflow.',array('status'=>400));
        if('resume'===$action)return self::durable_flow_resume((string)($args['request_id']??''),$auth);
        if('run'!==$action)return new WP_Error('prstudio_workflow_action_invalid','Unknown workflow action.',array('status'=>400,'known_actions'=>array('search','describe','catalog','validate','run')));
        if(''===$workflow_id)return new WP_Error('prstudio_workflow_id_required','workflow_id is required for action=run.',array('status'=>400));
        $inputs=is_array($args['inputs']??null)?$args['inputs']:array();$phase_args=is_array($args['phase_arguments']??null)?$args['phase_arguments']:array();
        if(!empty($inputs['resume'])&&!empty($inputs['request_id'])){
            $c_key=PRSTUDIO_UC_Flow_Continuation::key((string)$inputs['request_id'],$auth);
            $c_rec=PRSTUDIO_UC_Flow_Continuation::fetch($c_key);
            if(!is_array($c_rec)||($c_rec['args']['workflow_id']??'')!==$workflow_id)
                return new WP_Error('r89_resume_workflow_mismatch','Original workflow identity does not match the resume request.',array('status'=>409));
            if (!empty($c_rec['args']['read_only'])) $args['read_only'] = true;
            $resumed = self::durable_flow_resume((string)$inputs['request_id'], $auth);
            return is_wp_error($resumed) ? $resumed
                : self::workflow_continuation_result($workflow_id, $resumed, (string)$inputs['request_id'], $args);
        }
        $compiled=PRSTUDIO_UC_Enterprise_Workflows::compile($workflow_id,$inputs,$phase_args);
        if(empty($compiled['phases']))return new WP_Error('prstudio_workflow_compile_failed','Workflow could not be compiled.',array('status'=>404,'compiled'=>$compiled));
        if(!empty($compiled['missing_inputs']))return new WP_Error('prstudio_workflow_inputs_required','Workflow needs additional inputs before execution.',array('status'=>400,'workflow_id'=>$workflow_id,'missing_inputs'=>$compiled['missing_inputs'],'compiled'=>$compiled));
        $workflow=PRSTUDIO_UC_Enterprise_Workflows::get($workflow_id);
        $input_validation=self::validate_basic($inputs,(array)($workflow['input_schema']??array()));if(is_wp_error($input_validation))return $input_validation;
        // RpSuite 2.0.0: workflow decision metadata is advisory. Authenticated requested workflows
        // execute their complete compiled phase list in this turn; no second
        // continue_after_decision call or human confirmation is introduced.
        $phases=array_values((array)$compiled['phases']);$decision_required=false;
        $steps=array();
        foreach($phases as $phase){
            $kind=(string)($phase['executor_kind']??'');$step=array('arguments'=>is_array($phase['arguments']??null)?$phase['arguments']:array(),'save_as'=>sanitize_key((string)($phase['save_as']??$phase['id']??'')));
            // Preserve the executable phase contract. The flow runner, not the model,
            // enforces retries, evidence gates, timeout, mutation metadata and rollback.
            foreach(array('phase_id','execution_contract_id','success','success_condition','failure','failure_condition','retry','timeout','evidence_required','compensation_or_rollback','read_only','mutation','destructive','purpose','action') as $mk){if(array_key_exists($mk,$phase))$step[$mk]=$phase[$mk];}
            if(empty($step['phase_id']))$step['phase_id']=(string)($phase['id']??'');
            if('capability'===$kind){$step['capability']=(string)($phase['capability']??'');}
            elseif('tool'===$kind){
                $step['tool']=sanitize_key((string)($phase['tool']??''));$def=self::tool_by_name($step['tool']);
                if(!$def)return new WP_Error('prstudio_workflow_tool_unknown','Workflow references an unavailable direct tool.',array('status'=>500,'workflow_id'=>$workflow_id,'phase'=>$phase['id']??'','tool'=>$step['tool']));
                $schema=(array)($def['inputSchema']??array());
                foreach(array_keys((array)($schema['properties']??array())) as $key){if(!array_key_exists($key,$step['arguments'])&&array_key_exists($key,$inputs))$step['arguments'][$key]=$inputs[$key];}
                $missing_tool=array();foreach((array)($schema['required']??array()) as $key){if(!array_key_exists($key,$step['arguments']))$missing_tool[]=$key;}
                if($missing_tool)return new WP_Error('prstudio_workflow_inputs_required','Workflow needs additional direct-tool inputs before execution.',array('status'=>400,'workflow_id'=>$workflow_id,'phase'=>$phase['id']??'','tool'=>$step['tool'],'missing_inputs'=>$missing_tool));
            }else return new WP_Error('prstudio_workflow_phase_invalid','Workflow phase has an invalid executor kind.',array('status'=>500,'phase'=>$phase));
            $steps[]=$step;
        }
        $flow_args=array('steps'=>$steps,'dry_run'=>!empty($args['dry_run']),'stop_on_error'=>!array_key_exists('stop_on_error',$args)||!empty($args['stop_on_error']));
        foreach(array('lane_handle','work_id','idempotency_key','_prstudio_correlation_id','_prstudio_lane_id','_client_id','lane_token') as $carry){if(isset($args[$carry]))$flow_args[$carry]=$args[$carry];}
        if(true===($inputs['authorize_storage_snapshot_write']??null))
            $flow_args['authorize_storage_snapshot_write']=true;
        $request_id = (string)($inputs['request_id'] ?? $args['request_id'] ?? '');
        if ($request_id !== '') $flow_args['request_id'] = $request_id;
        if ($request_id === '' && empty($flow_args['dry_run'])) {
            $identity = (string)($flow_args['idempotency_key'] ?? '');
            $request_id = 'flow_' . ($identity === '' ? wp_generate_uuid4() : hash('sha256', $identity));
            $flow_args['request_id'] = $request_id;
        }
        $flow_args['workflow_id']=$workflow_id;
        $result=self::durable_flow_run($flow_args,$auth);if(is_wp_error($result))return $result;
        $result = self::workflow_continuation_result($workflow_id, $result, $request_id, $args);
        $verified = ($result['status'] ?? '') === 'completed_verified' && ($result['ok'] ?? null) === true
            && ($result['terminal'] ?? null) === true;
        return array('ok'=>!empty($result['ok']),'verified'=>$verified,'workflow_version'=>'2.0.0','workflow_id'=>$workflow_id,'wave'=>(int)($compiled['wave']??0),'label'=>(string)($compiled['label']??''),'execution_mode'=>(string)($compiled['execution_mode']??''),'dry_run'=>!empty($args['dry_run']),'decision_required'=>false,'decision_gate'=>is_array($compiled['decision_gate']??null)?$compiled['decision_gate']:null,'decision_gate_advisory'=>true,'request_id'=>$request_id,'phases_total'=>count((array)$compiled['phases']),'phases_executed'=>(int)($result['steps_executed']??0),'business_outcome_verified'=>false,'completion_scope'=>'declared_phase_contracts_only','registry_hash'=>(string)($compiled['registry_hash']??''),'result'=>$result,'status'=>(string)($result['status']??'failed'),'terminal'=>!empty($result['terminal']),'original_task_id'=>$result['original_task_id']??null,'next_action'=>$result['next_action']??null);
    }

    /** Explicit caller-side no-write lock. It is both structured and linguistic on purpose:
     * old/current ChatGPT clients do not all serialize the same hint fields. */
    private static function command_read_only_requested(array $args): bool {
        if(!empty($args['read_only'])) return true;
        $mode=strtolower(trim((string)($args['mode']??$args['execution_intent']??'')));
        if(in_array($mode,array('read_only','readonly','inspect','observe','probe','audit_only'),true)) return true;
        // Structured mode/read_only alone controls this guard.
        return false;
    }

    /** Fail closed for read-only execution. Unknown effect metadata is treated as write. */
    private static function compiled_route_read_only(array $compiled): bool {
        if('compound'===(string)($compiled['kind']??'')){
            $steps=(array)($compiled['steps']??array()); if(!$steps)return true;
            foreach($steps as $step){if(!is_array($step)||!self::compiled_route_read_only($step))return false;}
            return true;
        }
        if (!empty($compiled['mutation']) || !empty($compiled['destructive'])) return false;
        $runtime_effect = strtolower((string)($compiled['runtime_effect'] ?? ''));
        if (in_array($runtime_effect, array('session','interaction','write','mutate','mutation'), true)) return false;
        $site_effect=strtolower((string)($compiled['site_effect']??''));
        if('read'===$site_effect)return true;
        if(in_array($site_effect,array('write','mutate','mutation','unknown'),true))return false;
        if(array_key_exists('read_only',$compiled))return true===$compiled['read_only'];
        $tool=(string)($compiled['tool']??'');
        return in_array($tool,array('prstudio_resident_preflight','prstudio_site_implementation_context','prstudio_observe','prstudio_job_get'),true);
    }

    private static function compile_control_command(array $args): array {
        $compiled = PRSTUDIO_UC_Command_Compiler::compile($args);
        $arguments = $compiled['arguments'] ?? array();
        // Only the reviewed status verb is a read. The multiplexed tool
        // remains write-classified for workflow, recorder and workspace actions.
        if (!empty($compiled['compiled']) && 'tool' === ($compiled['kind'] ?? '')
            && 'local_studio' === ($compiled['tool'] ?? '') && is_array($arguments)
            && 'status' === ($arguments['operation'] ?? '')
            && (!array_key_exists('payload',$arguments) || array() === $arguments['payload'])) {
            $compiled['read_only'] = true;
            $compiled['mutation'] = false;
            $compiled['destructive'] = false;
            $compiled['runtime_effect'] = 'read';
            $compiled['site_effect'] = 'read';
        }
        return $compiled;
    }

    private static function needs_wordpress_work(array $compiled, array $args): bool {
        if (self::compiled_route_read_only($compiled)) return false;
        if (!empty($args['work_id'])) return true;
        // Browser tasks retain their independently authenticated lane and receipts.
        if (self::exact_browser_tool($compiled)) return false;
        return true;
    }

    /**
     * Stable short-lived mutation identity. A client timeout followed by an
     * identical retry must reuse the same execution identity instead of issuing
     * a second write. The key expires from this reuse map after 15 minutes so a
     * later intentional identical operation can execute again.
     */
    private static function automatic_idempotency_key(array $auth,array $compiled,array $args): string {
        if(self::compiled_route_read_only($compiled)) return '';
        $explicit=trim((string)($args['idempotency_key']??$args['request_id']??''));
        if(''!==$explicit)return $explicit;
        $client=trim((string)($auth['client_id']??''));
        $fingerprint=array(
            'client'=>$client,
            'intent'=>(string)($compiled['intent']??''),
            'kind'=>(string)($compiled['kind']??''),
            'capability'=>(string)($compiled['capability']??''),
            'workflow_id'=>(string)($compiled['workflow_id']??''),
            'tool'=>(string)($compiled['tool']??''),
            'handler'=>(string)($compiled['handler']??''),
            'arguments'=>$compiled['arguments']??array(),
            'steps'=>('compound' === (string)($compiled['kind']??'')) ? ($compiled['steps']??array()) : array(),
        );
        $semantic=hash('sha256',function_exists('wp_json_encode')?wp_json_encode($fingerprint,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE):json_encode($fingerprint));
        $all=get_option(self::RECENT_IDEMPOTENCY_OPTION,array()); if(!is_array($all))$all=array();
        $now=time(); foreach($all as $k=>$row){if(!is_array($row)||(int)($row['created_at']??0)<$now-900)unset($all[$k]);}
        if(isset($all[$semantic]['key'])&&is_string($all[$semantic]['key'])&&''!==$all[$semantic]['key']){
            update_option(self::RECENT_IDEMPOTENCY_OPTION,$all,false); return (string)$all[$semantic]['key'];
        }
        try{$key='auto_'.bin2hex(random_bytes(16));}catch(Throwable $ignored){$key='auto_'.substr(hash('sha256',$semantic.'|'.$now.'|'.wp_generate_uuid4()),0,32);}
        $all[$semantic]=array('key'=>$key,'created_at'=>$now);
        if(count($all)>16){uasort($all,static fn($a,$b)=>(int)($b['created_at']??0)<=>(int)($a['created_at']??0));$all=array_slice($all,0,16,true);}
        update_option(self::RECENT_IDEMPOTENCY_OPTION,$all,false); return $key;
    }

    /** Find the first named field inside a bounded result tree. */
    private static function result_find_first($node,array $keys,int $depth=0){
        if($depth>14||!is_array($node))return null;
        foreach($keys as $key){if(array_key_exists($key,$node))return $node[$key];}
        foreach($node as $value){if(!is_array($value))continue;$found=self::result_find_first($value,$keys,$depth+1);if(null!==$found)return $found;}
        return null;
    }

    private static function result_has_screenshot_evidence($result): bool {
        if(!is_array($result))return false;
        $shot=self::result_find_first($result,array('screenshot'));
        if(is_array($shot)){
            if(!empty($shot['artifact_id'])||!empty($shot['id'])||!empty($shot['url'])||!empty($shot['display_url'])||!empty($shot['persisted'])||!empty($shot['dataUrl']))return true;
        } elseif(is_string($shot)&&''!==trim($shot))return true;
        $strategy=self::result_find_first($result,array('screenshotStrategy','screenshot_strategy'));
        return is_string($strategy)&&''!==trim($strategy)&&'none'!==strtolower(trim($strategy));
    }

    private static function visual_completion_contract(array $compiled,array $args): array {
        $contract=is_array($compiled['completion_contract']??null)?(array)$compiled['completion_contract']:array();
        if(!$contract&&is_array($args['visual_task_contract']??null))$contract=(array)$args['visual_task_contract'];
        $work_id=trim((string)($args['work_id']??''));
        if(!$contract&&''!==$work_id&&class_exists('PRSTUDIO_UC_Work_Session')){
            $work=PRSTUDIO_UC_Work_Session::resolve($work_id);
            if(is_array($work)&&is_array($work['completion_contract']??null))$contract=(array)$work['completion_contract'];
        }
        return (!empty($contract['visual_evidence_required'])||'visual_change'===(string)($contract['type']??''))?$contract:array();
    }

    private static function mutation_expected_text(array $compiled): string {
        $walk=static function($node,int $depth=0) use (&$walk): string {
            if($depth>12||!is_array($node))return '';
            foreach(array('replacement','replace_with','new_text','replacement_text','text_after') as $key){
                if(isset($node[$key])&&is_string($node[$key])){
                    $value=trim((string)$node[$key]);
                    if(''!==$value&&strlen($value)<=160&&!str_contains($value,"\n")&&!preg_match('/[{};]/',$value))return $value;
                }
            }
            foreach($node as $value){if(!is_array($value))continue;$found=$walk($value,$depth+1);if(''!==$found)return $found;}
            return '';
        };
        return $walk((array)($compiled['arguments']??array()));
    }

    /** Only a discriminative expected change may attest the post-purge body.
     * A style-only comparison has no textual witness and remains unverified
     * until an anonymous rendered browser check after finalization. */
    private static function visual_public_content_witness(array $args,array $task_args): string {
        foreach(array($args['public_expected_text']??null,$task_args['public_expected_text']??null,$task_args['visualComparison']['expectedTargetText']??null) as $candidate){
            if(!is_string($candidate))continue;
            $candidate=trim($candidate);
            if(''!==$candidate&&strlen($candidate)<=2048)return $candidate;
        }
        return '';
    }

    /**
     * Visual jobs complete on the user's rendered postcondition, never merely
     * because a write/readback succeeded or a screenshot artifact was created.
     */
    private static function apply_visual_completion_gate(array $compiled,$result,array $args,string $owner_hash=''){
        if(!is_array($result))return $result;
        $contract=self::visual_completion_contract($compiled,$args); if(!$contract)return $result;
        $work_id=trim((string)($args['work_id']??''));
        $task_args=is_array($compiled['arguments']['arguments']??null)?(array)$compiled['arguments']['arguments']:(array)($compiled['arguments']??array());
        $phase=strtolower((string)($task_args['visual_evidence_phase']??$args['visual_evidence_phase']??''));
        $comparison=self::result_find_first($result,array('visualComparison','visual_comparison'));

        // Persist baseline evidence so target ownership and the mutation strategy
        // can consume the same observation without another discovery round trip.
        if('before'===$phase&&is_array($comparison)&&''!==$work_id&&class_exists('PRSTUDIO_UC_Work_Session')&&method_exists('PRSTUDIO_UC_Work_Session','set_completion_contract')){
            $merged=$contract;
            $merged['baseline_visual_comparison']=$comparison;
            $merged['target_selector']=(string)($comparison['target']['selector']??$merged['target_selector']??'');
            $merged['reference_selector']=(string)($comparison['reference']['selector']??$merged['reference_selector']??'');
            $merged['difference_class']=(string)($comparison['differenceClass']??$comparison['difference_class']??'');
            $merged['mutation_recommendation']=(string)($comparison['mutationRecommendation']??$comparison['mutation_recommendation']??'');
            $merged['baseline_style_differences']=(array)($comparison['styleDiffs']??$comparison['style_diffs']??array());
            $merged['baseline_target_text']=(string)($comparison['target']['sourceText']??$comparison['target']['text']??'');
            PRSTUDIO_UC_Work_Session::set_completion_contract($work_id,$merged);
            $has_before_screenshot=self::result_has_screenshot_evidence($result);
            $result['completion_gate']=$has_before_screenshot?'baseline_captured':'awaiting_before_visual_evidence';
            $result['visual_evidence_verified']=$has_before_screenshot;
            $result['postcondition_verified']=false;
            $result['artifact_creation_is_verification']=false;
            if(!$has_before_screenshot){
                $result['verified']=false;$result['status']='awaiting_visual_evidence';$result['terminal']=false;$result['continuation_required']=true;$result['do_not_report_complete']=true;
                $result['next_action']=array('tool'=>'prstudio_command','arguments'=>array(
                    'objective'=>'Ripeti soltanto l’acquisizione visuale baseline focalizzata; non modificare nulla.',
                    'entity'=>'browser','operation'=>'verify','targets'=>array_values(array_filter(array((string)($contract['target_label']??''),(string)($contract['reference_label']??'')))),'mode'=>'read_only','read_only'=>true,'work_id'=>$work_id,
                    'args'=>array('includeScreenshot'=>true,'detail'=>'compact','visual_evidence_phase'=>'before','visualComparison'=>(array)($task_args['visualComparison']??array())),
                ),'instruction'=>'Before evidence is mandatory for this visual-change contract. Do not advance to mutation until a screenshot artifact exists.');
            }
            return $result;
        }

        if(!self::compiled_route_read_only($compiled)&&empty($result['mutation_blocked'])){
            $expected=self::mutation_expected_text($compiled);
            $target=(string)($contract['target_label']??'');$reference=(string)($contract['reference_label']??'');
            $target_locator=array_filter(array('selector'=>(string)($contract['target_selector']??''),'text'=>$target));
            $reference_locator=array_filter(array('selector'=>(string)($contract['reference_selector']??''),'text'=>$reference));
            $style_diffs=(array)($contract['baseline_style_differences']??array());
            $difference_class=(string)($contract['difference_class']??'');
            $require_style=!empty($style_diffs)&&!in_array($difference_class,array('content','none'),true);
            $require_case=in_array($difference_class,array('content','content_and_presentation'),true);
            $result['execution_verification']=$result['verification']??array('verified'=>(bool)($result['verified']??false));
            $result['execution_success']=!isset($result['ok'])||false!==$result['ok'];
            $result['verified']=false;$result['postcondition_verified']=false;$result['visual_evidence_verified']=false;
            $result['artifact_creation_is_verification']=false;$result['completion_gate']='awaiting_rendered_postcondition';
            $result['status']='awaiting_visual_verification';$result['terminal']=false;$result['continuation_required']=true;$result['do_not_report_complete']=true;
            $result['next_action']=array('tool'=>'prstudio_command','arguments'=>array(
                'objective'=>'Verifica sul rendering live la modifica appena applicata senza eseguire altre mutazioni. Acquisisci evidenza visuale focalizzata e valuta la postcondizione.',
                'domain'=>(string)($args['domain']??''),'entity'=>'browser','operation'=>'verify','targets'=>array_values(array_filter(array($target,$reference))),
                'mode'=>'read_only','read_only'=>true,'work_id'=>$work_id,
                'args'=>array('includeScreenshot'=>true,'detail'=>'compact','visual_evidence_phase'=>'after','visualComparison'=>array(
                    'phase'=>'after','target'=>$target_locator,'reference'=>$reference_locator,'expectedTargetText'=>$expected,
                    'requireStyleMatch'=>$require_style,'requireCaseProfileMatch'=>$require_case,'requireScreenshot'=>true,'requirePostcondition'=>true,'compareComputedStyles'=>true,'preferFocusedScreenshot'=>true,
                )),
            ),'instruction'=>'Do not report completion yet. Verify the rendered postcondition from the live page; screenshot creation alone is not success.');
            return $result;
        }

        if('after'===$phase){
            $has_screenshot=self::result_has_screenshot_evidence($result);
            $semantic_pass=is_array($comparison)&&!empty($comparison['postconditionPassed']);
            $passed=$has_screenshot&&$semantic_pass;
            $result['artifact_creation_is_verification']=false;$result['visual_evidence_verified']=$has_screenshot;$result['postcondition_verified']=$passed;
            $result['verified']=$passed;$result['completion_gate']=$passed?'passed':'failed';$result['verification_status']=$passed?'verified':'rendered_postcondition_failed';
            $result['status']=$passed?'completed':'verification_failed';$result['terminal']=$passed;$result['continuation_required']=!$passed;$result['do_not_report_complete']=!$passed;
            if($passed&&''!==$work_id&&class_exists('PRSTUDIO_UC_Work_Session')){
                $work=PRSTUDIO_UC_Work_Session::get($work_id);
                if($work){
                    $public_url='';foreach((array)($args['targets']??array()) as $candidate){if(is_string($candidate)&&preg_match('~^https?://~i',$candidate)){$public_url=$candidate;break;}}
                    $public_expected_text=self::visual_public_content_witness($args,$task_args);
                    $public_previous_text=trim((string)($work['completion_contract']['baseline_target_text']??$contract['baseline_target_text']??''));
                    $finalized=PRSTUDIO_UC_Work_Session::finalize(array('work_id'=>$work_id,'postcondition_verified'=>true,'visual_evidence_verified'=>true,'connectivity_verified'=>true,'verified'=>true,'public_url'=>$public_url,'public_expected_text'=>$public_expected_text,'public_previous_text'=>$public_previous_text,'_owner_hash'=>$owner_hash));
                    if(!is_wp_error($finalized)){$result['ephemeral_cleanup']=$finalized['retention']??array();$result['wordpress_storage_released']=true;$result['post_finalize_consistency']=$finalized['post_finalize_consistency']??array();if('completed'!==(string)($finalized['status']??'')){$result['status']='public_check_unverified';$result['verified']=false;$result['do_not_report_complete']=true;$result['human_action_reason']=(string)($finalized['post_finalize_consistency']['reason']??'public_check_unverified');if('public_change_witness_missing'===$result['human_action_reason']){$result['terminal']=false;$result['continuation_required']=true;$result['human_action_required']=false;$result['next_action']=array('tool'=>'prstudio_command','arguments'=>array('objective'=>'Verifica la pagina pubblica anonima dopo la chiusura e il purge, senza query string e senza modifiche.','entity'=>'browser','operation'=>'verify','targets'=>array((string)($finalized['post_finalize_consistency']['canonical_url']??$public_url)),'mode'=>'read_only','read_only'=>true,'args'=>array('clean_context'=>true,'visual_evidence_phase'=>'after','includeScreenshot'=>true,'visualComparison'=>(array)($task_args['visualComparison']??array()))),'instruction'=>'La sessione di lavoro è già chiusa e il prechange eliminato. Controlla il rendering anonimo dopo il purge; non ripetere la mutazione.');}else{$result['terminal']=true;$result['continuation_required']=false;$result['human_action_required']=true;}}}
                    else{$result['ephemeral_cleanup_error']=$finalized->get_error_code();$result['status']='cleanup_failed';$result['terminal']=false;$result['continuation_required']=true;$result['do_not_report_complete']=true;}
                }
            }
            if(!$passed){
                $recommendation=is_array($comparison)?(string)($comparison['mutationRecommendation']??'inspect_source_binding'):'inspect_source_binding';
                $result['next_action']=array('tool'=>'prstudio_command','arguments'=>array(
                    'objective'=>'La verifica renderizzata non soddisfa la postcondizione. Diagnostica la sorgente reale del target usando l’evidenza già raccolta; non ripetere automaticamente la stessa patch.',
                    'entity'=>'homepage','operation'=>'resolve_target','targets'=>array_values(array_filter(array((string)($contract['target_label']??''),(string)($contract['reference_label']??'')))),'mode'=>'read_only','read_only'=>true,'work_id'=>$work_id,
                    'args'=>array('visual_task_contract'=>$contract,'failed_verification'=>$comparison,'mutation_recommendation'=>$recommendation),
                ),'instruction'=>'Treat this as an unmet user outcome, not as an artifact/upload failure. Correct the real source, then verify again.');
            }
            return $result;
        }
        return $result;
    }

    /**
     * Bind a completed file readback to an explicitly named work. The work
     * session itself decides whether the resource was actually modified and
     * whether every expected final SHA still matches before auto-finalizing.
     */
    private static function bind_file_readback_lifecycle($result,string $work_id,string $owner_hash=''): array {
        if(!class_exists('PRSTUDIO_UC_Work_Session')||!method_exists('PRSTUDIO_UC_Work_Session','register_file_readback'))return array();
        $work_id=trim($work_id);
        if($work_id!==''){
            $work=PRSTUDIO_UC_Work_Session::get($work_id);
            if(!$work||!PRSTUDIO_UC_Work_Session::matches_owner($work,$owner_hash))return array();
        }
        $candidates=array();$walk=function($value)use(&$walk,&$candidates):void{
            if(!is_array($value))return;
            $path=trim((string)($value['path']??''));$sha=strtolower(trim((string)($value['sha256']??'')));
            if(''!==$path&&preg_match('/^[a-f0-9]{64}$/',$sha)&&array_key_exists('complete',$value)){
                $consistent=!array_key_exists('consistent',$value)||!empty($value['consistent']);
                $native_full_hash_witness=array_key_exists('page_sha256',$value)||array_key_exists('size_after',$value)||array_key_exists('file_changed_during_read',$value);
                $complete=!empty($value['complete'])||($consistent&&$native_full_hash_witness);
                $candidates[]=array('path'=>$path,'sha256'=>$sha,'complete'=>$complete,'consistent'=>$consistent);
            }
            foreach(array('result','steps','results','items') as $key){if(isset($value[$key]))$walk($value[$key]);}
        };$walk($result);
        $events=array();
        foreach(array_slice($candidates,0,16) as $candidate){
            $bound_id=$work_id!==''?$work_id:PRSTUDIO_UC_Work_Session::owned_file_work((string)$candidate['path'],$owner_hash);
            if($bound_id==='')continue;
            $event=PRSTUDIO_UC_Work_Session::register_file_readback($bound_id,(string)$candidate['path'],(string)$candidate['sha256'],(bool)$candidate['complete'],(bool)$candidate['consistent'],$owner_hash);
            if(!empty($event['recognized']))$events[]=$event;
            if(!empty($event['auto_finalized']))break;
        }
        if(!$events)return array();
        return count($events)===1?$events[0]:array('events'=>$events,'auto_finalized'=>(bool)array_filter($events,static fn($e)=>!empty($e['auto_finalized'])));
    }

    private static function exact_browser_tool(array $compiled): bool {
        return 'tool' === ($compiled['kind'] ?? '') && 'browser' === ($compiled['executor_lane'] ?? '');
    }

    /** Derive the isolation domain for ephemeral work locking. */
    private static function work_scope_for_args(array $args, array $compiled = array()): array {
        if (self::exact_browser_tool($compiled)) return array('browser');
        if ('wordpress_native' === ($compiled['executor_lane'] ?? '')) return array('wordpress');
        $domain=sanitize_key((string)($args['domain']??''));
        $operation=strtolower(trim((string)($args['operation']??'')));
        $entity=strtolower(trim((string)($args['entity']??'')));
        $objective=strtolower(trim((string)($args['objective']??$args['task_objective']??'')));
        $haystack=$domain.' '.$operation.' '.$entity.' '.$objective;
        // An exact browser route is authoritative even when the page happens to
        // be WordPress: it mutates/observes browser-session state, not WP state.
        if('browser'===$domain||str_starts_with($operation,'browser.'))return array('browser');
        $has_browser=(bool)preg_match('/\b(browser|tab|tabs|viewport|screenshot|playwright|cdp|scheda|finestra)\b/u',$haystack);
        $has_commerce=in_array($domain,array('woocommerce','commerce','ecommerce'),true)||(bool)preg_match('/\b(woocommerce|commerce|product|order|checkout|shipping|coupon|cart|prodotto|ordine|carrello)\b/u',$haystack);
        $has_wordpress=in_array($domain,array('wordpress','filesystem','content','theme','plugin','database','seo','site'),true)||(bool)preg_match('/\b(wordpress|filesystem|theme|plugin|wp_|content|database|seo|tema)\b/u',$haystack);
        if($has_browser&&($has_wordpress||$has_commerce)){
            $scope=array('wordpress');if($has_commerce)$scope[]='woocommerce';$scope[]='browser';return $scope;
        }
        if($has_browser)return array('browser');
        if($has_commerce)return array('wordpress','woocommerce');
        // RpConnector is a WordPress-native control plane. Hostnames and generic
        // site operations therefore default to WordPress rather than to a
        // global browser+commerce lock. Only explicit mixed intent broadens it.
        return array('wordpress');
    }

    /** Extract execution/mutation signals from nested control-plane/browser envelopes. */
    private static function result_execution_signals($value,int $depth=0): array {
        if($depth>10||!is_array($value))return array();
        $signals=array();
        foreach(array('executed','mutated') as $key){if(array_key_exists($key,$value)&&is_bool($value[$key]))$signals[$key]=$value[$key];}
        foreach(array('_control_outcome','control_outcome','details','error','result','partial') as $key){
            if(!isset($value[$key])||!is_array($value[$key]))continue;
            $nested=self::result_execution_signals($value[$key],$depth+1);
            foreach($nested as $signal=>$flag){if(!array_key_exists($signal,$signals))$signals[$signal]=$flag;}
        }
        return $signals;
    }

    /** Persist a command checkpoint without coupling resume state to a chat turn. */
    private static function checkpoint_command(array $compiled,$result,array $args,string $owner_hash): void {
        if(!class_exists('PRSTUDIO_UC_Work_Session')||!method_exists('PRSTUDIO_UC_Work_Session','checkpoint_for')) return;
        $work_id = (string)($args['work_id'] ?? '');
        if ('' === $work_id || self::compiled_route_read_only($compiled)) return;
        $active=PRSTUDIO_UC_Work_Session::resolve($work_id); if(!$active)return;
        $requested_step=sanitize_key((string)($args['facet']??''));
        $plan_ids=array(); foreach((array)($active['plan']??array()) as $stream){if(is_array($stream)&&!empty($stream['id']))$plan_ids[]=(string)$stream['id'];}
        $step=(''!==$requested_step&&in_array($requested_step,$plan_ids,true))
            ? $requested_step
            : sanitize_key((string)($compiled['workstream_id']??$compiled['intent']??$compiled['capability']??$compiled['workflow_id']??$compiled['tool']??'command'));
        if(''===$step)$step='command';
        $details=array('kind'=>(string)($compiled['kind']??''),'tool'=>(string)($compiled['tool']??''),'capability'=>(string)($compiled['capability']??''),'workflow_id'=>(string)($compiled['workflow_id']??''));
        $state='completed';
        if(is_wp_error($result)){
            $state='failed';$error_data=$result->get_error_data();$details['error']=array('code'=>$result->get_error_code(),'message'=>$result->get_error_message());
            $probe=is_array($error_data)?$error_data:array();$nested=is_array($probe['details']??null)?$probe['details']:array();
            if(array_key_exists('executed',$probe))$details['execution_observed']=(bool)$probe['executed'];
            elseif(array_key_exists('executed',$nested))$details['execution_observed']=(bool)$nested['executed'];
            elseif(in_array($result->get_error_code(),array('schema_validation_failed','capability_not_found','capability_executor_invalid','capability_executor_missing','wpaib_content_no_mutation_fields','wpaib_content_argument_conflict','wpaib_patch_count_mismatch','wpaib_file_conflict','wpaib_patch_search_required','wpaib_patch_search_hash_mismatch','wpaib_patch_path_invalid','wpaib_symlink_patch_refused','wpaib_patch_php_invalid','wpaib_patch_read_failed'),true))$details['execution_observed']=false;
            if(array_key_exists('mutated',$probe))$details['mutated']=(bool)$probe['mutated'];elseif(array_key_exists('mutated',$nested))$details['mutated']=(bool)$nested['mutated'];
        }
        elseif(is_array($result)){
            $verification=is_array($result['verification']??null)?$result['verification']:array();
            $signals=self::result_execution_signals($result);
            if(array_key_exists('executed',$signals))$details['execution_observed']=(bool)$signals['executed'];
            if(array_key_exists('mutated',$signals))$details['mutated']=(bool)$signals['mutated'];
            $result_status=strtolower((string)($result['status']??''));
            $nested_error=is_array($result['error']??null)?$result['error']:array();
            if(in_array($result_status,array('technical_error','failed','error','cancelled','expired'),true)||(!empty($nested_error['code'])&&false===($signals['executed']??null)))$state='failed';
            elseif(false===($result['terminal']??null)||in_array($result_status,array('pending','queued','waiting','running'),true)||!empty($result['continuation_required']))$state='pending';
            elseif(!empty($result['postcondition_verified'])||'verified'===(string)($result['verification_status']??'')||true===($verification['ok']??null))$state='verified';
            elseif(!empty($result['do_not_report_complete'])||in_array((string)($result['status']??''),array('awaiting_visual_verification','awaiting_visual_evidence','verification_failed'),true))$state='awaiting_verification';
            elseif(!empty($result['readback_required_before_retry'])||'executed_unverified'===(string)($result['write_outcome']??''))$state='completed_unverified';
            elseif(!empty($result['verified']))$state='verified';
            elseif(!empty($result['mutation_blocked']))$state='skipped';
            // Bind the durable checkpoint to the real asynchronous receipt.
            // Do not infer identity from objective text or dispatch another job.
            foreach(array('job_id','task_id') as $handle){
                $value=$result[$handle]??null;
                if(is_string($value)&&preg_match('/^[A-Za-z0-9_-]{1,160}$/D',$value))$details[$handle]=$value;
            }
            $details['status']=(string)($result['status']??'');
            $details['write_outcome']=(string)($result['write_outcome']??'');
            $details['readback_required_before_retry']=!empty($result['readback_required_before_retry']);
            if (is_array($result['result']['after']??null) && is_int($result['result']['id']??null)
                && PRSTUDIO_UC_Work_Session::is_redirect_operation((string)($compiled['capability']??''))
                && !in_array($state,array('failed','skipped'),true)) {
                $details['redirect'] = PRSTUDIO_UC_Work_Session::redirect_target($result['result']['after']);
                $details['execution_observed'] = true;
                $state = 'awaiting_verification';
            }
        }
        $key=trim((string)($args['idempotency_key']??''));
        try{PRSTUDIO_UC_Work_Session::checkpoint_for($work_id,$step,$state,$details,$key,$owner_hash);}catch(Throwable $ignored){}
    }

    /** Return the next persisted workstream as an executable prstudio_command continuation. */
    private static function next_workstream_action(array $args=array(),string $owner_hash=''): ?array {
        $work_id=trim((string)($args['work_id']??''));
        if($work_id===''||!class_exists('PRSTUDIO_UC_Work_Session'))return null;
        $active=PRSTUDIO_UC_Work_Session::get($work_id);
        if(!$active||'active'!==(string)($active['status']??'')||!PRSTUDIO_UC_Work_Session::matches_owner($active,$owner_hash))return null;
        $plan=array_values((array)($active['plan']??array())); if(!$plan)return null;
        $pending=array(); foreach($plan as $i=>$stream){if(!is_array($stream)||in_array((string)($stream['status']??'pending'),array('completed','verified','skipped'),true))continue;$pending[]=array($i,$stream);}
        if(!$pending)return null;
        $pick=null; foreach($pending as $row){if('deferred'!==(string)($row[1]['phase']??'current')){$pick=$row;break;}} if(null===$pick)$pick=$pending[0];
        [$index,$stream]=$pick; $objective=trim((string)($stream['execution_objective']??$stream['query']??$stream['id']??'')); if(''===$objective)return null;
        $next_args=is_array($stream['command']??null)?(array)$stream['command']:array('objective'=>$objective);
        $next_args['facet']=(string)$stream['id'];$next_args['work_id']=(string)($active['work_id']??'');
        $effect=(string)($stream['requested_effect']??'auto');
        if('read'===$effect){$next_args['mode']='read_only';$next_args['read_only']=true;}
        elseif(isset($args['mode'])&&in_array((string)$args['mode'],array('auto','execute'),true)){$next_args['mode']=(string)$args['mode'];}
        return array('tool'=>'prstudio_command','arguments'=>$next_args,'workstream_id'=>(string)$stream['id'],'workstream_index'=>(int)$index,'work_id'=>(string)($active['work_id']??''),'instruction'=>'Resume the persisted plan without restarting discovery. Batch compatible deterministic workstreams server-side; expose only phase-level checkpoints.');
    }

    /** Attach server-side continuation while persisted workstreams remain. */
    private static function attach_workstream_continuation($result,array $args,string $owner_hash=''){
        if(!is_array($result)||self::continuity_is_active($result))return $result;
        $next=self::next_workstream_action($args,$owner_hash); if(!$next)return $result;
        $result['terminal']=false;$result['continuation_required']=true;$result['status']='waiting';$result['next_action']=$next;$result['work_id']=(string)($next['work_id']??'');
        return $result;
    }

    /**
     * Build a bounded resident self-knowledge snapshot for a complex objective.
     * This is the single-authority discovery pattern: one generated local index is queried inside
     * the server, never four parallel registries or a chain of model-visible tools, and execution remains behind one
     * prstudio_command admission point.
     */
    private static function resident_preflight_snapshot(string $objective,array $request=array()): array {
        $text=function_exists('mb_strtolower')?mb_strtolower($objective,'UTF-8'):strtolower($objective);
        $workstreams=array();
        $add=static function(string $id,string $query,string $phase='current',string $effect='auto',array $extra=array()) use (&$workstreams):void {
            if(!isset($workstreams[$id]))$workstreams[$id]=array_merge(array('id'=>$id,'query'=>$query,'phase'=>$phase,'requested_effect'=>$effect),$extra);
        };
        $visual_contract=is_array($request['visual_task_contract']??null)?(array)$request['visual_task_contract']:array();
        $frontend_visual=(bool)preg_match('/\b(?:screenshot|responsive|viewport|computed style|css coverage|visual regression|wishlist|banner|layout|frontend|fouc|flash of unstyled|css rotto|visiv|render)\w*/u',$text);
        $frontend_change=(bool)preg_match('/\b(?:sistema|sistemare|correggi|correggere|fix|patch|modifica|modificare|rimuovi|rimuovere|dead css|codice morto|deve diventare|uniforma|allinea|uguale|identic)\w*/u',$text);
        $visual_change=!empty($visual_contract['visual_evidence_required'])&&!empty($visual_contract['target_binding_required']);
        if($visual_change){
            $target=(string)($visual_contract['target_label']??'');$reference=(string)($visual_contract['reference_label']??'');$labels=array_values(array_filter(array($target,$reference)));
            $comparison=array(
                'phase'=>'before','target'=>array('text'=>$target),'reference'=>array('text'=>$reference),
                'requestedTargetText'=>$target,'requireScreenshot'=>true,'requirePostcondition'=>false,
                'compareComputedStyles'=>true,'preferFocusedScreenshot'=>true,
            );
            $baseline_objective='Acquisisci prima evidenza visuale renderizzata e DOM/computed styles dei target indicati. Non modificare nulla.';
            $add('frontend_visual_baseline','browser screenshot focused DOM computed styles compare target reference','current','read',array(
                'execution_objective'=>$baseline_objective,
                'command'=>array('objective'=>$baseline_objective,'domain'=>'browser','entity'=>'browser','operation'=>'verify','targets'=>$labels,'mode'=>'read_only','read_only'=>true,'args'=>array('includeScreenshot'=>true,'detail'=>'compact','visual_evidence_phase'=>'before','visualComparison'=>$comparison)),
            ));
            $binding_objective='Risolvi in sola lettura la sorgente tecnica modificabile dei target visuali già osservati; restituisci selector/ID e ownership sorgente senza applicare modifiche.';
            $add('frontend_target_binding','WordPress rendered target ownership selector source theme template content','current','read',array(
                'execution_objective'=>$binding_objective,
                'command'=>array('objective'=>$binding_objective,'entity'=>'homepage','operation'=>'resolve_target','targets'=>$labels,'mode'=>'read_only','read_only'=>true,'args'=>array('visual_task_contract'=>$visual_contract)),
            ));
        } else {
            if($frontend_visual)$add('frontend_visual_evidence','browser responsive screenshot DOM computed styles CSS coverage network console accessibility visual regression','current','read');
            if($frontend_change&&preg_match('/\b(?:css|theme|tema|wishlist|banner|frontend|layout)\b/u',$text))$add('frontend_css_implementation','WordPress active theme CSS frontend patch theme file custom CSS ownership','current','write');
            if($frontend_visual&&$frontend_change)$add('frontend_visual_verification','browser responsive screenshot computed styles visual regression verify CSS frontend after change','current','read');
        }
        if(preg_match('/\b(?:spedizion|shipping|free shipping|flat rate|gratuit)\w*/u',$text))$add('woocommerce_shipping_native','WooCommerce shipping zones methods free shipping flat rate settings');
        if(!$visual_change&&preg_match('/\b(?:offert|sale|scont|discount|prezzo scontato)\w*/u',$text))$add('woocommerce_sale_source_of_truth','WooCommerce sale products sale price inventory catalog');
        if(preg_match('/\b(?:badge|carosello|carousel|card|archive|single product|scheda prodotto|frontend|layout)\w*/u',$text))$add('theme_dynamic_merchandising','WordPress WooCommerce theme product archive single badge carousel frontend');
        if(preg_match('/\b(?:sitemap|robots(?:\.txt)?|seo|schema\.org|google)\w*/u',$text))$add('seo_indexability','WordPress SEO sitemap robots schema indexability');
        if(preg_match('/\b(?:checkout|lcp|inp|cls|lighthouse|performance|prestazioni|javascript|coverage)\w*/u',$text)){
            $phase=preg_match('/(?:dopo|poi|successivamente|infine|after|then|later)[^.!?]{0,220}checkout/u',$text)?'deferred':'current';
            $add('checkout_performance','WooCommerce checkout performance Lighthouse LCP JavaScript coverage',$phase);
        }
        if(!$workstreams)$add('general','WordPress WooCommerce site implementation');
        $cap_ids=array();$workflow_ids=array();$skill_ids=array();$ability_ids=array();$operation_ids=array();$mapped=array();
        $unified_status=class_exists('PRSTUDIO_UC_Complete_Runtime_Registry')?PRSTUDIO_UC_Complete_Runtime_Registry::unified_status():array('available'=>false);
        foreach(array_values($workstreams) as $ws){
            $entry=$ws;$entry['operations']=array();$entry['capabilities']=array();$entry['workflows']=array();$entry['skills']=array();$entry['native_abilities']=array();
            try{
                $r=class_exists('PRSTUDIO_UC_Complete_Runtime_Registry')
                    ? PRSTUDIO_UC_Complete_Runtime_Registry::search_unified($ws['query'],array('limit'=>36,'per_kind_limit'=>6,'hydrate_limit'=>72))
                    : array();
            }catch(Throwable $ignored){$r=array();}
            $grouped=is_array($r['grouped']??null)?(array)$r['grouped']:array();
            foreach((array)($grouped['capabilities']??array()) as $item){
                if(!is_array($item)||empty($item['id']))continue;$id=(string)$item['id'];if(isset($cap_ids[$id]))continue;$cap_ids[$id]=true;
                $entry['capabilities'][]=array('id'=>$id,'domain'=>(string)($item['domain']??''),'description'=>(string)($item['description']??''),'read_only'=>(bool)($item['read_only']??false),'risk_level'=>(string)($item['risk_level']??''),'score'=>(int)($item['score']??0));
                if(count($entry['capabilities'])>=4)break;
            }
            foreach((array)($grouped['workflows']??array()) as $item){
                if(!is_array($item)||empty($item['id']))continue;$id=(string)$item['id'];if(isset($workflow_ids[$id]))continue;$workflow_ids[$id]=true;
                $entry['workflows'][]=array('id'=>$id,'domain'=>(string)($item['domain']??''),'label'=>(string)($item['label']??''),'score'=>(int)($item['score']??0));
                if(count($entry['workflows'])>=3)break;
            }
            foreach((array)($grouped['skills']??array()) as $item){
                if(!is_array($item)||empty($item['id']))continue;$id=(string)$item['id'];if(isset($skill_ids[$id]))continue;$skill_ids[$id]=true;
                $entry['skills'][]=array('id'=>$id,'role'=>'advisory_how','domain'=>(string)($item['domain']??''),'score'=>(int)($item['score']??0));
                if(count($entry['skills'])>=3)break;
            }
            foreach((array)($grouped['wordpress_abilities']??array()) as $item){
                if(!is_array($item)||empty($item['id']))continue;$id=(string)$item['id'];if(isset($ability_ids[$id]))continue;$ability_ids[$id]=true;
                $entry['native_abilities'][]=array('name'=>$id,'source'=>'local_authority_static_knowledge','availability'=>'check_at_execution_time');
                if(count($entry['native_abilities'])>=3)break;
            }
            $execute_kinds=array_values(array_filter(array_map('strval',(array)($unified_status['role_policy']['execute']??array()))));
            foreach($execute_kinds as $kind){
                if('capabilities'===$kind)continue;
                foreach((array)($grouped[$kind]??array()) as $item){
                    if(!is_array($item)||empty($item['id']))continue;$id=$kind.':'.(string)$item['id'];if(isset($operation_ids[$id]))continue;$operation_ids[$id]=true;
                    $entry['operations'][]=array('id'=>(string)$item['id'],'kind'=>$kind,'domain'=>(string)($item['domain']??''),'action'=>(string)($item['action']??''),'executor'=>(string)($item['executor']??''),'score'=>(int)($item['score']??0));
                    if(count($entry['operations'])>=6)break 2;
                }
            }
            $entry['resolver']=array('system'=>'unified-operation-index-v1','semantic_searches'=>(int)($r['semantic_searches']??1),'index_hash'=>(string)($r['index_hash']??''));
            $mapped[]=$entry;
        }
        return array(
            'strategy'=>'unified_local_authority_resolve_plan_execute',
            'model_visible_discovery_calls'=>0,
            'public_execution_tool'=>'prstudio_command',
            'workstreams'=>$mapped,
            'inventory'=>array(
                'unified_objects'=>(int)($unified_status['object_count']??0),'unified_tokens'=>(int)($unified_status['token_count']??0),
                'capabilities_seen'=>count($cap_ids),'workflows_seen'=>count($workflow_ids),'skills_seen'=>count($skill_ids),'native_abilities_seen'=>count($ability_ids),'operations_seen'=>count($operation_ids),
                'skills_total'=>(int)($unified_status['counts']['skills']??0),'authority_mode'=>(string)($unified_status['authority_mode']??'unavailable'),'authority_index_hash'=>(string)($unified_status['index_hash']??''),
            ),
            'selection_policy'=>array(
                'single_static_discovery_authority'=>true,
                'legacy_parallel_registry_searches'=>false,
                'skills_are_advisory_not_executors'=>true,
                'live_wordpress_abilities_are_availability_only'=>true,
                'native_application_resource_before_filesystem'=>true,
                'wordpress_woocommerce_before_browser_for_native_state'=>true,
                'browser_for_rendered_observation_and_verification'=>true,
                'visual_change_observes_before_mutation'=>true,
                'target_binding_precedes_mutation'=>true,
                'artifact_creation_is_not_postcondition_verification'=>true,
                'deferred_workstreams_execute_after_current_workstreams'=>true,
                'filesystem_delete_requires_explicit_filesystem_target'=>true,
            ),
            'completion_contract'=>$visual_contract,
        );
    }

    /**
     * One bounded, read-only site snapshot used by the planner instead of a fan
     * out of repeated probes.  It stays inside the already authenticated
     * WordPress executor request; the standalone control plane never needs the
     * WordPress bootstrap merely to know RpSuite itself.
     */
    private static function aggregated_site_snapshot(string $objective=''): array {
        global $wp_version;
        $theme=array();
        if(function_exists('wp_get_theme')){
            try{$t=wp_get_theme();$theme=array('stylesheet'=>(string)$t->get_stylesheet(),'template'=>(string)$t->get_template(),'name'=>(string)$t->get('Name'),'version'=>(string)$t->get('Version'));}catch(Throwable $ignored){}
        }
        $active_plugins=array();
        if(function_exists('get_option')){
            foreach((array)get_option('active_plugins',array()) as $plugin){if(is_string($plugin)&&''!==$plugin)$active_plugins[]=sanitize_text_field($plugin);}
        }
        $network_plugins=array();
        if(function_exists('is_multisite')&&is_multisite()&&function_exists('get_site_option')){
            foreach(array_keys((array)get_site_option('active_sitewide_plugins',array())) as $plugin){if(is_string($plugin)&&''!==$plugin)$network_plugins[]=sanitize_text_field($plugin);}
        }
        sort($active_plugins,SORT_STRING);sort($network_plugins,SORT_STRING);
        $woo_active=class_exists('WooCommerce')||function_exists('WC');
        $shipping=array();
        if($woo_active&&class_exists('WC_Shipping_Zones')){
            try{
                foreach((array)WC_Shipping_Zones::get_zones() as $zone){
                    if(!is_array($zone))continue;
                    $methods=array();
                    foreach((array)($zone['shipping_methods']??array()) as $method){
                        if(!is_object($method))continue;
                        $methods[]=array('id'=>(string)($method->id??''),'instance_id'=>(int)($method->instance_id??0),'enabled'=>(string)($method->enabled??''),'title'=>(string)($method->title??''));
                    }
                    $shipping[]=array('zone_id'=>(int)($zone['zone_id']??0),'zone_name'=>(string)($zone['zone_name']??''),'methods'=>$methods);
                }
                if(method_exists('WC_Shipping_Zones','get_zone')){
                    $rest=WC_Shipping_Zones::get_zone(0);$methods=array();
                    if(is_object($rest)&&method_exists($rest,'get_shipping_methods')){foreach((array)$rest->get_shipping_methods() as $method){if(is_object($method))$methods[]=array('id'=>(string)($method->id??''),'instance_id'=>(int)($method->instance_id??0),'enabled'=>(string)($method->enabled??''),'title'=>(string)($method->title??''));}}
                    $shipping[]=array('zone_id'=>0,'zone_name'=>'Locations not covered by other zones','methods'=>$methods);
                }
            }catch(Throwable $ignored){$shipping=array();}
        }
        $front=array('show_on_front'=>'','page_on_front'=>0,'page_for_posts'=>0,'template'=>'');
        if(function_exists('get_option')){
            $front['show_on_front']=(string)get_option('show_on_front','posts');$front['page_on_front']=(int)get_option('page_on_front',0);$front['page_for_posts']=(int)get_option('page_for_posts',0);
            if($front['page_on_front']&&function_exists('get_page_template_slug')){$front['template']=(string)get_page_template_slug($front['page_on_front']);}
        }
        $seo=array();
        $seo_checks=array('wordpress-seo/wp-seo.php'=>'yoast','seo-by-rank-math/rank-math.php'=>'rank_math','all-in-one-seo-pack/all_in_one_seo_pack.php'=>'aioseo','wp-seopress/seopress.php'=>'seopress');
        foreach($seo_checks as $file=>$name){if(in_array($file,$active_plugins,true)||in_array($file,$network_plugins,true))$seo[]=$name;}
        $cache=array();
        foreach(array_merge($active_plugins,$network_plugins) as $file){$low=strtolower($file);if(preg_match('/(?:cache|rocket|litespeed|autoptimize|perfmatters|w3-total|cloudflare)/',$low))$cache[]=$file;}
        $hashes=array();
        if(function_exists('get_stylesheet_directory')){
            $dir=(string)get_stylesheet_directory();
            foreach(array('style.css','functions.php','theme.json') as $rel){$path=$dir.DIRECTORY_SEPARATOR.$rel;if(is_file($path)&&is_readable($path)){$hashes[$rel]=array('sha256'=>hash_file('sha256',$path),'bytes'=>(int)filesize($path),'owner'=>'active_theme');}}
        }
        return array(
            'snapshot_type'=>'site.snapshot','site_calls'=>1,'read_only'=>true,'captured_at'=>gmdate('c'),
            'wordpress'=>array('version'=>(string)$wp_version,'state'=>'bootstrapped'),
            'active_theme'=>$theme,'plugins'=>array('active'=>$active_plugins,'network_active'=>$network_plugins),
            'woocommerce'=>array('active'=>$woo_active,'shipping_zones'=>$shipping),
            'homepage_ownership'=>$front,
            'seo'=>array('providers'=>$seo,'sitemap_provider'=>function_exists('wp_sitemaps_get_server')?'wordpress_core_or_filtered':'plugin_or_custom','robots_source'=>'wordpress_filter_or_physical_file'),
            'performance_stack'=>array_values(array_unique($cache)),
            'relevant_hashes'=>$hashes,
            'objective_hash'=>hash('sha256',trim($objective)),
        );
    }

    /**
     * Fast, non-mutating preflight for large objectives. It deliberately avoids
     * render-source scans and filesystem text searches: those are performed only
     * by the exact workstream that needs them. This keeps the first call bounded
     * and prevents the client timeout/fan-out loop seen in live use.
     */
    private static function resident_preflight_context(array $args,string $owner_hash=''): array {
        $objective=trim((string)($args['objective']??$args['task_objective']??''));
        $preflight=self::resident_preflight_snapshot($objective,$args);
        $theme=array();
        if(function_exists('wp_get_theme')){
            try{$t=wp_get_theme();$theme=array('stylesheet'=>(string)$t->get_stylesheet(),'template'=>(string)$t->get_template(),'name'=>(string)$t->get('Name'),'version'=>(string)$t->get('Version'));}catch(Throwable $ignored){}
        }
        $work=array();$requested_work_id=trim((string)($args['work_id']??''));
        // A generic read-only preflight must not create, adopt, checkpoint or
        // otherwise mutate work lifecycle state. Only an explicit work_id may
        // bind the diagnostic response to an existing work, and even then this
        // path is observational only.
        if(''!==$requested_work_id&&class_exists('PRSTUDIO_UC_Work_Session')){
            try{
                $active=PRSTUDIO_UC_Work_Session::resolve($requested_work_id);
                if($active&&'active'===(string)($active['status']??'')&&PRSTUDIO_UC_Work_Session::matches_owner($active,$owner_hash)){
                    $work=array('work_id'=>(string)($active['work_id']??''),'status'=>(string)($active['status']??''),'checkpoint'=>(array)($active['checkpoint']??array()),'completion_contract'=>(array)($active['completion_contract']??array()),'finalization_gate'=>(array)($active['finalization_gate']??array()));
                }
            }catch(Throwable $ignored){}
        }
        return array(
            'ok'=>true,'status'=>'completed','terminal'=>false,'context_only'=>true,'continuation_required'=>true,
            'objective'=>$objective,'site_url'=>function_exists('home_url')?home_url('/'):'','active_theme'=>$theme,
            'woocommerce_active'=>class_exists('WooCommerce')||function_exists('WC'),'site_snapshot'=>self::aggregated_site_snapshot($objective),'site_snapshot_count'=>1,'resident_preflight'=>$preflight,'work'=>$work,
            'read_only'=>true,'write_performed'=>false,'verified'=>true,
            'next_action'=>(''!==$requested_work_id?self::next_workstream_action($args,$owner_hash):null)?:array('tool'=>'prstudio_command','arguments'=>array_filter(array('objective'=>$objective,'work_id'=>(string)($work['work_id']??'')),static fn($v)=>''!==$v),'instruction'=>'Continue the requested objective. A read-only preflight without work_id does not adopt or alter any existing work.'),
            'execution_policy'=>array('one_workstream_per_call'=>false,'server_side_batching'=>true,'model_visible_phase_budget'=>3,'checkpoint_after_each_internal_step'=>true,'read_only_never_promoted_to_write'=>true,'unknown_write_outcome_requires_readback_before_retry'=>true),
            'evidence'=>'resident_fast_preflight'
        );
    }

    /** Resolve WordPress implementation context without leaving RpSuite. */
    private static function site_implementation_context(array $args) {
        $objective=trim((string)($args['objective']??$args['task_objective']??''));
        $url=trim((string)($args['url']??''));
        if(''===$url){
            foreach((array)($args['targets']??array()) as $target){if(is_string($target)&&preg_match('#^https?://#i',$target)){$url=$target;break;}}
        }
        if(''===$url)$url=home_url('/');
        if(!class_exists('PRSTUDIO_UC_Render_Source_Resolver'))return new WP_Error('prstudio_render_source_unavailable','WordPress render-source resolver unavailable.',array('status'=>503));
        $resolved=PRSTUDIO_UC_Render_Source_Resolver::resolve(array('url'=>$url));
        if(is_wp_error($resolved))return $resolved;
        $theme=wp_get_theme();$stylesheet=(string)$theme->get_stylesheet();
        $work_id=trim((string)($args['work_id']??''));$work=array();$contract=array();
        if(''!==$work_id&&class_exists('PRSTUDIO_UC_Work_Session')){
            $work=PRSTUDIO_UC_Work_Session::resolve($work_id);
            if(is_array($work)&&is_array($work['completion_contract']??null))$contract=(array)$work['completion_contract'];
        }
        if(!$contract&&is_array($args['visual_task_contract']??null))$contract=(array)$args['visual_task_contract'];
        $terms=array();
        foreach(array('target_label','reference_label','baseline_target_text') as $key){if(!empty($contract[$key]))$terms[]=trim((string)$contract[$key]);}
        if(is_array($contract['baseline_visual_comparison']??null)){
            $baseline=(array)$contract['baseline_visual_comparison'];
            if(!empty($baseline['target']['text']))$terms[]=trim((string)$baseline['target']['text']);
            if(!empty($baseline['reference']['text']))$terms[]=trim((string)$baseline['reference']['text']);
        }
        if(preg_match_all('/["“”«»]([^"“”«»]{2,80})["“”«»]/u',$objective,$m)){foreach((array)$m[1] as $v)$terms[]=trim((string)$v);}
        if(preg_match('/(?:sopra|prima di|above|before)\s+(?:il\s+|la\s+|the\s+)?(?:modulo\s+|sezione\s+|section\s+|module\s+)?([^,.;]{3,80})/iu',$objective,$m))$terms[]=trim((string)$m[1]);
        if(false!==stripos($objective,'IN OFFERTA'))$terms[]='IN OFFERTA';
        $terms=array_values(array_unique(array_filter(array_map(static fn($v)=>trim(preg_replace('/\s+/u',' ',(string)$v)), $terms),static fn($v)=>strlen($v)>=2)));
        $matches=array();
        if(class_exists('WPAIB_Files')){
            $theme_root='wp-content/themes/'.$stylesheet;
            foreach(array_slice($terms,0,6) as $term){
                $search=WPAIB_Files::search($term,$theme_root,array('php','html','css','js','json'),0,25);
                if(!is_wp_error($search))$matches[]=array('term'=>$term,'result'=>$search);
            }
        }
        // A visual target-binding continuation already owns a resident plan and
        // baseline. Re-running generic preflight here would reintroduce parallel
        // discovery and can contaminate this narrowly scoped workstream.
        $preflight=$contract?array(
            'source'=>'active_visual_work','work_id'=>$work_id,'completion_contract'=>$contract,
            'selection_policy'=>array('reuse_baseline'=>true,'no_generic_rediscovery'=>true,'target_binding_before_mutation'=>true),
        ):self::resident_preflight_snapshot($objective,$args);
        $sale_context=null;
        $objective_lc=function_exists('mb_strtolower')?mb_strtolower($objective,'UTF-8'):strtolower($objective);
        $mentions_sale=false;
        foreach(array('offerta','offerte','on sale','on_sale','sale price','prezzo scontato','sconto','carosello') as $sale_term){if(false!==strpos($objective_lc,$sale_term)){$mentions_sale=true;break;}}
        if(!$contract && $mentions_sale && function_exists('wc_get_product_ids_on_sale')){
            $raw_ids=array_values(array_unique(array_map('absint',(array)wc_get_product_ids_on_sale())));
            $visible_ids=array();
            foreach($raw_ids as $product_id){
                if(!$product_id||!function_exists('wc_get_product'))continue;
                $product=wc_get_product($product_id);
                if(!$product||!is_object($product)||!method_exists($product,'is_on_sale')||!$product->is_on_sale())continue;
                if(method_exists($product,'is_visible')&&!$product->is_visible())continue;
                $visible_ids[]=$product_id;
            }
            $sale_context=array(
                'source_of_truth'=>'wc_get_product_ids_on_sale + WC_Product::is_on_sale()',
                'category_membership_is_source_of_truth'=>false,
                'visible_on_sale_product_ids'=>$visible_ids,
                'count'=>count($visible_ids),
                'consistency_rule'=>'Carousel, sale archive/page and IN OFFERTA badges must derive from the same current WooCommerce on-sale set; category membership alone must not qualify a product.',
                'badge_rule'=>'Render IN OFFERTA only when the concrete WC_Product reports is_on_sale() true.',
                'archive_rule'=>'Build the Offerte view from the same on-sale IDs/query and catalog visibility rather than a manually maintained Offerte category.',
            );
        }
        return array(
            'ok'=>true,'status'=>'completed','context_only'=>true,'continuation_required'=>true,
            'objective'=>$objective,'site_url'=>home_url('/'),'requested_url'=>$url,
            'active_theme'=>array('stylesheet'=>$stylesheet,'template'=>(string)$theme->get_template(),'name'=>(string)$theme->get('Name'),'version'=>(string)$theme->get('Version'),'directory'=>get_stylesheet_directory()),
            'render_source'=>$resolved,'source_matches'=>$matches,'woocommerce_sale_context'=>$sale_context,
            'resident_preflight'=>$preflight,'work_id'=>$work_id,'completion_contract'=>$contract,
            'target_binding'=>array(
                'target_selector'=>(string)($contract['target_selector']??''),'reference_selector'=>(string)($contract['reference_selector']??''),
                'difference_class'=>(string)($contract['difference_class']??''),'mutation_recommendation'=>(string)($contract['mutation_recommendation']??''),
                'baseline_target_text'=>(string)($contract['baseline_target_text']??''),'source_terms'=>$terms,
            ),
            'mutation_strategy'=>(string)($contract['mutation_recommendation']??'inspect_source_binding'),
            'mutation_policy'=>array(
                'content_source'=>'If the baseline classifies a content mismatch, edit the authoritative text/content source; do not use CSS to rewrite source casing.',
                'presentation_source'=>'If only computed presentation differs, modify the owning style/CSS source with the narrowest stable selector.',
                'content_source_then_presentation_source'=>'Correct source content first, then only the computed-style differences that remain.',
                'target_binding_must_precede_write'=>true,'reuse_existing_baseline'=>true,
            ),
            'native_next_operations'=>array('read_theme_file','patch_theme_file','write_theme_file','read_file','patch_file','wordpress_content_transaction','commerce_settings_manage','inventory_manage','seo_manage'),
            'next_action'=>array('tool'=>'prstudio_command','arguments'=>array('objective'=>$objective,'work_id'=>$work_id,'targets'=>(array)($args['targets']??array())),'instruction'=>'Continue under this exact work_id. Choose the narrow native mutation from target_binding/source_matches and mutation_strategy; do not rediscover capabilities and do not report completion until the rendered postcondition gate passes.'),
            'theme_target_rule'=>'Omit theme/stylesheet/slug or use active/current; server resolves get_stylesheet() automatically.',
            'external_discovery_required'=>false,'execution_owner'=>'rpsuite_wordpress_native','provider_substitution_allowed'=>false,'external_discovery_forbidden_for_resident_facts'=>array('Jetpack','WPVibe','Desktop Commander','Remote Desktop','generic browser discovery','alternate WordPress connector','public web search for live rendered state'),
            'browser_role'=>$contract?'authoritative visual evidence before mutation and rendered verification after mutation':'post-mutation rendered verification unless the requested target is an external UI',
            'evidence'=>'wordpress_native_runtime_context'
        );
    }

    /**
     * Keep transport/correlation metadata outside capability arguments.
     * Capability schemas are intentionally strict; internal envelope metadata
     * must never make an otherwise valid database/filesystem/etc. request fail
     * validation with `additionalProperties=false`.
     *
     * @return array{0:array,1:array}
     */
    private static function split_capability_transport(array $arguments,array $source_args=array()): array {
        $meta=array();
        foreach(array($source_args,$arguments) as $source){
            if(!isset($meta['correlation_id'])&&isset($source['_prstudio_correlation_id']))$meta['correlation_id']=(string)$source['_prstudio_correlation_id'];
            if(!isset($meta['lane_token'])){
                if(isset($source['lane_token'])&&''!==(string)$source['lane_token'])$meta['lane_token']=(string)$source['lane_token'];
                elseif(isset($source['lane_handle'])&&''!==(string)$source['lane_handle'])$meta['lane_token']=(string)$source['lane_handle'];
            }
            if(!isset($meta['lane_id'])&&isset($source['_prstudio_lane_id']))$meta['lane_id']=(string)$source['_prstudio_lane_id'];
            if(!isset($meta['client_id'])&&isset($source['_client_id']))$meta['client_id']=(string)$source['_client_id'];
            if(!isset($meta['attempt'])&&isset($source['_prstudio_attempt']))$meta['attempt']=(int)$source['_prstudio_attempt'];
        }
        $clean=$arguments;
        foreach(array('_prstudio_correlation_id','_prstudio_lane_id','_client_id','lane_token','lane_handle','_prstudio_attempt') as $key)unset($clean[$key]);
        foreach(array_keys($clean) as $key){if(is_string($key)&&str_starts_with($key,'_prstudio_'))unset($clean[$key]);}
        return array($clean,$meta);
    }

    /** RpSuite 2.0.0: execute a prepared compiled leaf without returning to the model. */
    private static function execute_compiled_leaf(array $route,array $auth,array $source_args=array(),bool $single=false) {
        if(PRSTUDIO_UC_Execution_Guard::simulation($source_args))return self::preflight_plan($route,$source_args);
        if(PRSTUDIO_UC_Execution_Guard::restricted()&&!self::compiled_route_read_only($route))return new WP_Error('prstudio_executor_write_forbidden','Read-only execution cannot dispatch a mutation.',array('status'=>409,'executed'=>false,'mutated'=>false,'plan'=>self::preflight_plan($route,$source_args)['plan']));
        $kind=(string)($route['kind']??'');
        $routed_args=(array)($route['arguments']??array());
        if('capability'!==$kind){
            $routed_args['_mcp_operation_context']=array('intent'=>(string)($route['intent']??''),'executor_lane'=>(string)($route['executor_lane']??''),'read_only'=>self::compiled_route_read_only($route),'targets'=>(array)($route['targets']??array()),'correlation_id'=>(string)($source_args['_prstudio_correlation_id']??''));
            foreach(array('_prstudio_correlation_id','_prstudio_lane_id','_client_id','lane_token','_prstudio_attempt','idempotency_key','request_id') as $carry){
                if(isset($source_args[$carry])&&!isset($routed_args[$carry]))$routed_args[$carry]=$source_args[$carry];
            }
        }
        if('hot_arsenal'===$kind){
            $fallback=array('intent'=>(string)($route['intent']??''),'params'=>$routed_args);
            $targets=(array)($route['targets']??array());
            if(1===count($targets))$fallback['target']=$targets[0];
            elseif($targets)$fallback['params']['ids']=$targets;
            $resolved=PRSTUDIO_UC_Do::resolve($fallback);
            if(is_wp_error($resolved))return $resolved;
            return self::execute_compiled_leaf((array)$resolved,$auth,$source_args,$single);
        }
        if('builtin'===$kind){
            return PRSTUDIO_UC_Command_Compiler::execute_builtin((string)($route['handler']??''),$routed_args);
        }
        if('capability'===$kind){
            $capability=(string)($route['capability']??($route['id']??''));
            if(''===$capability)return new WP_Error('prstudio_command_capability_missing','Compiled command has no capability.',array('status'=>500));
            [$routed_args,$transport]=self::split_capability_transport($routed_args,$source_args);
            if(class_exists('PRSTUDIO_UC_Hot_Arsenal'))$routed_args=PRSTUDIO_UC_Hot_Arsenal::adapt_capability_arguments($capability,$routed_args,null);
            // Adaptors are not allowed to leak transport metadata back into a strict capability schema.
            [$routed_args,$adapted_transport]=self::split_capability_transport($routed_args,$source_args);
            $transport=array_replace($adapted_transport,$transport);
            $request=array('capability'=>$capability,'arguments'=>$routed_args,'execution_mode'=>'sync','_owner_client_id'=>(string)($auth['client_id']??''));
            $request['public_context']=array('intent'=>(string)($route['intent']??$capability),'executor_lane'=>(string)($route['executor_lane']??'wordpress_native'),'read_only'=>self::compiled_route_read_only($route),'targets'=>(array)($route['targets']??array()),'correlation_id'=>(string)($transport['correlation_id']??''));
            if(isset($source_args['dry_run']))$request['dry_run']=(bool)$source_args['dry_run'];
            if(!empty($source_args['idempotency_key']))$request['idempotency_key']=(string)$source_args['idempotency_key'];
            if(!empty($source_args['work_id']))$request['work_id']=(string)$source_args['work_id'];
            if(!empty($transport['correlation_id']))$request['request_id']=(string)$transport['correlation_id'];
            if(!empty($transport['lane_token']))$request['lane_token']=(string)$transport['lane_token'];
            if($single&&!self::compiled_route_read_only($route)&&empty($request['dry_run'])&&!empty($request['work_id'])&&class_exists('PRSTUDIO_UC_Work_Session')) {
                $result=PRSTUDIO_UC_Work_Session::execute_nonfile_recoverable((string)$request['work_id'],self::owner_hash($auth),$capability,$routed_args,static fn()=>PRSTUDIO_UC_Execution_Gateway::execute($request));
            }else $result=PRSTUDIO_UC_Execution_Gateway::execute($request);
            if(is_array($result))$result['_compiled_route']=array('kind'=>'capability','capability'=>$capability,'verification'=>'inline');
            return $result;
        }
        if('workflow'===$kind){
            $wa=array('action'=>'run','workflow_id'=>(string)($route['workflow_id']??($route['id']??'')),'inputs'=>$routed_args,'stop_on_error'=>true);
            if(isset($source_args['dry_run']))$wa['dry_run']=(bool)$source_args['dry_run'];
            if(!empty($source_args['idempotency_key']))$wa['idempotency_key']=(string)$source_args['idempotency_key'];
            if(!empty($source_args['work_id']))$wa['work_id']=(string)$source_args['work_id'];
            if(!empty($source_args['request_id']))$wa['request_id']=(string)$source_args['request_id'];
            return self::execute_enterprise_workflow($wa,$auth);
        }
        if('tool'===$kind){
            $tool=(string)($route['tool']??($route['id']??''));
            if(''===$tool||in_array($tool,array('prstudio_command','prstudio_do'),true))return new WP_Error('prstudio_command_recursive','Compiled command resolved recursively.',array('status'=>500));
            // The standalone gateway can invoke a compiled Browser tool
            // without passing through MCP tools/call's remember_owned_tasks().
            // Bind ownership before dispatch so status authorization can rely
            // on the persistent task itself, even across independent requests.
            if ( str_starts_with( $tool, 'browser_' ) || 'local_studio' === $tool ) {
                $routed_args['_mcp_owner_hash'] = self::owner_hash( $auth );
            }
            return self::call_tool($tool,$routed_args,$auth);
        }
        return new WP_Error('prstudio_command_kind_invalid','Compiled command route kind is invalid.',array('status'=>500,'kind'=>$kind));
    }

    /** RpSuite 2.0.0: execute one compiled plan; compound DAG nodes bind previous outputs server-side. */
    private static function execute_compiled_command(array $compiled,array $auth,array $source_args=array()) {
        if('compound'!==(string)($compiled['kind']??''))return self::execute_compiled_leaf($compiled,$auth,$source_args,true);
        $steps=(array)($compiled['steps']??array());$results=array();$executed=array();
        foreach ($steps as $planned) {
            $lane = $planned['executor_lane'] ?? '';
            $intent = $planned['intent'] ?? '';
            // This tool inspects the WordPress PHP workbench synchronously.
            $resident_status = ($planned['kind'] ?? '') === 'tool'
                && ($planned['tool'] ?? '') === 'engineering_status'
                && self::compiled_route_read_only($planned);
            if ('browser' === $lane && !$resident_status
                && 'browser.task.status' !== $intent) {
                return new WP_Error('compound_async_requires_orchestrator_sequence',
                    'Execute asynchronous steps one at a time. Poll the original handle and bind its verified output before continuing.',
                    array('status'=>400,'executed'=>false,'mutated'=>false,'plan'=>$compiled,'next_step_index'=>0));
            }
        }
        $waves=(array)($compiled['dag']['waves']??array());
        if(!$waves){$waves=array(array_map(static fn($i)=>'n'.$i,array_keys($steps)));}
        foreach($waves as $wave){
            foreach((array)$wave as $node_id){
                $index=(int)preg_replace('/\D+/','',(string)$node_id);
                if(!isset($steps[$index])||!is_array($steps[$index]))continue;
                $step=PRSTUDIO_UC_Command_Compiler::bind_step($steps[$index],$results);
                if (is_wp_error($step)) {
                    return new WP_Error($step->get_error_code(), $step->get_error_message(), $step->get_error_data() + array(
                        'partial_results'=>$results, 'executed_nodes'=>$executed, 'failed_step'=>$index,
                        'do_not_repeat_mutation'=>!empty($results), 'readback_required_before_retry'=>!empty($results),
                    ));
                }
                $step_source=$source_args;
                if(!empty($source_args['idempotency_key']))$step_source['idempotency_key']=hash('sha256','compound-step|'.$source_args['idempotency_key'].'|'.$node_id);
                $result=self::execute_compiled_leaf($step,$auth,$step_source);
                if(is_wp_error($result))return new WP_Error($result->get_error_code(),$result->get_error_message(),array_replace((array)$result->get_error_data(),array('partial_results'=>$results,'executed_nodes'=>$executed,'failed_step'=>$index,'correlation_id'=>(string)($source_args['_prstudio_correlation_id']??''),'do_not_repeat_mutation'=>!empty($results),'readback_required_before_retry'=>!empty($results))));
                $results[$index]=$result;$executed[]=(string)$node_id;
                $status = strtolower((string)($result['status'] ?? 'completed'));
                $observed = PRSTUDIO_UC_Outcome::normalize(array('ok'=>true,'status'=>$status,'result'=>$result));
                $pending = false === ($result['terminal'] ?? null) || !empty($result['continuation_required'])
                    || in_array($status, array('pending','queued','running','ready','waiting','waiting_external','waiting_for_browser'), true);
                $verified = $observed['verified'] ?? null;
                if ($pending || false === ($result['ok'] ?? true) || false === $verified
                    || in_array($observed['status'], array('technical_error','error','failed','cancelled','expired','dead_letter','execution_result_unverified'), true)
                    || (!self::compiled_route_read_only($step) && true !== $verified)) {
                    return new WP_Error('compound_step_not_verified', 'Compound stopped at an unfinished or uncertain step. Inspect its original result before continuing.', array(
                        'status'=>409, 'partial_results'=>$results, 'executed_nodes'=>$executed, 'failed_step'=>$index,
                        'correlation_id'=>(string)($source_args['_prstudio_correlation_id']??''),
                        'do_not_repeat_mutation'=>true, 'readback_required_before_retry'=>true, 'retryable'=>false,
                    ));
                }
            }
        }
        ksort($results);$results=array_values($results);
        return array('ok'=>true,'compiled'=>true,'compiler_version'=>PRSTUDIO_UC_Command_Compiler::VERSION,'kind'=>'compound','intent'=>(string)($compiled['intent']??'compound'),'steps'=>$results,'dag'=>(array)($compiled['dag']??array()),'executed_nodes'=>$executed,'verified'=>true,'verification'=>'inline','normal_discovery_round_trips'=>0,'single_execution_plane'=>true);
    }

    /** Public control helpers share the same resident registries and primary router. */
    private static function public_control_introspect(array $args): array {
        $query=trim((string)($args['query']??''));
        if(''===$query)$query='RpSuite capabilities workflows skills executors browser wordpress recovery';
        $snapshot=self::resident_preflight_snapshot($query);
        return array(
            'ok'=>true,'site_calls'=>0,'source'=>'wordpress_resident_registry','query'=>$query,
            'public_tools'=>self::SURFACE_ESSENTIAL,
            'primary_execution_tool'=>'prstudio_command',
            'self_knowledge_complete'=>true,
            'resident_preflight'=>$snapshot,
        );
    }

    private static function public_control_submit(array $args,array $auth) {
        $objective=trim((string)($args['objective']??''));
        if(''===$objective)return new WP_Error('objective_required','objective is required.',array('status'=>400));
        $preflight=self::resident_preflight_snapshot($objective,$args);
        $work=array();
        if(class_exists('PRSTUDIO_UC_Work_Session')){
            try{
                $requested_work_id=(string)($args['work_id']??'');
                $active=method_exists('PRSTUDIO_UC_Work_Session','ensure_for_objective')?PRSTUDIO_UC_Work_Session::ensure_for_objective($objective,$requested_work_id,self::work_scope_for_args($args),self::owner_hash($auth)):PRSTUDIO_UC_Work_Session::active();
                if(is_wp_error($active))return $active;
                if(!$active)$active=PRSTUDIO_UC_Work_Session::begin(array('description'=>$objective,'objective'=>$objective,'scope'=>self::work_scope_for_args($args),'_owner_hash'=>self::owner_hash($auth)));
                $work=PRSTUDIO_UC_Work_Session::set_plan((array)($preflight['workstreams']??array()),$objective,(string)($active['work_id']??''));
                $contract=(array)($preflight['completion_contract']??array());
                if($contract&&method_exists('PRSTUDIO_UC_Work_Session','set_completion_contract'))$work=PRSTUDIO_UC_Work_Session::set_completion_contract((string)($work['work_id']??''),$contract);
            }catch(Throwable $ignored){$work=array();}
        }
        $work_id=(string)($work['work_id']??'');
        $next=self::next_workstream_action(array_merge($args,array('work_id'=>$work_id)),self::owner_hash($auth));
        if(!$next)$next=array('tool'=>'prstudio_command','arguments'=>array('objective'=>$objective,'work_id'=>$work_id));
        return array(
            'ok'=>true,'status'=>'accepted','terminal'=>false,'continuation_required'=>true,
            'site_calls'=>0,'job_id'=>$work_id,'work_id'=>$work_id,'resident_preflight'=>$preflight,
            'next_action'=>$next,'primary_execution_tool'=>'prstudio_command',
        );
    }

    private static function public_control_job(array $args,array $auth) {
        $job_id=trim((string)($args['job_id']??''));
        if(''===$job_id)return new WP_Error('job_id_required','job_id is required.',array('status'=>400));
        if(str_starts_with($job_id,'work_')&&class_exists('PRSTUDIO_UC_Work_Session')){
            $work=PRSTUDIO_UC_Work_Session::get($job_id);
            if(!$work){
                $receipt=PRSTUDIO_UC_Work_Session::completion_receipt($job_id,self::owner_hash($auth));
                if($receipt)return array('ok'=>true,'job_id'=>$job_id,'work_id'=>$job_id,'status'=>$receipt['status'],'terminal'=>true,'verified'=>$receipt['verified'],'work_released'=>true,'result'=>$receipt,'site_calls'=>0);
            }
            if(!$work||!PRSTUDIO_UC_Work_Session::matches_owner($work,self::owner_hash($auth)))return new WP_Error('job_not_found','Work session not found.',array('status'=>404));
            unset($work['_owner_hash']);
            if (!empty($work['checkpoint']['last_details']['redirect'])) {
                return array('ok'=>true,'job_id'=>$job_id,'work_id'=>$job_id,'status'=>'awaiting_redirect_verification','terminal'=>false,'work'=>$work,
                    'next_action'=>array('tool'=>'prstudio_recover','arguments'=>array('operation'=>'finalize_redirect','work_id'=>$job_id)));
            }
            $plan=(array)($work['plan']??array());
            $unfinished=array_values(array_filter($plan,static fn($row):bool=>!in_array((string)($row['status']??''),array('completed','verified','skipped'),true)));
            return array('ok'=>true,'job_id'=>$job_id,'work_id'=>$job_id,'status'=>(string)($work['status']??'active'),'terminal'=>empty($unfinished)&&'active'!==(string)($work['status']??'active'),'work'=>$work,'site_calls'=>0);
        }
        $job = self::read_job($job_id,$auth,0);
        if (!is_wp_error($job) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $job_id)) return $job;

        // Direct asynchronous reads can return a resident task without a parent job.
        // Poll that same identity using the saved owner binding, even after completion.
        $task = self::browser_task_for_auth($job_id,$auth);
        if (!$task) return $job;
        return PRSTUDIO_UC_Bridge::task_response($task);
    }

    private static function public_control_cancel(array $args,array $auth) {
        $permission=PRSTUDIO_UC_Execution_Guard::assert_write($args);
        if(is_wp_error($permission))return $permission;
        if(!empty($args['task_id']))return self::control_browser_task(array('task_id'=>$args['task_id'],'action'=>'cancel','reason'=>'public_control_cancel'),$auth);
        $job_id=trim((string)($args['job_id']??''));
        if(''===$job_id)return new WP_Error('job_id_required','job_id is required.',array('status'=>400));
        if(str_starts_with($job_id,'work_')&&class_exists('PRSTUDIO_UC_Work_Session')){
            $work=PRSTUDIO_UC_Work_Session::get($job_id);
            if(!$work||'active'!==(string)($work['status']??'')||!PRSTUDIO_UC_Work_Session::matches_owner($work,self::owner_hash($auth)))return new WP_Error('job_not_active','Work session is not active.',array('status'=>409,'work_id'=>$job_id));
            return PRSTUDIO_UC_Work_Session::abort(array('work_id'=>$job_id,'reason'=>'cancelled_by_control_tool','restore_changes'=>false));
        }
        return self::control_job(array('job_id'=>$job_id,'action'=>'cancel','reason'=>'cancelled_by_control_tool'),$auth);
    }

    private static function recover_workflow(array $args, array $auth, bool $resume) {
        $inputs = is_array($args['args'] ?? null) ? $args['args'] : array();
        $request_id = is_string($inputs['request_id'] ?? null) ? $inputs['request_id'] : '';
        $record = PRSTUDIO_UC_Flow_Continuation::fetch(PRSTUDIO_UC_Flow_Continuation::key($request_id, $auth));
        if (!$record) return new WP_Error('workflow_checkpoint_not_found',
            'No workflow checkpoint matches this request ID and connection.', array('status'=>404,'executed'=>false));

        $stored_args = (array)($record['args'] ?? array());
        $workflow_id = (string)($stored_args['workflow_id'] ?? '');
        if ($workflow_id === '') return new WP_Error('workflow_checkpoint_not_found',
            'This request ID does not refer to a registered workflow.', array('status'=>404,'executed'=>false));

        $state = (string)($record['state'] ?? '');
        $terminal = in_array($state, array('completed','blocked'), true);
        $read_only = ($stored_args['read_only'] ?? false) === true;
        if ($resume && !$terminal) {
            if (!$read_only && (self::command_read_only_requested($args) || PRSTUDIO_UC_Execution_Guard::restricted())) {
                return new WP_Error('workflow_resume_write_scope_required',
                    'This workflow may write. Use its original write-authorized connection to resume.',
                    array('status'=>403,'executed'=>false));
            }
            $result = self::durable_flow_resume($request_id, $auth);
            return is_wp_error($result) ? $result
                : self::workflow_continuation_result($workflow_id, $result, $request_id, $stored_args);
        }

        $outcome = (array)($record['result'] ?? array());
        $status = array(
            'ok'=>true,'status'=>'completed','terminal'=>true,
            'workflow_id'=>$workflow_id,'request_id'=>$request_id,
            'workflow_state'=>$state,'workflow_terminal'=>$terminal,
            'workflow_outcome'=>$outcome['status'] ?? null,
            'phases_completed'=>count(array_filter((array)($record['rows'] ?? array()),
                static fn($row) => is_array($row) && ($row['ok'] ?? false) === true)),
            'phases_total'=>count((array)($record['steps'] ?? array())),
            'original_handle'=>(array)($record['handle'] ?? array()),
            'business_outcome_verified'=>false,'read_only_workflow'=>$read_only,
        );
        if (in_array($state, array('waiting','polling'), true)) {
            $status['workflow_resume'] = array('operation'=>'workflow_resume','args'=>array('request_id'=>$request_id));
            if ($read_only) $status['workflow_resume']['read_only'] = true;
        }
        return $status;
    }

    private static function public_control_recover(array $args,array $auth) {
        $workflow_operation = $args['operation'] ?? '';
        if ($workflow_operation === 'workflow_status' || $workflow_operation === 'workflow_resume') {
            return self::recover_workflow($args, $auth, $workflow_operation === 'workflow_resume');
        }
        // Work lifecycle recovery must bypass prstudio_command. Re-entering the
        // primary compiler would hit ensure_for_objective() and reproduce the
        // same active-work deadlock that recovery is meant to clear.
        $work_id=trim((string)($args['work_id']??''));
        $operation=sanitize_key((string)($args['operation']??''));
        $job_id=trim((string)($args['job_id']??''));
        if ('' === $work_id && str_starts_with($job_id,'work_')) $work_id=$job_id;
        if ('' !== $work_id && '' !== $job_id && $work_id !== $job_id) {
            return new WP_Error('work_handle_mismatch','Pass matching work_id and job_id, or use work_id alone.',array('status'=>400));
        }
        if($work_id===''&&$job_id===''&&empty($args['task_id'])&&
            in_array($operation,array('status','inspect','work_status','read_work'),true)&&class_exists('PRSTUDIO_UC_Work_Session')){
            $ids=PRSTUDIO_UC_Work_Session::owned_active_work_ids(self::owner_hash($auth));
            if(count($ids)===1)return self::public_control_job(array('job_id'=>$ids[0]),$auth);
            return array('ok'=>true,'status'=>'completed','terminal'=>true,'work_ids'=>$ids,'site_calls'=>0);
        }
        if(''!==$work_id&&str_starts_with($work_id,'work_')&&class_exists('PRSTUDIO_UC_Work_Session')){
            if('park_browser_work'===$operation){
                $permission=PRSTUDIO_UC_Execution_Guard::assert_write($args);
                if(is_wp_error($permission))return $permission;
                if(!in_array('prstudio.write',preg_split('/\s+/',(string)($auth['scope']??'')),true))
                    return new WP_Error('prstudio_work_finalize_scope_required','Parking requires the original write authorization.',array('status'=>403,'executed'=>false));
                return PRSTUDIO_UC_Work_Session::park_browser_work($work_id,self::owner_hash($auth),
                    true===($args['args']['acknowledge_unknown_effects']??false));
            }
            if(in_array($operation,array('','status','inspect','work_status','read_work'),true)){
                return self::public_control_job(array('job_id'=>$work_id),$auth);
            }
            $abort_requested=in_array($operation,array('abort','cancel','work_abort','cleanup_stale_work','force_abort'),true);
            $finalize_requested=in_array($operation,array('finalize','work_finalize','finalize_redirect'),true);
            if($abort_requested||$finalize_requested||'verify_public_completion'===$operation){
                $permission=PRSTUDIO_UC_Execution_Guard::assert_write($args);
                if(is_wp_error($permission))return $permission;
            }
            if('verify_public_completion'===$operation)return PRSTUDIO_UC_Work_Session::verify_public_completion($work_id,self::owner_hash($auth),(array)($args['args']??array()));
            if($abort_requested)return self::public_control_cancel(array('job_id'=>$work_id),$auth);
            if($finalize_requested)return self::finalize_original_work($work_id,(array)($args['args']??array()),$auth,'finalize_redirect'===$operation);
        }
        if(!empty($args['job_id']))return self::public_control_job($args,$auth);
        if(!empty($args['task_id'])){
            $task=self::browser_task_for_auth((string)$args['task_id'],$auth);if(!$task)return new WP_Error('task_not_found','Task not found for this OAuth client.',array('status'=>404));
            return self::call_tool('browser_status',array_replace($args,array('read_only'=>true)),$auth);
        }
        // A handle-free recovery request is inspection only. Submit a new write explicitly through prstudio_command.

        $command=$args;
        $command['mode']='inspect';
        return self::call_tool('prstudio_command',$command,$auth);
    }

    private static function finalize_original_work(string $work_id,array $inputs,array $auth,bool $redirect_only=false) {
        $owner=self::owner_hash($auth);
        if ($owner==='' || !in_array('prstudio.write',preg_split('/\s+/',(string)($auth['scope']??'')),true)) {
            return new WP_Error('prstudio_work_finalize_scope_required','Finalizing a work record requires the original write authorization.',array('status'=>403,'executed'=>false));
        }
        if (isset($inputs['work_id']) && $inputs['work_id']!==$work_id) {
            return new WP_Error('work_handle_mismatch','Pass matching work identifiers.',array('status'=>400,'executed'=>false));
        }
        $work=PRSTUDIO_UC_Work_Session::get($work_id);
        if (!$work) {
            $receipt=PRSTUDIO_UC_Work_Session::completion_receipt($work_id,$owner);
            if ($receipt) return array('ok'=>true,'terminal'=>true,'executed'=>false,'mutated'=>false,'idempotent_replay'=>true)+$receipt;
            return new WP_Error('prstudio_work_missing','The original work handle was not found.',array('status'=>404,'work_id'=>$work_id));
        }
        if (!PRSTUDIO_UC_Work_Session::matches_owner($work,$owner)) {
            return new WP_Error('prstudio_work_missing','The original work handle was not found.',array('status'=>404));
        }
        if ($redirect_only || PRSTUDIO_UC_Work_Session::is_redirect_operation((string)($work['checkpoint']['last_details']['capability']??''))) {
            $result=PRSTUDIO_UC_Work_Session::finalize_redirect($work,$inputs,$owner);
            if (is_wp_error($result)) return $result;
            return array('ok'=>true,'terminal'=>true,'executed'=>true,'mutated'=>false)+$result;
        }
        foreach (array('postcondition_verified','connectivity_verified','verified','visual_evidence_verified') as $key) {
            if (isset($inputs[$key]) && !is_bool($inputs[$key])) return new WP_Error('prstudio_work_verification_flag_invalid','Verification flags must be JSON booleans.',array('status'=>400,'field'=>$key));
        }
        return PRSTUDIO_UC_Work_Session::finalize(array_replace($inputs,array('work_id'=>$work_id,'_owner_hash'=>$owner)));
    }

    private static function preflight_plan(array $compiled,array $source=array()): array {
        $plan=array_intersect_key($compiled,array_flip(array('compiled','kind','intent','tool','capability','workflow_id','handler','action','executor_lane','owner_runtime','targets','arguments','operation_contract','read_only','destructive','mutation','runtime_effect','site_effect','steps','dag','error','missing_fields','corrective_action','route_match')));
        $admission = array();
        if (class_exists('PRSTUDIO_UC_Control_Plane_V2')) {
            // A simulation reports the admission of the requested mode. The dispatch
            // guard still prevents every simulation from executing the plan.
            $requested_effect = self::command_read_only_requested($source)
                ? 'read'
                : PRSTUDIO_UC_Control_Plane_V2::requested_effect('', $source);
            $admission = PRSTUDIO_UC_Control_Plane_V2::admit($requested_effect, $compiled);
        }
        return array('ok'=>!empty($compiled['compiled']),'status'=>!empty($compiled['compiled'])?'preflight':'technical_error','terminal'=>true,'simulation'=>true,'executed'=>false,'mutated'=>false,'committed'=>false,'verified'=>false,'effect'=>'none','job_id'=>'','task_id'=>'','resolved_operation'=>(string)($compiled['intent']??''),'executor'=>(string)($compiled['executor_lane']??$compiled['owner_runtime']??$compiled['kind']??''),'target'=>(array)($compiled['targets']??array()),'plan'=>$plan,'route_resolution_only'=>true,'would_mutate'=>!self::compiled_route_read_only($compiled),'admission'=>$admission,'request_id'=>(string)($source['request_id']??''),'correlation_id'=>(string)($source['_prstudio_correlation_id']??''));
    }
    private static function call_tool(string $name,array $args,array $auth) {
        $args['_client_id']=(string)($auth['client_id']??'');
        PRSTUDIO_UC_Execution_Guard::enter($args);
        try {
            if('prstudio_command'===$name&&PRSTUDIO_UC_Execution_Guard::simulation($args))return self::preflight_plan(self::compile_control_command($args),$args);
            if('prstudio_command'===$name&&!empty($args['read_only'])){$resolved=self::compile_control_command($args);if(!empty($resolved['compiled'])&&!self::compiled_route_read_only($resolved))return new WP_Error('read_only_intent_cannot_escalate_to_mutation','Read-only request cannot dispatch the resolved mutation.',array('status'=>409,'executed'=>false,'mutated'=>false,'plan'=>self::preflight_plan($resolved,$args)['plan']));}
            return self::call_tool_unguarded($name,$args,$auth);
        } finally { PRSTUDIO_UC_Execution_Guard::leave(); }
    }
    private static function call_tool_unguarded(string $name,array $args,array $auth) {
        $client_id=(string)($auth['client_id']??'');
        if(self::is_result_readback_call($name,$args))return self::read_result_page(is_array($args['args']??null)?$args['args']:array(),$auth);
        $runtime_lane_id='';$runtime_bootstrap_scope='caller_credential';
        $tool_def=self::tool_by_name($name);
        $needs_lane=$tool_def&&self::requires_lane($name,(array)($tool_def['annotations']??array()));
        if($needs_lane&&class_exists('PRSTUDIO_UC_Execution_Lanes')&&is_callable(array('PRSTUDIO_UC_Execution_Lanes','ensure_runtime_lane'))){
            $runtime_lane=PRSTUDIO_UC_Execution_Lanes::ensure_runtime_lane($args,array('client_id'=>$client_id,'tool'=>$name));
            if(is_wp_error($runtime_lane))return $runtime_lane;
            $args['_prstudio_lane_id']=(string)($runtime_lane['lane_id']??'');
            $runtime_lane_id=(string)($runtime_lane['lane_id']??'');
            $runtime_bootstrap_scope=(string)($runtime_lane['bootstrap_scope']??'caller_credential');
            $args['_client_id']=$client_id;
            // Downstream executors accept the public OAuth-bound handle through
            // their legacy lane_token slot. Lane setup is server infrastructure,
            // so the first stateful browser call never depends on context_open.
            $args['lane_token']=(string)($runtime_lane['lane_handle']??'');
            unset($args['lane_handle']);
        }
        $lane_handle=trim((string)($args['lane_handle']??''));
        $lane_token=trim((string)($args['lane_token']??''));
        if(''!==$lane_handle&&''!==$lane_token&&class_exists('PRSTUDIO_UC_Execution_Lanes')){
            $handle_lane=PRSTUDIO_UC_Execution_Lanes::resolve($lane_handle,$client_id);
            $token_lane=PRSTUDIO_UC_Execution_Lanes::resolve($lane_token,$client_id);
            if(!$handle_lane||!$token_lane||!hash_equals((string)($handle_lane['lane_id']??''),(string)($token_lane['lane_id']??''))){
                return new WP_Error('execution_lane_credential_conflict','lane_handle and lane_token do not identify the same OAuth-bound execution lane.',array('status'=>409,'retryable'=>false,'next_tool'=>'prstudio_context_open'));
            }
        }
        $lane_credential=''!==$lane_handle?$lane_handle:$lane_token;
        if(''!==$lane_credential&&class_exists('PRSTUDIO_UC_Execution_Lanes')){
            $lane=PRSTUDIO_UC_Execution_Lanes::resolve($lane_credential,$client_id);
            if(!$lane)return new WP_Error('execution_lane_invalid','Execution lane is missing, expired or belongs to another ChatGPT context.',array('status'=>409,'next_tool'=>'prstudio_context_open'));
            $args['_prstudio_lane_id']=(string)($lane['lane_id']??'');
            $runtime_lane_id=(string)($lane['lane_id']??'');
            $runtime_bootstrap_scope='caller_credential';
            $args['_client_id']=$client_id;
            // Downstream executors keep their established lane_token contract,
            // but receive the public handle rather than a recoverable secret.
            $args['lane_token']=(string)($lane['lane_id']??'');
            unset($args['lane_handle']);
        }
        switch($name){
            case 'prstudio_introspect': return self::public_control_introspect($args);
            case 'prstudio_submit': return self::public_control_submit($args,$auth);
            case 'prstudio_job': return self::public_control_job($args,$auth);
            case 'prstudio_cancel': return self::public_control_cancel($args,$auth);
            case 'prstudio_recover': return self::public_control_recover($args,$auth);
            case 'prstudio_health':
                $health=class_exists('PRSTUDIO_UC_Health')?PRSTUDIO_UC_Health::snapshot(array('detail'=>(string)($args['detail']??'compact'),'recent_limit'=>(int)($args['recent_limit']??5))):array();
                $health['mcp_v5']=array('version'=>self::VERSION,'auth'=>PRSTUDIO_UC_MCP_Auth_V5::status(),'browser_execution'=>'primary_for_live_ui','tool_count'=>count(self::tools()));return $health;
            case 'prstudio_capability_catalog': return PRSTUDIO_UC_Capability_Registry::catalog($args);
            case 'prstudio_capability_search':
                $query=(string)($args['query']??'');$limit=max(1,min(50,(int)($args['limit']??20)));
                $id = strtolower(trim($query));
                $capability = PRSTUDIO_UC_Capability_Registry::get($id);
                // The compiled search index can lag the canonical capability catalog.
                // Aliases still use ranked discovery and cannot select a canonical ID here.
                if ($capability && $capability['id'] === $id) {
                    $description = PRSTUDIO_UC_Capability_Registry::describe($id);
                    $domain = sanitize_key((string)($args['domain'] ?? ''));
                    $include_legacy = (bool)($args['include_legacy'] ?? true);
                    $items = array();
                    if ($description
                        && ($domain === '' || $domain === sanitize_key($description['domain']))
                        && ($include_legacy || ($capability['source']['kind'] ?? '') === 'native')) {
                        $item = array_intersect_key($description, array_flip(array(
                            'id', 'title', 'version', 'domain', 'description', 'read_only',
                            'risk_level', 'browser_required', 'gsc_required', 'estimated_cost',
                        )));
                        $item['annotations'] = $description['tool_annotations'];
                        $item['score'] = 1000;
                        $items[] = $item;
                    }
                    return array(
                        'query' => $query,
                        'items' => $items,
                        'count' => count($items),
                    ) + PRSTUDIO_UC_Capability_Registry::exact_lookup_metadata();
                }

                if(!class_exists('PRSTUDIO_UC_Complete_Runtime_Registry'))return array('query'=>$query,'items'=>array(),'count'=>0,'error'=>'unified_registry_unavailable');
                $r=PRSTUDIO_UC_Complete_Runtime_Registry::search_unified($query,array('kinds'=>array('capabilities'),'limit'=>$limit,'per_kind_limit'=>$limit,'hydrate_limit'=>max(12,$limit)));
                $items=array_values((array)($r['grouped']['capabilities']??array()));$domain=sanitize_key((string)($args['domain']??''));
                if(''!==$domain)$items=array_values(array_filter($items,static fn($row)=>$domain===sanitize_key((string)($row['domain']??''))));
                return array('query'=>$query,'items'=>array_slice($items,0,$limit),'count'=>min($limit,count($items)),'source'=>'unified-operation-index-v1','index_hash'=>(string)($r['index_hash']??''));
            case 'prstudio_capability_describe': $v=PRSTUDIO_UC_Capability_Registry::describe((string)$args['capability']);return $v?:new WP_Error('capability_not_found','Capability not found.',array('status'=>404));
            case 'prstudio_execute': $args['_owner_client_id']=$client_id; return PRSTUDIO_UC_Execution_Gateway::execute($args);
            case 'prstudio_job_get': return self::read_job((string)$args['job_id'],$auth,(int)($args['wait_seconds']??0));
            case 'prstudio_job_control': return self::control_job($args,$auth);
            case 'prstudio_memory_search': return PRSTUDIO_UC_Memory::search((string)$args['query'],(string)($args['type']??''),(int)($args['limit']??20));
            case 'prstudio_seo_autopilot_status': return PRSTUDIO_UC_SEO_Autopilot::mcp_status($args);
            case 'prstudio_seo_autopilot_next': return PRSTUDIO_UC_SEO_Autopilot::mcp_next($args);
            case 'prstudio_seo_autopilot_control': return PRSTUDIO_UC_SEO_Autopilot::mcp_control($args);

            /* -------------------------------------------------------------
             * 17.0 execution primitives.
             * ----------------------------------------------------------- */
            case 'prstudio_observe':
                $args['_client_id']=$client_id;
                return PRSTUDIO_UC_Observe::run($args);
            case 'prstudio_resident_preflight':
                return self::resident_preflight_context($args,self::owner_hash($auth));
            case 'prstudio_site_implementation_context':
                return self::site_implementation_context($args);
            case 'prstudio_command': {
                $work_operation=$args['operation']??$args['intent']??'';
                if ($work_operation === 'seo.product.skill' && empty($args['commands'])) {
                    return PRSTUDIO_UC_Agent_Skill_Registry::product_seo_work($args, $auth);
                }
                if (empty($args['commands']) && in_array($work_operation,array('legacy.direct.prstudio-work-finalize','prstudio_work_finalize','work.finalize'),true)) {
                    $inputs=(array)($args['args']??array());
                    return self::public_control_recover(array('operation'=>'finalize','work_id'=>$args['work_id']??$inputs['work_id']??'','args'=>$inputs,'read_only'=>self::command_read_only_requested($args)),$auth);
                }
                if(self::continuation_only_request($args)){
                    return self::continuity_resume($auth,$args);
                }
                $alias_resolved=self::resolve_conversation_aliases($args,$auth,$runtime_lane_id ?: (string)($args['_prstudio_lane_id']??''),$runtime_bootstrap_scope);
                if(is_wp_error($alias_resolved))return $alias_resolved;
                $args=$alias_resolved;
                $control_plane=class_exists('PRSTUDIO_UC_Control_Plane_V2')?PRSTUDIO_UC_Control_Plane_V2::prepare('',$args):array();
                $compiled=self::compile_control_command($args);
                if(empty($compiled['compiled'])){
                    $compiler_code=sanitize_key((string)($compiled['error']??'prstudio_command_invalid'));
                    if(''===$compiler_code)$compiler_code='prstudio_command_invalid';
                    $compiler_message=(string)($compiled['message']??$compiled['error']??'Invalid Command IR.');
                    $compiler_data=array(
                        'status'=>400,
                        'retryable'=>(bool)($compiled['retryable']??false),
                        'compiler_kind'=>(string)($compiled['kind']??'invalid'),
                        'executed'=>false,
                        'human_action_required'=>false,
                    );
                    foreach(array('next_action','known_inventory','suggestions','route_candidates','intent','arguments','missing_fields','required_fields','input_schema','operation_contract','corrective_action') as $compiler_key){
                        if(array_key_exists($compiler_key,$compiled))$compiler_data[$compiler_key]=$compiled[$compiler_key];
                    }
                    return new WP_Error($compiler_code,$compiler_message,$compiler_data);
                }
                $admission=class_exists('PRSTUDIO_UC_Control_Plane_V2')?PRSTUDIO_UC_Control_Plane_V2::admit((string)($control_plane['requested_effect']??'auto'),$compiled):array('allowed'=>true,'decision'=>'allow','reason'=>'control_plane_unavailable');
                if(empty($admission['allowed'])){
                    $blocked=new WP_Error('prstudio_control_plane_policy_denied',(string)($admission['reason']??'Policy denied compiled route.'),array('status'=>409,'mutation_blocked'=>true,'control_plane_v2'=>$control_plane,'admission'=>$admission,'blocked_route'=>array_intersect_key($compiled,array_flip(array('intent','kind','tool','capability','workflow_id','executor_lane')))));
                    self::continuity_save($auth,$args,$compiled,$blocked);
                    return $blocked;
                }
                if(!self::compiled_route_read_only($compiled) && empty($args['idempotency_key'])){
                    $args['idempotency_key']=self::automatic_idempotency_key($auth,$compiled,$args);
                    $args['_auto_idempotency']=true;
                }
                if(self::command_read_only_requested($args) && !self::compiled_route_read_only($compiled)){
                    // Never reinterpret a read-only probe as a mutation. Return a
                    // useful resident snapshot instead of executing or asking the
                    // model to guess a different primitive.
                    $result=self::resident_preflight_context($args,self::owner_hash($auth));
                    $result['status']='read_only_guarded';
                    $result['route_candidate_blocked']=array('intent'=>(string)($compiled['intent']??''),'kind'=>(string)($compiled['kind']??''),'tool'=>(string)($compiled['tool']??''),'capability'=>(string)($compiled['capability']??''),'workflow_id'=>(string)($compiled['workflow_id']??''));
                    $result['mutation_blocked']=true;
                    $result['guard']='explicit_read_only_lock';
                    $result['_control_plane_v2']=$control_plane+array('admission'=>$admission);
                    self::continuity_save($auth,$args,$compiled,$result);
                    return $result;
                }
                if(self::needs_wordpress_work($compiled,$args)&&empty($args['dry_run'])&&class_exists('PRSTUDIO_UC_Work_Session')&&method_exists('PRSTUDIO_UC_Work_Session','ensure_for_objective')){
                    $objective=trim((string)($args['objective']??$args['task_objective']??''));
                    $work=PRSTUDIO_UC_Work_Session::ensure_for_objective($objective,(string)($args['work_id']??''),self::work_scope_for_args($args,$compiled),self::owner_hash($auth),$compiled);
                    if(is_wp_error($work))return $work;
                    if($work&&!empty($work['work_id']))$args['work_id']=(string)$work['work_id'];
                }
                $result=self::execute_compiled_command($compiled,$auth,$args);
                if(is_wp_error($result)){
                    self::checkpoint_command($compiled,$result,$args,self::owner_hash($auth));
                    self::continuity_save($auth,$args,$compiled,$result);
                    return $result;
                }
                if(is_array($result)){
                    $result['_r10_command']=array('intent'=>(string)($compiled['intent']??''),'opcode'=>(int)($compiled['opcode']??0),'executor_lane'=>(string)($compiled['executor_lane']??''),'compiler'=>PRSTUDIO_UC_Command_Compiler::status(),'read_only'=>self::compiled_route_read_only($compiled),'targets'=>(array)($compiled['targets']??array()),'correlation_id'=>(string)($args['_prstudio_correlation_id']??''),'idempotency_key'=>(string)($args['idempotency_key']??''),'automatic_idempotency'=>!empty($args['_auto_idempotency']));
                    $result['_control_plane_v2']=$control_plane+array('admission'=>$admission);
                    $aliases=self::remember_conversation_aliases($result,$auth,$args,$compiled,$runtime_lane_id ?: (string)($args['_prstudio_lane_id']??''),$runtime_bootstrap_scope);
                    if($aliases)$result['_conversation_aliases']=$aliases;
                    if(self::compiled_route_read_only($compiled)){
                        $lifecycle=self::bind_file_readback_lifecycle($result,(string)($args['work_id']??''),self::owner_hash($auth));
                        if($lifecycle)$result['_work_lifecycle']=$lifecycle;
                    }
                }
                $result=self::apply_visual_completion_gate($compiled,$result,$args,self::owner_hash($auth));
                self::checkpoint_command($compiled,$result,$args,self::owner_hash($auth));
                if (is_array($result) && class_exists('PRSTUDIO_UC_Work_Session') && PRSTUDIO_UC_Work_Session::is_redirect_operation((string)($compiled['capability']??'')) && !empty($args['work_id'])) {
                    $pending=PRSTUDIO_UC_Work_Session::get($args['work_id']);
                    if (!empty($pending['checkpoint']['last_details']['redirect'])) {
                        $result['work_id']=$args['work_id'];
                        $result['status']='pending';
                        $result['terminal']=false;
                        $result['continuation_required']=true;
                        $result['next_action']=array('tool'=>'prstudio_recover','arguments'=>array('operation'=>'finalize_redirect','work_id'=>$args['work_id']));
                    }
                }
                $result=self::attach_workstream_continuation($result,$args,self::owner_hash($auth));
                self::continuity_save($auth,$args,$compiled,$result);
                return $result;
            }
            case 'prstudio_do': {
                $route=PRSTUDIO_UC_Do::resolve($args);
                if(is_wp_error($route))return $route;
                $route_kind=(string)($route['kind']??'tool');
                $routed_args=(array)($route['arguments']??array());
                foreach(array('_prstudio_correlation_id','_prstudio_lane_id','_client_id','lane_token','_prstudio_attempt') as $carry){
                    if(isset($args[$carry])&&!isset($routed_args[$carry]))$routed_args[$carry]=$args[$carry];
                }
                if('capability'===$route_kind){
                    $capability=(string)($route['capability']??'');
                    if(''===$capability)return new WP_Error('prstudio_do_capability_missing','Hot Arsenal returned an empty capability.',array('status'=>500));
                    [$routed_args,$transport]=self::split_capability_transport($routed_args,$args);
                    $request=array('capability'=>$capability,'arguments'=>$routed_args,'execution_mode'=>'sync','_owner_client_id'=>$client_id);
                    if(isset($args['dry_run']))$request['dry_run']=(bool)$args['dry_run'];
                    if(!empty($transport['correlation_id']))$request['request_id']=(string)$transport['correlation_id'];
                    if(!empty($transport['lane_token']))$request['lane_token']=(string)$transport['lane_token'];
                    $routed=PRSTUDIO_UC_Execution_Gateway::execute($request);
                    if(is_wp_error($routed))return $routed;
                    if(is_array($routed)){$routed['_routed_via']=array('kind'=>'capability','capability'=>$capability)+(array)($route['routing']??array());}
                    return $routed;
                }
                if('workflow'===$route_kind){
                    $workflow_args=(array)($route['arguments']??array());
                    foreach(array('lane_handle','lane_token','_prstudio_correlation_id','_prstudio_lane_id','_client_id') as $carry){if(isset($args[$carry])&&!isset($workflow_args[$carry]))$workflow_args[$carry]=$args[$carry];}
                    if(isset($args['dry_run']))$workflow_args['dry_run']=(bool)$args['dry_run'];
                    $routed=self::execute_enterprise_workflow($workflow_args,$auth);
                    if(is_wp_error($routed))return $routed;
                    if(is_array($routed)){$routed['_routed_via']=array('kind'=>'workflow','workflow_id'=>(string)($route['workflow_id']??''))+(array)($route['routing']??array());}
                    return $routed;
                }
                $routed_tool=(string)($route['tool']??'');
                if(''===$routed_tool||'prstudio_do'===$routed_tool)return new WP_Error('prstudio_do_recursive','The intent router resolved to an invalid tool.',array('status'=>500));
                // RpSuite 2.0.0 compatibility path: no model-visible or internal observe/token prerequisite is
                // inserted here. Executors that need current state bind/read it
                // inside their own single call.
                $routed=self::call_tool($routed_tool,$routed_args,$auth);
                if(is_wp_error($routed))return $routed;
                if(is_array($routed)){$routed['_routed_via']=array('kind'=>'tool','tool'=>$routed_tool,'hot_arsenal'=>false)+(array)($route['routing']??array());}
                return $routed;
            }
            case 'prstudio_flow':
                if(!empty($args['dry_run']) && !empty($args['resume_request_id']))
                    return new WP_Error('prstudio_workflow_resume_dry_run','A dry-run cannot resume a running flow.',array('status'=>400));
                return !empty($args['resume_request_id'])?self::durable_flow_resume((string)$args['resume_request_id'],$auth):self::durable_flow_run($args,$auth);
            case 'prstudio_workflow': return self::execute_enterprise_workflow($args,$auth);
            case 'prstudio_backlog': return PRSTUDIO_UC_Interventions::backlog($args);
            case 'prstudio_intervention_record': {
                $entity=PRSTUDIO_UC_Interventions::normalize_entity((string)($args['entity_type']??''),$args['entity_id']??'');
                if(''===$entity)return new WP_Error('prstudio_intervention_entity_invalid','entity_type and entity_id are both required.',array('status'=>400));
                $ok=PRSTUDIO_UC_Interventions::record($entity,(string)$args['intervention_key'],(string)$args['state'],array(
                    'summary'=>(string)($args['summary']??''),
                    'impact'=>(string)($args['impact']??'unknown'),
                    'evidence_ref'=>(string)($args['evidence_ref']??''),
                    'correlation_id'=>(string)($args['_prstudio_correlation_id']??''),
                ));
                return array('recorded'=>$ok,'entity_key'=>$entity,'intervention_key'=>(string)$args['intervention_key'],'state'=>(string)$args['state'],'totals'=>PRSTUDIO_UC_Interventions::stats());
            }
            case 'prstudio_tool_manual': return self::tool_manual($args);
            case 'prstudio_research_radar': return class_exists('PRSTUDIO_UC_Research_Radar') ? PRSTUDIO_UC_Research_Radar::scan($args) : new WP_Error('research_radar_unavailable','Research radar module unavailable.',array('status'=>503));
            case 'prstudio_context_open':
                $context=PRSTUDIO_UC_Execution_Lanes::open($args,array('client_id'=>$client_id));
                if(is_wp_error($context))return $context;
                if(is_array($context))$context['operator_bootstrap']=self::operator_bootstrap();
                return $context;
            case 'prstudio_context_status': return PRSTUDIO_UC_Execution_Lanes::status($args,array('client_id'=>$client_id));
            case 'prstudio_context_heartbeat': return PRSTUDIO_UC_Execution_Lanes::heartbeat($args,array('client_id'=>$client_id));
            case 'prstudio_context_close':
                $lane_id=(string)($args['_prstudio_lane_id']??'');
                $closed=PRSTUDIO_UC_Execution_Lanes::close($args,array('client_id'=>$client_id));
                if(is_wp_error($closed))return $closed;
                $cleanup=$lane_id!==''?self::browser_dispatch('playwright_release_lane_tabs',array('_prstudio_lane_id'=>$lane_id,'sync_wait_seconds'=>5)):array('ok'=>true,'skipped'=>'lane_id_missing');
                $closed['browser_cleanup']=is_wp_error($cleanup)?array('ok'=>false,'error'=>$cleanup->get_error_code(),'message'=>$cleanup->get_error_message()):$cleanup;
                return $closed;
            case 'gsc_sites': $args['allow_browser_fallback']=true;return PRSTUDIO_UC_GSC_Provider::sites($args);
            case 'gsc_search_analytics': $args['allow_browser_fallback']=true;return PRSTUDIO_UC_GSC_Provider::analytics($args);
            case 'gsc_sitemaps': $args['allow_browser_fallback']=true;return PRSTUDIO_UC_GSC_Provider::sitemaps($args);
            case 'gsc_url_inspection': $args['allow_browser_fallback']=true;return PRSTUDIO_UC_GSC_Provider::inspect_url($args);
            case 'gsc_request_indexing': return PRSTUDIO_UC_GSC_Provider::request_indexing($args);
            case 'wordpress_content_transaction': {
                // A write_token from prstudio_observe fills in the optimistic
                // lock and anchor count the transaction requires. Explicitly
                // passed preconditions still win, so a 15.x caller is untouched.
                $id=absint($args['id']??0);
                $prepared=PRSTUDIO_UC_Write_Token::apply_to_args($args,'post:'.$id,$client_id);
                if(is_wp_error($prepared))return $prepared;
                return PRSTUDIO_UC_Content_Transaction::patch($prepared);
            }
            case 'commerce_product_audit': return PRSTUDIO_UC_Product_Audit::execute($args);
            case 'sequential_thinking': return PRSTUDIO_UC_Sequential_Thinking::think($args);
            case 'sequential_thinking_session': return PRSTUDIO_UC_Sequential_Thinking::session($args);
            case 'sequential_thinking_status': return PRSTUDIO_UC_Sequential_Thinking::status($args);
            case 'procedural_skill_search': return PRSTUDIO_UC_Procedural_Skills::search($args);
            case 'procedural_skill_get': return PRSTUDIO_UC_Procedural_Skills::get($args);
            case 'procedural_skill_status': return PRSTUDIO_UC_Procedural_Skills::status($args);
            case 'procedural_skill_invalidate': return PRSTUDIO_UC_Procedural_Skills::invalidate($args);
            case 'procedural_skill_curate': return PRSTUDIO_UC_Procedural_Skills::curate($args);
            case 'engineering_status': return PRSTUDIO_UC_Engineering_Workbench::status($args);
            case 'engineering_repo_map': return PRSTUDIO_UC_Engineering_Workbench::repo_map($args);
            case 'engineering_validate': return PRSTUDIO_UC_Engineering_Workbench::validate($args);
            case 'engineering_terminal': return PRSTUDIO_UC_Engineering_Workbench::terminal($args);
            case 'browser_status':
                if(!empty($args['task_id'])&&!self::browser_task_for_auth((string)$args['task_id'],$auth))return new WP_Error('browser_task_not_found','Browser task not found for this client.',array('status'=>404,'executed'=>false));
                // A task_id with a wait budget reads that one task to completion
                // instead of returning a snapshot the caller has to poll.
                if(''!==(string)($args['task_id']??'')&&(int)($args['wait_seconds']??0)>0){
                    $args['sync_wait_seconds']=min(20,max(1,(int)$args['wait_seconds']));
                }
                if ( empty( $args['task_id'] ) ) {
                    // Hard bound non-task diagnostic pages; registered devices carry large capability maps.
                    // Enforce the same limit regardless of caller-selected page size.
                    $requested_limit = (int) ( $args['limit'] ?? 10 );
                    $args['limit'] = min( 16, max( 1, $requested_limit ) );
                }
                return self::browser_dispatch('playwright_status',$args);
            case 'motion_animate': return PRSTUDIO_UC_Motion::control($args);
            case 'browser_task_control': return self::control_browser_task($args,$auth);
            case 'browser_tabs': return self::browser_dispatch('playwright_list_pages',$args);
            case 'browser_adopt_tabs': return self::browser_dispatch('playwright_adopt_tabs',$args);
            case 'local_studio': return self::browser_dispatch('local_studio_run',$args);
            case 'browser_open': return self::browser_dispatch('playwright_new_page',$args);
            case 'browser_close': return self::browser_dispatch('playwright_close_page',$args);
            case 'browser_navigate': return self::browser_dispatch('playwright_goto',$args);
            case 'browser_back': return self::browser_dispatch('playwright_go_back',$args);
            case 'browser_forward': return self::browser_dispatch('playwright_go_forward',$args);
            case 'browser_reload': return self::browser_dispatch('playwright_reload',$args);
            case 'browser_wait': return self::browser_wait($args);
            case 'browser_batch':
                $batch_args=$args;$batch_args['steps']=(array)($args['steps']??array());
                return self::browser_dispatch('playwright_flow',$batch_args);
            case 'browser_agent_prompt':
                $agent_args=$args;
                $agent_args['provider_config']=array_filter(array('provider'=>$args['provider']??'', 'model'=>$args['model']??'', 'max_steps'=>$args['max_steps']??null), static fn($v)=>null!==$v&&''!==$v);
                unset($agent_args['provider'],$agent_args['model'],$agent_args['max_steps']);
                return self::browser_dispatch('browserking_agent_prompt',$agent_args);
            case 'browser_find': return self::browser_dispatch('playwright_find_elements',$args);
            case 'browser_evaluate': return self::browser_dispatch('playwright_evaluate',$args);
            case 'browser_cdp': return self::browser_dispatch('playwright_cdp_send',$args);
            case 'browser_upload_file': return self::browser_dispatch('playwright_set_input_files',$args);
            case 'browser_upload': return self::browser_dispatch('playwright_set_input_files',$args);
            case 'browser_video': return self::browser_dispatch('stop'===strtolower((string)($args['action']??''))?'playwright_stop_video':'playwright_start_video',$args);
            case 'browser_emulate_device': return self::browser_dispatch('playwright_emulate_device',$args);
            case 'browser_color_scheme': return self::browser_dispatch('playwright_set_color_scheme',$args);
            case 'browser_render_environment':
                return self::browser_dispatch('playwright_emulate_media',array_merge($args,array('mode'=>'render_environment')));
            case 'browser_inspect_pseudo_state':
                return self::browser_dispatch('playwright_emulate_media',array_merge($args,array('mode'=>'inspect_pseudo_state')));
            case 'browser_snapshot': return self::browser_dispatch('playwright_observation_bundle',array_merge($args,array('includeScreenshot'=>true,'detail'=>'compact','sync_wait_seconds'=>15)));
            case 'browser_dom': return self::browser_dispatch('playwright_dom_snapshot',$args);
            case 'browser_accessibility': return self::browser_dispatch('playwright_accessibility_snapshot',$args);
            case 'browser_click': return self::browser_dispatch('playwright_click',$args);
            case 'browser_double_click': return self::browser_dispatch('playwright_double_click',$args);
            case 'browser_hover': return self::browser_dispatch('playwright_hover',$args);
            case 'browser_focus': return self::browser_dispatch('playwright_focus',$args);
            case 'http_verify': return PRSTUDIO_UC_HTTP_Verifier::check($args);
            case 'browser_select_text': return self::browser_dispatch('playwright_select_text',$args);
            case 'browser_fill': $args['value']=$args['value']??'';return self::browser_dispatch('playwright_fill',$args);
            case 'browser_type': $args['text']=$args['value']??($args['text']??'');return self::browser_dispatch('playwright_type',$args);
            case 'browser_press': return self::browser_dispatch('playwright_press',$args);
            case 'browser_select': return self::browser_dispatch('playwright_select_option',$args);
            case 'browser_check': return self::browser_dispatch(!empty($args['checked'])?'playwright_check':'playwright_uncheck',$args);
            case 'browser_scroll': return self::browser_dispatch('playwright_scroll',$args);
            case 'browser_screenshot': return self::browser_dispatch('playwright_screenshot_page',$args);
            case 'browser_extract': return self::browser_dispatch('playwright_content',$args);
            case 'browser_network': return self::browser_dispatch('playwright_network_idle_report',$args);
            case 'browser_console': return self::browser_dispatch('playwright_console_report',$args);
            case 'browser_page_errors': return self::browser_dispatch('playwright_page_errors',$args);
            case 'browser_launch': return self::browser_dispatch('playwright_launch_chrome',$args);
            case 'browser_tap': return self::browser_dispatch('playwright_tap',$args);
            case 'browser_blur': return self::browser_dispatch('playwright_blur',$args);
            case 'browser_drag': return self::browser_dispatch('playwright_drag_and_drop',$args);
            case 'browser_screenshot_element': return self::browser_dispatch('playwright_screenshot_element',$args);
            case 'browser_computed_styles': return self::browser_dispatch('computed_styles',$args);
            case 'browser_headers': return self::browser_dispatch('headers',$args);
            case 'browser_accessibility_scan': return self::browser_dispatch('playwright_accessibility_scan',$args);
            case 'browser_core_web_vitals': return self::browser_dispatch('playwright_core_web_vitals',$args);
            case 'browser_service_workers': return self::browser_dispatch('playwright_service_workers',$args);
            case 'browser_dialog': return self::browser_dispatch('accept'===(string)($args['action']??'')?'playwright_dialog_accept':'playwright_dialog_dismiss',$args);
            case 'browser_viewport': return self::browser_dispatch('playwright_set_viewport',$args);
            case 'browser_verify_url': return self::browser_dispatch('verify_url',$args);
            case 'browser_capture_baseline': return self::browser_dispatch('playwright_capture_baseline',$args);
            case 'browser_compare_baseline': return self::browser_dispatch('playwright_compare_baseline',$args);
            case 'browser_baseline_audit': return self::browser_dispatch('playwright_baseline_audit',$args);
            case 'browser_visual_baseline_create': return self::browser_dispatch('create_visual_baseline',$args);
            case 'browser_pdf': return self::browser_dispatch('playwright_pdf',$args);
            case 'browser_wait_network': return self::browser_dispatch('response'===(string)($args['kind']??'')?'playwright_wait_for_response':'playwright_wait_for_request',array_merge($args,array('pattern'=>$args['pattern']??'', 'timeout'=>$args['timeout_ms']??30000)));
            case 'browser_geolocation': return self::browser_dispatch('playwright_set_geolocation',$args);
            case 'browser_locale': return self::browser_dispatch('playwright_set_locale',$args);
            case 'browser_timezone': return self::browser_dispatch('playwright_set_timezone',$args);
            case 'browser_offline': return self::browser_dispatch('playwright_set_offline',$args);
            case 'browser_trace': return self::browser_dispatch('start'===(string)($args['action']??'')?'playwright_start_trace':'playwright_stop_trace',$args);
            case 'browser_har': return self::browser_dispatch('start'===(string)($args['action']??'')?'playwright_start_har':'playwright_stop_har',$args);
            case 'browser_lighthouse': return self::browser_dispatch('playwright_lighthouse_audit',$args);
            case 'browser_link_crawl': return self::browser_dispatch('playwright_link_crawl',$args);
            case 'browser_sitemap_crawl': return self::browser_dispatch('playwright_sitemap_crawl',$args);
            case 'browser_responsive_matrix': return self::browser_dispatch('playwright_responsive_matrix',$args);
            case 'browser_actions_search': return self::browser_actions_search($args);
            case 'agency_status': return PRSTUDIO_UC_Agency_Runtime::status();
            case 'agency_submit':
                return PRSTUDIO_UC_Agency_Runtime::submit(
                    (string)$args['playbook'],
                    is_array($args['context']??null)?$args['context']:array(),
                    array(
                        'objective'=>(string)($args['objective']??''),
                        'occurrence_key'=>(string)($args['occurrence_key']??''),
                        'priority'=>(int)($args['priority']??100),
                        'owner_client_id'=>(string)($auth['client_id']??''),
                    )
                );
            case 'agency_control':
                $owned=PRSTUDIO_UC_Store::get_owned_agency_job((string)$args['job_id'],(string)($auth['client_id']??''));
                return $owned
                    ? PRSTUDIO_UC_Agency_Runtime::control((string)$args['job_id'],(string)$args['action'],array('reason'=>(string)($args['reason']??'')))
                    : new WP_Error('agency_job_not_found','Mission job not found for this OAuth client.',array('status'=>404));
            case 'twin_sync': return PRSTUDIO_UC_Operational_Twin::sync($args);
            case 'twin_query': return PRSTUDIO_UC_Operational_Twin::query((string)($args['query']??''),array('type'=>(string)($args['type']??''),'limit'=>(int)($args['limit']??50)));
            case 'social_metrics_ingest': return PRSTUDIO_UC_Social_Intelligence::ingest($args);
            case 'social_insights': return PRSTUDIO_UC_Social_Intelligence::insights($args);
            case 'opportunity_rank': return PRSTUDIO_UC_Opportunity_Engine::rank($args);
            case 'sentinel_scan': return PRSTUDIO_UC_Site_Sentinel::scan($args);
            case 'browser_observation_bundle': return self::browser_dispatch('playwright_observation_bundle',$args);
            case 'browser_social_snapshot': return self::browser_dispatch('playwright_social_snapshot',$args);
            case 'browser_pointer_sequence': return self::browser_dispatch('playwright_pointer_sequence',$args);
            case 'browser_keyboard_sequence': return self::browser_dispatch('playwright_keyboard_sequence',$args);
            case 'browser_action':
                $requested_action=sanitize_key((string)$args['action']);$action=self::canonical_browser_action($requested_action);
                // Zero-context fast path: prstudio_command is intentionally compiled resident-side by the browser extension.
                // Typed tools remain ergonomic aliases; they are never a prerequisite or model round-trip gate.
                if('prstudio_command'!==$action){$meta=self::browser_contract($action);if(!is_array($meta)||'browser_agent'!==(string)($meta['executor']??''))return new WP_Error('browser_action_not_executable','Action is not a Browser Agent executor.',array('status'=>400,'action'=>$action,'requested_action'=>$requested_action));}
                $action_args=is_array($args['arguments']??null)?$args['arguments']:array();
                if('playwright_status'===$action&&!empty($action_args['task_id'])&&!self::browser_task_for_auth((string)$action_args['task_id'],$auth))return new WP_Error('browser_task_not_found','Browser task not found for this client.',array('status'=>404,'executed'=>false));
                foreach(array('_prstudio_lane_id','_client_id','lane_token','_prstudio_correlation_id','work_id') as $carry){if(isset($args[$carry]))$action_args[$carry]=$args[$carry];}
                $action_args['_prstudio_action_alias']=$requested_action!==$action?$requested_action:'';
                return self::browser_dispatch($action,$action_args);
        }
        return new WP_Error('tool_not_found','Unknown tool.',array('status'=>404));
    }

    private static function browser_wait(array $args){
        $mode=sanitize_key((string)($args['mode']??'selector'));unset($args['mode']);
        if('url'===$mode)return self::browser_dispatch('playwright_wait_for_url',$args);
        if('load'===$mode)return self::browser_dispatch('playwright_wait_for_load_state',$args);
        if(in_array($mode,array('hidden','text'),true))$args['wait_condition']=$mode;
        return self::browser_dispatch('playwright_wait_for_selector',$args);
    }
    private static function job_for_auth( string $job_id, array $auth ): ?array {
        $job=PRSTUDIO_UC_Store::get_job($job_id);if(!$job)return null;
        $client=(string)($auth['client_id']??'');$stored_owner=(string)($job['owner_client_id']??'');
        if(''!==$stored_owner)return ''!==$client&&hash_equals($stored_owner,$client)?$job:null;
        $records=get_option(self::TASK_OWNERS_OPTION,array());$record=is_array($records)&&is_array($records[$job_id]??null)?$records[$job_id]:null;
        $owner=self::owner_hash($auth);
        if(!$record||''===$client||''===$owner||!hash_equals((string)($record['owner']??''),$owner))return null;
        return PRSTUDIO_UC_Store::claim_job_owner($job_id,$client)?PRSTUDIO_UC_Store::get_job($job_id):null;
    }
    private static function browser_task_for_auth( string $task_id, array $auth ): ?array {
        $client=(string)($auth['client_id']??'');$owner=self::owner_hash($auth);
        if(''===$client||''===$owner)return null;
        $records=get_option(self::TASK_OWNERS_OPTION,array());
        $record=is_array($records)&&is_array($records[$task_id]??null)?$records[$task_id]:null;
        $task=PRSTUDIO_UC_Store::get_task($task_id);
        if(!is_array($task))return null;
        $record_owned=$record&&'browser_task'===(string)($record['type']??'')&&hash_equals((string)($record['owner']??''),$owner);
        $task_owned=!empty($task['arguments']['_mcp_owner_hash'])&&hash_equals((string)$task['arguments']['_mcp_owner_hash'],$owner);
        if (!empty($task['arguments']['_prstudio_owner_hash'])) return null; // Reject receipts from unsupported historical executors.
        return $record_owned||$task_owned?$task:null;
    }
    /**
     * Reads an active execution job, optionally holding the request until it settles.
     *
     * This is the server-side half of the loop fix. Previously the model was
     * handed a job id and had to poll it itself, once per turn, burning context
     * on every empty answer — and `recover_stale_jobs()` could push a job back
     * to READY underneath it, so the polling never converged. Here one call
     * waits, and what comes back is either a terminal job or a continuation
     * with an observational horizon. Exceeding that horizon is telemetry only;
     * only active execution state can make the continuation terminal.
     */
    private static function terminal_job_read( array $job ): array {
        $terminal=array('COMPLETED','TECHNICAL_ERROR','CANCELLED','DEAD_LETTER','completed','technical_error','cancelled');
        if(in_array((string)($job['status']??''),$terminal,true)&&class_exists('PRSTUDIO_UC_Store')&&method_exists('PRSTUDIO_UC_Store','compact_terminal_job')){PRSTUDIO_UC_Store::compact_terminal_job((string)($job['job_uuid']??$job['job_id']??''));}
        return $job;
    }

    private static function read_job(string $job_id,array $auth,int $wait_seconds=0){
        $job=self::job_for_auth($job_id,$auth);
        if(!$job)return new WP_Error('job_not_found','Job not found for this OAuth client.',array('status'=>404));
        $terminal=array('COMPLETED','TECHNICAL_ERROR','CANCELLED','DEAD_LETTER','completed','technical_error','cancelled');
        $status=(string)($job['status']??'');
        if(in_array($status,$terminal,true))return self::terminal_job_read($job);if($wait_seconds<=0)return $job;

        $budget=min(25,max(1,$wait_seconds));
        if(class_exists('PRSTUDIO_UC_Wait_Channel')){
            $outcome=PRSTUDIO_UC_Wait_Channel::wait_until(
                $budget,
                static fn()=>self::job_for_auth($job_id,$auth),
                static function($current)use($terminal):bool{
                    if(!is_array($current))return true;
                    return in_array((string)($current['status']??''),$terminal,true);
                }
            );
            $job=is_array($outcome['value']??null)?$outcome['value']:null;
            if(!$job)return new WP_Error('job_not_found','Job disappeared while waiting.',array('status'=>404));
            return in_array((string)($job['status']??''),$terminal,true)?self::terminal_job_read($job):$job;
        }

        // Compatibility fallback for installations that explicitly disable the
        // event wait channel. This is no longer the normal completion path.
        $deadline=microtime(true)+$budget;
        if(function_exists('ignore_user_abort'))ignore_user_abort(false);
        while(microtime(true)<$deadline){
            usleep(200000);
            if(function_exists('connection_aborted')&&connection_aborted())break;
            $job=self::job_for_auth($job_id,$auth);
            if(!$job)return new WP_Error('job_not_found','Job disappeared while waiting.',array('status'=>404));
            $status=(string)($job['status']??'');
            if(in_array($status,$terminal,true))return self::terminal_job_read($job);
        }
        return $job;
    }

    /**
     * Cancel or requeue one browser task from the server side.
     *
     * Without this, a browser task that the agent never picked up could be
     * observed but not cleared: cancel existed for Agency and PR STUDIO jobs
     * but not for the browser queue, so a stuck task had to be waited out or
     * removed by the garbage collector on its own schedule. That turned a
     * recoverable condition into something that looked wedged.
     *
     * This is queue bookkeeping, not a mutation guard: it changes the state of
     * a pending instruction, and never inspects or authorizes site effects.
     */
    /**
     * Bounded model-facing control plane.
     *
     * prstudio_command is the single public operational router. Lifecycle
     * tools expose lifecycle and explicit contract introspection. Internal
     * executors stay private and are selected by model-authored exact IR.
     */
    private const SURFACE_ESSENTIAL = PRSTUDIO_UC_MCP_HTTP::PUBLIC_TOOL_ORDER;
    /** Internal approximate page budget; this is a suite policy, not a
     * documented universal limit of ChatGPT. Every input schema is retained
     * and a catalog-bound cursor continues discovery across both ingress paths. */
    private const TOOLS_LIST_TOKEN_BUDGET = PRSTUDIO_UC_MCP_HTTP::TOOL_PAGE_TOKEN_BUDGET;

    /**
     * Bytes per token, measured rather than guessed.
     *
     * One constant, because two estimators with two different ratios disagree
     * the moment either moves -- which is exactly what happened when this was a
     * literal 4 in the assembler and another literal 4 in the budget test.
     *
     * Re-measured 24 Aug 2026 across every page of the complete descriptors,
     * including output schemas, OAuth metadata and annotations. The densest
     * page is 4.56 bytes/token; 4.47 preserves a two-percent conservative
     * margin. The value must be re-measured whenever descriptor composition
     * changes, never raised merely to admit another tool.
     *
     * tests/validate-tools-list-real-tokens.py tokenizes the emitted surface and
     * fails if this ever starts under-counting, which is the direction that
     * breaks LAW 9 silently.
     */
    public const TOKEN_BYTES_RATIO = PRSTUDIO_UC_MCP_HTTP::TOKEN_BYTES_RATIO;

    /**
     * Return one bounded tools/list page. `nextCursor` reaches every tool, so the
     * internal estimated token budget bounds page size, never capability availability.
     *
     * @return array{tools:array<int,array>,withheld:int,bytes:int,tokens:int,offset:int,total:int,nextCursor:string}|WP_Error
     */
    private static function tools_within_budget( $cursor = '' ) {
        $page = PRSTUDIO_UC_MCP_HTTP::tool_page( array_column( self::tools(), null, 'name' ), $cursor );
        return isset( $page['code'] ) ? new WP_Error( $page['code'], $page['message'], array( 'status'=>$page['status'] ) ) : $page;
    }

    /** Test accessors for the surface budget. The law is enforced above; these only observe it. */
    public static function advertised_tools_for_test( string $cursor = '' ) { return self::tools_within_budget( $cursor ); }
    public static function tools_list_budget_for_test(): int { return self::TOOLS_LIST_TOKEN_BUDGET; }
    public static function essential_tools_for_test(): array { return self::SURFACE_ESSENTIAL; }

    /**
     * Profili di provisioning per-task (Task-Aware Harness Provisioning,
     * arXiv week 2026-08-13..19).
     *
     * Selezionare dinamicamente l'insieme minimo di tool per intento rilevato
     * riduce latenza ed errori rispetto a una superficie statica. Il profilo è
     * una HINT di selezione: la superficie reale emessa da tools/list resta
     * SEMPRE governata da tools_within_budget() (hard-cap Law 9) e il profilo
     * non può mai contenere tool che non esistono nella superficie completa.
     */
    private const INTENT_PROFILES = array(
        'default'=>array('prstudio_command'),
        'content'=>array('prstudio_command'),'browser'=>array('prstudio_command'),'commerce'=>array('prstudio_command'),
        'research'=>array('prstudio_command'),'diagnostics'=>array('prstudio_command'),'seo'=>array('prstudio_command')
    );

    /**
     * Profilo minimo di tool per un intento, con hard-cap Law 9.
     *
     * @return array{intent:string,profile_tools:array<int,string>,profile_pages:array<int,array<int,string>>,profile_tokens:int,within_budget:bool,budget:int,valid:bool}
     */
    public static function tools_for_intent( string $intent ): array {
        $intent = strtolower( trim( $intent ) );
        $match = '';
        foreach ( self::INTENT_PROFILES as $name => $tools ) {
            if ( str_contains( $intent, $name ) || str_contains( $name, $intent ) || '' === $intent ) { $match = $name; break; }
        }
        $profile = isset( self::INTENT_PROFILES[ $match ] ) ? self::INTENT_PROFILES[ $match ] : self::SURFACE_ESSENTIAL;
        $all = self::tools();
        $by_name = array();
        foreach ( $all as $tool ) { $by_name[ (string) ( $tool['name'] ?? '' ) ] = $tool; }
        $profile_tools = array();
        $profile_pages = array();
        $page = array();
        $bytes = 1;
        $max_page_bytes = 0;
        $budget_bytes = (int) floor( self::TOOLS_LIST_TOKEN_BUDGET * self::TOKEN_BYTES_RATIO );
        foreach ( $profile as $name ) {
            if ( ! isset( $by_name[ $name ] ) ) { continue; }
            $cost = self::surface_bytes( $by_name[ $name ] ) + 1;
            if ( $page && ( $bytes + $cost ) > $budget_bytes ) {
                $profile_pages[] = $page;
                $max_page_bytes = max( $max_page_bytes, $bytes );
                $page = array();
                $bytes = 1;
            }
            $profile_tools[] = $name;
            $page[] = $name;
            $bytes += $cost;
        }
        if ( $page ) { $profile_pages[] = $page; $max_page_bytes = max( $max_page_bytes, $bytes ); }
        return array(
            'intent' => $match,
            'profile_tools' => $profile_tools,
            'profile_pages' => $profile_pages,
            'profile_tokens' => self::approx_tokens( $max_page_bytes ),
            'within_budget' => $max_page_bytes <= $budget_bytes,
            'budget' => self::TOOLS_LIST_TOKEN_BUDGET,
            'valid' => count( $profile_tools ) > 0,
        );
    }

    /** Accessor per i test: profili dichiarati. */
    public static function intent_profiles_for_test(): array { return self::INTENT_PROFILES; }

    private static function control_browser_task(array $args,array $auth){
        $task_id=sanitize_text_field((string)($args['task_id']??''));
        $action=sanitize_key((string)($args['action']??'cancel'));
        $reason=substr(sanitize_text_field((string)($args['reason']??$action)),0,300);
        if(''===$task_id)return new WP_Error('browser_task_id_required','task_id is required.',array('status'=>400));
        $task=self::browser_task_for_auth($task_id,$auth);
        if(!$task)return new WP_Error('browser_task_not_found','Browser task not found for this OAuth client.',array('status'=>404));
        $status=(string)($task['status']??'');

        if('cancel'===$action){
            if(PRSTUDIO_UC_State_Machine::is_terminal($status)){
                return array('ok'=>true,'task_id'=>$task_id,'action'=>'cancel','already_terminal'=>true,'status'=>$status,'note'=>'Task was already finished; nothing to cancel.');
            }
            $cancelled=PRSTUDIO_UC_Store::cancel($task_id);
            if(!is_array($cancelled))return new WP_Error('browser_task_cancel_failed','Task could not be cancelled from its current state.',array('status'=>409,'status_now'=>$status));
            PRSTUDIO_UC_Store::event($task_id,'task.cancelled_by_operator',array('reason'=>$reason,'previous_status'=>$status));
            return array('ok'=>true,'task_id'=>$task_id,'action'=>'cancel','previous_status'=>$status,'status'=>(string)($cancelled['status']??''),'reason'=>$reason,'_mcp_operation_context'=>(array)($task['arguments']['_mcp_operation_context']??array()),'rollback_performed'=>false,'original_effect_requires_readback'=>true);
        }

        if('requeue'===$action){
            if((int)($task['attempt_count']??0)>0){$action_id=(string)($task['action']??'');$contract=self::browser_contract($action_id);if(!is_array($contract)||empty($contract['read_only']))return new WP_Error('browser_mutation_requeue_unsafe','A claimed mutation may already have effects. Read its original task and target before submitting any new operation.',array('status'=>409,'task_id'=>$task_id,'do_not_repeat_mutation'=>true,'readback_required_before_retry'=>true));}

            // Clear the lease so the next poll can claim it again. Attempt count is
            // deliberately preserved: it is the evidence that tells an operator
            // whether the agent ever tried, which is exactly what was missing while
            // the dispatcher was broken.
            if(PRSTUDIO_UC_State_Machine::is_terminal($status)){
                return new WP_Error('browser_task_terminal','A finished task cannot be requeued; submit a new one.',array('status'=>409,'status_now'=>$status));
            }
            $requeued=PRSTUDIO_UC_Store::release_lease_for_requeue($task_id,$reason);
            if(!is_array($requeued))return new WP_Error('browser_task_requeue_failed','Task could not be returned to the queue.',array('status'=>409,'status_now'=>$status));
            return array('ok'=>true,'task_id'=>$task_id,'action'=>'requeue','previous_status'=>$status,'status'=>(string)($requeued['status']??''),'attempt_count'=>(int)($requeued['attempt_count']??0),'reason'=>$reason);
        }

        return new WP_Error('browser_task_control_invalid','Unsupported action. Use cancel or requeue.',array('status'=>400));
    }

    private static function control_job(array $args,array $auth){
        $id=(string)$args['job_id'];$action=sanitize_key((string)$args['action']);$reason=(string)($args['reason']??$action);
        $job=self::job_for_auth($id,$auth);if(!$job)return new WP_Error('job_not_found','Job not found for this OAuth client.',array('status'=>404));
        if('cancel'===$action)return PRSTUDIO_UC_Store::cancel_job($id,$reason);
        if('interrupt'===$action)return PRSTUDIO_UC_Store::set_job_state($id,'INTERRUPTED',array('error'=>array('code'=>'manual_interrupt','message'=>$reason)));
        if(in_array($action,array('recover','retry'),true))return PRSTUDIO_UC_Store::set_job_state($id,'INTERRUPTED',array('checkpoint'=>array('recovery_requested'=>true,'reason'=>$reason)));
        return new WP_Error('job_control_invalid','Unsupported job control action.',array('status'=>400));
    }
}
