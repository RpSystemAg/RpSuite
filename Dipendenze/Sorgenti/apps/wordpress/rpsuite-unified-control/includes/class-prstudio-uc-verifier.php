<?php

if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }

/** Evidence observer only. It classifies what happened after execution and never authorizes, vetoes or rolls back a mutation. */
final class PRSTUDIO_UC_Verifier {
	private const STANDALONE_LIFECYCLE = array( 'local.playwright.launch'=>'launch', 'local.playwright.navigate'=>'navigate', 'local.playwright.close'=>'close', 'local.playwright.click'=>'click', 'local.playwright.fill'=>'fill', 'local.playwright.press'=>'press' );
	private const REUSABLE_PROCEDURE = array( 'skill.register', 'workflow.register', 'workflow.execute', 'workflow.resume' );
	private const LOCAL_REGISTRY_EFFECTS = array( 'skill.register', 'skill.delete', 'workflow.register', 'workflow.delete', 'workflow.execute', 'workflow.resume' );
	private const LOCAL_READS = array(
		'local.status', 'local.analysis.file', 'local.archive.inspect', 'local.fs.read', 'local.fs.read_many',
		'local.fs.stat', 'local.fs.hash', 'local.fs.list', 'local.fs.find',
		'local.fs.search.start', 'local.fs.search.results', 'local.fs.search.list', 'local.fs.search.cancel',
		'local.process.list', 'local.process.status', 'local.process.read', 'local.fs.watch.list', 'local.fs.watch.poll',
	);

	public static function is_reusable_procedure( string $action, array $args ): bool {
		return true === ( $args['verified_procedure'] ?? false ) && in_array( $action, self::REUSABLE_PROCEDURE, true );
	}

	public static function is_local_registry_effect( string $action ): bool {
		return in_array( $action, self::LOCAL_REGISTRY_EFFECTS, true );
	}

	public static function local_registry_effect_receipt( array $task, array $result, array $receipt ): array {
		$action = self::text_value( $task['action'] ?? '' );
		$args = (array) ( $task['arguments'] ?? array() );
		$task_id = self::text_value( $task['task_uuid'] ?? '' );
		$readback = (array) ( $receipt['readback'] ?? array() );
		$kind = str_starts_with( $action, 'skill.' ) ? 'skill' : 'workflow';
		$delete = str_ends_with( $action, '.delete' );
		$id = self::text_value( ( $delete ? $args : $result )[$kind . '_id'] ?? '' );
		$mutation_class = $receipt['mutation_class'] ?? null;
		$valid_mutation_class = 'mutation' === $mutation_class || ( 'idempotent' === $mutation_class
			&& in_array( $action, array( 'workflow.execute', 'workflow.resume' ), true ) );
		$valid = self::is_local_registry_effect( $action ) && '' !== $id && '' !== $task_id
			&& true === ( $result['ok'] ?? false ) && $task_id === ( $receipt['task_id'] ?? null )
			&& 'rpsuite.task-effect.v1' === ( $receipt['schema'] ?? null ) && 'confirmed' === ( $receipt['effect'] ?? null )
			&& '' !== self::text_value( $receipt['operation_id'] ?? '' ) && is_int( $receipt['attempt'] ?? null ) && $receipt['attempt'] > 0
			&& true === ( $receipt['verified'] ?? null ) && true === ( $receipt['do_not_replay'] ?? null )
			&& false === ( $receipt['readback_required'] ?? null ) && $valid_mutation_class
			&& 'local_registry_readback' === ( $readback['method'] ?? null ) && $action === ( $readback['action'] ?? null ) && $id === ( $readback['id'] ?? null );
		if ( $delete ) {
			$deleted = $result['deleted'] ?? null;
			$valid = $valid && in_array( $deleted, array( 0, 1 ), true ) && $deleted === ( $readback['deleted'] ?? null )
				&& false === ( $readback['present'] ?? null );
		} elseif ( str_ends_with( $action, '.register' ) ) {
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

	public static function workflow_plan_receipt( array $task, array $result, array $receipt ): array {
		$args = (array) ( $task['arguments'] ?? array() );
		$task_id = self::text_value( $task['task_uuid'] ?? '' );
		$workflow_id = self::text_value( $result['workflow_id'] ?? '' );
		$objective_id = self::text_value( $result['objective_id'] ?? '' );
		$subtasks = $result['subtasks'] ?? null;
		$readback = (array) ( $receipt['readback'] ?? array() );
		$valid = 'workflow.plan' === ( $task['action'] ?? '' ) && '' !== $task_id
			&& true === ( $result['ok'] ?? false ) && '' !== $workflow_id && $workflow_id === ( $args['workflow_id'] ?? null )
			&& '' !== $objective_id && ( empty( $args['objective_id'] ) || $objective_id === $args['objective_id'] )
			&& is_array( $subtasks ) && array_is_list( $subtasks ) && ! empty( $subtasks )
			&& count( $subtasks ) === ( $result['count'] ?? null )
			&& $task_id === ( $receipt['task_id'] ?? null ) && 'rpsuite.task-effect.v1' === ( $receipt['schema'] ?? null )
			&& 'mutation' === ( $receipt['mutation_class'] ?? null ) && 'confirmed' === ( $receipt['effect'] ?? null )
			&& '' !== self::text_value( $receipt['operation_id'] ?? '' ) && is_int( $receipt['attempt'] ?? null ) && $receipt['attempt'] > 0
			&& true === ( $receipt['verified'] ?? false ) && true === ( $receipt['do_not_replay'] ?? false )
			&& false === ( $receipt['readback_required'] ?? null ) && 'local_workflow_plan_readback' === ( $readback['method'] ?? null )
			&& $workflow_id === ( $readback['workflow_id'] ?? null ) && $objective_id === ( $readback['objective_id'] ?? null )
			&& $subtasks === ( $readback['subtasks'] ?? null );
		return array( 'ok'=>$valid, 'effect_verified'=>$valid, 'verifier'=>'rpsuite_local_workflow_plan_readback',
			'task_id'=>$task_id, 'reason'=>$valid ? '' : 'local_workflow_plan_readback_mismatch', 'receipt'=>$receipt );
	}

	private static function standalone_url_parts( $url ): ?array {
		$parts = is_string( $url ) ? parse_url( $url ) : false;
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) { return null; }
		return array( strtolower( $parts['host'] ), $parts['port'] ?? 443, $parts['path'] ?? '/', $parts['query'] ?? '', $parts['fragment'] ?? '' );
	}

	private static function standalone_input_matches(string $action, array $args, array $result, array $readback): bool {
		$target=array();
		foreach (array('selector','role','name','text','exact') as $key) {
			if (array_key_exists($key,$args)) $target[$key]=$args[$key];
		}
		if ($action==='press' && !array_intersect_key($target,array_flip(array('selector','role','text')))) $target=array('selector'=>'body');
		if (!$target || ($readback['target']??null)!==$target || ($result['target']??null)!==$target || ($readback['present']??null)!==true) return false;
		if ($action==='fill') {
			if (!is_string($args['value']??null)) return false;
			$expected=hash('sha256',$args['value']);
		} else {
			$condition=$args['postcondition']??null;
			if (!is_array($condition) || count($condition)!==2 || !is_string($condition['selector']??null)
				|| $condition['selector']==='' || !is_string($condition['text']??null)) return false;
			$expected=hash('sha256',$condition['text']);
			$count=$readback['before_count']??null;$before=$readback['before_sha256']??null;
			if (!in_array($count,array(0,1),true) || $count!==($result['before_count']??null)
				|| $before!==($result['before_sha256']??null) || $before===$expected
				|| ($count===0 ? $before!==null : !self::local_digest($before))
				|| ($readback['postcondition_selector_sha256']??null)!==hash('sha256',$condition['selector'])) return false;
			if ($action==='press' && (!is_string($args['key']??null)
				|| ($readback['key_sha256']??null)!==hash('sha256',$args['key']))) return false;
		}
		return ($readback['expected_sha256']??null)===$expected && ($readback['observed_sha256']??null)===$expected
			&& ($result['observed_sha256']??null)===$expected && ($result['ok']??null)===true;
	}

	public static function standalone_lifecycle_receipt( array $task, array $result, array $receipt ): array {
		$action = self::STANDALONE_LIFECYCLE[$task['action'] ?? ''] ?? '';
		$args = (array) ( $task['arguments'] ?? array() );
		$readback = (array) ( $receipt['readback'] ?? array() );
		$sid = self::text_value( $result['session_id'] ?? '' );
		$task_id = self::text_value( $task['task_uuid'] ?? '' );
		$input=in_array($action,array('click','fill','press'),true);
		$proof = ($input?'playwright_input_postcondition':'playwright_session_state') === ( $readback['method'] ?? '' ) && $action === ( $readback['action'] ?? '' )
			&& $sid === ( $readback['session_id'] ?? '' ) && true === ( $result['applicationAccepted'] ?? false );
		$matches = match ( $action ) {
			'launch' => 'about:blank' === ( $readback['url'] ?? '' ) && 'about:blank' === ( $result['url'] ?? '' ) && true === ( $readback['present'] ?? null ),
			'navigate' => ( $args['session_id'] ?? '' ) === $sid && true === ( $readback['present'] ?? null )
				&& ( $readback['url'] ?? null ) === ( $result['url'] ?? '' )
				&& is_int( $result['status'] ?? null ) && $result['status'] >= 200 && $result['status'] < 400
				&& null !== self::standalone_url_parts( $args['url'] ?? null )
				&& self::standalone_url_parts( $args['url'] ) === self::standalone_url_parts( $readback['url'] ?? null ),
			'close' => ( $args['session_id'] ?? '' ) === $sid && false === ( $readback['present'] ?? null ) && true === ( $result['ok'] ?? false ),
			'click','fill','press' => ($args['session_id']??'')===$sid && self::standalone_input_matches($action,$args,$result,$readback),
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

	public static function local_process_start_receipt( array $task, array $result, array $receipt ): array {
		$task_id = self::text_value( $task['task_uuid'] ?? '' );
		$process_id = self::text_value( $result['process_id'] ?? '' );
		$readback = (array) ( $receipt['readback'] ?? array() );
		$valid = 'local.process.start' === ( $task['action'] ?? '' ) && '' !== $task_id
			&& '' !== self::text_value( $task['device_uuid'] ?? '' ) && $task_id === ( $receipt['task_id'] ?? null )
			&& 'rpsuite.task-effect.v1' === ( $receipt['schema'] ?? '' ) && 'confirmed' === ( $receipt['effect'] ?? '' )
			&& 'mutation' === ( $receipt['mutation_class'] ?? '' ) && '' !== self::text_value( $receipt['operation_id'] ?? '' )
			&& is_int( $receipt['attempt'] ?? null ) && $receipt['attempt'] > 0
			&& true === ( $receipt['verified'] ?? null ) && true === ( $receipt['do_not_replay'] ?? null )
			&& false === ( $receipt['readback_required'] ?? null ) && 'local_process_registry' === ( $readback['method'] ?? '' )
			&& true === ( $result['ok'] ?? false ) && true === ( $result['terminal'] ?? false )
			&& 1 === preg_match( '/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/', $process_id )
			&& is_int( $result['pid'] ?? null ) && $result['pid'] > 0 && is_int( $result['started_at'] ?? null ) && $result['started_at'] > 0
			&& in_array( $result['status'] ?? '', array( 'running', 'completed', 'crashed' ), true )
			&& is_bool( $result['interactive_attached'] ?? null );
		foreach ( array( 'process_id', 'pid', 'started_at', 'status', 'interactive_attached' ) as $field ) {
			$valid = $valid && ( $result[$field] ?? null ) === ( $readback[$field] ?? null );
		}
		return array( 'ok'=>$valid, 'effect_verified'=>$valid, 'verifier'=>'rpsuite_local_process_readback',
			'task_id'=>$task_id, 'reason'=>$valid ? '' : 'local_process_start_readback_mismatch', 'receipt'=>$receipt );
	}

    public static function is_local_exact_effect( string $action ): bool {
        return in_array($action, array('local.fs.mkdir','local.fs.delete','local.fs.patch','local.process.terminate','local.fs.watch.start','local.fs.watch.stop',
            'local.fs.append','local.fs.copy','local.fs.move','local.fs.rename','local.fs.cleanup_empty','local.fs.temp_workspace',
            'local.fs.archive','local.fs.extract','local.shell.exec','local.process.write'), true);
    }
    public static function local_exact_effect_receipt(array $task,array $result,array $receipt): array {
        $action=(string)($task['action']??''); $args=(array)($task['arguments']??array());
        $task_id=(string)($task['task_uuid']??''); $r=(array)($receipt['readback']??array());
        $hash=static fn($x)=>is_string($x)&&1===preg_match('/\\A[a-f0-9]{64}\\z/',$x);
        $uuid=static fn($x)=>is_string($x)&&1===preg_match('/\\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\\z/',$x);
        $valid=self::is_local_exact_effect($action)&&$task_id!==''&&!empty($task['device_uuid'])
            &&($receipt['task_id']??null)===$task_id&&($receipt['schema']??null)==='rpsuite.task-effect.v1'
            &&!empty($receipt['operation_id'])&&is_int($receipt['attempt']??null)&&$receipt['attempt']>0
            &&($receipt['effect']??null)==='confirmed'&&($receipt['verified']??null)===true
            &&($receipt['do_not_replay']??null)===true&&($receipt['readback_required']??null)===false
            &&($receipt['mutation_class']??null)===($action==='local.fs.mkdir'?'idempotent':'mutation')
            &&($r['method']??null)==='local_exact_effect_v1'&&($r['action']??null)===$action
            &&($result['ok']??true)!==false;
        $path=is_string($args['path']??null)&&($r['request_path']??null)===$args['path']
            &&is_string($r['path']??null)&&$r['path']!==''&&($result['path']??null)===$r['path'];
        $watch=$uuid($r['watch_id']??null)&&($result['watch_id']??null)===$r['watch_id'];
        $matching_digests = self::local_digest($r['expected_sha256'] ?? null)
            && ($r['expected_sha256'] ?? null) === ($r['observed_sha256'] ?? null);
        $valid=$valid&&match($action){
            'local.fs.append' => $path && $matching_digests && self::local_append_verified($args, $result, $r),
            'local.fs.copy', 'local.fs.move', 'local.fs.rename' =>
                $matching_digests && self::local_transfer_verified($action, $args, $result, $r),
            'local.fs.cleanup_empty' => $matching_digests && self::local_cleanup_verified($args, $result, $r),
            'local.fs.temp_workspace' => self::local_workspace_verified($args, $result, $r),
            'local.fs.archive', 'local.fs.extract' =>
                $matching_digests && self::local_archive_effect_verified($action, $args, $result, $r),
            'local.shell.exec', 'local.process.write' => self::local_process_effect_verified($action, $args, $result, $r),
            'local.fs.mkdir'=>$path&&($result['kind']??null)==='dir'&&($r['kind']??null)==='dir'&&($r['present']??null)===true,
            'local.fs.delete'=>$path&&($result['ok']??null)===true&&($r['preexisting']??null)===true&&($r['present']??null)===false,
            'local.fs.patch'=>$path&&is_string($args['old']??null)&&is_string($args['new']??null)
                &&($r['old_sha256']??null)===hash('sha256',$args['old'])&&($r['new_sha256']??null)===hash('sha256',$args['new'])
                &&($r['count']??null)===(int)($args['count']??1)&&is_int($r['matches_before']??null)
                &&($r['matches_before']??null)===($result['matches_before']??null)
                &&$hash($r['before_sha256']??null)&&(!isset($args['expected_sha256'])||$args['expected_sha256']===$r['before_sha256'])
                &&$hash($r['expected_sha256']??null)&&$r['expected_sha256']===($r['observed_sha256']??null)&&$r['expected_sha256']===($result['sha256']??null),
            'local.process.terminate'=>$uuid($r['process_id']??null)&&($args['process_id']??null)===$r['process_id']
                &&($result['process_id']??null)===$r['process_id']&&is_int($r['pid']??null)&&$r['pid']>0
                &&is_int($r['started_at']??null)&&$r['started_at']>0&&($r['alive']??null)===false
                &&in_array($r['status']??null,array('completed','crashed'),true)&&($result['status']??null)===$r['status'],
            'local.fs.watch.start'=>$path&&$watch&&($r['status']??null)==='active'&&($r['snapshot_verified']??null)===true
                &&($result['truncated']??null)===false&&($r['recursive']??null)===(bool)($args['recursive']??true)
                &&($r['glob']??null)===($args['glob']??'*')&&is_int($r['entries']??null)&&$r['entries']>=0&&($result['entries']??null)===$r['entries'],
            'local.fs.watch.stop'=>$watch&&($args['watch_id']??null)===$r['watch_id']&&($r['status']??null)==='stopped'
                &&is_bool($r['stopped']??null)&&($result['stopped']??null)===$r['stopped'],
            default=>false,
        };
        return array('ok'=>$valid,'effect_verified'=>$valid,'verifier'=>'rpsuite_local_exact_effect','task_id'=>$task_id,
            'reason'=>$valid?'':'local_exact_effect_receipt_mismatch','receipt'=>$receipt);
    }

    private static function local_append_verified(array $args, array $result, array $readback): bool {
        $data = $args['data'] ?? '';
        if (!is_string($data)) { return false; }
        if (!empty($args['binary'])) {
            if (preg_match('/\A[0-9a-fA-F]*\z/', $data) !== 1) { return false; }
            if (strlen($data) % 2 !== 0) { return false; }
            $data = hex2bin($data);
        }
        $before = $readback['before_size'] ?? null;
        return is_int($before) && $before >= 0
            && ($readback['payload_bytes'] ?? null) === strlen($data)
            && ($readback['payload_sha256'] ?? null) === hash('sha256', $data)
            && ($readback['size'] ?? null) === $before + strlen($data)
            && ($result['size'] ?? null) === $readback['size']
            && ($result['sha256'] ?? null) === ($readback['observed_sha256'] ?? null);
    }

    private static function local_transfer_verified(string $action, array $args, array $result, array $readback): bool {
        $kind = $readback['kind'] ?? null;
        $destination = $readback['destination'] ?? null;
        $entries = $readback['entries'] ?? null;
        return is_string($args['src'] ?? null) && is_string($args['dst'] ?? null)
            && ($readback['request_source'] ?? null) === $args['src']
            && ($readback['request_destination'] ?? null) === $args['dst']
            && is_string($destination) && $destination !== '' && ($result['path'] ?? null) === $destination
            && in_array($kind, array('file', 'dir'), true) && ($result['kind'] ?? null) === $kind
            && ($readback['source_present'] ?? null) === ($action === 'local.fs.copy')
            && is_int($entries) && $entries > 0
            && ($kind === 'dir' || ($entries === 1 && ($result['sha256'] ?? null) === ($readback['file_sha256'] ?? null)
                && self::local_digest($readback['file_sha256'] ?? null)));
    }

    private static function local_cleanup_verified(array $args, array $result, array $readback): bool {
        $requested = $args['path'] ?? $args['root'] ?? '.';
        $files = $result['removed_zero_byte_files'] ?? null;
        $directories = $result['removed_empty_directories'] ?? null;
        $root = $readback['root'] ?? null;
        return ($result['ok'] ?? null) === true
            && ($readback['request_path'] ?? null) === $requested
            && is_string($root) && $root !== '' && ($result['root'] ?? null) === $root
            && is_array($files) && array_is_list($files) && is_array($directories) && array_is_list($directories)
            && ($readback['remove_zero_byte_files'] ?? null) === (bool)($args['remove_zero_byte_files'] ?? true)
            && ($readback['remove_empty_dirs'] ?? null) === (bool)($args['remove_empty_dirs'] ?? true)
            && ($readback['removed_files'] ?? null) === count($files)
            && ($readback['removed_dirs'] ?? null) === count($directories)
            && ($result['removed_count'] ?? null) === count($files) + count($directories);
    }

    private static function local_workspace_verified(array $args, array $result, array $readback): bool {
        $prefix = $args['prefix'] ?? 'rp-';
        $path = $readback['path'] ?? null;
        $name = $readback['name'] ?? null;
        $base = $readback['base'] ?? null;
        if (!is_string($prefix) || !is_string($path) || !is_string($name) || !is_string($base)
            || $name === '' || $base === '') { return false; }
        $separator = str_contains($path, '\\') ? '\\' : '/';
        return ($readback['prefix'] ?? null) === $prefix && str_starts_with($name, $prefix)
            && strpbrk($name, '/\\') === false
            && $path === rtrim($base, '/\\') . $separator . $name && ($result['path'] ?? null) === $path
            && ($readback['empty_directory'] ?? null) === true;
    }


    private static function local_archive_effect_verified(string $action, array $args, array $result, array $readback): bool {
        $destination = $readback['destination'] ?? null;
        $archive_hash = $readback['archive_sha256'] ?? null;
        $entries = $readback['entry_count'] ?? null;
        $format = $readback['format'] ?? null;
        if (!is_string($args['destination'] ?? null) || ($readback['request_destination'] ?? null) !== $args['destination']
            || !is_string($destination) || $destination === '' || !self::local_digest($archive_hash)
            || !is_int($entries) || $entries < 0 || !in_array($format, array('zip', 'tar', 'tar.gz', 'tgz', '7z'), true)) {
            return false;
        }
        if ($action === 'local.fs.archive') {
            $paths = $args['paths'] ?? null;
            if (!is_array($paths) || !array_is_list($paths) || $paths === []) { return false; }
            foreach ($paths as $path) {
                if (!is_string($path)) { return false; }
            }
            $encoded = json_encode($paths, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
            return is_string($encoded) && ($readback['request_paths_sha256'] ?? null) === hash('sha256', $encoded)
                && $format === ($args['format'] ?? 'zip') && ($result['path'] ?? null) === $destination
                && ($result['kind'] ?? null) === 'file' && ($result['sha256'] ?? null) === $archive_hash;
        }
        $limits = array(
            'max_entries' => array(100000, 200000),
            'max_total_bytes' => array(2147483648, 8589934592),
            'max_file_bytes' => array(536870912, 2147483648),
        );
        foreach ($limits as $key => [$default, $maximum]) {
            if (($readback[$key] ?? null) !== max(1, min((int)($args[$key] ?? $default), $maximum))) { return false; }
        }
        return $format !== 'tgz' && is_string($args['archive'] ?? null) && ($readback['request_archive'] ?? null) === $args['archive']
            && is_string($readback['archive_path'] ?? null) && $readback['archive_path'] !== ''
            && ($result['root'] ?? null) === $destination && is_bool($result['truncated'] ?? null)
            && is_array($result['entries'] ?? null) && array_is_list($result['entries']);
    }

    private static function local_process_effect_verified(string $action, array $args, array $result, array $readback): bool {
        $observed = $result['process_effect'] ?? null;
        if (!is_array($observed) || ($result['ok'] ?? null) !== true
            || !is_int($readback['pid'] ?? null) || $readback['pid'] < 1) { return false; }
        foreach ($observed as $key => $value) {
            if (!array_key_exists($key, $readback) || $readback[$key] !== $value) { return false; }
        }
        if (($observed['pid'] ?? null) !== $readback['pid']) { return false; }
        if ($action === 'local.process.write') {
            $data = $args['data'] ?? '';
            $id = $args['process_id'] ?? null;
            $digest = $readback['sha256'] ?? null;
            return ($observed['kind'] ?? null) === 'stdin_pipe_write' && is_string($id) && $id !== ''
                && ($observed['process_id'] ?? null) === $id && ($result['process_id'] ?? null) === $id
                && is_string($data) && ($observed['bytes'] ?? null) === strlen($data)
                && ($result['bytes'] ?? null) === strlen($data)
                && is_string($observed['creation_token'] ?? null) && $observed['creation_token'] !== ''
                && $digest === hash('sha256', $data) && ($result['sha256'] ?? null) === $digest
                && ($observed['sha256'] ?? null) === $digest;
        }
        if (($observed['kind'] ?? null) !== 'process_exit_and_logs' || ($observed['return_code'] ?? null) !== 0
            || ($result['return_code'] ?? null) !== 0 || ($observed['timeout'] ?? null) !== false
            || ($result['timeout'] ?? null) !== false
            || !self::local_digest($readback['execution_request_sha256'] ?? null)
            || $readback['execution_request_sha256'] !== self::local_execution_request_hash($args)) { return false; }
        foreach (array('stdout', 'stderr') as $stream) {
            $size = $observed[$stream . '_bytes'] ?? null;
            if (!is_int($size) || $size < 0 || ($result[$stream . '_bytes'] ?? null) !== $size
                || !self::local_digest($observed[$stream . '_sha256'] ?? null)) { return false; }
        }
        return true;
    }

    private static function local_execution_request_hash(array $args): ?string {
        $env = $args['env'] ?? array();
        if (!is_array($env)) { return null; }
        ksort($env, SORT_STRING);
        $pairs = array();
        foreach ($env as $key => $value) {
            $pairs[] = array((string)$key, $value);
        }
        $request = array(
            $args['argv'] ?? null, $args['command'] ?? null, $args['shell_name'] ?? null, $args['shell'] ?? null,
            $args['cwd'] ?? null, bin2hex(pack('E', (float)($args['timeout'] ?? 60))), $pairs,
        );
        $encoded = json_encode($request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
        return is_string($encoded) ? hash('sha256', $encoded) : null;
    }

    private static function local_digest($value): bool {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value) === 1;
    }

    private static function local_watch_verified(string $action,array $result,array $args): bool {
        if($action==='local.fs.watch.list'){
            if(!is_array($result['watches']??null)||!array_is_list($result['watches']))return false;
            foreach($result['watches'] as $row){
                if(!is_array($row)||!is_string($row['watch_id']??null)||($row['status']??null)!=='active'
                    ||!is_string($row['root_path']??null)||!is_bool($row['snapshot_verified']??null))return false;
            }
            return true;
        }
        $events=$result['events']??null;$count=$result['event_count']??null;
        $limit=max(1,min(128,(int)($args['max_events']??2000)));
        if(($result['watch_id']??null)!==($args['watch_id']??null)||!is_string($args['watch_id']??null)
            ||($result['ok']??null)!==true||!is_array($events)||!array_is_list($events)||!is_int($count)||$count<0
            || count($events) > min($limit, $count) || ($count > 0 && $events === array())
            || ($result['truncated'] ?? null) !== ($count > count($events))) return false;
        $encoded = json_encode($events, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded) || strlen($encoded) > 65537) { return false; }
        foreach($events as $e){
            if(!is_array($e)||!in_array($e['kind']??null,array('created','deleted','modified'),true)||!is_string($e['path']??null))return false;
            if($e['kind']!=='created'&&!is_array($e['before']??null))return false;
            if($e['kind']!=='deleted'&&!is_array($e['after']??null))return false;
        }
        return true;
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

	private static function browser_flow_step_type( array $step ): string {
		if ( ! empty( $step['type'] ) ) { return self::text_value( $step['type'] ); }
		$action = strtolower( self::text_value( $step['action'] ?? $step['operation'] ?? '' ) );
		if ( in_array( $action, array( 'puppeteer_screenshot', 'puppeteer_page_screenshot' ), true ) ) { return 'screenshot'; }
		if ( str_starts_with( $action, 'puppeteer_' ) ) { $action = 'playwright_' . substr( $action, 10 ); }
		return match ( $action ) {
			'playwright_new_page' => 'open_tab',
			'playwright_goto' => 'navigate',
			'playwright_go_back', 'playwright_go_forward' => 'history',
			'playwright_double_click', 'playwright_click' => 'click',
			'playwright_type' => 'type_text',
			'playwright_select_option' => 'select',
			'playwright_check', 'playwright_uncheck' => 'check',
			'playwright_content' => 'extract_text',
			'playwright_locator_snapshot' => 'observation_bundle',
			'playwright_screenshot_page', 'playwright_screenshot' => 'screenshot',
			'playwright_wait_for_selector' => 'wait_selector',
			'playwright_wait_for_url' => 'wait_url',
			'playwright_wait_for_load_state' => 'wait_load',
			'playwright_evaluate' => 'javascript_exec',
			'playwright_cdp_send' => 'cdp',
			'playwright_upload_file', 'playwright_set_input_files', 'playwright_drag_and_drop' => 'contract_action',
			'playwright_dialog_accept', 'playwright_dialog_dismiss' => 'dialog',
			'playwright_pointer_sequence', 'playwright_keyboard_sequence' => 'native_input',
			'playwright_list_pages' => 'list_tabs',
			default => str_starts_with( $action, 'playwright_' ) ? substr( $action, 11 ) : $action,
		};
	}

	private static function browser_flow_verification( array $task, array $result ): array {
		$planned = $task['arguments']['steps'] ?? null;
		$results = $result['results'] ?? null;
		$reason = 'browser_flow_receipts_incomplete';
		$failed = null;
		$has_effects = false;
		if ( true === ( $result['flow'] ?? false ) && true === ( $result['ok'] ?? false )
			&& is_array( $planned ) && array_is_list( $planned ) && count( $planned ) > 0 && count( $planned ) <= 250
			&& is_array( $results ) && array_is_list( $results ) && count( $results ) === count( $planned )
			&& ( $result['stepCount'] ?? null ) === count( $planned ) ) {
			$reason = '';
			foreach ( $planned as $index => $step ) {
				$step = is_array( $step ) ? $step : array();
				$row = is_array( $results[$index] ) ? $results[$index] : array();
				$evidence = $row['result'] ?? null;
				$type = self::browser_flow_step_type( $step );
				$args = array_replace( (array) ( $step['arguments'] ?? $step['args'] ?? array() ), $step );
				$operation = self::text_value( $args['operation'] ?? '' );
				$mutating = match ( $type ) {
					'list_tabs' => true === ( $args['activate'] ?? false ),
					'profile_history' => in_array( $operation, array( 'add', 'delete_url' ), true ),
					'profile_bookmarks' => in_array( $operation, array( 'create', 'update', 'move', 'remove' ), true ),
					'profile_downloads' => in_array( $operation, array( 'start', 'cancel', 'pause', 'resume' ), true ),
					'search_console' => strtolower( self::text_value( $args['mode'] ?? $args['action'] ?? '' ) ) === 'request_indexing',
					'ocr', 'verify_dom', 'verify_pixel', 'perception_frame', 'select_text', 'webmcp_discover', 'design_audit', 'motion_audit' => false,
					default => self::mutating_browser_action( 'playwright_flow', $type ),
				};
				$has_effects = $has_effects || $mutating;
				$postcondition = (array) ( $args['postcondition'] ?? $args['verify'] ?? array() );
				$requires_acceptance = self::requirement_flag( $postcondition, 'required' ) || self::requirement_flag( $args, 'require_application_acceptance' );
				if ( '' === $type || ( $row['index'] ?? null ) !== $index
					|| ! preg_match( '/\A[a-f0-9]{64}\z/', self::text_value( $row['step_digest'] ?? '' ) )
					|| ! is_array( $evidence ) || ( $evidence['stepType'] ?? $evidence['step_type'] ?? null ) !== $type ) {
					$reason = 'browser_flow_step_identity_mismatch';
				} elseif ( true !== ( $evidence['verified'] ?? false ) || false === ( $evidence['ok'] ?? true )
					|| ! empty( $evidence['degraded'] ) || ! empty( $evidence['blocking'] ) || ! empty( $evidence['error'] )
					|| false === ( $evidence['applicationAccepted'] ?? $evidence['application_accepted'] ?? null )
					|| ( $requires_acceptance && true !== ( $evidence['applicationAccepted'] ?? $evidence['application_accepted'] ?? null ) )
					|| ( $mutating && true !== self::first_boolean( $evidence, array( 'effectVerified', 'effect_verified', 'applicationEffectVerified', 'application_effect_verified' ) ) ) ) {
					$reason = 'browser_flow_step_effect_unverified';
				}
				if ( '' !== $reason ) { $failed = $index; break; }
			}
		}
		$verified = '' === $reason;
		return array( 'ok'=>$verified, 'blocking'=>false, 'verifier'=>'prstudio_uc_verifier',
			'task_id'=>self::text_value( $task['task_uuid'] ?? '' ), 'action'=>'playwright_flow', 'step_type'=>'flow',
			'evidence_hash'=>hash( 'sha256', PRSTUDIO_UC_Idempotency::canonical_json( $result ) ),
			'effect_verified'=>$has_effects && $verified ? true : null, 'failed_step_index'=>$failed,
			'verification_strength'=>$verified ? 'ordered_browser_step_receipts' : '',
			'reason'=>$reason, 'verified_gmt'=>gmdate( 'c' ) );
	}

	private static function local_file_page_verified( array $result, string $encoding, int $offset, int $limit ): bool {
		$bytes = $result['bytes'] ?? null;
		$size = $result['size'] ?? null;
		$sha = $result['sha256'] ?? null;
		if ( '' === self::text_value( $result['path'] ?? '' ) || ! is_int( $size ) || $size < 0 || $limit < 1
			|| ( $result['offset'] ?? null ) !== $offset || ! is_int( $bytes ) || $bytes < 0
			|| $bytes > max( 0, $size - $offset )
			|| ! is_string( $sha ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $sha )
			|| ! empty( $result['error'] ) || ! empty( $result['degraded'] ) ) { return false; }

		$more = $offset + $bytes < $size;
		if ( ( $result['truncated'] ?? null ) !== $more || ! array_key_exists( 'next_offset', $result )
			|| ( $more && 0 === $bytes ) || $result['next_offset'] !== ( $more ? $offset + $bytes : null ) ) { return false; }
		if ( array_key_exists( 'next_arguments', $result ) ) {
			$next = $result['next_arguments'];
			if ( ! $more || ! is_array( $next ) || ( $next['path'] ?? null ) !== $result['path']
				|| ( $next['offset'] ?? null ) !== $result['next_offset'] || ( $next['expected_sha256'] ?? null ) !== $sha
				|| ( $next['encoding'] ?? null ) !== $encoding || ! is_int( $next['max_bytes'] ?? null )
				|| $next['max_bytes'] < 1 || $next['max_bytes'] > $limit ) { return false; }
		}
		$text = $result['text'] ?? null;
		$is_utf8 = in_array( strtolower( $encoding ), array( 'utf-8', 'utf8', 'utf_8' ), true );
		$page_sha = $result['page_sha256'] ?? null;
		$boundary_raw = null;
		if ( $bytes > $limit ) {
			// Local extends a short page by at most three bytes to finish the
			// first character. Non-UTF-8 reads carry the original bytes because
			// the JSON text is already transcoded to UTF-8.
			if ( false !== ( $result['binary'] ?? null ) || $bytes > $limit + 3
				|| ! is_string( $text ) || ! is_string( $page_sha ) ) { return false; }
			if ( $is_utf8 ) {
				if ( $bytes > 4 || 1 !== preg_match( '/\A.\z/us', $text ) ) { return false; }
			} else {
				$boundary = $result['boundary_base64'] ?? null;
				if ( ! is_string( $boundary ) || strlen( $boundary ) !== 4 * (int) ceil( $bytes / 3 )
					|| 1 !== preg_match( '/\A.?\z/us', $text ) ) { return false; }
				$boundary_raw = base64_decode( $boundary, true );
				if ( false === $boundary_raw || base64_encode( $boundary_raw ) !== $boundary ) { return false; }
			}
		}
		if ( 'base64' === $encoding ) {
			$encoded = $result['content'] ?? null;
			if ( 'base64' !== ( $result['encoding'] ?? null ) || true !== ( $result['binary'] ?? null )
				|| ! is_string( $encoded ) || strlen( $encoded ) !== 4 * (int) ceil( $bytes / 3 )
				|| ! is_string( $page_sha ) ) { return false; }
			$decoded = base64_decode( $encoded, true );
			if ( false === $decoded || base64_encode( $decoded ) !== $encoded ) { return false; }
			$raw = $decoded;
		} elseif ( true === ( $result['binary'] ?? null ) ) {
			$hex = $result['hex'] ?? null;
			if ( ! is_string( $hex ) || strlen( $hex ) !== 2 * $bytes
				|| strlen( $hex ) !== strspn( $hex, '0123456789abcdef' ) ) { return false; }
			$raw = hex2bin( $hex );
		} else {
			if ( false !== ( $result['binary'] ?? null ) || ! is_string( $text ) ) { return false; }
			if ( null === $boundary_raw && ! $is_utf8 && 'ascii' !== strtolower( $encoding ) ) { return true; }
			$raw = $boundary_raw ?? $text;
		}
		return is_string( $raw ) && strlen( $raw ) === $bytes
			&& ( ! array_key_exists( 'page_sha256', $result ) || ( is_string( $page_sha ) && hash_equals( $page_sha, hash( 'sha256', $raw ) ) ) )
			&& ( $offset > 0 || $more || hash_equals( $sha, hash( 'sha256', $raw ) ) );
	}

	private static function local_file_batch_verified( array $result, array $args, string $encoding ): bool {
		$paths = $args['paths'] ?? null;
		$start = $args['start_index'] ?? 0;
		$limit = $args['max_bytes_per_file'] ?? 4096;
		$items = $result['items'] ?? null;
		if ( ! is_array( $paths ) || ! array_is_list( $paths ) || count( $paths ) < 1 || count( $paths ) > 16
			|| ! is_int( $start ) || $start < 0 || $start > count( $paths )
			|| ! is_int( $limit ) || $limit < 1 || $limit > 8192
			|| ! is_array( $items ) || ! array_is_list( $items ) || count( $items ) > count( $paths ) - $start
			|| ( $result['total'] ?? null ) !== count( $paths ) ) { return false; }
		$end = $start + count( $items );
		$done = $end === count( $paths );
		if ( ( $result['complete'] ?? null ) !== $done || ! array_key_exists( 'next_index', $result )
			|| ( ! $done && $end === $start ) || $result['next_index'] !== ( $done ? null : $end ) ) { return false; }
		foreach ( $items as $index => $item ) {
			if ( ! is_array( $item ) || ( $item['index'] ?? null ) !== $start + $index ) { return false; }
			if ( false === ( $item['ok'] ?? null ) && is_string( $item['error'] ?? null ) && '' !== $item['error'] ) { continue; }
			if ( true !== ( $item['ok'] ?? null ) || ! is_array( $item['file'] ?? null )
				|| ! self::local_file_page_verified( $item['file'], $encoding, 0, $limit ) ) { return false; }
		}
		return true;
	}

	private static function local_analysis_verified( array $result, array $args ): bool {
		$kind = $args['kind'] ?? 'auto';
		if ( 'auto' === $kind ) {
			$extension = strtolower( pathinfo( self::text_value( $args['path'] ?? '' ), PATHINFO_EXTENSION ) );
			$kind = match ( $extension ) {
				'pdf', 'docx', 'json' => $extension,
				'xlsx', 'xlsm' => 'xlsx',
				'csv', 'tsv' => 'csv',
				default => 'text',
			};
		}
		$size = $result['size'] ?? null;
		$limit = $args['max_bytes'] ?? 8388608;
		if ( $kind !== ( $result['kind'] ?? null ) || ! is_int( $size ) || $size < 0
			|| ! is_int( $limit ) || $limit < 1 || $size > min( 33554432, $limit ) ) { return false; }
		if ( 'text' === $kind ) {
			return is_string( $result['preview'] ?? null ) && is_int( $result['lines'] ?? null )
				&& is_int( $result['words'] ?? null ) && is_int( $result['characters'] ?? null );
		}
		if ( 'json' === $kind ) { return is_string( $result['shape']['type'] ?? null ); }
		if ( 'csv' === $kind ) {
			return is_int( $result['rows'] ?? null ) && is_int( $result['columns'] ?? null ) && $result['columns'] >= 0
				&& is_array( $result['header'] ?? null ) && count( $result['header'] ) === $result['columns']
				&& is_array( $result['column_summary'] ?? null ) && count( $result['column_summary'] ) === min( 500, $result['columns'] );
		}
		$sha = $result['sha256'] ?? '';
		$offset = $args['offset'] ?? 0;
		$next = $result['next_offset'] ?? null;
		if ( ! in_array( $kind, array( 'pdf', 'docx', 'xlsx' ), true ) || ! self::local_digest_matches( $sha )
			|| ( $args['expected_sha256'] ?? $sha ) !== $sha || ! is_int( $offset ) || $offset < 0
			|| ( $result['offset'] ?? null ) !== $offset || ! array_key_exists( 'next_offset', $result )
			|| ( $result['complete'] ?? null ) !== ( null === $next ) ) { return false; }

		if ( 'xlsx' === $kind ) {
			$rows = $result['rows'] ?? null;
			$row_limit = $args['limit'] ?? 10;
			$column = $args['column_start'] ?? 0;
			$column_limit = $args['column_limit'] ?? 10;
			if ( ! is_int( $row_limit ) || $row_limit < 1 || $row_limit > 50 || ! is_int( $column ) || $column < 0 || $column >= 16384
				|| ! is_int( $column_limit ) || $column_limit < 1 || $column_limit > 50 ) { return false; }
			$width = min( $column_limit, 16384 - $column );
			$sheet = $result['sheet'] ?? null;
			return is_string( $sheet ) && '' !== $sheet && ( $args['sheet'] ?? $sheet ) === $sheet
				&& ( $result['column_start'] ?? null ) === $column && ( $result['column_count'] ?? null ) === $width
				&& is_array( $rows ) && array_is_list( $rows ) && count( $rows ) <= $row_limit
				&& ( null === $next || ( count( $rows ) === $row_limit && $next === $offset + count( $rows ) ) )
				&& count( $rows ) === count( array_filter( $rows, static function ( $row ) use ( $width ) {
					return is_array( $row ) && array_is_list( $row ) && count( $row ) === $width
						&& count( $row ) === count( array_filter( $row, static fn( $cell ) => is_array( $cell )
							&& is_string( $cell['type'] ?? null ) && array_key_exists( 'value', $cell ) ) );
				} ) );
		}
		$pages = $result['page_count'] ?? null;
		$text = $result['text'] ?? null;
		$text_offset = 'docx' === $kind ? $offset : ( $args['text_offset'] ?? 0 );
		if ( 'pdf' === $kind ) {
			if ( ! is_int( $pages ) || $pages < 0 || $offset > $pages || ! array_key_exists( 'next_text_offset', $result ) ) { return false; }
			if ( $offset === $pages ) { return 0 === $text_offset && '' === $text && null === $next && null === $result['next_text_offset']; }
			if ( ( $result['page_number'] ?? null ) !== $offset + 1 ) { return false; }
		}
		$length = $result['text_chars'] ?? null;
		$chars = is_string( $text ) && strlen( $text ) <= 24000 ? preg_match_all( '/./us', $text ) : false;
		$text_limit = $args['limit'] ?? 6000;
		if ( false === $chars || ! is_int( $length ) || ! is_int( $text_offset ) || $text_offset < 0
			|| $text_offset > $length || ( $result['text_offset'] ?? null ) !== $text_offset || ! is_int( $text_limit )
			|| $text_limit < 1 || $text_limit > 6000
			|| $chars !== min( $text_limit, $length - $text_offset ) ) { return false; }
		$text_end = $text_offset + $chars;
		$next_text = $text_end < $length ? $text_end : null;
		if ( 'docx' === $kind ) { return $next === $next_text; }
		return $result['next_text_offset'] === $next_text
			&& $next === ( null !== $next_text ? $offset : ( $offset + 1 < $pages ? $offset + 1 : null ) );
	}

	private static function local_digest_matches( $value, ?int $length = 64 ): bool {
		return is_string( $value ) && ( null === $length ? strlen( $value ) <= 256 : strlen( $value ) === $length )
			&& 1 === preg_match( '/\A(?:[a-f0-9]{2})+\z/', $value );
	}

	private static function local_file_metadata_verified( string $action, array $result, array $args ): bool {
		if ( in_array( $action, array( 'local.fs.list', 'local.fs.find' ), true ) ) {
			$list = 'local.fs.list' === $action;
			$entries = $result[$list ? 'entries' : 'results'] ?? null;
			if ( ! is_bool( $result['truncated'] ?? null ) || ! is_array( $entries ) || ! array_is_list( $entries )
				|| ( $list && '' === self::text_value( $result['root'] ?? '' ) )
				|| count( $entries ) > ( $list ? 50000 : 10000 ) ) { return false; }
			foreach ( $entries as $entry ) {
				if ( ! is_array( $entry ) || '' === self::text_value( $entry['path'] ?? '' )
					|| ( $list && ! in_array( $entry['kind'] ?? '', array( 'file', 'dir' ), true ) )
					|| ( ! $list && '' === self::text_value( $entry['relative'] ?? '' ) ) ) { return false; }
			}
			return true;
		}
		if ( '' === self::text_value( $result['path'] ?? '' ) || ! is_int( $result['size'] ?? null ) || $result['size'] < 0 ) { return false; }
		if ( 'local.fs.hash' === $action ) {
			$algorithm = $args['algorithm'] ?? 'sha256';
			return is_string( $algorithm ) && ( $result['algorithm'] ?? null ) === $algorithm
				&& self::local_digest_matches( $result['digest'] ?? null, 'sha256' === strtolower( $algorithm ) ? 64 : null );
		}
		return is_int( $result['mtime_ns'] ?? null ) && is_string( $result['name'] ?? null )
			&& match ( $result['kind'] ?? '' ) {
				'file' => self::local_digest_matches( $result['sha256'] ?? null ),
				'dir' => array_key_exists( 'sha256', $result ) && null === $result['sha256'],
				default => false,
			};
	}

	private static function local_search_record_valid( $search ): bool {
		return is_array( $search ) && 1 === preg_match( '/\A[a-f0-9]{40}\z/', self::text_value( $search['id'] ?? '' ) )
			&& in_array( $search['state'] ?? '', array( 'queued', 'running', 'completed', 'expired', 'cancelled' ), true )
			&& is_bool( $search['partial'] ?? null ) && is_int( $search['files_scanned'] ?? null ) && $search['files_scanned'] >= 0
			&& is_int( $search['matches'] ?? null ) && $search['matches'] >= 0 && $search['matches'] <= 2000
			&& is_int( $search['poll_after_ms'] ?? null ) && $search['poll_after_ms'] > 0;
	}

	private static function local_search_verified( string $action, array $result, array $args, string $task_id ): bool {
		if ( 'local.fs.search.list' === $action ) {
			$searches = $result['searches'] ?? null;
			return is_array( $searches ) && array_is_list( $searches ) && count( $searches ) <= 16
				&& count( $searches ) === count( array_filter( $searches, array( self::class, 'local_search_record_valid' ) ) );
		}
		$search = $result['search'] ?? null;
		if ( ! self::local_search_record_valid( $search ) ) { return false; }
		if ( 'local.fs.search.start' === $action ) {
			$owner = self::text_value( $args['_prstudio_owner_hash'] ?? '' );
			return 1 === preg_match( '/\A[a-f0-9]{64}\z/', $owner )
				&& hash_equals( substr( hash( 'sha256', $owner . ':' . $task_id ), 0, 40 ), $search['id'] );
		}
		if ( ( $args['search_id'] ?? null ) !== $search['id'] ) { return false; }
		$active = in_array( $search['state'], array( 'queued', 'running' ), true );
		if ( 'local.fs.search.cancel' === $action ) { return ! $active; }
		$offset = $args['offset'] ?? 0;
		$limit = $args['limit'] ?? 32;
		$rows = $result['results'] ?? null;
		if ( ! is_int( $offset ) || $offset < 0 || ! is_int( $limit ) || $limit < 1 || $limit > 48
			|| ! is_array( $rows ) || ! array_is_list( $rows ) || count( $rows ) > $limit
			|| $offset + count( $rows ) > $search['matches'] || ! array_key_exists( 'next_offset', $result ) ) { return false; }
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! is_string( $row['relative'] ?? null ) || '' === $row['relative'] ) { return false; }
		}
		$end = $offset + count( $rows );
		return ( $active || $end === $search['matches'] || $end > $offset )
			&& $result['next_offset'] === ( $active || $end < $search['matches'] ? $end : null );
	}

	private static function local_process_row_valid( $process ): bool {
		return is_array( $process ) && '' !== self::text_value( $process['process_id'] ?? '' )
			&& '' !== self::text_value( $process['status'] ?? '' ) && is_bool( $process['interactive_attached'] ?? null );
	}

	private static function local_archive_verified( array $result, array $args ): bool {
		$format = $result['format'] ?? '';
		$offset = max( 0, (int) ( $args['offset'] ?? 0 ) );
		$limit = max( 1, min( 128, (int) ( $args['max_entries'] ?? 10000 ) ) );
		$rows = $result['entries'] ?? null;
		$truncated = $result['truncated'] ?? null;
		if ( ! in_array( $format, array( 'zip', 'tar', '7z-compatible' ), true ) || ( $result['offset'] ?? null ) !== $offset
			|| ! is_array( $rows ) || ! array_is_list( $rows ) || count( $rows ) > $limit || ! is_bool( $truncated ) ) { return false; }
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || '' === self::text_value( $row['path'] ?? '' ) ) { return false; }
			if ( '7z-compatible' !== $format && ( ! is_int( $row['size'] ?? null ) || $row['size'] < 0
				|| ! is_bool( $row['dir'] ?? null ) ) ) { return false; }
		}
		if ( ! $truncated ) { return array_key_exists( 'next_offset', $result ) && null === $result['next_offset']; }
		$next = $result['next_arguments'] ?? array();
		return count( $rows ) > 0 && ( $result['next_offset'] ?? null ) === $offset + count( $rows )
			&& is_array( $next ) && ( $next['offset'] ?? null ) === $result['next_offset']
			&& ( $next['archive'] ?? null ) === ( $args['archive'] ?? '' ) && ( $next['max_entries'] ?? null ) === $limit;
	}

	private static function local_process_verified( string $action, array $result, array $args ): bool {
		if ( 'local.process.list' === $action ) {
			return array_is_list( $result )
				&& count( $result ) === count( array_filter( $result, array( self::class, 'local_process_row_valid' ) ) );
		}
		$process_id = self::text_value( $args['process_id'] ?? '' );
		if ( '' === $process_id ) { return false; }
		if ( 'local.process.status' === $action ) {
			return self::local_process_row_valid( $result ) && $process_id === $result['process_id'];
		}
		$offset = max( 0, (int) ( $args['offset'] ?? 0 ) );
		$limit = max( 1, min( 8388608, (int) ( $args['limit'] ?? 1048576 ) ) );
		$bytes = $result['bytes'] ?? null;
		$size = $result['total_bytes'] ?? null;
		$text = $result['text'] ?? null;
		$next = $result['next_arguments'] ?? null;
		$continuation_valid = null === $next || ( is_array( $next ) && ( $next['process_id'] ?? '' ) === $process_id
			&& ( $next['offset'] ?? null ) === ( $result['next_offset'] ?? '' )
			&& ( $next['stream'] ?? null ) === ( $result['stream'] ?? '' )
			&& ( $next['limit'] ?? null ) === min( 16384, $limit ) );
		return ( $args['stream'] ?? 'stdout' ) === ( $result['stream'] ?? null ) && ( $result['offset'] ?? null ) === $offset
			&& is_int( $size ) && $size >= 0 && is_int( $bytes ) && $bytes >= 0
			&& $bytes <= min( $limit + 3, max( 0, $size - $offset ) ) && is_string( $text )
			&& strlen( $text ) <= 65536 && ! str_starts_with( $text, 'data:image/' ) && $continuation_valid
			&& ( $result['next_offset'] ?? null ) === $offset + $bytes
			&& ( $result['truncated'] ?? null ) === ( $offset + $bytes < $size );
	}

	private static function local_read_verification( array $task, array $result ): array {
		$action = $task['action'];
		$args = (array) ( $task['arguments'] ?? array() );
		$task_id = self::text_value( $task['task_uuid'] ?? '' );
		$encoding = self::text_value( $args['encoding'] ?? 'utf-8' );
		$valid = '' !== $task_id && '' !== self::text_value( $task['device_uuid'] ?? '' )
			&& empty( $result['degraded'] ) && empty( $result['error'] ) && false !== ( $result['ok'] ?? true );
		$limit = max( 0, min( 'base64' === $encoding ? 32768 : 16777216, (int) ( $args['max_bytes'] ?? $args['limit'] ?? 1048576 ) ) );
		$valid = $valid && match ( $action ) {
			'local.status' => true === ( $result['ok'] ?? false ) && in_array( $result['platform'] ?? '', array( 'nt', 'posix' ), true )
				&& is_array( $result['tools'] ?? null ) && is_array( $result['browser'] ?? null ),
			'local.fs.read' => ( ! isset( $args['expected_sha256'] ) || ( is_string( $args['expected_sha256'] )
				&& strtolower( $args['expected_sha256'] ) === ( $result['sha256'] ?? null ) ) )
				&& self::local_file_page_verified( $result, $encoding, max( 0, (int) ( $args['offset'] ?? 0 ) ), $limit ),
			'local.fs.read_many' => self::local_file_batch_verified( $result, $args, $encoding ),
			'local.analysis.file' => self::local_analysis_verified( $result, $args ),
			'local.archive.inspect' => self::local_archive_verified( $result, $args ),
			'local.fs.search.start', 'local.fs.search.results', 'local.fs.search.list', 'local.fs.search.cancel' => self::local_search_verified( $action, $result, $args, $task_id ),
			'local.process.list', 'local.process.status', 'local.process.read' => self::local_process_verified( $action, $result, $args ),
            'local.fs.watch.list', 'local.fs.watch.poll' => self::local_watch_verified($action,$result,$args),
			default => self::local_file_metadata_verified( $action, $result, $args ),
		};
		return array( 'ok'=>$valid, 'blocking'=>false, 'verifier'=>'prstudio_uc_verifier', 'task_id'=>$task_id,
			'action'=>$action, 'step_type'=>'local_read', 'evidence_hash'=>hash( 'sha256', PRSTUDIO_UC_Idempotency::canonical_json( $result ) ),
			'effect_verified'=>null, 'verification_strength'=>$valid ? 'authenticated_local_read_receipt' : '',
			'reason'=>$valid ? '' : 'local_read_result_schema_invalid', 'verified_gmt'=>gmdate( 'c' ) );
	}

	public static function browser_result( array $task, array $result ): array {
		if ( in_array( $task['action'] ?? '', array( 'playwright_flow', 'browser_batch' ), true ) ) {
			return self::browser_flow_verification( $task, $result );
		}
		if ( in_array( $task['action'] ?? '', self::LOCAL_READS, true ) ) {
			return self::local_read_verification( $task, $result );
		}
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
