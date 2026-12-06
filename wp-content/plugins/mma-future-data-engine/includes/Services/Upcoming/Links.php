<?php
namespace MMAF\DataEngine\Services\Upcoming;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Where the public calendar lives, and links that open one event on it.
 *
 * The calendar is a block (or shortcode) an editor places on any page, so its address is looked up rather than assumed:
 * a hard-coded "/calendar/" led to a 404 on a site where the block sits on the front page.
 */
final class Links {
	private const CACHE = 'mmaf_calendar_page_id';

	public static function register(): void {
		add_action( 'save_post_page', array( self::class, 'forget' ) );
		add_action( 'trashed_post', array( self::class, 'forget' ) );
		add_action( 'deleted_post', array( self::class, 'forget' ) );
		add_action( 'update_option_page_on_front', array( self::class, 'forget' ) );
	}

	public static function forget(): void { delete_transient( self::CACHE ); }

	/** The published page that shows the calendar; a page other than the front page wins. Falls back to the front page. */
	public static function page_url(): string {
		$pre = apply_filters( 'mmaf_calendar_page_url', null );
		if ( is_string( $pre ) && '' !== $pre ) { return $pre; }
		$id = get_transient( self::CACHE );
		if ( false === $id ) {
			global $wpdb;
			$front = (int) get_option( 'page_on_front' );
			$id    = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type='page' AND post_status='publish' AND (post_content LIKE %s OR post_content LIKE %s) ORDER BY (ID=%d) ASC, menu_order ASC, ID ASC LIMIT 1",
				'%<!-- wp:acf/event-calendar%', '%[mmaf_event_calendar%', $front
			) );
			set_transient( self::CACHE, $id, DAY_IN_SECONDS );
		}
		$url = (int) $id ? get_permalink( (int) $id ) : '';
		return $url ? (string) $url : home_url( '/' );
	}

	/**
	 * A link that opens one event's day on the calendar, in the reader's time zone, with that event's card open.
	 * Contract shared with the calendar renderer: calendar_month, calendar_date, calendar_tz, calendar_event and #mmaf-event-{id}.
	 *
	 * @param array $event Needs event_id and event_date; event_datetime_utc moves the date into the zone when it is known.
	 */
	public static function event_url( array $event, string $timezone ): string {
		$base = self::page_url();
		$id   = (int) ( $event['event_id'] ?? 0 );
		$zone = CalendarService::valid_timezone( $timezone );
		$date = '';
		if ( ! empty( $event['event_datetime_utc'] ) ) {
			$date = ( new \DateTimeImmutable( (string) $event['event_datetime_utc'], new \DateTimeZone( 'UTC' ) ) )->setTimezone( new \DateTimeZone( $zone ) )->format( 'Y-m-d' );
		} elseif ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $event['event_date'] ?? '' ) ) ) {
			$date = (string) $event['event_date'];
		}
		if ( ! $id || '' === $date ) { return $base; }
		$url = add_query_arg( array( 'calendar_month' => substr( $date, 0, 7 ), 'calendar_date' => $date, 'calendar_tz' => $zone, 'calendar_event' => $id ), $base );
		return $url . '#mmaf-event-' . $id;
	}
}
