<?php
namespace MMAF\DataEngine\Services\Community;

use MMAF\DataEngine\Migrations\Schema as CanonicalSchema;
use MMAF\DataEngine\Repositories\PublicReadRepository;
use MMAF\DataEngine\Repositories\RankingRunRepository;
use MMAF\DataEngine\Services\PublicCacheService;
use MMAF\DataEngine\Services\PublicReadService;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The fan ranking: every counted men's or women's list gives the fighters in its first 30 places points by position,
 * and the totals rank the fighters. Only those two lists score, and only their Top 30: places 31 to 100 are the
 * reader's extended list, and their private lists are their own. Neither is ever counted.
 *
 * There is no stored total per fighter. The standings are one GROUP BY over the list items, cached until the next save
 * (and for at most five minutes), so they cannot drift from the lists, and a deleted account, a moderated reader, a
 * list nobody has touched for a year or a fighter who signs with the UFC needs no recalculation. A fighter is ranked
 * only while the official ranking lists them on their own gender's board.
 */
final class FanRanking {
	/** The single mixed list of releases before 2.26.0. Kept only so the one-off conversion can find those rows. */
	public const BOARD   = 'overall';
	public const MALE    = 'male';
	public const FEMALE  = 'female';
	public const SCORING = array( self::MALE, self::FEMALE );

	/**
	 * Points for places 1 to 21, in hundredths. From 22 down, every place is worth one hundredth less than the one above,
	 * so 22nd earns 0.79 and 30th, the last place that scores, earns 0.71.
	 */
	private const LEADING = array( 275, 242, 215, 193, 175, 160, 148, 139, 132, 127, 122, 117, 112, 108, 104, 100, 96, 92, 88, 85, 82 );

	/** @var array<string,array<int,int>> Official rank maps for this request, by run and board. */
	private static array $official = array();

	/** @return array<int,int> The default schedule: position (1-30) => points in hundredths. Deeper places earn nothing. */
	public static function default_points(): array {
		$points = array();
		for ( $position = 1; $position <= FanLists::OFFICIAL_SIZE; $position++ ) {
			$points[ $position ] = self::LEADING[ $position - 1 ] ?? ( FanLists::SIZE + 1 - $position );
		}
		return $points;
	}

	/**
	 * @return array<int,int> Position (1-30) => points in hundredths. The `mmaf_community_fan_points` filter may return
	 *                        its own list of 30 values. A list of 100, written while every place scored, is read for
	 *                        its first 30; any other length is ignored, so a ten-value schedule cannot be misread.
	 */
	public static function points(): array {
		$default = self::default_points();
		$custom  = apply_filters( 'mmaf_community_fan_points', array_values( $default ) );
		if ( ! is_array( $custom ) || ! in_array( count( $custom ), array( FanLists::OFFICIAL_SIZE, FanLists::SIZE ), true ) ) { return $default; }
		$points = array();
		foreach ( array_slice( array_values( $custom ), 0, FanLists::OFFICIAL_SIZE ) as $index => $value ) { $points[ $index + 1 ] = max( 0, (int) $value ); }
		return $points;
	}

	/** Hundredths as the two-decimal figure a page shows, e.g. 275 => "2.75". */
	public static function format_points( int $hundredths ): string {
		return number_format( $hundredths / 100, 2, '.', '' );
	}

	/** Called after anything that changes which picks count: a save, a removed account, a moderation decision. */
	public static function changed(): void {
		self::$official = array();
		update_option( 'mmaf_fan_revision', wp_generate_uuid4(), false );
	}

	/**
	 * Order aggregated rows: most points first, then most first places, then most lists, then the better official rank.
	 *
	 * @param array<int,array{fighter_id:int,points:int,picks:int,firsts:int}> $rows
	 * @param array<int,int>                                                    $official Fighter id => official rank; fighters missing from it are dropped.
	 * @return array<int,array{fighter_id:int,points:int,picks:int,firsts:int}>
	 */
	public static function order( array $rows, array $official ): array {
		$rows = array_values( array_filter( $rows, static fn( array $row ): bool => isset( $official[ $row['fighter_id'] ] ) ) );
		usort( $rows, static function ( array $a, array $b ) use ( $official ): int {
			return array( $b['points'], $b['firsts'], $b['picks'], $official[ $a['fighter_id'] ] ) <=> array( $a['points'], $a['firsts'], $a['picks'], $official[ $b['fighter_id'] ] );
		} );
		return $rows;
	}

	/**
	 * The men's and the women's standings, best first, with how many lists stand behind each: counted, waiting for the
	 * account-age rule (without them a board of brand-new readers reads as broken) and left out as more than a year old.
	 *
	 * @return array<string,array{lists:int,waiting:int,stale:int,next_counts_at:?string,rows:array<int,array{fighter_id:int,points:int,picks:int,firsts:int}>}>
	 */
	public function standings(): array {
		$points = self::points();
		$hours  = Config::fan_min_account_hours();
		$days   = FanLists::stale_days();
		$data   = PublicCacheService::remember( 'fan_standings', array( 'v3', (string) get_option( 'mmaf_fan_revision', '0' ), $points, $hours, $days ), function () use ( $points, $hours, $days ): array {
			global $wpdb;
			$tables = Schema::tables();
			$cases  = '';
			foreach ( $points as $position => $value ) { $cases .= ' WHEN ' . (int) $position . ' THEN ' . (int) $value; }
			$boards  = "'" . self::MALE . "','" . self::FEMALE . "'";
			$top     = (int) FanLists::OFFICIAL_SIZE; // A pick below the Top 30 is not a vote: it adds no points and is not counted as a list behind the fighter.
			$counted = "l.status='active' AND (p.status IS NULL OR p.status NOT IN ('hidden','shadow'))";
			$old     = gmdate( 'Y-m-d H:i:s', time() - $hours * HOUR_IN_SECONDS );
			$fresh   = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names, fixed board keys and integers built above.
			// Counted: active lists of accounts old enough to count, saved or confirmed within the year, unless a moderator has hidden or excluded the reader.
			$raw = $wpdb->get_results( $wpdb->prepare( "SELECT i.board_key, i.fighter_id, SUM(CASE i.position{$cases} ELSE 0 END) AS points, COUNT(*) AS picks, SUM(CASE WHEN i.position=1 THEN 1 ELSE 0 END) AS firsts FROM {$tables['fan_list_items']} i JOIN {$tables['fan_lists']} l ON l.id=i.list_id JOIN {$wpdb->users} u ON u.ID=l.user_id LEFT JOIN {$tables['profiles']} p ON p.user_id=l.user_id WHERE i.board_key IN ({$boards}) AND i.position<={$top} AND l.board_key=i.board_key AND {$counted} AND u.user_registered<=%s AND l.updated_at>%s GROUP BY i.board_key, i.fighter_id", $old, $fresh ), ARRAY_A ) ?: array();
			$sums = $wpdb->get_results( $wpdb->prepare( "SELECT l.board_key, SUM(CASE WHEN u.user_registered<=%s AND l.updated_at>%s THEN 1 ELSE 0 END) AS lists, SUM(CASE WHEN u.user_registered>%s AND l.updated_at>%s THEN 1 ELSE 0 END) AS waiting, SUM(CASE WHEN l.updated_at<=%s THEN 1 ELSE 0 END) AS stale, MIN(CASE WHEN u.user_registered>%s THEN u.user_registered END) AS first_registered FROM {$tables['fan_lists']} l JOIN {$wpdb->users} u ON u.ID=l.user_id LEFT JOIN {$tables['profiles']} p ON p.user_id=l.user_id WHERE l.board_key IN ({$boards}) AND {$counted} AND EXISTS (SELECT 1 FROM {$tables['fan_list_items']} x WHERE x.list_id=l.id) GROUP BY l.board_key", $old, $fresh, $old, $fresh, $fresh, $old ), ARRAY_A ) ?: array();
			// phpcs:enable
			$out = array();
			foreach ( self::SCORING as $board ) { $out[ $board ] = array( 'lists' => 0, 'waiting' => 0, 'stale' => 0, 'next_counts_at' => null, 'rows' => array() ); }
			foreach ( $sums as $sum ) {
				$first = isset( $sum['first_registered'] ) ? strtotime( (string) $sum['first_registered'] . ' UTC' ) : false;
				$out[ (string) $sum['board_key'] ] = array( 'lists' => (int) $sum['lists'], 'waiting' => (int) $sum['waiting'], 'stale' => (int) $sum['stale'], 'next_counts_at' => false !== $first ? gmdate( 'c', $first + $hours * HOUR_IN_SECONDS ) : null, 'rows' => array() );
			}
			$rows = array_fill_keys( self::SCORING, array() );
			foreach ( $raw as $row ) {
				$rows[ (string) $row['board_key'] ][] = array( 'fighter_id' => (int) $row['fighter_id'], 'points' => (int) $row['points'], 'picks' => (int) $row['picks'], 'firsts' => (int) $row['firsts'] );
			}
			// A list's own board decides which standings a pick joins, and the fighter must still be on that gender's
			// official board: a fighter whose gender is corrected leaves the other standings instead of scoring twice.
			foreach ( self::SCORING as $board ) { $out[ $board ]['rows'] = self::order( $rows[ $board ], self::official( $board ) ); }
			return $out;
		} );
		return is_array( $data ) && isset( $data[ self::MALE ], $data[ self::FEMALE ] ) ? $data : array();
	}

	/**
	 * The fan standings for any official board. Men's and women's are their own; a division board is its gender's
	 * standings narrowed to the fighters on it; the mixed boards (overall, ages) put men and women in one order.
	 *
	 * @return array<int,array{fighter_id:int,points:int,picks:int,firsts:int}>
	 */
	public function rows_for( string $board ): array {
		$standings = $this->standings();
		if ( ! $standings ) { return array(); }
		if ( in_array( $board, self::SCORING, true ) ) { return $standings[ $board ]['rows']; }
		if ( in_array( $board, FanLists::DIVISIONS, true ) ) {
			$official = self::official( $board );
			return array_values( array_filter( $standings[ FanLists::gender_of( $board ) ]['rows'], static fn( array $row ): bool => isset( $official[ $row['fighter_id'] ] ) ) );
		}
		return self::order( array_merge( $standings[ self::MALE ]['rows'], $standings[ self::FEMALE ]['rows'] ), self::official( $board ) );
	}

	/**
	 * The top of the fan ranking for a board. The public view stops at 30: deeper places are noise from a handful of lists.
	 *
	 * @return array{board:string,gender:string,lists:int,lists_male:int,lists_female:int,waiting:int,next_counts_at:?string,total:int,items:array<int,array<string,mixed>>}
	 */
	public function board( string $board, int $limit = 30 ): array {
		$board     = isset( PublicReadService::board_labels()[ $board ] ) ? $board : self::MALE;
		$standings = $this->standings();
		$genders   = in_array( $board, self::SCORING, true ) ? array( $board ) : ( in_array( $board, FanLists::DIVISIONS, true ) ? array( FanLists::gender_of( $board ) ) : self::SCORING );
		$rows      = $this->rows_for( $board );
		$official  = self::official( $board );
		$slice     = array_slice( $rows, 0, max( 1, min( 100, $limit ) ) );
		$fighters  = $this->fighters( array_column( $slice, 'fighter_id' ), 1 === count( $genders ) ? $genders[0] : self::MALE );
		$items     = array();
		foreach ( $slice as $index => $row ) {
			$fighter = $fighters[ $row['fighter_id'] ] ?? null;
			if ( ! $fighter ) { continue; }
			$fan_rank = $index + 1;
			$items[]  = $fighter + $row + array( 'fan_rank' => $fan_rank, 'board_rank' => $official[ $row['fighter_id'] ], 'difference' => $official[ $row['fighter_id'] ] - $fan_rank );
		}
		$sum = static fn( string $key ): int => (int) array_sum( array_map( static fn( string $g ): int => (int) ( $standings[ $g ][ $key ] ?? 0 ), $genders ) );
		$next = array_filter( array_map( static fn( string $g ): ?string => $standings[ $g ]['next_counts_at'] ?? null, $genders ) );
		sort( $next );
		return array(
			'board'          => $board,
			'gender'         => 1 === count( $genders ) ? $genders[0] : 'mixed',
			'lists'          => $sum( 'lists' ),
			'lists_male'     => (int) ( $standings[ self::MALE ]['lists'] ?? 0 ),
			'lists_female'   => (int) ( $standings[ self::FEMALE ]['lists'] ?? 0 ),
			'waiting'        => $sum( 'waiting' ),
			'next_counts_at' => $next ? (string) $next[0] : null,
			'total'          => count( $rows ),
			'items'          => $items,
		);
	}

	/**
	 * The fan rank of each fighter within their own gender's standings, for the tag on a fighter's page.
	 *
	 * @param int[] $fighter_ids
	 * @return array<int,array{rank:int,points:int,picks:int,firsts:int,board:string}> Fighters without a counted pick are absent. Points in hundredths.
	 */
	public function scores( array $fighter_ids ): array {
		$wanted = array_flip( array_map( 'intval', $fighter_ids ) );
		$scores = array();
		foreach ( $this->standings() as $board => $standing ) {
			foreach ( $standing['rows'] as $index => $row ) {
				if ( isset( $wanted[ $row['fighter_id'] ] ) ) { $scores[ $row['fighter_id'] ] = array( 'rank' => $index + 1, 'points' => $row['points'], 'picks' => $row['picks'], 'firsts' => $row['firsts'], 'board' => (string) $board ); }
			}
		}
		return $scores;
	}

	/** Counted lists behind both standings. */
	public function lists(): int {
		return (int) array_sum( array_column( $this->standings(), 'lists' ) );
	}

	/**
	 * What a list or the board shows for each fighter, from the same public card data as the fighter directory. The
	 * official rank and whether the fighter may be on the list are read from the list's own board.
	 *
	 * @param int[] $fighter_ids
	 * @return array<int,array<string,mixed>> Keyed by fighter id; fighters that are no longer public are absent.
	 */
	public function fighters( array $fighter_ids, string $board = self::MALE ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $fighter_ids ) ) ) );
		if ( ! $ids ) { return array(); }
		$table = CanonicalSchema::table_names()['fighters'];
		$posts = array();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name; the ids are integers.
		foreach ( $wpdb->get_results( "SELECT id,wp_post_id FROM {$table} WHERE id IN (" . implode( ',', $ids ) . ')', ARRAY_A ) ?: array() as $row ) {
			if ( (int) $row['wp_post_id'] > 0 ) { $posts[ (int) $row['wp_post_id'] ] = (int) $row['id']; }
		}
		$allowed = FanLists::allowed( $board );
		$out     = array();
		foreach ( $posts ? ( new PublicReadService() )->fighter_cards( array_keys( $posts ) ) : array() as $card ) {
			$fighter = $card['fighter'];
			$stats   = $card['stats'] ?? null;
			$rank    = $allowed[ (int) $fighter['id'] ] ?? null;
			if ( empty( $card['profile']['permalink'] ) ) { continue; }
			$out[ (int) $fighter['id'] ] = array(
				'fighter_id'    => (int) $fighter['id'],
				'display_name'  => (string) $fighter['display_name'],
				'nickname'      => (string) ( $fighter['nickname'] ?? '' ),
				'permalink'     => (string) $card['profile']['permalink'],
				'image_url'     => (string) ( $card['profile']['image']['url'] ?? '' ),
				'weight_class'  => (string) ( $fighter['weight_class'] ?? '' ),
				'nationality'   => (string) ( $fighter['nationality'] ?? '' ),
				'record'        => $stats ? $stats['wins'] . '-' . $stats['losses'] . ( $stats['draws'] ? '-' . $stats['draws'] : '' ) : '',
				'official_rank' => $rank,
				'eligible'      => null !== $rank,
				'in_ufc'        => ! empty( $fighter['in_ufc'] ),
				'ufc_status'    => \MMAF\DataEngine\Services\UfcSigningService::status_for( $fighter ),
			);
		}
		return $out;
	}

	/** @return array<int,int> Fighter id => rank on the official board, exactly as the public ranking numbers them. */
	public static function official( string $board ): array {
		$run = ( new RankingRunRepository() )->get_active_ranking_run_id();
		if ( ! $run ) { return array(); }
		$key = (int) $run . ':' . $board;
		if ( ! isset( self::$official[ $key ] ) ) { self::$official[ $key ] = ( new PublicReadRepository() )->rank_map( (int) $run, $board ); }
		return self::$official[ $key ];
	}
}
