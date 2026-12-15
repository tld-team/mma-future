<?php
namespace MMAF\DataEngine\Services\Push;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * When a push may go out. Plain functions of UTC strings and a time zone, so they can be tested without a database.
 * Every time here is 'Y-m-d H:i:s' in UTC unless its name says local.
 */
final class Rules {
	/** Quiet hours, reader-local: from 23:00 until 08:00 nothing that can wait is sent. */
	public const QUIET_FROM = 23;
	public const QUIET_UNTIL = 8;
	/** "Starting soon" goes this many minutes before a known start. */
	public const SOON_MINUTES = 60;

	public static function local( string $utc, string $timezone ): \DateTimeImmutable {
		return ( new \DateTimeImmutable( $utc, new \DateTimeZone( 'UTC' ) ) )->setTimezone( new \DateTimeZone( $timezone ) );
	}

	public static function utc( \DateTimeImmutable $time ): string {
		return $time->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	public static function quiet( string $utc, string $timezone ): bool {
		$hour = (int) self::local( $utc, $timezone )->format( 'G' );
		return $hour >= self::QUIET_FROM || $hour < self::QUIET_UNTIL;
	}

	/** The next 08:00 reader-local: today's when it is still ahead, otherwise tomorrow's. */
	public static function next_morning( string $utc, string $timezone ): string {
		$local   = self::local( $utc, $timezone );
		$morning = $local->setTime( self::QUIET_UNTIL, 0 );
		return self::utc( $morning > $local ? $morning : $morning->modify( '+1 day' ) );
	}

	/** $utc itself, or the end of the quiet hours it falls in. */
	public static function outside_quiet( string $utc, string $timezone ): string {
		return self::quiet( $utc, $timezone ) ? self::next_morning( $utc, $timezone ) : $utc;
	}

	/** @return array{0:string,1:string} Start and end of the reader's local day around $utc, in UTC. */
	public static function local_day( string $utc, string $timezone ): array {
		$start = self::local( $utc, $timezone )->setTime( 0, 0 );
		return array( self::utc( $start ), self::utc( $start->modify( '+1 day' ) ) );
	}

	/**
	 * Whether news about an event would arrive after it began: a known start has passed, or, with only a date,
	 * that date is already behind in the reader's zone (on the day itself the card may not have started).
	 */
	public static function event_begun( array $event, string $timezone, string $now ): bool {
		if ( ! empty( $event['event_datetime_utc'] ) ) { return (string) $event['event_datetime_utc'] <= $now; }
		$date = (string) ( $event['event_date'] ?? '' );
		return '' !== $date && $date < self::local( $now, $timezone )->format( 'Y-m-d' );
	}

	/** After this a message about the event is no longer worth sending: its start, or the end of its date reader-local. */
	public static function event_expiry( array $event, string $timezone ): string {
		if ( ! empty( $event['event_datetime_utc'] ) ) { return (string) $event['event_datetime_utc']; }
		$date = (string) ( $event['event_date'] ?? '' );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) { return gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ); }
		return self::utc( ( new \DateTimeImmutable( $date . ' 00:00:00', new \DateTimeZone( $timezone ) ) )->modify( '+1 day' ) );
	}

	/**
	 * The two automatic reminders for an event, each with when it is due and when it stops being worth sending.
	 *
	 * The day-before reminder follows the email reminder (24 hours before a known start, otherwise 09:00 reader-local the day before);
	 * when that falls in quiet hours it moves to 08:00. "Starting soon" exists only for a known start and is dropped, not delayed,
	 * when it would land in quiet hours: an alert at 02:00 about a fight at 03:00 is the intrusion this feature avoids.
	 *
	 * @return array{day:?array{due:string,expires:string},soon:?array{due:string,expires:string}}
	 */
	public static function reminder_times( string $event_date, ?string $start_utc, string $timezone ): array {
		$utc_zone = new \DateTimeZone( 'UTC' );
		if ( $start_utc ) {
			$start = new \DateTimeImmutable( $start_utc, $utc_zone );
			$day   = self::outside_quiet( $start->modify( '-24 hours' )->format( 'Y-m-d H:i:s' ), $timezone );
			$soon  = $start->modify( '-' . self::SOON_MINUTES . ' minutes' )->format( 'Y-m-d H:i:s' );
			return array(
				// Moved by quiet hours to within three hours of the start, the day-before reminder would only repeat "Starting soon".
				'day'  => $day < $start->modify( '-3 hours' )->format( 'Y-m-d H:i:s' ) ? array( 'due' => $day, 'expires' => $start->modify( '-2 hours' )->format( 'Y-m-d H:i:s' ) ) : null,
				'soon' => self::quiet( $soon, $timezone ) ? null : array( 'due' => $soon, 'expires' => $start_utc ),
			);
		}
		$day = self::utc( ( new \DateTimeImmutable( $event_date . ' 09:00:00', new \DateTimeZone( $timezone ) ) )->modify( '-1 day' ) );
		return array( 'day' => array( 'due' => $day, 'expires' => self::utc( new \DateTimeImmutable( $event_date . ' 00:00:00', new \DateTimeZone( $timezone ) ) ) ), 'soon' => null );
	}

	/** "Today", "Tomorrow" or the weekday of the event, seen from the moment the reminder is read. */
	public static function day_word( string $event_date, ?string $start_utc, string $timezone, string $now ): string {
		$event = $start_utc ? self::local( $start_utc, $timezone ) : new \DateTimeImmutable( $event_date . ' 12:00:00', new \DateTimeZone( $timezone ) );
		$today = self::local( $now, $timezone )->setTime( 0, 0 );
		$days  = (int) $today->diff( $event->setTime( 0, 0 ) )->format( '%r%a' );
		return 0 === $days ? 'Today' : ( 1 === $days ? 'Tomorrow' : $event->format( 'l' ) );
	}
}
