<?php
namespace MMAF\DataEngine\Admin;

use MMAF\DataEngine\Services\Push\Config;
use MMAF\DataEngine\Services\Push\Schema;
use MMAF\DataEngine\Services\Push\WebPush;
use MMAF\DataEngine\Services\Push\Worker;
use MMAF\DataEngine\Support\Capabilities;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The push part of MMA Future → Notifications: what keeps it off, pause, devices, what was sent and opened, a test to the admin's own devices.
 * Its forms post as "mmafc_…", so pausing push still works while an import holds the write guard.
 */
final class PushPanel {
	public static function register(): void {
		add_action( 'admin_post_mmafc_push_pause', array( self::class, 'pause' ) );
		add_action( 'admin_post_mmafc_push_test', array( self::class, 'test' ) );
	}

	public static function render(): void {
		global $wpdb;
		echo '<h2 id="push">Push notifications</h2>';
		$missing = Config::missing();
		if ( '' !== $missing ) {
			echo '<div class="notice notice-warning inline"><p>Push is off: ' . esc_html( $missing ) . '</p></div>';
			if ( ! Config::schema_ready() ) { return; }
		} elseif ( ! ( $check = WebPush::self_test( Config::public_key(), Config::private_key() ) )['ok'] ) {
			echo '<div class="notice notice-error inline"><p>This host cannot send push: ' . esc_html( implode( ', ', array_keys( array_filter( $check, static fn( $v ) => false === $v ) ) ) ) . ' failed. Run <code>wp mmaf push selftest</code>.</p></div>';
		}
		$t = Schema::tables();
		$status = sanitize_key( $_GET['mmaf_push_test'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'sent' === $status ) { echo '<div class="notice notice-success inline"><p>Test push sent to your devices.</p></div>'; }
		elseif ( $status ) { echo '<div class="notice notice-error inline"><p>Test push not sent: ' . esc_html( $status ) . '. Turn push on for your device on the account page first' . ( 'staging' === \MMAF\DataEngine\Services\Notifications\Config::environment() ? ', and make sure your address is on the staging allowlist' : '' ) . '.</p></div>'; }

		$devices = $wpdb->get_results( "SELECT platform,COUNT(*) devices,COUNT(DISTINCT user_id) readers FROM {$t['devices']} WHERE status='active' GROUP BY platform ORDER BY devices DESC", ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$readers = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT user_id) FROM {$t['devices']} WHERE status='active'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$pending = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['messages']} WHERE status IN ('pending','sending')" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$platforms = $devices ? implode( ', ', array_map( static fn( array $d ): string => esc_html( ucfirst( $d['platform'] ) ) . ' ' . (int) $d['devices'], $devices ) ) : 'none';
		echo '<p>Sending: <strong>' . ( Config::sending_paused() ? 'paused' : 'active' ) . '</strong> · Last run: ' . esc_html( (string) get_option( 'mmaf_push_worker_last_run', 'never' ) ) . ' · Waiting: ' . (int) $pending . '</p>';
		echo '<p>Readers with push: <strong>' . (int) $readers . '</strong> · Devices: ' . $platforms . ' · Transport: <strong>' . ( Config::fake_transport() ? 'fake (mmaf_push_fake_outbox)' : 'push services' ) . '</strong></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		echo '<div style="display:flex;gap:8px;flex-wrap:wrap">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="mmafc_push_pause"><input type="hidden" name="paused" value="' . ( Config::sending_paused() ? '0' : '1' ) . '">';
		wp_nonce_field( 'mmafc_push_pause' );
		submit_button( Config::sending_paused() ? 'Resume push' : 'Pause push', 'secondary', 'submit', false );
		echo '</form><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="mmafc_push_test">';
		wp_nonce_field( 'mmafc_push_test' );
		submit_button( 'Send test to my devices', 'secondary', 'submit', false, Config::feature_enabled() ? array() : array( 'disabled' => 'disabled' ) );
		echo '</form></div>';

		$labels = array( 'new_bout' => 'New fight', 'cancelled' => 'Fight off', 'postponed' => 'Postponed', 'reminder_day' => 'Day before', 'reminder_soon' => 'Starting soon', 'test' => 'Test' );
		$stats = $wpdb->get_results( "SELECT kind,COUNT(DISTINCT delivery_id) sent,COUNT(DISTINCT IF(clicked_at IS NULL,NULL,delivery_id)) opened FROM {$t['messages']} WHERE status='sent' AND sent_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 7 DAY) GROUP BY kind ORDER BY sent DESC", ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		echo '<h3>Last 7 days</h3><table class="widefat striped" style="max-width:640px"><thead><tr><th>Kind</th><th>Sent</th><th>Opened</th></tr></thead><tbody>';
		foreach ( $stats as $row ) { echo '<tr><td>' . esc_html( $labels[ $row['kind'] ] ?? $row['kind'] ) . '</td><td>' . (int) $row['sent'] . '</td><td>' . (int) $row['opened'] . ( (int) $row['sent'] ? ' (' . (int) round( 100 * $row['opened'] / $row['sent'] ) . '%)' : '' ) . '</td></tr>'; }
		if ( ! $stats ) { echo '<tr><td colspan="3">Nothing sent in the last seven days.</td></tr>'; }
		echo '</tbody></table>';

		$recent = $wpdb->get_results( "SELECT user_id,kind,title,status,error,devices_sent,send_after,sent_at FROM {$t['messages']} ORDER BY id DESC LIMIT 30", ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		echo '<h3>Latest 30</h3><table class="widefat striped"><thead><tr><th>Reader</th><th>Kind</th><th>Title</th><th>Status</th><th>Devices</th><th>Due / sent (UTC)</th></tr></thead><tbody>';
		foreach ( $recent as $row ) {
			$user = get_userdata( (int) $row['user_id'] );
			echo '<tr><td>' . ( $user ? '<a href="' . esc_url( get_edit_user_link( (int) $row['user_id'] ) ) . '">' . esc_html( $user->display_name ) . '</a>' : '#' . (int) $row['user_id'] ) . '</td><td>' . esc_html( $labels[ $row['kind'] ] ?? $row['kind'] ) . '</td><td>' . esc_html( $row['title'] ) . '</td><td>' . esc_html( $row['status'] . ( $row['error'] ? ' · ' . $row['error'] : '' ) ) . '</td><td>' . (int) $row['devices_sent'] . '</td><td>' . esc_html( (string) ( $row['sent_at'] ?: $row['send_after'] ) ) . '</td></tr>';
		}
		if ( ! $recent ) { echo '<tr><td colspan="6">No push notifications yet.</td></tr>'; }
		echo '</tbody></table>';
	}

	public static function pause(): void {
		self::authorize( 'mmafc_push_pause' );
		update_option( 'mmaf_push_paused', ! empty( $_POST['paused'] ), false ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in authorize().
		wp_safe_redirect( admin_url( 'admin.php?page=mmaf-notifications#push' ) );
		exit;
	}

	public static function test(): void {
		self::authorize( 'mmafc_push_test' );
		$result = ( new Worker() )->send_test( get_current_user_id() );
		wp_safe_redirect( add_query_arg( 'mmaf_push_test', 'sent' === $result['status'] ? 'sent' : sanitize_key( (string) ( $result['error'] ?? $result['status'] ) ), admin_url( 'admin.php?page=mmaf-notifications' ) ) . '#push' );
		exit;
	}

	private static function authorize( string $action ): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) { wp_die( 'Forbidden', '', array( 'response' => 403 ) ); }
		check_admin_referer( $action );
	}
}
