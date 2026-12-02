<?php
/**
 * Cobidesk sunucusuna giden HTTP çağrıları.
 *
 * @package Cobidesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Yalnız wp_remote_* kullanır; yanıtın durum kodunu ve Retry-After başlığını çağırana taşır.
 */
final class Cobidesk_Client {

	/**
	 * Yerel geliştirme: Cobidesk'in döndürdüğü adresin kökeni API adresine çevrilir
	 * (konteynerdeki WordPress localhost'a ulaşamaz).
	 *
	 * @param string $url      Cobidesk'in döndürdüğü adres.
	 * @param string $api_base Yeni köken.
	 * @return string
	 */
	public static function rebase( $url, $api_base ) {
		$u = wp_parse_url( $url );
		if ( ! is_array( $u ) || empty( $u['path'] ) ) {
			return $url;
		}
		$query = isset( $u['query'] ) ? '?' . $u['query'] : '';
		return rtrim( $api_base, '/' ) . $u['path'] . $query;
	}

	/**
	 * JSON gövdeli POST.
	 *
	 * @param string      $url     Hedef adres.
	 * @param array       $data    Gövde ($raw verilmezse JSON'a çevrilir).
	 * @param array       $headers Ek başlıklar.
	 * @param string|null $raw     Hazır gövde (imzalanan baytlar değişmesin diye).
	 * @param int         $timeout Saniye.
	 * @return array{ok:bool, status:int, body:array, error:string, retry_after:int|null, server_time:int|null}
	 */
	public static function post_json( $url, array $data, array $headers = array(), $raw = null, $timeout = 10 ) {
		$body = null !== $raw ? $raw : wp_json_encode( $data );
		$res  = wp_remote_post(
			$url,
			array(
				'timeout'     => $timeout,
				'redirection' => 0,
				'headers'     => array_merge( array( 'Content-Type' => 'application/json' ), $headers ),
				'body'        => $body,
			)
		);
		if ( is_wp_error( $res ) ) {
			return array(
				'ok'          => false,
				'status'      => 0,
				'body'        => array(),
				'error'       => __( 'Could not reach the Cobidesk server.', 'cobidesk' ),
				'retry_after' => null,
				'server_time' => null,
			);
		}
		$code        = (int) wp_remote_retrieve_response_code( $res );
		$json        = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		$retry_after = wp_remote_retrieve_header( $res, 'retry-after' );
		$retry_after = is_string( $retry_after ) && ctype_digit( $retry_after ) ? (int) $retry_after : null;
		$date        = wp_remote_retrieve_header( $res, 'date' );
		$server_time = is_string( $date ) && '' !== $date ? strtotime( $date ) : false;
		$server_time = false === $server_time ? null : $server_time;
		if ( $code < 200 || $code >= 300 ) {
			$message = is_array( $json ) && isset( $json['error'] ) && is_string( $json['error'] )
				? sanitize_text_field( $json['error'] )
				/* translators: %d: HTTP status code. */
				: sprintf( __( 'Cobidesk returned an error (%d).', 'cobidesk' ), $code );
			return array(
				'ok'          => false,
				'status'      => $code,
				'body'        => array(),
				'error'       => $message,
				'retry_after' => $retry_after,
				'server_time' => $server_time,
			);
		}
		return array(
			'ok'          => true,
			'status'      => $code,
			'body'        => is_array( $json ) ? $json : array(),
			'error'       => '',
			'retry_after' => null,
			'server_time' => $server_time,
		);
	}
}
