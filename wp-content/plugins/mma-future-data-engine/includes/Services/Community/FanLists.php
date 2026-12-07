<?php
namespace MMAF\DataEngine\Services\Community;

use MMAF\DataEngine\Migrations\Schema as CanonicalSchema;
use MMAF\DataEngine\Services\Notifications\Config as Accounts;
use MMAF\DataEngine\Services\PublicReadService;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * A reader's own rankings: a men's and a women's list of up to 100 fighters, which earn the fighters points in the fan
 * ranking, and a private list per division, which earns nothing and shows only to its owner. Each list is a row in
 * `mmaf_fan_lists` keyed by `board_key`; only the ranked positions are stored.
 * Writes go straight to the community tables and never take the canonical write lock.
 */
final class FanLists {
	public const SIZE = 100;
	/** The XP award for a first full list still asks for ten fighters, as it did when lists held ten. */
	public const AWARD_SIZE = 10;
	/** A list not saved or confirmed for this many days stops counting until its owner refreshes it. */
	public const STALE_DAYS = 365;
	/** The editor starts warning this many days before a list stops counting. */
	public const STALE_WARN_DAYS = 30;
	/** Private lists, one per official division board. */
	public const DIVISIONS = array( 'flyweight', 'bantamweight', 'featherweight', 'lightweight', 'welterweight', 'middleweight', 'light_heavyweight', 'heavyweight', 'women_strawweight', 'women_flyweight', 'women_bantamweight', 'women_featherweight' );
	/** Bumped once every mixed list of earlier releases has been split into a men's and a women's list. */
	public const LAYOUT_OPTION = 'mmaf_fan_lists_layout';
	public const LAYOUT        = '2';

	/** @return string[] Every list a reader can keep: the two that score first, then the divisions. */
	public static function boards(): array {
		return array_merge( FanRanking::SCORING, self::DIVISIONS );
	}

	public static function is_board( string $board ): bool {
		return in_array( $board, self::boards(), true );
	}

	/** Only the men's and the women's list give fighters points. */
	public static function is_scoring( string $board ): bool {
		return in_array( $board, FanRanking::SCORING, true );
	}

	/** The gender a list belongs to: women's divisions and the women's list are `female`, the rest `male`. */
	public static function gender_of( string $board ): string {
		return FanRanking::FEMALE === $board || str_starts_with( $board, 'women_' ) ? FanRanking::FEMALE : FanRanking::MALE;
	}

	/** "Men", "Women" or the division's name. */
	public static function label( string $board ): string {
		return PublicReadService::board_labels()[ $board ] ?? ucwords( str_replace( '_', ' ', $board ) );
	}

	/** The list's title, e.g. "Men’s Top 100" or "Lightweight Top 100". */
	public static function title( string $board ): string {
		$names = array( FanRanking::MALE => 'Men’s', FanRanking::FEMALE => 'Women’s' );
		return ( $names[ $board ] ?? self::label( $board ) ) . ' Top ' . self::SIZE;
	}

	public static function stale_days(): int {
		return max( 30, min( 3650, (int) apply_filters( 'mmaf_community_fan_stale_days', self::STALE_DAYS ) ) );
	}

	/**
	 * Whether a list last saved or confirmed at `$updated_at` (UTC, MySQL format) has stopped counting, or soon will.
	 *
	 * @return array{stale:bool,expiring:bool,expires_at:?string}
	 */
	public static function stale_state( string $updated_at, int $now, ?int $days = null ): array {
		$saved = strtotime( $updated_at . ' UTC' );
		if ( '' === $updated_at || false === $saved ) { return array( 'stale' => false, 'expiring' => false, 'expires_at' => null ); }
		$expires = $saved + ( $days ?? self::stale_days() ) * 86400;
		return array( 'stale' => $expires <= $now, 'expiring' => $expires > $now && $expires - $now <= self::STALE_WARN_DAYS * 86400, 'expires_at' => gmdate( 'c', $expires ) );
	}

	/**
	 * Split a mixed list into men and women, keeping the order within each.
	 *
	 * @param int[]                $ids     Fighter ids in ranked order.
	 * @param array<int,string>    $genders Fighter id => `male` or `female`; a missing id counts as male.
	 * @return array{male:int[],female:int[]}
	 */
	public static function split_by_gender( array $ids, array $genders ): array {
		$split = array( FanRanking::MALE => array(), FanRanking::FEMALE => array() );
		foreach ( $ids as $id ) { $split[ FanRanking::FEMALE === ( $genders[ $id ] ?? '' ) ? FanRanking::FEMALE : FanRanking::MALE ][] = (int) $id; }
		return $split;
	}

	/**
	 * The fighters a list may take, with their official rank: the official board of the same name. The men's division
	 * boards are not split by gender, so a division list is also held to its gender's board.
	 *
	 * @return array<int,int> Fighter id => official rank.
	 */
	public static function allowed( string $board ): array {
		$map = FanRanking::official( $board );
		if ( in_array( $board, self::DIVISIONS, true ) ) { $map = array_intersect_key( $map, FanRanking::official( self::gender_of( $board ) ) ); }
		return $map;
	}

	public function find( int $user_id, string $board ): ?array {
		global $wpdb;
		$table = Schema::tables()['fan_lists'];
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $user_id > 0 ? ( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id=%d AND board_key=%s", $user_id, $board ), ARRAY_A ) ?: null ) : null;
	}

	/** @return int[] Fighter ids in ranked order. */
	public function fighter_ids( int $user_id, string $board ): array {
		global $wpdb;
		$list = $this->find( $user_id, $board );
		if ( ! $list ) { return array(); }
		$table = Schema::tables()['fan_list_items'];
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT fighter_id FROM {$table} WHERE list_id=%d ORDER BY position", (int) $list['id'] ) ) ?: array() );
	}

	/**
	 * Every list this reader keeps, with how many fighters it holds. Lists of the old mixed layout are left out.
	 *
	 * @return array<string,array{id:int,count:int,revision:int,updated_at:string,status:string}> Keyed by board, in board order.
	 */
	public function all( int $user_id ): array {
		global $wpdb;
		if ( $user_id < 1 ) { return array(); }
		$t    = Schema::tables();
		$rows = array();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT l.id, l.board_key, l.revision, l.updated_at, l.status, COUNT(i.id) AS n FROM {$t['fan_lists']} l LEFT JOIN {$t['fan_list_items']} i ON i.list_id=l.id WHERE l.user_id=%d GROUP BY l.id, l.board_key, l.revision, l.updated_at, l.status", $user_id ), ARRAY_A ) ?: array() as $row ) {
			$rows[ (string) $row['board_key'] ] = array( 'id' => (int) $row['id'], 'count' => (int) $row['n'], 'revision' => (int) $row['revision'], 'updated_at' => (string) $row['updated_at'], 'status' => (string) $row['status'] );
		}
		$out = array();
		foreach ( self::boards() as $board ) { if ( isset( $rows[ $board ] ) ) { $out[ $board ] = $rows[ $board ]; } }
		return $out;
	}

	/** Whether the reader has ranked anyone on a list that scores: what props and the profile page are about. */
	public function has_scoring_picks( int $user_id ): bool {
		return $this->longest_scoring( $user_id ) > 0;
	}

	/** The length of the reader's longer scoring list. */
	public function longest_scoring( int $user_id ): int {
		$all = $this->all( $user_id );
		return max( 0, ...array_map( static fn( string $board ): int => (int) ( $all[ $board ]['count'] ?? 0 ), FanRanking::SCORING ) );
	}

	/** Whether this reader's picks count toward the fan ranking. Staff can keep lists, but they are not a fan's vote. */
	public function counts( int $user_id ): bool {
		return Config::is_reader( $user_id ) && Accounts::email_verified( $user_id );
	}

	/**
	 * The list as a page shows it: each position with the fighter's public card data and the points it earns.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function items( int $user_id, string $board ): array {
		$ids      = $this->fighter_ids( $user_id, $board );
		$fighters = ( new FanRanking() )->fighters( $ids, $board );
		$points   = self::is_scoring( $board ) ? FanRanking::points() : array();
		$items    = array();
		foreach ( $ids as $index => $id ) {
			$position = $index + 1;
			$fighter  = $fighters[ $id ] ?? array( 'fighter_id' => $id, 'display_name' => '', 'nickname' => '', 'permalink' => '', 'image_url' => '', 'weight_class' => '', 'nationality' => '', 'record' => '', 'official_rank' => null, 'eligible' => false, 'in_ufc' => false );
			$listed   = isset( $fighters[ $id ] );
			$items[]  = $fighter + array(
				'position' => $position,
				'points'   => $fighter['eligible'] ? (int) ( $points[ $position ] ?? 0 ) : 0,
				// A pick that no longer scores stays where the reader put it, with the reason shown beside it.
				'note'     => $fighter['eligible'] ? '' : ( ! $listed ? 'No longer listed' : ( $fighter['in_ufc'] ? \MMAF\DataEngine\Services\UfcSigningService::label( $fighter['ufc_status'] ?? null ) : 'Not ranked right now' ) ),
			);
		}
		return $items;
	}

	/** The reader's own view of one list, for the editor. */
	public function editable( int $user_id, string $board ): array {
		self::convert_own( $user_id );
		$list    = $this->find( $user_id, $board );
		$scoring = self::is_scoring( $board );
		$items   = $this->items( $user_id, $board );
		$stale   = $list && $items ? self::stale_state( (string) $list['updated_at'], time() ) : array( 'stale' => false, 'expiring' => false, 'expires_at' => null );
		$reader  = $this->counts( $user_id );
		$reason  = ! $scoring ? 'private' : ( ! $reader ? ( Config::is_reader( $user_id ) ? 'email' : 'staff' ) : ( $stale['stale'] ? 'stale' : '' ) );
		$overview = array();
		$all      = $this->all( $user_id );
		foreach ( self::boards() as $key ) {
			$row        = $all[ $key ] ?? null;
			$overview[] = array( 'board' => $key, 'label' => self::label( $key ), 'scoring' => self::is_scoring( $key ), 'count' => $row ? $row['count'] : 0, 'stale' => $row && $row['count'] > 0 && self::is_scoring( $key ) && self::stale_state( $row['updated_at'], time() )['stale'] );
		}
		$official = FanRanking::official( $board );
		return array(
			'board'       => $board,
			'label'       => self::label( $board ),
			'title'       => self::title( $board ),
			'scoring'     => $scoring,
			'revision'    => $list ? (int) $list['revision'] : 0,
			'size'        => self::SIZE,
			'points'      => $scoring ? array_values( FanRanking::points() ) : array(),
			'items'       => $items,
			// Only what the reader can act on. A moderator's decision (hidden, excluded) is never given away here.
			'counts'      => $scoring && $reader && ! $stale['stale'],
			'counts_from' => $scoring ? $this->counts_from( $user_id ) : null,
			'reason'      => $reason,
			'stale'       => $scoring && $stale['stale'],
			'expiring'    => $scoring && $stale['expiring'],
			'expires_at'  => $scoring ? $stale['expires_at'] : null,
			'updated_at'  => $list ? gmdate( 'c', (int) strtotime( (string) $list['updated_at'] . ' UTC' ) ) : null,
			'lists'       => $overview,
			// The editor searches this official board; fighters on it that the list cannot take are left out of the field.
			'field'       => array( 'board' => $board, 'exclude' => array_values( array_map( 'intval', array_keys( array_diff_key( $official, self::allowed( $board ) ) ) ) ) ),
		);
	}

	/**
	 * Whether this reader's list on a board counts in the fan ranking right now, and if not, why. The one answer the
	 * admin page and the editor share, so neither can drift from what the standings query does.
	 *
	 * Reasons: `counts`, `no_list`, `private` (a division list, never counted), `staff`, `email`, `hidden`, `shadow`,
	 * `recheck` (stored as uncounted before the account qualified; rechecking the lists fixes it), `stale` (not saved or
	 * confirmed for a year; `from` says since when), `waiting` (the account is younger than the account-age rule;
	 * `from` says when it counts).
	 *
	 * @param array<string,mixed>|null $profile The reader's profile row, when the caller already has it.
	 * @return array{counts:bool,reason:string,from:?string}
	 */
	public function standing( int $user_id, string $board, ?array $profile = null ): array {
		$list   = $this->find( $user_id, $board );
		$answer = static fn( string $reason, ?string $from = null ): array => array( 'counts' => 'counts' === $reason, 'reason' => $reason, 'from' => $from );
		if ( ! $list || ! $this->fighter_ids( $user_id, $board ) ) { return $answer( 'no_list' ); }
		if ( ! self::is_scoring( $board ) ) { return $answer( 'private' ); }
		if ( ! Config::is_reader( $user_id ) ) { return $answer( 'staff' ); }
		if ( ! Accounts::email_verified( $user_id ) ) { return $answer( 'email' ); }
		$profile = $profile ?? ( new Profiles() )->find_by_user( $user_id );
		$status  = $profile ? (string) $profile['status'] : 'active';
		if ( in_array( $status, array( 'hidden', 'shadow' ), true ) ) { return $answer( $status ); }
		if ( 'active' !== (string) $list['status'] ) { return $answer( 'recheck' ); }
		$stale = self::stale_state( (string) $list['updated_at'], time() );
		if ( $stale['stale'] ) { return $answer( 'stale', $stale['expires_at'] ); }
		$from = $this->counts_from( $user_id );
		return null !== $from ? $answer( 'waiting', $from ) : $answer( 'counts' );
	}

	/**
	 * Store again whether the reader's lists count. The status is written when a list is saved, so a reader who
	 * saved before confirming their email, or while they held a staff role, would otherwise stay uncounted for good.
	 *
	 * @return bool Whether anything changed.
	 */
	public function restamp( int $user_id ): bool {
		global $wpdb;
		if ( $user_id < 1 || ! Config::schema_ready() ) { return false; }
		$table  = Schema::tables()['fan_lists'];
		$status = $this->counts( $user_id ) ? 'active' : 'unlisted';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$changed = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status=%s WHERE user_id=%d AND status<>%s", $status, $user_id, $status ) );
		if ( $changed > 0 ) { FanRanking::changed(); }
		return $changed > 0;
	}

	/** Recheck every stored list, for lists saved before the status followed the account. @return int Readers changed. */
	public function restamp_all(): int {
		global $wpdb;
		if ( ! Config::schema_ready() ) { return 0; }
		$table   = Schema::tables()['fan_lists'];
		$changed = 0;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		foreach ( array_map( 'intval', $wpdb->get_col( "SELECT DISTINCT user_id FROM {$table}" ) ?: array() ) as $user_id ) {
			if ( $this->restamp( $user_id ) ) { $changed++; }
		}
		return $changed;
	}

	/**
	 * Hooked on added/updated/deleted_user_meta: confirming an email is what makes a reader's lists count.
	 *
	 * @param mixed $meta_ids
	 * @param mixed $user_id
	 * @param mixed $meta_key
	 */
	public static function verification_changed( $meta_ids, $user_id, $meta_key ): void {
		if ( '_mmaf_email_verified' === $meta_key ) { ( new self() )->restamp( (int) $user_id ); }
	}

	/**
	 * Hooked on set_user_role, add_user_role and remove_user_role: staff lists are kept but not counted.
	 *
	 * @param mixed $user_id
	 */
	public static function role_changed( $user_id ): void {
		( new self() )->restamp( (int) $user_id );
	}

	/**
	 * When a new account's picks start to count (ISO 8601, UTC), or null when they already do. A fresh account waits
	 * `fan_min_account_hours()`; saying so keeps a new reader from thinking their save did nothing.
	 */
	public function counts_from( int $user_id ): ?string {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user ) { return null; }
		$registered = strtotime( (string) $user->user_registered . ' UTC' );
		if ( false === $registered ) { return null; }
		$from = $registered + Config::fan_min_account_hours() * HOUR_IN_SECONDS;
		return $from > time() ? gmdate( 'c', $from ) : null;
	}

	/**
	 * Replace one of the reader's lists.
	 *
	 * @param mixed $fighter_ids The fighters in ranked order, best first. An empty list clears it.
	 * @param int   $revision    The revision the reader started from; a save from an older copy is refused.
	 * @throws ValidationFailed When the list itself is not acceptable.
	 * @throws Conflict         When the stored list has moved on.
	 */
	public function save( int $user_id, string $board, $fighter_ids, int $revision ): void {
		if ( ! self::is_board( $board ) ) { throw new ValidationFailed( array( 'fighters' => 'That list doesn’t exist.' ) ); }
		$ids = is_array( $fighter_ids ) ? array_values( array_map( 'absint', array_filter( $fighter_ids, 'is_scalar' ) ) ) : array();
		if ( ! is_array( $fighter_ids ) || count( $ids ) !== count( $fighter_ids ) || in_array( 0, $ids, true ) ) { throw new ValidationFailed( array( 'fighters' => 'That list couldn’t be read. Reload and try again.' ) ); }
		if ( count( $ids ) > self::SIZE ) { throw new ValidationFailed( array( 'fighters' => 'A list holds up to ' . self::SIZE . ' fighters.' ) ); }
		if ( count( array_unique( $ids ) ) !== count( $ids ) ) { throw new ValidationFailed( array( 'fighters' => 'A fighter can appear only once.' ) ); }
		self::convert_own( $user_id );
		// Only a fighter the official ranking lists on this board can be added. One already on the list may stay after leaving it.
		$added = array_diff( $ids, $this->fighter_ids( $user_id, $board ) );
		if ( $added && array_diff( $added, array_keys( self::allowed( $board ) ) ) ) { throw new ValidationFailed( array( 'fighters' => 'One of those fighters can’t be ranked on this list right now. Reload and try again.' ) ); }

		try { $this->write( $user_id, $board, $ids, $revision ); }
		catch ( Deadlocked $e ) { $this->write( $user_id, $board, $ids, $revision ); }
		if ( self::is_scoring( $board ) ) { FanRanking::changed(); }
		do_action( 'mmafc_top10_saved', $user_id, $board );
	}

	/**
	 * "My list is still current": keep a list counting for another year without changing it. The revision stays, so an
	 * open editor or a draft in the browser is still valid afterwards.
	 *
	 * @throws ValidationFailed When there is nothing to confirm.
	 */
	public function confirm( int $user_id, string $board ): void {
		global $wpdb;
		if ( ! self::is_scoring( $board ) ) { throw new ValidationFailed( array( 'fighters' => 'Only your men’s and women’s lists count toward the fan ranking.' ) ); }
		$list = $this->find( $user_id, $board );
		if ( ! $list || ! $this->fighter_ids( $user_id, $board ) ) { throw new ValidationFailed( array( 'fighters' => 'There is no list to confirm yet.' ) ); }
		$wpdb->update( Schema::tables()['fan_lists'], array( 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $list['id'] ) );
		FanRanking::changed();
	}

	/** One transaction: lock the list row, check the revision, replace the positions. */
	private function write( int $user_id, string $board, array $ids, int $revision ): void {
		global $wpdb;
		$tables = Schema::tables();
		$now    = gmdate( 'Y-m-d H:i:s' );
		$status = $this->counts( $user_id ) ? 'active' : 'unlisted';
		$quiet  = $wpdb->suppress_errors( true ); // A lost race is reported to the reader, not printed into the response.
		$wpdb->query( 'START TRANSACTION' );
		try {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
			$list = $wpdb->get_row( $wpdb->prepare( "SELECT id,revision FROM {$tables['fan_lists']} WHERE user_id=%d AND board_key=%s FOR UPDATE", $user_id, $board ), ARRAY_A );
			self::ensure( null !== $list || '' === (string) $wpdb->last_error );
			if ( ! $list ) {
				// Two first saves at once: the unique key lets one through and the other is told its copy is stale.
				if ( 0 !== $revision || false === $wpdb->insert( $tables['fan_lists'], array( 'user_id' => $user_id, 'board_key' => $board, 'revision' => 0, 'status' => $status, 'created_at' => $now, 'updated_at' => $now ) ) ) {
					self::ensure( false === stripos( (string) $wpdb->last_error, 'deadlock' ) );
					throw new Conflict( 'This list was changed somewhere else.' );
				}
				$list = array( 'id' => (int) $wpdb->insert_id, 'revision' => 0 );
			}
			if ( (int) $list['revision'] !== $revision ) { throw new Conflict( 'This list was changed somewhere else.' ); }
			$list_id = (int) $list['id'];
			$picked  = array();
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT fighter_id,picked_at FROM {$tables['fan_list_items']} WHERE list_id=%d", $list_id ), ARRAY_A ) ?: array() as $row ) { $picked[ (int) $row['fighter_id'] ] = (string) $row['picked_at']; }
			self::ensure( false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$tables['fan_list_items']} WHERE list_id=%d", $list_id ) ) );
			// picked_at survives a reorder: it records since when the reader has backed this fighter.
			self::insert_items( $list_id, $board, $ids, $picked, $now );
			self::ensure( false !== $wpdb->query( $wpdb->prepare( "UPDATE {$tables['fan_lists']} SET revision=revision+1,status=%s,updated_at=%s WHERE id=%d", $status, $now, $list_id ) ) );
			self::ensure( false !== $wpdb->query( 'COMMIT' ) );
			// phpcs:enable
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			throw $e;
		} finally {
			$wpdb->suppress_errors( $quiet );
		}
	}

	/**
	 * Insert a list's positions in one statement, numbered from 1 in the given order.
	 *
	 * @param int[]              $ids
	 * @param array<int,string>  $picked Fighter id => when they were first picked.
	 */
	private static function insert_items( int $list_id, string $board, array $ids, array $picked, string $now ): void {
		global $wpdb;
		if ( ! $ids ) { return; }
		$rows = array();
		$args = array();
		foreach ( array_values( $ids ) as $index => $fighter_id ) {
			$rows[] = '(%d,%s,%d,%d,%s)';
			array_push( $args, $list_id, $board, $index + 1, (int) $fighter_id, $picked[ (int) $fighter_id ] ?? $now );
		}
		$table = Schema::tables()['fan_list_items'];
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name; one placeholder group per row.
		self::ensure( false !== $wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (list_id,board_key,position,fighter_id,picked_at) VALUES " . implode( ',', $rows ), $args ) ) );
	}

	/** Turn a failed statement into an exception; a deadlock is the one failure worth a second attempt. */
	private static function ensure( bool $ok ): void {
		global $wpdb;
		if ( $ok ) { return; }
		if ( false !== stripos( (string) $wpdb->last_error, 'deadlock' ) ) { throw new Deadlocked( 'Deadlock while saving a fan list.' ); }
		throw new \RuntimeException( 'Your list could not be saved. Try again.' );
	}

	/* ---------- one-off conversion of the mixed Top 10 of earlier releases ---------- */

	/**
	 * Hooked on init: split the remaining mixed lists, a batch per request, until none are left. Costs one autoloaded
	 * option read once the work is done. Readers who arrive first have their own list split on the spot.
	 */
	public static function maybe_convert(): void {
		if ( self::LAYOUT === get_option( self::LAYOUT_OPTION ) || ! Config::schema_ready() ) { return; }
		global $wpdb;
		$lock = $wpdb->prefix . 'mmafc_convert';
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) { return; } // Another request is on it.
		try {
			$left = ( new self() )->convert_legacy( 200 );
			if ( 0 === $left ) { update_option( self::LAYOUT_OPTION, self::LAYOUT, true ); }
		} catch ( \Throwable $e ) {
			// Each list converts in its own transaction; the next request picks up where this one stopped.
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** @return int Mixed lists still waiting to be split after this batch. */
	public function convert_legacy( int $limit = 200 ): int {
		global $wpdb;
		$table = Schema::tables()['fan_lists'];
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		foreach ( array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE board_key=%s ORDER BY id LIMIT %d", FanRanking::BOARD, max( 1, $limit ) ) ) ?: array() ) as $list_id ) {
			try { $this->convert_list( $list_id ); }
			catch ( Deadlocked $e ) { $this->convert_list( $list_id ); }
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE board_key=%s", FanRanking::BOARD ) );
		// phpcs:enable
	}

	/** The reader's own mixed list, split before the editor or a save reads their lists. */
	private static function convert_own( int $user_id ): void {
		global $wpdb;
		if ( $user_id < 1 || self::LAYOUT === get_option( self::LAYOUT_OPTION ) ) { return; }
		$table = Schema::tables()['fan_lists'];
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE user_id=%d AND board_key=%s", $user_id, FanRanking::BOARD ) );
		if ( $id ) {
			try { ( new self() )->convert_list( $id ); }
			catch ( Deadlocked $e ) { ( new self() )->convert_list( $id ); }
		}
	}

	/**
	 * Split one mixed list in a transaction. The row is re-keyed to the gender with more picks, so its id (and the props
	 * given to it) stays; the other gender's picks move to a new list with the same status and dates. A list touched
	 * by another request first is left alone, so running this twice changes nothing.
	 *
	 * @return bool Whether the list was converted by this call.
	 */
	public function convert_list( int $list_id ): bool {
		global $wpdb;
		$t     = Schema::tables();
		$quiet = $wpdb->suppress_errors( true );
		$wpdb->query( 'START TRANSACTION' );
		try {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
			$list = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['fan_lists']} WHERE id=%d AND board_key=%s FOR UPDATE", $list_id, FanRanking::BOARD ), ARRAY_A );
			if ( ! $list ) { $wpdb->query( 'COMMIT' ); return false; }
			$user     = (int) $list['user_id'];
			$existing = array();
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id,board_key FROM {$t['fan_lists']} WHERE user_id=%d AND board_key IN (%s,%s) FOR UPDATE", $user, FanRanking::MALE, FanRanking::FEMALE ), ARRAY_A ) ?: array() as $row ) { $existing[ (string) $row['board_key'] ] = (int) $row['id']; }
			$picked = array();
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT fighter_id,picked_at FROM {$t['fan_list_items']} WHERE list_id=%d ORDER BY position", $list_id ), ARRAY_A ) ?: array() as $row ) { $picked[ (int) $row['fighter_id'] ] = (string) $row['picked_at']; }
			$split   = self::split_by_gender( array_keys( $picked ), self::genders( array_keys( $picked ) ) );
			$primary = count( $split[ FanRanking::FEMALE ] ) > count( $split[ FanRanking::MALE ] ) ? FanRanking::FEMALE : FanRanking::MALE;
			$other   = FanRanking::MALE === $primary ? FanRanking::FEMALE : FanRanking::MALE;
			self::ensure( false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$t['fan_list_items']} WHERE list_id=%d", $list_id ) ) );
			if ( ! isset( $existing[ $primary ] ) ) {
				self::ensure( false !== $wpdb->query( $wpdb->prepare( "UPDATE {$t['fan_lists']} SET board_key=%s, revision=revision+1 WHERE id=%d", $primary, $list_id ) ) );
				self::insert_items( $list_id, $primary, $split[ $primary ], $picked, (string) $list['updated_at'] );
			} else {
				// The reader saved a new list before this one was split: theirs is newer and wins. Props move to it.
				$wpdb->query( $wpdb->prepare( "UPDATE IGNORE {$t['ratings']} SET list_id=%d WHERE list_id=%d", $existing[ $primary ], $list_id ) );
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['ratings']} WHERE list_id=%d", $list_id ) );
				self::ensure( false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$t['fan_lists']} WHERE id=%d", $list_id ) ) );
			}
			if ( $split[ $other ] && ! isset( $existing[ $other ] ) ) {
				self::ensure( false !== $wpdb->insert( $t['fan_lists'], array( 'user_id' => $user, 'board_key' => $other, 'revision' => 1, 'status' => (string) $list['status'], 'created_at' => (string) $list['created_at'], 'updated_at' => (string) $list['updated_at'] ) ) );
				self::insert_items( (int) $wpdb->insert_id, $other, $split[ $other ], $picked, (string) $list['updated_at'] );
			}
			self::ensure( false !== $wpdb->query( 'COMMIT' ) );
			// phpcs:enable
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			throw $e;
		} finally {
			$wpdb->suppress_errors( $quiet );
		}
		FanRanking::changed();
		return true;
	}

	/**
	 * Each fighter's gender for the split: the official men's or women's board first, then the stored gender, then a
	 * women's weight class. Anyone else goes to the men's list, where an ineligible pick simply shows as not ranked.
	 *
	 * @param int[] $ids
	 * @return array<int,string>
	 */
	private static function genders( array $ids ): array {
		global $wpdb;
		$male    = FanRanking::official( FanRanking::MALE );
		$female  = FanRanking::official( FanRanking::FEMALE );
		$out     = array();
		$missing = array();
		foreach ( $ids as $id ) {
			if ( isset( $female[ $id ] ) ) { $out[ $id ] = FanRanking::FEMALE; }
			elseif ( isset( $male[ $id ] ) ) { $out[ $id ] = FanRanking::MALE; }
			else { $missing[] = (int) $id; }
		}
		if ( $missing ) {
			$table = CanonicalSchema::table_names()['fighters'];
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name; the ids are integers.
			foreach ( $wpdb->get_results( "SELECT id,gender,weight_class FROM {$table} WHERE id IN (" . implode( ',', $missing ) . ')', ARRAY_A ) ?: array() as $row ) {
				$out[ (int) $row['id'] ] = 'female' === (string) $row['gender'] || str_starts_with( (string) $row['weight_class'], 'women_' ) ? FanRanking::FEMALE : FanRanking::MALE;
			}
		}
		return $out;
	}
}
