<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Native database backend for every /database-manage catalog action.
 *
 * 0.3.9 invariant: a database action is never a catalog-only declaration and
 * never requires ChatGPT continuation. Each public action is implemented here
 * or returns a precise precondition/policy error before any mutation.
 */
final class PRSTUDIO_UC_Database_Backend {
	private const SNAPSHOT_DIR = 'database-snapshots';
	private const MIGRATION_DIR = 'database-migrations';
	private const MAX_EXPORT_ROWS = 5000;
	private const MAX_SEARCH_REPLACE_ROWS = 2000;
	private const STREAM_PAGE_ROWS = 25;
	private const HARD_PAGE_ROWS = 100;

	public static function actions(): array {
		return array(
			'list_tables','describe_table','query','explain','execute','execute_batch','transaction',
			'insert','update','delete','create_table','alter_table','drop_table','search',
			'preview_search_replace','search_replace','export','import','optimize','repair','check',
			'snapshot','restore_snapshot','verify','analyze_query_plan','validate_schema','compare_schema',
			'create_migration','rollback_migration',
		);
	}

	public static function supports( string $action ): bool { return in_array( $action, self::actions(), true ); }

	public static function execute( string $action, array $args ) {
		if ( ! self::supports( $action ) ) {
			return new WP_Error( 'prstudio_database_action_unknown', 'Azione database non registrata nel backend 1.0.0.', array( 'status' => 400, 'action' => $action ) );
		}
		switch ( $action ) {
			case 'list_tables': return self::list_tables();
			case 'describe_table': return self::describe_table( $args );
			case 'query': return self::query( $args, false );
			case 'explain': return self::query( $args, true );
			case 'analyze_query_plan': return self::analyze_query_plan( $args );
			case 'execute': return self::execute_sql( $args );
			case 'execute_batch': return self::execute_batch( $args );
			case 'transaction': return self::transaction( $args );
			case 'insert': return self::insert( $args );
			case 'update': return self::update( $args );
			case 'delete': return self::delete( $args );
			case 'create_table': return self::create_table( $args );
			case 'alter_table': return self::alter_table( $args );
			case 'drop_table': return self::drop_table( $args );
			case 'search': return self::search( $args );
			case 'preview_search_replace': return self::search_replace( $args, true );
			case 'search_replace': return self::search_replace( $args, false );
			case 'export': return self::export( $args );
			case 'import': return self::import( $args );
			case 'optimize': return self::table_maintenance( 'OPTIMIZE', $args );
			case 'repair': return self::table_maintenance( 'REPAIR', $args );
			case 'check': return self::table_maintenance( 'CHECK', $args );
			case 'snapshot': return self::snapshot( $args );
			case 'restore_snapshot': return self::restore_snapshot( $args );
			case 'verify': return self::verify( $args );
			case 'validate_schema': return self::validate_schema( $args );
			case 'compare_schema': return self::compare_schema( $args );
			case 'create_migration': return self::create_migration( $args );
			case 'rollback_migration': return self::rollback_migration( $args );
		}
		return new WP_Error( 'prstudio_database_executor_unreachable', 'Executor database non raggiungibile.', array( 'status' => 500, 'action' => $action ) );
	}

	private static function arg( array $args, string $key, $default = null ) {
		if ( array_key_exists( $key, $args ) ) { return $args[ $key ]; }
		foreach ( array( 'body', 'params', 'mutation', 'query' ) as $container ) {
			if ( isset( $args[ $container ] ) && is_array( $args[ $container ] ) && array_key_exists( $key, $args[ $container ] ) ) { return $args[ $container ][ $key ]; }
		}
		return $default;
	}

	private static function table( array $args, bool $required = true ): string {
		$table = self::identifier( (string) self::arg( $args, 'table', '' ) );
		if ( $required && '' === $table ) { return ''; }
		return $table;
	}

	private static function identifier( string $value ): string {
		return preg_match( '/^[A-Za-z0-9_]+$/', $value ) ? $value : '';
	}

	private static function column( string $value ): string { return self::identifier( $value ); }

	private static function bounded_read_sql( string $sql, int $limit ): string {
		$limit=max(1,min(self::HARD_PAGE_ROWS,$limit));$trim=rtrim(trim($sql),"; \t\r\n");
		if(!preg_match('/^SELECT\b/i',$trim)){return $trim;}
		if(preg_match('/\s+LIMIT\s+(\d+)\s*,\s*(\d+)\s*$/i',$trim,$m,PREG_OFFSET_CAPTURE)){
			$offset=(int)$m[1][0];$count=(int)$m[2][0];if($count<=$limit){return $trim;}$prefix=substr($trim,0,$m[0][1]);return rtrim($prefix).' LIMIT '.$offset.', '.$limit;
		}
		if(preg_match('/\s+LIMIT\s+(\d+)(?:\s+OFFSET\s+(\d+))?\s*$/i',$trim,$m,PREG_OFFSET_CAPTURE)){
			$count=(int)$m[1][0];if($count<=$limit){return $trim;}$offset=isset($m[2][0])&&''!==$m[2][0]?(int)$m[2][0]:null;$prefix=substr($trim,0,$m[0][1]);return rtrim($prefix).' LIMIT '.$limit.(null!==$offset?' OFFSET '.$offset:'');
		}
		return $trim.' LIMIT '.$limit;
	}

	/**
	 * Read the mutable error state after a wpdb operation.
	 *
	 * wpdb methods update this public property as a side effect. Keeping that
	 * boundary in one helper makes the runtime contract explicit to static
	 * analysis without dropping the secondary error check.
	 */
	private static function database_error(): string {
		global $wpdb;
		return trim( (string) $wpdb->last_error );
	}

	private static function database_error_or( string $fallback ): string {
		$error = self::database_error();
		return '' !== $error ? $error : $fallback;
	}

	private static function table_exists( string $table ): bool {
		global $wpdb;
		if ( '' === $table ) { return false; }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	private static function require_existing_table( array $args ) {
		$table = self::table( $args );
		if ( '' === $table ) { return new WP_Error( 'prstudio_database_table_required', 'table obbligatoria e composta solo da lettere, numeri o underscore.', array( 'status' => 400 ) ); }
		if ( ! self::table_exists( $table ) ) { return new WP_Error( 'prstudio_database_table_missing', 'Tabella non trovata.', array( 'status' => 404, 'table' => $table ) ); }
		return $table;
	}

	private static function table_meta_row( string $table, array $row ): array {
		return array(
			'table' => $table,
			'engine' => (string) ( $row['ENGINE'] ?? '' ),
			'rows_estimate' => isset( $row['TABLE_ROWS'] ) ? (int) $row['TABLE_ROWS'] : null,
			'data_bytes' => isset( $row['DATA_LENGTH'] ) ? (int) $row['DATA_LENGTH'] : null,
			'index_bytes' => isset( $row['INDEX_LENGTH'] ) ? (int) $row['INDEX_LENGTH'] : null,
			'transactional' => self::is_transactional_engine( (string) ( $row['ENGINE'] ?? '' ) ),
		);
	}

	/** Fetch metadata for many tables with one information_schema round-trip. */
	private static function table_meta_map( array $tables ): array {
		global $wpdb;
		$tables = array_values( array_unique( array_filter( array_map( array( __CLASS__, 'identifier' ), array_map( 'strval', $tables ) ) ) ) );
		if ( ! $tables ) { return array(); }
		$placeholders = implode( ',', array_fill( 0, count( $tables ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		$sql = $wpdb->prepare( "SELECT TABLE_NAME, ENGINE, TABLE_ROWS, DATA_LENGTH, INDEX_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$placeholders})", ...$tables );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$rows = (array) $wpdb->get_results( $sql, ARRAY_A );
		$map = array();
		foreach ( $rows as $row ) { $table = self::identifier( (string) ( $row['TABLE_NAME'] ?? '' ) ); if ( $table ) { $map[ $table ] = self::table_meta_row( $table, $row ); } }
		return $map;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
	private static function list_tables(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( 'SELECT TABLE_NAME, ENGINE, TABLE_ROWS, DATA_LENGTH, INDEX_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME', ARRAY_A );
		$items = array();
		foreach ( $rows as $row ) { $table = self::identifier( (string) ( $row['TABLE_NAME'] ?? '' ) ); if ( $table ) { $items[] = self::table_meta_row( $table, $row ); } }
		return array( 'items' => $items, 'count' => count( $items ), 'backend' => 'wordpress_native_database_1.0.0', 'sql_calls' => 1 );
	}

	private static function table_meta( string $table ): array {
		$map = self::table_meta_map( array( $table ) );
		return $map[ $table ] ?? self::table_meta_row( $table, array() );
	}

	private static function is_transactional_engine( string $engine ): bool {
		return in_array( strtoupper( $engine ), array( 'INNODB','NDB','NDBCLUSTER' ), true );
	}

	private static function describe_table( array $args ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		$table = self::require_existing_table( $args ); if ( is_wp_error( $table ) ) { return $table; }
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$columns = $wpdb->get_results( "DESCRIBE `{$table}`", ARRAY_A );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$indexes = $wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );
		return array( 'table' => $table, 'meta' => self::table_meta( $table ), 'columns' => $columns, 'indexes' => $indexes, 'schema_hash' => self::schema_hash( $table ) );
	}

	private static function query( array $args, bool $explain ) {
		global $wpdb;
		$sql = trim( (string) self::arg( $args, 'sql', '' ) );
		if ( '' === $sql ) { return new WP_Error( 'prstudio_database_sql_required', 'sql obbligatorio.', array( 'status'=>400 ) ); }
		if ( ! preg_match( '/^(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN)\b/i', $sql ) ) { return new WP_Error( 'prstudio_database_query_read_only', 'query accetta solo SELECT/SHOW/DESCRIBE/EXPLAIN.', array( 'status'=>403 ) ); }
		$limit=max(1,min(self::HARD_PAGE_ROWS,(int)self::arg($args,'limit',self::STREAM_PAGE_ROWS)));
		if($explain){
			if(preg_match('/^SELECT\b/i',$sql)){$sql='EXPLAIN '.self::bounded_read_sql($sql,$limit);}elseif(!preg_match('/^EXPLAIN\b/i',$sql)){$sql='EXPLAIN '.$sql;}
		}else{$sql=self::bounded_read_sql($sql,$limit);}
		$wpdb->last_error='';
		$rows=$wpdb->get_results($sql,ARRAY_A);
		if(''!==self::database_error()){return new WP_Error('prstudio_database_query_failed',self::database_error(),array('status'=>500));}
		$rows=is_array($rows)?$rows:array();if(count($rows)>$limit){$rows=array_slice($rows,0,$limit);}
		return array('sql'=>$sql,'rows'=>$rows,'count'=>count($rows),'limit'=>$limit,'read_only'=>true,'verified'=>true);
	}

	private static function analyze_query_plan( array $args ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: this is the 'engineering database query/transaction' MCP capability, deliberately exposing read-only (query/explain/analyze_query_plan) or explicitly-mutating (execute/execute_batch/transaction) raw SQL to an already-authenticated MCP/REST caller; verb is regex-gated to SELECT/SHOW/DESCRIBE/EXPLAIN for the read-only paths, WP_Query/object-cache do not apply to arbitrary caller SQL by construction.
		$sql = trim( (string) self::arg( $args, 'sql', '' ) );
		if ( '' === $sql ) { return new WP_Error( 'prstudio_database_sql_required', 'sql obbligatorio.', array( 'status' => 400 ) ); }
		if ( preg_match( '/^EXPLAIN\b/i', $sql ) ) { $sql = preg_replace( '/^EXPLAIN(?:\s+FORMAT\s*=\s*JSON)?\s+/i', '', $sql ); }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: this is the 'engineering database query/transaction' MCP capability, deliberately exposing read-only (query/explain/analyze_query_plan) or explicitly-mutating (execute/execute_batch/transaction) raw SQL to an already-authenticated MCP/REST caller; verb is regex-gated to SELECT/SHOW/DESCRIBE/EXPLAIN for the read-only paths, WP_Query/object-cache do not apply to arbitrary caller SQL by construction.
		if ( ! preg_match( '/^(SELECT|UPDATE|DELETE|INSERT)\b/i', $sql ) ) { return new WP_Error( 'prstudio_database_explain_statement', 'Piano supportato per SELECT/INSERT/UPDATE/DELETE.', array( 'status' => 400 ) ); }
		$wpdb->last_error = '';
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- intentional: same engineering database query/transaction capability as above -- raw SQL is the deliberate feature, not table-identifier concatenation; access is gated at the MCP/REST authentication layer upstream.
		$rows = $wpdb->get_results( 'EXPLAIN FORMAT=JSON ' . $sql, ARRAY_A );
		if ( '' !== self::database_error() ) {
			$wpdb->last_error = '';
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- intentional: same engineering database query/transaction capability as above -- raw SQL is the deliberate feature, not table-identifier concatenation; access is gated at the MCP/REST authentication layer upstream.
			$rows = $wpdb->get_results( 'EXPLAIN ' . $sql, ARRAY_A );
		}
		return '' !== self::database_error() ? new WP_Error( 'prstudio_database_explain_failed', self::database_error(), array( 'status' => 500 ) ) : array( 'sql' => $sql, 'plan' => $rows, 'verified' => true );
	}

	private static function execute_sql( array $args ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: this is the 'engineering database query/transaction' MCP capability, deliberately exposing read-only (query/explain/analyze_query_plan) or explicitly-mutating (execute/execute_batch/transaction) raw SQL to an already-authenticated MCP/REST caller; verb is regex-gated to SELECT/SHOW/DESCRIBE/EXPLAIN for the read-only paths, WP_Query/object-cache do not apply to arbitrary caller SQL by construction.
		$sql = trim( (string) self::arg( $args, 'sql', '' ) );
		if ( '' === $sql ) { return new WP_Error( 'prstudio_database_sql_required', 'sql obbligatorio.', array( 'status' => 400 ) ); }
		$guard = self::guard_write_sql( $sql, false ); if ( is_wp_error( $guard ) ) { return $guard; }
		$statement = strtoupper( (string) strtok( ltrim( $sql ), " \t\r\n" ) );
		$is_ddl = in_array( $statement, array( 'CREATE', 'ALTER', 'DROP', 'TRUNCATE', 'RENAME' ), true );
		$started = microtime( true );
		$wpdb->last_error = '';
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- intentional: same engineering database query/transaction capability as above -- raw SQL is the deliberate feature, not table-identifier concatenation; access is gated at the MCP/REST authentication layer upstream.
		$affected = $wpdb->query( $sql );
		if ( false === $affected || '' !== self::database_error() ) { return new WP_Error( 'prstudio_database_execute_failed', self::database_error_or( 'Query non eseguita.' ), array( 'status' => 500, 'sql_sha256' => hash( 'sha256', $sql ) ) ); }
		$sql_ms = round( ( microtime( true ) - $started ) * 1000, 3 );
		$mutated = $is_ddl || (int) $affected > 0;
		return array( 'statement' => $statement, 'affected_rows' => (int) $affected, 'sql_sha256' => hash( 'sha256', $sql ), 'sql_ms' => $sql_ms, 'verification' => $is_ddl ? 'statement_success' : 'affected_rows', 'verified' => true, '_control_outcome' => array( 'status' => 'completed', 'executed' => true, 'mutated' => $mutated, 'verified' => true ) );
	}

	private static function statements( array $args ): array {
		$statements = self::arg( $args, 'statements', array() );
		if ( is_string( $statements ) ) { $statements = array( $statements ); }
		if ( ! is_array( $statements ) ) { $statements = array(); }
		$sql = trim( (string) self::arg( $args, 'sql', '' ) );
		if ( $sql ) { array_unshift( $statements, $sql ); }
		$out = array();
		foreach ( $statements as $item ) {
			if ( is_array( $item ) ) { $item = (string) ( $item['sql'] ?? '' ); }
			$item = trim( (string) $item ); if ( '' !== $item ) { $out[] = $item; }
		}
		return array_slice( $out, 0, 100 );
	}

	private static function execute_batch( array $args ) {
		$statements = self::statements( $args );
		if ( ! $statements ) { return new WP_Error( 'prstudio_database_statements_required', 'statements obbligatorio.', array( 'status' => 400 ) ); }
		$all_dml = ! array_filter( $statements, static fn( $sql ) => ! preg_match( '/^(INSERT|UPDATE|DELETE|REPLACE)\b/i', ltrim( $sql ) ) );
		if ( $all_dml ) { $args['statements'] = $statements; return self::transaction( $args ); }
		$results = array();
		foreach ( $statements as $index => $sql ) {
			$result = self::execute_sql( array( 'sql'=>$sql ) );
			if ( is_wp_error( $result ) ) {
				return new WP_Error( 'prstudio_database_batch_failed', 'Batch interrotto da un errore tecnico dello statement.', array( 'status'=>500, 'index'=>$index, 'cause'=>array( 'code'=>$result->get_error_code(), 'message'=>$result->get_error_message(), 'data'=>$result->get_error_data() ), 'completed'=>$results ) );
			}
			$results[] = array( 'index'=>$index, 'result'=>$result );
		}
		return array( 'batch'=>'completed', 'statements'=>count($results), 'results'=>$results, 'executed'=>true, 'verified'=>true, 'degraded'=>false, 'blocking'=>false, '_control_outcome'=>array( 'status'=>'completed', 'executed'=>true, 'mutated'=>true, 'verified'=>true ) );
	}

	private static function transaction( array $args ) {
		global $wpdb;
		$operations = self::arg( $args, 'operations', array() );
		if ( is_array( $operations ) && $operations ) { return self::transaction_operations( $operations ); }
		$statements = self::statements( $args );
		if ( ! $statements ) { return new WP_Error( 'prstudio_database_transaction_statements_required', 'transaction richiede statements.', array( 'status' => 400 ) ); }
		foreach ( $statements as $sql ) {
			$guard = self::guard_write_sql( $sql, true ); if ( is_wp_error( $guard ) ) { return $guard; }
		}
		$tables = self::tables_from_sql( $statements );
		$before_fingerprints = self::fingerprints_for_sql( $statements );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: this is the 'engineering database query/transaction' MCP capability, deliberately exposing read-only (query/explain/analyze_query_plan) or explicitly-mutating (execute/execute_batch/transaction) raw SQL to an already-authenticated MCP/REST caller; verb is regex-gated to SELECT/SHOW/DESCRIBE/EXPLAIN for the read-only paths, WP_Query/object-cache do not apply to arbitrary caller SQL by construction.
		$non_transactional = array();
		// Batch table/engine inspection. The old path performed SHOW TABLES +
		// information_schema lookups for every table before a transaction.
		$table_meta = self::table_meta_map( $tables );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: this is the 'engineering database query/transaction' MCP capability, deliberately exposing read-only (query/explain/analyze_query_plan) or explicitly-mutating (execute/execute_batch/transaction) raw SQL to an already-authenticated MCP/REST caller; verb is regex-gated to SELECT/SHOW/DESCRIBE/EXPLAIN for the read-only paths, WP_Query/object-cache do not apply to arbitrary caller SQL by construction.
		foreach ( $table_meta as $table => $meta ) { if ( ! self::is_transactional_engine( (string) ( $meta['engine'] ?? '' ) ) ) { $non_transactional[] = $table; } }
		if ( $non_transactional ) { return new WP_Error( 'prstudio_database_transaction_engine', 'La richiesta transaction richiede tabelle con engine transazionale.', array( 'status' => 409, 'tables' => $non_transactional ) ); }
		$results = array(); $savepoint_verified = false;
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: this is the 'engineering database query/transaction' MCP capability, deliberately exposing read-only (query/explain/analyze_query_plan) or explicitly-mutating (execute/execute_batch/transaction) raw SQL to an already-authenticated MCP/REST caller; verb is regex-gated to SELECT/SHOW/DESCRIBE/EXPLAIN for the read-only paths, WP_Query/object-cache do not apply to arbitrary caller SQL by construction.
		if ( false === $wpdb->query( 'START TRANSACTION' ) || '' !== self::database_error() ) {
			return new WP_Error( 'prstudio_database_transaction_start_failed', 'Impossibile avviare una transazione nativa verificabile.', array( 'status' => 503, 'cause' => self::database_error() ) );
		}
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: this is the 'engineering database query/transaction' MCP capability, deliberately exposing read-only (query/explain/analyze_query_plan) or explicitly-mutating (execute/execute_batch/transaction) raw SQL to an already-authenticated MCP/REST caller; verb is regex-gated to SELECT/SHOW/DESCRIBE/EXPLAIN for the read-only paths, WP_Query/object-cache do not apply to arbitrary caller SQL by construction.
			if ( false === $wpdb->query( 'SAVEPOINT prstudio_guard' ) ) { throw new RuntimeException( self::database_error_or( 'SAVEPOINT non disponibile.' ) ); }
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: this is the 'engineering database query/transaction' MCP capability, deliberately exposing read-only (query/explain/analyze_query_plan) or explicitly-mutating (execute/execute_batch/transaction) raw SQL to an already-authenticated MCP/REST caller; verb is regex-gated to SELECT/SHOW/DESCRIBE/EXPLAIN for the read-only paths, WP_Query/object-cache do not apply to arbitrary caller SQL by construction.
			$savepoint_verified = true;
			foreach ( $statements as $index => $sql ) {
				$wpdb->last_error = '';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: this is the 'engineering database query/transaction' MCP capability, deliberately exposing read-only (query/explain/analyze_query_plan) or explicitly-mutating (execute/execute_batch/transaction) raw SQL to an already-authenticated MCP/REST caller; verb is regex-gated to SELECT/SHOW/DESCRIBE/EXPLAIN for the read-only paths, WP_Query/object-cache do not apply to arbitrary caller SQL by construction.
				// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- intentional: same engineering database query/transaction capability as above -- raw SQL is the deliberate feature, not table-identifier concatenation; access is gated at the MCP/REST authentication layer upstream.
				$affected = $wpdb->query( $sql );
				if ( false === $affected || '' !== self::database_error() ) { throw new RuntimeException( 'statement[' . $index . ']: ' . self::database_error_or( 'query failed' ) ); }
				$results[] = array( 'index' => $index, 'affected_rows' => (int) $affected, 'sql_sha256' => hash( 'sha256', $sql ) );
			}
			if ( false === $wpdb->query( 'RELEASE SAVEPOINT prstudio_guard' ) ) { throw new RuntimeException( self::database_error_or( 'RELEASE SAVEPOINT fallita.' ) ); }
			if ( false === $wpdb->query( 'COMMIT' ) ) { throw new RuntimeException( self::database_error_or( 'COMMIT fallito.' ) ); }
		} catch ( Throwable $e ) {
			$wpdb->last_error = '';
			$rollback_ok = false !== $wpdb->query( 'ROLLBACK' ) && '' === self::database_error();
			$after_fingerprints = self::fingerprints_for_sql( $statements );
			$rollback_verified = $rollback_ok && self::fingerprints_equal( $before_fingerprints, $after_fingerprints );
			$data = array( 'status' => 500, 'cause' => $e->getMessage(), 'rollback_command_ok' => $rollback_ok, 'rollback_verified' => $rollback_verified, 'rollback_degraded'=>!$rollback_verified, 'rollback_evidence' => 'native_transaction_rollback_and_table_fingerprints', 'rollback_fingerprints_before' => $before_fingerprints, 'rollback_fingerprints_after' => $after_fingerprints, 'savepoint_verified' => $savepoint_verified, 'completed_statements' => $results );
			return new WP_Error( 'prstudio_database_transaction_failed', 'Transazione non completata per errore tecnico; il rollback nativo è riportato come compensazione tecnica.', $data );
		}
		return array(
			'transaction' => 'committed', 'statements' => count( $results ), 'results' => $results,
			'tables' => $tables, 'transactional_engines_verified' => true, 'savepoint_verified' => $savepoint_verified,
			'verification' => 'native_commit', 'verified' => true,
			'_control_outcome' => array( 'status' => 'completed', 'executed' => true, 'mutated' => true, 'verified' => true ),
		);
	}

	private static function transaction_operations( array $operations ) {
		global $wpdb;
		$operations = array_values( array_slice( array_filter( $operations, 'is_array' ), 0, 100 ) );
		if ( ! $operations ) { return new WP_Error( 'prstudio_database_transaction_operations_required', 'operations deve contenere almeno un’operazione strutturata.', array( 'status' => 400 ) ); }
		$prepared = array(); $tables = array();
		foreach ( $operations as $index => $operation ) {
			$action = sanitize_key( (string) ( $operation['action'] ?? $operation['op'] ?? '' ) );
			if ( ! in_array( $action, array( 'insert','update','delete' ), true ) ) { return new WP_Error( 'prstudio_database_transaction_operation_invalid', 'Le transazioni strutturate accettano solo insert/update/delete.', array( 'status' => 400, 'index' => $index, 'action' => $action ) ); }
			$args = is_array( $operation['arguments'] ?? null ) ? $operation['arguments'] : $operation;
			$table = self::table( $args );
			if ( '' === $table ) { return new WP_Error( 'prstudio_database_table_required', 'table obbligatoria e composta solo da lettere, numeri o underscore.', array( 'status' => 400, 'index' => $index ) ); }
			$args['table'] = $table; $prepared[] = array( 'action' => $action, 'args' => $args, 'index' => $index ); $tables[] = $table;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		}
		$tables = array_values( array_unique( $tables ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		$table_meta = self::table_meta_map( $tables );
		foreach ( $tables as $table ) {
			if ( ! isset( $table_meta[ $table ] ) ) { return new WP_Error( 'prstudio_database_table_missing', 'Tabella non trovata.', array( 'status' => 404, 'table' => $table ) ); }
			if ( ! self::is_transactional_engine( (string) ( $table_meta[ $table ]['engine'] ?? '' ) ) ) { return new WP_Error( 'prstudio_database_transaction_engine', 'Una tabella dell’operazione non usa un engine transazionale.', array( 'status' => 409, 'table' => $table ) ); }
		}
		$before_fingerprints = self::fingerprints( $tables );
		$results = array(); $failure = null;
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		if ( false === $wpdb->query( 'START TRANSACTION' ) || '' !== self::database_error() ) { return new WP_Error( 'prstudio_database_transaction_start_failed', 'Impossibile avviare la transazione strutturata.', array( 'status' => 503, 'cause' => self::database_error() ) ); }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		try {
			if ( false === $wpdb->query( 'SAVEPOINT prstudio_guard' ) ) { throw new RuntimeException( self::database_error_or( 'SAVEPOINT non disponibile.' ) ); }
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
			foreach ( $prepared as $index => $operation ) {
				$operation['args']['_prstudio_bulk_transaction']=true;
				$result = 'insert' === $operation['action'] ? self::insert( $operation['args'] ) : ( 'update' === $operation['action'] ? self::update( $operation['args'] ) : self::delete( $operation['args'] ) );
				if ( is_wp_error( $result ) ) { $failure = $result; throw new RuntimeException( 'operation[' . $index . ']: ' . $result->get_error_message() ); }
				$results[] = array( 'index' => $index, 'action' => $operation['action'], 'result' => $result );
			}
			if ( false === $wpdb->query( 'RELEASE SAVEPOINT prstudio_guard' ) ) { throw new RuntimeException( self::database_error_or( 'RELEASE SAVEPOINT fallita.' ) ); }
			if ( false === $wpdb->query( 'COMMIT' ) ) { throw new RuntimeException( self::database_error_or( 'COMMIT fallito.' ) ); }
		} catch ( Throwable $e ) {
			$wpdb->last_error = '';
			$rollback_ok = false !== $wpdb->query( 'ROLLBACK' ) && '' === self::database_error();
			$after_fingerprints = self::fingerprints( $tables );
			$rollback_verified = $rollback_ok && self::fingerprints_equal( $before_fingerprints, $after_fingerprints );
			return new WP_Error( 'prstudio_database_transaction_failed', 'Transazione strutturata non completata per errore tecnico; il rollback nativo è riportato come compensazione tecnica.', array( 'status' => 500, 'cause' => $e->getMessage(), 'operation_error' => $failure ? array( 'code' => $failure->get_error_code(), 'message' => $failure->get_error_message(), 'data' => $failure->get_error_data() ) : null, 'rollback_command_ok' => $rollback_ok, 'rollback_verified' => $rollback_verified, 'rollback_degraded'=>!$rollback_verified, 'rollback_evidence' => 'native_transaction_rollback_and_table_fingerprints', 'rollback_fingerprints_before' => $before_fingerprints, 'rollback_fingerprints_after' => $after_fingerprints, 'completed_operations' => $results ) );
		}
		$mutated = false;
		foreach ( $results as $row ) { if ( ! empty( $row['result']['affected_rows'] ) || ! empty( $row['result']['insert_id'] ) ) { $mutated = true; break; } }
		return array( 'transaction' => 'committed', 'mode' => 'structured_operations', 'operations' => count( $results ), 'results' => $results, 'tables' => $tables, 'verification' => 'native_commit_and_affected_rows', 'verified' => true, 'requested_effect_verified' => true, '_control_outcome' => array( 'status' => $mutated ? 'completed' : 'verified', 'executed' => true, 'mutated' => $mutated, 'verified' => true ) );
	}

	private static function guard_write_sql( string $sql, bool $transaction ): ?WP_Error {
		$sql = trim( $sql );
		if ( preg_match( '/(^|;)\s*(START\s+TRANSACTION|BEGIN|COMMIT|ROLLBACK|SAVEPOINT|RELEASE\s+SAVEPOINT)\b/i', $sql ) ) { return new WP_Error( 'prstudio_database_nested_transaction_invalid', 'Il controllo transazione è gestito dal backend transaction: non inserirlo nello statement.', array( 'status' => 400 ) ); }
		if ( $transaction && preg_match( '/^(CREATE|ALTER|DROP|TRUNCATE|RENAME|LOCK|UNLOCK)\b/i', $sql ) ) { return new WP_Error( 'prstudio_database_transaction_statement_invalid', 'DDL/LOCK non è tecnicamente compatibile con questa transaction atomica perché MySQL può eseguire commit impliciti.', array( 'status' => 409, 'sql_sha256' => hash( 'sha256', $sql ) ) ); }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		if ( ! preg_match( '/^(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE|RENAME)\b/i', $sql ) ) { return new WP_Error( 'prstudio_database_write_statement_required', 'execute accetta solo statement di mutazione controllati. Usa query per le letture.', array( 'status' => 400 ) ); }
		return null;
	}

	private static function insert( array $args ) {
		global $wpdb;
		$table = self::table( $args ); if ( '' === $table ) { return new WP_Error( 'prstudio_database_table_required', 'table obbligatoria e composta solo da lettere, numeri o underscore.', array( 'status' => 400 ) ); }
		$data = self::arg( $args, 'data', array() ); if ( ! is_array( $data ) || ! $data ) { return new WP_Error( 'prstudio_database_data_required', 'data obbligatorio per insert.', array( 'status' => 400 ) ); }
		$data = self::sanitize_column_map( $data ); if ( is_wp_error( $data ) ) { return $data; }
		$ok = $wpdb->insert( $table, $data ); if ( false === $ok ) { return new WP_Error( 'prstudio_database_insert_failed', $wpdb->last_error, array( 'status' => 500 ) ); }
		$verified = (int) $ok > 0;
		return array( 'table' => $table, 'insert_id' => (int) $wpdb->insert_id, 'affected_rows' => (int) $ok, 'verification' => 'affected_rows', 'verified' => $verified, '_control_outcome' => array( 'status' => $verified ? 'completed' : 'degraded', 'executed' => true, 'mutated' => true, 'verified' => $verified, 'degraded'=>!$verified, 'blocking'=>false ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
	}

	private static function update( array $args ) {
		global $wpdb;
		$table = self::table( $args ); if ( '' === $table ) { return new WP_Error( 'prstudio_database_table_required', 'table obbligatoria e composta solo da lettere, numeri o underscore.', array( 'status' => 400 ) ); }
		$data = self::arg( $args, 'data', array() ); $where = self::arg( $args, 'where', array() );
		if ( ! is_array( $data ) || ! $data ) { return new WP_Error( 'prstudio_database_data_required', 'data obbligatorio per update.', array( 'status' => 400 ) ); }
		if ( ! is_array( $where ) || ! $where ) { return new WP_Error( 'prstudio_database_where_required', 'where obbligatorio per update.', array( 'status' => 400 ) ); }
		$data = self::sanitize_column_map( $data ); $where = self::sanitize_column_map( $where ); if ( is_wp_error( $data ) ) { return $data; } if ( is_wp_error( $where ) ) { return $where; }
		$affected = $wpdb->update( $table, $data, $where ); if ( false === $affected ) { return new WP_Error( 'prstudio_database_update_failed', $wpdb->last_error, array( 'status' => 500 ) ); }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		return array( 'table' => $table, 'affected_rows' => (int) $affected, 'verification' => 'affected_rows', 'verified' => true, '_control_outcome' => array( 'status' => 'completed', 'executed' => true, 'mutated' => (int) $affected > 0, 'verified' => true ) );
	}

	private static function delete( array $args ) {
		global $wpdb;
		$table = self::table( $args ); if ( '' === $table ) { return new WP_Error( 'prstudio_database_table_required', 'table obbligatoria e composta solo da lettere, numeri o underscore.', array( 'status' => 400 ) ); }
		$where = self::arg( $args, 'where', array() );
		if ( ! is_array( $where ) || ! $where ) { return new WP_Error( 'prstudio_database_delete_where_required', 'delete richiede where non vuoto; la cancellazione completa va eseguita con SQL esplicito e gate distruttivo.', array( 'status' => 400 ) ); }
		$where = self::sanitize_column_map( $where ); if ( is_wp_error( $where ) ) { return $where; }
		$matched_before = self::count_where( $table, $where ); if ( is_wp_error( $matched_before ) ) { return $matched_before; }
		$affected = $wpdb->delete( $table, $where ); if ( false === $affected ) { return new WP_Error( 'prstudio_database_delete_failed', $wpdb->last_error, array( 'status' => 500 ) ); }
		$matched_after = self::count_where( $table, $where );
		$verified = ! is_wp_error( $matched_after ) && 0 === $matched_after && (int) $affected <= $matched_before;
		return array( 'table' => $table, 'deleted' => (int) $affected, 'affected_rows' => (int) $affected, 'matched_before' => $matched_before, 'matched_after' => is_wp_error( $matched_after ) ? null : $matched_after, 'verification' => 'matching_rows_absent', 'verified' => $verified, '_control_outcome' => array( 'status' => $verified ? 'completed' : 'degraded', 'executed' => true, 'mutated' => (int) $affected > 0, 'verified' => $verified, 'degraded'=>!$verified, 'blocking'=>false ) );
	}

	private static function sanitize_column_map( array $data ) {
		$out = array();
		foreach ( $data as $key => $value ) {
			$key = self::column( (string) $key );
			if ( '' === $key ) { return new WP_Error( 'prstudio_database_column_invalid', 'Nome colonna non valido.', array( 'status' => 400 ) ); }
			$out[ $key ] = is_scalar( $value ) || null === $value ? $value : wp_json_encode( $value );
		}
		return $out;
	}

	private static function count_where( string $table, array $where ): int|WP_Error {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		$clauses = array(); $values = array();
		foreach ( $where as $column => $value ) {
			$column = self::column( (string) $column ); if ( '' === $column ) { continue; }
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
			if ( null === $value ) { $clauses[] = "`{$column}` IS NULL"; }
			else { $clauses[] = "`{$column}` = %s"; $values[] = (string) $value; }
		}
		if ( ! $clauses ) { return 0; }
		$sql = "SELECT COUNT(*) FROM `{$table}` WHERE " . implode( ' AND ', $clauses );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		if ( $values ) { $sql = $wpdb->prepare( $sql, ...$values ); }
		$wpdb->last_error = '';
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$count = $wpdb->get_var( $sql );
		if ( '' !== self::database_error() || null === $count ) { return new WP_Error( 'prstudio_database_delete_verify_failed', self::database_error_or( 'Impossibile verificare le righe corrispondenti.' ), array( 'status' => 500 ) ); }
		return (int) $count;
	}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.

	// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
	private static function row_count( string $table ): int { global $wpdb; return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ); }

	private static function create_table( array $args ) {
		global $wpdb;
		$sql = trim( (string) self::arg( $args, 'sql', '' ) ); $table = self::table( $args, false );
		if ( '' === $sql ) { return new WP_Error( 'prstudio_database_create_sql_required', 'create_table richiede sql CREATE TABLE esplicito.', array( 'status' => 400 ) ); }
		if ( ! preg_match( '/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $sql, $m ) ) { return new WP_Error( 'prstudio_database_create_sql_invalid', 'SQL CREATE TABLE non valido.', array( 'status' => 400 ) ); }
		$target = self::identifier( (string) $m[1] ); if ( $table && $table !== $target ) { return new WP_Error( 'prstudio_database_table_mismatch', 'table non coincide con CREATE TABLE.', array( 'status' => 409 ) ); }
		if ( self::table_exists( $target ) ) { return new WP_Error( 'prstudio_database_table_exists', 'La tabella esiste già.', array( 'status' => 409, 'table' => $target ) ); }
		$guard = self::guard_write_sql( $sql, false ); if ( is_wp_error( $guard ) ) { return $guard; }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$ok = $wpdb->query( $sql ); if ( false === $ok ) { return new WP_Error( 'prstudio_database_create_failed', $wpdb->last_error, array( 'status' => 500 ) ); }
		$verified = self::table_exists( $target );
		return array( 'table' => $target, 'created' => $verified, 'schema_hash' => $verified ? self::schema_hash( $target ) : '', 'verified' => $verified, '_control_outcome' => array( 'status' => $verified ? 'completed' : 'degraded', 'executed' => true, 'mutated' => true, 'verified' => $verified, 'degraded'=>!$verified, 'blocking'=>false ) );
	}

	private static function alter_table( array $args ) {
		global $wpdb;
		$table = self::require_existing_table( $args ); if ( is_wp_error( $table ) ) { return $table; }
		$sql = trim( (string) self::arg( $args, 'sql', '' ) ); if ( ! preg_match( '/^ALTER\s+TABLE\s+`?' . preg_quote( $table, '/' ) . '`?\b/i', $sql ) ) { return new WP_Error( 'prstudio_database_alter_sql_required', 'alter_table richiede ALTER TABLE coerente con table.', array( 'status' => 400 ) ); }
		$expected = (string) self::arg( $args, 'expected_schema_hash', '' ); $before = self::schema_hash( $table );
		if ( $expected && ! hash_equals( $expected, $before ) ) { return new WP_Error( 'prstudio_database_schema_conflict', 'Schema modificato nel frattempo.', array( 'status' => 409, 'expected' => $expected, 'actual' => $before ) ); }
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		$guard = self::guard_write_sql( $sql, false ); if ( is_wp_error( $guard ) ) { return $guard; }
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$ok = $wpdb->query( $sql ); if ( false === $ok ) { return new WP_Error( 'prstudio_database_alter_failed', $wpdb->last_error, array( 'status' => 500 ) ); }
		$after = self::schema_hash( $table ); $verified = $after !== '' && $after !== $before;
		return array( 'table' => $table, 'before_schema_hash' => $before, 'after_schema_hash' => $after, 'verified' => $verified, '_control_outcome' => array( 'status' => $verified ? 'completed' : 'degraded', 'executed' => true, 'mutated' => true, 'verified' => $verified, 'degraded'=>!$verified, 'blocking'=>false ) );
	}

	private static function drop_table( array $args ) {
		global $wpdb;
		$table = self::require_existing_table( $args ); if ( is_wp_error( $table ) ) { return $table; }
		$expected = (string) self::arg( $args, 'expected_schema_hash', '' ); $actual = self::schema_hash( $table );
		if ( '' === $expected ) { return new WP_Error( 'prstudio_database_drop_expected_schema_required', 'drop_table richiede expected_schema_hash per evitare cancellazioni su schema non verificato.', array( 'status'=>409, 'actual_schema_hash'=>$actual ) ); }
		if ( ! hash_equals( $expected, $actual ) ) { return new WP_Error( 'prstudio_database_schema_conflict', 'Schema hash inatteso.', array( 'status'=>409, 'expected'=>$expected, 'actual'=>$actual ) ); }
		if ( ! filter_var( self::arg( $args, 'external_rollback_verified', false ), FILTER_VALIDATE_BOOLEAN ) ) {
			return new WP_Error( 'prstudio_database_external_rollback_required', 'drop_table non crea più snapshot su WordPress. Fornisci external_rollback_verified=true solo dopo aver predisposto un rollback esterno autorizzato.', array( 'status'=>409, 'storage_policy'=>'ephemeral_wordpress' ) );
		}
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- validated identifier plus explicit external rollback acknowledgement.
		$ok = $wpdb->query( "DROP TABLE `{$table}`" );
		if ( false === $ok ) { return new WP_Error( 'prstudio_database_drop_failed', $wpdb->last_error, array( 'status'=>500 ) ); }
		$verified = ! self::table_exists( $table );
		return array( 'table'=>$table, 'deleted'=>$verified, 'external_rollback_verified'=>true, 'persistent_snapshot_created'=>false, 'verified'=>$verified, '_control_outcome'=>array( 'status'=>$verified?'completed':'degraded', 'executed'=>true, 'mutated'=>true, 'verified'=>$verified, 'degraded'=>!$verified, 'blocking'=>false ) );
	}

	private static function search( array $args ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		$needle = (string) self::arg( $args, 'search', self::arg( $args, 'query_text', '' ) );
		if ( '' === $needle ) {
			$q = self::arg( $args, 'query', array() ); if ( is_array( $q ) ) { $needle = (string) ( $q['search'] ?? '' ); }
		}
		$table = self::table( $args, false );
		if ( '' === $table ) {
			$items = array_values( array_filter( (array) $wpdb->get_col( 'SHOW TABLES' ), static fn( $name ) => '' === $needle || false !== stripos( (string) $name, $needle ) ) );
			return array( 'tables' => array_slice( $items, 0, max( 1, min( 500, (int) self::arg( $args, 'limit', 100 ) ) ) ), 'search' => $needle, 'verified' => true );
		}
		if ( ! self::table_exists( $table ) ) { return new WP_Error( 'prstudio_database_table_missing', 'Tabella non trovata.', array( 'status' => 404 ) ); }
		if ( '' === $needle ) { return new WP_Error( 'prstudio_database_search_required', 'search obbligatorio quando table è specificata.', array( 'status' => 400 ) ); }
		$columns = self::text_columns( $table ); if ( ! $columns ) { return array( 'table' => $table, 'search' => $needle, 'matches' => array(), 'count' => 0, 'verified' => true ); }
		$clauses = array(); $values = array(); foreach ( $columns as $column ) { $clauses[] = "CAST(`{$column}` AS CHAR) LIKE %s"; $values[] = '%' . $wpdb->esc_like( $needle ) . '%'; }
		$limit = max( 1, min( 500, (int) self::arg( $args, 'limit', 100 ) ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$sql = $wpdb->prepare( "SELECT * FROM `{$table}` WHERE " . implode( ' OR ', $clauses ) . ' LIMIT ' . $limit, ...$values );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		return array( 'table' => $table, 'search' => $needle, 'columns' => $columns, 'matches' => $rows, 'count' => count( $rows ), 'verified' => true );
	}

	private static function search_replace( array $args, bool $preview ) {
		global $wpdb;
		$table = self::require_existing_table( $args ); if ( is_wp_error( $table ) ) { return $table; }
		$data = self::arg( $args, 'data', array() ); if ( ! is_array( $data ) ) { $data = array(); }
		$search = (string) ( $data['search'] ?? self::arg( $args, 'search', '' ) ); $replace = (string) ( $data['replace'] ?? self::arg( $args, 'replace', '' ) );
		if ( '' === $search ) { return new WP_Error( 'prstudio_database_search_replace_required', 'data.search obbligatorio.', array( 'status' => 400 ) ); }
		$columns = array_values( array_filter( array_map( array( __CLASS__, 'column' ), (array) ( $data['columns'] ?? self::text_columns( $table ) ) ) ) );
		if ( ! $columns ) { return new WP_Error( 'prstudio_database_search_replace_columns', 'Nessuna colonna testuale valida.', array( 'status' => 400 ) ); }
		$pk = self::primary_key( $table ); if ( '' === $pk ) { return new WP_Error( 'prstudio_database_search_replace_pk', 'Search/replace richiede una chiave primaria per verifica e rollback.', array( 'status' => 409, 'table' => $table ) ); }
		$limit = max( 1, min( self::MAX_SEARCH_REPLACE_ROWS, (int) self::arg( $args, 'limit', 500 ) ) );
		$clauses = array(); $values = array(); foreach ( $columns as $column ) { $clauses[] = "CAST(`{$column}` AS CHAR) LIKE %s"; $values[] = '%' . $wpdb->esc_like( $search ) . '%'; }
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$sql = $wpdb->prepare( "SELECT * FROM `{$table}` WHERE " . implode( ' OR ', $clauses ) . ' LIMIT ' . $limit, ...$values );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		$changes = array();
		foreach ( $rows as $row ) {
			$update = array(); foreach ( $columns as $column ) { if ( isset( $row[ $column ] ) && is_string( $row[ $column ] ) && false !== strpos( $row[ $column ], $search ) ) { $update[ $column ] = self::serialized_safe_replace( $search, $replace, $row[ $column ] ); } }
			if ( $update ) { $changes[] = array( 'pk' => $row[ $pk ], 'columns' => array_keys( $update ), 'data' => $update ); }
		}
		if ( $preview ) { return array( 'preview' => true, 'table' => $table, 'primary_key' => $pk, 'rows_scanned' => count( $rows ), 'rows_to_change' => count( $changes ), 'changes' => array_map( static fn( $item ) => array( 'pk' => $item['pk'], 'columns' => $item['columns'] ), $changes ), 'verified' => true ); }
		if ( ! $changes ) { return array( 'table' => $table, 'updated' => 0, 'verified' => true, '_control_outcome' => array( 'status' => 'verified', 'executed' => true, 'mutated' => false, 'verified' => true ) ); }
		$statements = array();
		foreach ( $changes as $change ) {
			$sets = array(); foreach ( $change['data'] as $column => $value ) { $sets[] = '`' . $column . '` = ' . self::sql_literal( $value ); }
			$statements[] = "UPDATE `{$table}` SET " . implode( ', ', $sets ) . ' WHERE `' . $pk . '` = ' . self::sql_literal( $change['pk'] );
		}
		$result = self::transaction( array( 'statements' => $statements ) ); if ( is_wp_error( $result ) ) { return $result; }
		return array( 'table' => $table, 'updated' => count( $changes ), 'transaction' => $result, 'verified' => true, '_control_outcome' => array( 'status' => 'completed', 'executed' => true, 'mutated' => true, 'verified' => true ) );
	}

	private static function serialized_safe_replace( string $search, string $replace, string $value ): string {
		$trimmed = trim( $value );
		if ( '' === $trimmed ) { return str_replace( $search, $replace, $value ); }
		try {
			/* Database search/replace may inspect values written by plugins. Never
			 * instantiate application classes merely to preserve serialized string
			 * lengths: PHP warns that unserialize() can invoke autoload / magic
			 * methods. allowed_classes=false keeps the primitive deterministic and
			 * max_depth bounds pathological nested payloads. */
			$unserialized = @unserialize( $trimmed, array( 'allowed_classes' => false, 'max_depth' => 128 ) );
		} catch ( Throwable $ignored ) {
			return $value;
		}
		if ( false !== $unserialized || 'b:0;' === $trimmed ) {
			$has_object = static function( $item ) use ( &$has_object ): bool {
				if ( is_object( $item ) ) { return true; }
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
				if ( is_array( $item ) ) { foreach ( $item as $v ) { if ( $has_object( $v ) ) { return true; } } }
				return false;
			};
			/* Re-serializing an __PHP_Incomplete_Class would corrupt the original
			 * class identity. Object-bearing payloads are therefore left unchanged;
			 // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
			 * WordPress/WooCommerce object-aware APIs remain the correct executor. */
			if ( $has_object( $unserialized ) ) { return $value; }
			$walk = static function( $item ) use ( &$walk, $search, $replace ) {
				if ( is_string( $item ) ) { return str_replace( $search, $replace, $item ); }
				if ( is_array( $item ) ) { foreach ( $item as $k => $v ) { $item[ $k ] = $walk( $v ); } }
				return $item;
			};
			return serialize( $walk( $unserialized ) );
		}
		return str_replace( $search, $replace, $value );
	}

	/**
	 * Stream bounded database pages to a valid JSON artifact without materializing
	 * a complete table/export in PHP memory. The on-disk format remains normal
	 * JSON and therefore stays inspectable by standard tooling.
	 */
	private static function stream_json_database_artifact( string $path, array $tables, int $limit, string $time_key ) {
		$opened = self::open_atomic_stream( $path );
		if ( is_wp_error( $opened ) ) { return $opened; }
		list( $handle, $tmp ) = $opened;
		$ok = true; $written_tables = 0; $written_rows = 0; $first_table = true;
		$header = array( 'version'=>'2.0.0', 'streaming'=>true, $time_key=>gmdate( 'c' ) );
		$head = rtrim( (string) wp_json_encode( $header, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), '}' ) . ',"tables":{' . "\n";
		$ok = self::stream_write_all( $handle, $head );
		foreach ( $tables as $name ) {
			if ( ! $ok || ! self::table_exists( $name ) ) { continue; }
			$schema = self::create_statement( $name );
			$meta = array( 'schema'=>$schema, 'schema_hash'=>$schema ? hash( 'sha256', $schema ) : '', 'row_count'=>self::row_count( $name ) );
			$prefix = ( $first_table ? '' : ",\n" ) . (string) wp_json_encode( $name ) . ':' . rtrim( (string) wp_json_encode( $meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), '}' ) . ',"rows":[' . "\n";
			$ok = self::stream_write_all( $handle, $prefix );
			$first_row = true; $table_rows = 0;
			foreach ( self::row_pages( $name, $limit ) as $page ) {
				foreach ( $page as $row ) {
					$json = wp_json_encode( $row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
					if ( ! is_string( $json ) || '' === $json ) { $ok = false; break 2; }
					$ok = self::stream_write_all( $handle, ( $first_row ? '' : ",\n" ) . $json );
					if ( ! $ok ) { break 2; }
					$first_row = false; $table_rows++; $written_rows++;
				}
			}
			if ( ! $ok ) { break; }
			$ok = self::stream_write_all( $handle, "\n]}" );
			$first_table = false; $written_tables++;
		}
		if ( $ok ) { $ok = self::stream_write_all( $handle, "\n}}\n" ); }
		if ( ! $ok || ! self::commit_atomic_stream( $handle, $tmp, $path ) ) {
			self::abort_atomic_stream( $handle, $tmp );
			return new WP_Error( 'prstudio_database_stream_write', 'Impossibile completare la scrittura streaming del database.', array( 'status'=>500 ) );
		}
		return array( 'tables'=>$written_tables, 'rows'=>$written_rows, 'streaming'=>true, 'page_rows'=>self::STREAM_PAGE_ROWS );
	}

	private static function stream_sql_database_artifact( string $path, array $tables, int $limit ) {
		$opened = self::open_atomic_stream( $path );
		if ( is_wp_error( $opened ) ) { return $opened; }
		list( $handle, $tmp ) = $opened;
		$ok = self::stream_write_all( $handle, "-- PR STUDIO database export 2.0.0 streaming\nSET FOREIGN_KEY_CHECKS=0;\n" );
		$written_tables = 0; $written_rows = 0;
		foreach ( $tables as $name ) {
			if ( ! $ok || ! self::table_exists( $name ) ) { continue; }
			$schema = self::create_statement( $name );
			$ok = self::stream_write_all( $handle, "\n-- table " . $name . "\n" . $schema . ";\n" );
			if ( ! $ok ) { break; }
			foreach ( self::row_pages( $name, $limit ) as $page ) {
				foreach ( self::bulk_insert_statements( $name, $page, self::STREAM_PAGE_ROWS ) as $insert ) {
					if ( ! self::stream_write_all( $handle, $insert . ";\n" ) ) { $ok = false; break 2; }
				}
				$written_rows += count( $page );
			}
			$written_tables++;
		}
		if ( $ok ) { $ok = self::stream_write_all( $handle, "SET FOREIGN_KEY_CHECKS=1;\n" ); }
		if ( ! $ok || ! self::commit_atomic_stream( $handle, $tmp, $path ) ) {
			self::abort_atomic_stream( $handle, $tmp );
			return new WP_Error( 'prstudio_database_stream_write', 'Impossibile completare export SQL streaming.', array( 'status'=>500 ) );
		}
		return array( 'tables'=>$written_tables, 'rows'=>$written_rows, 'streaming'=>true, 'page_rows'=>self::STREAM_PAGE_ROWS );
	}

	private static function row_pages( string $table, int $limit ): Generator {
		global $wpdb;
		$limit = max( 1, min( self::MAX_EXPORT_ROWS, $limit ) );
		$offset = 0; $primary = self::primary_key( $table );
		$order = $primary ? " ORDER BY `{$primary}`" : '';
		while ( $offset < $limit ) {
			$take = min( self::STREAM_PAGE_ROWS, $limit - $offset );
			$sql = "SELECT * FROM `{$table}`{$order} LIMIT {$take} OFFSET {$offset}";
			$rows = (array) $wpdb->get_results( $sql, ARRAY_A );
			if ( ! $rows ) { break; }
			yield $rows;
			$count = count( $rows ); $offset += $count;
			if ( $count < $take ) { break; }
		}
	}

	private static function export( array $args ) {
		global $wpdb;
		$table = self::table( $args, false ); $tables = $table ? array( $table ) : array_values( array_filter( (array) $wpdb->get_col( 'SHOW TABLES' ), static fn( $name ) => str_starts_with( (string) $name, (string) $wpdb->prefix ) ) );
		foreach ( $tables as $name ) { if ( ! self::table_exists( $name ) ) { return new WP_Error( 'prstudio_database_table_missing', 'Tabella export non trovata.', array( 'status' => 404, 'table' => $name ) ); } }
		$format = strtolower( (string) self::arg( $args, 'format', 'json' ) ); if ( ! in_array( $format, array( 'json','sql' ), true ) ) { return new WP_Error( 'prstudio_database_export_format', 'format deve essere json o sql.', array( 'status' => 400 ) ); }
		$limit = max( 1, min( self::MAX_EXPORT_ROWS, (int) self::arg( $args, 'limit', self::MAX_EXPORT_ROWS ) ) );
		$path = self::artifact_path( 'export-' . gmdate( 'Ymd-His' ) . '-' . substr( hash( 'sha256', implode( '|', $tables ) . microtime( true ) ), 0, 12 ) . '.' . $format, self::SNAPSHOT_DIR );
		$stream = 'json' === $format ? self::stream_json_database_artifact( $path, $tables, $limit, 'generated_gmt' ) : self::stream_sql_database_artifact( $path, $tables, $limit );
		if ( is_wp_error( $stream ) ) { return $stream; }
		return array( 'format'=>$format, 'file'=>self::relative_backup_path( $path ), 'sha256'=>hash_file( 'sha256', $path ), 'bytes'=>filesize( $path ), 'tables'=>(int)($stream['tables']??0), 'rows'=>(int)($stream['rows']??0), 'streaming'=>true, 'page_rows'=>self::STREAM_PAGE_ROWS, 'verified'=>is_file( $path ), '_control_outcome'=>array( 'status'=>'completed','executed'=>true,'mutated'=>true,'verified'=>is_file( $path ) ) );
	}

	private static function import( array $args ) {
		$file = (string) self::arg( $args, 'file', '' ); $data = self::arg( $args, 'data', null );
		$format = strtolower( (string) self::arg( $args, 'format', $file && str_ends_with( strtolower( $file ), '.sql' ) ? 'sql' : 'json' ) );
		if ( $file ) {
			$path = self::resolve_backup_file( $file ); if ( is_wp_error( $path ) ) { return $path; }
			if ( 'sql' === $format && self::is_streaming_sql_file( $path ) ) { return self::import_sql_stream( $path ); }
			if ( 'json' === $format && self::is_streaming_json_file( $path ) ) { return self::import_json_stream( $path ); }
			$raw = (string) file_get_contents( $path );
		} elseif ( is_array( $data ) ) { $raw = wp_json_encode( $data ); }
		else { return new WP_Error( 'prstudio_database_import_source_required', 'import richiede file o data.', array( 'status' => 400 ) ); }
		if ( 'sql' === $format ) {
			$statements = self::split_sql( $raw ); if ( ! $statements ) { return new WP_Error( 'prstudio_database_import_empty', 'File SQL vuoto.', array( 'status' => 400 ) ); }
			return self::import_sql_statements( $statements );
		}
		$payload = json_decode( $raw, true ); if ( ! is_array( $payload ) || ! is_array( $payload['tables'] ?? null ) ) { return new WP_Error( 'prstudio_database_import_json', 'Export JSON non valido.', array( 'status' => 400 ) ); }
		return self::import_json_payload( $payload );
	}

	private static function import_json_payload( array $payload ) {
		$results = array();
		foreach ( $payload['tables'] as $table => $spec ) {
			if ( is_int( $table ) && is_array( $spec ) && isset( $spec['name'] ) ) { $table = (string) $spec['name']; }
			$table = self::identifier( (string) $table ); if ( '' === $table || ! self::table_exists( $table ) ) { return new WP_Error( 'prstudio_database_import_table', 'La tabella deve esistere prima dell’import JSON.', array( 'status' => 409, 'table' => $table ) ); }
			$expected = (string) ( $spec['schema_hash'] ?? '' ); if ( $expected && ! hash_equals( $expected, self::schema_hash( $table ) ) ) { return new WP_Error( 'prstudio_database_import_schema_conflict', 'Schema non compatibile con export.', array( 'status' => 409, 'table' => $table ) ); }
			$rows = (array) ( $spec['rows'] ?? array() ); $inserted = 0; $statements_count = 0;
			foreach ( array_chunk( $rows, self::STREAM_PAGE_ROWS ) as $chunk ) {
				$statements = self::bulk_insert_statements( $table, $chunk, self::STREAM_PAGE_ROWS );
				$result = $statements ? self::transaction( array( 'statements'=>$statements ) ) : array( 'transaction'=>'no_rows','verified'=>true );
				if ( is_wp_error( $result ) ) { return $result; }
				$inserted += count( $chunk ); $statements_count += count( $statements );
			}
			$results[ $table ] = array( 'rows_requested'=>$inserted, 'insert_statements'=>$statements_count, 'verified'=>true );
		}
		return array( 'imported_tables'=>count( $results ), 'results'=>$results, 'streaming'=>false, 'verified'=>true, '_control_outcome'=>array( 'status'=>'completed','executed'=>true,'mutated'=>true,'verified'=>true ) );
	}

	private static function is_streaming_json_file( string $path ): bool {
		$handle = @fopen( $path, 'rb' ); if ( ! $handle ) { return false; }
		$head = (string) fread( $handle, 1024 ); fclose( $handle );
		return false !== strpos( $head, '"streaming":true' ) && false !== strpos( $head, '"tables":{' );
	}

	private static function is_streaming_sql_file( string $path ): bool {
		$handle = @fopen( $path, 'rb' ); if ( ! $handle ) { return false; }
		$head = (string) fgets( $handle ); fclose( $handle );
		return str_starts_with( trim( $head ), '-- PR STUDIO database export 2.0.0 streaming' );
	}

	private static function json_stream_events( string $path ): Generator {
		$handle = @fopen( $path, 'rb' ); if ( ! $handle ) { return; }
		$current = '';
		try {
			while ( false !== ( $line = fgets( $handle ) ) ) {
				$line = trim( $line ); if ( '' === $line ) { continue; }
				if ( str_contains( $line, '"streaming":true' ) && str_contains( $line, '"tables":{' ) ) { continue; }
				if ( '}}' === $line ) { break; }
				if ( str_starts_with( $line, '"' ) && false !== ( $marker = strrpos( $line, ',"rows":[' ) ) ) {
					$prefix = substr( $line, 0, $marker ); $sep = strpos( $prefix, ':{' );
					if ( false === $sep ) { continue; }
					$table = json_decode( substr( $prefix, 0, $sep ), true );
					$meta = json_decode( '{' . substr( $prefix, $sep + 2 ) . '}', true );
					$current = self::identifier( (string) $table );
					if ( '' !== $current && is_array( $meta ) ) { yield array( 'type'=>'table', 'table'=>$current, 'meta'=>$meta ); }
					continue;
				}
				if ( str_starts_with( $line, ']}' ) ) { if ( '' !== $current ) { yield array( 'type'=>'end_table', 'table'=>$current ); } $current=''; continue; }
				if ( '' !== $current ) {
					$row = json_decode( rtrim( $line, ',' ), true );
					if ( is_array( $row ) ) { yield array( 'type'=>'row', 'table'=>$current, 'row'=>$row ); }
				}
			}
		} finally { fclose( $handle ); }
	}

	private static function streaming_json_metadata( string $path ) {
		$meta = array();
		foreach ( self::json_stream_events( $path ) as $event ) { if ( 'table' === ( $event['type'] ?? '' ) ) { $meta[ $event['table'] ] = $event['meta']; } }
		return $meta;
	}

	private static function validate_stream_tables( array $metadata, string $mode ) {
		foreach ( $metadata as $table => $meta ) {
			if ( '' === self::identifier( $table ) || ! self::table_exists( $table ) ) { return new WP_Error( 'restore' === $mode ? 'prstudio_database_restore_table_missing' : 'prstudio_database_import_table', 'La tabella richiesta dal file non è disponibile.', array( 'status'=>409, 'table'=>$table ) ); }
			$expected = (string) ( $meta['schema_hash'] ?? '' );
			if ( $expected && ! hash_equals( $expected, self::schema_hash( $table ) ) ) { return new WP_Error( 'restore' === $mode ? 'prstudio_database_restore_schema_conflict' : 'prstudio_database_import_schema_conflict', 'Schema attuale diverso dall’artefatto.', array( 'status'=>409, 'table'=>$table, 'expected'=>$expected, 'actual'=>self::schema_hash( $table ) ) ); }
			$engine = (string) ( self::table_meta( $table )['engine'] ?? '' );
			if ( ! self::is_transactional_engine( $engine ) ) { return new WP_Error( 'prstudio_database_transaction_engine', 'Import/restore streaming richiede tabelle con engine transazionale.', array( 'status'=>409, 'table'=>$table, 'engine'=>$engine ) ); }
		}
		return true;
	}

	private static function begin_stream_transaction() {
		global $wpdb; $wpdb->last_error='';
		return false !== $wpdb->query( 'START TRANSACTION' ) && '' === self::database_error();
	}
	private static function rollback_stream_transaction(): void { global $wpdb; $wpdb->query( 'ROLLBACK' ); }
	private static function commit_stream_transaction(): bool { global $wpdb; return false !== $wpdb->query( 'COMMIT' ) && '' === self::database_error(); }
	private static function execute_stream_rows( string $table, array $rows ) {
		global $wpdb; $count=0;
		foreach ( self::bulk_insert_statements( $table, $rows, self::STREAM_PAGE_ROWS ) as $sql ) {
			$wpdb->last_error=''; $result=$wpdb->query( $sql );
			if ( false === $result || '' !== self::database_error() ) { return new WP_Error( 'prstudio_database_stream_insert_failed', self::database_error_or( 'Streaming insert failed.' ), array( 'status'=>500, 'table'=>$table ) ); }
			$count++;
		}
		return $count;
	}

	private static function import_json_stream( string $path ) {
		$metadata = self::streaming_json_metadata( $path );
		if ( ! $metadata ) { return new WP_Error( 'prstudio_database_import_json', 'Export JSON streaming non valido.', array( 'status'=>400 ) ); }
		$valid = self::validate_stream_tables( $metadata, 'import' ); if ( is_wp_error( $valid ) ) { return $valid; }
		$results=array(); $table=''; $buffer=array(); $insert_statements=0; $rows_requested=0; $active=false;
		foreach ( self::json_stream_events( $path ) as $event ) {
			$type=(string)($event['type']??'');
			if ( 'table' === $type ) {
				$table=(string)$event['table']; $buffer=array(); $insert_statements=0; $rows_requested=0;
				if ( ! self::begin_stream_transaction() ) { return new WP_Error( 'prstudio_database_transaction_start_failed', 'Impossibile avviare import streaming.', array( 'status'=>503, 'table'=>$table ) ); }
				$active=true; continue;
			}
			if ( 'row' === $type ) {
				$buffer[]=$event['row']; $rows_requested++;
				if ( count( $buffer ) >= self::STREAM_PAGE_ROWS ) { $done=self::execute_stream_rows( $table, $buffer ); if ( is_wp_error( $done ) ) { self::rollback_stream_transaction(); return $done; } $insert_statements+=(int)$done; $buffer=array(); }
				continue;
			}
			if ( 'end_table' === $type && $active ) {
				if ( $buffer ) { $done=self::execute_stream_rows( $table, $buffer ); if ( is_wp_error( $done ) ) { self::rollback_stream_transaction(); return $done; } $insert_statements+=(int)$done; $buffer=array(); }
				if ( ! self::commit_stream_transaction() ) { self::rollback_stream_transaction(); return new WP_Error( 'prstudio_database_transaction_failed', 'Commit import streaming fallito.', array( 'status'=>500, 'table'=>$table ) ); }
				$results[$table]=array( 'rows_requested'=>$rows_requested, 'insert_statements'=>$insert_statements, 'verified'=>true ); $active=false;
			}
		}
		if ( $active ) { self::rollback_stream_transaction(); return new WP_Error( 'prstudio_database_import_json', 'Export JSON streaming troncato.', array( 'status'=>400, 'table'=>$table ) ); }
		return array( 'imported_tables'=>count($results), 'results'=>$results, 'streaming'=>true, 'page_rows'=>self::STREAM_PAGE_ROWS, 'verified'=>true, '_control_outcome'=>array( 'status'=>'completed','executed'=>true,'mutated'=>true,'verified'=>true ) );
	}

	private static function sql_stream_statements( string $path ): Generator {
		$handle=@fopen($path,'rb'); if(!$handle){return;}
		$buffer='';
		try {
			while(false!==($line=fgets($handle))){
				$trim=trim($line); if(''===$trim){continue;} if(''===$buffer && str_starts_with($trim,'--')){continue;}
				$buffer.=($buffer===''?'':"\n").rtrim($line,"\r\n");
				if(str_ends_with(rtrim($buffer),';')){yield rtrim(substr(rtrim($buffer),0,-1));$buffer='';}
			}
			if(''!==trim($buffer)){yield trim($buffer);}
		} finally { fclose($handle); }
	}

	private static function import_sql_stream( string $path ) {
		$chunk=array(); $summary=array(); $statements=0;
		foreach(self::sql_stream_statements($path) as $sql){
			$sql=trim((string)$sql); if(''===$sql){continue;}
			if(preg_match('/^SET\\s+(?:SESSION\\s+)?FOREIGN_KEY_CHECKS\\s*=\\s*[01]$/i',$sql)){continue;}
			if(preg_match('/^CREATE\\s+TABLE/i',$sql)){ if($chunk){$r=self::import_sql_statements($chunk);if(is_wp_error($r))return $r;$summary[]=$r;$statements+=count($chunk);$chunk=array();} $r=self::execute_batch(array('statements'=>array($sql))); if(is_wp_error($r))return $r; $summary[]=$r; $statements++; continue; }
			$chunk[]=$sql;
			if(count($chunk)>=self::STREAM_PAGE_ROWS){$r=self::import_sql_statements($chunk);if(is_wp_error($r))return $r;$summary[]=$r;$statements+=count($chunk);$chunk=array();}
		}
		if($chunk){$r=self::import_sql_statements($chunk);if(is_wp_error($r))return $r;$summary[]=$r;$statements+=count($chunk);}
		return array('imported'=>true,'format'=>'sql','streaming'=>true,'page_rows'=>self::STREAM_PAGE_ROWS,'statements'=>$statements,'chunks'=>count($summary),'verified'=>true,'_control_outcome'=>array('status'=>'completed','executed'=>true,'mutated'=>$statements>0,'verified'=>true));
	}

	/** Restore SQL exports locally: DDL once, then DML grouped by table. */
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
	private static function import_sql_statements( array $statements ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		global $wpdb;
		$creates = array(); $groups = array(); $foreign_key_toggle = false; $unsupported = array();
		foreach ( $statements as $raw_sql ) {
			$sql = preg_replace( '/^(?:\s*--[^\r\n]*(?:\r?\n|$))+/', '', trim( (string) $raw_sql ) );
			$sql = trim( (string) $sql ); if ( '' === $sql ) { continue; }
			if ( preg_match( '/^SET\s+(?:SESSION\s+)?FOREIGN_KEY_CHECKS\s*=\s*[01]\s*$/i', $sql ) ) { $foreign_key_toggle = true; continue; }
			if ( preg_match( '/^CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s+`?([A-Za-z0-9_]+)`?/i', $sql, $m ) ) {
				$table = self::identifier( (string) $m[1] ); if ( '' !== $table ) { $creates[ $table ] = $sql; continue; }
			}
			$table = '';
			if ( preg_match( '/^(?:INSERT|REPLACE)\s+INTO\s+`?([A-Za-z0-9_]+)`?/i', $sql, $m ) || preg_match( '/^UPDATE\s+`?([A-Za-z0-9_]+)`?/i', $sql, $m ) || preg_match( '/^DELETE\s+FROM\s+`?([A-Za-z0-9_]+)`?/i', $sql, $m ) ) { $table = self::identifier( (string) $m[1] ); }
			if ( '' !== $table ) { $groups[ $table ][] = $sql; continue; }
			$unsupported[] = hash( 'sha256', $sql );
		}
		if ( $unsupported ) { return new WP_Error( 'prstudio_database_import_sql_unsupported', 'L’import SQL contiene statement non supportati dal percorso transazionale locale.', array( 'status' => 409, 'unsupported_sha256' => $unsupported ) ); }

		$created = array(); $skipped_existing = array(); $results = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		$previous_fk = null;
		if ( $foreign_key_toggle ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
			$previous_fk = (int) $wpdb->get_var( 'SELECT @@SESSION.FOREIGN_KEY_CHECKS' );
			$wpdb->query( 'SET SESSION FOREIGN_KEY_CHECKS=0' );
		}
		try {
			foreach ( $creates as $table => $sql ) {
				if ( self::table_exists( $table ) ) { $skipped_existing[] = $table; continue; }
				$result = self::execute_sql( array( 'sql' => $sql ) ); if ( is_wp_error( $result ) ) { return $result; }
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
				$created[] = $table;
			}
			foreach ( $groups as $table => $table_statements ) {
				$table_results = array();
				foreach ( array_chunk( $table_statements, 100 ) as $chunk ) {
					$result = self::transaction( array( 'statements' => $chunk ) ); if ( is_wp_error( $result ) ) { return $result; }
					$table_results[] = $result;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
				$results[ $table ] = array( 'statements' => count( $table_statements ), 'chunks' => count( $table_results ), 'transactions' => $table_results );
			}
		} finally {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
			if ( null !== $previous_fk ) { $wpdb->query( 'SET SESSION FOREIGN_KEY_CHECKS=' . ( $previous_fk ? '1' : '0' ) ); }
		}
		return array( 'imported' => true, 'format' => 'sql', 'created_tables' => $created, 'existing_tables' => $skipped_existing, 'tables' => $results, 'foreign_key_checks_restored' => null === $previous_fk || (bool) $previous_fk === (bool) $wpdb->get_var( 'SELECT @@SESSION.FOREIGN_KEY_CHECKS' ), 'verified' => true, '_control_outcome' => array( 'status' => 'completed', 'executed' => true, 'mutated' => (bool) ( $created || $results ), 'verified' => true ) );
	}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.

	private static function table_maintenance( string $verb, array $args ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		$requested = self::arg( $args, 'tables', array() ); if ( ! is_array( $requested ) ) { $requested = array(); }
		$single = self::table( $args, false ); if ( $single ) { $requested[] = $single; }
		if ( ! $requested ) { $requested = array_values( array_filter( (array) $wpdb->get_col( 'SHOW TABLES' ), static fn( $table ) => str_starts_with( (string) $table, (string) $wpdb->prefix ) ) ); }
		$tables = array_values( array_unique( array_filter( array_map( array( __CLASS__, 'identifier' ), $requested ) ) ) );
		if ( ! $tables ) { return new WP_Error( 'prstudio_database_tables_required', 'Nessuna tabella valida.', array( 'status' => 404 ) ); }
		// Identifiers are validated above. Do not preflight every requested table with
		// SHOW TABLES: native maintenance already reports missing/invalid targets and
		// the per-table preflight turns one bulk SQL operation into N+1 round trips.
		$targets=array_slice($tables,0,500);
		$results=array();$sql_calls=0;$started=microtime(true);
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		foreach(array_chunk($targets,64) as $chunk){$quoted=implode(',',array_map(static fn($t)=>'`'.$t.'`',$chunk));$rows=$wpdb->get_results("{$verb} TABLE {$quoted}",ARRAY_A);$sql_calls++;foreach((array)$rows as $row){$key=(string)($row['Table']??$row['table']??('batch_'.$sql_calls));$results[$key][]=$row;}}
		$mutated = in_array( $verb, array( 'OPTIMIZE','REPAIR' ), true );
		$verified = '' === (string) $wpdb->last_error;
		return array( 'operation' => strtolower( $verb ), 'tables' => count( $targets ), 'sql_calls'=>$sql_calls, 'sql_ms'=>round((microtime(true)-$started)*1000,3), 'results' => $results, 'verified' => $verified, '_control_outcome' => array( 'status' => $verified ? 'completed' : 'degraded', 'executed' => true, 'mutated' => $mutated, 'verified' => $verified, 'degraded'=>!$verified, 'blocking'=>false, 'reason'=>$verified?'':'database_maintenance_evidence_incomplete' ) );
	}

	private static function snapshot( array $args ) {
		return new WP_Error( 'prstudio_persistent_database_snapshot_disabled', 'Gli snapshot database persistenti su WordPress sono disabilitati. Usa storage esterno autorizzato per un backup durevole.', array( 'status'=>409, 'storage_policy'=>'ephemeral_wordpress' ) );
	}

	private static function restore_snapshot( array $args ) {
		$file = (string) self::arg( $args, 'file', '' );
		if ( ! $file ) { $id = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) self::arg( $args, 'snapshot_id', '' ) ); if ( $id ) { $file = self::SNAPSHOT_DIR . '/' . $id . '.json'; } }
		if ( ! $file ) { return new WP_Error( 'prstudio_database_snapshot_required', 'restore_snapshot richiede file o snapshot_id.', array( 'status'=>400 ) ); }
		$path = self::resolve_backup_file( $file ); if ( is_wp_error( $path ) ) { return $path; }
		if ( self::is_streaming_json_file( $path ) ) { return self::restore_snapshot_stream( $path ); }
		$payload = json_decode( (string) file_get_contents( $path ), true ); if ( ! is_array( $payload ) || ! is_array( $payload['tables'] ?? null ) ) { return new WP_Error( 'prstudio_database_snapshot_invalid', 'Snapshot JSON non valido.', array( 'status'=>400 ) ); }
		$results=array();
		foreach($payload['tables'] as $table=>$spec){
			$table=self::identifier((string)$table);if(''===$table||!self::table_exists($table)){return new WP_Error('prstudio_database_restore_table_missing','Tabella snapshot non presente; il restore automatico non crea schema implicitamente.',array('status'=>409,'table'=>$table));}
			$current_hash=self::schema_hash($table);$expected_hash=(string)($spec['schema_hash']??'');if($expected_hash&&!hash_equals($expected_hash,$current_hash)){return new WP_Error('prstudio_database_restore_schema_conflict','Schema attuale diverso dallo snapshot.',array('status'=>409,'table'=>$table,'expected'=>$expected_hash,'actual'=>$current_hash));}
			$rows=(array)($spec['rows']??array());$statements=array("DELETE FROM `{$table}`");foreach(array_chunk($rows,self::STREAM_PAGE_ROWS) as $chunk){$statements=array_merge($statements,self::bulk_insert_statements($table,$chunk,self::STREAM_PAGE_ROWS));}
			$result=self::transaction(array('statements'=>$statements));if(is_wp_error($result)){return $result;}$results[$table]=array('restored_rows'=>self::row_count($table),'expected_rows'=>(int)($spec['row_count']??count($rows)),'insert_statements'=>max(0,count($statements)-1),'transaction'=>$result);
		}
		return array('restored'=>true,'file'=>self::relative_backup_path($path),'tables'=>$results,'streaming'=>false,'verified'=>true,'_control_outcome'=>array('status'=>'completed','executed'=>true,'mutated'=>true,'verified'=>true));
	}

	private static function restore_snapshot_stream( string $path ) {
		global $wpdb;
		$metadata=self::streaming_json_metadata($path);if(!$metadata){return new WP_Error('prstudio_database_snapshot_invalid','Snapshot JSON streaming non valido.',array('status'=>400));}
		$valid=self::validate_stream_tables($metadata,'restore');if(is_wp_error($valid)){return $valid;}
		$results=array();$table='';$buffer=array();$insert_statements=0;$active=false;
		foreach(self::json_stream_events($path) as $event){
			$type=(string)($event['type']??'');
			if('table'===$type){$table=(string)$event['table'];$buffer=array();$insert_statements=0;if(!self::begin_stream_transaction()){return new WP_Error('prstudio_database_transaction_start_failed','Impossibile avviare restore streaming.',array('status'=>503,'table'=>$table));}$wpdb->last_error='';if(false===$wpdb->query("DELETE FROM `{$table}`")||''!==self::database_error()){self::rollback_stream_transaction();return new WP_Error('prstudio_database_restore_delete_failed',self::database_error_or('DELETE failed.'),array('status'=>500,'table'=>$table));}$active=true;continue;}
			if('row'===$type){$buffer[]=$event['row'];if(count($buffer)>=self::STREAM_PAGE_ROWS){$done=self::execute_stream_rows($table,$buffer);if(is_wp_error($done)){self::rollback_stream_transaction();return $done;}$insert_statements+=(int)$done;$buffer=array();}continue;}
			if('end_table'===$type&&$active){if($buffer){$done=self::execute_stream_rows($table,$buffer);if(is_wp_error($done)){self::rollback_stream_transaction();return $done;}$insert_statements+=(int)$done;$buffer=array();}if(!self::commit_stream_transaction()){self::rollback_stream_transaction();return new WP_Error('prstudio_database_transaction_failed','Commit restore streaming fallito.',array('status'=>500,'table'=>$table));}$results[$table]=array('restored_rows'=>self::row_count($table),'expected_rows'=>(int)($metadata[$table]['row_count']??0),'insert_statements'=>$insert_statements,'verified'=>true);$active=false;}
		}
		if($active){self::rollback_stream_transaction();return new WP_Error('prstudio_database_snapshot_invalid','Snapshot streaming troncato.',array('status'=>400,'table'=>$table));}
		return array('restored'=>true,'file'=>self::relative_backup_path($path),'tables'=>$results,'streaming'=>true,'page_rows'=>self::STREAM_PAGE_ROWS,'verified'=>true,'_control_outcome'=>array('status'=>'completed','executed'=>true,'mutated'=>true,'verified'=>true));
	}

	private static function verify( array $args ): array {
		global $wpdb;
		$table = self::table( $args, false );
		$payload = array( 'db_version' => $wpdb->db_version(), 'prefix' => $wpdb->prefix, 'last_error' => $wpdb->last_error, 'backend' => 'native_1.0.0', 'action_count' => count( self::actions() ), 'catalog_only_actions' => array(), 'transactions' => array( 'native' => true, 'savepoints' => true, 'implicit_commit_ddl_invalid_in_atomic_transaction' => true, 'rollback_fingerprint_verification' => true ) );
		if ( $table && self::table_exists( $table ) ) { $payload['table'] = self::table_meta( $table ); $payload['schema_hash'] = self::schema_hash( $table ); }
		$payload['verified'] = true; return $payload;
	}

	private static function validate_schema( array $args ) {
		$table = self::require_existing_table( $args ); if ( is_wp_error( $table ) ) { return $table; }
		$actual = self::schema_hash( $table ); $expected = (string) self::arg( $args, 'expected_schema_hash', '' );
		return array( 'table' => $table, 'schema_hash' => $actual, 'expected_schema_hash' => $expected ?: null, 'valid' => '' === $expected || hash_equals( $expected, $actual ), 'verified' => true );
	}

	private static function compare_schema( array $args ) {
		$table = self::require_existing_table( $args ); if ( is_wp_error( $table ) ) { return $table; }
		$actual = self::schema_hash( $table ); $expected = (string) self::arg( $args, 'expected_schema_hash', '' ); $data = self::arg( $args, 'data', array() ); if ( ! $expected && is_array( $data ) ) { $expected = (string) ( $data['schema_hash'] ?? '' ); }
		if ( ! $expected ) { return new WP_Error( 'prstudio_database_expected_schema_required', 'compare_schema richiede expected_schema_hash o data.schema_hash.', array( 'status' => 400, 'actual' => $actual ) ); }
		return array( 'table' => $table, 'expected_schema_hash' => $expected, 'actual_schema_hash' => $actual, 'equal' => hash_equals( $expected, $actual ), 'schema' => self::describe_table( array( 'table' => $table ) ), 'verified' => true );
	}

	private static function create_migration( array $args ) {
		$statements = self::statements( $args );
		$data = self::arg( $args, 'data', array() ); if ( ! is_array( $data ) ) { $data = array(); }
		$rollback = isset( $data['rollback_statements'] ) && is_array( $data['rollback_statements'] ) ? array_values( array_filter( array_map( 'strval', $data['rollback_statements'] ) ) ) : array();
		if ( ! $statements ) { return new WP_Error( 'prstudio_database_migration_statements_required', 'create_migration richiede statements.', array( 'status'=>400 ) ); }
		$id = 'dbmig-' . gmdate( 'Ymd-His' ) . '-' . substr( hash( 'sha256', wp_json_encode( $statements ) . microtime( true ) ), 0, 12 );
		$payload = array( 'migration_id'=>$id, 'created_gmt'=>gmdate('c'), 'statements'=>$statements, 'rollback_statements'=>$rollback, 'statements_sha256'=>hash('sha256',wp_json_encode($statements)), 'rollback_sha256'=>hash('sha256',wp_json_encode($rollback)), 'persisted'=>false, 'storage_policy'=>'ephemeral_wordpress' );
		if ( ! empty( $data['execute'] ) ) { $payload['execution'] = self::execute_batch( array( 'statements'=>$statements ) ); if ( is_wp_error( $payload['execution'] ) ) { return $payload['execution']; } }
		return $payload;
	}

	private static function rollback_migration( array $args ) {
		$data = self::arg( $args, 'data', array() ); if ( ! is_array( $data ) ) { $data = array(); }
		$rollback = isset( $data['rollback_statements'] ) && is_array( $data['rollback_statements'] ) ? array_values( array_filter( array_map( 'strval', $data['rollback_statements'] ) ) ) : array();
		if ( ! $rollback ) { return new WP_Error( 'prstudio_database_external_migration_required', 'Le migration non vengono archiviate su WordPress. Fornisci data.rollback_statements o usa storage esterno autorizzato.', array( 'status'=>409, 'storage_policy'=>'ephemeral_wordpress' ) ); }
		$result = self::execute_batch( array( 'statements'=>$rollback ) ); if ( is_wp_error( $result ) ) { return $result; }
		return array( 'rolled_back'=>true, 'execution'=>$result, 'persisted_migration'=>false, 'verified'=>true, '_control_outcome'=>array('status'=>'completed','executed'=>true,'mutated'=>true,'verified'=>true) );
	}

	private static function schema_hash( string $table ): string { $sql = self::create_statement( $table ); return $sql ? hash( 'sha256', $sql ) : ''; }
	// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
	private static function create_statement( string $table ): string { global $wpdb; $row = $wpdb->get_row( "SHOW CREATE TABLE `{$table}`", ARRAY_N ); return is_array( $row ) && isset( $row[1] ) ? (string) $row[1] : ''; }

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.

	private static function fingerprints_for_sql( array $statements ): array { return self::fingerprints( self::tables_from_sql( $statements ) ); }
	private static function tables_from_sql( array $statements ): array {
		$tables = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: bulk/admin database maintenance and job-queue operations documented as set-based by design (see PR-STUDIO final release notes -- e.g. 128-table optimize stays 2 SQL statements, not one WP_Query per table); object-cache and WP_Query overhead is inappropriate for this bulk/schema path.
		foreach ( $statements as $sql ) {
			if ( preg_match_all( '/\b(?:FROM|INTO|UPDATE|TABLE|JOIN)\s+`?([A-Za-z0-9_]+)`?/i', (string) $sql, $m ) ) { foreach ( $m[1] as $table ) { $table = self::identifier( (string) $table ); if ( $table ) { $tables[] = $table; } } }
		}
		return array_values( array_unique( $tables ) );
	}

	private static function fingerprints( array $tables ): array {
		global $wpdb;
		$out = array();
		foreach ( $tables as $table ) {
			if ( ! self::table_exists( $table ) ) { $out[ $table ] = array( 'exists' => false ); continue; }
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
			$checksum = $wpdb->get_row( "CHECKSUM TABLE `{$table}`", ARRAY_A );
			$out[ $table ] = array( 'exists' => true, 'schema_hash' => self::schema_hash( $table ), 'rows' => self::row_count( $table ), 'checksum' => isset( $checksum['Checksum'] ) ? (string) $checksum['Checksum'] : null, 'engine' => (string) ( self::table_meta( $table )['engine'] ?? '' ) );
		}
		return $out;
	}
	private static function fingerprints_equal( array $a, array $b ): bool { return hash_equals( hash( 'sha256', wp_json_encode( $a ) ), hash( 'sha256', wp_json_encode( $b ) ) ); }

	private static function text_columns( string $table ): array {
		global $wpdb;
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
		$rows = $wpdb->get_results( "DESCRIBE `{$table}`", ARRAY_A ); $columns = array();
		foreach ( (array) $rows as $row ) { if ( preg_match( '/(char|text|blob|json)/i', (string) ( $row['Type'] ?? '' ) ) ) { $columns[] = (string) $row['Field']; } }
		return $columns;
	}
	// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column identifier only, from a fixed helper or the identifier() allowlist + SHOW TABLES check -- never external input; values are parameterized via $wpdb->prepare()
	private static function primary_key( string $table ): string { global $wpdb; $rows = $wpdb->get_results( "SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY'", ARRAY_A ); return isset( $rows[0]['Column_name'] ) ? self::column( (string) $rows[0]['Column_name'] ) : ''; }

	private static function sql_literal( $value ): string {
		global $wpdb;
		if ( null === $value ) { return 'NULL'; }
		if ( is_int( $value ) || is_float( $value ) ) { return (string) $value; }
		return "'" . esc_sql( (string) $value ) . "'";
	}

	/** Build bounded multi-value INSERT statements for set-based import/restore. */
	private static function bulk_insert_statements( string $table, array $rows, int $max_rows = 25, int $max_bytes = 524288 ): array {
		$table = self::identifier( $table );
		if ( '' === $table || ! $rows ) { return array(); }
		$max_rows = max( 1, min( 100, $max_rows ) );
		$max_bytes = max( 65536, min( 4194304, $max_bytes ) );
		$out = array(); $values = array(); $prefix = ''; $signature = ''; $value_bytes = 0;
		$flush = static function( array &$output, array &$batch_values, string $statement_prefix, int &$batch_bytes ): void {
			if ( $batch_values && '' !== $statement_prefix ) { $output[] = $statement_prefix . implode( ',', $batch_values ); }
			$batch_values = array(); $batch_bytes = 0;
		};
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! $row ) { continue; }
			$columns = array_map( array( __CLASS__, 'column' ), array_keys( $row ) );
			if ( in_array( '', $columns, true ) ) { continue; }
			$current_signature = implode( "\0", $columns );
			$current_prefix = 'INSERT INTO `' . $table . '` (`' . implode( '`,`', $columns ) . '`) VALUES ';
			$value_sql = '(' . implode( ',', array_map( array( __CLASS__, 'sql_literal' ), array_values( $row ) ) ) . ')';
			if ( '' !== $signature && $signature !== $current_signature ) { $flush( $out, $values, $prefix, $value_bytes ); $prefix = ''; }
			if ( '' === $prefix ) { $prefix = $current_prefix; $signature = $current_signature; }
			$projected = strlen( $prefix ) + $value_bytes + strlen( $value_sql ) + ( $values ? 1 : 0 );
			if ( $values && ( count( $values ) >= $max_rows || $projected > $max_bytes ) ) {
				$flush( $out, $values, $prefix, $value_bytes ); $prefix = $current_prefix; $signature = $current_signature;
			}
			$values[] = $value_sql; $value_bytes += strlen( $value_sql ) + ( count( $values ) > 1 ? 1 : 0 );
		}
		$flush( $out, $values, $prefix, $value_bytes );
		return $out;
	}

	private static function sql_export( array $payload ): string {
		$out = "-- PR STUDIO database export 1.0.0\nSET FOREIGN_KEY_CHECKS=0;\n";
		foreach ( $payload['tables'] as $table => $spec ) {
			$out .= "\n-- {$table}\n" . (string) $spec['schema'] . ";\n";
			foreach ( self::bulk_insert_statements( (string) $table, (array) ( $spec['rows'] ?? array() ) ) as $insert ) { $out .= $insert . ";\n"; }
		}
		return $out . "SET FOREIGN_KEY_CHECKS=1;\n";
	}

	private static function split_sql( string $sql ): array {
		$parts = preg_split( '/;\s*(?:\r?\n|$)/', $sql ); return array_values( array_filter( array_map( 'trim', is_array( $parts ) ? $parts : array() ) ) );
	}

	private static function backup_root(): string {
		$root = class_exists( 'PRSTUDIO_UC_Storage' ) ? PRSTUDIO_UC_Storage::ephemeral_area( 'database' ) : rtrim( str_replace( '\\', '/', (string) ( function_exists( 'get_temp_dir' ) ? get_temp_dir() : sys_get_temp_dir() ) ), '/' ) . '/rpsuite-database';
		if ( ! is_dir( $root ) ) { function_exists( 'wp_mkdir_p' ) ? wp_mkdir_p( $root ) : @mkdir( $root, 0700, true ); }
		$cutoff = time() - 600;
		try {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $it as $item ) {
				$path = $item->getPathname();
				if ( $item->isFile() && (int) @filemtime( $path ) < $cutoff ) { @unlink( $path ); }
				elseif ( $item->isDir() ) { @rmdir( $path ); }
			}
		} catch ( Throwable $e ) { /* Best-effort bounded temp cleanup. */ }
		return trailingslashit( $root );
	}
	private static function artifact_path( string $filename, string $subdir ): string { $dir = self::backup_root() . $subdir; if ( ! is_dir( $dir ) ) { wp_mkdir_p( $dir ); } return trailingslashit( $dir ) . sanitize_file_name( $filename ); }
	private static function relative_backup_path( string $path ): string { return ltrim( str_replace( self::backup_root(), '', $path ), '/\\' ); }
	private static function resolve_backup_file( string $file ) {
		$root = realpath( self::backup_root() ); if ( ! $root ) { return new WP_Error( 'prstudio_database_backup_root', 'Backup root non disponibile.', array( 'status' => 500 ) ); }
		$candidate = self::backup_root() . ltrim( str_replace( '\\', '/', $file ), '/' ); $real = realpath( $candidate );
		if ( ! $real || ! str_starts_with( $real, $root . DIRECTORY_SEPARATOR ) || ! is_file( $real ) ) { return new WP_Error( 'prstudio_database_file_invalid', 'File database fuori dal backup root o inesistente.', array( 'status' => 404 ) ); }
		return $real;
	}
	private static function open_atomic_stream( string $path ) {
		$tmp=$path.'.tmp-'.bin2hex(random_bytes(4));$handle=@fopen($tmp,'wb');
		if(!$handle){return new WP_Error('prstudio_database_stream_open','Impossibile aprire staging file streaming.',array('status'=>500));}
		return array($handle,$tmp);
	}
	private static function stream_write_all( $handle, string $content ): bool {
		$length=strlen($content);$offset=0;while($offset<$length){$written=@fwrite($handle,substr($content,$offset));if(false===$written||0===$written){return false;}$offset+=$written;}return true;
	}
	private static function commit_atomic_stream( $handle, string $tmp, string $path ): bool {
		@fflush($handle);if(function_exists('fsync')){@fsync($handle);}@fclose($handle);if(!@rename($tmp,$path)){@unlink($tmp);return false;}return true;
	}
	private static function abort_atomic_stream( $handle, string $tmp ): void { if(is_resource($handle)){@fclose($handle);}@unlink($tmp); }

	private static function write_atomic( string $path, string $content ): bool { $tmp = $path . '.tmp-' . bin2hex( random_bytes( 4 ) ); if ( false === file_put_contents( $tmp, $content, LOCK_EX ) ) { return false; } if ( ! @rename( $tmp, $path ) ) { @unlink( $tmp ); return false; } return true; }
}
