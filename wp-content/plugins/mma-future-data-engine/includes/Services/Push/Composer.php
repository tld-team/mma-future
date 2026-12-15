<?php
namespace MMAF\DataEngine\Services\Push;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * What a push says. A notification shows a title and about two lines on a lock screen, so each one names the fight first
 * and leaves the rest to the page it opens. Plain functions of the stored payload, tested without a database.
 */
final class Composer {
	public const TITLE_MAX = 60;
	public const BODY_MAX = 140;

	/** "Doe vs Roe", the followed fighter first. */
	public static function matchup( array $p ): string {
		$a = trim( (string) ( $p['fighter_a_name'] ?? '' ) ); $b = trim( (string) ( $p['fighter_b_name'] ?? '' ) );
		$followed = array_map( 'intval', (array) ( $p['followed_ids'] ?? array() ) );
		if ( $followed && ! in_array( (int) ( $p['fighter_a_id'] ?? 0 ), $followed, true ) && in_array( (int) ( $p['fighter_b_id'] ?? 0 ), $followed, true ) ) { list( $a, $b ) = array( $b, $a ); }
		return '' !== $a && '' !== $b ? $a . ' vs ' . $b : ( $a ?: $b );
	}

	/** "Sat, Jan 17" or "Sat, Jan 17 · 19:00" in the reader's zone. */
	public static function when( array $p, string $timezone ): string {
		if ( ! empty( $p['event_datetime_utc'] ) ) { return Rules::local( (string) $p['event_datetime_utc'], $timezone )->format( 'D, M j · H:i' ); }
		$date = (string) ( $p['event_date'] ?? '' );
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? ( new \DateTimeImmutable( $date . ' 12:00:00' ) )->format( 'D, M j' ) : '';
	}

	/** @param array[] $payloads One per fight; several make one notification. @return array{title:string,body:string} */
	public static function new_fights( array $payloads, string $timezone ): array {
		$payloads = array_values( $payloads );
		if ( 1 === count( $payloads ) ) {
			$p = $payloads[0];
			return self::fit( 'Fight announced', implode( ' · ', array_filter( array( self::matchup( $p ), trim( (string) ( $p['event_title'] ?? '' ) ), self::when( $p, $timezone ) ) ) ) );
		}
		$names = array_map( array( self::class, 'matchup' ), $payloads );
		return self::fit( count( $payloads ) . ' new fights for fighters you follow', self::listing( $names ) );
	}

	/** @return array{title:string,body:string} */
	public static function fight_off( array $p, string $timezone ): array {
		$postponed = 'postponed' === ( $p['kind'] ?? '' );
		$event = trim( (string) ( $p['event_title'] ?? '' ) );
		$when  = self::when( $p, $timezone );
		if ( $postponed ) { return self::fit( 'Postponed: ' . self::matchup( $p ), ( '' !== $event ? $event : 'The event' ) . ' has been postponed. We’ll let you know the new date.' ); }
		return self::fit( 'Fight off: ' . self::matchup( $p ), 'It’s no longer on the ' . ( '' !== $event ? $event . ' card' : 'card' ) . ( '' !== $when ? ' for ' . $when : '' ) . '.' );
	}

	/**
	 * @param array[] $payloads The reader's followed fights on one event.
	 * @return array{title:string,body:string}
	 */
	public static function reminder_day( array $payloads, string $timezone, string $now ): array {
		$payloads = array_values( $payloads ); $p = $payloads[0];
		$word  = Rules::day_word( (string) ( $p['event_date'] ?? '' ), $p['event_datetime_utc'] ?? null, $timezone, $now );
		$title = 1 === count( $payloads ) ? $word . ': ' . self::matchup( $p ) : $word . ': ' . trim( (string) ( $p['event_title'] ?? '' ) );
		$event = trim( (string) ( $p['event_title'] ?? '' ) );
		$start = ! empty( $p['event_datetime_utc'] ) ? Rules::local( (string) $p['event_datetime_utc'], $timezone )->format( 'H:i' ) : '';
		$body  = 1 === count( $payloads )
			? ( '' !== $start ? $event . ' starts at ' . $start . ' your time.' : $event . ', ' . self::when( $p, $timezone ) . '.' )
			: self::listing( array_map( array( self::class, 'matchup' ), $payloads ) ) . ( '' !== $start ? '. Starts at ' . $start . ' your time.' : '.' );
		return self::fit( $title, $body );
	}

	/** @return array{title:string,body:string} */
	public static function reminder_soon( array $payloads, string $timezone ): array {
		$payloads = array_values( $payloads ); $p = $payloads[0];
		$start = Rules::local( (string) $p['event_datetime_utc'], $timezone )->format( 'H:i' );
		return self::fit( 'Starting soon: ' . trim( (string) ( $p['event_title'] ?? '' ) ), self::listing( array_map( array( self::class, 'matchup' ), $payloads ) ) . '. The event starts at ' . $start . '.' );
	}

	/** @return array{title:string,body:string} */
	public static function test(): array {
		return array( 'title' => 'Push notifications are on', 'body' => 'This is how fight news will reach this device.' );
	}

	/** "A", "A and B", "A, B and 3 more". */
	public static function listing( array $names ): string {
		$names = array_values( array_filter( array_map( 'strval', $names ) ) );
		$count = count( $names );
		if ( $count <= 2 ) { return implode( ' and ', $names ); }
		return $names[0] . ', ' . $names[1] . ' and ' . ( $count - 2 ) . ' more';
	}

	/** @return array{title:string,body:string} */
	public static function fit( string $title, string $body ): array {
		return array( 'title' => self::cut( $title, self::TITLE_MAX ), 'body' => self::cut( $body, self::BODY_MAX ) );
	}

	private static function cut( string $text, int $max ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( mb_strlen( $text, 'UTF-8' ) <= $max ) { return $text; }
		return rtrim( mb_substr( $text, 0, $max - 1, 'UTF-8' ) ) . '…';
	}
}
