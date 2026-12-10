<?php

if ( ! defined( 'ABSPATH' ) ) { exit; }

if(!class_exists('PRSTUDIO_UC_Execution_Guard'))require_once __DIR__.'/class-prstudio-uc-execution-guard.php';
if(!class_exists('PRSTUDIO_UC_Idempotency'))require_once __DIR__.'/class-prstudio-uc-idempotency.php';
if(!class_exists('PRSTUDIO_UC_Request_Guard'))require_once __DIR__.'/class-prstudio-uc-request-guard.php';
final class PRSTUDIO_UC_Bridge {
	private static array $registered = array();

	public static function register(): void {
		if ( ! defined( 'WPAIB_DIR' ) ) { return; }
		$catalog_path = trailingslashit( WPAIB_DIR ) . 'connector/action-catalog.json';
		$catalog = is_readable( $catalog_path ) ? json_decode( (string) file_get_contents( $catalog_path ), true ) : null;
		if ( ! is_array( $catalog ) || ! is_array( $catalog['actions'] ?? null ) ) { return; }
		foreach ( $catalog['actions'] as $meta ) {
			if ( ! is_array( $meta ) || '/frontend-manage' !== (string) ( $meta['route'] ?? '' ) ) { continue; }
			$action = sanitize_key( (string) ( $meta['action'] ?? '' ) );
			if ( ! self::is_browser_action( $action ) ) { continue; }
			$hook = sanitize_key( (string) ( $meta['adapter_hook'] ?? '' ) );
			if ( '' === $hook ) { $hook = 'rpconnector_admin_execute_frontend_manage_' . $action; }
			if ( isset( self::$registered[ $hook ] ) ) { continue; }
			add_filter( $hook, array( __CLASS__, 'dispatch' ), 5, 3 );
			self::$registered[ $hook ] = true;
		}
		if ( class_exists( 'PRSTUDIO_UC_Contract' ) ) {
			foreach ( PRSTUDIO_UC_Contract::browser_overlay_actions() as $meta ) {
				$action = sanitize_key( (string) ( $meta['action'] ?? '' ) );
				if ( ! self::is_browser_action( $action ) ) { continue; }
				$hook = sanitize_key( (string) ( $meta['adapter_hook'] ?? '' ) );
				if ( '' === $hook ) { $hook = 'rpconnector_admin_execute_frontend_manage_' . $action; }
				if ( isset( self::$registered[ $hook ] ) ) { continue; }
				add_filter( $hook, array( __CLASS__, 'dispatch' ), 5, 3 );
				self::$registered[ $hook ] = true;
			}
		}
	}

	private static function canonical_browser_action( string $action ): string {
		$action = sanitize_key( $action );
		if ( 'puppeteer_screenshot' === $action || 'puppeteer_page_screenshot' === $action ) { return 'playwright_screenshot_page'; }
		if ( 'puppeteer_screenshot_element' === $action ) { return 'playwright_screenshot_element'; }
		if ( 'puppeteer_new_page' === $action ) { return 'playwright_new_page'; }
		return str_starts_with( $action, 'puppeteer_' ) ? 'playwright_' . substr( $action, 10 ) : $action;
	}

	private static function is_browser_action( string $action ): bool {
		$action = self::canonical_browser_action( $action );
		if ( str_starts_with( $action, 'search_console_' ) ) { return true; }
		if ('playwright_select_text'===$action)return true;
		if ('local_studio_run'===$action)return true;
		if ( 'browserking_agent_prompt' === $action || 'prstudio_command' === $action || 'playwright_baseline_audit' === $action || 'playwright_responsive_matrix' === $action ) { return true; }
		if ( ! class_exists( 'PRSTUDIO_UC_Contract' ) ) { return str_starts_with( $action, 'playwright_' ); }
		$meta = PRSTUDIO_UC_Contract::by_action( '/frontend-manage', $action );
		return is_array( $meta ) && 'browser_agent' === (string) ( $meta['executor'] ?? '' );
	}

	private static function default_sync_wait_seconds( string $action, array $arguments = array() ): int {
		// Browser tasks are always asynchronous at the PHP boundary. Keeping the
		// request open can starve the very worker needed by the Browser Agent to
		// claim/complete the task (especially on single-worker/small PHP-FPM pools).
		// Legacy callers may still send sync_wait_seconds; it is intentionally ignored.
		return 0;
	}

	public static function dispatch( $current, array $arguments, array $meta ) {
		if ( null !== $current ) { return $current; }
		if(class_exists('PRSTUDIO_UC_Execution_Guard')&&PRSTUDIO_UC_Execution_Guard::simulation($arguments))return array('status'=>'preflight','simulation'=>true,'executed'=>false,'mutated'=>false,'verified'=>false,'action'=>$meta['action']??'','arguments'=>$arguments);
		$arguments = self::normalize_arguments( $arguments );
		$correlation_id = sanitize_text_field( (string) ( $arguments['_prstudio_correlation_id'] ?? $arguments['correlation_id'] ?? '' ) );
		$correlation_id = preg_match( '/^corr_[a-f0-9]{32}$/', $correlation_id ) ? $correlation_id : '';
		unset( $arguments['_prstudio_correlation_id'] );
		if ( '' !== $correlation_id ) { $arguments['correlation_id'] = $correlation_id; }
        if(PRSTUDIO_UC_Execution_Guard::simulation($arguments))return array('ok'=>true,'status'=>'preflight','simulation'=>true,'executed'=>false,'mutated'=>false,'verified'=>false,'plan'=>array('action'=>$meta['action']??$arguments['action']??'','arguments'=>$arguments),'job_id'=>'','task_id'=>'');
		$requested_action = sanitize_key( (string) ( $meta['action'] ?? $arguments['action'] ?? '' ) );
		$action = self::canonical_browser_action( $requested_action );
		if ( $requested_action !== $action ) { $arguments['_prstudio_action_alias'] = $requested_action; }
		$target = sanitize_key( (string) ( $arguments['browser_target'] ?? $arguments['target'] ?? '' ) );
		if ( '' === $target ) {
			$dispatchable = method_exists( 'PRSTUDIO_UC_Store', 'dispatchable_browser_devices' ) ? PRSTUDIO_UC_Store::dispatchable_browser_devices() : PRSTUDIO_UC_Store::dispatchable_devices();
			$target = $dispatchable ? 'live' : 'lab';
		}
		if ( in_array( $target, array( 'lab', 'local', 'playwright' ), true ) ) { return null; }
		if ( ! in_array( $target, array( 'live', 'personal_chrome', 'chrome_extension', 'chrome', 'real_chrome', 'personal_edge', 'edge', 'real_edge', 'existing_tab', 'my_browser' ), true ) ) { return null; }
		if ( ! self::is_browser_action( $action ) ) { return null; }

		if ( 'playwright_status' === $action && ! empty( $arguments['task_id'] ) ) {
			$task_id = sanitize_text_field( (string) $arguments['task_id'] );
			// Status is a snapshot, never a long-poll. Clients poll with short requests.
			$task = PRSTUDIO_UC_Store::get_task( $task_id );
			if ( ! is_array( $task ) ) { return new WP_Error( 'prstudio_uc_task_missing', 'Task browser non trovato.', array( 'status'=>404 ) ); }
			$response = self::task_response( $task );
			if ( empty( $task['job_uuid'] ) && PRSTUDIO_UC_State_Machine::is_terminal( (string) ( $task['status'] ?? '' ) ) && method_exists( 'PRSTUDIO_UC_Store', 'consume_terminal_standalone_task' ) ) {
				PRSTUDIO_UC_Store::consume_terminal_standalone_task( $task_id );
			}
			return $response;
		}

		if ( 'playwright_status' === $action ) {
			$all_devices = method_exists( 'PRSTUDIO_UC_Store', 'browser_devices' ) ? PRSTUDIO_UC_Store::browser_devices() : PRSTUDIO_UC_Store::list_devices();
			$include_history = ! empty( $arguments['include_history'] );
			$visible_devices = $include_history ? $all_devices : array_values( array_filter( $all_devices, static fn( $device ) => 'active' === (string) ( $device['status'] ?? '' ) ) );
			$device_filter = sanitize_key( (string) ( $arguments['device_status'] ?? '' ) );
			if ( '' !== $device_filter ) {
				$visible_devices = array_values( array_filter( $visible_devices, static fn( $device ) => $device_filter === (string) ( $device['status'] ?? '' ) || $device_filter === (string) ( $device['connection_status'] ?? '' ) ) );
			}
			$device_id_filter = sanitize_text_field( (string) ( $arguments['device_id'] ?? '' ) );
			if ( '' !== $device_id_filter ) {
				$visible_devices = array_values( array_filter( $visible_devices, static fn( $device ) => $device_id_filter === (string) ( $device['device_uuid'] ?? '' ) ) );
			}
			$matched = count( $visible_devices );
			$limit = max( 1, min( 100, (int) ( $arguments['limit'] ?? 10 ) ) );
			$offset = max( 0, (int) ( $arguments['offset'] ?? 0 ) );
			$page = array();
			$devices = array();
			$bytes_left = 48 * 1024;
			foreach ( array_slice( $visible_devices, $offset, $limit ) as $device ) {
				$public = PRSTUDIO_UC_Store::public_device( $device );
				$encoded = wp_json_encode( $public );
				$size = is_string($encoded) ? strlen( $encoded ) + 1 : PHP_INT_MAX;
				if ( $size > $bytes_left && $devices ) { break; }
				if ( $size > $bytes_left ) {
					$public = array_intersect_key($public, array_flip(array('device_uuid','status','online','connection_status','last_seen_age_seconds')));
					$public['details_omitted'] = true;
					$size = strlen((string)wp_json_encode($public)) + 1;
				}
				$bytes_left -= $size;
				$page[] = $public;
				$devices[] = $public;
			}
			$dispatchable = ! empty( array_filter( $all_devices, static fn( $device ) => 'active' === (string) ( $device['status'] ?? '' ) ) );
			$transport_online = ! empty( array_filter( $all_devices, static fn( $device ) => ! empty( $device['online'] ) ) );
			return array(
				'ok'=>$dispatchable,
				'status'=>$transport_online ? 'ready' : ( $dispatchable ? 'sleeping' : 'offline' ),
				'terminal'=>true,
				'available'=>$dispatchable,
				'transport_online'=>$transport_online,
				'provider'=>'prstudio_chrome_extension',
				'target'=>'live',
				'devices'=>$devices,
				'page'=>array(
					'returned'=>count( $devices ), 'matched'=>$matched, 'limit'=>$limit, 'offset'=>$offset,
					'has_more'=>( $offset + count( $devices ) ) < $matched,
					'next_offset'=>( $offset + count( $devices ) ) < $matched ? $offset + count( $devices ) : null,
					'filters'=>array( 'device_status'=>$device_filter, 'device_id'=>$device_id_filter ),
					'note'=>'Use next_offset or filters to read the other devices.',
				),
				'device_history'=>array(
					'total'=>count( $all_devices ),
					'active'=>count( array_filter( $all_devices, static fn( $row ) => 'active' === (string) ( $row['status'] ?? '' ) ) ),
					'online'=>count( array_filter( $all_devices, static fn( $row ) => 'online' === (string) ( $row['connection_status'] ?? '' ) ) ),
					'offline'=>count( array_filter( $all_devices, static fn( $row ) => 'offline' === (string) ( $row['connection_status'] ?? '' ) ) ),
					'stale'=>count( array_filter( $all_devices, static fn( $row ) => 'stale' === (string) ( $row['connection_status'] ?? '' ) ) ),
					'revoked'=>count( array_filter( $all_devices, static fn( $row ) => 'revoked' === (string) ( $row['status'] ?? '' ) ) ),
				),
				'ocr'=>PRSTUDIO_UC_OCR::status(),
				'extension_local_studio'=>class_exists( 'PRSTUDIO_UC_REST' ) ? PRSTUDIO_UC_REST::browser_extension_summary( $include_history, $page ) : array( 'aware'=>false ),
				'integration_chain'=>class_exists( 'PRSTUDIO_UC_REST' ) ? PRSTUDIO_UC_REST::integration_capabilities() : array(),
				'screenshot_storage'=>class_exists( 'PRSTUDIO_UC_Artifacts' ) ? PRSTUDIO_UC_Artifacts::status() : array( 'ok'=>false ),
				'_control_outcome'=>array( 'status'=>$dispatchable ? 'verified' : 'technical_error', 'executed'=>true, 'mutated'=>false, 'verified'=>$dispatchable, 'degraded'=>false, 'blocking'=>false ),
				'error'=>$dispatchable ? array() : array( 'code'=>'prstudio_browser_agent_unavailable', 'message'=>'Nessun Browser Agent associato e attivo.', 'retryable'=>true ),
			);
		}

        $is_write=!(bool)($meta['read_only']??$arguments['_mcp_operation_context']['read_only']??false);
        $identity_arguments=$arguments;
        if($is_write){$guard=PRSTUDIO_UC_Execution_Guard::assert_write($arguments);if(is_wp_error($guard))return $guard;$prior=PRSTUDIO_UC_Request_Guard::lookup('/frontend-manage',$action,$identity_arguments);if(is_wp_error($prior)||is_array($prior))return $prior;}
		$job_uuid = sanitize_text_field( (string) ( $arguments['_prstudio_job_uuid'] ?? $arguments['job_id'] ?? '' ) );
		$browser_family = sanitize_key( (string) ( $arguments['browser_family'] ?? $arguments['browser'] ?? '' ) );
		if ( in_array( $target, array( 'personal_chrome','chrome','real_chrome','chrome_extension' ), true ) ) { $browser_family = 'chrome'; }
		if ( in_array( $target, array( 'personal_edge','edge','real_edge' ), true ) ) { $browser_family = 'edge'; }
		$requires_real_browser = 'local_studio_run' === $action || in_array( $browser_family, array( 'chrome','edge' ), true ) || in_array( $target, array( 'existing_tab','my_browser','personal_chrome','personal_edge','real_chrome','real_edge','chrome','edge' ), true );
		$requested_device_hint = ! empty( $arguments['device_id'] ) ? sanitize_text_field( (string) $arguments['device_id'] ) : '';
		unset( $arguments['browser_target'], $arguments['target'], $arguments['_prstudio_job_uuid'], $arguments['job_id'] );
		$dispatchable_devices = method_exists( 'PRSTUDIO_UC_Store', 'dispatchable_browser_devices' ) ? PRSTUDIO_UC_Store::dispatchable_browser_devices() : PRSTUDIO_UC_Store::dispatchable_devices();
		if ( '' !== $requested_device_hint ) {
			$dispatchable_devices = array_values( array_filter( $dispatchable_devices, static fn( $device ) => $requested_device_hint === (string) ( $device['device_uuid'] ?? '' ) || ( preg_match( '/\A[0-9]+\z/', $requested_device_hint ) && (int) $requested_device_hint === (int) ( $device['id'] ?? 0 ) ) ) );
		}
		if ( '' !== $browser_family ) {
			$dispatchable_devices = array_values( array_filter( $dispatchable_devices, static function( $device ) use ( $browser_family ): bool {
				$caps = is_array( $device['capabilities'] ?? null ) ? (array) $device['capabilities'] : array();
				return $browser_family === sanitize_key( (string) ( $caps['browserFamily'] ?? $caps['browser_family'] ?? '' ) );
			} ) );
		}
		$online_devices = array_values( array_filter( $dispatchable_devices, static fn( $device ) => ! empty( $device['online'] ) ) );
		if ( '' !== $requested_device_hint && ! $dispatchable_devices ) {
			return new WP_Error( 'prstudio_browser_device_unavailable', 'Il device richiesto non è un Browser Executor attivo compatibile con il browser richiesto.', array( 'status'=>409, 'retryable'=>false ) );
		}
		// Prefer a live executor when one exists. An offline paired executor is still
		// a deterministic identity that can be woken through its delegated Local Agent.
		$preferred_devices = $online_devices ?: $dispatchable_devices;
		if ( $requires_real_browser && '' === $requested_device_hint && 1 < count( $preferred_devices ) ) {
			return new WP_Error( 'prstudio_browser_executor_ambiguous', 'Più Browser Executor soddisfano la richiesta: specificare device_id/profilo in modo deterministico.', array( 'status'=>409, 'retryable'=>false, 'devices'=>PRSTUDIO_UC_Store::public_devices( $preferred_devices ) ) );
		}
		$selected_device = $preferred_devices ? (array) $preferred_devices[0] : null;
		// "my browser" / "existing tab" is family-neutral, but the family may be
		// derived only from one concrete executor identity (online or paired/offline).
		if ( $requires_real_browser && '' === $browser_family && is_array( $selected_device ) ) {
			$caps = is_array( $selected_device['capabilities'] ?? null ) ? (array) $selected_device['capabilities'] : array();
			$browser_family = sanitize_key( (string) ( $caps['browserFamily'] ?? $caps['browser_family'] ?? '' ) );
		}
        $selected_online = is_array( $selected_device ) && ! empty( $selected_device['online'] );
        // A unique already-online extension can execute family-neutral page
        // diagnostics even when older pairing metadata lacks browserFamily.
        // A family remains mandatory if we must wake/launch a browser.
		if ( $requires_real_browser && '' === $browser_family && ! $selected_online ) {
			return new WP_Error( 'prstudio_browser_family_required', 'Per avviare un browser reale senza un executor univoco è necessario specificare chrome oppure edge.', array( 'status'=>409, 'retryable'=>false ) );
		}
		if ( $requires_real_browser ) {
            if ( '' !== $browser_family ) $arguments['browser_family'] = $browser_family;
            $arguments['real_browser_required'] = true;
        }
		$wake = null;
		if ( $requires_real_browser && ! $selected_online ) {
			$wake_args = array( 'browser_family'=>$browser_family, 'timeout'=>20, '_prstudio_idempotency_key'=>hash( 'sha256', 'browser-wake:' . $browser_family . ':' . $job_uuid . ':' . (string) ( $arguments['_prstudio_idempotency_key'] ?? '' ) ) );
			if ( is_array( $selected_device ) ) {
				$caps = is_array( $selected_device['capabilities'] ?? null ) ? (array) $selected_device['capabilities'] : array();
				$delegated_parent = sanitize_text_field( (string) ( $caps['delegatedByLocalAgent'] ?? $caps['delegated_by_local_agent'] ?? '' ) );
				if ( '' !== $delegated_parent ) { $wake_args['local_agent_device_id'] = $delegated_parent; }
			}
			$wake = self::dispatch_local( 'playwright.ensure_real_browser', $wake_args );
			// If the requested real browser cannot be woken, do not enqueue work that
			// is already known to be stranded. Fail closed at the control plane.
			if ( is_wp_error( $wake ) ) { return $wake; }
			if ( is_array( $wake ) && ! empty( $wake['task_id'] ) ) { $arguments['_rpsuite_browser_wake_task_id'] = (string) $wake['task_id']; }
		}
		if ( ! $dispatchable_devices && ! $requires_real_browser ) {
			return new WP_Error( 'prstudio_browser_agent_unavailable', 'Nessun Browser Agent associato e attivo.', array( 'status'=>503, 'retryable'=>true, 'devices'=>PRSTUDIO_UC_Store::public_devices( PRSTUDIO_UC_Store::list_devices() ) ) );
		}
		$device_id = is_array( $selected_device ) ? (string) ( $selected_device['device_uuid'] ?? '' ) : null;
		if ( '' === (string) $device_id ) { $device_id = null; }
		unset( $arguments['device_id'] );
		// Never block the PHP request waiting for a Browser Agent. A blocking wait can
		// consume the last PHP worker and prevent /tasks/next or the completion callback
		// from being served, producing an apparent Playwright freeze.
		unset( $arguments['sync_wait_seconds'] );
		$task = PRSTUDIO_UC_Job_Engine::create_browser_task( $action, $arguments, $device_id, $job_uuid );
        if(empty($task['task_uuid']))return new WP_Error((string)($task['error']['code']??'browser_task_create_failed'),(string)($task['error']['message']??'Browser task was not persisted.'),array('status'=>409,'executed'=>false,'mutated'=>false,'original_task_id'=>$task['original_task_id']??''));
        $response=self::task_response($task);
        if($is_write)PRSTUDIO_UC_Request_Guard::remember('/frontend-manage',$action,$identity_arguments,$response);
        return $response;
	}

    private static function normalize_local_browser_reference(string $action, array $arguments) {
        if (!str_starts_with($action,'local.playwright.')) return $arguments;
        $reference=$arguments['local_browser_ref']??null;
        $session=$arguments['session_id']??null;
        if ($action==='local.playwright.launch') {
            if ($reference!==null || $session!==null) return new WP_Error('prstudio_local_browser_launch_reference_invalid','Launch creates a new isolated context; do not supply a previous reference.',array('status'=>400,'executed'=>false,'mutated'=>false));
            return $arguments;
        }
        foreach(array($reference,$session) as $value) {
            if ($value!==null && (!is_string($value)||!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D',$value))) {
                return new WP_Error('prstudio_local_browser_reference_invalid','Use the exact local_browser_ref from a verified launch, not a redacted session_id.',array('status'=>400,'executed'=>false,'mutated'=>false));
            }
        }
        if ($reference!==null && $session!==null && !hash_equals($reference,$session)) return new WP_Error('prstudio_local_browser_reference_conflict','The two browser references differ.',array('status'=>400,'executed'=>false,'mutated'=>false));
        if ($reference===null && $session===null) return new WP_Error('prstudio_local_browser_reference_required','Provide local_browser_ref from the verified launch result.',array('status'=>400,'executed'=>false,'mutated'=>false));
        $arguments['session_id']=$reference??$session;
        unset($arguments['local_browser_ref']);
        return $arguments;
    }

	public static function dispatch_local( string $action, array $arguments = array() ) {
        $normalized=self::normalize_local_browser_reference(strtolower(trim($action)),$arguments);
        if (is_wp_error($normalized)) return $normalized;
        $arguments=$normalized;
        if(PRSTUDIO_UC_Execution_Guard::simulation($arguments))return array('ok'=>true,'status'=>'preflight','simulation'=>true,'executed'=>false,'mutated'=>false,'verified'=>false,'plan'=>array('action'=>$action,'arguments'=>$arguments),'task_id'=>'');
        if(!class_exists('PRSTUDIO_UC_Command_Compiler'))require_once __DIR__.'/class-prstudio-uc-command-compiler.php';
        $contract=PRSTUDIO_UC_Command_Compiler::compile(array('operation'=>$action));
        $registry_reads=array('skill.list','skill.get','skill.match','workflow.list','workflow.get','subtask.list','desktop.observe','desktop.windows.list','desktop.monitors.list','desktop.uia.tree','desktop.uia.find','desktop.clipboard.get');
        $registry_reads[] = 'local.playwright.observe';
        $read_only=in_array(strtolower(trim($action)),$registry_reads,true)||(!empty($contract['compiled'])&&true===($contract['read_only']??false));
        if(!$read_only){$guard=PRSTUDIO_UC_Execution_Guard::assert_write($arguments);if(is_wp_error($guard))return $guard;}
        if(!empty($arguments['_prstudio_idempotency_key'])&&empty($arguments['idempotency_key']))$arguments['idempotency_key']=(string)$arguments['_prstudio_idempotency_key'];
        if(!$read_only){$receipt=PRSTUDIO_UC_Request_Guard::lookup('/local-agent',$action,$arguments);if(null!==$receipt)return $receipt;}

		$action = implode( '.', array_filter( array_map( 'sanitize_key', explode( '.', strtolower( trim( $action ) ) ) ), static fn( $part ) => '' !== $part ) );
        if ( str_starts_with( $action, 'local.playwright.' ) ) {
            if ( ! in_array( $action, array( 'local.playwright.launch', 'local.playwright.navigate', 'local.playwright.observe', 'local.playwright.click', 'local.playwright.fill', 'local.playwright.press', 'local.playwright.close' ), true ) ) {
                return new WP_Error( 'prstudio_local_playwright_action_invalid', 'Unknown Local Playwright action.', array( 'status'=>400 ) );
            }
            if ( ! preg_match( '/^[a-f0-9]{64}$/D', (string) ( $arguments['_prstudio_owner_hash'] ?? '' ) ) ) {
                return new WP_Error( 'prstudio_local_playwright_owner_required', 'An authenticated browser session owner is required.', array( 'status'=>403 ) );
            }
        }
        // Legacy desktop write aliases bypass observed window/element binding.
        // Reject these even for previously paired operators. desktop.bound is
        // the sole state-changing desktop dispatch path.
        if ( in_array($action,array(
            'desktop.window.focus','desktop.window.move_resize','desktop.mouse',
            'desktop.drag','desktop.hotkey','desktop.type','desktop.clipboard.set',
            'desktop.uia.invoke','desktop.uia.set_value','desktop.uia.select',
            'desktop.uia.scroll'),true) ) {
            return new WP_Error('prstudio_local_desktop_unbound_denied',
                'Use desktop.bound with an observed window fingerprint.',array('status'=>403));
        }
		// Session 20: permit the exact, audited Local registry/workflow opcodes.
		// No arbitrary 'skill.*' or 'workflow.*' suffix is accepted.
		$allowed_registry = array( 'skill.list', 'skill.get', 'skill.match', 'skill.register', 'skill.delete',
			'workflow.list', 'workflow.get', 'workflow.register', 'workflow.delete', 'workflow.plan', 'workflow.execute', 'workflow.resume', 'subtask.list' );
		$allowed_nonlocal = array( 'shell.exec','shell.start','process.spawn','process.stdin','process.stdout','process.stderr','process.wait','process.status','process.list','process.kill','session.list','session.attach','session.close','desktop.bound','desktop.observe','desktop.windows.list','desktop.monitors.list','desktop.window.focus','desktop.window.move_resize','desktop.mouse','desktop.drag','desktop.hotkey','desktop.type','desktop.clipboard.get','desktop.clipboard.set','desktop.uia.tree','desktop.uia.find','desktop.uia.invoke','desktop.uia.set_value','desktop.uia.select','desktop.uia.scroll','desktop.screenshot','desktop.record','playwright.launch','playwright.ensure_real_browser','playwright.connect_cdp','playwright.close' );
		if ( '' === $action || ( ! str_starts_with( $action, 'local.' ) && ! in_array( $action, $allowed_nonlocal, true ) && ! in_array( $action, $allowed_registry, true ) ) ) {
			return new WP_Error( 'prstudio_local_action_invalid', 'Local Agent action is not allowed by the local dispatch bridge.', array( 'status'=>400, 'action'=>$action ) );
		}
		$agents = method_exists( 'PRSTUDIO_UC_Store', 'dispatchable_local_agents' ) ? PRSTUDIO_UC_Store::dispatchable_local_agents() : array();
		$requested = sanitize_text_field( (string) ( $arguments['device_id'] ?? $arguments['local_agent_device_id'] ?? '' ) );
		$guard_arguments = $arguments;
		unset( $arguments['device_id'], $arguments['local_agent_device_id'], $arguments['sync_wait_seconds'] );
		$device_id = self::select_local_agent( $agents, $requested );
		if ( is_wp_error( $device_id ) ) { return $device_id; }
		$owner=(string)($arguments['_prstudio_owner_hash']??$arguments['_mcp_owner_hash']??$arguments['_client_id']??'server');
        $idempotency=PRSTUDIO_UC_Idempotency::storage_key('local:'.$owner.':'.$action.':'.$device_id,PRSTUDIO_UC_Idempotency::explicit_key($arguments));
        $plan_hash=PRSTUDIO_UC_Idempotency::plan_hash($action,$arguments);
        unset($arguments['_prstudio_idempotency_key']);
        $task = PRSTUDIO_UC_Store::create_task( $action, $arguments, $device_id, $idempotency, $plan_hash );
		if ( ! is_array( $task ) || ! empty( $task['error'] ) || empty( $task['task_uuid'] ) ) {
			return new WP_Error( 'prstudio_local_task_create_failed', 'Impossibile creare il task per RP Local Agent.', array( 'status'=>500, 'task'=>$task ) );
		}
        $response=self::local_task_response($task);
        if(!$read_only)PRSTUDIO_UC_Request_Guard::remember('/local-agent',$action,$guard_arguments,$response);
        return $response;
	}

	private static function select_local_agent( array $agents, string $requested ) {
		if ( '' !== $requested ) {
			foreach ( $agents as $agent ) {
				if ( hash_equals( (string) ( $agent['device_uuid'] ?? '' ), $requested ) ) { return $requested; }
			}
			return new WP_Error( 'prstudio_local_agent_device_unavailable', 'Il RP Local Agent richiesto non è associato o attivo.', array( 'status'=>409, 'retryable'=>true ) );
		}
		if ( count( $agents ) === 1 ) { return (string) $agents[0]['device_uuid']; }

		// Pairing and reachability are independent. The live consumer of the
		// queue is authoritative for implicit routing, even with old pairings.
		$online = array_values( array_filter( $agents, static fn( $agent ) => true === ( $agent['online'] ?? false ) ) );
		if ( count( $online ) === 1 ) { return (string) $online[0]['device_uuid']; }
		if ( ! $online ) {
			return new WP_Error( 'prstudio_local_agent_unavailable', 'Nessun RP Local Agent raggiungibile per la selezione automatica.', array( 'status'=>503, 'retryable'=>true, 'device_count'=>count( $agents ), 'online_device_count'=>0 ) );
		}
		return new WP_Error( 'prstudio_local_agent_ambiguous', 'Sono raggiungibili più RP Local Agent; specifica local_agent_device_id.', array( 'status'=>409, 'retryable'=>false, 'device_count'=>count( $agents ), 'online_device_count'=>count( $online ) ) );
	}

	public static function local_task_response( array $task ): array {
		$status = strtolower((string) ( $task['status'] ?? 'unknown' ));
		$terminal = class_exists( 'PRSTUDIO_UC_State_Machine' ) ? PRSTUDIO_UC_State_Machine::is_terminal( $status ) : in_array( $status, array( 'completed','failed','cancelled','expired' ), true );
		$completed = 'completed' === strtolower( $status );
        $context=(array)($task['arguments']['_mcp_operation_context']??array());
        $read_only=true===($context['read_only']??false);
        // Task arguments, including _mcp_operation_context.read_only, are not
        // an authoritative classification of the actual executed opcode.
        // Only an explicit trusted action in this allowlist can complete as
        // verified without an independent mutation receipt.
        $action=strtolower(trim((string)($task['action']??'')));
        $read_only_actions=array(
            'local.status','local.analysis.file',
            'local.fs.read','local.fs.read_many','local.fs.stat','local.fs.hash','local.fs.list','local.fs.find',
            'local.fs.search.start','local.fs.search.results','local.fs.search.list','local.fs.search.cancel',
            'local.fs.watch.list','local.fs.watch.poll','local.archive.inspect',
            'local.process.read','local.process.status','local.process.list',
            'process.stdout','process.stderr','process.status','process.wait',
            'process.list','session.list',
            'desktop.observe','desktop.windows.list','desktop.monitors.list',
            'desktop.uia.tree','desktop.uia.find','desktop.clipboard.get',
            'skill.list','skill.get','skill.match','workflow.list','workflow.get',
            'subtask.list',
            'playwright.dom_snapshot','playwright.accessibility_snapshot',
            'playwright.find','playwright.locator_snapshot','playwright.tabs',
            'playwright.list_pages','playwright.cookies','playwright.storage',
            'playwright.console_report','playwright.network_report',
            'playwright_dom_snapshot','playwright_accessibility_snapshot',
            'playwright_find_elements','playwright_locator_snapshot',
            'playwright_list_pages','playwright_cookies','playwright_storage',
            'playwright_console_report','playwright_network_report',
            'playwright_network_idle_report','playwright_screenshot_page',
            'playwright_screenshot_element','playwright_wait_for_selector',
            'playwright_wait_for_url','playwright_wait_for_load_state',
            'playwright_content','local.playwright.observe'
        );
        $read_only=in_array($action,$read_only_actions,true);
        $result = is_array( $task['result'] ?? null ) ? $task['result'] : array();
        $verification = (array) ( $task['verification'] ?? array() );
        $lifecycle = class_exists( 'PRSTUDIO_UC_Verifier' ) && PRSTUDIO_UC_Verifier::is_standalone_lifecycle( $action );
        $verified = $completed && true === ( $verification['ok'] ?? false );
        if ( $lifecycle ) {
            unset( $result['local_browser_ref'] );
            $verified = $verified && 'rpsuite_local_playwright_readback' === ( $verification['verifier'] ?? '' )
                && PRSTUDIO_UC_Verifier::standalone_lifecycle_receipt( $task, $result, (array) ( $verification['receipt'] ?? array() ) )['ok'];
            if ( $verified && 'local.playwright.launch' === $action ) {
                // This UUID identifies an automation context. Local still checks the
                // OAuth-derived owner on every operation that receives it as session_id.
                $result['local_browser_ref'] = $result['session_id'];
                // A public caller can pin subsequent commands to this exact Local
                // device instead of selecting another live PC by accident.
                if (!empty($task['device_uuid'])) $result['local_agent_device_id']=(string)$task['device_uuid'];
            }
        } elseif ( 'local.fs.write' === $action ) {
            $verified = $verified && class_exists( 'PRSTUDIO_UC_Verifier' )
                && PRSTUDIO_UC_Verifier::local_write_receipt( $task, $result, (array) ( $verification['receipt'] ?? array() ) )['ok'];
        } elseif ( 'local.process.start' === $action ) {
            $verified = $verified && 'rpsuite_local_process_readback' === ( $verification['verifier'] ?? '' )
                && PRSTUDIO_UC_Verifier::local_process_start_receipt( $task, $result, (array) ( $verification['receipt'] ?? array() ) )['ok'];
        } elseif ( class_exists( 'PRSTUDIO_UC_Verifier' ) && PRSTUDIO_UC_Verifier::is_local_registry_effect( $action ) ) {
            $verified = $verified && PRSTUDIO_UC_Verifier::local_registry_effect_receipt( $task, $result, (array) ( $verification['receipt'] ?? array() ) )['ok'];
        } elseif ( 'workflow.plan' === $action ) {
            $verified = $verified && class_exists( 'PRSTUDIO_UC_Verifier' )
                && PRSTUDIO_UC_Verifier::workflow_plan_receipt( $task, $result, (array) ( $verification['receipt'] ?? array() ) )['ok'];
        } else {
            $verified = $verified && ( $read_only || true === ( $result['verified'] ?? false ) );
        }
        $mutated=$read_only?false:($task['result']['_control_outcome']['mutated']??$task['result']['mutated']??null);
		$task_id = (string) ( $task['task_uuid'] ?? '' );
		return array(
			'ok'=>! $terminal || $completed,
			'terminal'=>$terminal,
			'provider'=>'rp_local_agent',
			'target'=>'local',
			'task_id'=>$task_id,
			'status'=>$completed&&!$verified?'execution_result_unverified':$status,
            '_mcp_operation_context'=>$context,
            'verification'=>(array)($task['verification']??array()),
			'result'=>$result,
			'error'=>is_array( $task['error'] ?? null ) ? $task['error'] : array(),
			'poll_after_ms'=>$terminal ? 0 : 1000,
			'next_action'=>$terminal ? null : array(
				'tool'=>'prstudio_command',
				'arguments'=>array( 'entity'=>'local', 'operation'=>'task_status', 'read_only'=>true, 'args'=>array( 'task_id'=>$task_id ) ),
				'instruction'=>'Continue the same RP Local Agent task. Do not create or replay a new mutation.',
			),
			'_control_outcome'=>array( 'status'=>$completed ? ($verified?'verified':'execution_result_unverified') : (strtolower($status)==='cancelled'?'cancelled':( $terminal ? 'technical_error' : 'queued' )), 'executed'=>$completed?true:($terminal?null:false), 'mutated'=>$mutated, 'verified'=>$verified, 'blocking'=>false ),
		);
	}

	private static function normalize_arguments( array $arguments ): array {
		// JSON object {} and JSON array [] both decode to an empty PHP array. CDP
		// params are semantically an object, so remember this specific shape and
		// re-materialize it as stdClass before the task is JSON encoded again.
		$empty_params_object = array_key_exists( 'params', $arguments ) && is_array( $arguments['params'] ) && array() === $arguments['params'];
		foreach ( array( 'payload', 'params', 'body', 'query' ) as $container ) {
			if ( isset( $arguments[$container] ) && is_array( $arguments[$container] ) ) { $arguments = array_replace( $arguments[$container], $arguments ); }
		}
		if ( $empty_params_object ) { $arguments['params'] = new stdClass(); }
		unset( $arguments['_route'], $arguments['_source'], $arguments['mutation'] );
		return $arguments;
	}

	private static function result_tab_id( $value, int $depth = 0 ): int {
		if ( $depth > 6 || ! is_array( $value ) ) { return 0; }
		foreach ( array( 'tabId', 'tab_id' ) as $key ) {
			if ( isset( $value[$key] ) && (int) $value[$key] > 0 ) { return (int) $value[$key]; }
		}
		foreach ( $value as $child ) {
			$tab_id = self::result_tab_id( $child, $depth + 1 );
			if ( $tab_id > 0 ) { return $tab_id; }
		}
		return 0;
	}

	public static function task_response( array $task ): array {
		$status = (string) ( $task['status'] ?? 'unknown' );
		$terminal = PRSTUDIO_UC_State_Machine::is_terminal( $status );
		$verification = is_array( $task['verification'] ?? null ) ? $task['verification'] : array();
		$executed = PRSTUDIO_UC_State_Machine::COMPLETED === $status;
		$completed_verified = $executed && ! empty( $verification['ok'] );
		$cancelled = PRSTUDIO_UC_State_Machine::CANCELLED === $status;
		$expired = PRSTUDIO_UC_State_Machine::EXPIRED === $status;
		$failed = PRSTUDIO_UC_State_Machine::FAILED === $status;

		$correlation_raw = sanitize_text_field( (string) ( $task['arguments']['correlation_id'] ?? $task['result']['correlation_id'] ?? '' ) );
		$correlation_id = substr( (string) preg_replace( '/[^A-Za-z0-9_.:-]/', '', $correlation_raw ), 0, 128 );
		$correlation_canonical = 1 === preg_match( '/^corr_[a-f0-9]{32}$/', $correlation_id );

		if ( $completed_verified ) { $outcome_status = 'verified'; }
		elseif ( $executed ) { $outcome_status = 'degraded'; }
		elseif ( $cancelled ) { $outcome_status = 'cancelled'; }
		elseif ( $expired ) { $outcome_status = 'expired'; }
		elseif ( $terminal ) { $outcome_status = 'technical_error'; }
		else { $outcome_status = 'queued'; }

		$error = is_array( $task['error'] ?? null ) ? $task['error'] : array();
		$verification_warning = array();
		if ( $executed && ! $completed_verified ) {
			$verification_warning = array(
				'code'=>'browser_effect_unverified',
				'message'=>'Il Browser Agent ha eseguito il task; l’effetto applicativo richiede una lettura di verifica.',
				'retryable'=>false,
			);
			if ( $error ) { $verification_warning['executor_details'] = $error; }
			$error = array();
		} elseif ( $failed && empty( $error ) ) {
			$error = array( 'code'=>'browser_task_failed', 'message'=>'Il Browser Agent ha terminato il task con errore.', 'retryable'=>false );
		} elseif ( $expired && empty( $error ) ) {
			$error = array( 'code'=>'browser_task_expired', 'message'=>'Il task Browser Agent è scaduto prima della conclusione.', 'retryable'=>true );
		}

		$ok = ! $terminal || $executed || $cancelled;
		$public_status = $executed && ! $completed_verified ? 'degraded' : $status;
		$lane_handle = sanitize_text_field( (string) ( $task['arguments']['_prstudio_lane_id'] ?? $task['arguments']['lane_handle'] ?? $task['arguments']['lane_token'] ?? '' ) );
		if ( 1 !== preg_match( '/^lane_[a-f0-9]{32}$/', $lane_handle ) ) { $lane_handle = ''; }
		$tab_id = self::result_tab_id( $task['result'] ?? array() );
		$next_action = null;
		if ( $executed && ! $completed_verified && $tab_id > 0 ) {
			$next_arguments = array( 'tab_id'=>$tab_id );
			if ( '' !== $lane_handle ) { $next_arguments['lane_handle'] = $lane_handle; }
			$next_action = array(
				'tool'=>'prstudio_command',
				'arguments'=>array(
					'objective'=>'Verify the effect of the completed Browser Agent task on the same tab without replaying the mutation.',
					'entity'=>'browser',
					'operation'=>'verify',
					'args'=>$next_arguments,
				),
			);
		}
		$poll_after_ms = $terminal ? 0 : ( 'queued' === $status ? 3500 : 5000 );
		$not_before = $terminal ? null : time() + (int) ceil( $poll_after_ms / 1000 );
		return array(
			'ok'=>$ok,
			'terminal'=>$terminal,
			'provider'=>'prstudio_chrome_extension',
			'target'=>'live',
			'task_id'=>$task['task_uuid'] ?? '',
			'correlation_id'=>$correlation_id,
			'correlation_id_canonical'=>$correlation_canonical,
			'status'=>$public_status,
			'poll_after_ms'=>$poll_after_ms,
			'not_before'=>$not_before,
			'poll_policy'=>array( 'rapid_poll_forbidden'=>true, 'same_task_only'=>true, 'model_visible_status_budget'=>3 ),
			'checkpoint'=>$task['checkpoint'] ?? array(),
			'result'=>$task['result'] ?? array(),
            '_operation_context'=>(array)($task['arguments']['_mcp_operation_context']??array()),
            'tab_id'=>self::result_tab_id($task['result']??array())?:((int)($task['arguments']['tab_id']??0)?:null),
			'verification'=>$verification,
			'error'=>$error,
			'verification_warning'=>$verification_warning,
			'lane_handle'=>$lane_handle,
			'executed'=>$executed,
			'effect_verified'=>$completed_verified,
			'message'=>$executed && ! $completed_verified ? 'Task eseguito; verifica consigliata sulla stessa scheda.' : ( $terminal ? 'Task terminato.' : 'Task accodato o in esecuzione.' ),
			'next_action'=>$terminal ? $next_action : array(
				'tool'=>'prstudio_job',
				'arguments'=>array( 'job_id'=>(string) ( $task['task_uuid'] ?? '' ) ),
			),
			'_control_outcome'=>array(
				'status'=>$outcome_status,
				'executed'=>$executed,
				'mutated'=>false,
				'verified'=>$completed_verified,
				'degraded'=>$executed && ! $completed_verified,
				'blocking'=>false,
			),
		);
	}
}
