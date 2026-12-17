<?php
require __DIR__ . '/bootstrap.php';

use MMAF\DataEngine\Migrations\MigrationRunner;
use MMAF\DataEngine\Migrations\Schema as CanonicalSchema;
use MMAF\DataEngine\Services\Notifications\EventChanges;
use MMAF\DataEngine\Services\Notifications\Schema as NotificationSchema;
use MMAF\DataEngine\Services\Notifications\Subscriptions;
use MMAF\DataEngine\Services\Push\Config as PushConfig;
use MMAF\DataEngine\Services\Push\Devices;
use MMAF\DataEngine\Services\Push\Module as PushModule;
use MMAF\DataEngine\Services\Push\Preferences;
use MMAF\DataEngine\Services\Push\Queue;
use MMAF\DataEngine\Services\Push\Schema as PushSchema;
use MMAF\DataEngine\Services\Push\Sources\Fights;
use MMAF\DataEngine\Services\Push\WebPush;
use MMAF\DataEngine\Services\Push\Worker;
use MMAF\DataEngine\Services\Upcoming\Schema as CalendarSchema;

function assert_push( bool $condition, string $message ): void { if ( ! $condition ) { throw new RuntimeException( $message ); } }

/** A time zone in which it is now about the given hour, so quiet hours and the daily limit do not depend on when CI runs. */
function push_zone_at( int $hour ): string {
	$offset = $hour - (int) gmdate( 'G' );
	if ( $offset > 14 ) { $offset -= 24; }
	if ( $offset < -12 ) { $offset += 24; }
	return 0 === $offset ? 'UTC' : 'Etc/GMT' . ( $offset > 0 ? '-' : '+' ) . abs( $offset );
}

global $wpdb;
$p = PushSchema::tables(); $n = NotificationSchema::tables(); $c = CalendarSchema::tables(); $canonical = CanonicalSchema::table_names();
$suffix = strtolower( wp_generate_password( 8, false, false ) );
$old = array();
foreach ( array( 'mmaf_push_paused', 'mmaf_push_change_cursor', 'mmaf_push_fake_outbox', 'mmaf_push_cleanup_at', 'mmaf_push_worker_last_run' ) as $option ) { $old[ $option ] = get_option( $option, null ); }
$user_ids = array(); $fighter_ids = array(); $post_ids = array(); $event_ids = array(); $bout_ids = array(); $filters = array();
$count = static function ( string $sql ) use ( $wpdb ): int { return (int) $wpdb->get_var( $sql ); };
$keys = WebPush::generate_keys();
$device = static function ( string $name ) use ( $keys ): array { return array( 'https://fcm.googleapis.com/fcm/send/push-fixture-' . $name, $keys['public'], WebPush::b64u_encode( random_bytes( 16 ) ) ); };

try {
	// Schema 1.22.0: both tables with the keys the queue relies on, and a second migration changes nothing.
	MigrationRunner::run();
	assert_push( PushConfig::schema_ready(), 'The schema version did not reach ' . PushConfig::SCHEMA_VERSION . '.' );
	foreach ( array( 'devices' => array( 'push_endpoint', 'push_user_status' ), 'messages' => array( 'push_user_dedupe', 'push_queue', 'push_user_sent', 'push_user_bout', 'push_delivery' ) ) as $table => $indexes ) {
		foreach ( $indexes as $index ) { assert_push( 0 < $count( "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$p[$table]}' AND INDEX_NAME='$index'" ), "Index $index is missing on {$p[$table]}." ); }
	}
	assert_push( 0 === $count( "SELECT NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$p['devices']}' AND INDEX_NAME='push_endpoint' LIMIT 1" ), 'One endpoint can belong to two devices.' );
	assert_push( 0 === $count( "SELECT NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$p['messages']}' AND INDEX_NAME='push_user_dedupe' LIMIT 1" ), 'The same message can be queued twice for one reader.' );
	MigrationRunner::run();

	// Off until the constant, the keys and the pause all allow it; the worker then reports why it did nothing.
	if ( ! defined( 'MMAF_PUSH_ENABLED' ) ) { assert_push( ! PushConfig::feature_enabled() && '' !== PushConfig::missing(), 'Push was on without MMAF_PUSH_ENABLED.' ); }
	assert_push( PushConfig::sending_paused(), 'Push sending was not paused after the migration.' );
	$filters[] = array( 'mmaf_push_feature_enabled', '__return_true' ); add_filter( 'mmaf_push_feature_enabled', '__return_true' );
	assert_push( 'paused' === PushModule::run_worker()['status'], 'A paused push worker still ran.' );
	update_option( 'mmaf_push_paused', false, false ); update_option( 'mmaf_push_fake_outbox', array(), false );
	assert_push( PushConfig::fake_transport(), 'The local fixture would call a real push service.' );

	foreach ( array( 'alpha' => 14, 'beta' => 14, 'night' => 2 ) as $name => $hour ) {
		$id = wp_create_user( 'push_' . $name . '_' . $suffix, wp_generate_password( 24, true, true ), 'push-' . $name . '-' . $suffix . '@example.test' );
		if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); }
		$user_ids[ $name ] = (int) $id; get_userdata( $id )->set_role( 'subscriber' );
		update_user_meta( $id, '_mmaf_email_verified', '1' ); update_user_meta( $id, '_mmaf_notification_timezone', push_zone_at( $hour ) );
	}
	$a = $user_ids['alpha']; $b = $user_ids['beta']; $night = $user_ids['night'];
	$now = gmdate( 'Y-m-d H:i:s' );
	foreach ( array( 'Push Alpha', 'Push Beta' ) as $name ) {
		$post_id = wp_insert_post( array( 'post_type' => 'mmaf_fighter', 'post_status' => 'publish', 'post_title' => $name ) ); $post_ids[] = (int) $post_id;
		$wpdb->insert( $canonical['fighters'], array( 'wp_post_id' => $post_id, 'display_name' => $name, 'normalized_name' => sanitize_title( $name . ' ' . $suffix ), 'status' => 'active', 'rankability_status' => 'eligible', 'is_public' => 1, 'is_rankable' => 1, 'tracking_mode' => 'normal', 'created_at' => $now ) );
		$fighter_ids[] = (int) $wpdb->insert_id;
	}
	$add_event = static function ( string $key, string $date, ?string $start ) use ( $wpdb, $c, $suffix, $now, &$event_ids ): int {
		$wpdb->insert( $c['events'], array( 'stable_id' => 'push_event_' . $key . '_' . $suffix, 'source_type' => 'manual', 'title' => 'Push Fixture ' . $key, 'promotion' => 'Fixture MMA', 'event_date' => $date, 'event_datetime_utc' => $start, 'status' => 'published', 'is_manual' => 1, 'scope_confirmed' => 1, 'hidden' => 0, 'created_at' => $now, 'updated_at' => $now ) );
		return $event_ids[] = (int) $wpdb->insert_id;
	};
	$add_bout = static function ( int $event_id, string $key, string $b_name, int $b_id ) use ( $wpdb, $c, $suffix, $now, $fighter_ids, &$bout_ids ): int {
		$wpdb->insert( $c['bouts'], array( 'event_id' => $event_id, 'stable_id' => 'push_bout_' . $key . '_' . $suffix, 'bout_order' => 1, 'status' => 'scheduled', 'scope_status' => 'confirmed', 'fighter_a_name' => 'Push Alpha', 'fighter_a_id' => $fighter_ids[0], 'fighter_b_name' => $b_name, 'fighter_b_id' => $b_id, 'is_manual' => 1, 'hidden' => 0, 'created_at' => $now, 'updated_at' => $now ) );
		return $bout_ids[] = (int) $wpdb->insert_id;
	};
	// What the import records when a fight changes; inserted directly so the test controls each row.
	$add_change = static function ( int $bout_id, string $type, string $fingerprint, array $extra = array(), ?string $created = null ) use ( $wpdb, $n, $c ): void {
		$bout = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$c['bouts']} WHERE id=%d", $bout_id ), ARRAY_A );
		$event = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$c['events']} WHERE id=%d", (int) $bout['event_id'] ), ARRAY_A );
		$payload = array_merge( ( new EventChanges() )->payload( $event, $bout, $type ), $extra );
		$wpdb->insert( $n['changes'], array( 'event_id' => (int) $event['id'], 'bout_id' => $bout_id, 'change_type' => $type, 'fingerprint' => hash( 'sha256', $fingerprint ), 'after_json' => wp_json_encode( $payload ), 'source_type' => 'push_fixture', 'created_at' => $created ?? gmdate( 'Y-m-d H:i:s' ) ) );
	};
	$messages = static function ( int $user_id, string $kind, string $status = '' ) use ( $wpdb, $p ): array {
		$sql = $wpdb->prepare( "SELECT * FROM {$p['messages']} WHERE user_id=%d AND kind=%s", $user_id, $kind ) . ( '' !== $status ? $wpdb->prepare( ' AND status=%s', $status ) : '' );
		return $wpdb->get_results( $sql . ' ORDER BY id', ARRAY_A ) ?: array();
	};
	$outbox = static function ( int $user_id ): array { return array_values( array_filter( (array) get_option( 'mmaf_push_fake_outbox', array() ), static fn( $m ): bool => (int) $m['user_id'] === $user_id ) ); };

	// Devices: only browser push services, only valid keys; one endpoint belongs to whoever subscribed it last.
	$devices = new Devices();
	foreach ( array( array( 'https://attacker.example/push', $keys['public'], WebPush::b64u_encode( random_bytes( 16 ) ) ), array( 'http://fcm.googleapis.com/fcm/send/x', $keys['public'], WebPush::b64u_encode( random_bytes( 16 ) ) ), array( 'https://fcm.googleapis.com:8443/fcm/send/x', $keys['public'], WebPush::b64u_encode( random_bytes( 16 ) ) ), array( 'https://fcm.googleapis.com/fcm/send/x', WebPush::b64u_encode( "\x02" . random_bytes( 64 ) ), WebPush::b64u_encode( random_bytes( 16 ) ) ), array( 'https://fcm.googleapis.com/fcm/send/x', $keys['public'], WebPush::b64u_encode( random_bytes( 8 ) ) ) ) as $bad ) {
		$refused = false; try { $devices->save( $a, ...$bad ); } catch ( InvalidArgumentException $e ) { $refused = true; }
		assert_push( $refused, 'A subscription that is not a browser push service with valid keys was stored: ' . $bad[0] );
	}
	list( $e1, $k1, $s1 ) = $device( 'one-' . $suffix );
	$saved = $devices->save( $a, $e1, $k1, $s1, 'android', 'chrome' );
	assert_push( Devices::hash( $e1 ) === $saved['device'], 'Saving a device did not return its id for the sign-out cookie.' );
	$devices->save( $b, $e1, $k1, $s1, 'android', 'chrome' );
	assert_push( 1 === $count( $wpdb->prepare( "SELECT COUNT(*) FROM {$p['devices']} WHERE endpoint_hash=%s", Devices::hash( $e1 ) ) ) && $b === $count( $wpdb->prepare( "SELECT user_id FROM {$p['devices']} WHERE endpoint_hash=%s", Devices::hash( $e1 ) ) ), 'A device signed in by another reader was not moved to them.' );
	$devices->save( $a, $e1, $k1, $s1, 'android', 'chrome' );
	list( $e2, $k2, $s2 ) = $device( 'two-' . $suffix ); $devices->save( $b, $e2, $k2, $s2, 'desktop', 'firefox' );
	list( $e3, $k3, $s3 ) = $device( 'three-' . $suffix ); $devices->save( $night, $e3, $k3, $s3, 'ios', 'safari' );
	assert_push( array( $a ) === $devices->reachable( array( $a ) ) && array() === $devices->reachable( array( 999999999 ) ), 'Reachable readers were not found by their devices.' );
	assert_push( ! array_key_exists( 'endpoint', $devices->listing( $a )[0] ), 'The account page listing exposed the push endpoint.' );

	// A new fight: one push to each follower with a device, once, no matter how often the change is seen again.
	$subscriptions = new Subscriptions();
	$event_one = $add_event( 'one', gmdate( 'Y-m-d', time() + 3 * DAY_IN_SECONDS ), null );
	$bout_one = $add_bout( $event_one, 'one', 'Push Beta', $fighter_ids[1] );
	delete_option( Fights::CURSOR );
	assert_push( 0 === ( new Fights() )->announcements( microtime( true ) + 10 ) && false !== get_option( Fights::CURSOR, false ), 'The first push run did not start at the newest change.' );
	$add_change( $bout_one, 'new_bout', 'before-follow-' . $suffix, array(), gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ) );
	$subscriptions->follow( $a, $fighter_ids[0] );
	$add_change( $bout_one, 'new_bout', 'new-' . $suffix );
	$run = ( new Worker() )->run( 20 );
	assert_push( 'ok' === $run['status'], 'The push worker did not run: ' . wp_json_encode( $run ) );
	$sent = $messages( $a, 'new_bout', 'sent' );
	assert_push( 1 === count( $sent ) && 1 === count( $messages( $a, 'new_bout' ) ), 'A new fight did not become exactly one push (an old change counted, or it was sent twice).' );
	assert_push( 0 === count( $messages( $b, 'new_bout' ) ), 'A reader who does not follow the fighter was told about the fight.' );
	$push = $outbox( $a );
	assert_push( 1 === count( $push ) && 'Fight announced' === $push[0]['payload']['title'] && str_contains( $push[0]['payload']['body'], 'Push Alpha vs Push Beta' ), 'The announcement push does not name the fight: ' . wp_json_encode( $push ) );
	assert_push( str_contains( (string) $push[0]['payload']['url'], 'calendar_event=' . $event_one ) && Queue::signature( (int) $push[0]['payload']['id'] ) === $push[0]['payload']['sig'], 'The push does not open its event, or carries no click signature.' );
	$add_change( $bout_one, 'new_bout', 'again-' . $suffix, array( 'notify_fighter_ids' => array( $fighter_ids[0] ) ) );
	( new Worker() )->run( 20 );
	assert_push( 1 === count( $messages( $a, 'new_bout' ) ) && 1 === count( $outbox( $a ) ), 'The same fight was pushed twice.' );

	// A tapped notification is recorded only with the signature it carried.
	$id = (int) $sent[0]['id'];
	assert_push( ! ( new Queue() )->clicked( $id, str_repeat( '0', 32 ) ) && ( new Queue() )->clicked( $id, Queue::signature( $id ) ), 'A click was recorded without a valid signature, or not with one.' );
	assert_push( null !== $wpdb->get_var( $wpdb->prepare( "SELECT clicked_at FROM {$p['messages']} WHERE id=%d", $id ) ), 'A tapped notification was not marked as opened.' );

	// A fight that is off is news only to readers who were told it was on.
	$subscriptions->follow( $night, $fighter_ids[0] );
	$add_change( $bout_one, 'cancelled', 'off-' . $suffix );
	( new Worker() )->run( 20 );
	$off = $messages( $a, 'cancelled', 'sent' );
	assert_push( 1 === count( $off ) && str_starts_with( (string) $off[0]['title'], 'Fight off' ), 'A reader told about a fight was not told it is off.' );
	assert_push( 0 === count( $messages( $night, 'cancelled' ) ), 'A reader never told about a fight was told it is off.' );
	$subscriptions->unfollow( $night, $fighter_ids[0] );

	// Fight news switched off: nothing is queued for it.
	Preferences::update( $a, array( 'fights' => false ) );
	$bout_two = $add_bout( $event_one, 'two', 'Push Gamma', 0 );
	$add_change( $bout_two, 'new_bout', 'muted-' . $suffix );
	( new Worker() )->run( 20 );
	assert_push( 0 === $count( $wpdb->prepare( "SELECT COUNT(*) FROM {$p['messages']} WHERE user_id=%d AND bout_id=%d", $a, $bout_two ) ), 'A reader who switched fight news off was sent one.' );
	Preferences::update( $a, array( 'fights' => true ) );

	// The automatic reminder: one per event, and a card that moves gets a reminder for its new time instead.
	$start = gmdate( 'Y-m-d H:i:s', time() + 20 * HOUR_IN_SECONDS );
	$event_two = $add_event( 'two', gmdate( 'Y-m-d', strtotime( $start . ' UTC' ) ), $start );
	$add_bout( $event_two, 'three', 'Push Delta', 0 );
	assert_push( 1 === ( new Fights() )->reminders() && 0 === ( new Fights() )->reminders(), 'The day-before reminder was not queued exactly once.' );
	$moved = gmdate( 'Y-m-d H:i:s', time() + 21 * HOUR_IN_SECONDS );
	$wpdb->update( $c['events'], array( 'event_datetime_utc' => $moved, 'event_date' => gmdate( 'Y-m-d', strtotime( $moved . ' UTC' ) ) ), array( 'id' => $event_two ) );
	( new Worker() )->send_due( microtime( true ) + 10 );
	assert_push( 1 === count( $messages( $a, 'reminder_day', 'cancelled' ) ), 'A reminder for the old start time was still sent.' );
	( new Worker() )->run( 20 ); ( new Worker() )->run( 20 );
	$reminders = $messages( $a, 'reminder_day', 'sent' );
	assert_push( 1 === count( $reminders ) && ! (int) $reminders[0]['counts_toward_limit'], 'The moved event did not get one new reminder, or reminders count toward the daily limit.' );
	$pushed = $outbox( $a ); $last = end( $pushed );
	assert_push( 'mmaf-event-' . $event_two === $last['payload']['tag'] && 'high' === $last['urgency'], 'Reminders do not replace each other on the device, or are not sent as urgent.' );

	// The daily limit holds the rest for the next morning.
	$limit = static fn(): int => 1; $filters[] = array( 'mmaf_push_daily_limit', $limit ); add_filter( 'mmaf_push_daily_limit', $limit );
	$queue = new Queue(); $tomorrow = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
	foreach ( array( 1, 2 ) as $i ) { assert_push( $queue->add( $b, array( 'kind' => 'news', 'dedupe' => "limit|$i|$suffix", 'title' => "Story $i", 'body' => 'Body', 'url' => home_url( '/' ), 'expires_at' => $tomorrow ) ), 'A message could not be queued.' ); }
	assert_push( ! $queue->add( $b, array( 'kind' => 'news', 'dedupe' => "limit|1|$suffix", 'title' => 'Story 1', 'body' => 'Body', 'url' => home_url( '/' ), 'expires_at' => $tomorrow ) ), 'The same message was queued twice.' );
	( new Worker() )->send_due( microtime( true ) + 10 );
	$news = $messages( $b, 'news' );
	assert_push( 'sent' === $news[0]['status'] && 'pending' === $news[1]['status'] && 'daily_limit' === $news[1]['error'] && $news[1]['send_after'] > gmdate( 'Y-m-d H:i:s' ), 'The daily limit did not hold the second push for later.' );
	remove_filter( 'mmaf_push_daily_limit', $limit );

	// Quiet hours: queued for the morning, except a test the reader asked for; a message past its expiry is never queued.
	$queue->add( $night, array( 'kind' => 'news', 'dedupe' => "quiet|$suffix", 'title' => 'Quiet', 'body' => 'Body', 'url' => home_url( '/' ), 'expires_at' => $tomorrow ) );
	$quiet = $messages( $night, 'news' );
	assert_push( 1 === count( $quiet ) && $quiet[0]['send_after'] > gmdate( 'Y-m-d H:i:s', time() + 5 * HOUR_IN_SECONDS ), 'A push queued at night was not held until the morning.' );
	assert_push( ! $queue->add( $night, array( 'kind' => 'news', 'dedupe' => "late|$suffix", 'title' => 'Late', 'body' => 'Body', 'url' => home_url( '/' ), 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) ) ), 'A push that would expire before the morning was queued.' );
	$test = ( new Worker() )->send_test( $night );
	assert_push( 'sent' === $test['status'] && 1 === $test['devices'], 'A test push at night was held: ' . wp_json_encode( $test ) );

	// A device the push service says is gone stops receiving; an endpoint the service rotated keeps its reader.
	$gone = static fn(): array => array( 'status' => 'gone', 'http_code' => 410, 'error' => 'http_410' ); $filters[] = array( 'mmaf_push_transport', $gone ); add_filter( 'mmaf_push_transport', $gone );
	$failed = ( new Worker() )->send_test( $a );
	assert_push( 'failed' === $failed['status'] && 'expired' === $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$p['devices']} WHERE endpoint_hash=%s", Devices::hash( $e1 ) ) ) && array() === $devices->reachable( array( $a ) ), 'A device answered 410 was not retired.' );
	remove_filter( 'mmaf_push_transport', $gone );
	list( $e4, $k4, $s4 ) = $device( 'four-' . $suffix );
	assert_push( $devices->rotate( $e2, $e4, $k4, $s4 ) && ! $devices->rotate( 'https://fcm.googleapis.com/fcm/send/unknown-' . $suffix, $e4, $k4, $s4 ), 'A rotated endpoint was not replaced, or an unknown one was accepted.' );
	assert_push( array( Devices::hash( $e4 ) ) === wp_list_pluck( $devices->listing( $b ), 'device' ), 'The rotated endpoint did not replace the old one for the same reader.' );

	// One worker at a time.
	add_option( 'mmaf_push_worker_lock', wp_json_encode( array( 'token' => 'fixture', 'expires' => time() + 60 ) ), '', false );
	assert_push( 'locked' === ( new Worker() )->run( 5 )['status'], 'Two push workers ran at once.' );
	delete_option( 'mmaf_push_worker_lock' );

	// Privacy: export lists the reader's devices; erasing and deleting the account remove devices and messages.
	$export = PushModule::export( get_userdata( $b )->user_email );
	assert_push( str_contains( (string) $export['data'][0]['data'][0]['value'], 'firefox' ), 'The privacy export does not list the reader’s devices.' );
	PushModule::erase( get_userdata( $b )->user_email );
	assert_push( 0 === $count( "SELECT COUNT(*) FROM {$p['devices']} WHERE user_id=$b" ) && 0 === $count( "SELECT COUNT(*) FROM {$p['messages']} WHERE user_id=$b" ) && '' === get_user_meta( $b, Preferences::META, true ), 'Erasing personal data left push data behind.' );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $night );
	assert_push( 0 === $count( "SELECT COUNT(*) FROM {$p['devices']} WHERE user_id=$night" ) && 0 === $count( "SELECT COUNT(*) FROM {$p['messages']} WHERE user_id=$night" ), 'Deleting an account left its push devices or messages.' );

	echo wp_json_encode( array( 'ok' => true, 'worker' => $run, 'reminders_sent' => count( $reminders ) ), JSON_PRETTY_PRINT ) . PHP_EOL;
} finally {
	foreach ( $filters as $filter ) { remove_filter( $filter[0], $filter[1] ); }
	delete_option( 'mmaf_push_worker_lock' );
	foreach ( $old as $option => $value ) { if ( null === $value ) { delete_option( $option ); } else { update_option( $option, $value, false ); } }
	if ( $user_ids ) {
		$ids = implode( ',', array_map( 'intval', $user_ids ) );
		foreach ( array( $p['devices'], $p['messages'], $n['items'], $n['messages'], $n['subscriptions'], $n['reminders'] ) as $table ) { $wpdb->query( "DELETE FROM $table WHERE user_id IN ($ids)" ); }
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( $user_ids as $id ) { wp_delete_user( $id ); }
	}
	$wpdb->query( "DELETE FROM {$n['changes']} WHERE source_type='push_fixture'" );
	foreach ( $bout_ids as $id ) { $wpdb->delete( $c['bouts'], array( 'id' => $id ) ); }
	foreach ( $event_ids as $id ) { $wpdb->delete( $c['events'], array( 'id' => $id ) ); }
	foreach ( $fighter_ids as $id ) { $wpdb->delete( $canonical['fighters'], array( 'id' => $id ) ); }
	foreach ( $post_ids as $id ) { wp_delete_post( $id, true ); }
}
