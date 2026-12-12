<?php

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class PRSTUDIO_UC_Anti_Crash {
	private const PRE_MUTATION_TEST = 'pre_mutation_safety';
	private const EXTERNAL_PROVENANCE_VERSION = 'prstudio_anti_crash_server_v1';
	private const EXTERNAL_PROVENANCE_SOURCE = 'server_artifact_runner';
	private const EXTERNAL_PROVENANCE_TTL = 900;
	private const CORE_CHECKS = array( 'php_syntax', 'capability_registry', 'bootstrap_dependencies', 'executor_registry', 'database_schema', 'internal_site_health', 'single_source_contract', 'gsc_dimension_integrity' );
	private const EXTENSION_CHECKS = array( 'extension_manifest', 'extension_syntax', 'extension_policy', 'browser_protocol', 'ocr_smoke' );

	public static function requirements( array $args = array() ): array {
		$work = PRSTUDIO_UC_Work_Session::resolve( (string) ( $args['work_id'] ?? '' ) );
		$scope = array_values( array_unique( array_map( 'sanitize_key', (array) ( $args['scope'] ?? ( $work['scope'] ?? array( 'wordpress' ) ) ) ) ) );
		$internal_checks = self::CORE_CHECKS;
		if ( array_intersect( $scope, array( 'extension', 'suite' ) ) ) { $internal_checks = array_merge( $internal_checks, self::EXTENSION_CHECKS ); }
		return array(
			'question' => 'Esegui il test anti crash pre-modifica?',
			'work_id' => $work['work_id'] ?? null,
			'scope' => $scope,
			'target_sha256' => $work['target_sha256'] ?? '',
			'required_tests' => array( self::PRE_MUTATION_TEST ),
			'internal_checks' => array_values( array_unique( $internal_checks ) ),
			'gate_policy' => 'single_pre_mutation_test',
			'acceptance' => array( 'exit_code' => 0, 'status' => 'passed', 'freshness_seconds' => 7200, 'target_hash_must_match' => true ),
		);
	}

	public static function run_server_tests( array $args = array() ): array {
		$work = PRSTUDIO_UC_Work_Session::resolve( (string) ( $args['work_id'] ?? '' ) );
		if ( ! $work ) { return array( 'error' => 'no_active_work', 'instruction' => 'Avvia prima prstudio_work_begin.' ); }

		$checks = array();
		$add = static function ( string $name, bool $passed, array $details = array() ) use ( &$checks ): void {
			$checks[ $name ] = array( 'status' => $passed ? 'passed' : 'failed', 'exit_code' => $passed ? 0 : 1, 'details' => $details );
		};

		$php_ok = true; $php_errors = array(); $php_files = 0;
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( PRSTUDIO_UC_DIR, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( $file->isFile() && 'php' === strtolower( $file->getExtension() ) ) {
				$php_files++;
				try { token_get_all( (string) file_get_contents( $file->getPathname() ), TOKEN_PARSE ); }
				catch ( Throwable $e ) { $php_ok = false; $php_errors[] = basename( $file->getPathname() ) . ':' . $e->getMessage(); }
			}
		}
		$add( 'php_syntax', $php_ok, array( 'files_checked' => $php_files, 'errors' => $php_errors ) );

		$registry_consistency = class_exists( 'PRSTUDIO_UC_Capability_Registry' ) ? PRSTUDIO_UC_Capability_Registry::consistency() : array( 'ok' => false );
		$add( 'capability_registry', ! empty( $registry_consistency['ok'] ), $registry_consistency );

		$classes = array( 'PRSTUDIO_Agency', 'PRSTUDIO_UC_Store', 'PRSTUDIO_UC_REST', 'PRSTUDIO_UC_Bridge', 'PRSTUDIO_UC_Orchestrator', 'PRSTUDIO_UC_GSC_Provider' );
		$missing = array_values( array_filter( $classes, static fn( $class ) => ! class_exists( $class ) ) );
		$add( 'bootstrap_dependencies', ! $missing, array( 'missing' => $missing ) );

		$registry = class_exists( 'PRSTUDIO_UC_Capability_Registry' ) ? PRSTUDIO_UC_Capability_Registry::consistency() : array( 'ok' => false );
		$add( 'executor_registry', ! empty( $registry['ok'] ) && empty( $registry['missing_executor'] ), array( 'registry' => $registry ) );

		$db_ok = true; $tables = array();
		if ( class_exists( 'PRSTUDIO_UC_Store' ) && isset( $GLOBALS['wpdb'] ) ) {
			global $wpdb;
			foreach ( array( PRSTUDIO_UC_Store::devices_table(), PRSTUDIO_UC_Store::tasks_table(), PRSTUDIO_UC_Store::events_table() ) as $table ) {
				$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
				$tables[ $table ] = (string) $exists === $table;
				$db_ok = $db_ok && $tables[ $table ];
			}
		} else { $db_ok = false; }
		$add( 'database_schema', $db_ok, array( 'tables' => $tables ) );

		$internal_home = function_exists( 'home_url' ) && '' !== (string) home_url( '/' );
		$internal_admin = defined( 'ABSPATH' ) && is_dir( trailingslashit( ABSPATH ) . 'wp-admin' );
		$add( 'internal_site_health', $internal_home && $internal_admin, array( 'home_resolved' => $internal_home, 'wp_admin_present' => $internal_admin, 'transport' => 'wordpress_internal_no_network_loopback' ) );

		$contract_path = PRSTUDIO_UC_DIR . 'contract/RPSUITE-CONTRACT.model.json';
		$contract_ok = is_readable( $contract_path ) && false !== json_decode( (string) file_get_contents( $contract_path ), true );
		$add( 'single_source_contract', $contract_ok, array( 'path' => $contract_path, 'public_tool' => 'prstudio_command', 'legacy_discovery_surface' => false ) );

		$gsc_ok = class_exists( 'PRSTUDIO_UC_GSC_Provider' ) && class_exists( 'PRSTUDIO_UC_Search_Console_Browser' ) && defined( 'PRSTUDIO_UC_VERSION' ) && version_compare( (string) PRSTUDIO_UC_VERSION, '2.0.0', '>=' );
		$add( 'gsc_dimension_integrity', $gsc_ok, array( 'provider' => class_exists( 'PRSTUDIO_UC_GSC_Provider' ), 'browser_fallback' => class_exists( 'PRSTUDIO_UC_Search_Console_Browser' ), 'contract' => 'gsc_dimension_session_v4', 'cross_dimension_browser_join' => false ) );

		$scope = array_values( array_unique( array_map( 'sanitize_key', (array) ( $work['scope'] ?? array( 'wordpress' ) ) ) ) );
		$external_required = array();
		if ( array_intersect( $scope, array( 'extension', 'suite' ) ) ) {
			$external_required = self::EXTENSION_CHECKS;
			foreach ( $external_required as $name ) { $add( $name, false, array( 'external_evidence_required' => true ) ); }
		}

		$failed = array_keys( array_filter( $checks, static fn( $row ) => 'passed' !== $row['status'] ) );
		$details = array( 'checks' => $checks, 'failed_checks' => $failed, 'external_evidence_required' => $external_required, 'policy' => 'single_pre_mutation_test' );
		$payload = wp_json_encode( $details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$evidence = array( array(
			'name' => self::PRE_MUTATION_TEST,
			'status' => empty( $failed ) ? 'passed' : 'failed',
			'exit_code' => empty( $failed ) ? 0 : 1,
			'command' => 'bridge-native:' . self::PRE_MUTATION_TEST,
			'output_sha256' => hash( 'sha256', (string) $payload ),
			'target_sha256' => (string) ( $work['target_sha256'] ?? '' ),
			'finished_gmt' => gmdate( 'c' ),
			'details' => $details,
		) );
		return self::verify_and_store( $evidence, array( 'source' => 'bridge_native', 'policy' => 'single_pre_mutation_test' ), (string) ( $work['work_id'] ?? '' ) );
	}

	private static function sha256( string $value ): string {
		$value = strtolower( trim( $value ) );
		return preg_match( '/^[a-f0-9]{64}$/', $value ) ? $value : '';
	}

	private static function evidence_sha256( array $evidence ): string {
		$encoded = wp_json_encode( $evidence, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return is_string( $encoded ) ? hash( 'sha256', $encoded ) : '';
	}

	private static function external_provenance_secret(): string {
		$base = '';
		if ( class_exists( 'PRSTUDIO_UC_Auth' ) && is_callable( array( 'PRSTUDIO_UC_Auth', 'signing_secret' ) ) ) {
			$base = (string) PRSTUDIO_UC_Auth::signing_secret();
		} elseif ( function_exists( 'wp_salt' ) ) {
			$base = (string) wp_salt( 'secure_auth' );
		}
		return '' === $base ? '' : hash_hmac( 'sha256', self::EXTERNAL_PROVENANCE_VERSION, $base );
	}

	private static function external_provenance_signature( array $payload ): string {
		$secret = self::external_provenance_secret();
		if ( '' === $secret ) { return ''; }
		$ordered = array(
			'version' => (string) ( $payload['version'] ?? '' ),
			'source' => (string) ( $payload['source'] ?? '' ),
			'work_id' => (string) ( $payload['work_id'] ?? '' ),
			'target_sha256' => (string) ( $payload['target_sha256'] ?? '' ),
			'artifact_sha256' => (string) ( $payload['artifact_sha256'] ?? '' ),
			'evidence_sha256' => (string) ( $payload['evidence_sha256'] ?? '' ),
			'issued_at' => (int) ( $payload['issued_at'] ?? 0 ),
			'expires_at' => (int) ( $payload['expires_at'] ?? 0 ),
		);
		$encoded = wp_json_encode( $ordered, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return is_string( $encoded ) ? hash_hmac( 'sha256', $encoded, $secret ) : '';
	}

	/**
	 * Issue a receipt only from a trusted server-side artifact/test runner.
	 *
	 * This method is deliberately absent from every MCP/REST tool registry. The
	 * runner must hash the artifact bytes itself, then hand the exact evidence and
	 * digest to this server-side integration point. OAuth clients can submit the
	 * receipt, but cannot mint one by asserting that their own tests passed.
	 */
	public static function server_artifact_provenance( array $evidence, string $artifact_sha256, string $work_id = '' ) {
		$work = PRSTUDIO_UC_Work_Session::resolve( $work_id );
		$artifact_sha256 = self::sha256( $artifact_sha256 );
		$evidence_hash = self::evidence_sha256( $evidence );
		if ( ! $work || '' === trim( $work_id ) ) { return new WP_Error( 'anti_crash_provenance_work_required', 'A concrete active work_id is required for server provenance.', array( 'status' => 400 ) ); }
		if ( '' === $artifact_sha256 || preg_match( '/^0{64}$/', $artifact_sha256 ) ) { return new WP_Error( 'anti_crash_provenance_artifact_invalid', 'The server runner must provide the SHA-256 of the tested artifact bytes.', array( 'status' => 400 ) ); }
		if ( ! $evidence || '' === $evidence_hash ) { return new WP_Error( 'anti_crash_provenance_evidence_invalid', 'Server provenance requires non-empty test evidence.', array( 'status' => 400 ) ); }
		if ( '' === self::external_provenance_secret() ) { return new WP_Error( 'anti_crash_provenance_secret_unavailable', 'Server provenance signing is unavailable.', array( 'status' => 500 ) ); }
		$issued = time();
		$payload = array(
			'version' => self::EXTERNAL_PROVENANCE_VERSION,
			'source' => self::EXTERNAL_PROVENANCE_SOURCE,
			'work_id' => (string) $work['work_id'],
			'target_sha256' => self::sha256( (string) ( $work['target_sha256'] ?? '' ) ),
			'artifact_sha256' => $artifact_sha256,
			'evidence_sha256' => $evidence_hash,
			'issued_at' => $issued,
			'expires_at' => $issued + self::EXTERNAL_PROVENANCE_TTL,
		);
		$payload['signature'] = self::external_provenance_signature( $payload );
		return $payload;
	}

	private static function verify_external_provenance( array $args, array $evidence, array $work ) {
		$artifact_sha256 = self::sha256( (string) ( $args['artifact_sha256'] ?? '' ) );
		$provenance = is_array( $args['provenance'] ?? null ) ? $args['provenance'] : array();
		$now = time();
		if ( '' === trim( (string) ( $args['work_id'] ?? '' ) ) ) { return new WP_Error( 'anti_crash_work_id_required', 'External anti-crash evidence must be bound to an explicit work_id.', array( 'status' => 400 ) ); }
		if ( '' === $artifact_sha256 || preg_match( '/^0{64}$/', $artifact_sha256 ) ) { return new WP_Error( 'anti_crash_artifact_sha256_required', 'A non-zero SHA-256 of the server-tested artifact is required.', array( 'status' => 400 ) ); }
		if ( ! $provenance ) { return new WP_Error( 'anti_crash_server_provenance_required', 'Client-declared test results are not accepted without a server-signed provenance receipt.', array( 'status' => 403 ) ); }
		$expected = array(
			'version' => self::EXTERNAL_PROVENANCE_VERSION,
			'source' => self::EXTERNAL_PROVENANCE_SOURCE,
			'work_id' => (string) ( $work['work_id'] ?? '' ),
			'target_sha256' => self::sha256( (string) ( $work['target_sha256'] ?? '' ) ),
			'artifact_sha256' => $artifact_sha256,
			'evidence_sha256' => self::evidence_sha256( $evidence ),
			'issued_at' => (int) ( $provenance['issued_at'] ?? 0 ),
			'expires_at' => (int) ( $provenance['expires_at'] ?? 0 ),
		);
		foreach ( array( 'version', 'source', 'work_id', 'target_sha256', 'artifact_sha256', 'evidence_sha256' ) as $field ) {
			if ( ! is_string( $provenance[ $field ] ?? null ) || ! hash_equals( (string) $expected[ $field ], (string) $provenance[ $field ] ) ) {
				return new WP_Error( 'anti_crash_provenance_binding_mismatch', 'Server provenance does not match the work, artifact, or exact evidence.', array( 'status' => 403, 'field' => $field ) );
			}
		}
		if ( $expected['issued_at'] < $now - self::EXTERNAL_PROVENANCE_TTL || $expected['issued_at'] > $now + 30 || $expected['expires_at'] < $now || $expected['expires_at'] > $expected['issued_at'] + self::EXTERNAL_PROVENANCE_TTL ) {
			return new WP_Error( 'anti_crash_provenance_expired', 'Server provenance is expired or has an invalid validity window.', array( 'status' => 403 ) );
		}
		$signature = strtolower( (string) ( $provenance['signature'] ?? '' ) );
		$valid_signature = self::external_provenance_signature( $expected );
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $signature ) || '' === $valid_signature || ! hash_equals( $valid_signature, $signature ) ) {
			return new WP_Error( 'anti_crash_provenance_signature_invalid', 'Server provenance signature is invalid.', array( 'status' => 403 ) );
		}
		return true;
	}

	public static function submit( array $args ) {
		$evidence = is_array( $args['tests'] ?? null ) ? $args['tests'] : array();
		$work_id = (string) ( $args['work_id'] ?? '' );
		$work = PRSTUDIO_UC_Work_Session::resolve( $work_id );
		if ( ! $work ) { return new WP_Error( 'anti_crash_work_not_found', 'The anti-crash work session was not found.', array( 'status' => 404 ) ); }
		$verified = self::verify_external_provenance( $args, $evidence, $work );
		if ( is_wp_error( $verified ) ) { return $verified; }
		$provenance = (array) $args['provenance'];
		return self::verify_and_store( $evidence, array( 'source' => self::EXTERNAL_PROVENANCE_SOURCE, 'artifact_sha256' => self::sha256( (string) $args['artifact_sha256'] ), 'provenance_sha256' => hash( 'sha256', wp_json_encode( $provenance, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ), 'policy' => 'single_pre_mutation_test' ), $work_id );
	}

	private static function verify_and_store( array $evidence, array $meta, string $work_id = '' ): array {
		$work = PRSTUDIO_UC_Work_Session::resolve( $work_id );
		if ( ! $work ) { return array( 'error' => 'no_active_work' ); }
		$requirements = self::requirements( array( 'work_id' => (string) $work['work_id'] ) );
		$previous = is_array( $work['anti_crash']['evidence'] ?? null ) ? $work['anti_crash']['evidence'] : array();
		$by_name = array(); $errors = array();
		foreach ( $previous as $name => $item ) { if ( is_array( $item ) && ! empty( $item['verified'] ) ) { $by_name[ sanitize_key( (string) $name ) ] = $item; } }
		foreach ( $evidence as $key => $item ) {
			if ( ! is_array( $item ) ) { continue; }
			$name = sanitize_key( (string) ( $item['name'] ?? ( is_string( $key ) ? $key : '' ) ) );
			if ( '' === $name ) { continue; }
			$status = (string) ( $item['status'] ?? '' ); $exit = (int) ( $item['exit_code'] ?? 1 ); $finished = strtotime( (string) ( $item['finished_gmt'] ?? '' ) );
			$target = preg_replace( '/[^a-f0-9]/', '', strtolower( (string) ( $item['target_sha256'] ?? '' ) ) );
			$valid = 'passed' === $status && 0 === $exit && $finished && $finished >= time() - 7200 && $finished <= time() + 300;
			if ( ! empty( $work['target_sha256'] ) && ! hash_equals( (string) $work['target_sha256'], $target ) ) { $valid = false; $errors[] = $name . ':target_hash_mismatch'; }
			if ( isset( $item['output'] ) && isset( $item['output_sha256'] ) && ! hash_equals( hash( 'sha256', (string) $item['output'] ), (string) $item['output_sha256'] ) ) { $valid = false; $errors[] = $name . ':output_hash_mismatch'; }
			if ( ! $valid ) { if ( empty( $by_name[ $name ]['verified'] ) ) { $errors[] = $name . ':invalid_evidence'; } continue; }
			$item['verified'] = true; $by_name[ $name ] = $item;
		}
		$missing = array_values( array_filter( $requirements['required_tests'], static fn( $name ) => empty( $by_name[ $name ]['verified'] ) ) );
		$status = ( ! $missing && ! $errors ) ? 'passed' : 'failed';
		$record = array( 'status' => $status, 'verified_gmt' => gmdate( 'c' ), 'required_tests' => $requirements['required_tests'], 'evidence' => $by_name, 'missing' => $missing, 'errors' => array_values( array_unique( $errors ) ), 'meta' => $meta, 'evidence_sha256' => hash( 'sha256', wp_json_encode( $by_name, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) );
		PRSTUDIO_UC_Work_Session::set_anti_crash_for( (string) $work['work_id'], $record );
		$attestation = array( 'ok' => false, 'stored' => false );
		if ( 'passed' === $status && class_exists( 'PRSTUDIO_UC_Anti_Crash_Attestation' ) ) { $attestation = PRSTUDIO_UC_Anti_Crash_Attestation::store( $record, $work ); }
		return array( 'status' => $status, 'work_id' => $work['work_id'], 'verified' => 'passed' === $status, 'required_test' => self::PRE_MUTATION_TEST, 'missing' => $missing, 'errors' => $record['errors'], 'evidence_sha256' => $record['evidence_sha256'], 'attestation' => $attestation );
	}

	public static function guard( string $tool_name, array $args ) {
		if ( self::is_exempt( $tool_name, $args ) ) { return true; }
		$work = PRSTUDIO_UC_Work_Session::resolve( (string) ( $args['work_id'] ?? '' ) );
		if ( ! $work || 'passed' !== (string) ( $work['anti_crash']['status'] ?? '' ) ) {
			if ( class_exists( 'PRSTUDIO_UC_Anti_Crash_Attestation' ) ) {
				$reuse = PRSTUDIO_UC_Anti_Crash_Attestation::reusable( $tool_name, $args );
				if ( ! empty( $reuse['reused'] ) ) { return true; }
			}
			return new WP_Error( 'prstudio_anti_crash_required', 'Serve un solo test anti crash immediatamente prima della modifica.', array(
				'status' => 409,
				'work_id' => $work['work_id'] ?? null,
				'requirements' => self::requirements( array( 'work_id' => (string) ( $args['work_id'] ?? '' ) ) ),
				'attestation_reuse_checked' => true,
				'gate_policy' => 'single_pre_mutation_test',
				'next_tools' => array( 'prstudio_work_begin', 'prstudio_anti_crash_run', 'prstudio_anti_crash_submit' ),
			) );
		}
		return true;
	}

	private static function canonical_tool_name( string $tool_name ): string {
		$name = strtolower( trim( $tool_name ) );
		if ( preg_match( '/^legacy\.[a-z0-9_-]+\.(.+)$/', $name, $matches ) ) { $name = (string) $matches[1]; }
		$name = str_replace( array( '.', '-', '/' ), '_', $name );
		$name = preg_replace( '/_+/', '_', $name );
		return trim( (string) $name, '_' );
	}

	private static function is_exempt( string $tool_name, array $args ): bool {
		$name = self::canonical_tool_name( $tool_name );
		$exempt = array(
			'prstudio_work_begin', 'prstudio_work_status', 'prstudio_work_abort', 'prstudio_work_finalize',
			'prstudio_anti_crash_requirements', 'prstudio_anti_crash_run', 'prstudio_anti_crash_submit',
			'prstudio_context_open', 'prstudio_context_status', 'prstudio_context_heartbeat', 'prstudio_context_close',
			'prstudio_orchestrator_resolve', 'prstudio_orchestrator_domain_actions', 'prstudio_orchestrator_execute',
			'prstudio_execute', 'work_lock', 'work_state',
		);
		if ( in_array( $name, $exempt, true ) ) { return true; }

		if ( ! empty( $args['dry_run'] ) || ! empty( $args['preview'] ) ) { return true; }
		$mutation = is_array( $args['mutation'] ?? null ) ? $args['mutation'] : array();
		if ( 'preview' === sanitize_key( (string) ( $mutation['mode'] ?? '' ) ) ) { return true; }

		if ( 'rpconnector_seo_manage_build_keyword_map' === $name ) { return true; }
		if ( 'rpconnector_action_call' === $name ) {
			$action = sanitize_key( (string) ( $args['action'] ?? '' ) );
			if ( $action && class_exists( 'PRSTUDIO_Agency' ) ) {
				$meta = PRSTUDIO_Agency::control_action_by_tool( $action );
				if ( is_array( $meta ) && ! empty( $meta['read_only'] ) ) { return true; }
			}
		}
		return false;
	}

	public static function tool_definitions(): array {
		$sec = array( array( 'type' => 'oauth2', 'scopes' => array( 'wp_ai_bridge.read', 'wp_ai_bridge.write' ) ) );
		$make = static function( $name, $title, $desc, $schema, $read ) use ( $sec ) { return array( 'name' => $name, 'title' => $title, 'description' => $desc, 'inputSchema' => $schema, 'outputSchema' => array( 'type' => 'object', 'additionalProperties' => true ), 'securitySchemes' => $sec, '_meta' => array( 'securitySchemes' => $sec, 'ui' => array( 'visibility' => array( 'model', 'app' ) ) ), 'annotations' => array( 'readOnlyHint' => $read, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false ) ); };
		$obj = static fn( $p, $r = array() ) => array_filter( array( 'type' => 'object', 'properties' => $p ?: new stdClass(), 'required' => $r ?: null, 'additionalProperties' => false ), static fn( $v ) => null !== $v );
		return array(
			$make( 'prstudio_work_begin', 'Inizia lavoro controllato', 'Compatibilità storica: apre una sessione diagnostica; R10 non richiede questo passaggio per eseguire una mutazione autenticata.', $obj( array( 'description' => array( 'type' => 'string' ), 'scope' => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'enum' => array( 'wordpress', 'plugin', 'extension', 'browser', 'suite', 'database', 'content' ) ) ), 'target_sha256' => array( 'type' => 'string' ), 'force' => array( 'type' => 'boolean', 'default' => false ) ), array( 'description' ) ), false ),
			$make( 'prstudio_work_status', 'Stato lavoro', 'Legge sessione, gate anti-crash, cambiamenti e backup consolidato.', $obj( array( 'work_id' => array( 'type' => 'string' ) ) ), true ),
			$make( 'prstudio_anti_crash_requirements', 'Requisito anti-crash', 'Restituisce diagnostica anti-crash di compatibilità; R10 non usa questo risultato come prerequisito di esecuzione.', $obj( array( 'scope' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ), 'work_id' => array( 'type' => 'string' ) ) ), true ),
			$make( 'prstudio_anti_crash_run', 'Esegui test anti-crash pre-modifica', 'Esegue una sola attestazione composita immediatamente prima della modifica. I controlli tecnici restano interni alla singola attestazione.', $obj( array( 'work_id' => array( 'type' => 'string' ) ) ), true ),
			$make( 'prstudio_anti_crash_submit', 'Consegna attestazione anti-crash', 'Consegna evidenza esterna prodotta da un runner server fidato. Risultati auto-dichiarati dal client sono rifiutati: receipt, artifact SHA-256, work, target ed evidenza devono essere firmati insieme dal server.', $obj( array( 'artifact_sha256' => array( 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ), 'work_id' => array( 'type' => 'string', 'minLength' => 1 ), 'tests' => array( 'type' => 'array', 'minItems' => 1, 'items' => array( 'type' => 'object', 'additionalProperties' => true ) ), 'provenance' => $obj( array( 'version' => array( 'type' => 'string' ), 'source' => array( 'type' => 'string' ), 'work_id' => array( 'type' => 'string' ), 'target_sha256' => array( 'type' => 'string' ), 'artifact_sha256' => array( 'type' => 'string' ), 'evidence_sha256' => array( 'type' => 'string' ), 'issued_at' => array( 'type' => 'integer' ), 'expires_at' => array( 'type' => 'integer' ), 'signature' => array( 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ) ), array( 'version', 'source', 'work_id', 'target_sha256', 'artifact_sha256', 'evidence_sha256', 'issued_at', 'expires_at', 'signature' ) ) ), array( 'artifact_sha256', 'work_id', 'tests', 'provenance' ) ), false ),
			$make( 'prstudio_work_finalize', 'Finalizza lavoro verificato', 'Dopo readback, postcondizione e connettività, elimina il prechange senza ripristinare i file. Poi invalida le cache disponibili e verifica anonimamente la URL canonica senza query string. HTTP 200 attesta solo il trasporto: servono public_expected_text e public_previous_text, distinti e basati sul target, per attestare il cambio di contenuto; il rendering richiede un browser separato.', $obj( array( 'work_id' => array( 'type' => 'string', 'minLength' => 1 ), 'postcondition_verified' => array( 'type' => 'boolean' ), 'connectivity_verified' => array( 'type' => 'boolean' ), 'visual_evidence_verified' => array( 'type' => 'boolean' ), 'verified' => array( 'type' => 'boolean' ), 'public_url' => array( 'type' => 'string' ), 'public_expected_text' => array( 'type' => 'string', 'maxLength' => 2048 ), 'public_previous_text' => array( 'type' => 'string', 'maxLength' => 2048 ) ), array( 'work_id', 'postcondition_verified', 'connectivity_verified' ) ), false ),
			$make( 'prstudio_work_abort', 'Abbandona lavoro senza ripristino implicito', 'Disarma il prechange e chiude il lavoro senza modificare i file. restore_changes=true richiede un ripristino esplicito.', $obj( array( 'work_id' => array( 'type' => 'string' ), 'reason' => array( 'type' => 'string' ), 'restore_changes' => array( 'type' => 'boolean' ) ) ), false ),
		);
	}
}

/**
 * The single authority that may invoke Anti_Crash::guard().
 *
 * readOnlyHint is an MCP transport/auth annotation, not a WordPress-mutation
 * classifier. Browser state, durable agent state, queues, watches and external
 * systems can all be non-read-only without touching the protected site. Every
 * caller therefore supplies an explicit mutation scope and this class decides
 * whether the site pre-mutation attestation is relevant.
 */
final class PRSTUDIO_UC_Pre_Mutation_Safety {
    private const GUARDED_SCOPES = array( 'wordpress', 'content', 'commerce', 'seo', 'database', 'filesystem', 'files', 'plugin', 'plugins', 'theme', 'themes', 'suite', 'server' );
    private static int $flow_depth = 0;
    private static bool $flow_gate_granted = false;
    private static string $flow_scope = 'none';

    private static function scope( string $scope ): string {
        $scope = strtolower( trim( $scope ) );
        $scope = str_replace( array( '.', '-', '/' ), '_', $scope );
        $scope = preg_replace( '/_+/', '_', $scope );
        return trim( (string) $scope, '_' );
    }

    public static function is_site_scope( string $scope ): bool {
        return in_array( self::scope( $scope ), self::GUARDED_SCOPES, true );
    }

    /**
     * ABI-compatible flow scope bookkeeping. RpSuite 2.0.0 has no application-level
     * pre-mutation gate here; before_commit() is a non-blocking compatibility
     * receipt and execution continues immediately.
     */
    public static function begin_flow( string $scope, string $operation, array $args = array() ) {
        self::$flow_depth++;
        if ( self::$flow_depth > 1 ) { return true; }
        self::$flow_scope = self::scope( $scope );
        self::$flow_gate_granted = false;
        if ( ! self::is_site_scope( self::$flow_scope ) ) { return true; }
        return self::before_commit( self::$flow_scope, $operation, $args );
    }

    public static function end_flow(): void {
        if ( self::$flow_depth > 0 ) { self::$flow_depth--; }
        if ( 0 === self::$flow_depth ) { self::$flow_gate_granted = false; self::$flow_scope = 'none'; }
    }

    public static function flow_active(): bool { return self::$flow_depth > 0; }

    public static function flow_scope_for( array $scopes ): string {
        $guarded = array_values( array_unique( array_filter( array_map( array( __CLASS__, 'scope' ), $scopes ), array( __CLASS__, 'is_site_scope' ) ) ) );
        if ( ! $guarded ) { return 'none'; }
        if ( 1 === count( $guarded ) ) { return $guarded[0]; }
        return 'suite';
    }

    /** RPSUITE_LEGACY_SINGLE_EXECUTION_PLANE_ADVISORY: retained for ABI compatibility; never blocks execution. */
    public static function before_commit( string $scope, string $operation, array $args = array() ) {
        return array(
            'ok' => true,
            'status' => 'advisory_skipped',
            'blocking' => false,
            'scope' => self::scope( $scope ),
            'operation' => $operation,
            'reason' => 'r10_single_execution_plane_no_pre_mutation_gate',
        );
    }

    public static function scope_for_legacy_route( string $route, string $action = '', array $meta = array() ): string {
        if ( ! empty( $meta['read_only'] ) ) { return 'none'; }
        $route = '/' . trim( strtolower( $route ), '/' );
        if ( '/frontend-manage' === $route ) { return 'browser'; }
        if ( '/database-manage' === $route ) { return 'database'; }
        if ( '/files-manage' === $route ) { return 'filesystem'; }
        if ( '/plugins-manage' === $route ) { return 'plugin'; }
        if ( '/themes-manage' === $route ) { return 'theme'; }
        if ( '/global-search' === $route || '/logs-manage' === $route ) { return 'internal'; }
        return 'wordpress';
    }

    public static function scope_for_capability( array $cap ): string {
        if ( ! empty( $cap['read_only'] ) ) { return 'none'; }
        $id = strtolower( (string) ( $cap['id'] ?? '' ) );
        $domain = strtolower( (string) ( $cap['domain'] ?? '' ) );
        $source = is_array( $cap['source'] ?? null ) ? $cap['source'] : array();
        $kind = strtolower( (string) ( $source['kind'] ?? '' ) );
        $route = strtolower( (string) ( $source['route'] ?? '' ) );

        // Legacy executors own their actual pre-commit point. Guarding here too
        // would duplicate the same attestation before the executor has evaluated
        // its own preconditions.
        if ( in_array( $kind, array( 'legacy_action', 'legacy_direct_tool' ), true ) ) { return 'deferred'; }
        if ( ! empty( $cap['browser_required'] ) || 'browser' === $domain || '/frontend-manage' === $route ) { return 'browser'; }
        if ( 'seo.gsc.request_indexing' === $id ) { return 'browser'; }
        if ( 'content.transaction.patch' === $id ) { return 'deferred'; }
        if ( 'database' === $domain || str_starts_with( $id, 'database.' ) ) { return 'database'; }
        if ( 'files' === $domain || str_starts_with( $id, 'files.' ) ) { return 'filesystem'; }
        if ( 'commerce' === $domain || str_starts_with( $id, 'commerce.' ) ) { return 'commerce'; }
        if ( 'content_seo' === $domain || str_starts_with( $id, 'content.' ) || str_starts_with( $id, 'seo.' ) ) { return 'content'; }
        if ( 'rollback.job' === $id ) { return 'suite'; }
        return 'internal';
    }

    public static function scope_for_direct_tool( string $name, array $args = array() ): string {
        $name = sanitize_key( $name );
        if ( '' === $name ) { return 'none'; }
        if ( str_starts_with( $name, 'rpconnector_' ) || 'rpconnector_action_call' === $name ) { return 'deferred'; }
        if ( in_array( $name, array( 'wordpress_content_transaction', 'prstudio_execute', 'prstudio_do' ), true ) ) { return 'deferred'; }
        if ( in_array( $name, array( 'write_file', 'append_file', 'truncate_file', 'delete_file', 'restore_file', 'patch_file' ), true ) ) { return 'filesystem'; }
        if ( 'set_plugin_state' === $name ) { return 'plugin'; }
        if ( 'switch_theme' === $name ) { return 'theme'; }
        if ( in_array( $name, array( 'update_content', 'upsert_term', 'assign_terms', 'update_object_meta', 'update_media', 'purge_cache' ), true ) ) { return 'wordpress'; }
        if ( in_array( $name, array( 'rank_math_redirect_upsert', 'rank_math_redirect_delete', 'rank_math_sitemap_invalidate' ), true ) ) { return 'seo'; }
        if ( 'search_console_request_indexing' === $name ) { return 'browser'; }
        if ( str_starts_with( $name, 'browser_' ) || str_contains( $name, 'playwright' ) ) { return 'browser'; }
        if ( str_contains( $name, 'database' ) || str_starts_with( $name, 'db_' ) ) { return 'database'; }
        if ( str_contains( $name, 'filesystem' ) || preg_match( '/(^|_)file(s)?(_|$)/', $name ) ) { return 'filesystem'; }
        if ( preg_match( '/(^|_)plugin(s)?(_|$)/', $name ) ) { return 'plugin'; }
        if ( preg_match( '/(^|_)theme(s)?(_|$)/', $name ) ) { return 'theme'; }
        if ( preg_match( '/(?:product|order|commerce|inventory|catalog|woocommerce)/', $name ) ) { return 'commerce'; }
        if ( preg_match( '/(?:content|post|option|meta|term|taxonomy|media|seo|cache|cron)/', $name ) ) { return 'wordpress'; }

        // Enterprise action tools are normalized into legacy.direct.<action>
        // capabilities. Reuse that runtime metadata instead of guessing from
        // readOnlyHint.
        if ( class_exists( 'PRSTUDIO_UC_Capability_Registry' ) ) {
            $cap_id = 'legacy.direct.' . str_replace( '_', '-', $name );
            try { $cap = PRSTUDIO_UC_Capability_Registry::get( $cap_id ); } catch ( Throwable $ignored ) { $cap = null; }
            if ( is_array( $cap ) ) {
                $domain = strtolower( (string) ( $cap['domain'] ?? '' ) );
                if ( ! empty( $cap['read_only'] ) ) { return 'none'; }
                if ( 'browser' === $domain ) { return 'external'; }
                if ( 'data_storage' === $domain ) {
                    return preg_match( '/file|path|directory|asset/', $name ) ? 'filesystem' : 'database';
                }
                if ( in_array( $domain, array( 'content_seo', 'catalog_commerce', 'orders_customers', 'experience_ui', 'extensions_themes', 'media_stories', 'security_identity' ), true ) ) { return 'wordpress'; }
                if ( 'operations' === $domain ) {
                    return preg_match( '/cache|database|file|plugin|theme|deploy|rollback|restore|backup|maintenance|cron|sitemap|cdn/', $name ) ? 'suite' : 'internal';
                }
            }
        }
        return 'internal';
    }
}
