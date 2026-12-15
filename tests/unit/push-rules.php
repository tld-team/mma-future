<?php
/** When a push may go out, what it says, and which push services the server will post to. Plain rules; no database. */
namespace {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
	define( 'DAY_IN_SECONDS', 86400 );
	$GLOBALS['filters'] = array();
	function apply_filters( $hook, $value, ...$args ) { return isset( $GLOBALS['filters'][ $hook ] ) ? $GLOBALS['filters'][ $hook ]( $value, ...$args ) : $value; }
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
	function get_option( $name, $default = false ) { return $default; }
	$push = ABSPATH . 'wp-content/plugins/mma-future-data-engine/includes/Services/Push/';
	foreach ( array( 'Rules', 'Composer', 'Config', 'Preferences' ) as $class ) { require $push . $class . '.php'; }

	use MMAF\DataEngine\Services\Push\Composer;
	use MMAF\DataEngine\Services\Push\Config;
	use MMAF\DataEngine\Services\Push\Preferences;
	use MMAF\DataEngine\Services\Push\Rules;

	function rules_check( bool $ok, string $label ): void {
		if ( ! $ok ) { throw new RuntimeException( $label ); }
		echo "PASS: $label\n";
	}

	$bg = 'Europe/Belgrade'; $ny = 'America/New_York';

	// Quiet hours, reader-local 23:00 to 08:00 (Belgrade is UTC+1 in winter).
	rules_check( Rules::quiet( '2026-12-15 22:30:00', $bg ) && Rules::quiet( '2026-12-15 06:59:00', $bg ), '23:30 and 07:59 in Belgrade are quiet' );
	rules_check( ! Rules::quiet( '2026-12-15 07:00:00', $bg ) && ! Rules::quiet( '2026-12-15 21:59:00', $bg ), '08:00 and 22:59 in Belgrade are not' );
	rules_check( '2026-12-16 07:00:00' === Rules::outside_quiet( '2026-12-15 22:30:00', $bg ), 'Late evening waits for 08:00 the next morning' );
	rules_check( '2026-12-16 07:00:00' === Rules::outside_quiet( '2026-12-16 03:00:00', $bg ), 'Early morning waits for 08:00 the same morning' );
	rules_check( '2026-12-15 12:00:00' === Rules::outside_quiet( '2026-12-15 12:00:00', $bg ), 'Daytime goes at once' );
	rules_check( Rules::quiet( '2026-12-15 15:00:00', 'Asia/Tokyo' ) && ! Rules::quiet( '2026-12-15 15:00:00', $ny ), 'Quiet hours follow each reader’s own zone' );
	rules_check( array( '2026-12-14 23:00:00', '2026-12-15 23:00:00' ) === Rules::local_day( '2026-12-15 12:00:00', $bg ), 'The daily limit counts the reader’s local day' );

	// News about an event that began is not sent.
	rules_check( Rules::event_begun( array( 'event_datetime_utc' => '2026-12-15 10:00:00' ), $bg, '2026-12-15 10:00:00' ), 'A known start that has come is begun' );
	rules_check( ! Rules::event_begun( array( 'event_date' => '2026-12-15' ), $bg, '2026-12-15 20:00:00' ), 'A date-only event is not begun on its own day' );
	rules_check( Rules::event_begun( array( 'event_date' => '2026-12-14' ), $bg, '2026-12-15 00:30:00' ), 'A date-only event is begun once its date is behind in the reader’s zone' );
	rules_check( '2026-12-19 19:00:00' === Rules::event_expiry( array( 'event_datetime_utc' => '2026-12-19 19:00:00' ), $bg ), 'A message expires at a known start' );
	rules_check( '2026-12-20 23:00:00' === Rules::event_expiry( array( 'event_date' => '2026-12-20' ), $bg ), 'Without a start it expires when the date ends for the reader' );

	// Automatic reminders.
	$t = Rules::reminder_times( '2026-12-19', '2026-12-19 18:00:00', $bg ); // 19:00 Belgrade.
	rules_check( '2026-12-18 18:00:00' === $t['day']['due'] && '2026-12-19 16:00:00' === $t['day']['expires'], 'The day-before reminder goes 24 hours before a known start' );
	rules_check( '2026-12-19 17:00:00' === $t['soon']['due'] && '2026-12-19 18:00:00' === $t['soon']['expires'], '"Starting soon" goes an hour before and expires at the start' );
	$late = Rules::reminder_times( '2026-12-20', '2026-12-20 02:00:00', $bg ); // 03:00 Belgrade, a US main card.
	rules_check( '2026-12-19 07:00:00' === $late['day']['due'], 'A day-before reminder that falls at night moves to 08:00' );
	rules_check( null === $late['soon'], '"Starting soon" at 02:00 is dropped, not delayed' );
	$close = Rules::reminder_times( '2026-12-20', '2026-12-20 08:30:00', $bg ); // 09:30 Belgrade: 24 h before is 09:30, not quiet.
	rules_check( null !== $close['day'] && null !== $close['soon'], 'A morning card gets both reminders' );
	$squeezed = Rules::reminder_times( '2026-12-20', '2026-12-20 06:30:00', 'Asia/Tokyo' ); // 15:30 Tokyo; 24 h before = 15:30, fine.
	rules_check( null !== $squeezed['day'], 'A reminder outside quiet hours stays where it is' );
	$edge = Rules::reminder_times( '2026-12-20', '2026-12-20 08:00:00', 'America/Los_Angeles' ); // 00:00 LA; 24 h before = 00:00 → 08:00 same day, 16 h ahead.
	rules_check( '2026-12-19 16:00:00' === $edge['day']['due'], 'A night start moves the day-before reminder to the morning before' );
	$nine = Rules::reminder_times( '2026-12-20', '2026-12-20 09:30:00', $ny ); // 04:30 New York; 24 h before = 04:30 → 08:00 on the 19th.
	rules_check( '2026-12-19 13:00:00' === $nine['day']['due'] && null === $nine['soon'], 'An early-morning start: reminder the morning before, no "soon" at 03:30' );
	$date_only = Rules::reminder_times( '2026-12-20', null, $bg );
	rules_check( '2026-12-19 08:00:00' === $date_only['day']['due'] && '2026-12-19 23:00:00' === $date_only['day']['expires'] && null === $date_only['soon'], 'Without a start: 09:00 the day before, and no "soon"' );

	rules_check( 'Tomorrow' === Rules::day_word( '2026-12-19', '2026-12-19 18:00:00', $bg, '2026-12-18 18:00:00' ), 'Sent the day before it says Tomorrow' );
	rules_check( 'Today' === Rules::day_word( '2026-12-19', '2026-12-19 22:30:00', $bg, '2026-12-19 07:00:00' ), 'Moved into the same day it says Today' );
	rules_check( 'Saturday' === Rules::day_word( '2026-12-19', null, $bg, '2026-12-16 10:00:00' ), 'Further ahead it names the weekday' );

	// Wording.
	$fight = array( 'event_title' => 'KSW 101', 'event_date' => '2026-12-19', 'event_datetime_utc' => '2026-12-19 18:00:00', 'fighter_a_id' => 1, 'fighter_a_name' => 'Ann Doe', 'fighter_b_id' => 2, 'fighter_b_name' => 'Bea Roe', 'followed_ids' => array( 2 ) );
	rules_check( 'Bea Roe vs Ann Doe' === Composer::matchup( $fight ), 'The fighter the reader follows is named first' );
	rules_check( array( 'title' => 'Fight announced', 'body' => 'Bea Roe vs Ann Doe · KSW 101 · Sat, Dec 19 · 19:00' ) === Composer::new_fights( array( $fight ), $bg ), 'One new fight: matchup, event and local start' );
	$three = Composer::new_fights( array( $fight, array( 'fighter_a_name' => 'C One', 'fighter_b_name' => 'D Two' ), array( 'fighter_a_name' => 'E Three', 'fighter_b_name' => 'F Four' ) ), $bg );
	rules_check( '3 new fights for fighters you follow' === $three['title'] && 'Bea Roe vs Ann Doe, C One vs D Two and 1 more' === $three['body'], 'Several new fights become one notification' );
	rules_check( array( 'title' => 'Fight off: Bea Roe vs Ann Doe', 'body' => 'It’s no longer on the KSW 101 card for Sat, Dec 19 · 19:00.' ) === Composer::fight_off( $fight + array( 'kind' => 'cancelled' ), $bg ), 'A cancelled fight says so' );
	rules_check( 'Postponed: Bea Roe vs Ann Doe' === Composer::fight_off( $fight + array( 'kind' => 'postponed' ), $bg )['title'], 'A postponed fight says so' );
	$day = Composer::reminder_day( array( $fight ), $bg, '2026-12-18 18:00:00' );
	rules_check( array( 'title' => 'Tomorrow: Bea Roe vs Ann Doe', 'body' => 'KSW 101 starts at 19:00 your time.' ) === $day, 'Day-before reminder for one fight' );
	$two = Composer::reminder_day( array( $fight, array( 'event_title' => 'KSW 101', 'fighter_a_name' => 'C One', 'fighter_b_name' => 'D Two' ) ), $bg, '2026-12-18 18:00:00' );
	rules_check( 'Tomorrow: KSW 101' === $two['title'] && 'Bea Roe vs Ann Doe and C One vs D Two. Starts at 19:00 your time.' === $two['body'], 'Two followed fights on one card make one reminder' );
	$soon = Composer::reminder_soon( array( $fight ), $bg );
	rules_check( array( 'title' => 'Starting soon: KSW 101', 'body' => 'Bea Roe vs Ann Doe. The event starts at 19:00.' ) === $soon, '"Starting soon" names the fight and the local start' );
	$long = Composer::fit( str_repeat( 'Long title ', 20 ), str_repeat( 'Ž', 400 ) );
	rules_check( 60 === mb_strlen( $long['title'] ) && 140 === mb_strlen( $long['body'] ) && '…' === mb_substr( $long['body'], -1 ), 'Long text is cut on a character, with an ellipsis' );

	// Where the server may post.
	foreach ( array( 'https://fcm.googleapis.com/fcm/send/abc', 'https://updates.push.services.mozilla.com/wpush/v2/x', 'https://web.push.apple.com/QH', 'https://wns2-db5p.notify.windows.com/w/?token=x' ) as $url ) {
		rules_check( Config::endpoint_allowed( $url ), 'Allowed push service: ' . parse_url( $url, PHP_URL_HOST ) );
	}
	foreach ( array( 'http://fcm.googleapis.com/fcm/send/abc', 'https://evil.example/fcm.googleapis.com', 'https://fcm.googleapis.com.evil.example/x', 'https://127.0.0.1/x', 'https://user@fcm.googleapis.com/x', 'https://fcm.googleapis.com:8443/x', 'https://notpush.services.mozilla.com.example/x', 'javascript:alert(1)' ) as $url ) {
		rules_check( ! Config::endpoint_allowed( $url ), 'Refused endpoint: ' . $url );
	}

	rules_check( 'fights' === Preferences::group( 'new_bout' ) && 'fights' === Preferences::group( 'cancelled' ) && 'reminders' === Preferences::group( 'reminder_soon' ), 'Each kind of message belongs to a group the reader can switch off' );

	echo "All push rule checks passed.\n";
}
