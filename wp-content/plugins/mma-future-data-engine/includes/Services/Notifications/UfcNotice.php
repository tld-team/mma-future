<?php
namespace MMAF\DataEngine\Services\Notifications;

use MMAF\DataEngine\Services\UfcSigningService;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Tells a fighter's followers, once, that he signed with the UFC. UFC events are not on the MMA Future calendar,
 * so without this notice his followers would simply stop hearing about him.
 *
 * Queued as an email item (kind KIND, no bout) and, where push is on, a push message. Both are keyed per reader and
 * fighter, so a repeated confirmation never sends twice, and both are dropped at send time if the confirmation has
 * been corrected or the reader no longer follows him.
 */
final class UfcNotice {
	public const KIND = 'ufc_signed';

	/** Queues the notice for every follower. Only a current signing is news: a former UFC fighter still fights outside the UFC. */
	public static function queue( int $fighter_id ): int {
		if ( $fighter_id < 1 || ! Config::feature_enabled() ) { return 0; }
		global $wpdb;
		$table   = \MMAF\DataEngine\Migrations\Schema::table_names()['fighters'];
		$fighter = $wpdb->get_row( $wpdb->prepare( "SELECT id,display_name,in_ufc FROM $table WHERE id=%d AND deleted_soft=0", $fighter_id ), ARRAY_A );
		if ( ! $fighter || empty( $fighter['in_ufc'] ) || 'current' !== ( new UfcSigningService() )->exclusion_status( $fighter_id ) ) { return 0; }
		$repo    = new Repository();
		$users   = array_values( array_unique( array_map( 'intval', wp_list_pluck( $repo->subscribers_for( array( $fighter_id ) ), 'user_id' ) ) ) );
		$public  = $repo->public_fighter( $fighter_id );
		$payload = array( 'kind' => self::KIND, 'fighter_id' => $fighter_id, 'fighter_name' => (string) $fighter['display_name'] );
		$key     = hash( 'sha256', self::KIND . '|' . $fighter_id );
		$queued  = 0;
		foreach ( $users as $user_id ) {
			if ( $repo->notification_allowed( $user_id ) && $repo->add_item( $user_id, 0, self::KIND, $key, $payload ) ) { ++$queued; }
		}
		if ( \MMAF\DataEngine\Services\Push\Config::feature_enabled() ) {
			$text  = self::push_text( (string) $fighter['display_name'] );
			$queue = new \MMAF\DataEngine\Services\Push\Queue();
			foreach ( ( new \MMAF\DataEngine\Services\Push\Devices() )->reachable( $users ) as $user_id ) {
				if ( ! \MMAF\DataEngine\Services\Push\Preferences::wants( (int) $user_id, 'fights' ) ) { continue; }
				$queue->add( (int) $user_id, array( 'kind' => self::KIND, 'dedupe' => self::KIND . '|' . $fighter_id, 'title' => $text['title'], 'body' => $text['body'], 'url' => (string) ( $public['profile_url'] ?? home_url( '/account/' ) ), 'payload' => $payload, 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 3 * DAY_IN_SECONDS ) ) );
			}
		}
		return $queued;
	}

	/** Whether a queued notice is still true for this reader: the signing stands and the reader still follows him. */
	public static function still_valid( array $payload, array $followed_ids ): bool {
		$fighter_id = (int) ( $payload['fighter_id'] ?? 0 );
		if ( $fighter_id < 1 || ! in_array( $fighter_id, array_map( 'intval', $followed_ids ), true ) ) { return false; }
		global $wpdb;
		$table = \MMAF\DataEngine\Migrations\Schema::table_names()['fighters'];
		return 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT in_ufc FROM $table WHERE id=%d AND deleted_soft=0", $fighter_id ) );
	}

	/** @return array{title:string,body:string} */
	public static function push_text( string $name ): array {
		return array( 'title' => $name . ' signed with the UFC', 'body' => 'UFC fights are not on our calendar, so this is the last alert about him.' );
	}

	/** Subject, headline and text for the email; one notice per email, the names of all signings in it. */
	public static function email_copy( array $names ): array {
		$who  = self::names( $names );
		$one  = 1 === count( $names );
		return array(
			'subject'  => $who . ' signed with the UFC',
			'headline' => $who . ' signed with the UFC',
			'intro'    => 'MMA Future ranks fighters before they reach the UFC, so ' . ( $one ? 'he leaves' : 'they leave' ) . ' our ranking at its next update. UFC events are not on our calendar, so this is the last fight alert you will get about ' . ( $one ? 'him' : 'them' ) . '. You still follow ' . ( $one ? 'him' : 'them' ) . ' until you unfollow on your notifications page.',
			'eyebrow'  => 'Fighter news',
		);
	}

	private static function names( array $names ): string {
		$names = array_values( $names ); $last = array_pop( $names );
		return $names ? implode( ', ', $names ) . ' and ' . $last : (string) $last;
	}
}
