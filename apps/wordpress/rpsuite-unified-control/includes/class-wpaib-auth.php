<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__.'/class-prstudio-uc-execution-guard.php';
final class WPAIB_Auth {
	private static string $current_token_id = '';

	public static function settings(): array {
		$defaults = array(
			'max_file_bytes' => 8 * 1024 * 1024,
			'rate_limit_per_min' => 600,
			'generation' => 1,
			'report_email' => 'russobang@gmail.com',
			'report_enabled' => true,
			'market_country' => 'IT',
			'market_region' => 'Sicilia',
			'market_province' => 'Agrigento',
			'allowed_origins' => array( 'https://chatgpt.com', 'https://chat.openai.com', 'https://platform.openai.com' ),
		);
		$value = get_option( 'wpaib_settings', array() );
		return wp_parse_args( is_array( $value ) ? $value : array(), $defaults );
	}

	public static function update_settings( array $new ): void {
		$current = self::settings();
		$allowed = array(
			'max_file_bytes','rate_limit_per_min','report_email','report_enabled',
			'market_country','market_region','market_province','allowed_origins',
		);
		foreach ( $allowed as $key ) { if ( array_key_exists( $key, $new ) ) { $current[ $key ] = $new[ $key ]; } }
		$current['report_email'] = sanitize_email( (string) $current['report_email'] );
		$current['allowed_origins'] = array_values( array_filter( array_map( 'esc_url_raw', is_array( $current['allowed_origins'] ?? null ) ? $current['allowed_origins'] : array() ) ) );
		$current['max_file_bytes'] = max( 65536, min( 32 * 1024 * 1024, (int) $current['max_file_bytes'] ) );
		$current['rate_limit_per_min'] = max( 10, min( 5000, (int) $current['rate_limit_per_min'] ) );
		update_option( 'wpaib_settings', $current, false );
	}

	public static function admin_capability(): string { return is_multisite() ? 'manage_network_options' : 'manage_options'; }
	public static function can_administer(): bool { return current_user_can( self::admin_capability() ) || current_user_can( 'manage_options' ); }
	private static function b64url( string $raw ): string { return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); }
	private static function secret_hash( string $value ): string { return hash_hmac( 'sha256', $value, wp_salt( 'auth' ) ); }
	private static function random_id( int $bytes = 9 ): string { return bin2hex( random_bytes( $bytes ) ); }

	public static function rotate_pairing_key(): string {
		$id = self::random_id( 8 );
		$key = 'wpaib_pk_' . $id . '_' . self::b64url( random_bytes( 32 ) );
		$settings = self::settings();
		$settings['generation'] = (int) $settings['generation'] + 1;
		update_option( 'wpaib_settings', $settings, false );
		update_option( 'wpaib_pairing_key', array( 'id' => $id, 'hash' => self::secret_hash( $key ), 'created_at' => time(), 'generation' => (int) $settings['generation'] ), false );
		WPAIB_Audit::log( 'pairing_key.rotate', 'success', '', array(), $id );
		return $key;
	}

	public static function revoke_all( bool $remove_pairing_key = false ): void {
		$settings = self::settings();
		$settings['generation'] = (int) $settings['generation'] + 1;
		update_option( 'wpaib_settings', $settings, false );
		if ( $remove_pairing_key ) { delete_option( 'wpaib_pairing_key' ); }
		WPAIB_Audit::log( 'auth.revoke_all', 'success' );
	}

	public static function pairing_key_info(): array {
		$value = get_option( 'wpaib_pairing_key', array() );
		if ( ! is_array( $value ) ) { return array(); }
		unset( $value['hash'] );
		return $value;
	}

	public static function verify_pairing_key( string $key ): bool {
		$record = get_option( 'wpaib_pairing_key', array() );
		if ( ! is_array( $record ) || empty( $record['hash'] ) ) { return false; }
		if ( (int) ( $record['generation'] ?? 0 ) !== (int) self::settings()['generation'] ) { return false; }
		return hash_equals( (string) $record['hash'], self::secret_hash( trim( $key ) ) );
	}


	public static function api_key_from_request(): string {
		$header = isset( $_SERVER['HTTP_X_IM_ADMIN_KEY'] ) ? (string) wp_unslash( $_SERVER['HTTP_X_IM_ADMIN_KEY'] ) : '';
		if ( '' === trim( $header ) && function_exists( 'getallheaders' ) ) {
			$headers = getallheaders();
			foreach ( $headers as $name => $value ) {
				if ( 0 === strcasecmp( (string) $name, 'X-IM-Admin-Key' ) ) { $header = (string) $value; break; }
			}
		}
		return trim( $header );
	}

	public static function api_key_permission( bool $write = false ) {
		$settings = self::settings();
		if ( false === is_ssl() && 'local' !== wp_get_environment_type() ) { return new WP_Error( 'wpaib_https_required', 'HTTPS è obbligatorio.', array( 'status' => 403 ) ); }
		$key = self::api_key_from_request();
		if ( '' === $key || ! self::verify_pairing_key( $key ) ) { return new WP_Error( 'wpaib_api_key_invalid', 'X-IM-Admin-Key non valida.', array( 'status' => 401 ) ); }
		$id = 'api-key:' . (string) ( self::pairing_key_info()['id'] ?? 'unknown' );
		if ( ! self::rate_limit( $id ) ) { return new WP_Error( 'wpaib_rate_limited', 'Troppe richieste.', array( 'status' => 429 ) ); }
		self::$current_token_id = $id;
		return array( 'id' => $id, 'scope' => $write ? 'wp_ai_bridge.read wp_ai_bridge.write' : 'wp_ai_bridge.read', 'auth_type' => 'api_key' );
	}

	/**
	 * Legacy WPAIB REST/OpenAPI authentication.
	 *
	 * RpSuite 2.0.0 has one authoritative MCP v5 authentication boundary. The
	 * legacy executor plane must never parse or request a second application
	 * Bearer token. Direct legacy REST access, when explicitly enabled, uses
	 * the existing administrator session or X-IM-Admin-Key only.
	 */
	public static function bridge_permission( bool $write = false ) {
		if($write){$guard=PRSTUDIO_UC_Execution_Guard::assert_write();if(is_wp_error($guard))return $guard;}
        $mcp=PRSTUDIO_UC_Execution_Guard::authorized_context($write);
        if($mcp){self::$current_token_id='mcp:'.(string)$mcp['client_id'];return array('id'=>self::$current_token_id,'scope'=>(string)$mcp['scope'],'auth_type'=>'verified_mcp_context');}
		if ( self::can_administer() ) {
			self::$current_token_id = 'wp-admin:' . (string) get_current_user_id();
			return array( 'id' => self::$current_token_id, 'scope' => $write ? 'wp_ai_bridge.read wp_ai_bridge.write' : 'wp_ai_bridge.read', 'auth_type' => 'wordpress_session' );
		}
		return self::api_key_permission( $write );
	}

	/** Current authoritative MCP endpoint; the legacy wp-ai-bridge MCP is retired. */
	public static function mcp_url(): string { return rest_url( 'prstudio-unified/v1/mcp' ); }

	private static function rate_limit( string $id ): bool {
		$limit = max( 10, min( 5000, (int) self::settings()['rate_limit_per_min'] ) );
		$key = 'wpaib_rl_' . md5( $id . '|' . gmdate( 'YmdHi' ) );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) { return false; }
		set_transient( $key, $count + 1, 90 );
		return true;
	}
	public static function current_token_id(): string { return self::$current_token_id; }

	private static function google_record(): array {
		$value = get_option( 'wpaib_google_oauth', array() );
		return is_array( $value ) ? $value : array();
	}

	private static function google_crypto_key(): string {
		return hash( 'sha256', wp_salt( 'auth' ) . '|' . wp_salt( 'secure_auth' ) . '|wpaib-google-search-console-v1', true );
	}

	private static function b64url_decode( string $encoded ) {
		$padding = strlen( $encoded ) % 4;
		if ( $padding ) { $encoded .= str_repeat( '=', 4 - $padding ); }
		return base64_decode( strtr( $encoded, '-_', '+/' ), true );
	}

	private static function google_seal( string $plain ) {
		if ( '' === $plain ) { return ''; }
		$key = self::google_crypto_key();
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			return 's1:' . self::b64url( $nonce . sodium_crypto_secretbox( $plain, $nonce, $key ) );
		}
		if ( function_exists( 'openssl_encrypt' ) ) {
			$iv = random_bytes( 12 );
			$tag = '';
			$cipher = openssl_encrypt( $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
			if ( false !== $cipher ) { return 'g1:' . self::b64url( $iv . $tag . $cipher ); }
		}
		return new WP_Error( 'wpaib_google_crypto_unavailable', 'Cifratura sicura non disponibile.', array( 'status' => 500 ) );
	}

	private static function google_open( string $sealed ) {
		if ( '' === $sealed ) { return ''; }
		$parts = explode( ':', $sealed, 2 );
		if ( 2 !== count( $parts ) ) { return new WP_Error( 'wpaib_google_secret_invalid', 'Credenziale cifrata non valida.', array( 'status' => 500 ) ); }
		$raw = self::b64url_decode( $parts[1] );
		if ( false === $raw ) { return new WP_Error( 'wpaib_google_secret_invalid', 'Credenziale cifrata non valida.', array( 'status' => 500 ) ); }
		$key = self::google_crypto_key();
		if ( 's1' === $parts[0] && function_exists( 'sodium_crypto_secretbox_open' ) && strlen( $raw ) > SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $nonce, $key );
			return false === $plain ? new WP_Error( 'wpaib_google_secret_invalid', 'Decifratura credenziale non riuscita.', array( 'status' => 500 ) ) : $plain;
		}
		if ( 'g1' === $parts[0] && function_exists( 'openssl_decrypt' ) && strlen( $raw ) > 28 ) {
			$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
			return false === $plain ? new WP_Error( 'wpaib_google_secret_invalid', 'Decifratura credenziale non riuscita.', array( 'status' => 500 ) ) : $plain;
		}
		return new WP_Error( 'wpaib_google_secret_invalid', 'Formato di cifratura non supportato.', array( 'status' => 500 ) );
	}

	public static function google_oauth_redirect_uri(): string {
		return admin_url( 'admin-post.php?action=wpaib_google_oauth_callback' );
	}

	public static function google_oauth_start_url(): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=wpaib_google_oauth_start' ), 'wpaib_google_oauth_start' );
	}

	public static function google_oauth_status(): array {
		$record = self::google_record();
		return array(
			'configured'   => ! empty( $record['client_id'] ) && ! empty( $record['client_secret'] ),
			'connected'    => ! empty( $record['refresh_token'] ),
			'client_id'    => sanitize_text_field( (string) ( $record['client_id'] ?? '' ) ),
			'redirect_uri' => self::google_oauth_redirect_uri(),
			'scope'        => sanitize_text_field( (string) ( $record['scope'] ?? 'https://www.googleapis.com/auth/webmasters.readonly' ) ),
			'expires_at'   => absint( $record['expires_at'] ?? 0 ),
			'connected_at' => absint( $record['connected_at'] ?? 0 ),
			'last_refresh' => absint( $record['last_refresh'] ?? 0 ),
			'last_error'   => sanitize_key( (string) ( $record['last_error'] ?? '' ) ),
			'encryption'   => function_exists( 'sodium_crypto_secretbox' ) ? 'sodium-secretbox' : ( function_exists( 'openssl_encrypt' ) ? 'aes-256-gcm' : 'unavailable' ),
		);
	}

	public static function save_google_oauth_credentials( string $client_id, string $client_secret ) {
		if ( ! self::can_administer() ) { return new WP_Error( 'wpaib_google_forbidden', 'Solo un amministratore può configurare Google OAuth.', array( 'status' => 403 ) ); }
		$client_id = trim( sanitize_text_field( $client_id ) );
		$client_secret = trim( sanitize_text_field( $client_secret ) );
		if ( ! preg_match( '/^[A-Za-z0-9._-]+\.apps\.googleusercontent\.com$/', $client_id ) ) {
			return new WP_Error( 'wpaib_google_client_id_invalid', 'OAuth Client ID Google non valido.', array( 'status' => 400 ) );
		}
		$record = self::google_record();
		if ( '' === $client_secret && empty( $record['client_secret'] ) ) {
			return new WP_Error( 'wpaib_google_client_secret_required', 'OAuth Client Secret obbligatorio.', array( 'status' => 400 ) );
		}
		if ( '' !== $client_secret ) {
			$sealed = self::google_seal( $client_secret );
			if ( is_wp_error( $sealed ) ) { return $sealed; }
			$record['client_secret'] = $sealed;
		}
		if ( ! empty( $record['client_id'] ) && ! hash_equals( (string) $record['client_id'], $client_id ) ) {
			unset( $record['access_token'], $record['refresh_token'], $record['expires_at'], $record['scope'], $record['connected_at'], $record['last_refresh'] );
		}
		$record['client_id'] = $client_id;
		$record['last_error'] = '';
		$record['updated_at'] = time();
		update_option( 'wpaib_google_oauth', $record, false );
		WPAIB_Audit::log( 'google.oauth.credentials_save', 'success', 'search-console' );
		return self::google_oauth_status();
	}

	private static function google_credentials() {
		$record = self::google_record();
		if ( empty( $record['client_id'] ) || empty( $record['client_secret'] ) ) {
			return new WP_Error( 'wpaib_google_not_configured', 'Credenziali Google OAuth non configurate.', array( 'status' => 503 ) );
		}
		$secret = self::google_open( (string) $record['client_secret'] );
		if ( is_wp_error( $secret ) ) { return $secret; }
		return array( 'client_id' => (string) $record['client_id'], 'client_secret' => $secret );
	}

	private static function google_redirect_notice( string $notice ): void {
		wp_safe_redirect( add_query_arg( 'prstudio_notice', sanitize_key( $notice ), admin_url( 'tools.php?page=wp-ai-bridge' ) ) );
		exit;
	}

	public static function handle_google_oauth_start(): void {
		if ( ! is_user_logged_in() || ! self::can_administer() ) { wp_die( 'Accesso negato.', 'Google OAuth', array( 'response' => 403 ) ); }
		check_admin_referer( 'wpaib_google_oauth_start' );
		$credentials = self::google_credentials();
		if ( is_wp_error( $credentials ) ) { self::google_redirect_notice( 'google_not_configured' ); }
		$state = self::b64url( random_bytes( 32 ) );
		$verifier = self::b64url( random_bytes( 64 ) );
		$sealed_verifier = self::google_seal( $verifier );
		if ( is_wp_error( $sealed_verifier ) ) { self::google_redirect_notice( 'google_crypto_error' ); }
		set_transient(
			'wpaib_google_oauth_state_' . hash( 'sha256', $state ),
			array( 'user_id' => get_current_user_id(), 'verifier' => $sealed_verifier, 'created_at' => time() ),
			10 * MINUTE_IN_SECONDS
		);
		$url = add_query_arg(
			array(
				'client_id' => $credentials['client_id'],
				'redirect_uri' => self::google_oauth_redirect_uri(),
				'response_type' => 'code',
				'scope' => 'https://www.googleapis.com/auth/webmasters.readonly',
				'access_type' => 'offline',
				'include_granted_scopes' => 'true',
				'prompt' => 'consent',
				'state' => $state,
				'code_challenge' => self::b64url( hash( 'sha256', $verifier, true ) ),
				'code_challenge_method' => 'S256',
			),
			'https://accounts.google.com/o/oauth2/v2/auth'
		);
		WPAIB_Audit::log( 'google.oauth.start', 'success', 'search-console', array( 'user_id' => get_current_user_id() ) );
		wp_safe_redirect( $url );
		exit;
	}

	public static function handle_google_oauth_callback(): void {
		if ( ! is_user_logged_in() || ! self::can_administer() ) { wp_die( 'Accesso negato.', 'Google OAuth', array( 'response' => 403 ) ); }
		$state = sanitize_text_field( wp_unslash( (string) ( $_GET['state'] ?? '' ) ) );
		$key = 'wpaib_google_oauth_state_' . hash( 'sha256', $state );
		$flow = get_transient( $key );
		delete_transient( $key );
		if ( '' === $state || ! is_array( $flow ) || (int) $flow['user_id'] !== get_current_user_id() ) {
			WPAIB_Audit::log( 'google.oauth.callback', 'error', 'state_invalid' );
			self::google_redirect_notice( 'google_state_invalid' );
		}
		if ( ! empty( $_GET['error'] ) ) {
			WPAIB_Audit::log( 'google.oauth.callback', 'error', sanitize_key( (string) $_GET['error'] ) );
			self::google_redirect_notice( 'google_access_denied' );
		}
		$code = sanitize_text_field( wp_unslash( (string) ( $_GET['code'] ?? '' ) ) );
		$verifier = self::google_open( (string) $flow['verifier'] );
		$credentials = self::google_credentials();
		if ( '' === $code || is_wp_error( $verifier ) || is_wp_error( $credentials ) ) { self::google_redirect_notice( 'google_callback_invalid' ); }
		$response = wp_safe_remote_post(
			'https://oauth2.googleapis.com/token',
			array(
				'timeout' => 20,
				'body' => array(
					'client_id' => $credentials['client_id'],
					'client_secret' => $credentials['client_secret'],
					'code' => $code,
					'code_verifier' => $verifier,
					'grant_type' => 'authorization_code',
					'redirect_uri' => self::google_oauth_redirect_uri(),
				),
			)
		);
		if ( is_wp_error( $response ) ) { self::google_set_error( 'token_transport' ); self::google_redirect_notice( 'google_token_error' ); }
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( wp_remote_retrieve_response_code( $response ) >= 400 || ! is_array( $data ) || empty( $data['access_token'] ) ) {
			self::google_set_error( sanitize_key( (string) ( $data['error'] ?? 'token_exchange' ) ) );
			self::google_redirect_notice( 'google_token_error' );
		}
		$record = self::google_record();
		$access = self::google_seal( (string) $data['access_token'] );
		$refresh = ! empty( $data['refresh_token'] ) ? self::google_seal( (string) $data['refresh_token'] ) : ( $record['refresh_token'] ?? '' );
		if ( is_wp_error( $access ) || is_wp_error( $refresh ) || empty( $refresh ) ) { self::google_set_error( 'refresh_token_missing' ); self::google_redirect_notice( 'google_refresh_missing' ); }
		$record['access_token'] = $access;
		$record['refresh_token'] = $refresh;
		$record['expires_at'] = time() + max( 60, (int) ( $data['expires_in'] ?? 3600 ) ) - 30;
		$record['scope'] = sanitize_text_field( (string) ( $data['scope'] ?? 'https://www.googleapis.com/auth/webmasters.readonly' ) );
		$record['connected_at'] = time();
		$record['last_refresh'] = time();
		$record['last_error'] = '';
		update_option( 'wpaib_google_oauth', $record, false );
		WPAIB_Audit::log( 'google.oauth.callback', 'success', 'search-console', array( 'scope' => $record['scope'] ) );
		self::google_redirect_notice( 'google_connected' );
	}

	private static function google_set_error( string $code ): void {
		$record = self::google_record();
		$record['last_error'] = sanitize_key( $code );
		$record['error_at'] = time();
		update_option( 'wpaib_google_oauth', $record, false );
		WPAIB_Audit::log( 'google.oauth.error', 'error', sanitize_key( $code ) );
	}

	public static function google_access_token( bool $force_refresh = false ) {
		$record = self::google_record();
		if ( ! $force_refresh && ! empty( $record['access_token'] ) && time() + 60 < (int) ( $record['expires_at'] ?? 0 ) ) {
			return self::google_open( (string) $record['access_token'] );
		}
		if ( empty( $record['refresh_token'] ) ) { return new WP_Error( 'wpaib_google_not_connected', 'Account Google non collegato.', array( 'status' => 401 ) ); }
		$refresh = self::google_open( (string) $record['refresh_token'] );
		$credentials = self::google_credentials();
		if ( is_wp_error( $refresh ) ) { return $refresh; }
		if ( is_wp_error( $credentials ) ) { return $credentials; }
		$response = wp_safe_remote_post(
			'https://oauth2.googleapis.com/token',
			array(
				'timeout' => 20,
				'body' => array( 'client_id' => $credentials['client_id'], 'client_secret' => $credentials['client_secret'], 'refresh_token' => $refresh, 'grant_type' => 'refresh_token' ),
			)
		);
		if ( is_wp_error( $response ) ) { self::google_set_error( 'refresh_transport' ); return new WP_Error( 'wpaib_google_refresh_failed', 'Aggiornamento token Google non riuscito.', array( 'status' => 502 ) ); }
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( wp_remote_retrieve_response_code( $response ) >= 400 || ! is_array( $data ) || empty( $data['access_token'] ) ) {
			$error = sanitize_key( (string) ( $data['error'] ?? 'refresh_failed' ) );
			self::google_set_error( $error );
			return new WP_Error( 'wpaib_google_refresh_failed', 'Aggiornamento token Google non riuscito.', array( 'status' => 401, 'google_error' => $error ) );
		}
		$sealed = self::google_seal( (string) $data['access_token'] );
		if ( is_wp_error( $sealed ) ) { return $sealed; }
		$record['access_token'] = $sealed;
		$record['expires_at'] = time() + max( 60, (int) ( $data['expires_in'] ?? 3600 ) ) - 30;
		$record['last_refresh'] = time();
		$record['last_error'] = '';
		if ( ! empty( $data['scope'] ) ) { $record['scope'] = sanitize_text_field( (string) $data['scope'] ); }
		update_option( 'wpaib_google_oauth', $record, false );
		WPAIB_Audit::log( 'google.oauth.refresh', 'success', 'search-console' );
		return (string) $data['access_token'];
	}

	public static function google_api_request( string $method, string $url, ?array $body = null, bool $retried = false ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( ! in_array( $host, array( 'www.googleapis.com', 'searchconsole.googleapis.com' ), true ) || 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
			return new WP_Error( 'wpaib_google_endpoint_invalid', 'Endpoint Google non consentito.', array( 'status' => 400 ) );
		}
		$token = self::google_access_token( $retried );
		if ( is_wp_error( $token ) ) { return $token; }
		$args = array( 'method' => strtoupper( $method ), 'timeout' => 30, 'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ) );
		if ( null !== $body ) { $args['headers']['Content-Type'] = 'application/json'; $args['body'] = wp_json_encode( $body ); }
		$response = wp_safe_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) { return new WP_Error( 'wpaib_google_api_transport', 'Connessione alle API Google non riuscita.', array( 'status' => 502 ) ); }
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 401 === $status && ! $retried ) { return self::google_api_request( $method, $url, $body, true ); }
		if ( $status >= 400 ) {
			$error = is_array( $data['error'] ?? null ) ? $data['error'] : array();
			return new WP_Error(
				'wpaib_google_api_failed',
				sanitize_text_field( (string) ( $error['message'] ?? 'Richiesta Search Console non riuscita.' ) ),
				array( 'status' => $status, 'google_code' => sanitize_text_field( (string) ( $error['status'] ?? $error['code'] ?? '' ) ) )
			);
		}
		return is_array( $data ) ? $data : array();
	}

	public static function google_oauth_disconnect() {
		if ( ! self::can_administer() ) { return new WP_Error( 'wpaib_google_forbidden', 'Solo un amministratore può disconnettere Google.', array( 'status' => 403 ) ); }
		$record = self::google_record();
		$token = '';
		if ( ! empty( $record['refresh_token'] ) ) { $opened = self::google_open( (string) $record['refresh_token'] ); if ( ! is_wp_error( $opened ) ) { $token = $opened; } }
		if ( '' === $token && ! empty( $record['access_token'] ) ) { $opened = self::google_open( (string) $record['access_token'] ); if ( ! is_wp_error( $opened ) ) { $token = $opened; } }
		$revoked = null;
		if ( '' !== $token ) {
			$response = wp_safe_remote_post( 'https://oauth2.googleapis.com/revoke', array( 'timeout' => 15, 'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded' ), 'body' => array( 'token' => $token ) ) );
			$revoked = ! is_wp_error( $response ) && in_array( (int) wp_remote_retrieve_response_code( $response ), array( 200, 400 ), true );
		}
		unset( $record['access_token'], $record['refresh_token'], $record['expires_at'], $record['scope'], $record['connected_at'], $record['last_refresh'] );
		$record['last_error'] = '';
		update_option( 'wpaib_google_oauth', $record, false );
		WPAIB_Audit::log( 'google.oauth.disconnect', 'success', 'search-console', array( 'revocation_requested' => null !== $revoked, 'revoked_or_already_invalid' => $revoked ) );
		return array( 'disconnected' => true, 'revocation_requested' => null !== $revoked, 'revoked_or_already_invalid' => $revoked );
	}
}
