<?php
namespace MMAF\DataEngine\Services\Notifications;

use MMAF\DataEngine\REST\AbstractRestController;
use MMAF\DataEngine\Services\Upcoming\Links;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Turns one user's due notification items into a single email.
 *
 * This class decides what the email says; templates/email/notification.php decides how it looks.
 */
final class EmailComposer {
	private const DEFAULT_NEW_NOTE = 'A new upcoming fight has been announced.';

	/**
	 * @param bool $preview Admin preview and test sends: no secure tokens are issued, action links point to the account page.
	 */
	public function compose( int $user_id, array $items, bool $preview = false ): array {
		$user     = get_userdata( $user_id );
		$email    = $user ? $user->user_email : null;
		$zone     = Config::timezone( $user_id );
		$repo     = new Repository();
		$followed = array_flip( $repo->active_fighter_ids( $user_id ) );
		$tokens   = new Tokens();
		$account  = home_url( '/account/' );

		$grouped = array();
		foreach ( $items as $item ) {
			$p         = json_decode( (string) $item['payload_json'], true ) ?: array();
			$p['kind'] = (string) ( $p['kind'] ?? $item['kind'] ?? '' );
			$event_key = (string) ( $p['event_id'] ?? 0 );
			$grouped[ $event_key ]['payload'] = $p;
			$grouped[ $event_key ]['bouts'][ (int) ( $p['bout_id'] ?? $item['bout_id'] ?? 0 ) ][] = $p;
		}

		$events = array(); $kinds = array(); $matchups = array(); $followed_names = array(); $glance = array();
		foreach ( $grouped as $group ) {
			$e     = $group['payload'];
			$bouts = array();
			$state = in_array( $e['event_status'] ?? '', array( 'cancelled', 'postponed' ), true ) ? (string) $e['event_status'] : '';
			foreach ( $group['bouts'] as $bout_id => $versions ) {
				$p          = end( $versions );
				$bout_kinds = array_values( array_unique( array_map( static fn( array $v ): string => (string) $v['kind'], $versions ) ) );
				foreach ( $bout_kinds as $kind ) { $kinds[ $kind ] = true; }
				$a = $this->fighter( (int) ( $p['fighter_a_id'] ?? 0 ), (string) ( $p['fighter_a_name'] ?? '' ), $followed, $repo );
				$b = $this->fighter( (int) ( $p['fighter_b_id'] ?? 0 ), (string) ( $p['fighter_b_name'] ?? '' ), $followed, $repo );
				foreach ( array( $a, $b ) as $fighter ) { if ( $fighter['followed'] ) { $followed_names[ $fighter['name'] ] = true; } }
				$notes = array_values( array_unique( array_filter( array_map( fn( array $v ): string => $this->note( $v, $zone ), $versions ) ) ) );
				$off   = $state ?: ( in_array( 'cancelled', $bout_kinds, true ) ? 'cancelled' : '' );
				$remind_url = '';
				if ( ! in_array( 'reminder', $bout_kinds, true ) && $this->reminder_available( $p, $zone ) && ! $repo->has_active_reminder( $user_id, (int) $bout_id ) ) {
					$remind_url = $preview ? $account : $tokens->action_url( 'reminder', $tokens->issue( 'reminder', $user_id, $email, array( 'bout_id' => (int) $bout_id ), 45 * DAY_IN_SECONDS ) );
				}
				$matchups[] = $a['name'] . ' vs ' . $b['name'];
				$glance[]   = $a['name'] . ' vs ' . $b['name'] . ' (' . ( $off ?: $this->short_date( $e, $zone ) ) . ')';
				$bouts[]    = array(
					'labels'       => array_map( array( self::class, 'kind_label' ), $bout_kinds ),
					'alert'        => (bool) array_intersect( $bout_kinds, array( 'cancelled', 'postponed' ) ),
					'a'            => $a,
					'b'            => $b,
					'weight_class' => (string) ( $p['weight_class'] ?? '' ),
					'note'         => implode( ' ', $notes ),
					'remind_url'   => $remind_url,
					'remind_label' => empty( $p['event_datetime_utc'] ) ? 'Remind me the day before' : 'Remind me 24h before',
				);
			}
			$events[] = array(
				'title'        => (string) ( $e['event_title'] ?? '' ) ?: 'Upcoming event',
				'promotion'    => (string) ( $e['promotion'] ?? '' ),
				'when'         => $this->date_label( $e, $zone ),
				'where'        => $this->place_label( $e ),
				// A cancelled or postponed event must not read as if its date still stands.
				'state'        => $state,
				'state_label'  => array( 'cancelled' => 'Event cancelled', 'postponed' => 'Postponed · new date to be confirmed' )[ $state ] ?? '',
				// Opens this event's day on the calendar in the reader's time zone, with the event's card open. Built at send time, so items queued earlier get it too.
				'url'          => Links::event_url( $e, $zone ),
				'month'        => $this->sheet( $e, $zone, 'M' ),
				'day'          => $this->sheet( $e, $zone, 'j' ),
				'bouts'        => $bouts,
			);
		}

		$only_reminders = array( 'reminder' ) === array_keys( $kinds );
		// Only cancellations and postponements: sent solely to readers who asked for those fights' reminders, so that is the reason given.
		$only_off       = $kinds && ! array_diff( array_keys( $kinds ), array( 'cancelled', 'postponed' ) );
		$names          = array_keys( $followed_names );
		$copy           = $this->copy( array_keys( $kinds ), $matchups, $names );
		// One fight: the matchup is the headline and the fight gets the full layout. Several: one compact row per fight.
		$single         = 1 === count( $matchups );
		if ( $single ) { $copy['headline'] = $matchups[0]; }
		$model          = array(
			'subject'         => $copy['subject'],
			'preheader'       => $this->preheader( $events, $glance ),
			'eyebrow'         => $this->eyebrow( array_keys( $kinds ), $single ),
			'single'          => $single,
			// What happened is in the eyebrow when every fight is the same kind of news; mixed emails label each fight.
			'show_labels'     => ! $only_reminders && array( 'new_bout' ) !== array_keys( $kinds ),
			'headline'        => $copy['headline'],
			'intro'           => $copy['intro'],
			'events'          => $events,
			'logo_url'        => self::logo_url(),
			'home_url'        => home_url( '/' ),
			'calendar_url'    => Links::page_url(),
			'reason'          => $only_off ? 'You are receiving this because you asked for a reminder about ' . ( 1 === count( $matchups ) ? 'this fight' : 'these fights' ) . ' on MMA Future.' : ( $names ? 'You are receiving this because you follow ' . self::sentence_list( $names ) . ' on MMA Future.' : 'You are receiving this because you follow fighters on MMA Future.' ),
			'account_url'     => $account,
			'unsubscribe_url' => $preview ? $account : $tokens->action_url( 'unsubscribe', $tokens->issue( 'unsubscribe', $user_id, $email, array(), YEAR_IN_SECONDS ) ),
		);

		$headers = $preview ? array() : array( 'List-Unsubscribe: <' . $model['unsubscribe_url'] . '>', 'List-Unsubscribe-Post: List-Unsubscribe=One-Click' );
		return array( 'subject' => $model['subject'], 'html' => self::render( $model ), 'text' => $this->text( $model ), 'headers' => $headers );
	}

	/**
	 * A fighter notice (UfcNotice): no fights, just the news and links to each fighter's profile.
	 * Uses the same template; 'links' replaces the calendar link.
	 */
	public function compose_notice( int $user_id, array $items, bool $preview = false ): array {
		$user  = get_userdata( $user_id );
		$repo  = new Repository();
		$names = array(); $links = array();
		foreach ( $items as $item ) {
			$p    = json_decode( (string) $item['payload_json'], true ) ?: array();
			$name = trim( (string) ( $p['fighter_name'] ?? '' ) ); if ( '' === $name ) { continue; }
			$names[ $name ] = $name;
			$public = $repo->public_fighter( (int) ( $p['fighter_id'] ?? 0 ) );
			if ( $public && ! empty( $public['profile_url'] ) ) { $links[] = array( 'url' => (string) $public['profile_url'], 'label' => 'View ' . $name . '’s profile' ); }
		}
		$names   = array_values( $names );
		$copy    = UfcNotice::email_copy( $names );
		$account = home_url( '/account/' );
		$links[] = array( 'url' => $account, 'label' => 'Manage followed fighters' );
		$model   = array(
			'subject'         => $copy['subject'],
			'preheader'       => $copy['intro'],
			'eyebrow'         => $copy['eyebrow'],
			'single'          => true,
			'show_labels'     => false,
			'headline'        => $copy['headline'],
			'intro'           => $copy['intro'],
			'events'          => array(),
			'links'           => $links,
			'logo_url'        => self::logo_url(),
			'home_url'        => home_url( '/' ),
			'calendar_url'    => Links::page_url(),
			'reason'          => 'You are receiving this because you follow ' . self::sentence_list( $names ) . ' on MMA Future.',
			'account_url'     => $account,
			'unsubscribe_url' => $preview || ! $user ? $account : ( new Tokens() )->action_url( 'unsubscribe', ( new Tokens() )->issue( 'unsubscribe', $user_id, $user->user_email, array(), YEAR_IN_SECONDS ) ),
		);
		$headers = $preview ? array() : array( 'List-Unsubscribe: <' . $model['unsubscribe_url'] . '>', 'List-Unsubscribe-Post: List-Unsubscribe=One-Click' );
		$text    = $model['headline'] . "\n" . $model['intro'] . "\n\n";
		foreach ( $links as $link ) { $text .= $link['label'] . ': ' . $link['url'] . "\n"; }
		$text   .= "\n" . $model['reason'] . "\nManage notifications: " . $account . "\nUnsubscribe: " . $model['unsubscribe_url'];
		return array( 'subject' => $model['subject'], 'html' => self::render( $model ), 'text' => $text, 'headers' => $headers );
	}

	/** The small label above the headline: what kind of news this is. */
	private function eyebrow( array $kinds, bool $single ): string {
		if ( array( 'reminder' ) === $kinds ) { return $single ? 'Fight reminder' : 'Fight reminders'; }
		if ( array( 'new_bout' ) === $kinds ) { return $single ? 'New fight' : 'New fights'; }
		if ( 1 === count( $kinds ) ) { return self::kind_label( $kinds[0] ); }
		return $single ? 'Fight update' : 'Fight updates';
	}

	/** Month or day for the date sheet beside the event title, in the reader's time zone when the start is known. */
	private function sheet( array $p, string $zone, string $format ): string {
		if ( ! empty( $p['event_datetime_utc'] ) ) { return ( new \DateTimeImmutable( (string) $p['event_datetime_utc'], new \DateTimeZone( 'UTC' ) ) )->setTimezone( new \DateTimeZone( $zone ) )->format( $format ); }
		return empty( $p['event_date'] ) ? ( 'M' === $format ? 'TBC' : '–' ) : ( new \DateTimeImmutable( (string) $p['event_date'], new \DateTimeZone( 'UTC' ) ) )->format( $format );
	}

	/** Subject, headline and opening line for the mix of updates in this email. */
	private function copy( array $kinds, array $matchups, array $names ): array {
		$count = count( $matchups );
		$one   = 1 === $count ? $matchups[0] : '';
		// A subject that names the fighters is the reason to open the email; the count stays in the headline.
		$who   = $names ? self::sentence_list( $names, 2 ) : '';
		if ( array( 'reminder' ) === $kinds ) {
			return $one
				? array( 'subject' => 'Fight reminder: ' . $one, 'headline' => $one . ' is almost here', 'intro' => 'You asked us to remind you about this fight. Here are the details.' )
				: array( 'subject' => sprintf( 'Reminder: %d fights coming up', $count ), 'headline' => sprintf( '%d fights you asked about are coming up', $count ), 'intro' => 'You asked us to remind you about these fights. Here are the details.' );
		}
		if ( array( 'new_bout' ) === $kinds ) {
			return $one
				? array( 'subject' => 'New fight announced: ' . $one, 'headline' => 'New fight announced: ' . $one, 'intro' => 'A fighter you follow has a new fight on the calendar.' )
				: array( 'subject' => $who ? ( 1 === count( $names ) ? sprintf( '%s has %d new fights', $who, $count ) : $who . ' have new fights' ) : sprintf( '%d new fights for fighters you follow', $count ), 'headline' => sprintf( '%d new fights for fighters you follow', $count ), 'intro' => 'Fighters you follow have new fights on the calendar.' );
		}
		if ( ! array_diff( $kinds, array( 'cancelled', 'postponed' ) ) ) {
			// A postponed fight keeps its reminder, which follows the new date once it is set; a cancelled one loses it.
			$what = array( 'cancelled' ) === $kinds ? 'cancelled' : ( array( 'postponed' ) === $kinds ? 'postponed' : 'off' );
			if ( $one ) {
				$intro = array(
					'cancelled' => 'You asked for a reminder about this fight, but it has been cancelled. No reminder will be sent.',
					'postponed' => 'You asked for a reminder about this fight, but it has been postponed. Your reminder stays on and will follow the new date once it is set.',
					'off'       => 'You asked for a reminder about this fight. Here is what changed.',
				)[ $what ];
				$label = 'off' === $what ? 'Fight update' : self::kind_label( $what );
				return array( 'subject' => $label . ': ' . $one, 'headline' => $label . ': ' . $one, 'intro' => $intro );
			}
			return array( 'subject' => sprintf( 'Update on %d fights you asked about', $count ), 'headline' => sprintf( '%d fights you asked about will not go ahead as planned', $count ), 'intro' => 'You asked for reminders about these fights. Cancelled fights will not be reminded; postponed ones will follow their new date once it is set.' );
		}
		if ( $one ) {
			$label = 1 === count( $kinds ) ? self::kind_label( $kinds[0] ) : 'Fight update';
			return array( 'subject' => $label . ': ' . $one, 'headline' => $label . ': ' . $one, 'intro' => 'There is an update to a fight involving a fighter you follow.' );
		}
		return array( 'subject' => $who ? 'Fight updates: ' . $who : sprintf( '%d fight updates for fighters you follow', $count ), 'headline' => sprintf( '%d fight updates for fighters you follow', $count ), 'intro' => 'Here is what changed for the fighters you follow.' );
	}

	/** One fight: the event and when. Several: each matchup with its date, so the inbox line shows who fights without opening the email. */
	private function preheader( array $events, array $glance ): string {
		if ( ! $events ) { return ''; }
		if ( count( $glance ) < 2 ) { return trim( $events[0]['title'] . ' · ' . ( $events[0]['state'] ? $events[0]['state_label'] : $events[0]['when'] ), ' ·' ); }
		$more = count( $glance ) - 3;
		return implode( ' · ', array_slice( $glance, 0, 3 ) ) . ( $more > 0 ? ' · +' . $more . ' more' : '' );
	}

	/** What changed, in the reader's words and timezone. Items queued before payloads carried 'previous' fall back to their stored note. */
	private function note( array $p, string $zone ): string {
		$kind = (string) ( $p['kind'] ?? '' );
		$prev = (array) ( $p['previous'] ?? array() );
		// A cancelled or postponed event is stated once, on the event itself.
		if ( 'postponed' === $kind ) { return ''; }
		if ( 'cancelled' === $kind ) { return 'cancelled' === ( $p['event_status'] ?? '' ) ? '' : 'This fight is off the card.'; }
		if ( 'schedule_changed' === $kind && $prev ) { return $this->schedule_note( $prev, $p, $zone ); }
		if ( 'opponent_changed' === $kind && $prev ) { return $this->opponent_note( $prev, $p ); }
		$note = (string) ( $p['change_note'] ?? '' );
		return self::DEFAULT_NEW_NOTE === $note ? '' : $note;
	}

	private function schedule_note( array $old, array $new, string $zone ): string {
		$utc   = new \DateTimeZone( 'UTC' );
		$start = static fn( array $x ): ?\DateTimeImmutable => empty( $x['event_datetime_utc'] ) ? null : ( new \DateTimeImmutable( (string) $x['event_datetime_utc'], $utc ) )->setTimezone( new \DateTimeZone( $zone ) );
		$day   = static fn( array $x ): ?\DateTimeImmutable => $start( $x ) ?? ( empty( $x['event_date'] ) ? null : new \DateTimeImmutable( (string) $x['event_date'], $utc ) );
		$a     = $start( $old ); $b = $start( $new );
		// With both start times known the reader's own calendar day decides; otherwise only the source date can.
		$moved = $a && $b ? $a->format( 'Y-m-d' ) !== $b->format( 'Y-m-d' ) : (string) ( $old['event_date'] ?? '' ) !== (string) ( $new['event_date'] ?? '' );
		if ( $moved ) {
			$from = $day( $old ); $to = $day( $new );
			if ( ! $from || ! $to ) { return 'The date has changed.'; }
			$format = $from->format( 'Y' ) === $to->format( 'Y' ) ? 'l, F j' : 'l, F j, Y';
			return 'Moved from ' . $from->format( $format ) . ' to ' . $to->format( $format ) . '.';
		}
		if ( $a && $b ) { return $a->format( 'H:i' ) === $b->format( 'H:i' ) ? 'The schedule has been updated.' : 'Start time moved from ' . $a->format( 'H:i' ) . ' to ' . $b->format( 'H:i T' ) . '.'; }
		return $b ? 'Start time confirmed: ' . $b->format( 'H:i T' ) . '.' : 'The start time is to be confirmed again.';
	}

	/** Neutral on purpose: followers of the fighter who stepped in read the same line as followers of the one who stayed. */
	private function opponent_note( array $old, array $new ): string {
		$corners = static function ( array $x ): array {
			$names = array();
			foreach ( array( 'fighter_a_name', 'fighter_b_name' ) as $key ) {
				$name = trim( (string) preg_replace( '/\s+/', ' ', (string) ( $x[ $key ] ?? '' ) ) );
				if ( '' !== $name && ! preg_match( '/^(tba|tbd|to be (announced|determined))$/i', $name ) ) { $names[ mb_strtolower( $name ) ] = $name; }
			}
			return $names;
		};
		$before = $corners( $old ); $after = $corners( $new );
		$in     = array_values( array_diff_key( $after, $before ) ); $out = array_values( array_diff_key( $before, $after ) );
		if ( 1 === count( $in ) && 1 === count( $out ) ) { return $in[0] . ' replaces ' . $out[0] . '.'; }
		if ( 1 === count( $in ) && ! $out ) { return $in[0] . ' is confirmed as the opponent.'; }
		if ( ! $in && 1 === count( $out ) ) { return $out[0] . ' is out. A new opponent is to be announced.'; }
		return $before ? 'Previously ' . implode( ' vs ', $before ) . '.' : 'The matchup has changed.';
	}

	/** "Dec 19" in the reader's timezone, for the inbox preview line. */
	private function short_date( array $p, string $zone ): string {
		if ( ! empty( $p['event_datetime_utc'] ) ) { return ( new \DateTimeImmutable( (string) $p['event_datetime_utc'], new \DateTimeZone( 'UTC' ) ) )->setTimezone( new \DateTimeZone( $zone ) )->format( 'M j' ); }
		return empty( $p['event_date'] ) ? 'date TBC' : ( new \DateTimeImmutable( (string) $p['event_date'], new \DateTimeZone( 'UTC' ) ) )->format( 'M j' );
	}

	private function fighter( int $id, string $name, array $followed, Repository $repo ): array {
		$public = $id ? $repo->public_fighter( $id ) : null;
		$photo  = '';
		if ( $public ) {
			foreach ( AbstractRestController::fighter_image_ids( (int) $public['wp_post_id'] ) as $attachment_id ) {
				// The hard-cropped square size: Outlook ignores object-fit, so the file itself must be square.
				$url = wp_get_attachment_image_url( $attachment_id, 'thumbnail' );
				if ( $url ) { $photo = $url; break; }
			}
		}
		$name  = '' !== trim( $name ) ? trim( $name ) : 'TBA';
		$words = preg_split( '/\s+/', $name ) ?: array( $name );
		$initials = mb_strtoupper( mb_substr( $words[0], 0, 1 ) . ( count( $words ) > 1 ? mb_substr( (string) end( $words ), 0, 1 ) : '' ) );
		return array( 'name' => $name, 'url' => (string) ( $public['profile_url'] ?? '' ), 'photo' => $photo, 'initials' => $initials, 'followed' => $id > 0 && isset( $followed[ $id ] ) );
	}

	private function date_label( array $p, string $zone ): string {
		if ( ! empty( $p['event_datetime_utc'] ) ) {
			$local = ( new \DateTimeImmutable( (string) $p['event_datetime_utc'], new \DateTimeZone( 'UTC' ) ) )->setTimezone( new \DateTimeZone( $zone ) );
			// A no-break space keeps the zone on the same line as the time on a narrow screen.
			return $local->format( 'l, F j, Y · H:i' ) . "\u{00A0}" . $local->format( 'T' );
		}
		if ( empty( $p['event_date'] ) ) { return 'Date to be confirmed'; }
		return ( new \DateTimeImmutable( (string) $p['event_date'], new \DateTimeZone( 'UTC' ) ) )->format( 'l, F j, Y' ) . ' · start time to be confirmed';
	}

	private function place_label( array $p ): string {
		$venue = trim( (string) ( $p['venue'] ?? '' ) ); $location = trim( (string) ( $p['location'] ?? '' ) );
		if ( '' !== $venue && '' !== $location && false !== stripos( $location, $venue ) ) { return $location; }
		return implode( ', ', array_filter( array( $venue, $location ) ) );
	}

	/** No reminder for a fight that is off: the event may go ahead without it. */
	private function reminder_available( array $p, string $zone ): bool { return ! in_array( $p['event_status'] ?? '', array( 'cancelled','postponed' ), true ) && ! in_array( $p['bout_status'] ?? '', array( 'cancelled','hidden' ), true ) && Reminders::in_time( (string) ( $p['event_date'] ?? '' ), ( $p['event_datetime_utc'] ?? null ) ?: null, $zone ); }

	private function text( array $m ): string {
		$text = $m['headline'] . "\n" . $m['intro'] . "\n\n";
		foreach ( $m['events'] as $event ) {
			$text .= trim( $event['promotion'] . ' — ' . $event['title'], ' —' ) . "\n" . ( $event['state'] ? mb_strtoupper( $event['state_label'] ) . ' (was ' . $event['when'] . ")\n" : $event['when'] . "\n" ) . ( $event['where'] ? $event['where'] . "\n" : '' );
			foreach ( $event['bouts'] as $bout ) {
				$text .= "\n" . implode( ', ', $bout['labels'] ) . ': ' . $bout['a']['name'] . ' vs ' . $bout['b']['name'] . ( $bout['weight_class'] ? ' (' . $bout['weight_class'] . ')' : '' ) . "\n";
				if ( $bout['note'] ) { $text .= $bout['note'] . "\n"; }
				if ( $bout['remind_url'] ) { $text .= $bout['remind_label'] . ': ' . $bout['remind_url'] . "\n"; }
			}
			$text .= "\nView event and full card: " . $event['url'] . "\n\n";
		}
		if ( ! $m['single'] ) { $text .= 'Open the fight calendar: ' . $m['calendar_url'] . "\n\n"; }
		$text .= $m['reason'] . "\nManage notifications: " . $m['account_url'] . "\nUnsubscribe: " . $m['unsubscribe_url'];
		return $text;
	}

	private static function render( array $m ): string {
		ob_start();
		include MMAF_PLUGIN_DIR . 'templates/email/notification.php';
		return (string) ob_get_clean();
	}

	/** The light-on-dark logo for the email header; an empty string falls back to the site name as text. */
	private static function logo_url(): string {
		$custom = (int) get_theme_mod( 'mmaf_dark_logo' );
		$url    = $custom ? (string) wp_get_attachment_image_url( $custom, 'medium' ) : '';
		if ( '' === $url && is_file( get_template_directory() . '/assets/dist/images/logo-dark.png' ) ) { $url = get_template_directory_uri() . '/assets/dist/images/logo-dark.png'; }
		return (string) apply_filters( 'mmaf_notifications_email_logo_url', $url );
	}

	/** Up to three names in full; a longer list keeps the first $keep and counts the rest. */
	private static function sentence_list( array $names, int $keep = 3 ): string {
		$names = array_values( $names );
		if ( count( $names ) > 3 ) { return implode( ', ', array_slice( $names, 0, $keep ) ) . ' and ' . ( count( $names ) - $keep ) . ' more'; }
		$last = array_pop( $names );
		return $names ? implode( ', ', $names ) . ' and ' . $last : (string) $last;
	}

	public static function kind_label( string $kind ): string { return array( 'new_bout'=>'New fight','schedule_changed'=>'Schedule changed','opponent_changed'=>'Opponent changed','cancelled'=>'Cancelled','postponed'=>'Postponed','reminder'=>'Reminder' )[ $kind ] ?? 'Update'; }
}
