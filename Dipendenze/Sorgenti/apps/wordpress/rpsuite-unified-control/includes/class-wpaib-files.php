<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class WPAIB_Files {
	private const MAX_SEARCH_BYTES = 8388608;
	private const TEXT_EXTENSIONS = array( 'php','css','scss','sass','less','js','mjs','cjs','json','xml','html','htm','txt','md','yml','yaml','ini','conf','htaccess','po','pot','mo','sql','csv','ts','tsx','jsx','svg' );

	public static function backup_root(): string {
		// Legacy lookup path only. Do not create a backup tree on WordPress.
		return rtrim( PRSTUDIO_UC_Storage::root(), '/\\' ) . '/backups';
	}

	public static function ensure_backup_directory(): void {
		// Persistent backup creation is disabled by the RpSuite 2.0.0 storage policy.
	}

	private static function settings(): array { return WPAIB_Auth::settings(); }

	private static function is_absolute_path( string $path ): bool {
		$path = str_replace( '\\', '/', $path );
		return str_starts_with( $path, '/' ) || str_starts_with( $path, '//' ) || (bool) preg_match( '/^[A-Za-z]:\//', $path );
	}

	private static function relative( string $path ): string {
		$path = wp_normalize_path( trim( $path ) );
		if ( str_contains( $path, "\0" ) ) { throw new InvalidArgumentException( 'Percorso non valido.' ); }
		return $path;
	}

	/** Reject implicit traversal through symlink directories for relative paths.
	 *  ABSPATH itself may legitimately be a deployment symlink, so only
	 *  components requested below/around that base are inspected. The leaf is
	 *  handled by each operation (stat/delete may safely act on a link itself).
	 */
	private static function relative_parent_symlink( string $base, string $relative ): ?string {
		$parts = preg_split( '#/+#', str_replace( '\\', '/', $relative ) ) ?: array();
		if ( count( $parts ) <= 1 ) { return null; }
		$current = $base;
		array_pop( $parts );
		foreach ( $parts as $part ) {
			if ( '' === $part || '.' === $part ) { continue; }
			$current = '..' === $part ? dirname( $current ) : wp_normalize_path( $current . '/' . $part );
			if ( is_link( $current ) ) { return $current; }
		}
		return null;
	}

	private static function display_path( string $absolute ): string {
		$absolute = wp_normalize_path( $absolute );
		$base = untrailingslashit( wp_normalize_path( ABSPATH ) );
		if ( $absolute === $base ) { return ''; }
		if ( str_starts_with( $absolute, $base . '/' ) ) { return substr( $absolute, strlen( $base ) + 1 ); }
		return $absolute;
	}

	private static function absolute( string $path, bool $must_exist = true ) {
		try { $input = self::relative( $path ); }
		catch ( Throwable $e ) { return new WP_Error( 'wpaib_path_invalid', $e->getMessage(), array( 'status' => 400 ) ); }

		$base = untrailingslashit( wp_normalize_path( ABSPATH ) );
		$base_name = basename( $base );
		$relative_check = null;
		if ( '' === $input ) {
			$full = $base;
			$relative_check = '';
		} elseif ( self::is_absolute_path( $input ) ) {
			// Absolute paths are explicit caller authority. Their leaf semantics are
			// still checked by the requested operation, but ABSPATH confinement does
			// not apply to the native authenticated WordPress filesystem surface.
			$full = wp_normalize_path( $input );
		} elseif ( 'public_html' === $input && 'public_html' === $base_name ) {
			$full = $base;
			$relative_check = '';
		} elseif ( str_starts_with( $input, 'public_html/' ) && 'public_html' === $base_name ) {
			$relative_check = substr( $input, strlen( 'public_html/' ) );
			$full = wp_normalize_path( $base . '/' . $relative_check );
		} else {
			$relative_check = $input;
			$full = wp_normalize_path( $base . '/' . $input );
		}
		if ( null !== $relative_check ) {
			$link = self::relative_parent_symlink( $base, $relative_check );
			if ( null !== $link ) {
				return new WP_Error( 'wpaib_symlink_traversal_refused', 'Attraversamento implicito di symlink rifiutato: indicare il target reale esplicitamente.', array( 'status' => 409, 'path' => $input, 'symlink' => self::display_path( $link ) ) );
			}
		}

		if ( $must_exist && ! file_exists( $full ) && ! is_link( $full ) ) {
			return new WP_Error( 'wpaib_file_missing', 'File o cartella non trovato.', array( 'status' => 404, 'path' => $input, 'resolved_path' => $full ) );
		}
		return array( 'relative' => self::display_path( $full ), 'absolute' => $full, 'requested' => $input );
	}

	/* User-authorized filesystem operations are not filtered by a hidden path blacklist. */
	private static function sensitive_path( string $relative ): bool { return false; }
	private static function writable_path( string $relative ): bool { return true; }

	/**
	 * Structural invariant: the WordPress document root itself (normally
	 * public_html) and every ancestor that contains it may never be removed by
	 * RpSuite. Descendants remain fully writable/deletable.
	 *
	 * This guard is intentionally enforced at the lowest filesystem boundary,
	 * after path resolution, so a compiler/router mistake or an empty path can
	 * never turn into recursive deletion of ABSPATH.
	 */
	private static function destructive_target_protects_wordpress_root( string $absolute ): bool {
		$norm = static function ( string $value ): string {
			$value = untrailingslashit( wp_normalize_path( $value ) );
			return '\\' === DIRECTORY_SEPARATOR ? strtolower( $value ) : $value;
		};
		$target_lex = $norm( $absolute );
		$root_lex   = $norm( ABSPATH );
		if ( '' === $target_lex || '' === $root_lex ) { return true; }
		if ( $target_lex === $root_lex || str_starts_with( $root_lex, $target_lex . '/' ) ) { return true; }

		// Collapse dot-segments/symlinks for existing paths as a second,
		// independent comparison. This catches '.', '..', public_html aliases and
		// absolute parent paths even when lexical normalization alone cannot.
		$target_real = realpath( $absolute );
		$root_real   = realpath( ABSPATH );
		if ( false !== $target_real && false !== $root_real ) {
			$target_real = $norm( $target_real );
			$root_real   = $norm( $root_real );
			if ( $target_real === $root_real || str_starts_with( $root_real, $target_real . '/' ) ) { return true; }
		}
		return false;
	}

	private static function destructive_target_guard( string $absolute, string $display_path = '' ) {
		if ( ! self::destructive_target_protects_wordpress_root( $absolute ) ) { return null; }
		return new WP_Error(
			'wpaib_wordpress_root_protected',
			'Operazione distruttiva rifiutata: la directory root WordPress/public_html e i suoi genitori strutturali non possono essere eliminati, rinominati o rimossi. I contenuti interni restano modificabili ed eliminabili.',
			array( 'status' => 403, 'path' => $display_path, 'protected_root' => self::display_path( wp_normalize_path( ABSPATH ) ) )
		);
	}

	/** Public authority-boundary check for executors that can remove a path by
	 * rename/move/replace rather than by the files-manage delete primitive. */
	public static function guard_destructive_target( string $absolute, string $display_path = '' ) {
		return self::destructive_target_guard( $absolute, $display_path );
	}

	private static function redact( string $content ): string {
		$patterns = array(
			'/(define\s*\(\s*[\'\"](?:DB_PASSWORD|AUTH_KEY|SECURE_AUTH_KEY|LOGGED_IN_KEY|NONCE_KEY|AUTH_SALT|SECURE_AUTH_SALT|LOGGED_IN_SALT|NONCE_SALT)[\'\"]\s*,\s*)[\'\"][^\'\"]*[\'\"](\s*\))/i' => '$1\'[REDACTED]\'$2',
			'/((?:password|passwd|secret|token|api[_-]?key|client[_-]?secret)\s*[=:]\s*)[^\s\r\n,;]+/i' => '$1[REDACTED]',
			'/\b(?:sk|pk|wpaib_(?:at|rt|pk|ac))_[A-Za-z0-9._-]{16,}\b/' => '[REDACTED]',
		);

		return (string) preg_replace(
			array_keys( $patterns ),
			array_values( $patterns ),
			$content
		);
	}

	public static function manifest(
		string $path = '',
		int $cursor = 0,
		int $limit = 300,
		bool $hashes = false
	) {
		$resolved = self::absolute( $path, true );

		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		if ( ! is_dir( $resolved['absolute'] ) ) {
			return new WP_Error(
				'wpaib_not_directory',
				'Il percorso non è una cartella.',
				array( 'status' => 400 )
			);
		}
		if ( is_link( $resolved['absolute'] ) ) {
			return new WP_Error( 'wpaib_symlink_recursive_refused', 'Le operazioni ricorsive non dereferenziano directory symlink: indicare il target esplicitamente.', array( 'status' => 400, 'path' => $resolved['relative'] ) );
		}

		$limit  = max( 1, min( 1000, $limit ) );
		$cursor = max( 0, $cursor );
		$items  = array();

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator(
				$resolved['absolute'],
				FilesystemIterator::SKIP_DOTS
			),
			RecursiveIteratorIterator::SELF_FIRST
		);

		$index = 0;
		$next  = null;

		foreach ( $iterator as $file ) {
			if ( $index++ < $cursor ) { continue; }

			if ( count( $items ) >= $limit ) {
				$next = $index - 1;
				break;
			}

			$abs = wp_normalize_path( $file->getPathname() );
			$rel = self::display_path( $abs );

			if ( self::sensitive_path( $rel ) ) { continue; }

			$item = array(
				'path'      => $rel,
				'type'      => $file->isLink() ? 'symlink' : ( $file->isDir() ? 'directory' : 'file' ),
				'size'      => ( $file->isFile() && ! $file->isLink() ) ? $file->getSize() : null,
				'modified'  => gmdate( DATE_ATOM, $file->getMTime() ),
				'readable'  => $file->isReadable(),
				'writable'  => $file->isWritable(),
				'sensitive' => false,
			);

			if (
				$hashes
				&& $file->isFile()
				&& ! $file->isLink()
				&& $file->getSize() <= 32 * 1024 * 1024
			) {
				$item['sha256'] = hash_file( 'sha256', $abs );
			}

			$items[] = $item;
		}

		return array(
			'root'        => $resolved['relative'],
			'cursor'      => $cursor,
			'next_cursor' => $next,
			'truncated'   => null !== $next,
			'entries'     => $items,
		);
	}

	public static function list_directory( string $path = '' ) {
		$resolved = self::absolute( $path, true );

		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		if ( ! is_dir( $resolved['absolute'] ) ) {
			return new WP_Error(
				'wpaib_not_directory',
				'Il percorso non è una cartella.',
				array( 'status' => 400 )
			);
		}

		$items = array();

		foreach ( new DirectoryIterator( $resolved['absolute'] ) as $file ) {
			if ( $file->isDot() ) { continue; }

			$rel = self::display_path( wp_normalize_path( $file->getPathname() ) );

			if ( self::sensitive_path( $rel ) ) { continue; }

			$items[] = array(
				'name'     => $file->getFilename(),
				'path'     => $rel,
				'type'     => $file->isLink() ? 'symlink' : ( $file->isDir() ? 'directory' : 'file' ),
				'size'     => ( $file->isFile() && ! $file->isLink() ) ? $file->getSize() : null,
				'modified' => gmdate( DATE_ATOM, $file->getMTime() ),
			);
		}

		usort(
			$items,
			static function ( $a, $b ) {
				return $a['type'] === $b['type']
					? strcasecmp( $a['name'], $b['name'] )
					: ( 'directory' === $a['type'] ? -1 : 1 );
			}
		);

		return array(
			'path'  => $resolved['relative'],
			'items' => $items,
			'count' => count( $items ),
		);
	}

	public static function read_file(
		string $path,
		int $offset = 0,
		?int $length = null
	) {
		$resolved = self::absolute( $path, true );

		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		if ( is_link( $resolved['absolute'] ) ) { return new WP_Error( 'wpaib_symlink_read_refused', 'Lettura tramite symlink rifiutata: indicare il target reale esplicitamente.', array( 'status' => 409, 'path' => $resolved['relative'] ) ); }

		if (
			! is_file( $resolved['absolute'] )
			|| ! is_readable( $resolved['absolute'] )
		) {
			return new WP_Error(
				'wpaib_file_unreadable',
				'File non leggibile.',
				array( 'status' => 403 )
			);
		}


		clearstatcache( true, $resolved['absolute'] );
		$before_stat = @stat( $resolved['absolute'] );
		$before_hash = @hash_file( 'sha256', $resolved['absolute'] );
		$size = is_array( $before_stat ) ? (int) $before_stat['size'] : (int) filesize( $resolved['absolute'] );
		$requested_offset = max( 0, $offset );
		$offset = min( $requested_offset, $size );
		$remaining = max( 0, $size - $offset );
		$max_page = 98304; // 96 KiB raw keeps the final MCP JSON below its budget.
		$length = null === $length ? min( 65536, $remaining ) : min( $max_page, max( 1, $length ), $remaining );

		$raw = '';
		if ( $length > 0 ) {
			$handle = fopen( $resolved['absolute'], 'rb' );
			if ( ! $handle ) {
				return new WP_Error( 'wpaib_read_failed', 'Impossibile aprire il file.', array( 'status' => 500 ) );
			}
			if ( 0 !== fseek( $handle, $offset ) ) { fclose( $handle ); return new WP_Error( 'wpaib_read_failed', 'Offset non leggibile.', array( 'status' => 500 ) ); }
			$raw = (string) fread( $handle, $length );
			fclose( $handle );
		}

		$is_utf8 = '' === $raw || ( function_exists( 'mb_check_encoding' ) ? mb_check_encoding( $raw, 'UTF-8' ) : (bool) preg_match( '//u', $raw ) );
		$content = $is_utf8 ? $raw : base64_encode( $raw );
		$bytes = strlen( $raw );
		$next_offset = $offset + $bytes;
		$full_hash = @hash_file( 'sha256', $resolved['absolute'] );
		clearstatcache( true, $resolved['absolute'] );
		$after_stat = @stat( $resolved['absolute'] );
		$consistent = is_string( $before_hash ) && is_string( $full_hash ) && hash_equals( $before_hash, $full_hash )
			&& is_array( $before_stat ) && is_array( $after_stat )
			&& (int) $before_stat['size'] === (int) $after_stat['size']
			&& (int) $before_stat['mtime'] === (int) $after_stat['mtime']
			&& (int) $before_stat['ctime'] === (int) $after_stat['ctime']
			&& (int) $before_stat['ino'] === (int) $after_stat['ino'];
		$complete = $next_offset >= $size && $consistent;

		return array(
			'path'             => $resolved['relative'],
			'size'             => $size,
			'requested_offset' => $requested_offset,
			'offset'           => $offset,
			'bytes'            => $bytes,
			'next_offset'      => $next_offset,
			'complete'         => $complete,
			'eof'              => $complete,
			'consistent'       => $consistent,
			'file_changed_during_read' => ! $consistent,
			'retry_offset'     => $consistent ? $next_offset : 0,
			'size_after'       => is_array( $after_stat ) ? (int) $after_stat['size'] : null,
			'sha256'           => is_string( $full_hash ) ? $full_hash : '',
			'page_sha256'      => hash( 'sha256', $raw ),
			'delivered_sha256' => hash( 'sha256', $content ),
			'delivered_sha256_scope' => 'encoded_content',
			'modified'         => gmdate( DATE_ATOM, is_array( $before_stat ) ? (int) $before_stat['mtime'] : time() ),
			'encoding'         => $is_utf8 ? 'utf-8' : 'base64',
			'redacted'         => $is_utf8 && $content !== $raw,
			'content'          => $content,
		);
	}

	public static function stat_path( string $path ) {
		$resolved = self::absolute( $path, true );
		if ( is_wp_error( $resolved ) ) { return $resolved; }
		$abs = $resolved['absolute']; clearstatcache( true, $abs );
		$st = @lstat( $abs );
		if ( ! is_array( $st ) ) { return new WP_Error( 'wpaib_stat_failed', 'Impossibile leggere i metadati del percorso.', array( 'status' => 500 ) ); }
		$is_link = is_link( $abs );
		$type = $is_link ? 'symlink' : ( is_dir( $abs ) ? 'directory' : ( is_file( $abs ) ? 'file' : 'other' ) );
		return array(
			'path' => $resolved['relative'], 'type' => $type, 'is_link' => $is_link,
			'link_target' => $is_link ? @readlink( $abs ) : null, 'size' => (int) $st['size'],
			'mode' => substr( sprintf( '%o', (int) $st['mode'] ), -4 ), 'mtime' => (int) $st['mtime'],
			'modified' => gmdate( DATE_ATOM, (int) $st['mtime'] ), 'readable' => is_readable( $abs ), 'writable' => is_writable( $abs ),
		);
	}

	public static function hash_path( string $path ) {
		$resolved = self::absolute( $path, true );
		if ( is_wp_error( $resolved ) ) { return $resolved; }
		if ( is_link( $resolved['absolute'] ) ) { return new WP_Error( 'wpaib_symlink_hash_refused', 'Hash tramite symlink rifiutato: indicare il target reale esplicitamente.', array( 'status' => 409, 'path' => $resolved['relative'] ) ); }
		$abs = $resolved['absolute'];
		if ( is_dir( $abs ) && ! is_link( $abs ) ) { return new WP_Error( 'wpaib_hash_directory_requires_tree', 'Per una directory usare hash_tree.', array( 'status' => 400 ) ); }
		if ( ! is_file( $abs ) ) { return new WP_Error( 'wpaib_hash_path_invalid', 'Il percorso non è un file leggibile.', array( 'status' => 400 ) ); }
		$hash = @hash_file( 'sha256', $abs );
		if ( ! is_string( $hash ) || '' === $hash ) { return new WP_Error( 'wpaib_hash_failed', 'Calcolo SHA-256 non riuscito.', array( 'status' => 500 ) ); }
		return array( 'path' => $resolved['relative'], 'sha256' => $hash, 'bytes' => (int) filesize( $abs ), 'is_link' => is_link( $abs ), 'link_target' => is_link( $abs ) ? @readlink( $abs ) : null );
	}

	public static function search(
		string $query,
		string $path = '',
		array $extensions = array(),
		int $cursor = 0,
		int $max_results = 100
	) {
		$query = trim( $query );

		if ( '' === $query ) {
			return new WP_Error(
				'wpaib_search_empty',
				'Testo da cercare obbligatorio.',
				array( 'status' => 400 )
			);
		}

		$resolved = self::absolute( $path, true );

		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		$extensions = array_values(
			array_filter(
				array_map( 'sanitize_key', $extensions )
			)
		);

		$cursor      = max( 0, $cursor );
		$max_results = max( 1, min( 300, $max_results ) );
		$matches     = array();
		$file_index  = 0;
		$next        = null;

		if ( is_dir( $resolved['absolute'] ) && is_link( $resolved['absolute'] ) ) {
			return new WP_Error( 'wpaib_symlink_recursive_refused', 'La ricerca ricorsiva non dereferenzia directory symlink: indicare il target esplicitamente.', array( 'status' => 400, 'path' => $resolved['relative'] ) );
		}

		$iterator = is_dir( $resolved['absolute'] )
			? new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator(
					$resolved['absolute'],
					FilesystemIterator::SKIP_DOTS
				)
			)
			: array( new SplFileInfo( $resolved['absolute'] ) );

		foreach ( $iterator as $file ) {
			if (
				! $file->isFile()
				|| $file->isLink()
				|| $file_index++ < $cursor
			) {
				continue;
			}

			$ext = strtolower(
				pathinfo( $file->getFilename(), PATHINFO_EXTENSION )
			);

			if ( $extensions && ! in_array( $ext, $extensions, true ) ) {
				continue;
			}

			if (
				! $extensions
				&& ! in_array( $ext, self::TEXT_EXTENSIONS, true )
			) {
				continue;
			}

			if ( $file->getSize() > self::MAX_SEARCH_BYTES ) {
				continue;
			}

			$rel = self::display_path( wp_normalize_path( $file->getPathname() ) );

			if ( self::sensitive_path( $rel ) ) { continue; }

			$handle = @fopen( $file->getPathname(), 'rb' );

			if ( ! $handle ) { continue; }

			$line = 0;

			while ( false !== ( $text = fgets( $handle ) ) ) {
				++$line;

				if ( false === stripos( $text, $query ) ) {
					continue;
				}

				$matches[] = array(
					'path'    => $rel,
					'line'    => $line,
					'excerpt' => trim(
						function_exists( 'mb_substr' )
							? mb_substr( $text, 0, 500 )
							: substr( $text, 0, 500 )
					),
				);

				if ( count( $matches ) >= $max_results ) {
					$next = $file_index - 1;
					break 2;
				}
			}

			fclose( $handle );
		}

		return array(
			'query'       => $query,
			'matches'     => $matches,
			'next_cursor' => $next,
		);
	}

	private static function create_backup(
		string $relative,
		string $absolute
	): array {
		/* RpSuite 2.0.0 ephemeral policy: one rollback container exists only while the active work is unverified. No final archive is retained on WordPress. */
		if ( class_exists( 'PRSTUDIO_UC_Work_Session' ) ) {
			return PRSTUDIO_UC_Work_Session::capture_original( $relative, $absolute );
		}
		return array(
			'ok' => false,
			'error' => 'work_session_required_for_prechange',
			'path' => $relative,
		);
	}

	public static function write_file(
		string $path,
		string $content_b64,
		?string $expected_sha256 = null
	) {
		$content = base64_decode( $content_b64, true );
		if ( false === $content ) {
			return new WP_Error( 'wpaib_base64_invalid', 'Contenuto Base64 non valido.', array( 'status' => 400 ) );
		}
		return self::write_raw( $path, $content, $expected_sha256 );
	}

	/** Internal binary-native path. Avoid Base64 when bytes are already resident. */
	public static function write_raw( string $path, string $content, ?string $expected_sha256 = null ) {
		$settings = self::settings();
		$resolved = self::absolute( $path, false );
		if ( is_wp_error( $resolved ) ) { return $resolved; }
		if ( is_link( $resolved['absolute'] ) ) { return new WP_Error( 'wpaib_symlink_write_refused', 'Scrittura su symlink rifiutata: indicare il target esplicitamente.', array( 'status' => 409, 'path' => $resolved['relative'] ) ); }

		$max = max(
			1024,
			min(
				32 * 1024 * 1024,
				(int) ( $settings['max_file_bytes'] ?? 8388608 )
			)
		);

		if ( strlen( $content ) > $max ) {
			return new WP_Error(
				'wpaib_file_too_large',
				'Il file supera il limite configurato.',
				array( 'status' => 413 )
			);
		}

		$exists       = file_exists( $resolved['absolute'] );
		$before_hash  = $exists
			? hash_file( 'sha256', $resolved['absolute'] )
			: null;
		$desired_hash = hash( 'sha256', $content );
		$before_perms = $exists
			? ( fileperms( $resolved['absolute'] ) & 0777 )
			: 0644;

		// If the caller supplies a precondition, enforce it. When omitted, bind
		// atomically to the current server-side hash inside this same mutation.
		// This removes the model-side read -> hash -> write prerequisite without
		// weakening explicit optimistic-concurrency requests.
		if (
			$exists
			&& null !== $expected_sha256
			&& '' !== trim( (string) $expected_sha256 )
			&& ! hash_equals(
				(string) $before_hash,
				(string) $expected_sha256
			)
		) {
			// A queued/idempotent replay may arrive after the first write already
			// committed. If the current bytes equal the requested bytes, the
			// requested effect is already verified and replaying or failing with a
			// stale precondition would both be wrong.
			if ( is_string( $before_hash ) && hash_equals( $before_hash, $desired_hash ) ) {
				return array(
					'path' => $resolved['relative'], 'created' => false,
					'before_sha256' => $before_hash, 'after_sha256' => $before_hash,
					'bytes' => strlen( $content ), 'unchanged' => true, 'idempotent_replay' => true,
					'requested_effect_verified' => true,
					'_control_outcome' => array( 'status'=>'completed', 'executed'=>true, 'mutated'=>false, 'verified'=>true, 'reason'=>'requested_bytes_already_present' ),
				);
			}
			return new WP_Error(
				'wpaib_file_conflict',
				'Il file è cambiato.',
				array(
					'status' => 409, 'current_sha256' => $before_hash, 'desired_sha256' => $desired_hash,
					'executed' => false, 'mutated' => false,
				)
			);
		}

		$backup = self::create_backup(
			$resolved['relative'],
			$resolved['absolute']
		);
		if ( empty( $backup['ok'] ) && isset( $backup['error'] ) ) {
			return new WP_Error( 'prstudio_prechange_capture_failed', 'Impossibile acquisire il rollback temporaneo prima della modifica.', array( 'status'=>507, 'details'=>$backup ) );
		}

		$dir = dirname( $resolved['absolute'] );

		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new WP_Error(
				'wpaib_directory_create_failed',
				'Impossibile creare la cartella.',
				array( 'status' => 500 )
			);
		}

		/*
		 * wp_tempnam() non è caricato automaticamente nelle richieste
		 * REST/MCP. La funzione è definita in wp-admin/includes/file.php.
		 */
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$tmp = wp_tempnam(
			basename( $resolved['absolute'] ),
			$dir
		);

		if ( ! $tmp ) {
			return new WP_Error(
				'wpaib_write_failed',
				'Scrittura temporanea non riuscita.',
				array( 'status' => 500 )
			);
		}

		if ( strlen( $content ) !== file_put_contents( $tmp, $content, LOCK_EX ) || $desired_hash !== hash_file( 'sha256', $tmp ) ) {
			// wp_tempnam() has already created the file. Never leave a failed
			// staging attempt behind in the destination directory.
			@unlink( $tmp );
			return new WP_Error(
				'wpaib_write_failed',
				'Scrittura temporanea non riuscita.',
				array( 'status' => 500 )
			);
		}

		if ( ! @rename( $tmp, $resolved['absolute'] ) ) {
			@unlink( $tmp );

			return new WP_Error(
				'wpaib_atomic_replace_failed',
				'Sostituzione atomica non riuscita.',
				array( 'status' => 500 )
			);
		}

		@chmod( $resolved['absolute'], $before_perms );

		clearstatcache( true, $resolved['absolute'] );
		$after_hash = @hash_file( 'sha256', $resolved['absolute'] );
		$verified = is_string( $after_hash ) && hash_equals( $desired_hash, $after_hash );

		WPAIB_Audit::log(
			'file.write',
			$verified ? 'success' : 'unverified',
			$resolved['relative'],
			array(
				'before_sha256' => $before_hash,
				'after_sha256'  => $after_hash,
				'backup_id'     => $backup['backup_id'],
				'bytes'         => strlen( $content ),
			)
		);

		PRSTUDIO_Report::record_change(
			'Filesystem',
			$resolved['relative'],
			array( 'sha256' => $before_hash ),
			array( 'sha256' => $after_hash ),
			array( 'backup_id' => $backup['backup_id'] )
		);
		if ( class_exists( 'PRSTUDIO_UC_Work_Session' ) ) {
			PRSTUDIO_UC_Work_Session::record_change( 'file_write', $resolved['relative'], array( 'before_sha256'=>$before_hash, 'after_sha256'=>$after_hash, 'bytes'=>strlen($content) ) );
		}

		return array(
			'path'          => $resolved['relative'],
			'created'       => ! $exists,
			'before_sha256' => $before_hash,
			'after_sha256'  => $after_hash,
			'backup_id'     => $backup['backup_id'],
			'bytes'         => strlen( $content ),
			'desired_sha256' => $desired_hash,
			'verified' => $verified,
			'requested_effect_verified' => $verified,
			'verification_scope' => 'filesystem_bytes_only',
			'do_not_repeat_mutation' => ! $verified,
			'readback_required_before_retry' => ! $verified,
			'_control_outcome' => array( 'status'=>$verified?'completed':'execution_result_unverified', 'executed'=>true, 'mutated'=>true, 'verified'=>$verified, 'reason'=>$verified?'filesystem_sha256_match':'filesystem_sha256_unverified' ),
		);
	}

	/** Bounded literal frontend patch, using the same path and write authority as files-manage. */
	public static function patch_frontend( string $path, string $search, string $replacement, string $expected_sha256 = '', bool $allow_multiple = false, ?int $expected_replacements = null ) {
		$resolved = self::absolute( $path, true );
		if ( is_wp_error( $resolved ) ) { return $resolved; }
		$absolute = $resolved['absolute'];
		if ( is_link( $absolute ) || ! is_file( $absolute ) || ! is_readable( $absolute ) ) {
			return new WP_Error( 'prstudio_frontend_patch_path_invalid', 'Patch requires a readable regular file, not a symlink.', array( 'status'=>403 ) );
		}
		if ( '' === $search ) { return new WP_Error( 'prstudio_frontend_patch_args_required', 'path e search obbligatori.', array( 'status'=>400 ) ); }
		$limit = self::MAX_SEARCH_BYTES;
		clearstatcache( true, $absolute );
		$handle = @fopen( $absolute, 'rb' );
		if ( ! $handle ) { return new WP_Error( 'prstudio_frontend_patch_read_failed', 'File non leggibile.', array( 'status'=>403 ) ); }
		try {
			$before = fstat( $handle );
			if ( ! is_array( $before ) || $before['size'] > $limit ) {
				return new WP_Error( 'prstudio_frontend_patch_read_failed', 'File troppo grande.', array( 'status'=>413 ) );
			}
			$text = stream_get_contents( $handle, $limit + 1 );
			$after = fstat( $handle );
		} finally { fclose( $handle ); }
		if ( ! is_string( $text ) || strlen( $text ) > $limit || ! is_array( $after ) || strlen( $text ) !== (int)$before['size'] || $before['size'] !== $after['size'] || $before['mtime'] !== $after['mtime'] || $before['ctime'] !== $after['ctime'] ) {
			return new WP_Error( 'wpaib_file_conflict', 'File changed during the bounded patch read.', array( 'status'=>409 ) );
		}
		$hash = hash( 'sha256', $text );
		clearstatcache( true, $absolute );
		$current = hash_file( 'sha256', $absolute );
		if ( ! is_string( $current ) || ! hash_equals( $hash, $current ) || ( '' !== $expected_sha256 && ! hash_equals( $hash, strtolower( $expected_sha256 ) ) ) ) {
			return new WP_Error( 'wpaib_file_conflict', 'File changed since the requested baseline.', array( 'status'=>409, 'current_sha256'=>$current, 'executed'=>false, 'mutated'=>false ) );
		}
		$count = substr_count( $text, $search );
		if ( $count < 1 || ( ! $allow_multiple && null === $expected_replacements && 1 !== $count ) || ( null !== $expected_replacements && $expected_replacements !== $count ) ) {
			return new WP_Error( 'prstudio_frontend_patch_match_count', 'Il testo da sostituire deve avere corrispondenza deterministica.', array( 'status'=>409, 'matches'=>$count ) );
		}
		if ( strlen( $text ) + $count * ( strlen( $replacement ) - strlen( $search ) ) > $limit ) {
			return new WP_Error( 'prstudio_frontend_patch_too_large', 'Patched file exceeds the bounded size.', array( 'status'=>413 ) );
		}
		$next = str_replace( $search, $replacement, $text );
		$is_php = (bool) preg_match( '/\.(?:php[0-9]*|phtml|inc)$/i', $resolved['relative'] );
		if ( $is_php ) {
			try { token_get_all( $next, TOKEN_PARSE ); }
			catch ( ParseError $error ) { return new WP_Error( 'wpaib_patch_php_invalid', 'Patched PHP does not parse.', array( 'status'=>400, 'validator'=>'token_parse', 'executed'=>false, 'mutated'=>false ) ); }
		}
		if ( $text === $next ) {
			return array( 'path'=>$resolved['relative'], 'replacements'=>$count, 'sha256'=>$hash, 'verified'=>true, 'unchanged'=>true, 'php_syntax_checked'=>$is_php );
		}
		$write = self::write_raw( $resolved['relative'], $next, $hash );
		if ( is_wp_error( $write ) ) { return $write; }
		clearstatcache( true, $absolute );
		$actual = hash_file( 'sha256', $absolute );
		$verified = is_string( $actual ) && hash_equals( hash( 'sha256', $next ), $actual );
		$opcache_active = $is_php && function_exists( 'opcache_get_status' ) && is_array( opcache_get_status( false ) );
		$invalidated = $opcache_active && function_exists( 'opcache_invalidate' ) ? opcache_invalidate( $absolute, true ) : null;
		return array( 'path'=>$resolved['relative'], 'replacements'=>$count, 'sha256'=>$actual, 'verified'=>$verified, 'unchanged'=>false,
			'php_syntax_checked'=>$is_php, 'opcache_active'=>$opcache_active, 'opcache_invalidated'=>$invalidated,
			'public_render_verified'=>false, 'public_readback_required'=>true );
	}

	public static function patch_exact(
		string $path,
		string $expected_sha256,
		string $search,
		string $replacement,
		int $expected_replacements = 1,
		string $search_sha256 = '',
		array $health_checks = array()
	) {
		$resolved = self::absolute( $path, true );
		if ( is_wp_error( $resolved ) ) { return $resolved; }
		if ( is_link( $resolved['absolute'] ) ) { return new WP_Error( 'wpaib_symlink_patch_refused', 'Patch tramite symlink rifiutata: indicare il target reale esplicitamente.', array( 'status' => 409, 'path' => $resolved['relative'] ) ); }
		if ( ! is_file( $resolved['absolute'] ) || ! is_readable( $resolved['absolute'] ) ) {
			return new WP_Error( 'wpaib_patch_path_invalid', 'File non leggibile.', array( 'status' => 403 ) );
		}
		$current_hash = hash_file( 'sha256', $resolved['absolute'] );
		if ( '' !== trim( $expected_sha256 ) && ! hash_equals( $current_hash, $expected_sha256 ) ) {
			return new WP_Error( 'wpaib_file_conflict', 'Il file è cambiato.', array( 'status' => 409, 'current_sha256' => $current_hash ) );
		}
		if ( '' === $search ) { return new WP_Error( 'wpaib_patch_search_required', 'Testo esatto da sostituire obbligatorio.', array( 'status' => 400 ) ); }
		if ( $search_sha256 && ! hash_equals( strtolower( $search_sha256 ), hash( 'sha256', $search ) ) ) {
			return new WP_Error( 'wpaib_patch_search_hash_mismatch', 'Hash del testo di ricerca non valido.', array( 'status' => 400 ) );
		}
		$raw = file_get_contents( $resolved['absolute'] );
		if ( false === $raw ) { return new WP_Error( 'wpaib_patch_read_failed', 'Lettura server-side non riuscita.', array( 'status' => 500 ) ); }
		$next = str_replace( $search, $replacement, $raw, $count );
		if ( $count !== max( 1, $expected_replacements ) ) {
			return new WP_Error( 'wpaib_patch_count_mismatch', 'Numero di sostituzioni diverso da quello atteso.', array( 'status' => 409, 'expected' => max( 1, $expected_replacements ), 'actual' => $count ) );
		}

		$validators = array( 'exact_replacements' => $count, 'token_parse' => null, 'php_lint' => null );
		if ( preg_match( '/\.php$/i', $resolved['relative'] ) ) {
			try {
				$parsed_tokens = token_get_all( $next, TOKEN_PARSE );
				$validators['token_parse'] = true;
			} catch ( ParseError $error ) {
				return new WP_Error( 'wpaib_patch_php_invalid', $error->getMessage(), array( 'status' => 400, 'validator' => 'token_parse' ) );
			}
		}

		$result = self::write_raw( $resolved['relative'], $next, $current_hash );
		if ( is_wp_error( $result ) ) { return $result; }
		if ( true !== ( $result['requested_effect_verified'] ?? false ) ) { return $result; }

		if ( preg_match( '/\.php$/i', $resolved['relative'] ) ) {
			$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
			$php_candidates = array_values( array_unique( array_filter( array(
				defined( 'PHP_BINARY' ) ? (string) PHP_BINARY : '',
				defined( 'PHP_BINDIR' ) ? rtrim( (string) PHP_BINDIR, '/\\' ) . '/php' : '',
				'/usr/bin/php',
				'/usr/local/bin/php',
				'/usr/bin/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
			) ) ) );
			$php_binary = '';
			foreach ( $php_candidates as $candidate ) {
				$name = strtolower( basename( $candidate ) );
				if ( false !== strpos( $name, 'php-fpm' ) || false !== strpos( $name, 'php-cgi' ) ) { continue; }
				if ( is_file( $candidate ) && is_executable( $candidate ) ) { $php_binary = $candidate; break; }
			}
			if ( function_exists( 'proc_open' ) && ! in_array( 'proc_open', $disabled, true ) && '' !== $php_binary ) {
				$descriptors = array( 0 => array( 'file', '/dev/null', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) );
				$process = @proc_open( array( $php_binary, '-l', $resolved['absolute'] ), $descriptors, $pipes, null, null, array( 'bypass_shell' => true, 'suppress_errors' => true ) );
				if ( is_resource( $process ) ) {
					$lint_output = trim( (string) stream_get_contents( $pipes[1] ) . "\n" . (string) stream_get_contents( $pipes[2] ) );
					fclose( $pipes[1] );
					fclose( $pipes[2] );
					$exit_code = proc_close( $process );
					$validators['php_lint'] = 0 === $exit_code;
					$validators['php_lint_binary'] = $php_binary;
					if ( 0 !== $exit_code ) {
						$rollback = self::restore( (string) $result['backup_id'], (string) $result['after_sha256'] );
						return new WP_Error( 'wpaib_patch_php_lint_failed', 'php -l non superato; rollback eseguito.', array( 'status' => 500, 'lint_output' => implode( "\n", array_slice( preg_split( '/\R/', $lint_output ) ?: array(), 0, 20 ) ), 'rollback' => $rollback ) );
					}
				} else {
					$validators['php_lint'] = 'skipped_proc_open_failed';
				}
			} else {
				$validators['php_lint'] = 'skipped_no_cli';
			}
		}

		if ( ! $health_checks && preg_match( '/\.php$/i', $resolved['relative'] ) ) {
			$health_checks = array( 'home', 'wp_admin', 'mcp' );
		}
		$health = array();
		$failed = false;
		foreach ( array_values( array_unique( $health_checks ) ) as $check ) {
			$check = sanitize_key( (string) $check );
			if ( 'mcp' === $check ) {
				$response = wp_safe_remote_post(
					rest_url( 'prstudio-unified/v1/mcp' ),
					array(
						'timeout' => 20,
						'headers' => array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' ),
						'body' => wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => 'patch-health', 'method' => 'initialize', 'params' => array( 'protocolVersion' => '2025-11-25', 'capabilities' => array(), 'clientInfo' => array( 'name' => 'bridge-self-test', 'version' => WPAIB_VERSION ) ) ) ),
					)
				);
				$url = rest_url( 'prstudio-unified/v1/mcp' );
			} else {
				$url = 'wp_admin' === $check ? admin_url( '/' ) : home_url( '/' );
				$response = wp_safe_remote_get( $url, array( 'timeout' => 20, 'redirection' => 3 ) );
			}
			$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$health[] = array( 'check' => $check, 'url' => $url, 'status' => $status, 'ok' => $status > 0 && $status < 500, 'warning' => is_wp_error( $response ) ? $response->get_error_message() : null );
			if ( $status >= 500 ) { $failed = true; }
		}
		if ( $failed ) {
			$rollback = self::restore( (string) $result['backup_id'], (string) $result['after_sha256'] );
			return new WP_Error( 'wpaib_patch_health_failed', 'Verifica HTTP non superata; rollback eseguito.', array( 'status' => 500, 'health' => $health, 'rollback' => $rollback ) );
		}

 		clearstatcache( true, $resolved['absolute'] );
		$final_hash = @hash_file( 'sha256', $resolved['absolute'] );
		$bytes_verified = is_string( $final_hash ) && hash_equals( hash( 'sha256', $next ), $final_hash );
		$health_verified = ! in_array( false, array_column( $health, 'ok' ), true );
		$result['after_sha256'] = $final_hash;
		$result['filesystem_bytes_verified'] = $bytes_verified;
		$result['health_checks_verified'] = $health_verified;
		$result['php_cli_lint_verified'] = true === $validators['php_lint'];
		$result['verified'] = $result['requested_effect_verified'] = $bytes_verified && $health_verified;
		$result['do_not_repeat_mutation'] = $result['readback_required_before_retry'] = ! $result['verified'];
		$result['_control_outcome'] = array_replace( $result['_control_outcome'] ?? array(), array( 'status'=>$result['verified']?'completed':'execution_result_unverified', 'verified'=>$result['verified'], 'reason'=>$result['verified']?'patch_readback_match':'patch_readback_or_health_unverified' ) );
		$result['patch'] = array(
			'server_side_raw' => true,
			'redacted_content_rewritten' => false,
			'search_sha256' => hash( 'sha256', $search ),
			'validators' => $validators,
			'health_checks' => $health,
			'rollback_on_failure' => true,
		);
		return $result;
	}

	public static function append_file(
		string $path,
		string $suffix,
		string $expected_sha256 = ''
	) {
		$resolved = self::absolute( $path, true );
		if ( is_wp_error( $resolved ) ) { return $resolved; }
		if ( ! is_file( $resolved['absolute'] ) || ! is_readable( $resolved['absolute'] ) ) {
			return new WP_Error( 'wpaib_append_path_invalid', 'File non leggibile.', array( 'status' => 403 ) );
		}

		$current_hash = hash_file( 'sha256', $resolved['absolute'] );
		if ( '' !== $expected_sha256 && ! hash_equals( $current_hash, $expected_sha256 ) ) {
			return new WP_Error( 'wpaib_file_conflict', 'Il file è cambiato.', array( 'status' => 409, 'current_sha256' => $current_hash ) );
		}

		$raw = file_get_contents( $resolved['absolute'] );
		if ( false === $raw ) {
			return new WP_Error( 'wpaib_append_read_failed', 'Lettura server-side non riuscita.', array( 'status' => 500 ) );
		}

		$result = self::write_raw( $resolved['relative'], $raw . $suffix, $current_hash );
		if ( is_wp_error( $result ) ) { return $result; }
		$result['mutation'] = array(
			'type'                       => 'append',
			'server_side_raw'            => true,
			'redacted_content_rewritten' => false,
			'appended_bytes'             => strlen( $suffix ),
		);
		return $result;
	}

	public static function truncate_file(
		string $path,
		string $expected_sha256 = ''
	) {
		$resolved = self::absolute( $path, true );
		if ( is_wp_error( $resolved ) ) { return $resolved; }
		if ( ! is_file( $resolved['absolute'] ) ) {
			return new WP_Error( 'wpaib_truncate_path_invalid', 'File non consentito.', array( 'status' => 403 ) );
		}

		$current_hash = hash_file( 'sha256', $resolved['absolute'] );
		if ( '' !== $expected_sha256 && ! hash_equals( $current_hash, $expected_sha256 ) ) {
			return new WP_Error( 'wpaib_file_conflict', 'Il file è cambiato.', array( 'status' => 409, 'current_sha256' => $current_hash ) );
		}

		$result = self::write_raw( $resolved['relative'], '', $current_hash );
		if ( is_wp_error( $result ) ) { return $result; }
		$result['mutation'] = array(
			'type'                       => 'truncate',
			'server_side_raw'            => true,
			'redacted_content_rewritten' => false,
		);
		return $result;
	}

	public static function validate_file(
		string $path,
		string $format = ''
	) {
		$resolved = self::absolute( $path, true );
		if ( is_wp_error( $resolved ) ) { return $resolved; }
		if ( ! is_file( $resolved['absolute'] ) || ! is_readable( $resolved['absolute'] ) ) {
			return new WP_Error( 'wpaib_validate_path_invalid', 'File non leggibile.', array( 'status' => 403 ) );
		}
		$raw = file_get_contents( $resolved['absolute'] );
		if ( false === $raw ) {
			return new WP_Error( 'wpaib_validate_read_failed', 'Lettura server-side non riuscita.', array( 'status' => 500 ) );
		}
		$format = strtolower( $format ?: (string) pathinfo( $resolved['relative'], PATHINFO_EXTENSION ) );
		$result = array(
			'path'            => $resolved['relative'],
			'format'          => $format,
			'sha256'          => hash( 'sha256', $raw ),
			'server_side_raw' => true,
			'content_exposed' => false,
			'valid'           => false,
		);
		if ( 'php' === $format ) {
			try {
				$parsed_tokens = token_get_all( $raw, TOKEN_PARSE );
				$result['valid'] = true;
			} catch ( ParseError $error ) {
				$result['error'] = $error->getMessage();
			}
			return $result;
		}
		if ( 'json' === $format ) {
			json_decode( $raw, true );
			$result['valid'] = JSON_ERROR_NONE === json_last_error();
			$result['error'] = $result['valid'] ? null : json_last_error_msg();
			return $result;
		}
		return new WP_Error( 'wpaib_validate_format_unsupported', 'Formato di validazione non supportato.', array( 'status' => 400, 'format' => $format ) );
	}

	private static function delete_directory( string $absolute, string $display_path = '' ) {
		$guard = self::destructive_target_guard( $absolute, $display_path );
		if ( is_wp_error( $guard ) ) { return $guard; }
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $absolute, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		$count = 0;
		foreach ( $iterator as $entry ) {
			$pathname = $entry->getPathname();
			if ( $entry->isDir() && ! $entry->isLink() ) { if ( ! @rmdir( $pathname ) ) { return new WP_Error( 'wpaib_delete_failed', 'Eliminazione cartella non riuscita.', array( 'status' => 500, 'path' => self::display_path( $pathname ) ) ); } }
			else { if ( ! @unlink( $pathname ) ) { return new WP_Error( 'wpaib_delete_failed', 'Eliminazione file non riuscita.', array( 'status' => 500, 'path' => self::display_path( $pathname ) ) ); } }
			$count++;
		}
		$ok = @rmdir( $absolute );
		return $ok ? array( 'deleted' => true, 'path' => $display_path, 'entries_deleted' => $count + 1 ) : new WP_Error( 'wpaib_delete_failed', 'Eliminazione cartella non riuscita.', array( 'status' => 500, 'path' => $display_path ) );
	}

	public static function cleanup_empty( string $path = '' ) {
		$resolved = self::absolute( $path, true );
		if ( is_wp_error( $resolved ) ) { return $resolved; }
		$root = $resolved['absolute'];
		if ( ! is_dir( $root ) ) { return new WP_Error( 'wpaib_not_directory', 'Il percorso non è una cartella.', array( 'status' => 400 ) ); }
		if ( is_link( $root ) ) { return new WP_Error( 'wpaib_symlink_recursive_refused', 'La pulizia ricorsiva non dereferenzia directory symlink: indicare il target esplicitamente.', array( 'status' => 400, 'path' => $resolved['relative'] ) ); }
		$empty_files = array(); $empty_directories = array();
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $entry ) {
			$pathname = $entry->getPathname();
			if ( $entry->isLink() ) { continue; }
			if ( $entry->isFile() && $entry->getSize() === 0 ) {
				if ( @unlink( $pathname ) ) { $empty_files[] = self::display_path( $pathname ); }
				continue;
			}
			if ( $entry->isDir() && ! $entry->isLink() ) {
				// cleanup_empty may operate on a parent path, but it may never remove
				// ABSPATH/public_html itself even when that directory is empty.
				if ( self::destructive_target_protects_wordpress_root( $pathname ) ) { continue; }
				$probe = @scandir( $pathname );
				if ( is_array( $probe ) && 2 === count( $probe ) && @rmdir( $pathname ) ) { $empty_directories[] = self::display_path( $pathname ); }
			}
		}
		return array( 'path' => $resolved['relative'], 'empty_files_deleted' => $empty_files, 'empty_directories_deleted' => $empty_directories, 'files_deleted' => count( $empty_files ), 'directories_deleted' => count( $empty_directories ), 'requested_effect_verified' => true );
	}

	public static function delete_file(
		string $path,
		string $expected_sha256 = ''
	) {
		$settings = self::settings();


		$resolved = self::absolute( $path, true );

		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		$guard = self::destructive_target_guard( $resolved['absolute'], $resolved['relative'] );
		if ( is_wp_error( $guard ) ) { return $guard; }

		if ( is_dir( $resolved['absolute'] ) && ! is_link( $resolved['absolute'] ) ) {
			return self::delete_directory( $resolved['absolute'], $resolved['relative'] );
		}
		if ( ! is_file( $resolved['absolute'] ) && ! is_link( $resolved['absolute'] ) ) {
			return new WP_Error( 'wpaib_delete_path_invalid', 'Percorso non eliminabile.', array( 'status' => 400 ) );
		}
		if ( is_link( $resolved['absolute'] ) ) {
			$link_target = @readlink( $resolved['absolute'] );
			if ( ! @unlink( $resolved['absolute'] ) ) { return new WP_Error( 'wpaib_delete_failed', 'Eliminazione symlink non riuscita.', array( 'status' => 500 ) ); }
			WPAIB_Audit::log( 'file.delete', 'success', $resolved['relative'], array( 'deleted_symlink' => true, 'link_target' => $link_target ) );
			return array( 'path' => $resolved['relative'], 'deleted' => true, 'deleted_symlink' => true, 'link_target' => $link_target, 'target_dereferenced' => false );
		}

		$current = is_file( $resolved['absolute'] ) ? hash_file( 'sha256', $resolved['absolute'] ) : '';

		if ( '' !== trim( $expected_sha256 ) && ! hash_equals( $current, $expected_sha256 ) ) {
			return new WP_Error(
				'wpaib_file_conflict',
				'Il file è cambiato.',
				array(
					'status'         => 409,
					'current_sha256' => $current,
				)
			);
		}

		$backup = self::create_backup(
			$resolved['relative'],
			$resolved['absolute']
		);
		if ( empty( $backup['ok'] ) && isset( $backup['error'] ) ) {
			return new WP_Error( 'prstudio_prechange_capture_failed', 'Impossibile acquisire il rollback temporaneo prima della cancellazione.', array( 'status'=>507, 'details'=>$backup ) );
		}

		if ( ! unlink( $resolved['absolute'] ) ) {
			return new WP_Error(
				'wpaib_delete_failed',
				'Eliminazione non riuscita.',
				array( 'status' => 500 )
			);
		}

		WPAIB_Audit::log(
			'file.delete',
			'success',
			$resolved['relative'],
			array(
				'before_sha256' => $current,
				'backup_id'     => $backup['backup_id'],
			)
		);

		PRSTUDIO_Report::record_change(
			'Filesystem',
			$resolved['relative'],
			array( 'sha256' => $current ),
			array( 'deleted' => true ),
			array( 'backup_id' => $backup['backup_id'] )
		);
		if ( class_exists( 'PRSTUDIO_UC_Work_Session' ) ) {
			PRSTUDIO_UC_Work_Session::record_change( 'file_delete', $resolved['relative'], array( 'before_sha256'=>$current ) );
		}

		return array(
			'path'      => $resolved['relative'],
			'deleted'   => true,
			'backup_id' => $backup['backup_id'],
		);
	}

	public static function restore(
		string $backup_id,
		?string $expected_current_sha256 = null
	) {
		if ( 0 === strpos( $backup_id, 'pending:' ) && class_exists( 'PRSTUDIO_UC_Work_Session' ) ) {
			return PRSTUDIO_UC_Work_Session::restore_pending( $backup_id, $expected_current_sha256 );
		}
		$backup_id = preg_replace(
			'/[^a-zA-Z0-9_-]/',
			'',
			$backup_id
		);

		$dir = trailingslashit( self::backup_root() ) . $backup_id;
		$meta_file = trailingslashit( $dir ) . 'meta.json';

		if ( ! is_file( $meta_file ) ) {
			return new WP_Error(
				'wpaib_backup_missing',
				'Backup non trovato.',
				array( 'status' => 404 )
			);
		}

		$meta = json_decode(
			(string) file_get_contents( $meta_file ),
			true
		);

		if ( ! is_array( $meta ) || empty( $meta['path'] ) ) {
			return new WP_Error(
				'wpaib_backup_invalid',
				'Metadati backup non validi.',
				array( 'status' => 500 )
			);
		}

		$resolved = self::absolute(
			(string) $meta['path'],
			false
		);

		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		$current = file_exists( $resolved['absolute'] )
			? hash_file( 'sha256', $resolved['absolute'] )
			: null;

		if (
			null !== $expected_current_sha256
			&& ! hash_equals(
				(string) $current,
				$expected_current_sha256
			)
		) {
			return new WP_Error(
				'wpaib_file_conflict',
				'Il file corrente è cambiato.',
				array(
					'status'         => 409,
					'current_sha256' => $current,
				)
			);
		}

		$pre_restore = self::create_backup(
			$resolved['relative'],
			$resolved['absolute']
		);

		if ( ! empty( $meta['existed'] ) ) {
			$data = trailingslashit( $dir ) . 'data.bin';

			if ( ! is_file( $data ) ) {
				return new WP_Error(
					'wpaib_backup_data_missing',
					'Dati backup mancanti.',
					array( 'status' => 500 )
				);
			}

			if ( ! is_dir( dirname( $resolved['absolute'] ) ) ) {
				wp_mkdir_p( dirname( $resolved['absolute'] ) );
			}

			if ( ! copy( $data, $resolved['absolute'] ) ) {
				return new WP_Error(
					'wpaib_restore_failed',
					'Ripristino non riuscito.',
					array( 'status' => 500 )
				);
			}
		} elseif ( file_exists( $resolved['absolute'] ) ) {
			unlink( $resolved['absolute'] );
		}

		$after = file_exists( $resolved['absolute'] )
			? hash_file( 'sha256', $resolved['absolute'] )
			: null;

		WPAIB_Audit::log(
			'file.restore',
			'success',
			$resolved['relative'],
			array(
				'source_backup_id'      => $backup_id,
				'pre_restore_backup_id' => $pre_restore['backup_id'],
				'before_sha256'         => $current,
				'after_sha256'          => $after,
			)
		);

		PRSTUDIO_Report::record_change(
			'Filesystem rollback',
			$resolved['relative'],
			array( 'sha256' => $current ),
			array( 'sha256' => $after ),
			array( 'source_backup_id' => $backup_id )
		);

		return array(
			'path'                  => $resolved['relative'],
			'restored'              => true,
			'sha256'                => $after,
			'pre_restore_backup_id' => $pre_restore['backup_id'],
		);
	}
}
