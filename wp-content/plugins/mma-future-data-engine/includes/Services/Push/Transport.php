<?php
namespace MMAF\DataEngine\Services\Push;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Posts one encrypted message to one device's push service.
 *
 * Answers: 'sent'; 'gone' (404/410: the subscription no longer exists); 'retry' (429/5xx/network: try again later);
 * 'failed' (anything else). Local and development sites never make a request: deliveries land in the
 * mmaf_push_fake_outbox option.
 */
final class Transport {
	private array $tokens = array();

	/**
	 * @param array  $device  A row of the devices table.
	 * @param string $payload The JSON the service worker reads.
	 * @param int    $ttl     Seconds the push service may hold it for an offline device.
	 * @return array{status:string,http_code:int,error?:string,retry_after?:int}
	 */
	public function send( array $device, string $payload, int $ttl, string $urgency = 'normal', string $topic = '' ): array {
		$override = apply_filters( 'mmaf_push_transport', null, $device, $payload, $ttl, $urgency );
		if ( is_array( $override ) ) { return $override; }
		$endpoint = (string) $device['endpoint'];
		if ( ! Config::endpoint_allowed( $endpoint ) ) { return array( 'status' => 'gone', 'http_code' => 0, 'error' => 'endpoint_not_allowed' ); }
		if ( Config::fake_transport() ) {
			$outbox   = get_option( 'mmaf_push_fake_outbox', array() );
			$outbox[] = array( 'user_id' => (int) $device['user_id'], 'device' => (string) $device['endpoint_hash'], 'payload' => json_decode( $payload, true ), 'ttl' => $ttl, 'urgency' => $urgency, 'created_at' => gmdate( 'c' ) );
			update_option( 'mmaf_push_fake_outbox', array_slice( $outbox, -100 ), false );
			return array( 'status' => 'sent', 'http_code' => 201 );
		}
		try {
			$body = WebPush::encrypt( $payload, (string) $device['p256dh'], (string) $device['auth'] );
			$headers = array(
				'Authorization'    => $this->authorization( $endpoint ),
				'Content-Type'     => 'application/octet-stream',
				'Content-Encoding' => 'aes128gcm',
				'TTL'              => (string) max( 0, min( $ttl, 28 * DAY_IN_SECONDS ) ),
				'Urgency'          => in_array( $urgency, array( 'very-low', 'low', 'normal', 'high' ), true ) ? $urgency : 'normal',
			);
			// A topic lets the push service replace a message still waiting for an offline device with a newer one.
			if ( preg_match( '/^[A-Za-z0-9_-]{1,32}$/', $topic ) ) { $headers['Topic'] = $topic; }
		} catch ( \Throwable $e ) {
			return array( 'status' => 'gone', 'http_code' => 0, 'error' => 'encrypt: ' . substr( $e->getMessage(), 0, 100 ) );
		}
		// wp_safe_remote_post refuses private and loopback addresses, a second guard behind the host allowlist.
		$response = wp_safe_remote_post( $endpoint, array( 'headers' => $headers, 'body' => $body, 'timeout' => 10, 'redirection' => 0, 'data_format' => 'body' ) );
		if ( is_wp_error( $response ) ) { return array( 'status' => 'retry', 'http_code' => 0, 'error' => substr( $response->get_error_message(), 0, 120 ), 'retry_after' => 300 ); }
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) { return array( 'status' => 'sent', 'http_code' => $code ); }
		$error = trim( 'http_' . $code . ' ' . substr( wp_strip_all_tags( (string) wp_remote_retrieve_body( $response ) ), 0, 100 ) );
		if ( 404 === $code || 410 === $code ) { return array( 'status' => 'gone', 'http_code' => $code, 'error' => $error ); }
		if ( 429 === $code || $code >= 500 ) {
			$after = (int) wp_remote_retrieve_header( $response, 'retry-after' );
			return array( 'status' => 'retry', 'http_code' => $code, 'error' => $error, 'retry_after' => $after > 0 ? min( $after, 6 * HOUR_IN_SECONDS ) : 300 );
		}
		return array( 'status' => 'failed', 'http_code' => $code, 'error' => $error );
	}

	/** One VAPID token per push service per run, valid for 12 hours (services accept up to 24). */
	private function authorization( string $endpoint ): string {
		$audience = WebPush::audience( $endpoint );
		if ( ! isset( $this->tokens[ $audience ] ) ) {
			$this->tokens[ $audience ] = WebPush::vapid_authorization( $audience, Config::subject(), time() + 12 * HOUR_IN_SECONDS, Config::public_key(), Config::private_key() );
		}
		return $this->tokens[ $audience ];
	}
}
