<?php
namespace MMAF\DataEngine\REST;

use MMAF\DataEngine\Services\Push\Config;
use MMAF\DataEngine\Services\Push\Devices;
use MMAF\DataEngine\Services\Push\Preferences;
use MMAF\DataEngine\Services\Push\Queue;
use MMAF\DataEngine\Services\Push\Worker;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * mma-future/v1/notifications/push: the signed-in reader's devices and settings, plus two routes the service worker calls
 * without a session (a tap on a notification, and an endpoint the push service rotated), each proven by what it carries.
 */
final class PushController extends \WP_REST_Controller {
	public function __construct() { $this->namespace = RestServiceProvider::NAMESPACE; $this->rest_base = 'notifications/push'; }

	public function register_routes(): void {
		$private = array( $this, 'private_permission' );
		register_rest_route( $this->namespace, '/' . $this->rest_base, array( 'methods' => \WP_REST_Server::READABLE, 'callback' => array( $this, 'state' ), 'permission_callback' => $private ) );
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/subscriptions', array(
			array( 'methods' => \WP_REST_Server::CREATABLE, 'callback' => array( $this, 'subscribe' ), 'permission_callback' => $private ),
			array( 'methods' => \WP_REST_Server::DELETABLE, 'callback' => array( $this, 'unsubscribe' ), 'permission_callback' => $private ),
		) );
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/preferences', array( 'methods' => \WP_REST_Server::CREATABLE, 'callback' => array( $this, 'preferences' ), 'permission_callback' => $private ) );
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/test', array( 'methods' => \WP_REST_Server::CREATABLE, 'callback' => array( $this, 'test' ), 'permission_callback' => $private ) );
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/clicked', array( 'methods' => \WP_REST_Server::CREATABLE, 'callback' => array( $this, 'clicked' ), 'permission_callback' => array( $this, 'public_permission' ) ) );
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/rotate', array( 'methods' => \WP_REST_Server::CREATABLE, 'callback' => array( $this, 'rotate' ), 'permission_callback' => array( $this, 'public_permission' ) ) );
	}

	public function private_permission(): bool { return is_user_logged_in() && Config::feature_enabled(); }
	public function public_permission(): bool { return Config::feature_enabled(); }

	public function state(): \WP_REST_Response {
		$id = get_current_user_id();
		return $this->response( array( 'public_key' => Config::public_key(), 'preferences' => Preferences::get( $id ), 'devices' => ( new Devices() )->listing( $id ) ) );
	}

	public function subscribe( \WP_REST_Request $r ) {
		try {
			$saved = ( new Devices() )->save( get_current_user_id(), $this->text( $r, 'endpoint' ), $this->text( $r, 'p256dh' ), $this->text( $r, 'auth' ), $this->text( $r, 'platform' ), $this->text( $r, 'browser' ) );
			return $this->response( $saved + array( 'preferences' => Preferences::get( get_current_user_id() ) ) );
		} catch ( \InvalidArgumentException $e ) { return new \WP_Error( 'mmaf_push_subscription', $e->getMessage(), array( 'status' => 400 ) ); }
	}

	public function unsubscribe( \WP_REST_Request $r ): \WP_REST_Response {
		( new Devices() )->forget( get_current_user_id(), $this->text( $r, 'endpoint' ) );
		return $this->response( array( 'ok' => true ) );
	}

	public function preferences( \WP_REST_Request $r ): \WP_REST_Response {
		$changes = array_intersect_key( (array) $r->get_json_params(), array_flip( Config::GROUPS ) );
		return $this->response( array( 'preferences' => Preferences::update( get_current_user_id(), $changes ) ) );
	}

	/** At most three test pushes per reader in ten minutes. */
	public function test() {
		$key = 'mmaf_push_test_' . get_current_user_id();
		$count = (int) get_transient( $key );
		if ( $count >= 3 ) { return new \WP_Error( 'mmaf_push_test_limit', 'You’ve sent a few tests already. Try again in a few minutes.', array( 'status' => 429 ) ); }
		set_transient( $key, $count + 1, 10 * MINUTE_IN_SECONDS );
		$result = ( new Worker() )->send_test( get_current_user_id() );
		if ( 'sent' === $result['status'] ) { return $this->response( array( 'message' => 'Sent. It should appear on this device in a few seconds.' ) + $result ); }
		$messages = array( 'no_device' => 'Turn on push for this device first.', 'staging_recipient_blocked' => 'On staging only the test group receives push notifications.' );
		return new \WP_Error( 'mmaf_push_test_failed', $messages[ $result['error'] ?? '' ] ?? 'The push service did not accept the test. Try again in a moment.', array( 'status' => 400 ) );
	}

	public function clicked( \WP_REST_Request $r ): \WP_REST_Response {
		( new Queue() )->clicked( absint( $r->get_param( 'id' ) ), $this->text( $r, 'sig' ) );
		return $this->response( array( 'ok' => true ) );
	}

	public function rotate( \WP_REST_Request $r ) {
		try {
			$ok = ( new Devices() )->rotate( $this->text( $r, 'old_endpoint' ), $this->text( $r, 'endpoint' ), $this->text( $r, 'p256dh' ), $this->text( $r, 'auth' ) );
			return $this->response( array( 'ok' => $ok ) );
		} catch ( \InvalidArgumentException $e ) { return new \WP_Error( 'mmaf_push_subscription', $e->getMessage(), array( 'status' => 400 ) ); }
	}

	private function text( \WP_REST_Request $r, string $name ): string { $value = $r->get_param( $name ); return is_scalar( $value ) ? trim( (string) $value ) : ''; }
	private function response( $data ): \WP_REST_Response { $response = new \WP_REST_Response( $data, 200 ); $response->header( 'Cache-Control', 'no-store, private, max-age=0' ); return $response; }
}
