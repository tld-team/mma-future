<?php
/**
 * What a fighter notification email says: subject, inbox preview line and the wording of each change.
 * The real EmailComposer and email template run here; only the database-backed collaborators are stubbed.
 */
namespace {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
	define( 'MMAF_PLUGIN_DIR', ABSPATH . 'wp-content/plugins/mma-future-data-engine/' );
	define( 'DAY_IN_SECONDS', 86400 );
	define( 'YEAR_IN_SECONDS', 31536000 );
	$GLOBALS['followed'] = array();

	function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
	function esc_url( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
	function home_url( $path = '/' ) { return 'https://example.test' . $path; }
	function get_userdata( $id ) { return (object) array( 'user_email' => 'reader@example.test' ); }
	function get_theme_mod( $name ) { return 0; }
	function get_template_directory() { return '/nowhere'; }
	function apply_filters( $hook, $value ) { return 'mmaf_calendar_page_url' === $hook ? 'https://example.test/calendar/' : $value; }
	function add_query_arg( array $args, string $url ) { return $url . '?' . http_build_query( $args ); }
	function wp_get_attachment_image_url( $id, $size ) { return ''; }
	function get_option( $name, $default = false ) { return 'mmaf_db_version' === $name ? '1.19.0' : $default; }
	function wp_json_encode( $value ) { return json_encode( $value ); }
}

namespace MMAF\DataEngine\REST {
	class AbstractRestController { public static function fighter_image_ids( int $post_id ): array { return array(); } }
}

namespace MMAF\DataEngine\Services\Notifications {
	final class Config { public static function timezone( int $user_id ): string { return 'Europe/Belgrade'; } }
	final class Repository {
		public function active_fighter_ids( int $user_id ): array { return $GLOBALS['followed']; }
		public function public_fighter( int $id ): ?array { return array( 'wp_post_id' => $id, 'profile_url' => 'https://example.test/fighter/' . $id . '/' ); }
		public function has_active_reminder( int $user_id, int $bout_id ): bool { return false; }
	}
	final class Tokens {
		public function issue( ...$args ): string { return 'token'; }
		public function action_url( string $purpose, string $token ): string { return 'https://example.test/notification-action/?purpose=' . $purpose; }
	}
	final class Schema { public static function tables(): array { return array( 'changes' => 'changes', 'reminders' => 'reminders' ); } }
	require MMAF_PLUGIN_DIR . 'includes/Services/Upcoming/CalendarService.php';
	require MMAF_PLUGIN_DIR . 'includes/Services/Upcoming/Links.php';
	require MMAF_PLUGIN_DIR . 'includes/Services/Notifications/Reminders.php';
	require MMAF_PLUGIN_DIR . 'includes/Services/Notifications/EmailComposer.php';
	require MMAF_PLUGIN_DIR . 'includes/Services/Notifications/EventChanges.php';
}

namespace {
	use MMAF\DataEngine\Services\Notifications\EmailComposer;
	use MMAF\DataEngine\Services\Notifications\EventChanges;

	function email_check( bool $ok, string $label ): void {
		if ( ! $ok ) { throw new RuntimeException( $label ); }
		echo "PASS: $label\n";
	}

	// Dates are relative to today so the "Remind me" rule, which only promises a reminder that is still ahead, stays true whenever this runs.
	$year   = (int) gmdate( 'Y' ) + 1;
	$event  = static fn( int $id, string $title, string $date, ?string $utc, string $status = 'published' ): array => array(
		'event_id' => $id, 'promotion' => 'Fixture MMA', 'event_title' => $title, 'event_date' => $date, 'event_datetime_utc' => $utc,
		'venue' => 'Fixture Arena', 'location' => 'Belgrade, Serbia', 'event_status' => $status, 'calendar_url' => 'https://example.test/calendar/',
	);
	$item   = static fn( array $event, string $kind, int $bout_id, array $a, array $b, array $extra = array() ): array => array(
		'kind' => $kind, 'bout_id' => $bout_id,
		'payload_json' => json_encode( $extra + $event + array( 'kind' => $kind, 'bout_id' => $bout_id, 'bout_status' => 'scheduled', 'fighter_a_id' => $a[0], 'fighter_a_name' => $a[1], 'fighter_b_id' => $b[0], 'fighter_b_name' => $b[1], 'weight_class' => 'Lightweight', 'change_note' => '' ) ),
	);
	$compose = static function ( array $followed, array $items ): array {
		$GLOBALS['followed'] = $followed;
		$mail = ( new EmailComposer() )->compose( 1, $items );
		preg_match( '/<div style="display:none[^>]*>(.*?)<\/div>/s', $mail['html'], $match );
		return $mail + array( 'preheader' => html_entity_decode( $match[1] ?? '', ENT_QUOTES, 'UTF-8' ) );
	};

	$march = $event( 1, 'Fixture Night 1', "$year-03-13", "$year-03-13 18:00:00" );
	$april = $event( 2, 'Fixture Night 2', "$year-04-10", null );
	$may   = $event( 3, 'Fixture Night 3', "$year-05-08", "$year-05-08 18:00:00" );
	$alpha = array( 11, 'Alpha One' ); $beta = array( 12, 'Beta Two' ); $gamma = array( 13, 'Gamma Three' ); $delta = array( 14, 'Delta Four' );
	$eps   = array( 15, 'Epsilon Five' ); $zeta = array( 16, 'Zeta Six' ); $eta = array( 17, 'Eta Seven' ); $theta = array( 18, 'Theta Eight' );
	$weekday = static fn( string $date ): string => ( new DateTimeImmutable( $date ) )->format( 'l, F j' );

	// One fight.
	$mail = $compose( array( 11 ), array( $item( $march, 'new_bout', 101, $alpha, $beta ) ) );
	email_check( 'New fight announced: Alpha One vs Beta Two' === $mail['subject'], 'One new fight is named in the subject' );
	email_check( str_starts_with( $mail['preheader'], 'Fixture Night 1 · ' ) && str_contains( $mail['preheader'], "19:00\u{00A0}CET" ), 'One fight previews the event and its start in the reader\'s timezone' );
	$event_link = 'https://example.test/calendar/?calendar_month=' . $year . '-03&amp;calendar_date=' . $year . '-03-13&amp;calendar_tz=Europe%2FBelgrade&amp;calendar_event=1#mmaf-event-1';
	email_check( str_contains( $mail['html'], '<a href="' . $event_link . '" style="color:#0047a8;text-decoration:none;">Fixture Night 1</a>' ), 'The event title opens that event on the calendar, in the reader\'s time zone' );
	email_check( 1 === substr_count( $mail['html'], 'Remind me 24h before' ) && 1 === substr_count( $mail['html'], 'bgcolor="#0047a8"' ), 'One fight has one main button: its reminder' );
	email_check( str_contains( $mail['html'], 'View event and full card&nbsp;&rarr;' ) && str_contains( $mail['text'], 'View event and full card: https://example.test/calendar/?calendar_month=' ) && ! str_contains( $mail['html'], 'Open the fight calendar' ), 'One fight links to its event, not to the whole calendar' );
	email_check( str_contains( $mail['html'], '>Mar</div>' ) && str_contains( $mail['html'], '>13</div>' ), 'The date sheet shows the month and day' );
	email_check( str_contains( $mail['html'], '>Alpha One vs Beta Two</h1>' ) && str_contains( $mail['html'], '>New fight</div>' ), 'One fight: the matchup is the headline, the news is the label above it' );
	email_check( str_contains( $mail['html'], 'href="https://example.test/fighter/11/"' ) && str_contains( $mail['html'], 'You follow' ), 'Both fighters link to their profiles and the followed one is marked' );
	$late = $compose( array( 11 ), array( $item( $event( 4, 'Late Night', "$year-04-10", "$year-04-10 23:30:00" ), 'new_bout', 401, $alpha, $beta ) ) );
	email_check( str_contains( $late['html'], 'calendar_date=' . $year . '-04-11&amp;' ) && str_contains( $late['html'], '>11</div>' ), 'A late start is dated on the reader\'s own calendar day' );

	// Several fights.
	$several = array( $item( $march, 'new_bout', 101, $alpha, $beta ), $item( $april, 'new_bout', 201, $gamma, $delta ), $item( $april, 'new_bout', 202, $eps, $zeta ), $item( $may, 'new_bout', 301, $eta, $theta ) );
	$mail    = $compose( array( 11, 13, 15, 17 ), $several );
	email_check( 'Alpha One, Gamma Three and 2 more have new fights' === $mail['subject'], 'Several new fights name the followed fighters in the subject' );
	email_check( str_contains( $mail['html'], '4 new fights for fighters you follow' ), 'The headline keeps the count' );
	email_check( 4 === substr_count( $mail['html'], '>Remind me</a>' ) && 0 === substr_count( $mail['html'], 'bgcolor="#0047a8"' ) && 3 === substr_count( $mail['html'], 'View event and full card' ), 'Several fights: one compact row each, a small reminder button, a link per event' );
	email_check( str_contains( $mail['html'], 'Open the fight calendar&nbsp;&rarr;' ) && str_contains( $mail['text'], 'Open the fight calendar: https://example.test/calendar/' ), 'Several fights also link to the whole calendar' );
	email_check( 'Alpha One vs Beta Two (Mar 13) · Gamma Three vs Delta Four (Apr 10) · Epsilon Five vs Zeta Six (Apr 10) · +1 more' === $mail['preheader'], 'Several fights preview each matchup with its date' );
	$mail = $compose( array( 11, 13, 15 ), array_slice( $several, 0, 3 ) );
	email_check( 'Alpha One, Gamma Three and Epsilon Five have new fights' === $mail['subject'], 'Three followed fighters are all named' );
	$mail = $compose( array( 11 ), array( $item( $march, 'new_bout', 101, $alpha, $beta ), $item( $may, 'new_bout', 301, $alpha, $theta ) ) );
	email_check( 'Alpha One has 2 new fights' === $mail['subject'], 'One followed fighter with two fights reads in the singular' );
	$mail = $compose( array(), array_slice( $several, 0, 2 ) );
	email_check( '2 new fights for fighters you follow' === $mail['subject'], 'Without a followed name the subject falls back to the count' );

	// Changes.
	$mail = $compose( array( 11, 13 ), array(
		$item( $march, 'opponent_changed', 101, $alpha, $gamma, array( 'change_note' => 'Matchup changed from Alpha One vs Beta Two to Alpha One vs Gamma Three.', 'previous' => array( 'fighter_a_name' => 'Alpha One', 'fighter_b_name' => 'Beta Two' ) ) ),
		$item( $may, 'schedule_changed', 301, $eta, $gamma, array( 'change_note' => "Schedule changed from $year-05-01 to $year-05-08.", 'previous' => array( 'event_date' => "$year-05-01", 'event_datetime_utc' => "$year-05-01 18:00:00" ) ) ),
	) );
	email_check( 'Fight updates: Alpha One and Gamma Three' === $mail['subject'], 'Several updates name the followed fighters in the subject' );
	email_check( str_contains( $mail['html'], 'Gamma Three replaces Beta Two.' ) && ! str_contains( $mail['html'], 'Matchup changed from' ), 'A new opponent is one short line' );
	email_check( str_contains( $mail['html'], 'Moved from ' . $weekday( "$year-05-01" ) . ' to ' . $weekday( "$year-05-08" ) . '.' ) && ! str_contains( $mail['html'], "$year-05-01" ), 'A moved date is written out, not shown as a raw date' );

	$time = $compose( array( 11 ), array( $item( $march, 'schedule_changed', 101, $alpha, $beta, array( 'previous' => array( 'event_date' => "$year-03-13", 'event_datetime_utc' => "$year-03-13 17:00:00" ) ) ) ) );
	email_check( str_contains( $time['html'], 'Start time moved from 18:00 to 19:00 CET.' ), 'A start time that moves on the same day says so, in the reader\'s timezone' );
	$confirmed = $compose( array( 11 ), array( $item( $march, 'schedule_changed', 101, $alpha, $beta, array( 'previous' => array( 'event_date' => "$year-03-13", 'event_datetime_utc' => null ) ) ) ) );
	email_check( str_contains( $confirmed['html'], 'Start time confirmed: 19:00 CET.' ), 'A start time that becomes known is a confirmation, not a move' );
	$legacy = $compose( array( 11 ), array( $item( $march, 'schedule_changed', 101, $alpha, $beta, array( 'change_note' => 'Schedule changed from an earlier date.' ) ) ) );
	email_check( str_contains( $legacy['html'], 'Schedule changed from an earlier date.' ), 'An item queued without the earlier state keeps its stored note' );
	$tba = $compose( array( 11 ), array( $item( $march, 'opponent_changed', 101, $alpha, $beta, array( 'previous' => array( 'fighter_a_name' => 'Alpha One', 'fighter_b_name' => 'TBA' ) ) ) ) );
	email_check( str_contains( $tba['html'], 'Beta Two is confirmed as the opponent.' ), 'An opponent named after "TBA" is a confirmation' );

	// Cancelled and postponed.
	$struck = static fn( array $mail ): int => preg_match_all( '/<s[ >]/', $mail['html'] );
	$gone = $compose( array( 11 ), array( $item( $event( 1, 'Fixture Night 1', "$year-03-13", "$year-03-13 18:00:00", 'cancelled' ), 'cancelled', 101, $alpha, $beta ) ) );
	email_check( str_contains( $gone['html'], 'Event cancelled' ) && 2 === $struck( $gone ) && ! str_contains( $gone['html'], 'Remind me' ), 'A cancelled event strikes its date and place and offers no reminder' );
	email_check( str_contains( $gone['text'], 'EVENT CANCELLED (was ' ) && 'Fixture Night 1 · Event cancelled' === $gone['preheader'], 'The text version and the preview line say the event is cancelled' );
	$off = $compose( array( 11 ), array( $item( $march, 'cancelled', 101, $alpha, $beta, array( 'bout_status' => 'cancelled' ) ) ) );
	email_check( str_contains( $off['html'], 'This fight is off the card.' ) && 0 === $struck( $off ) && ! str_contains( $off['html'], 'Remind me' ), 'A fight dropped from a live event leaves the event date alone and offers no reminder' );
	$later = $compose( array( 11, 13 ), array( $item( $event( 1, 'Fixture Night 1', "$year-03-13", "$year-03-13 18:00:00", 'postponed' ), 'postponed', 101, $alpha, $beta ), $item( $may, 'new_bout', 301, $gamma, $theta ) ) );
	email_check( str_contains( $later['html'], 'Postponed · new date to be confirmed' ) && 1 === $struck( $later ) && str_contains( $later['preheader'], 'Alpha One vs Beta Two (postponed)' ), 'A postponed event strikes only its date' );

	// Cancellations and postponements go only to readers who asked for that fight's reminder, and say so.
	email_check( str_contains( $gone['html'], 'You asked for a reminder about this fight, but it has been cancelled. No reminder will be sent.' ) && str_contains( $gone['html'], 'because you asked for a reminder about this fight on MMA Future.' ) && ! str_contains( $gone['html'], 'because you follow' ), 'A cancellation explains it is sent because of the reminder' );
	email_check( 0 === substr_count( $gone['html'], 'bgcolor="#0047a8"' ) && str_contains( $gone['html'], '>View event and full card</a>' ), 'Without a reminder to offer, the main action is the event link' );
	$paused = $compose( array(), array( $item( $event( 1, 'Fixture Night 1', "$year-03-13", "$year-03-13 18:00:00", 'postponed' ), 'postponed', 101, $alpha, $beta ) ) );
	email_check( 'Postponed: Alpha One vs Beta Two' === $paused['subject'] && str_contains( $paused['html'], 'Your reminder stays on and will follow the new date once it is set.' ), 'A postponement says the reminder follows the new date' );
	$both_off = $compose( array(), array( $item( $event( 1, 'Fixture Night 1', "$year-03-13", "$year-03-13 18:00:00", 'cancelled' ), 'cancelled', 101, $alpha, $beta ), $item( $event( 3, 'Fixture Night 3', "$year-05-08", "$year-05-08 18:00:00", 'postponed' ), 'postponed', 301, $gamma, $theta ) ) );
	email_check( 'Update on 2 fights you asked about' === $both_off['subject'] && str_contains( $both_off['html'], 'about these fights on MMA Future.' ), 'Several cancellations are addressed to the reader who asked for reminders' );
	email_check( str_contains( $later['html'], 'because you follow' ), 'A cancellation that shares an email with an announcement keeps the follow reason' );

	// The earlier state travels with the change, and does not make a new change of it.
	$GLOBALS['wpdb'] = new class {
		public array $rows = array();
		public function prepare( string $sql, ...$args ): array { return $args; }
		public function query( $args ): int { $this->rows[] = $args; return 1; }
		public function get_col( $args ): array { return array( '7', '9' ); } // Readers holding a reminder for the bout.
	};
	$bout    = array( 'id' => 5, 'stable_id' => 'fixture', 'status' => 'scheduled', 'scope_status' => 'confirmed', 'hidden' => 0, 'fighter_a_id' => 11, 'fighter_a_name' => 'Alpha One', 'fighter_b_id' => 12, 'fighter_b_name' => 'Beta Two' );
	$before  = array( 'id' => 9, 'title' => 'Fixture Night 1', 'promotion' => 'Fixture MMA', 'event_date' => "$year-03-13", 'event_datetime_utc' => "$year-03-13 17:00:00", 'status' => 'published', 'hidden' => 0, 'scope_confirmed' => 1, 'bouts' => array( $bout ) );
	$after   = array( 'event_datetime_utc' => "$year-03-13 18:00:00" ) + $before;
	$count   = ( new EventChanges() )->record( $before, $after, 'manual' );
	$row     = $GLOBALS['wpdb']->rows[0] ?? array();
	$payload = json_decode( (string) ( $row[5] ?? '' ), true ) ?: array();
	email_check( 1 === $count && 'schedule_changed' === ( $row[2] ?? '' ), 'A start time that moves within the same date is a schedule change' );
	email_check( "$year-03-13 17:00:00" === ( $payload['previous']['event_datetime_utc'] ?? '' ) && 'The start time has changed.' === $payload['change_note'], 'The change carries the earlier start, and its stored note no longer repeats one date twice' );
	$expected = hash( 'sha256', implode( '|', array( 'schedule_changed', 'fixture', json_encode( array_intersect_key( $payload, array_flip( array( 'kind','event_date','event_datetime_utc','event_status','bout_status','fighter_a_id','fighter_b_id','fighter_a_name','fighter_b_name' ) ) ) ) ) ) );
	email_check( $expected === ( $row[3] ?? '' ), 'The earlier state is not part of the change fingerprint' );
	email_check( ! isset( $payload['notify_user_ids'] ), 'A schedule change names no reminder audience' );
	$GLOBALS['wpdb']->rows = array();
	$cancelled = array( 'status' => 'cancelled' ) + $before;
	email_check( 1 === ( new EventChanges() )->record( $before, $cancelled, 'manual' ), 'A cancelled event records one change for its fight' );
	$row     = $GLOBALS['wpdb']->rows[0] ?? array();
	$payload = json_decode( (string) ( $row[5] ?? '' ), true ) ?: array();
	$expected = hash( 'sha256', implode( '|', array( 'cancelled', 'fixture', json_encode( array_intersect_key( $payload, array_flip( array( 'kind','event_date','event_datetime_utc','event_status','bout_status','fighter_a_id','fighter_b_id','fighter_a_name','fighter_b_name' ) ) ) ) ) ) );
	email_check( 'cancelled' === ( $row[2] ?? '' ) && array( 7, 9 ) === ( $payload['notify_user_ids'] ?? null ) && $expected === ( $row[3] ?? '' ), 'A cancellation names the readers who asked for its reminder, outside the fingerprint' );

	// A reader confirming "Remind me" or "Unsubscribe" from an email must not be refused because an import or calculation is running.
	require MMAF_PLUGIN_DIR . 'includes/Services/RegularImport/ImportException.php';
	require MMAF_PLUGIN_DIR . 'includes/Services/RegularImport/WriteGuard.php';
	function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
	function wp_die( $message ) { throw new RuntimeException( 'wp_die: ' . $message ); }
	$operations = sys_get_temp_dir() . '/mmaf-guard-' . bin2hex( random_bytes( 4 ) );
	mkdir( $operations );
	touch( $operations . '/maintenance.flag' );
	define( 'MMAF_OPERATIONS_DIR', $operations );
	$guarded = static function ( string $action ): bool {
		$_SERVER['REQUEST_METHOD'] = 'POST'; $_GET = array(); $_REQUEST = array( 'action' => $action );
		try { \MMAF\DataEngine\Services\RegularImport\WriteGuard::adminGuard(); return false; } catch ( RuntimeException $e ) { return str_starts_with( $e->getMessage(), 'wp_die: ' ); }
	};
	$form = (string) file_get_contents( MMAF_PLUGIN_DIR . 'templates/notifications-page.php' );
	email_check( str_contains( $form, 'name="action" value="mmafc_token_action"' ) && ! str_contains( $form, 'value="mmaf_token_action"' ), 'The email confirmation form posts the mmafc_ action' );
	email_check( ! $guarded( 'mmafc_token_action' ) && $guarded( 'mmaf_token_action' ), 'The write guard lets the reader\'s confirmation through while writes are held' );
	unlink( $operations . '/maintenance.flag' ); rmdir( $operations );

	echo "Notification email copy is consistent.\n";
}
