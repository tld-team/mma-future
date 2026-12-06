<?php
namespace MMAF\DataEngine\Services\Community;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Props: a reader rates another reader's rankings (their men's and women's lists, shown together on the profile) as
 * Solid, Sharp or Elite (1, 2 or 3 points to their owner). One rating per reader per owner; it can be changed or
 * withdrawn. Only established readers may give props, never to themselves.
 *
 * The table's unique key is per list, from the time a reader had one list. A rating is therefore stored against the
 * owner's oldest scoring list and always looked up by owner and rater, so a second list never doubles it.
 */
final class Ratings {
	public const VALUES = array( 1 => 'Solid', 2 => 'Sharp', 3 => 'Elite' );
	/** Spotter: a complete profile and ten ranked fighters are enough to get there. */
	public const MIN_LEVEL = 2;

	/** @return array{1:int,2:int,3:int,count:int} Props on this reader's list that count. */
	public function totals( int $owner_user_id ): array {
		global $wpdb;
		$t      = Schema::tables();
		$totals = array( 1 => 0, 2 => 0, 3 => 0 );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT r.value, COUNT(*) AS n FROM {$t['ratings']} r LEFT JOIN {$t['profiles']} p ON p.user_id=r.rater_user_id WHERE r.owner_user_id=%d AND (p.status IS NULL OR p.status NOT IN ('hidden','shadow')) GROUP BY r.value", $owner_user_id ), ARRAY_A ) ?: array() as $row ) {
			if ( isset( $totals[ (int) $row['value'] ] ) ) { $totals[ (int) $row['value'] ] = (int) $row['n']; }
		}
		return $totals + array( 'count' => array_sum( $totals ) );
	}

	public function mine( int $rater_user_id, int $owner_user_id ): ?int {
		global $wpdb;
		$table = Schema::tables()['ratings'];
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT value FROM {$table} WHERE rater_user_id=%d AND owner_user_id=%d", $rater_user_id, $owner_user_id ) );
		return null === $value ? null : (int) $value;
	}

	/** Why this reader cannot give props to this profile's list, or '' when they can. */
	public function problem( int $rater_user_id, array $owner_profile ): string {
		$owner = (int) $owner_profile['user_id'];
		if ( 'hidden' === (string) $owner_profile['status'] || ! Config::is_reader( $owner ) ) { return 'These rankings can’t receive props.'; }
		if ( ! ( new FanLists() )->has_scoring_picks( $owner ) ) { return 'There are no rankings to rate yet.'; }
		if ( $rater_user_id < 1 ) { return 'Sign in to give props.'; }
		if ( $rater_user_id === $owner ) { return 'You can’t give props to your own rankings.'; }
		if ( ! Config::is_reader( $rater_user_id ) ) { return 'Staff accounts don’t give props.'; }
		$rater = ( new Profiles() )->find_by_user( $rater_user_id );
		// A shadowed reader may still rate, so nothing tells them; their props simply do not count.
		if ( ! $rater || 'hidden' === (string) $rater['status'] ) { return 'Set up your profile to give props.'; }
		if ( Reputation::summary( $rater_user_id, $rater )['level']['level'] < self::MIN_LEVEL ) { return 'Reach level ' . self::MIN_LEVEL . ' (' . Levels::NAMES[ self::MIN_LEVEL ] . ') to give props: add a photo, a name and a bio to your profile, and rank ten fighters.'; }
		// The same account-age rule as the fan ranking, so a batch of fresh accounts cannot rate a list to the top either.
		$from = ( new FanLists() )->counts_from( $rater_user_id );
		if ( null !== $from ) { return 'New accounts can give props from ' . wp_date( 'M j, H:i', (int) strtotime( $from ) ) . '.'; }
		return '';
	}

	/** What a viewer sees beside a reader's rankings: the totals, their own rating, and whether (or why not) they can rate. */
	public function state( int $viewer_user_id, array $owner_profile ): array {
		$owner   = (int) $owner_profile['user_id'];
		$problem = $this->problem( $viewer_user_id, $owner_profile );
		return array(
			'totals'   => $this->totals( $owner ),
			'mine'     => $viewer_user_id > 0 && $viewer_user_id !== $owner ? $this->mine( $viewer_user_id, $owner ) : null,
			'can_rate' => '' === $problem,
			'reason'   => $problem,
			'labels'   => self::VALUES,
		);
	}

	/**
	 * Give, change (or, with 0, withdraw) props on the rankings of the profile with this handle.
	 *
	 * @throws ValidationFailed When the rating is not allowed.
	 */
	public function rate( int $rater_user_id, string $handle, int $value ): array {
		global $wpdb;
		$owner_profile = ( new Profiles() )->find_by_handle( $handle );
		if ( ! $owner_profile ) { throw new ValidationFailed( array( 'props' => 'That profile doesn’t exist.' ) ); }
		if ( 0 !== $value && ! isset( self::VALUES[ $value ] ) ) { throw new ValidationFailed( array( 'props' => 'Choose Solid, Sharp or Elite.' ) ); }
		$owner = (int) $owner_profile['user_id'];
		$table = Schema::tables()['ratings'];
		if ( 0 === $value ) {
			$wpdb->delete( $table, array( 'rater_user_id' => $rater_user_id, 'owner_user_id' => $owner ) );
		} else {
			$problem = $this->problem( $rater_user_id, $owner_profile );
			if ( '' !== $problem ) { throw new ValidationFailed( array( 'props' => $problem ) ); }
			$now = gmdate( 'Y-m-d H:i:s' );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
			$mine = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE rater_user_id=%d AND owner_user_id=%d ORDER BY id LIMIT 1", $rater_user_id, $owner ) );
			if ( $mine ) {
				$wpdb->update( $table, array( 'value' => $value, 'updated_at' => $now ), array( 'id' => $mine ) );
			} else {
				$lists = Schema::tables()['fan_lists'];
				$list  = $wpdb->get_row( $wpdb->prepare( "SELECT id,revision FROM {$lists} WHERE user_id=%d AND board_key IN (%s,%s) ORDER BY id LIMIT 1", $owner, FanRanking::MALE, FanRanking::FEMALE ), ARRAY_A );
				$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (list_id,owner_user_id,rater_user_id,value,list_revision,created_at,updated_at) VALUES (%d,%d,%d,%d,%d,%s,%s) ON DUPLICATE KEY UPDATE value=VALUES(value), list_revision=VALUES(list_revision), updated_at=VALUES(updated_at)", (int) ( $list['id'] ?? 0 ), $owner, $rater_user_id, $value, (int) ( $list['revision'] ?? 0 ), $now, $now ) );
				$mine = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE rater_user_id=%d AND owner_user_id=%d ORDER BY id LIMIT 1", $rater_user_id, $owner ) );
			}
			// Two quick clicks may have raced to insert: one rating per reader stays.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE rater_user_id=%d AND owner_user_id=%d AND id<>%d", $rater_user_id, $owner, $mine ) );
			// phpcs:enable
		}
		Reputation::recalculate( $owner );
		return $this->state( $rater_user_id, $owner_profile );
	}
}
