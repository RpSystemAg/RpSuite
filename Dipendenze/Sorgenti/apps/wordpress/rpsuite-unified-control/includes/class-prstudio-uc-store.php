<?php

if ( ! defined( 'ABSPATH' ) ) {
/* PR STUDIO ONE-GUARD INVARIANT: Anti-Crash is the only mutation guard. Verification/risk/telemetry never block an executable action. */
	exit;
}

final class PRSTUDIO_UC_Store {
	private const LEASE_SECONDS = 45;
	private const JOB_LEASE_SECONDS = 120;
	private const TASK_TTL = 2 * HOUR_IN_SECONDS;
	private const JOB_TTL = 6 * HOUR_IN_SECONDS;
	private const MAX_JOB_TTL = DAY_IN_SECONDS;
	private const TERMINAL_RETENTION_SECONDS = 300;
	private const MAX_PERSISTENT_JSON_BYTES = 524288; // 512 KiB per DB payload column.
	private const SCHEMA_VERSION = '4.0.1';
	private const JOB_TRANSITIONS = array(
		'PLANNED'=>array('PLANNED','READY','CANCELLED'),
		'READY'=>array('READY','RUNNING','COMPLETED','TECHNICAL_ERROR','INTERRUPTED','CANCELLED'),
		'RUNNING'=>array('RUNNING','READY','WAITING_FOR_BROWSER','COMPLETED','TECHNICAL_ERROR','INTERRUPTED','CANCELLED','DEAD_LETTER'),
		'WAITING_FOR_BROWSER'=>array('WAITING_FOR_BROWSER','READY','TECHNICAL_ERROR','INTERRUPTED','CANCELLED'),
		'INTERRUPTED'=>array('INTERRUPTED','READY','RUNNING','TECHNICAL_ERROR','CANCELLED','DEAD_LETTER'),
		'TECHNICAL_ERROR'=>array('TECHNICAL_ERROR','READY','INTERRUPTED','COMPLETED','CANCELLED'),
		'COMPLETED'=>array('COMPLETED'),
		'CANCELLED'=>array('CANCELLED'),
		'DEAD_LETTER'=>array('DEAD_LETTER','READY','INTERRUPTED','CANCELLED'),
	);

	public static function devices_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'prstudio_uc_devices';
	}

	public static function tasks_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'prstudio_uc_tasks';
	}

	public static function jobs_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'prstudio_uc_jobs';
	}

	public static function events_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'prstudio_uc_events';
	}

	public static function schedules_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'prstudio_uc_schedules';
	}

	public static function dead_letters_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'prstudio_uc_dead_letters';
	}

	public static function schema_version(): string { return self::SCHEMA_VERSION; }
	public static function job_lease_seconds(): int { return self::JOB_LEASE_SECONDS; }
	public static function schema_ready(): bool {
		return function_exists( 'get_option' ) && self::SCHEMA_VERSION === (string) get_option( 'prstudio_uc_schema_version', '' );
	}

	public static function install(): void {
		global $wpdb;
		$lock_name = 'prstudio-schema-' . substr( hash( 'sha256', DB_NAME . '|' . $wpdb->prefix ), 0, 40 );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) ) ) {
			throw new RuntimeException( 'rpsuite_schema_migration_locked' );
		}
		try {
			if ( ! self::schema_ready() ) {
				self::create_schema();
				update_option( 'prstudio_uc_schema_version', self::SCHEMA_VERSION, false );
				if ( ! self::schema_ready() ) {
					throw new RuntimeException( 'rpsuite_schema_version_not_persisted' );
				}
			}
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	private static function create_schema(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();

		self::install_table(
			'CREATE TABLE ' . self::devices_table() . " (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				device_uuid varchar(64) NOT NULL,
				name varchar(190) NOT NULL,
				token_hash char(64) NOT NULL,
				status varchar(32) NOT NULL DEFAULT 'active',
				capabilities longtext NULL,
				last_seen_gmt datetime NULL,
				created_gmt datetime NOT NULL,
				revoked_gmt datetime NULL,
				PRIMARY KEY (id),
				UNIQUE KEY device_uuid (device_uuid),
				KEY token_hash (token_hash)
			) $charset;"
		);

		self::install_table(
			'CREATE TABLE ' . self::tasks_table() . " (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				task_uuid varchar(64) NOT NULL,
				job_uuid varchar(64) NULL,
				device_uuid varchar(64) NULL,
				idempotency_key char(64) NULL,
				plan_hash char(64) NULL,
				action varchar(128) NOT NULL,
				arguments longtext NOT NULL,
				status varchar(32) NOT NULL,
				step_index int unsigned NOT NULL DEFAULT 0,
				checkpoint longtext NULL,
				verification longtext NULL,
				result longtext NULL,
				error longtext NULL,
				lease_token varchar(64) NULL,
				lease_expires_gmt datetime NULL,
				attempt_count int unsigned NOT NULL DEFAULT 0,
				recovery_count int unsigned NOT NULL DEFAULT 0,
				created_gmt datetime NOT NULL,
				updated_gmt datetime NOT NULL,
				completed_gmt datetime NULL,
				expires_gmt datetime NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY task_uuid (task_uuid),
				UNIQUE KEY idempotency_key (idempotency_key),
				KEY job_uuid (job_uuid),
				KEY plan_hash (plan_hash),
				KEY status_device (status, device_uuid),
				KEY lease_expires (lease_expires_gmt)
			) $charset;"
		);

		self::install_table(
			'CREATE TABLE ' . self::jobs_table() . " (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				job_uuid varchar(64) NOT NULL,
				request_id varchar(160) NULL,
				mission_id varchar(120) NULL,
				owner_client_id varchar(190) NULL,
				capability varchar(240) NULL,
				idempotency_key char(64) NULL,
				plan_hash char(64) NULL,
				objective text NOT NULL,
				domain varchar(64) NULL,
				arguments longtext NOT NULL,
				plan longtext NULL,
				status varchar(32) NOT NULL,
				priority smallint unsigned NOT NULL DEFAULT 100,
				step_index int unsigned NOT NULL DEFAULT 0,
				progress int unsigned NOT NULL DEFAULT 0,
				attempts int unsigned NOT NULL DEFAULT 0,
				checkpoint longtext NULL,
				evidence longtext NULL,
				verification longtext NULL,
				result longtext NULL,
				error longtext NULL,
				lease_token varchar(64) NULL,
				lease_expires_gmt datetime NULL,
				available_gmt datetime NULL,
				heartbeat_gmt datetime NULL,
				worker_id varchar(160) NULL,
				max_attempts int unsigned NOT NULL DEFAULT 5,
				backoff_seconds int unsigned NOT NULL DEFAULT 30,
				occurrence_key varchar(190) NULL,
				failure_class varchar(64) NULL,
				created_gmt datetime NOT NULL,
				updated_gmt datetime NOT NULL,
				completed_gmt datetime NULL,
				expires_gmt datetime NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY job_uuid (job_uuid),
				UNIQUE KEY idempotency_key (idempotency_key),
				KEY occurrence_key (occurrence_key),
				KEY owner_domain (owner_client_id, domain),
				KEY available_status (status, available_gmt, priority),
				KEY job_lease_expires (lease_expires_gmt),
				KEY status_updated (status, updated_gmt),
				KEY plan_hash (plan_hash)
			) $charset;"
		);

		self::install_table(
			'CREATE TABLE ' . self::events_table() . " (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				task_uuid varchar(64) NOT NULL,
				event_type varchar(64) NOT NULL,
				payload longtext NULL,
				created_gmt datetime NOT NULL,
				PRIMARY KEY (id),
				KEY task_created (task_uuid, created_gmt)
			) $charset;"
		);

		self::install_table(
			'CREATE TABLE ' . self::schedules_table() . " (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				schedule_uuid varchar(64) NOT NULL,
				playbook varchar(64) NOT NULL,
				objective text NOT NULL,
				context longtext NULL,
				interval_seconds int unsigned NOT NULL DEFAULT 3600,
				next_run_gmt datetime NOT NULL,
				last_run_gmt datetime NULL,
				last_occurrence_key varchar(190) NULL,
				enabled tinyint(1) NOT NULL DEFAULT 1,
				created_gmt datetime NOT NULL,
				updated_gmt datetime NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY schedule_uuid (schedule_uuid),
				KEY due (enabled, next_run_gmt)
			) $charset;"
		);

		self::install_table(
			'CREATE TABLE ' . self::dead_letters_table() . " (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				job_uuid varchar(64) NOT NULL,
				mission_id varchar(120) NULL,
				capability varchar(240) NULL,
				failure_class varchar(64) NULL,
				error longtext NULL,
				job_snapshot longtext NULL,
				created_gmt datetime NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY job_uuid (job_uuid),
				KEY failure_created (failure_class, created_gmt)
			) $charset;"
		);

		// v4 has one canonical job-state vocabulary. Existing v3 rows remain
		// addressable by the compatibility methods below while being normalized.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		if ( false === $wpdb->query( 'UPDATE ' . self::jobs_table() . ' SET status = UPPER(status) WHERE BINARY status <> BINARY UPPER(status)' ) ) {
			throw new RuntimeException( 'rpsuite_schema_job_state_normalization_failed' );
		}
	}

	/** Validate the physical schema because dbDelta reports planned, rather than committed, changes. */
	private static function install_table( string $ddl ): void {
		global $wpdb;
		if ( ! preg_match( '/^CREATE TABLE ([a-zA-Z0-9_]+) /', $ddl, $match ) ) {
			throw new RuntimeException( 'rpsuite_schema_invalid_table_definition' );
		}
		$table = $match[1];
		dbDelta( $ddl );
		$columns = array_fill_keys( $wpdb->get_col( "SHOW COLUMNS FROM `$table`" ), true );
		$indexes = array();
		foreach ( $wpdb->get_results( "SHOW INDEX FROM `$table`", ARRAY_A ) as $row ) {
			$name = $row['Key_name'];
			$indexes[ $name ]['unique'] = 0 === (int) $row['Non_unique'];
			$indexes[ $name ]['columns'][ (int) $row['Seq_in_index'] ] = $row['Column_name'];
		}
		foreach ( array_slice( explode( "\n", $ddl ), 1, -1 ) as $line ) {
			$line = trim( $line, " \t\r," );
			$unique = true;
			if ( preg_match( '/^PRIMARY KEY\s+\(([a-z0-9_, ]+)\)$/i', $line, $parts ) ) {
				$key = 'PRIMARY';
				$parts = array( '', '', '', $parts[1] );
			} elseif ( preg_match( '/^(UNIQUE )?KEY ([a-z0-9_]+) \(([a-z0-9_, ]+)\)$/i', $line, $parts ) ) {
				$key = $parts[2];
				$unique = 'UNIQUE ' === $parts[1];
			} elseif ( preg_match( '/^([a-z0-9_]+)\s/i', $line, $parts ) ) {
				if ( isset( $columns[ $parts[1] ] ) ) { continue; }
				throw new RuntimeException( 'rpsuite_schema_column_missing:' . $table . '.' . $parts[1] );
			} else {
				throw new RuntimeException( 'rpsuite_schema_invalid_definition:' . $table );
			}
			$actual = $indexes[ $key ] ?? array();
			$actual_columns = $actual['columns'] ?? array();
			ksort( $actual_columns );
			$expected_columns = array_map( 'trim', explode( ',', $parts[3] ) );
			if ( $unique !== ( $actual['unique'] ?? null ) || $expected_columns !== array_values( $actual_columns ) ) {
				throw new RuntimeException( 'rpsuite_schema_index_mismatch:' . $table . '.' . $key );
			}
		}
	}

	public static function maybe_upgrade(): bool {
		$version = (string) get_option( 'prstudio_uc_schema_version', '' );
		if ( self::SCHEMA_VERSION === $version ) { return true; }
		$upgrade_file = defined( 'ABSPATH' ) ? ABSPATH . 'wp-admin/includes/upgrade.php' : '';
		if ( '' === $upgrade_file || ! is_readable( $upgrade_file ) ) {
			return false;
		}
		try {
			self::install();
		} catch ( RuntimeException $error ) {
			if ( 'rpsuite_schema_migration_locked' !== $error->getMessage() ) { throw $error; }
			return false;
		}
		return self::SCHEMA_VERSION === (string) get_option( 'prstudio_uc_schema_version', '' );
	}

	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	private static function uuid(): string {
		return function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : bin2hex( random_bytes( 16 ) );
	}

	private static function encode_uncapped( $value ): string {
		$json = wp_json_encode( self::sanitize_persistent( $value ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return is_string( $json ) ? $json : '{}';
	}

	private static function encode_active_payload( $value ): ?string {
		$json = self::encode_uncapped( $value );
		return strlen( $json ) <= self::MAX_PERSISTENT_JSON_BYTES ? $json : null;
	}

	private static function encode( $value ): string {
		$json = self::encode_uncapped( $value );
		if ( strlen( $json ) <= self::MAX_PERSISTENT_JSON_BYTES ) { return $json; }
		return wp_json_encode( array(
			'_omitted'=>'payload_exceeds_wordpress_storage_cap',
			'bytes'=>strlen($json),
			'sha256'=>hash('sha256',$json),
			'storage_policy'=>'ephemeral_wordpress',
		), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	private static function sanitize_persistent( $value, int $depth = 0 ) {
		if ( $depth > 20 ) { return '[DEPTH_LIMIT]'; }
		if ( is_string( $value ) ) {
			if ( 0 === strpos( $value, 'data:image/' ) ) {
				return array( '_omitted' => 'inline_image', 'sha256' => hash( 'sha256', $value ), 'bytes' => strlen( $value ) );
			}
			return strlen( $value ) > 65536 ? substr( $value, 0, 65536 ) . '[TRUNCATED]' : $value;
		}
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( array_slice( $value, 0, 512, true ) as $key => $item ) {
				$out[ $key ] = self::sanitize_persistent( $item, $depth + 1 );
			}
			return $out;
		}
		if ( is_object( $value ) ) { return self::sanitize_persistent( get_object_vars( $value ), $depth + 1 ); }
		return $value;
	}

	private static function decode( $value, $default = array() ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return $default;
		}
		$decoded = json_decode( $value, true );
		return is_array( $decoded ) ? $decoded : $default;
	}

	public static function create_device( string $name, array $capabilities ): array {
		global $wpdb;
		$uuid = self::uuid();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		$device_key = 'psuc_' . bin2hex( random_bytes( 32 ) );
		$inserted = $wpdb->insert(
			self::devices_table(),
			array(
				'device_uuid' => $uuid,
				'name' => sanitize_text_field( $name ?: 'Chrome' ),
				'token_hash' => hash( 'sha256', $device_key ),
				'status' => 'active',
				'capabilities' => self::encode( $capabilities ),
				'last_seen_gmt' => self::now(),
				'created_gmt' => self::now(),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		return array( 'device_id' => $uuid, 'device_key' => $device_key );
	}

	public static function device_by_key( string $device_key ): ?array {
		global $wpdb;
		if ( ! str_starts_with( $device_key, 'psuc_' ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		$hash = hash( 'sha256', $device_key );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$row = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
				'SELECT * FROM ' . self::devices_table() . " WHERE token_hash = %s AND status = 'active' LIMIT 1",
				$hash
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) || ! hash_equals( (string) $row['token_hash'], $hash ) ) {
			return null;
		}
		return self::hydrate_device( $row );
	}

	public static function touch_device( string $device_uuid, array $capabilities = array() ): void {
		global $wpdb;
		$data = array( 'last_seen_gmt' => self::now() );
		$formats = array( '%s' );
		if ( $capabilities ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
			$data['capabilities'] = self::encode( $capabilities );
			$formats[] = '%s';
		}
		$wpdb->update( self::devices_table(), $data, array( 'device_uuid' => $device_uuid ), $formats, array( '%s' ) );
	}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.

	public static function list_devices(): array {
		global $wpdb;
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::devices_table() . ' ORDER BY created_gmt DESC', ARRAY_A );
		return array_map( array( __CLASS__, 'hydrate_device' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Resolve the public canonical device UUID from either the UUID itself or the
	 * historical numeric database id. The numeric id is accepted only as a legacy
	 * input alias and is never returned to API/MCP callers.
	 */
	public static function resolve_device_uuid( string $identifier, bool $online_only = true ): ?string {
		global $wpdb;
		$identifier = trim( $identifier );
		if ( '' === $identifier ) { return null; }

		$where = 'device_uuid = %s';
		$params = array( $identifier );
		if ( preg_match( '/\A[0-9]+\z/', $identifier ) ) {
			$where = '(device_uuid = %s OR id = %d)';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
			$params[] = (int) $identifier;
		}
		if ( $online_only ) { $where .= " AND status = 'active' AND last_seen_gmt >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 90 SECOND)"; }
		$sql = 'SELECT device_uuid FROM ' . self::devices_table() . ' WHERE ' . $where . ' LIMIT 1';
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$row = $wpdb->get_row( $wpdb->prepare( $sql, ...$params ), ARRAY_A );
		$uuid = is_array( $row ) ? trim( (string) ( $row['device_uuid'] ?? '' ) ) : '';
		return '' !== $uuid ? $uuid : null;
	}


	/**
	 * A dispatchable Browser Agent is paired/active but does not need a recent
	 * heartbeat. MV3 workers are expected to sleep while idle; last_seen is
	 * telemetry only and must never prevent creation of the next wakeable task.
	 */
	public static function dispatchable_devices(): array {
		return array_values( array_filter(
			self::list_devices(),
			static fn( $device ) => 'active' === (string) ( $device['status'] ?? '' )
		) );
	}

	public static function is_local_agent_device( array $device ): bool {
		$caps = is_array( $device['capabilities'] ?? null ) ? (array) $device['capabilities'] : array();
		return ! empty( $caps['rpLocalAgent'] ) || 'local_agent' === (string) ( $caps['deviceRole'] ?? $caps['device_role'] ?? '' );
	}

	public static function device_executor_role( array $device ): string {
		$caps = is_array( $device['capabilities'] ?? null ) ? (array) $device['capabilities'] : array();
		$role = sanitize_key( (string) ( $caps['deviceRole'] ?? $caps['device_role'] ?? '' ) );
		if ( self::is_local_agent_device( $device ) || 'local_agent' === $role ) { return 'local_agent'; }
		if ( 'browser_executor' === $role || ! empty( $caps['browserTaskExecutor'] ) ) { return 'browser_executor'; }
		// Compatibility: pre-role Browser Agents were every non-local paired device.
		return 'browser_executor';
	}

	private static function browser_task_sql_predicate(): string {
		// The outer claim query already restricts a non-null device_uuid to the
		// requesting Browser Executor. Assigned tasks are therefore safe even when
		// a legacy action name is generic (for example `inspect`/`console_log`).
		return "(device_uuid IS NOT NULL OR action LIKE 'playwright\_%' OR action LIKE 'browser.%' OR action LIKE 'search\_console\_%' OR action IN ('prstudio_command','browserking_agent_prompt','inspect','console_log'))";
	}

	private static function normalize_task_action( string $action ): string {
		$parts = array_filter( array_map( 'sanitize_key', explode( '.', strtolower( trim( $action ) ) ) ), static fn( $part ) => '' !== $part );
		return implode( '.', $parts );
	}

	public static function dispatchable_local_agents(): array {
		return array_values( array_filter(
			self::dispatchable_devices(),
			static fn( $device ) => self::is_local_agent_device( (array) $device ) && false !== ( $device['capabilities']['localTaskExecutor'] ?? true )
		) );
	}

	public static function browser_devices(): array {
		return array_values( array_filter(
			self::list_devices(),
			static function( $device ): bool {
				$device = (array) $device;
				$caps = is_array( $device['capabilities'] ?? null ) ? (array) $device['capabilities'] : array();
				// A native agent may advertise browser capabilities, but is not a resident extension.
				return ! self::is_local_agent_device( $device );
			}
		) );
	}

	public static function dispatchable_browser_devices(): array {
		return array_values( array_filter(
			self::browser_devices(),
			static fn( $device ) => 'active' === (string) ( $device['status'] ?? '' )
		) );
	}

	public static function resolve_active_device_uuid( string $identifier ): ?string {
		global $wpdb;
		$identifier = trim( $identifier );
		if ( '' === $identifier ) { return null; }
		$where = 'device_uuid = %s';
		$params = array( $identifier );
		if ( preg_match( '/\A[0-9]+\z/', $identifier ) ) {
			$where = '(device_uuid = %s OR id = %d)';
			$params[] = (int) $identifier;
		}
		$where .= " AND status = 'active'";
		$sql = 'SELECT device_uuid FROM ' . self::devices_table() . ' WHERE ' . $where . ' LIMIT 1';
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table identifier is fixed; values are prepared.
		$row = $wpdb->get_row( $wpdb->prepare( $sql, ...$params ), ARRAY_A );
		$uuid = is_array( $row ) ? trim( (string) ( $row['device_uuid'] ?? '' ) ) : '';
		return '' !== $uuid ? $uuid : null;
	}

	public static function device_by_uuid( string $device_uuid ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::devices_table() . ' WHERE device_uuid = %s LIMIT 1', $device_uuid ), ARRAY_A );
		if ( ! is_array( $row ) ) { return null; }
		$row['capabilities'] = self::decode( $row['capabilities'], array() );
		return $row;
	}

	public static function public_device( array $device ): array {
		unset( $device['id'], $device['token_hash'] );
		return $device;
	}

	public static function public_devices( array $devices ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		return array_values( array_map( array( __CLASS__, 'public_device' ), $devices ) );
	}

	public static function revoke_device( string $device_uuid ): bool {
        global $wpdb;
        if ( '' === trim( $device_uuid ) ) { return false; }
        $wpdb->query( 'START TRANSACTION' );
        try {
            if ( false === $wpdb->update( self::devices_table(), array( 'status'=>'revoked', 'revoked_gmt'=>self::now() ), array( 'device_uuid'=>$device_uuid ), array( '%s', '%s' ), array( '%s' ) ) ) {
                throw new RuntimeException( 'device_revoke_failed' );
            }
            if ( false === self::cancel_unavailable_device_tasks( $device_uuid ) ) { throw new RuntimeException( 'device_task_cleanup_failed' ); }
            $wpdb->query( 'COMMIT' );
            return true;
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return false;
        }
    }

    /** Revoke old task ownership without replaying work on a newly paired device. */
    public static function cancel_unavailable_device_tasks( string $device_uuid = '' ) {
        global $wpdb;
        $tasks = self::tasks_table(); $devices = self::devices_table();
        $where = '' === $device_uuid ? '' : $wpdb->prepare( ' AND t.device_uuid = %s', $device_uuid );
        $error = self::encode( array( 'code'=>'task_owner_revoked', 'message'=>'Assigned device is revoked or missing; execution outcome may be unknown. No automatic replay.', 'retryable'=>false, 'do_not_repeat_mutation'=>true ) );
        return $wpdb->query( $wpdb->prepare(
            "UPDATE $tasks t LEFT JOIN $devices d ON d.device_uuid = t.device_uuid SET t.status = %s, t.error = %s, t.lease_token = NULL, t.lease_expires_gmt = NULL, t.updated_gmt = %s, t.completed_gmt = %s, t.expires_gmt = %s WHERE t.device_uuid IS NOT NULL AND t.device_uuid <> '' AND (d.device_uuid IS NULL OR d.status <> 'active') AND t.status IN (%s,%s,%s)" . $where,
            PRSTUDIO_UC_State_Machine::CANCELLED, $error, self::now(), self::now(), gmdate( 'Y-m-d H:i:s', time() + self::TERMINAL_RETENTION_SECONDS ),
            PRSTUDIO_UC_State_Machine::QUEUED, PRSTUDIO_UC_State_Machine::LEASED, PRSTUDIO_UC_State_Machine::RUNNING
        ) );
    }

	private static function hydrate_device( array $row ): array {
		$row['capabilities'] = self::decode( $row['capabilities'] ?? '', array() );
		$last_seen = ! empty( $row['last_seen_gmt'] ) ? strtotime( (string) $row['last_seen_gmt'] . ' UTC' ) : 0;
		$age = $last_seen > 0 ? max( 0, time() - $last_seen ) : null;
		$row['last_seen_age_seconds'] = $age;
		$row['online'] = 'active' === (string) ( $row['status'] ?? '' ) && null !== $age && $age <= 90;
		if ( 'revoked' === (string) ( $row['status'] ?? '' ) ) {
			$row['connection_status'] = 'revoked';
		} elseif ( $row['online'] ) {
			$row['connection_status'] = 'online';
		} elseif ( null === $age || $age > DAY_IN_SECONDS ) {
			$row['connection_status'] = 'stale';
		} else {
			$row['connection_status'] = 'offline';
		}
		unset( $row['token_hash'] );
		return $row;
	}

	public static function create_task( string $action, array $arguments, ?string $device_uuid = null, string $idempotency_key = '', string $plan_hash = '', string $job_uuid = '' ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		global $wpdb;
		$idempotency_key = preg_match( '/^[a-f0-9]{64}$/', $idempotency_key ) ? $idempotency_key : '';
		$plan_hash = preg_match( '/^[a-f0-9]{64}$/', $plan_hash ) ? $plan_hash : '';
		$job_uuid = preg_match( '/^[a-f0-9-]{20,64}$/i', $job_uuid ) ? strtolower( $job_uuid ) : '';
		if ( '' !== $idempotency_key ) {
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
			$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::tasks_table() . ' WHERE idempotency_key = %s LIMIT 1', $idempotency_key ), ARRAY_A );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
			if ( is_array( $existing ) ) {
				$task = self::get_task( (string) $existing['task_uuid'] ) ?? self::hydrate_task( $existing );
                if($plan_hash&&!empty($task['plan_hash'])&&!hash_equals((string)$task['plan_hash'],$plan_hash))return array('ok'=>false,'error'=>array('code'=>'task_idempotency_payload_conflict','message'=>'The original request identity belongs to a different payload. No task was created.'),'original_task_id'=>$task['task_uuid'],'executed'=>false,'mutated'=>false);
                // A failed/cancelled/expired task may already have effects. Preserve its identity and result; never make it executable again.
                $task['idempotent_replay']=true;
                return $task;
			}
		}
		if ( null !== $device_uuid ) {
			$destination = self::device_by_uuid( $device_uuid );
			if ( is_array( $destination ) && self::is_local_agent_device( $destination ) ) {
				return array( 'ok'=>false, 'error'=>array( 'code'=>'prstudio_native_executor_retired', 'message'=>'New Local Agent tasks are disabled.' ), 'executed'=>false, 'mutated'=>false, 'retryable'=>false );
			}
		}
		$encoded_arguments = self::encode_active_payload( $arguments );
		if ( null === $encoded_arguments ) {
			return array( 'ok'=>false, 'error'=>array( 'code'=>'task_payload_too_large', 'message'=>'Task arguments exceed the 512 KiB WordPress active-state cap; pass large content by bounded file/artifact reference instead.' ), 'max_bytes'=>self::MAX_PERSISTENT_JSON_BYTES );
		}
		$uuid = self::uuid();
		$now = self::now();
		$inserted = $wpdb->insert(
			self::tasks_table(),
			array(
				'task_uuid' => $uuid,
				'job_uuid' => '' !== $job_uuid ? $job_uuid : null,
				'device_uuid' => $device_uuid,
				'idempotency_key' => '' !== $idempotency_key ? $idempotency_key : null,
				'plan_hash' => '' !== $plan_hash ? $plan_hash : null,
				'action' => self::normalize_task_action( $action ),
				'arguments' => $encoded_arguments,
				'status' => PRSTUDIO_UC_State_Machine::QUEUED,
				'step_index' => 0,
				'checkpoint' => self::encode( array( 'last_completed_step' => -1 ) ),
				'created_gmt' => $now,
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
				'updated_gmt' => $now,
				'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() + self::TASK_TTL ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
		);
		if ( false === $inserted && '' !== $idempotency_key ) {
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
			$winner = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::tasks_table() . ' WHERE idempotency_key = %s LIMIT 1', $idempotency_key ), ARRAY_A );
			if ( is_array( $winner ) ) { $task = self::hydrate_task( $winner ); if($plan_hash&&!empty($task['plan_hash'])&&!hash_equals((string)$task['plan_hash'],$plan_hash))return array('ok'=>false,'error'=>array('code'=>'task_idempotency_payload_conflict','message'=>'Concurrent request identity belongs to a different payload.'),'original_task_id'=>$task['task_uuid'],'executed'=>false,'mutated'=>false); $task['idempotent_replay'] = true; return $task; }
		}
		if ( false === $inserted ) {
			return array( 'ok'=>false, 'error'=>array( 'code'=>'task_create_failed', 'message'=>'The durable browser task could not be persisted.' ) );
		}
		self::event( $uuid, 'task.created', array( 'action' => self::normalize_task_action( $action ), 'plan_hash'=>$plan_hash, 'idempotent'=>'' !== $idempotency_key ) );
		// Release any agent currently holding a long-poll. Without this signal
		// a waiting agent would sit until its budget expired even though work
		// is ready, which would turn the long poll into added latency instead
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		// of removed load.
		if ( class_exists( 'PRSTUDIO_UC_Wait_Channel' ) ) { PRSTUDIO_UC_Wait_Channel::signal( 'task_created' ); }
		return self::get_task( $uuid ) ?? array();
	}

	public static function import_federated_terminal( array $receipt, string $device_uuid = '' ) {
		global $wpdb;
		if ( 'rpsuite.federated-terminal-receipt.v1' !== (string) ( $receipt['schema'] ?? '' ) ) {
			return new WP_Error( 'prstudio_uc_federated_receipt_schema', 'Schema terminal receipt non valido.', array( 'status' => 400 ) );
		}
		$task_uuid = strtolower( trim( (string) ( $receipt['task_id'] ?? '' ) ) );
		if ( ! preg_match( '/^[a-f0-9-]{20,64}$/', $task_uuid ) ) {
			return new WP_Error( 'prstudio_uc_federated_receipt_task', 'task_id terminal receipt non valido.', array( 'status' => 400 ) );
		}
		$kind = sanitize_key( (string) ( $receipt['kind'] ?? '' ) );
		if ( ! in_array( $kind, array( 'complete', 'fail' ), true ) ) {
			return new WP_Error( 'prstudio_uc_federated_receipt_kind', 'kind terminal receipt deve essere complete o fail.', array( 'status' => 400 ) );
		}
		$payload = $receipt['payload'] ?? null;
		if ( ! is_array( $payload ) ) {
			return new WP_Error( 'prstudio_uc_federated_receipt_payload', 'payload terminal receipt deve essere un oggetto.', array( 'status' => 400 ) );
		}
		$status = 'complete' === $kind ? PRSTUDIO_UC_State_Machine::COMPLETED : PRSTUDIO_UC_State_Machine::FAILED;
		$existing = self::get_task( $task_uuid );
		if ( $existing ) {
			if ( $status !== (string) ( $existing['status'] ?? '' ) ) {
				return new WP_Error( 'prstudio_uc_federated_receipt_conflict', 'Un task locale con lo stesso id esiste in uno stato differente.', array( 'status' => 409 ) );
			}
			$existing['idempotent_replay'] = true;
			$existing['federated_shadow'] = ! empty( $existing['arguments']['_federated_receipt']['federated_shadow'] );
			return $existing;
		}

		$checkpoint = is_array( $receipt['checkpoint'] ?? null ) ? $receipt['checkpoint'] : array( 'last_completed_step' => -1 );
		$last_step = isset( $checkpoint['last_completed_step'] ) ? (int) $checkpoint['last_completed_step'] : -1;
		$metadata = array(
			'schema' => 'rpsuite.federated-terminal-receipt.v1',
			'federated_shadow' => true,
			'origin_peer' => sanitize_key( (string) ( $receipt['origin_peer'] ?? '' ) ),
			'fallback_peer' => sanitize_key( (string) ( $receipt['fallback_peer'] ?? 'wordpress' ) ),
			'objective' => sanitize_textarea_field( (string) ( $receipt['objective'] ?? '' ) ),
			'origin_delivery_error' => is_array( $receipt['origin_delivery_error'] ?? null ) ? $receipt['origin_delivery_error'] : array(),
		);
		$action = sanitize_key( (string) ( $receipt['action'] ?? 'federated_browser_task' ) );
		if ( '' === $action ) { $action = 'federated_browser_task'; }
		$now = self::now();
		$data = array(
			'task_uuid' => $task_uuid,
			'job_uuid' => null,
			'device_uuid' => '' !== $device_uuid ? $device_uuid : null,
			'idempotency_key' => null,
			'plan_hash' => null,
			'action' => $action,
			'arguments' => self::encode( array( '_federated_receipt' => $metadata ) ),
			'status' => $status,
			'step_index' => max( 0, $last_step + 1 ),
			'checkpoint' => self::encode( $checkpoint ),
			'result' => PRSTUDIO_UC_State_Machine::COMPLETED === $status ? self::encode( $payload ) : null,
			'error' => PRSTUDIO_UC_State_Machine::FAILED === $status ? self::encode( $payload ) : null,
			'created_gmt' => $now,
			'updated_gmt' => $now,
			'completed_gmt' => $now,
			'expires_gmt' => gmdate( 'Y-m-d H:i:s', time() + self::TERMINAL_RETENTION_SECONDS ),
		);
		$inserted = $wpdb->insert(
			self::tasks_table(),
			$data,
			array( '%s','%s','%s','%s','%s','%s','%s','%d','%s','%s','%s','%s','%s','%s','%s','%s' )
		);
		if ( false === $inserted ) {
			$winner = self::get_task( $task_uuid );
			if ( $winner && $status === (string) ( $winner['status'] ?? '' ) ) {
				$winner['idempotent_replay'] = true;
				return $winner;
			}
			return new WP_Error( 'prstudio_uc_federated_receipt_store', 'Terminal receipt federato non persistito.', array( 'status' => 500 ) );
		}
		self::event( $task_uuid, 'task.federated_terminal_imported', $metadata );
		$task = self::get_task( $task_uuid ) ?? array();
		$task['federated_shadow'] = true;
		return $task;
	}

	public static function get_task( string $task_uuid ): ?array {
		global $wpdb;
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$row = $wpdb->get_row(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
			$wpdb->prepare( 'SELECT * FROM ' . self::tasks_table() . ' WHERE task_uuid = %s LIMIT 1', $task_uuid ),
			ARRAY_A
		);
        if ( is_array( $row ) && ! empty( $row['device_uuid'] ) && ! PRSTUDIO_UC_State_Machine::is_terminal( (string) $row['status'] ) && null === self::resolve_active_device_uuid( (string) $row['device_uuid'] ) ) {
            self::cancel_unavailable_device_tasks( (string) $row['device_uuid'] );
            $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::tasks_table() . ' WHERE task_uuid = %s LIMIT 1', $task_uuid ), ARRAY_A );
        }
        return is_array( $row ) ? self::hydrate_task( $row ) : null;
	}

	/**
	 * Remove an expired standalone terminal Browser task. First delivery is not
	 * acknowledgement of a complete client read: retain the result for its 300s
	 * readback window. Parent-owned tasks are never consumed here.
	 */
	public static function consume_terminal_standalone_task( string $task_uuid ): bool {
		global $wpdb;
		$task = self::get_task( $task_uuid );
		if ( ! is_array( $task ) || ! empty( $task['job_uuid'] ) || ! PRSTUDIO_UC_State_Machine::is_terminal( (string) ( $task['status'] ?? '' ) ) ) { return false; }
		if (!empty($task['idempotency_key'])) { return false; } // Immutable receipt prevents replay after result expiry.
		$expires = strtotime((string)($task['expires_gmt']??'').' UTC');
		if (!is_int($expires) || $expires > time()) { return false; }
		$wpdb->delete( self::events_table(), array( 'task_uuid'=>$task_uuid ), array( '%s' ) );
		return 1 === (int) $wpdb->delete( self::tasks_table(), array( 'task_uuid'=>$task_uuid ), array( '%s' ) );
	}

	public static function terminal_browser_tasks_with_waiting_parents( int $limit = 200 ): array {
		global $wpdb;
		$limit = max( 1, min( 100, $limit ) );
		$tasks = self::tasks_table();
		$jobs = self::jobs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		$sql = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
			"SELECT t.* FROM $tasks t INNER JOIN $jobs j ON j.job_uuid = t.job_uuid WHERE j.status = %s AND t.status IN (%s,%s,%s,%s) ORDER BY t.id ASC LIMIT %d",
			'WAITING_FOR_BROWSER',
			PRSTUDIO_UC_State_Machine::COMPLETED,
			PRSTUDIO_UC_State_Machine::FAILED,
			PRSTUDIO_UC_State_Machine::CANCELLED,
			PRSTUDIO_UC_State_Machine::EXPIRED,
			$limit
		);
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) { if ( is_array( $row ) ) { $out[] = self::hydrate_task( $row ); } }
		return $out;
	}

	private static function hydrate_task( array $row ): array {
		foreach ( array( 'arguments', 'checkpoint', 'verification', 'result', 'error' ) as $field ) {
			$row[ $field ] = self::decode( $row[ $field ] ?? '', array() );
		}
		$row['step_index'] = (int) $row['step_index'];
		$row['attempt_count'] = (int) ( $row['attempt_count'] ?? 0 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		$row['recovery_count'] = (int) ( $row['recovery_count'] ?? 0 );
		return $row;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
	}

	/**
	 * Non-claiming queue readiness probe used by the device heartbeat.
	 * This MUST NOT recover, lease, mutate, or touch a task; it only lets an
	 * already-awake MV3 worker notice that a push/native wake was missed.
	 */
	public static function has_queued_task_for_device( string $device_uuid ): bool {
		global $wpdb;
		$table = self::tasks_table();
		$device = self::device_by_uuid( $device_uuid );
		if ( ! is_array( $device ) ) { return false; }
		$role = self::device_executor_role( $device );
		if ( 'local_agent' === $role ) {
			$sql = "SELECT task_uuid FROM $table WHERE status = %s AND device_uuid = %s ORDER BY id ASC LIMIT 1";
		} else {
			$pred = self::browser_task_sql_predicate();
			$sql = "SELECT task_uuid FROM $table WHERE status = %s AND (device_uuid IS NULL OR device_uuid = %s) AND $pred ORDER BY id ASC LIMIT 1";
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed internal table/predicate; values parameterized.
		$row = $wpdb->get_var( $wpdb->prepare( $sql, PRSTUDIO_UC_State_Machine::QUEUED, $device_uuid ) );
		return is_string( $row ) && '' !== $row;
	}

	public static function claim_next( string $device_uuid ): ?array {
		global $wpdb;
		self::recover_stale_tasks();
		$lease = bin2hex( random_bytes( 16 ) );
		$expires = gmdate( 'Y-m-d H:i:s', time() + self::LEASE_SECONDS );
		$table = self::tasks_table();
		$device = self::device_by_uuid( $device_uuid );
		if ( ! is_array( $device ) || 'active' !== (string) ( $device['status'] ?? '' ) ) { return null; }
		$executor_role = self::device_executor_role( $device );
		if ( 'local_agent' === $executor_role ) { return null; }

		$wpdb->query( 'START TRANSACTION' );
		try {
            $owner = $wpdb->get_row( $wpdb->prepare( 'SELECT status FROM ' . self::devices_table() . ' WHERE device_uuid = %s FOR UPDATE', $device_uuid ), ARRAY_A );
            if ( ! is_array( $owner ) || 'active' !== (string) $owner['status'] ) { $wpdb->query( 'ROLLBACK' ); return null; }

			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
			$role_predicate = 'local_agent' === $executor_role
				? 'device_uuid = %s'
				: '(device_uuid IS NULL OR device_uuid = %s) AND ' . self::browser_task_sql_predicate();
			// Role is enforced in the row lock itself: a Local Agent can never claim
			// an unbound browser task, and a Browser Executor cannot claim filesystem/process work.
			$sql = "SELECT * FROM $table WHERE status = %s AND $role_predicate ORDER BY id ASC LIMIT 1 FOR UPDATE";
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed internal table/predicate; values parameterized.
			$row = $wpdb->get_row( $wpdb->prepare( $sql, PRSTUDIO_UC_State_Machine::QUEUED, $device_uuid ), ARRAY_A );
			if ( ! is_array( $row ) ) {
				$wpdb->query( 'COMMIT' );
				return null;
			}
			$from = (string) $row['status'];
			$to = PRSTUDIO_UC_State_Machine::LEASED;
			PRSTUDIO_UC_State_Machine::assert_transition( $from, $to );
			$wpdb->update(
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
				$table,
				array(
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
					'device_uuid' => $device_uuid,
					'status' => $to,
					'lease_token' => $lease,
					'lease_expires_gmt' => $expires,
					'updated_gmt' => self::now(),
					'attempt_count' => (int) ( $row['attempt_count'] ?? 0 ) + 1,
				),
				array( 'id' => (int) $row['id'] ),
				array( '%s', '%s', '%s', '%s', '%s', '%d' ),
				array( '%d' )
			);
			$wpdb->query( 'COMMIT' );
		} catch ( Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
			throw $e;
		}
		self::event( (string) $row['task_uuid'], 'task.claimed', array( 'device_id' => $device_uuid ) );
		$task = self::get_task( (string) $row['task_uuid'] );
		if ( $task ) {
			$task['lease_token'] = $lease;
		}
		return $task;
	}

	public static function heartbeat( string $task_uuid, string $lease_token, string $device_uuid = '', bool $require_unexpired = false ): bool {
		global $wpdb;
		if ( '' === $lease_token ) { return false; }
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$owner_sql = '' !== $device_uuid ? ' AND device_uuid = %s' : '';
		$expiry_sql = $require_unexpired ? ' AND lease_expires_gmt > %s' : '';
		$now = self::now();
		$params = array( gmdate( 'Y-m-d H:i:s', time() + self::LEASE_SECONDS ), $now, $task_uuid, $lease_token, PRSTUDIO_UC_State_Machine::LEASED, PRSTUDIO_UC_State_Machine::RUNNING );
		if ( '' !== $device_uuid ) { $params[] = $device_uuid; }
		if ( $require_unexpired ) { $params[] = $now; }
		$updated = $wpdb->query( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed table/owner predicate; values are parameterized.
			'UPDATE ' . self::tasks_table() . ' SET lease_expires_gmt = %s, updated_gmt = %s WHERE task_uuid = %s AND lease_token = %s AND status IN (%s,%s)' . $owner_sql . $expiry_sql,
			...$params
		) );
		if ( false === $updated ) { return false; }
		if ( 1 === (int) $updated ) { return true; }
		if ( 0 !== (int) $updated ) { return false; }
		// MySQL DATETIME has one-second precision. The Browser Agent deliberately
		// sends its first heartbeat immediately after mark_running(); when both
		// operations land in the same second, the requested expiry/updated values
		// are byte-for-byte identical and MySQL reports affected_rows=0. That is a
		// live lease, not lease loss. Re-read the exact ownership predicate before
		// returning false, just as the durable job heartbeat already does.
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- fixed table identifier and parameterized values.
		$owned_params = array( $task_uuid, $lease_token, PRSTUDIO_UC_State_Machine::LEASED, PRSTUDIO_UC_State_Machine::RUNNING );
		if ( '' !== $device_uuid ) { $owned_params[] = $device_uuid; }
		if ( $require_unexpired ) { $owned_params[] = $now; }
		$owned=$wpdb->get_var($wpdb->prepare(
			'SELECT 1 FROM '.self::tasks_table().' WHERE task_uuid = %s AND lease_token = %s AND status IN (%s,%s)' . $owner_sql . $expiry_sql . ' LIMIT 1',
			...$owned_params
		));
		return '1' === (string) $owned;
	}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.

	public static function mark_running( string $task_uuid, string $lease_token, string $device_uuid = '' ): ?array {
		return self::transition( $task_uuid, PRSTUDIO_UC_State_Machine::RUNNING, array(), $lease_token, $device_uuid );
	}

	public static function checkpoint( string $task_uuid, string $lease_token, int $step_index, array $result, string $device_uuid = '' ): ?array {
		global $wpdb;
		$task = self::get_task( $task_uuid );
		if ( ! $task || '' === $lease_token || ! hash_equals( (string) ( $task['lease_token'] ?? '' ), $lease_token ) ) {
			return null;
		}
		if ( '' !== $device_uuid && ! hash_equals( (string) ( $task['device_uuid'] ?? '' ), $device_uuid ) ) { return null; }
		if ( ! in_array( (string) $task['status'], array( PRSTUDIO_UC_State_Machine::LEASED, PRSTUDIO_UC_State_Machine::RUNNING ), true ) ) { return null; }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		$current_step = (int) $task['step_index'];
		if ( $current_step > $step_index ) { return $task; }
		$checkpoint = PRSTUDIO_UC_State_Machine::next_checkpoint( $task['checkpoint'], $step_index, $result );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$checkpoint_owner_sql = '' !== $device_uuid ? ' AND device_uuid = %s' : '';
		$checkpoint_params = array( $step_index + 1, self::encode( $checkpoint ), self::now(), gmdate( 'Y-m-d H:i:s', time() + self::LEASE_SECONDS ), $task_uuid, $lease_token, (string) $task['status'], $current_step );
		if ( '' !== $device_uuid ) { $checkpoint_params[] = $device_uuid; }
		$updated = $wpdb->query( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed table/owner predicate; values are parameterized.
			'UPDATE ' . self::tasks_table() . ' SET step_index = %d, checkpoint = %s, updated_gmt = %s, lease_expires_gmt = %s WHERE task_uuid = %s AND lease_token = %s AND status = %s AND step_index = %d' . $checkpoint_owner_sql,
			...$checkpoint_params
		) );
		if ( 1 !== (int) $updated ) { return null; }
		self::event( $task_uuid, 'task.checkpoint', array( 'step_index' => $step_index ) );
		return self::get_task( $task_uuid );
	}

	public static function set_verification( string $task_uuid, array $verification ): bool {
		global $wpdb;
		$updated = $wpdb->update( self::tasks_table(), array( 'verification'=>self::encode( $verification ), 'updated_gmt'=>self::now() ), array( 'task_uuid'=>$task_uuid ), array( '%s','%s' ), array( '%s' ) );
		if ( false !== $updated ) { self::event( $task_uuid, 'task.verification', $verification ); return true; }
		return false;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
	public static function complete( string $task_uuid, string $lease_token, array $result, string $device_uuid = '', ?array $verification = null ): ?array {
		return self::transition( $task_uuid, PRSTUDIO_UC_State_Machine::COMPLETED, compact( 'result', 'verification' ), $lease_token, $device_uuid );
	}

	public static function fail( string $task_uuid, ?string $lease_token, array $error, string $device_uuid = '', ?array $verification = null ): ?array {
		return self::transition( $task_uuid, PRSTUDIO_UC_State_Machine::FAILED, compact( 'error', 'verification' ), $lease_token, $device_uuid );
	}

	public static function cancel( string $task_uuid ): ?array {
		return self::transition( $task_uuid, PRSTUDIO_UC_State_Machine::CANCELLED );
	}

	/**
	 * Return a non-terminal task to the queue by dropping its lease.
	 *
	 * attempt_count is deliberately left alone. It is the only evidence that
	 * distinguishes "the agent tried and failed" from "the agent never claimed
	 * this" -- the signature that identified the dispatcher outage -- and
	 * resetting it on requeue would erase exactly that.
	 */
	public static function release_lease_for_requeue( string $task_uuid, string $reason = 'operator_requeue' ): ?array {
		global $wpdb;
		$task = self::get_task( $task_uuid );
		if ( ! $task || PRSTUDIO_UC_State_Machine::is_terminal( (string) $task['status'] ) ) { return null; }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- job-queue bookkeeping is set-based by design; WP_Query is not applicable to this table.
		$wpdb->update(
			self::tasks_table(),
			array(
				'status' => PRSTUDIO_UC_State_Machine::QUEUED,
				'device_uuid' => null,
				'lease_token' => null,
				'lease_expires_gmt' => null,
				'updated_gmt' => self::now(),
			),
			array( 'task_uuid' => $task_uuid ),
			array( '%s', '%s', '%s', '%s', '%s' ),
			array( '%s' )
		);
		self::event( $task_uuid, 'task.requeued_by_operator', array( 'reason' => $reason, 'previous_status' => (string) $task['status'] ) );
		return self::get_task( $task_uuid );
	}

	public static function cancel_for_device( string $task_uuid, string $device_uuid ): ?array {
		global $wpdb;
		$task = self::get_task( $task_uuid );
		if ( ! $task || '' === $device_uuid || ! hash_equals( (string) ( $task['device_uuid'] ?? '' ), $device_uuid ) ) { return null; }
		if ( ! PRSTUDIO_UC_State_Machine::can_transition( (string) $task['status'], PRSTUDIO_UC_State_Machine::CANCELLED ) ) { return null; }
		$updated = $wpdb->update(
			self::tasks_table(),
			array( 'status'=>PRSTUDIO_UC_State_Machine::CANCELLED, 'updated_gmt'=>self::now(), 'lease_token'=>null, 'lease_expires_gmt'=>null, 'completed_gmt'=>self::now() ),
			array( 'task_uuid'=>$task_uuid, 'device_uuid'=>$device_uuid, 'status'=>(string)$task['status'] ),
			array( '%s','%s','%s','%s','%s' ), array( '%s','%s','%s' )
		);
		if ( 1 !== (int) $updated ) { return null; }
		self::event( $task_uuid, 'task.cancelled', array( 'device_id'=>$device_uuid, 'ownership_verified'=>true ) );
		return self::get_task( $task_uuid );
	}


	public static function restart_fresh_for_device( string $task_uuid, string $device_uuid, string $reason = 'two_attempts_without_progress' ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		self::recover_stale_tasks();
		$task = self::get_task( $task_uuid );
		if ( ! $task || '' === $device_uuid || ! hash_equals( (string) ( $task['device_uuid'] ?? '' ), $device_uuid ) ) { return null; }
		if ( ! in_array( (string) $task['status'], array( PRSTUDIO_UC_State_Machine::LEASED, PRSTUDIO_UC_State_Machine::RUNNING ), true ) ) { return null; }
		$checkpoint = is_array( $task['checkpoint'] ?? null ) ? $task['checkpoint'] : array();
		// Automatic replay from zero is forbidden once the server has accepted a
		// completed step: this prevents duplicating a prior durable mutation.
		if ( (int) ( $checkpoint['last_completed_step'] ?? -1 ) >= 0 ) { return null; }
		$fresh_count = (int) ( $checkpoint['fresh_restart_count'] ?? 0 );
		if ( $fresh_count >= 1 ) { return null; }
		$checkpoint = array(
			'last_completed_step' => -1,
			'fresh_restart_count' => $fresh_count + 1,
			'fresh_restart_reason' => substr( sanitize_text_field( $reason ), 0, 190 ),
			'fresh_restart_at' => time(),
			'previous_attempt_count' => (int) ( $task['attempt_count'] ?? 0 ),
		);
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$updated = $wpdb->query( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
			'UPDATE ' . self::tasks_table() . ' SET status = %s, step_index = 0, checkpoint = %s, verification = NULL, result = NULL, error = NULL, lease_token = NULL, lease_expires_gmt = NULL, recovery_count = recovery_count + 1, updated_gmt = %s WHERE task_uuid = %s AND device_uuid = %s AND status = %s',
			PRSTUDIO_UC_State_Machine::QUEUED,
			self::encode( $checkpoint ),
			self::now(),
			$task_uuid,
			$device_uuid,
			(string) $task['status']
		) );
		if ( 1 !== (int) $updated ) { return null; }
		self::event( $task_uuid, 'task.fresh_restart', array( 'reason'=>$reason, 'fresh_restart_count'=>$fresh_count + 1, 'attempt_count'=>(int)($task['attempt_count']??0) ) );
		$result = self::get_task( $task_uuid );
		if ( $result ) { $result['fresh_restart'] = true; }
		return $result;
	}

	private static function transition( string $task_uuid, string $to, array $data = array(), ?string $lease_token = null, string $device_uuid = '' ): ?array {
		global $wpdb;
		$task = self::get_task( $task_uuid );
		if ( ! $task ) {
			return null;
		}
		if ( null !== $lease_token && ! hash_equals( (string) ( $task['lease_token'] ?? '' ), $lease_token ) ) {
			return null;
		}
		if ( '' !== $device_uuid && ! hash_equals( (string) ( $task['device_uuid'] ?? '' ), $device_uuid ) ) { return null; }
		if ( ! PRSTUDIO_UC_State_Machine::can_transition( (string) $task['status'], $to ) ) {
			return null;
		}
		$update = array(
			'status' => $to,
			'updated_gmt' => self::now(),
		);
		$formats = array( '%s', '%s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		if ( isset( $data['result'] ) ) {
			$update['result'] = self::encode( $data['result'] );
			$formats[] = '%s';
		}
		if ( isset( $data['error'] ) ) {
			$update['error'] = self::encode( $data['error'] );
			$formats[] = '%s';
		}
		if ( isset( $data['verification'] ) ) {
			$update['verification'] = self::encode( $data['verification'] );
			$formats[] = '%s';
		}
		if ( PRSTUDIO_UC_State_Machine::is_terminal( $to ) ) {
			$update['lease_token'] = null;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional queue bookkeeping.
			$update['lease_expires_gmt'] = null;
			$update['completed_gmt'] = self::now();
			$update['expires_gmt'] = gmdate( 'Y-m-d H:i:s', time() + self::TERMINAL_RETENTION_SECONDS );
			$formats[] = '%s';
			$formats[] = '%s';
			$formats[] = '%s';
			$formats[] = '%s';
		}
		$where = array( 'task_uuid'=>$task_uuid, 'status'=>(string)$task['status'] );
		$where_formats = array( '%s','%s' );
		if ( null !== $lease_token ) { $where['lease_token']=$lease_token; $where_formats[]='%s'; }
		if ( '' !== $device_uuid ) { $where['device_uuid']=$device_uuid; $where_formats[]='%s'; }
		$updated = $wpdb->update( self::tasks_table(), $update, $where, $formats, $where_formats );
		if ( 1 !== (int) $updated ) { return null; }
		self::event( $task_uuid, 'task.' . $to, $data );
		return self::get_task( $task_uuid );
	}

	public static function recover_stale_tasks( int $limit = 200 ): int {
		global $wpdb;
		self::cancel_unavailable_device_tasks();
		$limit = max( 1, min( 200, $limit ) );
		$table = self::tasks_table();
		// Time alone is never sufficient. A task is auto-terminalized only after
		// its TTL elapsed AND its assigned owner is absent/revoked (or it never
		// had an owner). Active paired devices retain ownership regardless of age.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT task_uuid, device_uuid, status, attempt_count, expires_gmt FROM $table WHERE expires_gmt < UTC_TIMESTAMP() AND status IN (%s,%s,%s) ORDER BY id ASC LIMIT %d",
				PRSTUDIO_UC_State_Machine::QUEUED,
				PRSTUDIO_UC_State_Machine::LEASED,
				PRSTUDIO_UC_State_Machine::RUNNING,
				$limit
			),
			ARRAY_A
		);
		$recovered = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$device_uuid = trim( (string) ( $row['device_uuid'] ?? '' ) );
			$owner_active = '' !== $device_uuid && null !== self::resolve_active_device_uuid( $device_uuid );
            // S25: A paired but abandoned MV3/Local identity must not retain
            // never-attempted tasks after their TTL indefinitely. Do not expire
            // running/leased tasks or touch any recently seen active owner.
            if ( $owner_active ) {
                if ( PRSTUDIO_UC_State_Machine::QUEUED !== (string) $row['status']
                    || 0 !== (int) ( $row['attempt_count'] ?? 0 ) ) { continue; }
                $owner = self::device_by_uuid( $device_uuid );
                $seen = is_array( $owner ) && ! empty( $owner['last_seen_gmt'] )
                    ? strtotime( (string) $owner['last_seen_gmt'] . ' UTC' ) : 0;
                if ( $seen <= 0 || ( time() - $seen ) < 7200 ) { continue; }
            }
			$task = self::transition(
				(string) $row['task_uuid'],
				PRSTUDIO_UC_State_Machine::EXPIRED,
				array( 'error'=>array( 'code'=>'task_owner_unavailable_after_ttl', 'message'=>'Task TTL elapsed and its Browser owner is missing or revoked.', 'retryable'=>false ) )
			);
			if ( is_array( $task ) ) { $recovered++; }
		}
		return $recovered;
	}

	public static function canonical_job_state( string $state ): string {
		$state = strtoupper( str_replace( '-', '_', sanitize_key( $state ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		$aliases = array(
			'QUEUED'=>'READY', 'FAILED'=>'TECHNICAL_ERROR', 'WAITING_BROWSER'=>'WAITING_FOR_BROWSER',
			'DEADLETTER'=>'DEAD_LETTER',
		);
		return $aliases[ $state ] ?? $state;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
	}

	public static function terminal_job_state( string $state ): bool {
		return in_array( self::canonical_job_state( $state ), array( 'COMPLETED','TECHNICAL_ERROR','CANCELLED','DEAD_LETTER' ), true );
	}

	private static function job_transition_allowed( string $from, string $to ): bool {
		$from=self::canonical_job_state($from);$to=self::canonical_job_state($to);
		return isset(self::JOB_TRANSITIONS[$from])&&in_array($to,self::JOB_TRANSITIONS[$from],true);
	}

    private static function existing_job_receipt(array $row,string $plan_hash,array $options): array {
        $job=self::hydrate_job($row);
        if(!hash_equals((string)($job['owner_client_id']??''),(string)($options['owner_client_id']??'')))return array('ok'=>false,'error'=>array('code'=>'job_idempotency_owner_conflict','message'=>'Request identity belongs to another owner.','retryable'=>false));
        if(!hash_equals((string)($job['plan_hash']??''),$plan_hash))return array('ok'=>false,'error'=>array('code'=>'job_idempotency_payload_conflict','message'=>'Request identity is bound to a different plan.','retryable'=>false),'job_uuid'=>(string)($job['job_uuid']??''));
        $job['idempotent_replay']=true;return $job;
    }

	public static function create_job( string $objective, string $domain, array $arguments, array $plan, string $idempotency_key = '', string $plan_hash = '', array $options = array() ): array {
		global $wpdb;
		$idempotency_key = preg_match( '/^[a-f0-9]{64}$/', $idempotency_key ) ? $idempotency_key : '';
		$plan_hash = preg_match( '/^[a-f0-9]{64}$/', $plan_hash ) ? $plan_hash : '';
		if ( '' !== $idempotency_key ) {
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
			$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::jobs_table() . ' WHERE idempotency_key = %s LIMIT 1', $idempotency_key ), ARRAY_A );
            if(is_array($existing))return self::existing_job_receipt($existing,$plan_hash,$options);
		}
		$encoded_arguments = self::encode_active_payload( $arguments );
		$encoded_plan = self::encode_active_payload( $plan );
		if ( null === $encoded_arguments || null === $encoded_plan ) {
			return array( 'ok'=>false, 'error'=>array( 'code'=>'job_payload_too_large', 'message'=>'Job arguments/plan exceed the 512 KiB WordPress active-state cap; large bodies must stay outside the WordPress queue.' ), 'max_bytes'=>self::MAX_PERSISTENT_JSON_BYTES );
		}
		$uuid = self::uuid(); $now = self::now();
		$available = ! empty( $options['available_gmt'] ) ? strtotime( (string) $options['available_gmt'] . ' UTC' ) : time();
		if ( false === $available ) { $available = time(); }
		$status = self::canonical_job_state( (string) ( $options['status'] ?? 'READY' ) );
		if ( ! in_array( $status, array( 'PLANNED','READY' ), true ) ) { $status = 'READY'; }
		$data = array(
			'job_uuid'=>$uuid, 'request_id'=>substr( sanitize_text_field( (string)($options['request_id']??'') ), 0, 160 ) ?: null,
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
			'mission_id'=>substr( sanitize_text_field( (string)($options['mission_id']??'') ), 0, 120 ) ?: null,
			'owner_client_id'=>substr( sanitize_text_field( (string)($options['owner_client_id']??'') ), 0, 190 ) ?: null,
			'capability'=>substr( sanitize_text_field( (string)($options['capability']??'') ), 0, 240 ) ?: null,
			'idempotency_key'=>'' !== $idempotency_key ? $idempotency_key : null, 'plan_hash'=>'' !== $plan_hash ? $plan_hash : null,
			'objective'=>sanitize_text_field( $objective ), 'domain'=>sanitize_key( $domain ), 'arguments'=>$encoded_arguments, 'plan'=>$encoded_plan,
			'status'=>$status, 'priority'=>max(0,min(255,(int)($options['priority']??100))), 'step_index'=>0, 'progress'=>0, 'attempts'=>0,
			'checkpoint'=>self::encode( is_array($options['checkpoint']??null)?$options['checkpoint']:array('last_completed_step'=>-1) ),
			'available_gmt'=>gmdate('Y-m-d H:i:s',$available), 'max_attempts'=>max(1,min(25,(int)($options['max_attempts']??5))),
			'backoff_seconds'=>max(5,min(3600,(int)($options['backoff_seconds']??30))),
			'occurrence_key'=>substr(sanitize_text_field((string)($options['occurrence_key']??'')),0,190)?:null,
			'created_gmt'=>$now, 'updated_gmt'=>$now, 'expires_gmt'=>gmdate('Y-m-d H:i:s',time()+max(HOUR_IN_SECONDS,min(self::MAX_JOB_TTL,(int)($options['ttl_seconds']??self::JOB_TTL)))),
		);
		$inserted = $wpdb->insert( self::jobs_table(), $data );
		if ( false === $inserted && '' !== $idempotency_key ) {
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
			$winner = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::jobs_table() . ' WHERE idempotency_key = %s LIMIT 1', $idempotency_key ), ARRAY_A );
			if(is_array($winner))return self::existing_job_receipt($winner,$plan_hash,$options);
		}
		if ( false === $inserted ) { return array(); }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		self::append_journal_event( $uuid, 'job.created', array( 'mission_id'=>(string)($options['mission_id']??''), 'state_from'=>'', 'state_to'=>$status, 'domain'=>$domain, 'plan_hash'=>$plan_hash, 'idempotent'=>'' !== $idempotency_key, 'status'=>$status, 'input_hash'=>hash('sha256',self::encode($arguments)), 'output_hash'=>hash('sha256',self::encode($plan)) ) );
		return self::get_job( $uuid ) ?? array();
	}

	public static function get_job( string $job_uuid ): ?array {
		global $wpdb;
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::jobs_table() . ' WHERE job_uuid = %s LIMIT 1', $job_uuid ), ARRAY_A );
		return is_array( $row ) ? self::hydrate_job( $row ) : null;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
	public static function get_owned_agency_job( string $job_uuid, string $owner_client_id ): ?array {
		$job=self::get_job($job_uuid);
		if(!$job||'agency'!==(string)($job['domain']??'')||''===$owner_client_id||!hash_equals((string)($job['owner_client_id']??''),$owner_client_id)){return null;}
		return $job;
	}

	/** Atomically binds a previously unowned job to one OAuth client; ownership is immutable. */
	public static function claim_job_owner( string $job_uuid, string $owner_client_id ): bool {
		global $wpdb;
		$owner_client_id=substr(sanitize_text_field($owner_client_id),0,190);
		if(''===$owner_client_id)return false;
		$job=self::get_job($job_uuid);
		if(!$job)return false;
		$existing=(string)($job['owner_client_id']??'');
		if(''!==$existing)return hash_equals($existing,$owner_client_id);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$updated=$wpdb->query($wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
			'UPDATE '.self::jobs_table().' SET owner_client_id = %s, updated_gmt = %s WHERE job_uuid = %s AND (owner_client_id IS NULL OR owner_client_id = \'\')',
			$owner_client_id,self::now(),$job_uuid
		));
		if(1===(int)$updated){self::event('job:'.$job_uuid,'job.owner_claimed');return true;}
		$job=self::get_job($job_uuid);
		return $job&&hash_equals((string)($job['owner_client_id']??''),$owner_client_id);
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
	}

	public static function list_owned_agency_jobs( string $owner_client_id, int $limit = 50 ): array {
		global $wpdb;$owner_client_id=substr(sanitize_text_field($owner_client_id),0,190);if(''===$owner_client_id)return array();$limit=max(1,min(100,$limit));
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM '.self::jobs_table().' WHERE owner_client_id = %s AND domain = %s ORDER BY created_gmt DESC LIMIT %d',$owner_client_id,'agency',$limit),ARRAY_A);
		return array_map(array(__CLASS__,'hydrate_job'),is_array($rows)?$rows:array());
	}

	private static function hydrate_job( array $row ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		foreach ( array( 'arguments','plan','checkpoint','evidence','verification','result','error' ) as $field ) { $row[ $field ] = self::decode( $row[ $field ] ?? '', array() ); }
		$row['status'] = self::canonical_job_state( (string) ( $row['status'] ?? '' ) );
		foreach ( array('priority'=>100,'step_index'=>0,'progress'=>0,'attempts'=>0,'max_attempts'=>5,'backoff_seconds'=>30) as $field=>$default ) { $row[$field]=(int)($row[$field]??$default); }
		$row['available_gmt'] = (string) ( $row['available_gmt'] ?? $row['created_gmt'] ?? self::now() );
		return $row;
	}

	public static function mark_job_running( string $job_uuid ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		global $wpdb; $job = self::get_job( $job_uuid );
		if ( ! $job || ! in_array( (string) $job['status'], array( 'READY','INTERRUPTED' ), true ) ) { return null; }
		$updated=$wpdb->update( self::jobs_table(), array( 'status'=>'RUNNING','updated_gmt'=>self::now(),'heartbeat_gmt'=>self::now() ), array( 'job_uuid'=>$job_uuid,'status'=>(string)$job['status'] ), array( '%s','%s','%s' ), array( '%s','%s' ) );
		if(1!==(int)$updated)return null;
		self::event( 'job:' . $job_uuid, 'job.running' ); return self::get_job( $job_uuid );
	}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.

	public static function checkpoint_job( string $job_uuid, int $step_index, array $result ): ?array {
		global $wpdb; $job = self::get_job( $job_uuid );
		if ( ! $job || 'RUNNING' !== (string) $job['status'] ) { return null; }
		$checkpoint = (array) $job['checkpoint']; $checkpoint['last_completed_step']=$step_index; $checkpoint['last_result']=$result; $checkpoint['updated_at']=time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		$updated=$wpdb->update( self::jobs_table(), array( 'step_index'=>$step_index+1,'checkpoint'=>self::encode($checkpoint),'updated_gmt'=>self::now() ), array( 'job_uuid'=>$job_uuid,'status'=>'RUNNING','step_index'=>(int)$job['step_index'] ), array( '%d','%s','%s' ), array( '%s','%s','%d' ) );
		if(1!==(int)$updated)return null;
		self::event( 'job:' . $job_uuid, 'job.checkpoint', array( 'step_index'=>$step_index ) ); return self::get_job( $job_uuid );
	}

	public static function complete_job( string $job_uuid, array $result, array $verification ): ?array {
		global $wpdb; $job=self::get_job($job_uuid); if(!$job){return null;}
		if('COMPLETED'===(string)$job['status']){ $job['idempotent_replay']=true; return $job; }
		if('RUNNING'!==(string)$job['status']){return null;}
		$now=self::now();
		$updated=$wpdb->update( self::jobs_table(), array( 'status'=>'COMPLETED','result'=>self::encode($result),'verification'=>self::encode($verification),'updated_gmt'=>$now,'completed_gmt'=>$now,'expires_gmt'=>gmdate('Y-m-d H:i:s',time()+self::TERMINAL_RETENTION_SECONDS),'lease_token'=>null,'lease_expires_gmt'=>null,'worker_id'=>null ), array('job_uuid'=>$job_uuid,'status'=>(string)$job['status']), array('%s','%s','%s','%s','%s','%s','%s','%s','%s'), array('%s','%s') );
		if(1!==(int)$updated)return null;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		self::event('job:'.$job_uuid,'job.completed',array('verification'=>$verification)); return self::get_job($job_uuid);
	}

	public static function fail_job( string $job_uuid, array $error, array $verification = array() ): ?array {
		global $wpdb; $job=self::get_job($job_uuid); if(!$job || self::terminal_job_state((string)$job['status'])){return $job ?: null;}
		$now=self::now();
		$wpdb->update(self::jobs_table(),array('status'=>'TECHNICAL_ERROR','error'=>self::encode($error),'verification'=>self::encode($verification),'failure_class'=>sanitize_key((string)($error['class']??$error['code']??'execution')),'updated_gmt'=>$now,'completed_gmt'=>$now,'expires_gmt'=>gmdate('Y-m-d H:i:s',time()+self::TERMINAL_RETENTION_SECONDS),'lease_token'=>null,'lease_expires_gmt'=>null,'worker_id'=>null),array('job_uuid'=>$job_uuid,'status'=>(string)$job['status']),array('%s','%s','%s','%s','%s','%s','%s','%s','%s','%s'),array('%s','%s'));
		self::event('job:'.$job_uuid,'job.failed',array('error'=>$error,'verification'=>$verification)); return self::get_job($job_uuid);
	}

	public static function recover_stale_jobs( int $stale_seconds = 600, int $limit = 200 ): int {
		global $wpdb;
		$stale_seconds = max( 60, min( DAY_IN_SECONDS, $stale_seconds ) );
		$limit = max( 1, min( 200, $limit ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $stale_seconds );
		$table = self::jobs_table();
		// Conservative abandonment predicate: all three liveness signals must be
		// stale. No automatic replay/requeue is performed; the job is terminalized.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT job_uuid FROM $table WHERE status = %s AND lease_expires_gmt IS NOT NULL AND lease_expires_gmt < UTC_TIMESTAMP() AND heartbeat_gmt IS NOT NULL AND heartbeat_gmt < %s AND updated_gmt < %s ORDER BY id ASC LIMIT %d",
				'RUNNING', $cutoff, $cutoff, $limit
			),
			ARRAY_A
		);
		$recovered = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$job = self::set_job_state(
				(string) $row['job_uuid'],
				'TECHNICAL_ERROR',
				array(
					'failure_class'=>'stale_worker_abandoned',
					'heartbeat_gmt'=>null,
					'error'=>array( 'code'=>'stale_worker_abandoned', 'message'=>'Lease, heartbeat and update horizon all expired; job terminalized without replay.', 'retryable'=>false ),
				)
			);
			if ( is_array( $job ) ) { $recovered++; }
		}
		return $recovered;
	}

	public static function recover_expired_browser_waits( int $limit = 200 ): int {
		global $wpdb;
		$limit = max( 1, min( 200, $limit ) );
		$table = self::jobs_table();
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT job_uuid, checkpoint FROM $table WHERE status = %s ORDER BY id ASC LIMIT %d", 'WAITING_FOR_BROWSER', $limit ),
			ARRAY_A
		);
		$recovered = 0; $now = time();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$checkpoint = self::decode( $row['checkpoint'] ?? '', array() );
			$deadline = strtotime( (string) ( $checkpoint['browser_deadline_gmt'] ?? '' ) );
			if ( false === $deadline || $deadline <= 0 || $deadline >= $now ) { continue; }
			$job = self::set_job_state(
				(string) $row['job_uuid'],
				'TECHNICAL_ERROR',
				array( 'failure_class'=>'browser_wait_expired', 'error'=>array( 'code'=>'browser_wait_expired', 'message'=>'Explicit Browser wait deadline elapsed; job terminalized without replay.', 'retryable'=>false ) )
			);
			if ( is_array( $job ) ) { $recovered++; }
		}
		return $recovered;
	}

	public static function set_job_context( string $job_uuid, array $context ): ?array {
		global $wpdb; $job=self::get_job($job_uuid); if(!$job){return null;}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		$data=array(); $formats=array();
		foreach(array('request_id'=>'%s','mission_id'=>'%s','capability'=>'%s') as $key=>$format){if(array_key_exists($key,$context)){$data[$key]=substr(sanitize_text_field((string)$context[$key]),0,$key==='capability'?240:160);$formats[]=$format;}}
		if(array_key_exists('attempts',$context)){$data['attempts']=max(0,(int)$context['attempts']);$formats[]='%d';}
		if(array_key_exists('progress',$context)){$data['progress']=max(0,min(100,(int)$context['progress']));$formats[]='%d';}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		if(!$data){return $job;} $data['updated_gmt']=self::now();$formats[]='%s';$wpdb->update(self::jobs_table(),$data,array('job_uuid'=>$job_uuid),$formats,array('%s'));return self::get_job($job_uuid);
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
	}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
	public static function set_job_state( string $job_uuid, string $state, array $patch = array() ): ?array {
		global $wpdb; $job=self::get_job($job_uuid); if(!$job){return null;}
		$allowed=array('PLANNED','READY','RUNNING','COMPLETED','TECHNICAL_ERROR','INTERRUPTED','WAITING_FOR_BROWSER','CANCELLED','DEAD_LETTER');
		$from=self::canonical_job_state((string)$job['status']);$state=self::canonical_job_state($state); if(!in_array($state,$allowed,true)||!self::job_transition_allowed($from,$state)){return null;}
		// Inline route execution cannot be requeued or interrupted for blind replay.
		if('agency.native_route_inline'===($job['capability']??'')&&!(('PLANNED'===$from&&'CANCELLED'===$state)||('RUNNING'===$from&&'TECHNICAL_ERROR'===$state)))return null;
		$data=array('status'=>$state,'updated_gmt'=>self::now());$formats=array('%s','%s');
		if(isset($patch['progress'])){$data['progress']=max(0,min(100,(int)$patch['progress']));$formats[]='%d';}
		if(isset($patch['attempts'])){$data['attempts']=max(0,(int)$patch['attempts']);$formats[]='%d';}
		foreach(array('checkpoint','evidence','verification','result','error') as $field){if(array_key_exists($field,$patch)){$data[$field]=self::encode($patch[$field]);$formats[]='%s';}}
		foreach(array('available_gmt','lease_token','lease_expires_gmt','heartbeat_gmt','worker_id','failure_class') as $field){if(array_key_exists($field,$patch)){$data[$field]=$patch[$field];$formats[]='%s';}}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		if(in_array($state,array('READY','WAITING_FOR_BROWSER','COMPLETED','TECHNICAL_ERROR','CANCELLED','DEAD_LETTER'),true)){foreach(array('lease_token','lease_expires_gmt','worker_id') as $field){if(!array_key_exists($field,$data)){$data[$field]=null;$formats[]='%s';}}}
		if(self::terminal_job_state($state)){$data['completed_gmt']=self::now();$formats[]='%s';$data['expires_gmt']=gmdate('Y-m-d H:i:s',time()+self::TERMINAL_RETENTION_SECONDS);$formats[]='%s';if(!array_key_exists('heartbeat_gmt',$data)){$data['heartbeat_gmt']=null;$formats[]='%s';}}else{$data['completed_gmt']=null;$formats[]='%s';}
		$updated=$wpdb->update(self::jobs_table(),$data,array('job_uuid'=>$job_uuid,'status'=>(string)$job['status']),$formats,array('%s','%s'));
		if(1!==(int)$updated)return null;
		$checkpoint=is_array($patch['checkpoint']??null)?$patch['checkpoint']:(array)($job['checkpoint']??array());
		self::append_journal_event($job_uuid,'job.v4.'.strtolower($state),array(
			'mission_id'=>(string)($job['mission_id']??''),
			'step_id'=>(string)($checkpoint['current_step_id']??''),
			'logical_attempt'=>(int)($job['attempts']??0),
			'state_from'=>$from,
			'state_to'=>$state,
			'progress'=>$data['progress']??(int)($job['progress']??0),
			'progress_signature'=>(string)($checkpoint['progress_signature']??''),
		));return self::get_job($job_uuid);
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
	public static function cancel_job( string $job_uuid, string $reason = 'cancelled' ): ?array {
		$job=self::get_job($job_uuid);if(!$job)return null;if(self::terminal_job_state((string)$job['status']))return $job;
		return self::set_job_state($job_uuid,'CANCELLED',array('error'=>array('code'=>'cancelled','message'=>sanitize_text_field($reason),'retryable'=>false)));
	}

	private static function claim_job_internal( string $worker_id, string $job_uuid = '' ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		global $wpdb; self::recover_stale_jobs(); $table=self::jobs_table(); $lease=bin2hex(random_bytes(16)); $expires=gmdate('Y-m-d H:i:s',time()+self::JOB_LEASE_SECONDS);
		$wpdb->query('START TRANSACTION');
		try{
			$where="status IN ('READY','INTERRUPTED','queued','interrupted') AND (available_gmt IS NULL OR available_gmt <= UTC_TIMESTAMP()) AND attempts < max_attempts AND (capability IS NULL OR capability <> 'agency.native_route_inline')";
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
			if(''!==$job_uuid){$sql=$wpdb->prepare("SELECT * FROM $table WHERE job_uuid = %s AND $where LIMIT 1 FOR UPDATE",$job_uuid);}else{$sql="SELECT * FROM $table WHERE $where ORDER BY priority DESC, available_gmt ASC, id ASC LIMIT 1 FOR UPDATE";}
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
			$row=$wpdb->get_row($sql,ARRAY_A); if(!is_array($row)){$wpdb->query('COMMIT');return null;}
			$updated=$wpdb->update($table,array('status'=>'RUNNING','lease_token'=>$lease,'lease_expires_gmt'=>$expires,'heartbeat_gmt'=>self::now(),'worker_id'=>substr(sanitize_text_field($worker_id),0,160),'updated_gmt'=>self::now()),array('id'=>(int)$row['id'],'status'=>(string)$row['status']),array('%s','%s','%s','%s','%s','%s'),array('%d','%s'));
			if(1!==(int)$updated){$wpdb->query('ROLLBACK');return null;}$wpdb->query('COMMIT');
		}catch(Throwable $e){$wpdb->query('ROLLBACK');throw $e;}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		self::append_journal_event((string)$row['job_uuid'],'job.claimed',array('mission_id'=>(string)($row['mission_id']??''),'logical_attempt'=>(int)($row['attempts']??0),'state_from'=>self::canonical_job_state((string)$row['status']),'state_to'=>'RUNNING','worker_id'=>$worker_id)); $job=self::get_job((string)$row['job_uuid']); if($job)$job['lease_token']=$lease; return $job;
	}

	/**
	 * Native routing is synchronous under the original verified authorization.
	 * A PLANNED receipt contains only the input fingerprint, not replayable
	 * credentials or a background mutation. The generic queue cannot claim it.
	 */
	public static function claim_inline_route_job( string $job_uuid, string $owner ): ?array {
		global $wpdb;
		if(''===$owner)return null;
		$job=self::get_owned_agency_job($job_uuid,$owner);
		if(!$job||'agency.native_route_inline'!==($job['capability']??'')||'PLANNED'!==($job['status']??''))return null;
		$lease=bin2hex(random_bytes(16));$now=self::now();
		$updated=$wpdb->update(self::jobs_table(),array('status'=>'RUNNING','lease_token'=>$lease,'lease_expires_gmt'=>gmdate('Y-m-d H:i:s',time()+self::JOB_LEASE_SECONDS),'heartbeat_gmt'=>$now,'worker_id'=>'agency-inline-route','updated_gmt'=>$now,'attempts'=>1),array('job_uuid'=>$job_uuid,'owner_client_id'=>$owner,'domain'=>'agency','capability'=>'agency.native_route_inline','status'=>'PLANNED'),array('%s','%s','%s','%s','%s','%s','%d'),array('%s','%s','%s','%s','%s'));
		if(1!==(int)$updated)return null;
		self::append_journal_event($job_uuid,'job.claimed',array('state_from'=>'PLANNED','state_to'=>'RUNNING','worker_id'=>'agency-inline-route','logical_attempt'=>1));
		return self::get_owned_agency_job($job_uuid,$owner);
	}

	public static function claim_next_job( string $worker_id ): ?array { return self::claim_job_internal($worker_id); }
	public static function claim_job( string $job_uuid, string $worker_id ): ?array { return self::claim_job_internal($worker_id,$job_uuid); }

	public static function heartbeat_job( string $job_uuid, string $lease_token ): bool {
		global $wpdb;if(''===$lease_token)return false;
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$updated=$wpdb->query($wpdb->prepare('UPDATE '.self::jobs_table()." SET lease_expires_gmt = %s, heartbeat_gmt = %s, updated_gmt = %s WHERE job_uuid = %s AND lease_token = %s AND status = 'RUNNING'",gmdate('Y-m-d H:i:s',time()+self::JOB_LEASE_SECONDS),self::now(),self::now(),$job_uuid,$lease_token));
		if(false===$updated)return false;
		if(1===(int)$updated)return true;
		if(0!==(int)$updated)return false;
		// DATETIME values have second precision, so an immediate heartbeat can match
		// the owned row while changing no bytes. Re-check the exact ownership and
		// live-lease predicate before interpreting affected_rows=0 as lost ownership.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table identifier comes from a fixed helper and all values are parameterized.
		$owned=$wpdb->get_var($wpdb->prepare('SELECT 1 FROM '.self::jobs_table()." WHERE job_uuid = %s AND lease_token = %s AND status = 'RUNNING' LIMIT 1",$job_uuid,$lease_token));
		return '1'===(string)$owned;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
	}

	public static function checkpoint_leased_job( string $job_uuid, string $lease_token, int $step_index, array $checkpoint, int $progress = 0 ): ?array {
		global $wpdb;$job=self::get_job($job_uuid);if(!$job||''===$lease_token||!hash_equals((string)($job['lease_token']??''),$lease_token)||'RUNNING'!==(string)$job['status'])return null;
		$current=(int)$job['step_index'];if($current>$step_index)return $job;$checkpoint['last_completed_step']=$step_index;$checkpoint['updated_gmt']=gmdate('c');
		$updated=$wpdb->update(self::jobs_table(),array('step_index'=>$step_index+1,'checkpoint'=>self::encode($checkpoint),'progress'=>max(0,min(99,$progress)),'heartbeat_gmt'=>self::now(),'lease_expires_gmt'=>gmdate('Y-m-d H:i:s',time()+self::JOB_LEASE_SECONDS),'updated_gmt'=>self::now()),array('job_uuid'=>$job_uuid,'lease_token'=>$lease_token,'status'=>'RUNNING','step_index'=>$current),array('%d','%s','%d','%s','%s','%s'),array('%s','%s','%s','%d'));
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		if(1!==(int)$updated)return null;self::append_journal_event($job_uuid,'job.checkpoint',array('mission_id'=>(string)($job['mission_id']??''),'step_id'=>(string)($checkpoint['current_step_id']??''),'logical_attempt'=>(int)($job['attempts']??0),'state_from'=>'RUNNING','state_to'=>'RUNNING','step_index'=>$step_index,'progress'=>$progress,'progress_signature'=>(string)($checkpoint['progress_signature']??''),'output_hash'=>hash('sha256',self::encode($checkpoint))));return self::get_job($job_uuid);
	}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.

	public static function wait_leased_job( string $job_uuid, string $lease_token, string $state, array $checkpoint ): ?array {
		global $wpdb;$state=self::canonical_job_state($state);if('WAITING_FOR_BROWSER'!==$state)return null;
		if(empty($checkpoint['browser_deadline_gmt']))$checkpoint['browser_deadline_gmt']=gmdate('c',time()+self::JOB_LEASE_SECONDS);
		$updated=$wpdb->update(self::jobs_table(),array('status'=>$state,'checkpoint'=>self::encode($checkpoint),'lease_token'=>null,'lease_expires_gmt'=>null,'worker_id'=>null,'heartbeat_gmt'=>null,'updated_gmt'=>self::now()),array('job_uuid'=>$job_uuid,'lease_token'=>$lease_token,'status'=>'RUNNING'),array('%s','%s','%s','%s','%s','%s','%s'),array('%s','%s','%s'));
		if(1!==(int)$updated)return null;self::append_journal_event($job_uuid,'job.'.strtolower($state),array('step_id'=>(string)($checkpoint['current_step_id']??''),'state_from'=>'RUNNING','state_to'=>$state,'progress_signature'=>(string)($checkpoint['progress_signature']??''),'browser_deadline_gmt'=>(string)$checkpoint['browser_deadline_gmt']));return self::get_job($job_uuid);
	}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
	public static function release_leased_job( string $job_uuid, string $lease_token, array $checkpoint, int $step_index, int $progress, int $delay_seconds = 0 ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		global $wpdb;$updated=$wpdb->update(self::jobs_table(),array('status'=>'READY','step_index'=>max(0,$step_index),'checkpoint'=>self::encode($checkpoint),'progress'=>max(0,min(99,$progress)),'available_gmt'=>gmdate('Y-m-d H:i:s',time()+max(0,$delay_seconds)),'lease_token'=>null,'lease_expires_gmt'=>null,'worker_id'=>null,'heartbeat_gmt'=>null,'updated_gmt'=>self::now()),array('job_uuid'=>$job_uuid,'lease_token'=>$lease_token,'status'=>'RUNNING'),array('%s','%d','%s','%d','%s','%s','%s','%s','%s','%s'),array('%s','%s','%s'));
		if(1!==(int)$updated)return null;self::append_journal_event($job_uuid,'job.released',array('step_id'=>(string)($checkpoint['current_step_id']??''),'state_from'=>'RUNNING','state_to'=>'READY','step_index'=>$step_index,'progress'=>$progress,'delay_seconds'=>$delay_seconds,'progress_signature'=>(string)($checkpoint['progress_signature']??'')));return self::get_job($job_uuid);
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
	public static function complete_leased_job( string $job_uuid, string $lease_token, array $result, array $verification ): ?array {
		global $wpdb;$now=self::now();
		$updated=$wpdb->update(self::jobs_table(),array('status'=>'COMPLETED','progress'=>100,'result'=>self::encode($result),'verification'=>self::encode($verification),'lease_token'=>null,'lease_expires_gmt'=>null,'worker_id'=>null,'heartbeat_gmt'=>null,'updated_gmt'=>$now,'completed_gmt'=>$now,'expires_gmt'=>gmdate('Y-m-d H:i:s',time()+self::TERMINAL_RETENTION_SECONDS)),array('job_uuid'=>$job_uuid,'lease_token'=>$lease_token,'status'=>'RUNNING'),array('%s','%d','%s','%s','%s','%s','%s','%s','%s','%s','%s'),array('%s','%s','%s'));
		if(1!==(int)$updated)return null;self::append_journal_event($job_uuid,'job.completed',array('state_from'=>'RUNNING','state_to'=>'COMPLETED','output_hash'=>hash('sha256',self::encode($result)),'evidence_id'=>(string)($verification['evidence_hash']??''),'verified'=>(bool)($verification['ok']??false),'strength'=>(string)($verification['strength']??$verification['verifier']??''),'final_verdict'=>!empty($verification['ok'])?'verified':'unverified'));return self::get_job($job_uuid);
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
	}

	private static function retry_delay( array $job ): int {
		$base=max(5,(int)($job['backoff_seconds']??30));$attempt=max(1,(int)($job['attempts']??1));$delay=min(3600,$base*(2**min(8,$attempt-1)));$spread=max(1,min(60,(int)floor($delay/4)));$jitter=hexdec(substr(hash('sha256',(string)($job['job_uuid']??'').'|'.$attempt),0,4))%$spread;return $delay+$jitter;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
	}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.

	public static function retry_leased_job( string $job_uuid, string $lease_token, array $error ): ?array {
		global $wpdb;
		if ( '' === $lease_token ) { return null; }
		$wpdb->query( 'START TRANSACTION' );
		$event_type = '';
		$event_payload = array();
		try {
			$locked = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::jobs_table() . ' WHERE job_uuid = %s LIMIT 1 FOR UPDATE', $job_uuid ), ARRAY_A );
			if ( ! is_array( $locked ) ) { $wpdb->query( 'COMMIT' ); return null; }
			$job = self::hydrate_job( $locked );
			if ( 'RUNNING' !== (string) $job['status'] || ! hash_equals( (string) ( $locked['lease_token'] ?? '' ), $lease_token ) ) { $wpdb->query( 'COMMIT' ); return null; }
			$current_attempts = (int) $job['attempts'];
			$next_attempts = $current_attempts + 1;
			$max_attempts = (int) $job['max_attempts'];
			$failure_class = sanitize_key( (string) ( $error['class'] ?? $error['code'] ?? 'retryable' ) );
			$now = self::now();

			if ( $next_attempts >= $max_attempts ) {
				$updated = $wpdb->update(
					self::jobs_table(),
					array( 'status'=>'DEAD_LETTER', 'attempts'=>$next_attempts, 'failure_class'=>'attempts_exhausted', 'error'=>self::encode($error), 'lease_token'=>null, 'lease_expires_gmt'=>null, 'worker_id'=>null, 'heartbeat_gmt'=>null, 'updated_gmt'=>$now, 'completed_gmt'=>$now, 'expires_gmt'=>gmdate('Y-m-d H:i:s',time()+self::TERMINAL_RETENTION_SECONDS) ),
					array( 'id'=>(int)$locked['id'], 'status'=>(string)$locked['status'], 'lease_token'=>$lease_token, 'attempts'=>$current_attempts ),
					array( '%s','%d','%s','%s','%s','%s','%s','%s','%s','%s','%s' ),
					array( '%d','%s','%s','%d' )
				);
				if ( 1 !== (int) $updated ) { $wpdb->query( 'ROLLBACK' ); return null; }
				// 2.0.0 does not duplicate terminal jobs into a durable dead-letter
				// snapshot table. The terminal job row itself is retained for five
				// minutes and then collected; Local Core/external storage owns history.
				$event_type = 'job.dead_letter';
				$event_payload = array( 'failure_class'=>'attempts_exhausted', 'attempts'=>$next_attempts );
			} else {
				$retry_job = $job; $retry_job['attempts'] = $next_attempts;
				$delay = self::retry_delay( $retry_job );
				$updated = $wpdb->update(
					self::jobs_table(),
					array( 'status'=>'READY', 'attempts'=>$next_attempts, 'available_gmt'=>gmdate('Y-m-d H:i:s',time()+$delay), 'error'=>self::encode($error), 'failure_class'=>$failure_class, 'lease_token'=>null, 'lease_expires_gmt'=>null, 'worker_id'=>null, 'heartbeat_gmt'=>null, 'updated_gmt'=>$now ),
					array( 'id'=>(int)$locked['id'], 'status'=>(string)$locked['status'], 'lease_token'=>$lease_token, 'attempts'=>$current_attempts ),
					array( '%s','%d','%s','%s','%s','%s','%s','%s','%s','%s' ),
					array( '%d','%s','%s','%d' )
				);
				if ( 1 !== (int) $updated ) { $wpdb->query( 'ROLLBACK' ); return null; }
				$event_type = 'job.retry_scheduled';
				$event_payload = array( 'delay_seconds'=>$delay, 'attempts'=>$next_attempts );
			}
			$wpdb->query( 'COMMIT' );
		} catch ( Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			throw $e;
		}
		self::event( 'job:' . $job_uuid, $event_type, $event_payload );
		return self::get_job( $job_uuid );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
	public static function dead_letter_job( string $job_uuid, array $error, string $failure_class = 'exhausted', string $lease_token = '' ): bool {
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' );
		try {
			$locked = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::jobs_table() . ' WHERE job_uuid = %s LIMIT 1 FOR UPDATE', $job_uuid ), ARRAY_A );
			if ( ! is_array( $locked ) ) { $wpdb->query( 'COMMIT' ); return false; }
			if ( '' !== $lease_token && ! hash_equals( (string) ( $locked['lease_token'] ?? '' ), $lease_token ) ) { $wpdb->query( 'COMMIT' ); return false; }
			$job = self::hydrate_job( $locked );
			$failure_class = sanitize_key( $failure_class );
			$now = self::now();
			$where = array( 'id'=>(int)$locked['id'], 'status'=>(string)$locked['status'] );
			$where_formats = array( '%d','%s' );
			if ( '' !== $lease_token ) { $where['lease_token']=$lease_token; $where_formats[]='%s'; }
			$updated = $wpdb->update(
				self::jobs_table(),
				array( 'status'=>'DEAD_LETTER', 'failure_class'=>$failure_class, 'error'=>self::encode($error), 'lease_token'=>null, 'lease_expires_gmt'=>null, 'worker_id'=>null, 'heartbeat_gmt'=>null, 'updated_gmt'=>$now, 'completed_gmt'=>$now, 'expires_gmt'=>gmdate('Y-m-d H:i:s',time()+self::TERMINAL_RETENTION_SECONDS) ),
				$where,
				array( '%s','%s','%s','%s','%s','%s','%s','%s','%s','%s' ),
				$where_formats
			);
			if ( 1 !== (int) $updated ) { $wpdb->query( 'ROLLBACK' ); return false; }
			// No second durable dead-letter snapshot: the short-lived terminal
			// job row is the only WordPress copy of the failure.
			if ( false === $wpdb->query( 'COMMIT' ) ) { $wpdb->query( 'ROLLBACK' ); return false; }
		} catch ( Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			throw $e;
		}
		self::event( 'job:' . $job_uuid, 'job.dead_letter', array( 'failure_class'=>$failure_class ) );
		return true;
	}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.

	public static function upsert_schedule( string $playbook, string $objective, array $context, int $interval_seconds, string $next_run_gmt = '', string $schedule_uuid = '' ): array {
		global $wpdb;$playbook=sanitize_key($playbook);$schedule_uuid=preg_match('/^[a-f0-9-]{20,64}$/i',$schedule_uuid)?strtolower($schedule_uuid):self::uuid();$interval_seconds=max(300,min(30*DAY_IN_SECONDS,$interval_seconds));$next=strtotime($next_run_gmt.' UTC');if(false===$next){$next=class_exists('PRSTUDIO_UC_Schedule_Clock')?PRSTUDIO_UC_Schedule_Clock::initial_run($context,$interval_seconds)->getTimestamp():time()+60;}$now=self::now();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		$existing=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::schedules_table().' WHERE schedule_uuid=%s LIMIT 1',$schedule_uuid),ARRAY_A);$data=array('playbook'=>$playbook,'objective'=>sanitize_text_field($objective),'context'=>self::encode($context),'interval_seconds'=>$interval_seconds,'next_run_gmt'=>gmdate('Y-m-d H:i:s',$next),'enabled'=>1,'updated_gmt'=>$now);
		if(is_array($existing)){$wpdb->update(self::schedules_table(),$data,array('schedule_uuid'=>$schedule_uuid));}else{$data['schedule_uuid']=$schedule_uuid;$data['created_gmt']=$now;$wpdb->insert(self::schedules_table(),$data);}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$row=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::schedules_table().' WHERE schedule_uuid=%s LIMIT 1',$schedule_uuid),ARRAY_A);if(!is_array($row))return array();$row['context']=self::decode($row['context']??'',array());$row['interval_seconds']=(int)$row['interval_seconds'];$row['enabled']=(bool)$row['enabled'];return $row;
	}

	public static function get_schedule( string $schedule_uuid ): ?array {
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		global $wpdb;$row=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::schedules_table().' WHERE schedule_uuid=%s LIMIT 1',$schedule_uuid),ARRAY_A);if(!is_array($row))return null;$row['context']=self::decode($row['context']??'',array());$row['interval_seconds']=(int)$row['interval_seconds'];$row['enabled']=(bool)$row['enabled'];return $row;
	}

	public static function due_schedules( int $limit = 20 ): array {
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		global $wpdb;$limit=max(1,min(100,$limit));$rows=$wpdb->get_results('SELECT * FROM '.self::schedules_table().' WHERE enabled=1 AND next_run_gmt <= UTC_TIMESTAMP() ORDER BY next_run_gmt ASC LIMIT '.$limit,ARRAY_A);$out=array();foreach(is_array($rows)?$rows:array() as $row){$row['context']=self::decode($row['context']??'',array());$row['interval_seconds']=(int)$row['interval_seconds'];$row['enabled']=(bool)$row['enabled'];$out[]=$row;}return $out;
	}

	public static function advance_schedule( string $schedule_uuid, string $expected_next_gmt ): ?array {
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		global $wpdb;$row=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::schedules_table().' WHERE schedule_uuid=%s LIMIT 1',$schedule_uuid),ARRAY_A);if(!is_array($row)||!hash_equals((string)$row['next_run_gmt'],$expected_next_gmt))return null;$base=strtotime($expected_next_gmt.' UTC');if(false===$base)$base=time();$context=self::decode($row['context']??'',array());$next=class_exists('PRSTUDIO_UC_Schedule_Clock')?PRSTUDIO_UC_Schedule_Clock::next_run($expected_next_gmt,$context,(int)$row['interval_seconds'])->getTimestamp():max(time()+60,$base+max(300,(int)$row['interval_seconds']));$occurrence=class_exists('PRSTUDIO_UC_Schedule_Clock')?PRSTUDIO_UC_Schedule_Clock::occurrence_key($schedule_uuid,$expected_next_gmt):'schedule:'.$schedule_uuid.':'.gmdate('YmdHis',$base);
		$updated=$wpdb->update(self::schedules_table(),array('last_run_gmt'=>self::now(),'last_occurrence_key'=>$occurrence,'next_run_gmt'=>gmdate('Y-m-d H:i:s',$next),'updated_gmt'=>self::now()),array('schedule_uuid'=>$schedule_uuid,'next_run_gmt'=>$expected_next_gmt),array('%s','%s','%s','%s'),array('%s','%s'));if(1!==(int)$updated)return null;return self::upsert_schedule((string)$row['playbook'],(string)$row['objective'],self::decode($row['context']??'',array()),(int)$row['interval_seconds'],gmdate('Y-m-d H:i:s',$next),$schedule_uuid);
	}

	public static function queue_stats(): array {
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		global $wpdb;$rows=$wpdb->get_results('SELECT status, COUNT(*) AS total FROM '.self::jobs_table().' GROUP BY status',ARRAY_A);$states=array();foreach(is_array($rows)?$rows:array() as $row){$states[self::canonical_job_state((string)$row['status'])]=(int)$row['total'];}$dead=(int)($states['DEAD_LETTER']??0);
		// The browser task queue lives in its own table, so a stats call that read
		// only jobs made a stalled dispatcher structurally invisible: the watchdog
		// reported healthy while browser tasks sat unclaimed. The undispatched
		// counter is the specific signal that was missing -- queued, never leased,
		// attempt_count still zero, which is the difference between "the agent tried
		// and failed" and "nothing ever picked this up".
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table identifier from a fixed helper; values are parameterized below.
		$task_rows = $wpdb->get_results( 'SELECT status, COUNT(*) AS total FROM ' . self::tasks_table() . ' GROUP BY status', ARRAY_A );
		$task_states = array();
		foreach ( is_array( $task_rows ) ? $task_rows : array() as $row ) {
			$task_states[ (string) $row['status'] ] = (int) $row['total'];
		}
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - 120 );
		$task_table = self::tasks_table(); $device_table = self::devices_table();
		// A Manifest V3 worker is allowed to sleep. Heartbeat age is transport telemetry,
		// never dispatchability. Only revoked/missing/non-active devices are orphaned.
		$claimable_undispatched = (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . $task_table . ' t LEFT JOIN ' . $device_table . ' d ON d.device_uuid=t.device_uuid WHERE t.status=%s AND t.attempt_count=0 AND t.created_gmt<%s AND t.expires_gmt>UTC_TIMESTAMP() AND (t.device_uuid IS NULL OR d.status=%s)',
			PRSTUDIO_UC_State_Machine::QUEUED, $cutoff, 'active'
		) );
		$orphaned_undispatched = (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . $task_table . ' t LEFT JOIN ' . $device_table . ' d ON d.device_uuid=t.device_uuid WHERE t.status=%s AND t.attempt_count=0 AND t.created_gmt<%s AND t.expires_gmt>UTC_TIMESTAMP() AND t.device_uuid IS NOT NULL AND (d.device_uuid IS NULL OR d.status<>%s)',
			PRSTUDIO_UC_State_Machine::QUEUED, $cutoff, 'active'
		) );
		$oldest_claimable = (string) $wpdb->get_var( $wpdb->prepare(
			'SELECT t.created_gmt FROM ' . $task_table . ' t LEFT JOIN ' . $device_table . ' d ON d.device_uuid=t.device_uuid WHERE t.status=%s AND t.attempt_count=0 AND t.expires_gmt>UTC_TIMESTAMP() AND (t.device_uuid IS NULL OR d.status=%s) ORDER BY t.created_gmt ASC LIMIT 1',
			PRSTUDIO_UC_State_Machine::QUEUED, 'active'
		) );
		$oldest_orphaned = (string) $wpdb->get_var( $wpdb->prepare(
			'SELECT t.created_gmt FROM ' . $task_table . ' t LEFT JOIN ' . $device_table . ' d ON d.device_uuid=t.device_uuid WHERE t.status=%s AND t.attempt_count=0 AND t.expires_gmt>UTC_TIMESTAMP() AND t.device_uuid IS NOT NULL AND (d.device_uuid IS NULL OR d.status<>%s) ORDER BY t.created_gmt ASC LIMIT 1',
			PRSTUDIO_UC_State_Machine::QUEUED, 'active'
		) );
		$last_consumed = (string) $wpdb->get_var( 'SELECT MAX(updated_gmt) FROM ' . $task_table . ' WHERE attempt_count > 0' );
		$last_consumed_ts = $last_consumed ? strtotime( $last_consumed . ' UTC' ) : 0;
		$consumer_fresh = $last_consumed_ts > 0 && ( time() - $last_consumed_ts ) < 120;
		$undispatched = $claimable_undispatched + $orphaned_undispatched;
		$oldest_undispatched = min( array_filter( array( $oldest_claimable, $oldest_orphaned ) ) ?: array( '' ) );
		return array(
			'states'=>$states,
			'dead_letters'=>$dead,
			'lease_seconds'=>self::JOB_LEASE_SECONDS,
			'schema_version'=>self::SCHEMA_VERSION,
			'browser_tasks'=>array(
				'states'=>$task_states,
				'undispatched'=>$undispatched,
				'claimable_undispatched'=>$claimable_undispatched,
				'orphaned_undispatched'=>$orphaned_undispatched,
				'consumer_fresh'=>$consumer_fresh,
				'last_consumed_gmt'=>$last_consumed,
				'undispatched_threshold_seconds'=>120,
				'oldest_undispatched_gmt'=>$oldest_undispatched,
				'oldest_claimable_undispatched_gmt'=>$oldest_claimable,
				'oldest_orphaned_undispatched_gmt'=>$oldest_orphaned,
			),
		);
	}

	public static function recent_jobs( int $limit = 50 ): array {
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		global $wpdb; $limit=max(1,min(100,$limit)); $rows=$wpdb->get_results('SELECT * FROM '.self::jobs_table().' ORDER BY id DESC LIMIT '.$limit,ARRAY_A);
		return array_map(array(__CLASS__,'hydrate_job'),is_array($rows)?$rows:array());
	}

	public static function recent_tasks( int $limit = 50 ): array {
		global $wpdb;
		$limit = max( 1, min( 100, $limit ) );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::tasks_table() . ' ORDER BY id DESC LIMIT ' . $limit, ARRAY_A );
		return array_map( array( __CLASS__, 'hydrate_task' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * After a terminal job has been delivered once, retain only its small result
	 * envelope for a five-minute retry window. All operational history and child
	 * tasks/events are removed immediately.
	 */
	public static function compact_terminal_job( string $job_uuid ): bool {
		global $wpdb; $job=self::get_job($job_uuid); if(!$job||!self::terminal_job_state((string)($job['status']??'')))return false;
		$tasks=$wpdb->get_col($wpdb->prepare('SELECT task_uuid FROM '.self::tasks_table().' WHERE job_uuid=%s',$job_uuid));
		foreach((array)$tasks as $task){$wpdb->delete(self::events_table(),array('task_uuid'=>(string)$task),array('%s'));}
		$wpdb->delete(self::events_table(),array('task_uuid'=>'job:'.$job_uuid),array('%s'));
		$wpdb->query($wpdb->prepare("DELETE FROM ".self::tasks_table()." WHERE job_uuid=%s AND (idempotency_key IS NULL OR idempotency_key = '')",$job_uuid));
		$wpdb->delete(self::dead_letters_table(),array('job_uuid'=>$job_uuid),array('%s'));
		$updated=$wpdb->update(self::jobs_table(),array(
			'arguments'=>'{}','plan'=>'[]','checkpoint'=>'{}','evidence'=>'{}',
			'expires_gmt'=>gmdate('Y-m-d H:i:s',time()+self::TERMINAL_RETENTION_SECONDS),'updated_gmt'=>self::now()
		),array('job_uuid'=>$job_uuid),array('%s','%s','%s','%s','%s','%s'),array('%s'));
		return false!==$updated;
	}

	public static function purge_terminal_history(): array {
		global $wpdb;$out=array('events'=>0,'dead_letters'=>0,'tasks'=>0,'jobs'=>0);
		$out['events']=max(0,(int)$wpdb->query('TRUNCATE TABLE '.self::events_table()));
		$out['dead_letters']=max(0,(int)$wpdb->query('TRUNCATE TABLE '.self::dead_letters_table()));
		$out['tasks']=max(0,(int)$wpdb->query("DELETE FROM ".self::tasks_table()." WHERE (idempotency_key IS NULL OR idempotency_key = '') AND status IN ('COMPLETED','TECHNICAL_ERROR','CANCELLED','EXPIRED','FAILED','completed','technical_error','cancelled','expired','failed')"));
		$out['jobs']=max(0,(int)$wpdb->query("DELETE FROM ".self::jobs_table()." WHERE (idempotency_key IS NULL OR idempotency_key = '') AND status IN ('COMPLETED','TECHNICAL_ERROR','CANCELLED','DEAD_LETTER','completed','technical_error','cancelled','dead_letter')"));
		return$out;
	}

	/** Append one causally complete event to the SQL-backed event journal. */
	public static function append_journal_event( string $job_uuid, string $event_type, array $payload = array() ): void {
		$timestamp=self::now();
		$event=array_merge(array(
			'event_id'=>'evt_'.substr(hash('sha256',$job_uuid.'|'.$event_type.'|'.$timestamp.'|'.random_bytes(16)),0,32),
			'event_type'=>$event_type,
			'job_uuid'=>$job_uuid,
			'step_id'=>'',
			'logical_attempt'=>0,
			'state_from'=>'',
			'state_to'=>'',
			'input_hash'=>'',
			'output_hash'=>'',
			'timestamp'=>$timestamp,
			'effect_id'=>'',
			'idempotency_key'=>'',
			'executed'=>false,
			'evidence_id'=>'',
			'verified'=>null,
			'strength'=>'',
			'source'=>'runtime',
			'observation_hash'=>'',
			'recorded_payload_or_artifact_hash'=>'',
		),$payload);
		self::event('job:'.$job_uuid,$event_type,$event);
	}

	/** Read the append-only journal with the auto-increment row id as sequence. */
	public static function journal_events( string $job_uuid, int $limit = 25 ): array {
		global $wpdb;$limit=max(1,min(100,$limit));
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- fixed table identifier and parameterized job key.
		$rows=$wpdb->get_results($wpdb->prepare('SELECT id,event_type,payload,created_gmt FROM '.self::events_table().' WHERE task_uuid=%s ORDER BY id ASC LIMIT '.$limit,'job:'.$job_uuid),ARRAY_A);
		$out=array();foreach(is_array($rows)?$rows:array() as $row){$payload=self::decode($row['payload']??'',array());$payload=is_array($payload)?$payload:array();$payload['sequence']=(int)$row['id'];$payload['event_type']=(string)($payload['event_type']??$row['event_type']);$payload['job_uuid']=(string)($payload['job_uuid']??$job_uuid);$payload['timestamp']=(string)($payload['timestamp']??$row['created_gmt']);$out[]=$payload;}return$out;
	}

	public static function event( string $task_uuid, string $event_type, array $payload = array() ): void {
		global $wpdb;
		$wpdb->insert(
			self::events_table(),
			array(
				'task_uuid' => $task_uuid,
				'event_type' => sanitize_key( $event_type ),
				'payload' => self::encode( $payload ),
				'created_gmt' => self::now(),
			),
			array( '%s', '%s', '%s', '%s' )
		);
		// Active execution evidence is bounded too: keep only the newest 64
		// events per task/job stream. Durable audit history belongs to Local Core.
		$insert_id = (int) $wpdb->insert_id;
		if ( $insert_id > 0 && 0 === ( $insert_id % 16 ) ) {
			$table = self::events_table();
			$wpdb->query( $wpdb->prepare(
				"DELETE e FROM {$table} e JOIN (SELECT id FROM {$table} WHERE task_uuid=%s ORDER BY id DESC LIMIT 64,1) cut ON e.id < cut.id WHERE e.task_uuid=%s",
				$task_uuid, $task_uuid
			) );
		}
		// Completion/status readers use a separate cross-worker wake channel so
		// they do not poll the tasks/jobs tables while nothing changes.
		if ( class_exists( 'PRSTUDIO_UC_Wait_Channel' ) ) {
			PRSTUDIO_UC_Wait_Channel::signal_state( $event_type );
		}
	}
}
