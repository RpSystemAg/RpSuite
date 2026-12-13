<?php

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class PRSTUDIO_UC_Artifacts {
	private const MAX_BYTES = 6291456;
	private const TTL = 300;
	private const KEEP_PER_DEVICE = 2;
	private const MIN_FREE_BYTES = 67108864; // keep 64 MiB headroom before accepting a new capture.

	public static function root(): string { return PRSTUDIO_UC_Storage::ephemeral_area( 'screenshots' ); }

	private static function ensure(): bool {
		$dir = self::root();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) { return false; }
		if ( ! is_dir( $dir ) ) { return false; }
		return is_writable( $dir );
	}

	private static function fast_storage_health(): array {
		$ready = self::ensure();
		$root = self::root();
		$free = $ready ? @disk_free_space( $root ) : false;
		$headroom_ok = false === $free || (int) $free >= self::MIN_FREE_BYTES;
		return array(
			'ok'=>$ready && $headroom_ok,
			'writable'=>$ready,
			'headroom_ok'=>$headroom_ok,
			'free_bytes'=>false === $free ? null : (int) $free,
		);
	}

	private static function device_key( string $device_uuid ): string { return substr( hash( 'sha256', $device_uuid ), 0, 32 ); }
	private static function artifact_id(): string { return bin2hex( random_bytes( 16 ) ); }
	private static function device_index_path( string $device_uuid ): string {
		return trailingslashit( self::root() ) . '.device-' . self::device_key( $device_uuid ) . '.json';
	}
	private static function read_device_index( string $device_uuid ): array {
		$path = self::device_index_path( $device_uuid );
		if ( ! is_readable( $path ) ) { return array(); }
		$rows = json_decode( (string) @file_get_contents( $path ), true );
		if ( ! is_array( $rows ) ) { return array(); }
		return array_values( array_filter( array_map( 'strval', $rows ), static fn( $id ) => (bool) preg_match( '/^[a-f0-9]{32}$/', $id ) ) );
	}
	private static function write_device_index( string $device_uuid, array $ids ): void {
		$path = self::device_index_path( $device_uuid );
		$ids = array_values( array_unique( array_filter( array_map( 'strval', $ids ), static fn( $id ) => (bool) preg_match( '/^[a-f0-9]{32}$/', $id ) ) ) );
		$tmp = $path . '.tmp-' . substr( hash( 'sha256', $device_uuid . '|' . microtime( true ) ), 0, 8 );
		if ( false !== @file_put_contents( $tmp, wp_json_encode( $ids, JSON_UNESCAPED_SLASHES ), LOCK_EX ) ) {
			if ( ! @rename( $tmp, $path ) ) { @unlink( $tmp ); }
		}
	}
	private static function meta_path_id( string $id ): string { return trailingslashit( self::root() ) . $id . '.json'; }
	private static function extension_for_mime( string $mime ): string {
		return match ( strtolower( $mime ) ) {
			'image/jpeg', 'image/jpg' => 'jpg',
			'image/webp' => 'webp',
			'video/webm' => 'webm',
			'application/json' => 'trace',
			default => 'png',
		};
	}
	private static function mime_for_extension( string $ext ): string {
		return match ( strtolower( $ext ) ) {
			'jpg', 'jpeg' => 'image/jpeg',
			'webp' => 'image/webp',
			'webm' => 'video/webm',
			'trace' => 'application/json',
			default => 'image/png',
		};
	}
	private static function image_path_id( string $id, string $mime = 'image/png' ): string {
		return trailingslashit( self::root() ) . $id . '.' . self::extension_for_mime( $mime );
	}
	private static function image_path_from_meta( string $id, ?array $meta = null ): string {
		if ( is_array( $meta ) ) {
			$filename = basename( (string) ( $meta['filename'] ?? '' ) );
			if ( preg_match( '/^' . preg_quote( $id, '/' ) . '\.(png|jpe?g|webp|webm|trace)$/i', $filename ) ) {
				return trailingslashit( self::root() ) . $filename;
			}
			$mime = (string) ( $meta['mime_type'] ?? '' );
			if ( '' !== $mime ) {
				$path = self::image_path_id( $id, $mime );
				if ( is_file( $path ) ) { return $path; }
			}
		}
		foreach ( array( 'png', 'jpg', 'jpeg', 'webp', 'webm', 'trace' ) as $ext ) {
			$path = trailingslashit( self::root() ) . $id . '.' . $ext;
			if ( is_file( $path ) ) { return $path; }
		}
		return self::image_path_id( $id, 'image/png' );
	}
	private static function read_meta( string $id ): ?array {
		$path = self::meta_path_id( $id );
		if ( ! is_file( $path ) ) { return null; }
		$meta = json_decode( (string) @file_get_contents( $path ), true );
		return is_array( $meta ) ? $meta : null;
	}
	private static function unlink_artifact( string $id, ?array $meta = null ): bool {
		$deleted = false;
		$image = self::image_path_from_meta( $id, $meta );
		foreach ( array_unique( array( $image, self::meta_path_id( $id ) ) ) as $path ) {
			if ( is_file( $path ) && @unlink( $path ) ) { $deleted = true; }
		}
		return $deleted;
	}

	public static function status(): array {
		$health = self::fast_storage_health();
		$ready = ! empty( $health['writable'] );
		$root = self::root();
		$free = $health['free_bytes'];
		$total = $ready ? @disk_total_space( $root ) : false;
		$count = 0;
		$bytes = 0;
		if ( $ready ) {
			foreach ( glob( trailingslashit( $root ) . '*.json' ) ?: array() as $meta_path ) {
				$meta = json_decode( (string) @file_get_contents( $meta_path ), true );
				if ( ! is_array( $meta ) || ! preg_match( '/^[a-f0-9]{32}$/', (string) ( $meta['artifact_id'] ?? '' ) ) ) { continue; }
				$count++;
				$bytes += max( 0, (int) ( $meta['bytes'] ?? 0 ) );
			}
		}
		$headroom_ok = false === $free || $free >= self::MIN_FREE_BYTES;
		return array(
			'ok' => $ready && $headroom_ok,
			'writable' => $ready,
			'headroom_ok' => $headroom_ok,
			'free_bytes' => false === $free ? null : (int) $free,
			'total_bytes' => false === $total ? null : (int) $total,
			'artifact_count' => $count,
			'artifact_bytes' => $bytes,
			'max_artifact_bytes' => self::MAX_BYTES,
			'min_free_bytes' => self::MIN_FREE_BYTES,
			'ttl_seconds' => self::TTL,
			'keep_per_device' => self::KEEP_PER_DEVICE,
			'keep_per_evidence_type' => self::KEEP_PER_DEVICE,
			'max_artifacts_per_device' => 3 * self::KEEP_PER_DEVICE,
			'accepted_mime_types' => array( 'image/png', 'image/jpeg', 'image/webp' ),
			'browser_evidence_mime_types' => array( 'video/webm', 'application/json' ),
			'storage' => 'system_temp_ephemeral',
		);
	}

	private static function prune_device( string $device_uuid, int $keep = self::KEEP_PER_DEVICE, string $new_id = '' ): void {
		$ids = self::read_device_index( $device_uuid );
		if ( '' !== $new_id ) { array_unshift( $ids, $new_id ); }
		// A final screenshot must not evict an unread recording or trace.
		// Preserve the existing screenshot quota and apply it independently to each evidence type.
		$keep = max( 1, $keep );
		$counts = array( 'image'=>0, 'video/webm'=>0, 'application/json'=>0 );
		$valid = array();
		foreach ( array_values( array_unique( $ids ) ) as $id ) {
			$meta = self::read_meta( $id );
			if ( ! is_array( $meta ) || ( $meta['device_uuid'] ?? '' ) !== $device_uuid ) { continue; }
			$mime = (string) ( $meta['mime_type'] ?? '' );
			$group = in_array( $mime, array( 'video/webm', 'application/json' ), true ) ? $mime : 'image';
			if ( $counts[$group] >= $keep ) {
				self::unlink_artifact( $id, $meta );
				continue;
			}
			$counts[$group]++;
			$valid[] = $id;
		}
		self::write_device_index( $device_uuid, $valid );
	}

	public static function store( string $device_uuid, string $data_url, array $context = array() ) {
		if ( ! preg_match( '#^data:image/(png|jpe?g|webp);base64,(.+)$#si', $data_url, $m ) ) {
			return new WP_Error( 'prstudio_screenshot_input', 'Screenshot non valido o formato non supportato.', array( 'status'=>400 ) );
		}
		$declared = strtolower( (string) $m[1] );
		$mime = in_array( $declared, array( 'jpeg', 'jpg' ), true ) ? 'image/jpeg' : 'image/' . $declared;
		$raw = base64_decode( $m[2], true );
		if ( false === $raw || 0 === strlen( $raw ) || strlen( $raw ) > self::MAX_BYTES ) {
			return new WP_Error( 'prstudio_screenshot_size', 'Screenshot troppo grande o non valido.', array( 'status'=>413, 'max_bytes'=>self::MAX_BYTES, 'bytes'=>false === $raw ? 0 : strlen( $raw ) ) );
		}
		$image_info = @getimagesizefromstring( $raw );
		if ( false === $image_info ) { return new WP_Error( 'prstudio_screenshot_decode', 'Il contenuto non è un’immagine valida.', array( 'status'=>400 ) ); }
		$detected = $image_info['mime'];
		if ( ! in_array( $detected, array( 'image/png', 'image/jpeg', 'image/webp' ), true ) || $detected !== $mime ) {
			return new WP_Error( 'prstudio_screenshot_mime', 'Il MIME dichiarato non coincide con l’immagine.', array( 'status'=>400, 'declared'=>$mime, 'detected'=>$detected ) );
		}
		$status = self::fast_storage_health();
		if ( empty( $status['writable'] ) ) { return new WP_Error( 'prstudio_screenshot_storage', 'Directory screenshot privata non scrivibile.', array( 'status'=>507, 'storage'=>$status ) ); }
		if ( empty( $status['headroom_ok'] ) ) { return new WP_Error( 'prstudio_screenshot_disk_pressure', 'Spazio disco insufficiente per salvare screenshot in sicurezza.', array( 'status'=>507, 'storage'=>$status ) ); }

		$id = self::artifact_id();
		$path = self::image_path_id( $id, $mime );
		$tmp = $path . '.tmp-' . substr( wp_generate_uuid4(), 0, 8 );
		if ( false === file_put_contents( $tmp, $raw, LOCK_EX ) || ! @rename( $tmp, $path ) ) {
			@unlink( $tmp );
			return new WP_Error( 'prstudio_screenshot_write', 'Salvataggio screenshot non riuscito.', array( 'status'=>507, 'storage'=>self::status() ) );
		}
		$meta = array(
			'artifact_id'=>$id,
			'device_uuid'=>$device_uuid,
			'device_fingerprint'=>self::device_key( $device_uuid ),
			'sha256'=>hash( 'sha256', $raw ),
			'bytes'=>strlen( $raw ),
			'mime_type'=>$mime,
			'filename'=>basename( $path ),
			'width'=>$image_info[0],
			'height'=>$image_info[1],
			'created_gmt'=>gmdate( 'c' ),
			'task_id'=>sanitize_text_field( (string) ( $context['task_id'] ?? '' ) ),
			'step_index'=>(int) ( $context['step_index'] ?? 0 ),
			'capture_mode'=>sanitize_key( (string) ( $context['capture_mode'] ?? '' ) ),
			'full_page'=>! empty( $context['full_page'] ),
			'full_page_complete'=>isset( $context['full_page_complete'] ) ? (bool) $context['full_page_complete'] : null,
		);
		if ( false === @file_put_contents( self::meta_path_id( $id ), wp_json_encode( $meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), LOCK_EX ) ) {
			@unlink( $path );
			return new WP_Error( 'prstudio_screenshot_meta', 'Metadati screenshot non salvati.', array( 'status'=>507 ) );
		}
		self::prune_device( $device_uuid, self::KEEP_PER_DEVICE, $id );
		$meta['url'] = self::signed_url( $meta['artifact_id'] );
		$meta['expires_gmt'] = gmdate( 'c', time() + self::TTL );
		return $meta;
	}

	/** Binary evidence is never treated as an image or rendered as active content. */
	public static function store_browser_evidence( string $device_uuid, string $mime, string $encoded, string $expected_sha, array $context ) {
		if ( ! in_array( $mime, array('video/webm','application/json'), true ) || strlen($encoded)>4*ceil(self::MAX_BYTES/3) || ! preg_match('/^[a-f0-9]{64}$/D',$expected_sha) ) return new WP_Error('prstudio_evidence_input','Invalid evidence type, size or digest.',array('status'=>400));
		$raw=base64_decode($encoded,true);
		if (!is_string($raw)||strlen($raw)<1||strlen($raw)>self::MAX_BYTES||!hash_equals($expected_sha,hash('sha256',$raw))) return new WP_Error('prstudio_evidence_integrity','Invalid evidence bytes or digest.',array('status'=>409));
		if ('video/webm'===$mime) {
			if (substr($raw,0,4)!=="\x1a\x45\xdf\xa3" || false===strpos(substr($raw,0,256),'webm') || false===strpos(substr($raw,0,1024),'V_VP8')) return new WP_Error('prstudio_evidence_webm','Expected a VP8 WebM container.',array('status'=>400));
		} else {
			$doc=json_decode($raw,true,32);
			if (!is_array($doc)||true!==($doc['redacted']??false)||!is_array($doc['traceEvents']??null)||count($doc['traceEvents'])>10000||array_diff(array_keys($doc),array('traceEvents','redacted','sourceEventCount'))) return new WP_Error('prstudio_evidence_trace','Expected a bounded redacted trace.',array('status'=>400));
			$names=array('Layout','UpdateLayoutTree','Paint','PrePaint','CompositeLayers','RasterTask','RunTask','FunctionCall','EvaluateScript','EventDispatch','TimerFire','AnimationFrame','FireAnimationFrame','MinorGC','MajorGC','ParseHTML','Commit','BeginFrame','DrawFrame','ResourceSendRequest','ResourceReceiveResponse','ResourceFinish','redacted');
			$cats=array('devtools.timeline','disabled-by-default-devtools.timeline','v8.execute','blink.user_timing','toplevel','cc','blink','');
			if(!is_int($doc['sourceEventCount']??null)||$doc['sourceEventCount']<count($doc['traceEvents'])) return new WP_Error('prstudio_evidence_trace_count','Invalid source trace count.',array('status'=>400));
			foreach($doc['traceEvents'] as $row) {
				if(!is_array($row)||array_diff(array_keys($row),array('name','cat','ph','ts','dur','pid','tid'))||!in_array($row['name']??null,$names,true)||!is_string($row['cat']??null)||array_diff(explode(',',$row['cat']),$cats)||!is_string($row['ph']??null)||!preg_match('/^[BEbensXICR]$/D',$row['ph'])||!(is_int($row['ts']??null)||is_float($row['ts']??null))||!is_finite((float)$row['ts'])||!is_int($row['pid']??null)||!is_int($row['tid']??null)||(isset($row['dur'])&&(!(is_int($row['dur'])||is_float($row['dur']))||!is_finite((float)$row['dur'])||$row['dur']<0))) return new WP_Error('prstudio_evidence_trace_fields','Unexpected or unredacted trace fields.',array('status'=>400));
			}
		}
		$status=self::fast_storage_health();
		if (empty($status['ok'])) return new WP_Error('prstudio_evidence_storage','Evidence storage unavailable.',array('status'=>507));
		$id=self::artifact_id();$path=self::image_path_id($id,$mime);$tmp=$path.'.tmp-'.substr(wp_generate_uuid4(),0,8);
		if (strlen($raw)!==@file_put_contents($tmp,$raw,LOCK_EX)||!hash_equals($expected_sha,(string)@hash_file('sha256',$tmp))||!@rename($tmp,$path)) {
			@unlink($tmp);return new WP_Error('prstudio_evidence_write','Evidence persistence failed.',array('status'=>507));
		}
		$meta=array('artifact_id'=>$id,'device_uuid'=>$device_uuid,'device_fingerprint'=>self::device_key($device_uuid),'sha256'=>$expected_sha,'bytes'=>strlen($raw),'mime_type'=>$mime,'filename'=>basename($path),'created_gmt'=>gmdate('c'),'task_id'=>(string)$context['task_id'],'step_index'=>(int)($context['step_index']??0),'capture_mode'=>'browser_evidence','owner_hash'=>preg_match('/^[a-f0-9]{64}$/D',(string)($context['owner_hash']??''))?(string)$context['owner_hash']:'');
		$json=wp_json_encode($meta,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
		$meta_path=self::meta_path_id($id);$meta_tmp=$meta_path.'.tmp-'.substr(wp_generate_uuid4(),0,8);
		if (!is_string($json)||strlen($json)!==@file_put_contents($meta_tmp,$json,LOCK_EX)||!@rename($meta_tmp,$meta_path)) {
			@unlink($meta_tmp);@unlink($path);return new WP_Error('prstudio_evidence_meta','Evidence metadata persistence failed.',array('status'=>507));
		}
		self::prune_device($device_uuid,self::KEEP_PER_DEVICE,$id);
		unset($meta['owner_hash']);
		return $meta+array('expires_gmt'=>gmdate('c',time()+self::TTL),'persisted'=>true,'verified'=>true);
	}

	/** Read exact recording/trace bytes through an independently authorized owner. */
	public static function read_browser_evidence(string $id, callable $authorize) {
		if(!preg_match('/^[a-f0-9]{32}$/D',$id)) return new WP_Error('prstudio_evidence_id','Invalid evidence id.',array('status'=>400));
		$meta=self::read_meta($id);
		if(!is_array($meta)||'browser_evidence'!==($meta['capture_mode']??null)||!in_array($meta['mime_type']??null,array('video/webm','application/json'),true)||!$authorize($meta)) return new WP_Error('prstudio_evidence_unavailable','Evidence is absent or not authorized.',array('status'=>404));
		$path=self::image_path_from_meta($id,$meta);
		$mtime=@filemtime($path);
		if(false===$mtime||$mtime<time()-self::TTL) return new WP_Error('prstudio_evidence_expired','Evidence expired.',array('status'=>410));
		$size=@filesize($path);
		if(false===$size||$size<1||$size>self::MAX_BYTES||$size!==(int)($meta['bytes']??0)) return new WP_Error('prstudio_evidence_integrity','Evidence size mismatch.',array('status'=>409));
		$raw=@file_get_contents($path,false,null,0,self::MAX_BYTES+1);
		if(!is_string($raw)||strlen($raw)!==$size||!hash_equals((string)($meta['sha256']??''),hash('sha256',$raw))) return new WP_Error('prstudio_evidence_integrity','Evidence digest mismatch.',array('status'=>409));
		return array('artifact_id'=>$id,'mime_type'=>$meta['mime_type'],'bytes'=>$size,'sha256'=>$meta['sha256'],'task_id'=>(string)$meta['task_id'],'raw'=>$raw);
	}

	public static function delete_current( string $device_uuid ): array {
		self::ensure();
		$deleted = false; $count = 0;
		foreach ( self::read_device_index( $device_uuid ) as $id ) {
			$meta = self::read_meta( $id );
			if ( self::unlink_artifact( $id, $meta ) ) { $deleted = true; }
			$count++;
		}
		@unlink( self::device_index_path( $device_uuid ) );
		return array( 'deleted'=>$deleted, 'deleted_artifacts'=>$count, 'device_id'=>$device_uuid );
	}

	public static function cleanup(): int {
		if ( ! self::ensure() ) { return 0; }
		$count = 0; $cut = time() - self::TTL;
		$known = array();
		foreach ( glob( trailingslashit( self::root() ) . '*.json' ) ?: array() as $meta_path ) {
			$meta = json_decode( (string) @file_get_contents( $meta_path ), true );
			$id = is_array( $meta ) ? (string) ( $meta['artifact_id'] ?? '' ) : '';
			if ( ! preg_match( '/^[a-f0-9]{32}$/', $id ) ) { if ( @filemtime( $meta_path ) < $cut ) { @unlink( $meta_path ); } continue; }
			$known[$id] = true;
			$mtime = (int) ( @filemtime( $meta_path ) ?: 0 );
			if ( $mtime < $cut ) { self::unlink_artifact( $id, $meta ); $count++; }
		}
		foreach ( array( 'png', 'jpg', 'jpeg', 'webp', 'webm', 'trace' ) as $ext ) {
			foreach ( glob( trailingslashit( self::root() ) . '*.' . $ext ) ?: array() as $path ) {
				$id = pathinfo( $path, PATHINFO_FILENAME );
				if ( isset( $known[$id] ) || @filemtime( $path ) >= $cut ) { continue; }
				if ( @unlink( $path ) ) { $count++; }
			}
		}
		return $count;
	}

	private static function signed_url( string $id ): string {
		$expires = time() + self::TTL;
		$sig = hash_hmac( 'sha256', $id . '|' . $expires, PRSTUDIO_UC_Auth::signing_secret() );
		return add_query_arg( array( 'expires'=>$expires, 'sig'=>$sig ), rest_url( 'prstudio-unified/v1/artifact/screenshot/' . $id ) );
	}

	public static function matches_observation( string $id, string $task_id, string $device_uuid, array $image ): bool {
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $id ) ) { return false; }
		$meta = self::read_meta( $id );
		return is_array( $meta ) && 'local_playwright_observe' === ( $meta['capture_mode'] ?? '' )
			&& $task_id === ( $meta['task_id'] ?? '' ) && $device_uuid === ( $meta['device_uuid'] ?? '' )
			&& 'image/png' === ( $meta['mime_type'] ?? '' ) && ( $meta['bytes'] ?? null ) === $image['bytes']
			&& hash_equals( (string) ( $meta['sha256'] ?? '' ), (string) $image['sha256'] );
	}

	public static function read_for_mcp( string $artifact_id, int $max_bytes = 8388608, ?callable $authorize = null ) {
		$id = strtolower( trim( $artifact_id ) );
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $id ) ) { return new WP_Error( 'prstudio_artifact_id', 'Screenshot artifact id non valido.', array( 'status'=>400 ) ); }
		$max_bytes = max( 1, min( self::MAX_BYTES, $max_bytes ) );
		$meta = self::read_meta( $id );
		if ( $authorize && ( !$meta || !$authorize( $meta ) ) ) return new WP_Error( 'prstudio_artifact_mcp_owner', 'The artifact is not bound to a task owned by this request.', array('status'=>403) );
		$path = self::image_path_from_meta( $id, $meta );
		$meta_path = self::meta_path_id( $id );
		if ( ! is_file( $path ) || ! is_file( $meta_path ) || ! is_array( $meta ) ) { return new WP_Error( 'prstudio_artifact_missing', 'Screenshot non trovato.', array( 'status'=>404 ) ); }
		$mtime = @filemtime( $path );
		if ( false === $mtime || $mtime < time() - self::TTL - 60 ) { return new WP_Error( 'prstudio_artifact_expired', 'Screenshot scaduto.', array( 'status'=>410 ) ); }
		$size = @filesize( $path );
		if ( false === $size || $size < 1 || $size > $max_bytes ) { return new WP_Error( 'prstudio_artifact_mcp_size', 'Screenshot oltre il budget MCP.', array( 'status'=>413, 'bytes'=>(int) $size, 'max_bytes'=>$max_bytes ) ); }
		$raw = @file_get_contents( $path );
		$info = is_string( $raw ) ? @getimagesizefromstring( $raw ) : false;
		if ( false === $info || strlen( $raw ) !== (int) $size || $info['mime'] !== ( $meta['mime_type'] ?? null ) ) { return new WP_Error( 'prstudio_artifact_mcp_read', 'Screenshot non leggibile o non valido.', array( 'status'=>500 ) ); }
		if ( ! hash_equals( (string) ( $meta['sha256'] ?? '' ), hash( 'sha256', $raw ) ) ) { return new WP_Error( 'prstudio_artifact_integrity', 'Integrità screenshot non verificata.', array( 'status'=>409 ) ); }
		$mime = (string) ( $meta['mime_type'] ?? self::mime_for_extension( pathinfo( $path, PATHINFO_EXTENSION ) ) );
		return array( 'artifact_id'=>$id, 'mime_type'=>$mime, 'bytes'=>(int) $size, 'sha256'=>$meta['sha256'],
			'width'=>$info[0], 'height'=>$info[1], 'task_id'=>(string)($meta['task_id']??''), 'device_uuid'=>(string)($meta['device_uuid']??''), 'raw'=>$raw );
	}

	public static function read_attachment_image( int $id, string $variant = 'original' ) {
		$post = get_post( $id );
		if ( !$post || $post->post_type !== 'attachment' || ! wp_attachment_is_image( $post ) ) {
			return new WP_Error( 'prstudio_media_image_missing', 'The attachment is not an available image.', array( 'status'=>404 ) );
		}
		$parent = $post->post_parent ? get_post( $post->post_parent ) : null;
		if ( $post->post_status === 'trash' || ( get_post_status( $post ) !== 'publish' && !current_user_can( 'read_post', $id ) ) || ( $parent && post_password_required( $parent ) ) ) {
			return new WP_Error( 'prstudio_media_image_forbidden', 'The attachment is not accessible in this authorization context.', array( 'status'=>403 ) );
		}
		$uploads = wp_get_upload_dir();
		$root = realpath( $uploads['basedir'] ?? '' );
		$file = wp_get_original_image_path( $id, true );
		if ( $variant==='preview' ) {
			$attached=get_attached_file($id,true);
			$size=image_get_intermediate_size($id,'large');
			$file=$attached && !empty($size['file'])?dirname($attached).DIRECTORY_SEPARATOR.basename($size['file']):$attached;
		}
		$path = $file ? realpath( $file ) : false;
		if ( !$root || !$path || !str_starts_with( wp_normalize_path( $path ), trailingslashit( wp_normalize_path( $root ) ) ) || !is_readable( $path ) || !is_file( $path ) ) {
			return new WP_Error( 'prstudio_media_image_storage_unavailable', 'The original image is not readable from the site uploads store.', array( 'status'=>404 ) );
		}
		$bytes = @filesize( $path );
		if ( !$bytes || $bytes > self::MAX_BYTES ) return new WP_Error( 'prstudio_media_image_size', 'The image exceeds the inline image budget.', array( 'status'=>413, 'attachment_id'=>$id,'variant'=>$variant,'bytes'=>$bytes, 'max_bytes'=>self::MAX_BYTES ) );
		$raw = @file_get_contents( $path, false, null, 0, self::MAX_BYTES + 1 );
		$info = is_string( $raw ) && strlen( $raw ) === $bytes ? @getimagesizefromstring( $raw ) : false;
		if ( !$info || !in_array( $info['mime'], array('image/jpeg','image/png','image/webp'),true ) || $info[0] * $info[1] > 60000000 ) {
			return new WP_Error( 'prstudio_media_image_format', 'The inline renderer supports bounded JPEG, PNG and WebP images.', array( 'status'=>415 ) );
		}
		return array( 'attachment_id'=>$id, 'variant'=>$variant,'sha256'=>hash( 'sha256', $raw ), 'bytes'=>$bytes, 'mime_type'=>$info['mime'], 'width'=>$info[0], 'height'=>$info[1], 'raw'=>$raw );
	}

	public static function serve( WP_REST_Request $request ) {
		$id = strtolower( sanitize_key( (string) $request['id'] ) );
		$expires = absint( $request->get_param( 'expires' ) );
		$sig = sanitize_text_field( (string) $request->get_param( 'sig' ) );
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $id ) || $expires < time() || $expires > time() + self::TTL + 60 || ! hash_equals( hash_hmac( 'sha256', $id . '|' . $expires, PRSTUDIO_UC_Auth::signing_secret() ), $sig ) ) {
			return new WP_Error( 'prstudio_artifact_forbidden', 'Collegamento screenshot scaduto o non valido.', array( 'status'=>403 ) );
		}
		$meta = self::read_meta( $id );
		$path = self::image_path_from_meta( $id, $meta );
		if ( ! is_file( $path ) ) { return new WP_Error( 'prstudio_artifact_missing', 'Screenshot non trovato.', array( 'status'=>404 ) ); }
		$mime = is_array( $meta ) ? (string) ( $meta['mime_type'] ?? '' ) : '';
		$evidence = in_array($mime,array('video/webm','application/json'),true);
		if (in_array(pathinfo($path,PATHINFO_EXTENSION),array('webm','trace'),true) && (!$evidence||!hash_equals((string)($meta['sha256']??''),(string)@hash_file('sha256',$path)))) return new WP_Error('prstudio_artifact_integrity','Evidence integrity check failed.',array('status'=>409));
		if ( ! in_array( $mime, array( 'image/png', 'image/jpeg', 'image/webp', 'video/webm', 'application/json' ), true ) ) { $mime = self::mime_for_extension( pathinfo( $path, PATHINFO_EXTENSION ) ); }
		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; sandbox" );
		header( 'Content-Type: ' . $mime );
		header( 'Content-Length: ' . filesize( $path ) );
		header( $evidence ? 'Content-Disposition: attachment; filename="rpsuite-evidence.' . ('application/json'===$mime?'json':'webm') . '"' : 'Content-Disposition: inline; filename="prstudio-screenshot.' . self::extension_for_mime( $mime ) . '"' );
		readfile( $path );
		exit;
	}
	/** Purge all ephemeral screenshot artifacts after verified completion. */
	public static function purge_all(): int {
		$root = self::root();
		$count = 0;
		if ( is_dir( $root ) ) {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $it as $file ) { if ( $file->isFile() || $file->isLink() ) { if ( @unlink( $file->getPathname() ) ) { $count++; } } elseif ( $file->isDir() ) { @rmdir( $file->getPathname() ); } }
			PRSTUDIO_UC_Storage::remove_tree_ephemeral( $root );
		}
		return $count;
	}

}
