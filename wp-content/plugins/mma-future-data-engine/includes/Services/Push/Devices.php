<?php
namespace MMAF\DataEngine\Services\Push;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** The browsers and installed sites a reader turned push on for. One row per push endpoint; the endpoint belongs to whoever subscribed it last. */
final class Devices {
	private const PLATFORMS = array( 'android', 'ios', 'desktop', 'other' );
	private const BROWSERS = array( 'chrome', 'safari', 'firefox', 'edge', 'samsung', 'opera', 'other' );

	private array $t;
	public function __construct() { $this->t = Schema::tables(); }

	public static function hash( string $endpoint ): string { return hash( 'sha256', $endpoint ); }

	/**
	 * Saves the subscription the browser handed over. Validated before storing, because the worker will post to it.
	 *
	 * @return array{device:string} The endpoint hash, which the browser keeps in a cookie so signing out can forget this device.
	 */
	public function save( int $user_id, string $endpoint, string $p256dh, string $auth, string $platform = '', string $browser = '' ): array {
		global $wpdb;
		$endpoint = trim( $endpoint );
		if ( strlen( $endpoint ) > 2000 || ! Config::endpoint_allowed( $endpoint ) ) { throw new \InvalidArgumentException( 'This browser’s push service is not supported.' ); }
		try {
			$key = WebPush::b64u_decode( $p256dh ); $secret = WebPush::b64u_decode( $auth );
		} catch ( \Throwable $e ) { throw new \InvalidArgumentException( 'The subscription keys are not valid.' ); }
		if ( 65 !== strlen( $key ) || "\x04" !== $key[0] || 16 !== strlen( $secret ) ) { throw new \InvalidArgumentException( 'The subscription keys are not valid.' ); }
		$now  = gmdate( 'Y-m-d H:i:s' );
		$hash = self::hash( $endpoint );
		$platform = in_array( $platform, self::PLATFORMS, true ) ? $platform : 'other';
		$browser  = in_array( $browser, self::BROWSERS, true ) ? $browser : 'other';
		$wpdb->query( $wpdb->prepare(
			"INSERT INTO {$this->t['devices']} (user_id,endpoint,endpoint_hash,p256dh,auth,key_id,platform,browser,status,fail_count,last_error,created_at,updated_at,last_seen_at) VALUES (%d,%s,%s,%s,%s,%s,%s,%s,'active',0,NULL,%s,%s,%s)
			ON DUPLICATE KEY UPDATE created_at=IF(user_id=VALUES(user_id) AND status='active',created_at,VALUES(created_at)),user_id=VALUES(user_id),endpoint=VALUES(endpoint),p256dh=VALUES(p256dh),auth=VALUES(auth),key_id=VALUES(key_id),platform=VALUES(platform),browser=VALUES(browser),status='active',fail_count=0,last_error=NULL,updated_at=VALUES(updated_at),last_seen_at=VALUES(last_seen_at)",
			$user_id, $endpoint, $hash, WebPush::b64u_encode( $key ), WebPush::b64u_encode( $secret ), Config::key_id(), $platform, $browser, $now, $now, $now
		) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->trim( $user_id );
		return array( 'device' => $hash );
	}

	/** Replaces an endpoint the push service rotated. Knowing the old endpoint is the proof: it is a long random URL only the browser and this site hold. */
	public function rotate( string $old_endpoint, string $endpoint, string $p256dh, string $auth ): bool {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT user_id,platform,browser FROM {$this->t['devices']} WHERE endpoint_hash=%s AND status='active'", self::hash( trim( $old_endpoint ) ) ), ARRAY_A );
		if ( ! $row ) { return false; }
		$this->save( (int) $row['user_id'], $endpoint, $p256dh, $auth, (string) $row['platform'], (string) $row['browser'] );
		if ( self::hash( trim( $old_endpoint ) ) !== self::hash( trim( $endpoint ) ) ) { $this->forget_hash( self::hash( trim( $old_endpoint ) ) ); }
		return true;
	}

	public function forget( int $user_id, string $endpoint ): void {
		global $wpdb;
		$wpdb->delete( $this->t['devices'], array( 'user_id' => $user_id, 'endpoint_hash' => self::hash( trim( $endpoint ) ) ) );
	}

	public function forget_hash( string $hash ): void {
		global $wpdb;
		if ( preg_match( '/^[a-f0-9]{64}$/', $hash ) ) { $wpdb->delete( $this->t['devices'], array( 'endpoint_hash' => $hash ) ); }
	}

	public function forget_user( int $user_id ): void {
		global $wpdb;
		$wpdb->delete( $this->t['devices'], array( 'user_id' => $user_id ) );
	}

	/** Devices that can receive a push now. A device subscribed under an earlier key pair is retired: it can no longer be reached. */
	public function active( int $user_id ): array {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$this->t['devices']} SET status='expired',last_error='key_changed',updated_at=UTC_TIMESTAMP() WHERE user_id=%d AND status='active' AND key_id<>%s", $user_id, Config::key_id() ) );
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->t['devices']} WHERE user_id=%d AND status='active' ORDER BY id", $user_id ), ARRAY_A ) ?: array();
	}

	/** For the account page: what each device is and when it last received something. Never the endpoint itself. */
	public function listing( int $user_id ): array {
		return array_map( static fn( array $d ): array => array( 'device' => $d['endpoint_hash'], 'platform' => $d['platform'], 'browser' => $d['browser'], 'created_at' => $d['created_at'], 'last_success_at' => $d['last_success_at'] ), $this->active( $user_id ) );
	}

	/** @param int[] $user_ids @return int[] Those with at least one device that can receive a push. */
	public function reachable( array $user_ids ): array {
		global $wpdb;
		$user_ids = array_values( array_unique( array_filter( array_map( 'absint', $user_ids ) ) ) );
		if ( ! $user_ids ) { return array(); }
		$found = array();
		foreach ( array_chunk( $user_ids, 500 ) as $chunk ) {
			$in = implode( ',', $chunk );
			$found = array_merge( $found, array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT user_id FROM {$this->t['devices']} WHERE status='active' AND key_id=%s AND user_id IN ($in)", Config::key_id() ) ) ?: array() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return $found;
	}

	public function delivered( int $id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$this->t['devices']} SET fail_count=0,last_error=NULL,last_success_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id=%d", $id ) );
	}

	/** The push service says this subscription is gone (404/410): the reader unsubscribed or cleared the site's data. */
	public function gone( int $id, string $error ): void {
		global $wpdb;
		$wpdb->update( $this->t['devices'], array( 'status' => 'expired', 'last_error' => substr( $error, 0, 120 ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $id ) );
	}

	/** A refusal that is not "gone". Three in a row retire the device rather than keep posting to it. */
	public function failed( int $id, string $error ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$this->t['devices']} SET fail_count=fail_count+1,last_error=%s,status=IF(fail_count>=3,'expired',status),updated_at=UTC_TIMESTAMP() WHERE id=%d", substr( $error, 0, 120 ), $id ) );
	}

	/** Keeps the newest devices within the per-reader limit. */
	private function trim( int $user_id ): void {
		global $wpdb;
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$this->t['devices']} WHERE user_id=%d AND status='active' ORDER BY COALESCE(last_seen_at,created_at) DESC,id DESC", $user_id ) ) ?: array() );
		foreach ( array_slice( $ids, Config::device_limit() ) as $id ) { $wpdb->delete( $this->t['devices'], array( 'id' => $id ) ); }
	}
}
