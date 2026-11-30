<?php

if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }

/** Evidence observer only. It classifies what happened after execution and never authorizes, vetoes or rolls back a mutation. */
final class PRSTUDIO_UC_Verifier {
	private const STANDALONE_LIFECYCLE = array( 'local.playwright.launch'=>'launch', 'local.playwright.navigate'=>'navigate', 'local.playwright.close'=>'close' );
	private const REUSABLE_PROCEDURE = array( 'skill.register', 'workflow.register', 'workflow.execute', 'workflow.resume' );

	public static function is_reusable_procedure( string $action, array $args ): bool {
		return true === ( $args['verified_procedure'] ?? false ) && in_array( $action, self::REUSABLE_PROCEDURE, true );
	}

	public static function reusable_procedure_receipt( array $task, array $result, array $receipt ): array {
		$action = self::text_value( $task['action'] ?? '' );
		$args = (array) ( $task['arguments'] ?? array() );
		$task_id = self::text_value( $task['task_uuid'] ?? '' );
		$readback = (array) ( $receipt['readback'] ?? array() );
		$kind = 'skill.register' === $action ? 'skill' : 'workflow';
		$id = self::text_value( $result[$kind . '_id'] ?? '' );
		$valid = self::is_reusable_procedure( $action, $args ) && '' !== $id && '' !== $task_id
			&& true === ( $result['ok'] ?? false ) && $task_id === ( $receipt['task_id'] ?? null )
			&& 'rpsuite.task-effect.v1' === ( $receipt['schema'] ?? null ) && 'confirmed' === ( $receipt['effect'] ?? null )
			&& '' !== self::text_value( $receipt['operation_id'] ?? '' ) && is_int( $receipt['attempt'] ?? null ) && $receipt['attempt'] > 0
			&& true === ( $receipt['verified'] ?? null ) && true === ( $receipt['do_not_replay'] ?? null )
			&& false === ( $receipt['readback_required'] ?? null ) && 'mutation' === ( $receipt['mutation_class'] ?? null )
			&& 'local_registry_readback' === ( $readback['method'] ?? null ) && $action === ( $readback['action'] ?? null ) && $id === ( $readback['id'] ?? null );
		if ( str_ends_with( $action, '.register' ) ) {
			$manifest = (array) ( $args['manifest'] ?? array() );
			$version = trim( self::text_value( $manifest['version'] ?? '' ) );
			$valid = $valid && $id === trim( self::text_value( $manifest[$kind . '_id'] ?? $manifest['id'] ?? '' ) )
				&& '' !== $version && $version === ( $readback['version'] ?? null ) && $version === ( $result['version'] ?? null );
		} else {
			$objective_id = self::text_value( $result['objective_id'] ?? '' );
			$steps = $result['results'] ?? null;
			$valid = $valid && $id === ( $args['workflow_id'] ?? null ) && '' !== $objective_id
				&& $objective_id === ( $args['objective_id'] ?? $objective_id ) && $objective_id === ( $readback['objective_id'] ?? null )
				&& is_array( $steps ) && count( $steps ) > 0 && count( $steps ) === ( $readback['completed_steps'] ?? null );
		}
		return array( 'ok'=>$valid, 'effect_verified'=>$valid, 'verifier'=>'rpsuite_local_registry_readback',
			'task_id'=>$task_id, 'reason'=>$valid ? '' : 'local_registry_readback_mismatch', 'receipt'=>$receipt );
	}

	public static function is_standalone_lifecycle( string $action ): bool {
		return isset( self::STANDALONE_LIFECYCLE[$action] );
	}

	private static function standalone_url_parts( $url ): ?array {
		$parts = is_string( $url ) ? parse_url( $url ) : false;
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) { return null; }
		return array( strtolower( $parts['host'] ), $parts['port'] ?? 443, $parts['path'] ?? '/', $parts['query'] ?? '', $parts['fragment'] ?? '' );
	}

	public static function standalone_lifecycle_receipt( array $task, array $result, array $receipt ): array {
		$action = self::STANDALONE_LIFECYCLE[$task['action'] ?? ''] ?? '';
		$args = (array) ( $task['arguments'] ?? array() );
		$readback = (array) ( $receipt['readback'] ?? array() );
		$sid = self::text_value( $result['session_id'] ?? '' );
		$task_id = self::text_value( $task['task_uuid'] ?? '' );
		$proof = 'playwright_session_state' === ( $readback['method'] ?? '' ) && $action === ( $readback['action'] ?? '' )
			&& $sid === ( $readback['session_id'] ?? '' ) && true === ( $result['applicationAccepted'] ?? false );
		$matches = match ( $action ) {
			'launch' => 'about:blank' === ( $readback['url'] ?? '' ) && 'about:blank' === ( $result['url'] ?? '' ) && true === ( $readback['present'] ?? null ),
			'navigate' => ( $args['session_id'] ?? '' ) === $sid && true === ( $readback['present'] ?? null )
				&& ( $readback['url'] ?? null ) === ( $result['url'] ?? '' )
				&& is_int( $result['status'] ?? null ) && $result['status'] >= 200 && $result['status'] < 400
				&& null !== self::standalone_url_parts( $args['url'] ?? null )
				&& self::standalone_url_parts( $args['url'] ) === self::standalone_url_parts( $readback['url'] ?? null ),
			'close' => ( $args['session_id'] ?? '' ) === $sid && false === ( $readback['present'] ?? null ) && true === ( $result['ok'] ?? false ),
			default => false,
		};
		$valid = '' !== $task_id && $task_id === ( $receipt['task_id'] ?? '' )
			&& 1 === preg_match( '/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/', $sid )
			&& 'playwright_local' === ( $result['provider'] ?? '' ) && $proof && $matches
			&& 'rpsuite.task-effect.v1' === ( $receipt['schema'] ?? '' ) && '' !== self::text_value( $receipt['operation_id'] ?? '' )
			&& is_int( $receipt['attempt'] ?? null ) && $receipt['attempt'] > 0
			&& 'mutation' === ( $receipt['mutation_class'] ?? '' ) && 'confirmed' === ( $receipt['effect'] ?? '' )
			&& true === ( $receipt['verified'] ?? null ) && true === ( $receipt['do_not_replay'] ?? null )
			&& false === ( $receipt['readback_required'] ?? null );
		return array( 'ok'=>$valid, 'effect_verified'=>$valid, 'verifier'=>'rpsuite_local_playwright_readback',
			'task_id'=>$task_id, 'reason'=>$valid ? '' : 'standalone_browser_readback_mismatch', 'receipt'=>$receipt );
	}
	private static function local_write_digest( array $arguments ): ?string {
		$data = $arguments['data'] ?? '';
		if ( ! is_string( $data ) || ( isset( $arguments['binary'] ) && ! is_bool( $arguments['binary'] ) ) ) {
			return null;
		}
		if ( true !== ( $arguments['binary'] ?? false ) ) {
			return hash( 'sha256', $data );
		}
		// Local uses bytes.fromhex(), allowing ASCII whitespace only between bytes.
		$segments = preg_split( '/[\x09-\x0d\x20]+/', $data, -1, PREG_SPLIT_NO_EMPTY );
		foreach ( $segments as $segment ) {
			$length = strlen( $segment );
			if ( $length % 2 || $length !== strspn( $segment, '0123456789abcdefABCDEF' ) ) { return null; }
		}
		$bytes = hex2bin( implode( '', $segments ) );
		return false === $bytes ? null : hash( 'sha256', $bytes );
	}

	public static function local_write_receipt( array $task, array $result, array $receipt ): array {
		$readback = is_array( $receipt['readback'] ?? null ) ? $receipt['readback'] : array();
		$expected = self::text_value( $readback['expected_sha256'] ?? '' );
		$observed = self::text_value( $readback['observed_sha256'] ?? '' );
		$digest = self::text_value( $result['sha256'] ?? '' );
		$queued_digest = self::local_write_digest( (array) ( $task['arguments'] ?? array() ) );
		$valid = 'rpsuite.task-effect.v1' === ( $receipt['schema'] ?? '' )
			&& '' !== self::text_value( $receipt['operation_id'] ?? '' )
			&& is_int( $receipt['attempt'] ?? null ) && $receipt['attempt'] > 0
			&& in_array( $receipt['mutation_class'] ?? '', array( 'mutation', 'idempotent' ), true )
			&& 'confirmed' === ( $receipt['effect'] ?? '' )
			&& true === ( $receipt['verified'] ?? null )
			&& true === ( $receipt['do_not_replay'] ?? null )
			&& false === ( $receipt['readback_required'] ?? null )
			&& 'sha256' === ( $readback['method'] ?? '' )
			&& 1 === preg_match( '/\A[a-f0-9]{64}\z/', $expected )
			&& null !== $queued_digest && hash_equals( $queued_digest, $expected )
			&& hash_equals( $expected, $observed ) && hash_equals( $expected, $digest );
		return array(
			'ok'=>$valid, 'effect_verified'=>$valid, 'verifier'=>'rpsuite_local_write_readback',
			'task_id'=>self::text_value( $task['task_uuid'] ?? '' ),
			'reason'=>$valid ? '' : 'local_write_readback_mismatch', 'receipt'=>$receipt,
			'verified_gmt'=>$valid ? gmdate( 'c' ) : null,
		);
	}

	private static function boolean_flag( $value ): ?bool {
		if ( is_bool( $value ) ) { return $value; }
		if ( 0 === $value || '0' === $value ) { return false; }
		if ( 1 === $value || '1' === $value ) { return true; }
		if ( is_string( $value ) ) {
			$value = strtolower( trim( $value ) );
			if ( 'false' === $value ) { return false; }
			if ( 'true' === $value ) { return true; }
		}
		return null;
	}
	private static function requirement_flag( array $source, string $key ): bool {
		if ( ! array_key_exists( $key, $source ) || null === $source[$key] ) { return false; }
		$flag = self::boolean_flag( $source[$key] );
		return null === $flag ? true : $flag;
	}
	private static function text_value( $value ): string { return is_string( $value ) || is_int( $value ) || is_float( $value ) ? (string) $value : ''; }
	private static function first_boolean( array $source, array $keys ): ?bool {
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $source ) || null === $source[$key] ) { continue; }
			$flag = self::boolean_flag( $source[$key] );
			if ( null !== $flag ) { return $flag; }
		}
		return null;
	}
	private static function mutating_browser_action( string $action, string $step_type ): bool {
		$read_only_steps = array(
			'agent_status','list_tabs','wait','wait_load','wait_url','wait_selector','extract_text','dom_snapshot','page_snapshot',
			'accessibility_snapshot','computed_styles','screenshot','screenshot_element','pdf','network_report','console_report',
			'page_errors','headers','service_workers','core_web_vitals','accessibility_scan','observation_bundle','find_elements','verify_url',
		);
		if ( '' !== $step_type && in_array( $step_type, $read_only_steps, true ) ) { return false; }
		$read_only_actions = array(
			'playwright_content','playwright_dom_snapshot','playwright_accessibility_snapshot','playwright_screenshot_page',
			'playwright_screenshot_element','playwright_page_errors','playwright_console_report','playwright_network_report',
			'playwright_headers','playwright_status','playwright_list_pages','playwright_get_pages',
		);
		return ! in_array( $action, $read_only_actions, true );
	}

	private static function connection_contract_verdict( string $action, array $result ): ?array {
		if ( ! in_array( $action, array( 'playwright_connect_browser','playwright_connect_over_cdp','playwright_new_context','playwright_launch_chrome','playwright_launch_chromium','playwright_list_contexts' ), true ) ) { return null; }
		$window_id = (int) ( $result['hostWindowId'] ?? $result['agentWindowId'] ?? 0 );
		$executed = true === self::boolean_flag( $result['executed'] ?? false );
		if ( 'playwright_connect_browser' === $action || 'playwright_launch_chrome' === $action || 'playwright_launch_chromium' === $action ) {
			$ok = $executed && $window_id > 0 && 'same_profile_existing_window' === (string) ( $result['mode'] ?? '' );
			return array( 'ok'=>$ok, 'reason'=>$ok ? '' : 'browser_connection_not_proven', 'strength'=>'extension_window_probe', 'effect_verified'=>$ok );
		}
		if ( 'playwright_connect_over_cdp' === $action ) {
			$cdp = is_array( $result['cdpProbe'] ?? null ) ? $result['cdpProbe'] : ( is_array( $result['cdp_probe'] ?? null ) ? $result['cdp_probe'] : array() );
			$ok = $executed && $window_id > 0 && ! empty( $cdp['attached'] ) && '0.1' === (string) ( $cdp['protocolVersion'] ?? $cdp['protocol_version'] ?? '' );
			return array( 'ok'=>$ok, 'reason'=>$ok ? '' : 'cdp_connection_not_proven', 'strength'=>'chrome_debugger_attach_probe', 'effect_verified'=>$ok );
		}
		if ( 'playwright_new_context' === $action ) {
			// The extension cannot create a separate Playwright/incognito BrowserContext
			// inside the user's existing profile. It may expose lane isolation, but it
			// must not certify that as a newly-created browser context.
			$isolated = ! empty( $result['isolatedLane'] ) || ! empty( $result['isolated_lane'] );
			return array( 'ok'=>$executed && $isolated, 'reason'=>$isolated ? '' : 'new_browser_context_not_created', 'strength'=>'lane_isolation_receipt', 'effect_verified'=>$executed && $isolated );
		}
		$contexts = $result['contexts'] ?? null;
		$ok = $executed && is_array( $contexts );
		return array( 'ok'=>$ok, 'reason'=>$ok ? '' : 'context_inventory_not_proven', 'strength'=>'context_inventory', 'effect_verified'=>$ok );
	}

	public static function browser_result( array $task, array $result ): array {
		if ( 'local.playwright.observe' === ( $task['action'] ?? '' ) ) {
			$expected = self::text_value( $task['arguments']['session_id'] ?? '' );
			$image = (array) ( $result['screenshot'] ?? array() );
			$valid = '' !== $expected && $expected === ( $result['session_id'] ?? '' )
				&& true === ( $result['ok'] ?? false ) && 'playwright_local' === ( $result['provider'] ?? '' )
				&& null !== self::standalone_url_parts( $result['url'] ?? null ) && is_string( $result['text'] ?? null )
				&& 1 === preg_match( '/\A[a-f0-9]{64}\z/', self::text_value( $image['sha256'] ?? '' ) )
				&& is_int( $image['bytes'] ?? null ) && $image['bytes'] > 0;
			$task_id = self::text_value( $task['task_uuid'] ?? '' );
			$stored = $valid && isset( $image['artifact_id'] ) && class_exists( 'PRSTUDIO_UC_Artifacts' )
				&& PRSTUDIO_UC_Artifacts::matches_observation( self::text_value( $image['artifact_id'] ), $task_id, self::text_value( $task['device_uuid'] ?? '' ), $image );
			return array( 'ok'=>$valid, 'verifier'=>'rpsuite_local_playwright_observation', 'effect_verified'=>null,
				'task_id'=>$task_id, 'screenshot_delivery'=>$stored ? 'wordpress_artifact' : 'local_file',
				'reason'=>$valid ? '' : 'standalone_browser_observation_mismatch' );
		}
        // S25: Local read-only inventories require typed data, not Browser screenshots.
        // All Browser actions and Local mutations retain the existing strict verifier.
        $local_inventory = array( 'skilllist'=>'skills', 'skillmatch'=>'skills', 'workflowlist'=>'workflows', 'subtasklist'=>'subtasks', 'skillget'=>'manifest', 'workflowget'=>'manifest' );
        $action = strtolower( trim( (string) ( $task['action'] ?? '' ) ) );
        $canonical_action = str_replace( array( '.', '-', '_' ), '', $action );
        if ( isset( $local_inventory[$canonical_action] ) ) {
            $key = $local_inventory[$canonical_action];
            $valid = array_key_exists( $key, $result ) && is_array( $result[$key] )
                && empty( $result['error'] ) && empty( $result['degraded'] )
                && empty( $result['blocking'] )
                && ( ! array_key_exists( 'ok', $result ) || true === self::boolean_flag( $result['ok'] ) );
            if ( str_ends_with( $action, '.get' ) ) {
                $key_id = str_starts_with( $action, 'skill.' ) ? 'skill_id' : 'workflow_id';
                $valid = $valid && !empty( $result[$key_id] ) && $result[$key_id] === ( $task['arguments'][$key_id] ?? null );
            }
            return array(
                'ok'=>$valid, 'blocking'=>false, 'verifier'=>'prstudio_uc_verifier',
                'version'=>defined( 'PRSTUDIO_UC_VERSION' ) ? PRSTUDIO_UC_VERSION : '2.0.0',
                'task_id'=>self::text_value( $task['task_uuid'] ?? '' ),
                'action'=>sanitize_key( $action ), 'step_type'=>'local_read',
                'evidence_hash'=>hash( 'sha256', PRSTUDIO_UC_Idempotency::canonical_json( $result ) ),
                'application_accepted'=>null, 'effect_verified'=>null,
                'verification_strength'=>$valid ? 'authenticated_local_inventory_receipt' : '',
                'reason'=>$valid ? '' : 'local_read_result_schema_invalid',
                'verified_gmt'=>gmdate( 'c' ),
            );
        }
        // S24: Local inventory reads have their own typed receipt. A completed
        // signed Local skill/workflow/subtask inventory is not a screenshot or
        // Browser UI operation and must not require Browser evidence flags.
        // Mutations and every Browser action retain the strict verifier below.
        $local_inventory = array( 'skill.list'=>'skills', 'workflow.list'=>'workflows', 'subtask.list'=>'subtasks' );
        $exact_action = (string) ( $task['action'] ?? '' );
        if ( isset( $local_inventory[$exact_action] ) ) {
            $key = $local_inventory[$exact_action];
            $valid = array_key_exists( $key, $result ) && is_array( $result[$key] )
                && empty( $result['error'] ) && empty( $result['degraded'] )
                && ( ! array_key_exists( 'ok', $result ) || true === self::boolean_flag( $result['ok'] ) );
            return array(
                'ok'=>$valid, 'blocking'=>false, 'verifier'=>'prstudio_uc_verifier',
                'version'=>defined( 'PRSTUDIO_UC_VERSION' ) ? PRSTUDIO_UC_VERSION : '2.0.0',
                'task_id'=>self::text_value( $task['task_uuid'] ?? '' ),
                'action'=>sanitize_key( $exact_action ), 'step_type'=>'local_read',
                'evidence_hash'=>hash( 'sha256', PRSTUDIO_UC_Idempotency::canonical_json( $result ) ),
                'application_accepted'=>null, 'effect_verified'=>null,
                'verification_strength'=>$valid ? 'authenticated_local_inventory_receipt' : '',
                'reason'=>$valid ? '' : 'local_read_result_schema_invalid',
                'verified_gmt'=>gmdate( 'c' ),
            );
        }
		$verified = true === ( $result['verified'] ?? false );
		$step_type = sanitize_key( self::text_value( $result['stepType'] ?? $result['step_type'] ?? '' ) );
		$args = is_array( $task['arguments'] ?? null ) ? $task['arguments'] : array();
		$postcondition = is_array( $args['postcondition'] ?? null ) ? $args['postcondition'] : ( is_array( $args['verify'] ?? null ) ? $args['verify'] : array() );
		$requires_application = self::requirement_flag( $postcondition, 'required' ) || self::requirement_flag( $args, 'require_application_acceptance' );
		$accepted_present = array_key_exists( 'applicationAccepted', $result ) || array_key_exists( 'application_accepted', $result );
		$accepted_value = $result['applicationAccepted'] ?? $result['application_accepted'] ?? null;
		$accepted = null; $accepted_valid = true;
		if ( $accepted_present && null !== $accepted_value ) { $accepted = self::boolean_flag( $accepted_value ); $accepted_valid = null !== $accepted; }
		$reason = $verified ? '' : 'browser_result_missing_verified_evidence';
		$action = sanitize_key( self::text_value( $task['action'] ?? '' ) );
		$strength = sanitize_key( self::text_value( $result['verificationStrength'] ?? $result['verification_strength'] ?? '' ) );
		$effect_verified = self::first_boolean( $result, array( 'effectVerified','effect_verified','applicationEffectVerified','application_effect_verified','postconditionVerified','postcondition_verified' ) );
		$studio_operation = self::text_value( $args['operation'] ?? '' );
		if ( 'local_studio_run' === $action && PRSTUDIO_UC_Command_Compiler::is_browser_studio_page_operation( $studio_operation ) ) {
			$tab_id = (int) ( $result['tabId'] ?? 0 );
			$expected_tab = (int) ( $args['tab_id'] ?? 0 );
			$body = is_array( $result['result'] ?? null ) ? $result['result'] : array();
			$has_evidence = match ( $studio_operation ) {
				'page_health' => is_numeric( $body['score'] ?? null ),
				'debug_capture' => is_array( $body['network'] ?? null ) && is_array( $body['console'] ?? null )
					&& ( ( $args['payload']['reload'] ?? false ) === ( $body['reloaded'] ?? null ) ),
				'inspect_element' => is_array( $result['elements'] ?? null ),
				'responsive_matrix' => count( (array) ( $result['results'] ?? array() ) ) === 3
					&& count( array_filter( $result['results'], static fn( $row ) => is_array( $row['snapshot'] ?? null ) ) ) === 3,
				'site_scan' => ! empty( $result['origin'] ) && ! empty( $result['results'][0]['health'] ),
			};
			$verified = $verified && true === ( $result['ok'] ?? false ) && 'local_studio' === $step_type
				&& $tab_id > 0 && ( ! $expected_tab || $expected_tab === $tab_id ) && $has_evidence;
			$reason = $verified ? '' : 'browser_studio_observation_mismatch';
			$strength = $verified ? 'studio_owned_tab_observation' : '';
		}

        // R83: responsive_matrix produces verified viewport receipts, not a
        // top-level effectVerified. Fail closed unless every requested viewport
        // has explicit matching CDP and screenshot storage evidence, and the
        // original viewport has been restored.
        if ( 'playwright_responsive_matrix' === $action && null === $effect_verified ) {
            $rows = $result['results'] ?? null;
            $expected = isset( $result['count'] ) ? (int) $result['count'] : 0;
            $row_count = is_array( $rows ) ? count( $rows ) : 0;
            $restored = true === self::boolean_flag( $result['viewportRestored'] ?? null );
            $all_match = $restored && $expected > 0 && $expected <= 12 && $row_count === $expected && array_is_list( $rows );
            if ( $all_match ) {
                foreach ( $rows as $row ) {
                    if ( ! is_array( $row ) ) { $all_match = false; break; }
                    $w = (int) ( $row['width'] ?? 0 );
                    $h = (int) ( $row['height'] ?? 0 );
                    $screenshot = is_array( $row['screenshot'] ?? null ) ? $row['screenshot'] : array();
                    $viewport = is_array( $row['viewport'] ?? null ) ? $row['viewport'] : array();
                    $artifact = is_array( $row['artifact'] ?? null ) ? $row['artifact'] : array();
                    $hash = (string) ( $artifact['sha256'] ?? '' );
                    if ( $w < 240 || $h < 240 || $w > 7680 || $h > 4320 ||
                         true !== self::boolean_flag( $row['effectVerified'] ?? null ) ||
                         true !== self::boolean_flag( $viewport['matched'] ?? null ) ||
                         true !== self::boolean_flag( $screenshot['exact'] ?? null ) ||
                         false !== self::boolean_flag( $screenshot['degraded'] ?? null ) ||
                         empty( $artifact['artifact_id'] ) ||
                         ! preg_match( '/^[a-f0-9]{64}$/i', $hash ) ||
                         (int) ( $artifact['width'] ?? 0 ) !== $w ||
                         (int) ( $artifact['height'] ?? 0 ) !== $h ) {
                        $all_match = false; break;
                    }
                }
            }
            $effect_verified = $all_match;
            if ( $all_match ) { $strength = 'responsive_viewport_cdp_artifact_readback'; }
        }

		$connection = self::connection_contract_verdict( $action, $result );
		if ( is_array( $connection ) ) {
			$verified = ! empty( $connection['ok'] );
			$reason = (string) $connection['reason'];
			$strength = (string) $connection['strength'];
			$effect_verified = (bool) $connection['effect_verified'];
		}

		if ( $verified && false === $effect_verified ) { $verified = false; $reason = 'browser_effect_rejected_or_unverified'; }
		$weak_strength = in_array( $strength, array( 'transport_or_ui_dispatch','transport_only','dispatch_only','ui_dispatch' ), true );
		if ( $verified && $weak_strength && self::mutating_browser_action( $action, $step_type ) && true !== $effect_verified && true !== $accepted ) {
			$verified = false; $reason = 'browser_effect_not_verified';
		}

		$observation = is_array( $result['observation'] ?? null ) ? $result['observation'] : array();
		$payload = is_array( $observation['data'] ?? null ) ? $observation['data'] : $result;
		if ( $verified && str_starts_with( $action, 'search_console_' ) ) {
			$property = is_array( $payload['propertySelection'] ?? null ) ? $payload['propertySelection'] : array();
			$property_ok = ! array_key_exists( 'verified', $property ) || ! empty( $property['verified'] );
			if ( 'search_console_search_analytics' === $action ) {
				$metrics = is_array( $payload['structuredMetrics'] ?? null ) ? $payload['structuredMetrics'] : array();
				$integrity = is_array( $metrics['dimension_integrity'] ?? null ) ? $metrics['dimension_integrity'] : array();
				$verified = $property_ok && ! empty( $metrics['verified'] ) && 'verified' === (string) ( $integrity['status'] ?? '' ) && empty( $metrics['missing_dimensions'] );
				if ( ! $verified ) { $reason = 'gsc_search_analytics_data_not_verified'; }
			} elseif ( 'search_console_sitemaps' === $action ) {
				$url = strtolower( self::text_value( $payload['url'] ?? '' ) ); $title = strtolower( self::text_value( $payload['title'] ?? '' ) );
				$text = strtolower( substr( self::text_value( $payload['text'] ?? '' ), 0, 12000 ) );
				$surface_ok = str_contains( $url, '/search-console/sitemaps' ) && ( str_contains( $title, 'sitemap' ) || str_contains( $text, 'sitemap' ) );
				$verified = $property_ok && $surface_ok && 'sitemaps' === (string) ( $payload['mode'] ?? '' );
				if ( ! $verified ) { $reason = 'gsc_sitemaps_surface_not_verified'; }
			} elseif ( 'search_console_url_inspection' === $action ) {
				$inspection = is_array( $payload['structuredInspection'] ?? null ) ? $payload['structuredInspection'] : ( is_array( $payload['inspection'] ?? null ) ? $payload['inspection'] : array() );
				$verified = $property_ok && ! empty( $inspection['data_verified'] ) && ! empty( $inspection['verified_fields'] );
				if ( ! $verified ) { $reason = 'gsc_url_inspection_data_not_verified'; }
				if ( $verified && self::boolean_flag( $args['request_indexing'] ?? false ) ) {
					$indexing = is_array( $payload['indexingRequest'] ?? null ) ? $payload['indexingRequest'] : array();
					$verified = ! empty( $indexing['verified'] ); if ( ! $verified ) { $reason = 'gsc_indexing_confirmation_not_verified'; }
				}
			} elseif ( 'search_console_request_indexing' === $action ) {
				$inspection = is_array( $payload['structuredInspection'] ?? null ) ? $payload['structuredInspection'] : array();
				$indexing = is_array( $payload['indexingRequest'] ?? null ) ? $payload['indexingRequest'] : array();
				$verified = $property_ok && ! empty( $inspection['data_verified'] ) && ! empty( $indexing['verified'] );
				if ( ! $verified ) { $reason = 'gsc_indexing_confirmation_not_verified'; }
			}
		}

		if ( $verified && ! $accepted_valid ) { $verified = false; $reason = 'browser_application_acceptance_invalid'; }
		if ( $verified && false === $accepted ) { $verified = false; $reason = 'browser_application_state_rejected'; }
		if ( $verified && $requires_application && true !== $accepted ) { $verified = false; $reason = 'browser_application_acceptance_not_observed'; }
		return array(
			'ok'=>$verified, 'blocking'=>false, 'verifier'=>'prstudio_uc_verifier',
			'version'=>defined( 'PRSTUDIO_UC_VERSION' ) ? PRSTUDIO_UC_VERSION : '2.0.0',
			'task_id'=>self::text_value( $task['task_uuid'] ?? '' ), 'action'=>$action, 'step_type'=>$step_type,
			'evidence_hash'=>hash( 'sha256', PRSTUDIO_UC_Idempotency::canonical_json( $result ) ),
			'application_accepted'=>$accepted, 'effect_verified'=>$effect_verified, 'verification_strength'=>$strength,
			'reason'=>$reason, 'verified_gmt'=>gmdate( 'c' ),
		);
	}

	public static function control_receipt( string $route, string $action, array $outcome, $result ): array {
		$executed = ! empty( $outcome['executed'] ); $verified = ! empty( $outcome['verified'] ); $ok = $executed && $verified;
		$pending = class_exists( 'PRSTUDIO_UC_Browser_Protocol' ) && PRSTUDIO_UC_Browser_Protocol::pending_result( $result );
        $reason = $pending ? 'browser_task_pending' : ( ! $executed ? 'execution_not_observed' : ( ! $verified ? 'executed_effect_unverified' : '' ) );
		return array(
			'ok'=>$ok, 'pending'=>$pending, 'executed'=>$executed, 'verified'=>$verified, 'degraded'=>$executed && ! $verified, 'blocking'=>false,
			'route'=>'/' . trim( $route, '/' ), 'action'=>sanitize_key( $action ),
			'outcome_hash'=>hash( 'sha256', PRSTUDIO_UC_Idempotency::canonical_json( $outcome ) ),
			'evidence_hash'=>hash( 'sha256', PRSTUDIO_UC_Idempotency::canonical_json( $result ) ), 'reason'=>$reason,
		);
	}
}
