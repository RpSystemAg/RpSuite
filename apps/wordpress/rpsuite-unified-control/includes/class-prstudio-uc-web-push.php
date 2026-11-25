<?php

if ( ! defined( 'ABSPATH' ) && ! defined( 'PRSTUDIO_UC_TESTING' ) ) { exit; }

/**
 * Minimal RFC 8292 VAPID wake transport for Chrome extension MV3 workers.
 *
 * The push contains no task payload. It is only a wake signal; the extension
 * wakes, authenticates with its paired device token, then claims durable work
 * from /tasks/next. This keeps Browser task data on the normal authenticated
 * control-plane channel and lets Chrome suspend the worker freely while idle.
 */
final class PRSTUDIO_UC_Web_Push {
	public const VERSION = '2.0.0';
	private const KEY_OPTION = 'prstudio_uc_web_push_vapid_v1';
	private const SUBSCRIPTIONS_OPTION = 'prstudio_uc_web_push_subscriptions_v1';
	private const FCM_HOST = 'fcm.googleapis.com';

	private static function b64url( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}

	private static function normalize_scalar( $value, int $max = 4096 ): string {
		$value = is_scalar( $value ) ? (string) $value : '';
		return substr( trim( $value ), 0, $max );
	}

	private static function endpoint_allowed( string $endpoint ): bool {
		$parts = wp_parse_url( $endpoint );
		if ( ! is_array( $parts ) ) { return false; }
		if ( 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) ) { return false; }
		$host = strtolower( rtrim( (string) ( $parts['host'] ?? '' ), '.' ) );
		return self::FCM_HOST === $host;
	}

	private static function generate_keys(): array {
		if ( ! function_exists( 'openssl_pkey_new' ) || ! defined( 'OPENSSL_KEYTYPE_EC' ) ) {
			return array( 'ok'=>false, 'error'=>'openssl_ec_unavailable' );
		}
		$key = openssl_pkey_new( array( 'private_key_type'=>OPENSSL_KEYTYPE_EC, 'curve_name'=>'prime256v1' ) );
		if ( false === $key ) { return array( 'ok'=>false, 'error'=>'vapid_key_generation_failed' ); }
		$private_pem = '';
		if ( ! openssl_pkey_export( $key, $private_pem ) || '' === $private_pem ) {
			return array( 'ok'=>false, 'error'=>'vapid_private_export_failed' );
		}
		$details = openssl_pkey_get_details( $key );
		$x = is_array( $details ) ? (string) ( $details['ec']['x'] ?? '' ) : '';
		$y = is_array( $details ) ? (string) ( $details['ec']['y'] ?? '' ) : '';
		if ( 32 !== strlen( $x ) || 32 !== strlen( $y ) ) {
			return array( 'ok'=>false, 'error'=>'vapid_public_coordinates_invalid' );
		}
		return array(
			'ok'=>true,
			'private_pem'=>$private_pem,
			'public_key'=>self::b64url( "\x04" . $x . $y ),
			'created_gmt'=>gmdate( 'c' ),
		);
	}

	private static function key_material(): array {
		$stored = get_option( self::KEY_OPTION, array() );
		if ( is_array( $stored ) && ! empty( $stored['private_pem'] ) && preg_match( '/^[A-Za-z0-9_-]{80,120}$/', (string) ( $stored['public_key'] ?? '' ) ) ) {
			return $stored + array( 'ok'=>true );
		}
		$generated = self::generate_keys();
		if ( empty( $generated['ok'] ) ) { return $generated; }
		update_option( self::KEY_OPTION, array(
			'private_pem'=>(string) $generated['private_pem'],
			'public_key'=>(string) $generated['public_key'],
			'created_gmt'=>(string) $generated['created_gmt'],
		), false );
		return $generated;
	}

	public static function public_config( string $device_uuid = '' ): array {
		$keys = self::key_material();
		$registered = '' !== $device_uuid && null !== self::subscription( $device_uuid );
		return array(
			'enabled'=>! empty( $keys['ok'] ),
			'version'=>self::VERSION,
			'provider'=>'web_push_vapid',
			'public_key'=>! empty( $keys['ok'] ) ? (string) $keys['public_key'] : '',
			'user_visible_only'=>false,
			'silent_push_min_chrome'=>121,
			'subscription_registered'=>$registered,
			'error'=>empty( $keys['ok'] ) ? (string) ( $keys['error'] ?? 'vapid_unavailable' ) : '',
		);
	}

	private static function subscriptions(): array {
		$rows = get_option( self::SUBSCRIPTIONS_OPTION, array() );
		return is_array( $rows ) ? $rows : array();
	}

	public static function subscription( string $device_uuid ): ?array {
		$device_uuid = sanitize_text_field( $device_uuid );
		if ( '' === $device_uuid ) { return null; }
		$rows = self::subscriptions();
		$row = $rows[ $device_uuid ] ?? null;
		return is_array( $row ) ? $row : null;
	}

	public static function store_subscription( string $device_uuid, array $subscription ): array {
		$device_uuid = sanitize_text_field( $device_uuid );
		$endpoint = self::normalize_scalar( $subscription['endpoint'] ?? '', 4096 );
		if ( '' === $device_uuid || ! self::endpoint_allowed( $endpoint ) ) {
			return array( 'ok'=>false, 'error'=>'push_subscription_endpoint_not_allowed' );
		}
		$keys = is_array( $subscription['keys'] ?? null ) ? $subscription['keys'] : array();
		$clean = array(
			'endpoint'=>$endpoint,
			'expirationTime'=>isset( $subscription['expirationTime'] ) && is_numeric( $subscription['expirationTime'] ) ? (int) $subscription['expirationTime'] : null,
			'keys'=>array(
				'p256dh'=>self::normalize_scalar( $keys['p256dh'] ?? '', 512 ),
				'auth'=>self::normalize_scalar( $keys['auth'] ?? '', 512 ),
			),
			'updated_gmt'=>gmdate( 'c' ),
		);
		$rows = self::subscriptions();
		$rows[ $device_uuid ] = $clean;
		update_option( self::SUBSCRIPTIONS_OPTION, $rows, false );
		return array( 'ok'=>true, 'registered'=>true, 'endpoint_host'=>self::FCM_HOST );
	}

	public static function remove_subscription( string $device_uuid ): array {
		$device_uuid = sanitize_text_field( $device_uuid );
		$rows = self::subscriptions();
		$existed = isset( $rows[ $device_uuid ] );
		unset( $rows[ $device_uuid ] );
		update_option( self::SUBSCRIPTIONS_OPTION, $rows, false );
		return array( 'ok'=>true, 'removed'=>$existed );
	}

	private static function der_length( string $der, int &$offset ): int {
		if ( $offset >= strlen( $der ) ) { throw new RuntimeException( 'DER length truncated' ); }
		$first = ord( $der[ $offset++ ] );
		if ( 0 === ( $first & 0x80 ) ) { return $first; }
		$count = $first & 0x7f;
		if ( $count < 1 || $count > 4 || $offset + $count > strlen( $der ) ) { throw new RuntimeException( 'DER length invalid' ); }
		$length = 0;
		for ( $i = 0; $i < $count; $i++ ) { $length = ( $length << 8 ) | ord( $der[ $offset++ ] ); }
		return $length;
	}

	private static function der_integer( string $der, int &$offset, int $size ): string {
		if ( $offset >= strlen( $der ) || 0x02 !== ord( $der[ $offset++ ] ) ) { throw new RuntimeException( 'DER integer missing' ); }
		$length = self::der_length( $der, $offset );
		if ( $length < 1 || $offset + $length > strlen( $der ) ) { throw new RuntimeException( 'DER integer truncated' ); }
		$value = substr( $der, $offset, $length );
		$offset += $length;
		$value = ltrim( $value, "\x00" );
		if ( strlen( $value ) > $size ) { $value = substr( $value, -$size ); }
		return str_pad( $value, $size, "\x00", STR_PAD_LEFT );
	}

	private static function der_to_jose( string $der, int $part_size = 32 ): string {
		$offset = 0;
		if ( '' === $der || 0x30 !== ord( $der[ $offset++ ] ) ) { throw new RuntimeException( 'DER sequence missing' ); }
		$sequence_length = self::der_length( $der, $offset );
		if ( $sequence_length < 1 || $offset + $sequence_length > strlen( $der ) ) { throw new RuntimeException( 'DER sequence truncated' ); }
		$r = self::der_integer( $der, $offset, $part_size );
		$s = self::der_integer( $der, $offset, $part_size );
		return $r . $s;
	}

	private static function vapid_subject(): string {
		$home = function_exists( 'home_url' ) ? (string) home_url( '/' ) : '';
		if ( preg_match( '#^https?://#i', $home ) ) { return $home; }
		return 'mailto:wordpress@localhost';
	}

	private static function vapid_headers( string $endpoint ): array {
		$keys = self::key_material();
		if ( empty( $keys['ok'] ) ) { return array( 'ok'=>false, 'error'=>(string) ( $keys['error'] ?? 'vapid_unavailable' ) ); }
		$parts = wp_parse_url( $endpoint );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( 'https' !== $scheme || '' === $host ) { return array( 'ok'=>false, 'error'=>'push_endpoint_invalid' ); }
		$port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
		$audience = $scheme . '://' . $host . $port;
		$header = self::b64url( wp_json_encode( array( 'typ'=>'JWT', 'alg'=>'ES256' ), JSON_UNESCAPED_SLASHES ) );
		$claims = self::b64url( wp_json_encode( array( 'aud'=>$audience, 'exp'=>time() + 12 * HOUR_IN_SECONDS, 'sub'=>self::vapid_subject() ), JSON_UNESCAPED_SLASHES ) );
		$unsigned = $header . '.' . $claims;
		$der = '';
		$private = openssl_pkey_get_private( (string) $keys['private_pem'] );
		if ( false === $private || ! openssl_sign( $unsigned, $der, $private, OPENSSL_ALGO_SHA256 ) ) {
			return array( 'ok'=>false, 'error'=>'vapid_signature_failed' );
		}
		try { $signature = self::b64url( self::der_to_jose( $der, 32 ) ); }
		catch ( Throwable $error ) { return array( 'ok'=>false, 'error'=>'vapid_signature_encoding_failed' ); }
		$jwt = $unsigned . '.' . $signature;
		return array(
			'ok'=>true,
			'headers'=>array(
				'Authorization'=>'vapid t=' . $jwt . ', k=' . (string) $keys['public_key'],
				'TTL'=>'60',
				'Urgency'=>'high',
				'Content-Length'=>'0',
			),
		);
	}

	public static function wake( string $device_uuid ): array {
		$device_uuid = sanitize_text_field( $device_uuid );
		$subscription = self::subscription( $device_uuid );
		if ( ! is_array( $subscription ) ) { return array( 'ok'=>false, 'attempted'=>false, 'reason'=>'no_subscription' ); }
		$endpoint = self::normalize_scalar( $subscription['endpoint'] ?? '', 4096 );
		if ( ! self::endpoint_allowed( $endpoint ) ) {
			self::remove_subscription( $device_uuid );
			return array( 'ok'=>false, 'attempted'=>false, 'reason'=>'subscription_endpoint_rejected' );
		}
		$vapid = self::vapid_headers( $endpoint );
		if ( empty( $vapid['ok'] ) ) { return array( 'ok'=>false, 'attempted'=>false, 'reason'=>(string) ( $vapid['error'] ?? 'vapid_unavailable' ) ); }
		$response = wp_remote_post( $endpoint, array(
			'headers'=>(array) $vapid['headers'],
			'body'=>'',
			'timeout'=>5,
			'redirection'=>0,
			'blocking'=>true,
			'sslverify'=>true,
			'data_format'=>'body',
		) );
		if ( is_wp_error( $response ) ) {
			return array( 'ok'=>false, 'attempted'=>true, 'reason'=>'push_transport_error', 'code'=>$response->get_error_code() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( in_array( $status, array( 404, 410 ), true ) ) {
			self::remove_subscription( $device_uuid );
			return array( 'ok'=>false, 'attempted'=>true, 'reason'=>'subscription_expired', 'status'=>$status, 'subscription_removed'=>true );
		}
		return array( 'ok'=>$status >= 200 && $status < 300, 'attempted'=>true, 'status'=>$status, 'reason'=>$status >= 200 && $status < 300 ? 'push_accepted' : 'push_rejected' );
	}
}
