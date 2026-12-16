<?php
require __DIR__ . '/bootstrap.php';

use MMAF\DataEngine\Migrations\Schema as CanonicalSchema;
use MMAF\DataEngine\Repositories\FighterRepository;
use MMAF\DataEngine\Repositories\RankingRunRepository;
use MMAF\DataEngine\Services\Community\Config;
use MMAF\DataEngine\Services\Community\Conflict;
use MMAF\DataEngine\Services\Community\FanBoard;
use MMAF\DataEngine\Services\Community\FanLists;
use MMAF\DataEngine\Services\Community\FanRanking;
use MMAF\DataEngine\Services\Community\Module;
use MMAF\DataEngine\Services\Community\Privacy;
use MMAF\DataEngine\Services\Community\Profiles;
use MMAF\DataEngine\Services\Community\Routes;
use MMAF\DataEngine\Services\Community\Schema;
use MMAF\DataEngine\Services\Community\ValidationFailed;

// Fan lists commit their own transactions, so this fixture writes real rows and removes them in the finally block.
// Templates are included at file scope on purpose (see verify-notification-pages.php); every variable is prefixed.
function assert_fan( bool $condition, string $message ): void { if ( ! $condition ) { throw new RuntimeException( $message ); } }

/** @return string The class of the exception a save raised, or '' when it succeeded. */
function fan_save( int $user_id, string $board, $ids, int $revision ): string {
	try { ( new FanLists() )->save( $user_id, $board, $ids, $revision ); return ''; } catch ( ValidationFailed | Conflict $e ) { return get_class( $e ); }
}

/** fighter id => [points in hundredths, picks, firsts], in fan-rank order, for the men's or the women's standings. */
function fan_table( string $board = 'male' ): array {
	$out = array();
	foreach ( ( new FanRanking() )->standings()[ $board ]['rows'] ?? array() as $row ) { $out[ $row['fighter_id'] ] = array( $row['points'], $row['picks'], $row['firsts'] ); }
	return $out;
}

global $wpdb;
require_once ABSPATH . 'wp-admin/includes/user.php';
add_filter( 'mmaf_notifications_feature_enabled', '__return_true' );
add_filter( 'mmaf_community_feature_enabled', '__return_true' );
add_filter( 'mmaf_community_area_enabled', '__return_true' );

$mmafc_f_suffix   = strtolower( wp_generate_password( 8, false, false ) );
$mmafc_f_canon    = CanonicalSchema::table_names();
$mmafc_f_tables   = Schema::tables();
$mmafc_f_runs     = new RankingRunRepository();
$mmafc_f_original = $mmafc_f_runs->get_active_ranking_run_id();
$mmafc_f_revision = get_option( 'mmaf_fan_revision', null );
$mmafc_f_hours    = get_option( Config::FAN_HOURS_OPTION, null );
$mmafc_f_layout   = get_option( FanLists::LAYOUT_OPTION, null );
$mmafc_f_get      = $_GET;
$mmafc_f_users    = array();
$mmafc_f_posts    = array();
$mmafc_f_ids      = array();
$mmafc_f_run      = 0;
$mmafc_f_done     = false;

try {
	// Ranked fighters. Men: $f[0]-$f[9] lightweights (men's #1-#10), $f[10] a middleweight (men's #11). Women: $f[11]-$f[14]
	// flyweights (women's #1-#4) and $f[15], a woman the official men's-division lightweight board also lists. $f[16] is unranked.
	// $f[17]-$f[47] are 31 heavyweights (men's #12-#42), enough to fill a list past its official Top 30.
	$mmafc_f_plan = array();
	for ( $mmafc_f_i = 0; $mmafc_f_i < 48; $mmafc_f_i++ ) {
		$mmafc_f_female = $mmafc_f_i >= 11 && $mmafc_f_i <= 15;
		$mmafc_f_class  = $mmafc_f_i >= 17 ? 'heavyweight' : ( $mmafc_f_i < 10 || 15 === $mmafc_f_i ? 'lightweight' : ( 10 === $mmafc_f_i || 16 === $mmafc_f_i ? 'middleweight' : 'women_flyweight' ) );
		$mmafc_f_name   = sprintf( 'Fan Fixture %02d %s', $mmafc_f_i + 1, $mmafc_f_suffix );
		$mmafc_f_post   = (int) wp_insert_post( array( 'post_type' => 'mmaf_fighter', 'post_status' => 'publish', 'post_title' => $mmafc_f_name ) );
		$mmafc_f_posts[] = $mmafc_f_post;
		$mmafc_f_ids[]   = ( new FighterRepository() )->insert( array( 'wp_post_id' => $mmafc_f_post, 'display_name' => $mmafc_f_name, 'normalized_name' => strtolower( $mmafc_f_name ), 'weight_class' => $mmafc_f_class, 'gender' => $mmafc_f_female ? 'female' : 'male', 'is_public' => 1, 'is_rankable' => 1, 'rankability_status' => 'rankable' ) );
		if ( 16 === $mmafc_f_i ) { continue; }
		$mmafc_f_plan[ $mmafc_f_i ] = array_merge( array( 'overall', $mmafc_f_female ? 'female' : 'male' ), 'women_flyweight' === $mmafc_f_class ? array( 'women_flyweight' ) : array( $mmafc_f_class ) );
	}
	$mmafc_f_run = $mmafc_f_runs->create( 'v1.7', \MMAF\DataEngine\Services\Formula\FormulaV17::config(), gmdate( 'Y-m-d' ), gmdate( 'Y-m-d H:i:s' ), 'completed', 'fan ranking fixture' );
	$mmafc_f_next = array();
	foreach ( $mmafc_f_plan as $mmafc_f_index => $mmafc_f_boards ) {
		foreach ( $mmafc_f_boards as $mmafc_f_board ) {
			$mmafc_f_next[ $mmafc_f_board ] = ( $mmafc_f_next[ $mmafc_f_board ] ?? 0 ) + 1;
			if ( false === $wpdb->insert( $mmafc_f_canon['ranking_snapshots'], array( 'ranking_run_id' => $mmafc_f_run, 'board_key' => $mmafc_f_board, 'fighter_id' => $mmafc_f_ids[ $mmafc_f_index ], 'rank_position' => $mmafc_f_next[ $mmafc_f_board ], 'total_score' => 50 - $mmafc_f_index, 'raw_score' => 50 - $mmafc_f_index, 'sample_size' => 2, 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) ) ) { throw new RuntimeException( $wpdb->last_error ); }
		}
	}
	$mmafc_f_runs->set_active_ranking_run_id( $mmafc_f_run );
	FanRanking::changed();
	$f = $mmafc_f_ids;

	// Readers a, b, c, deep, legacy and both are established accounts; "fresh" registered a moment ago; "staff" is an administrator.
	foreach ( array( 'a' => 'subscriber', 'b' => 'subscriber', 'c' => 'subscriber', 'deep' => 'subscriber', 'legacy' => 'subscriber', 'both' => 'subscriber', 'fresh' => 'subscriber', 'staff' => 'administrator' ) as $mmafc_f_label => $mmafc_f_role ) {
		$mmafc_f_user = wp_create_user( 'fan_' . $mmafc_f_label . '_' . $mmafc_f_suffix, wp_generate_password( 24, true, true ), 'fan-' . $mmafc_f_label . '-' . $mmafc_f_suffix . '@example.test' );
		if ( is_wp_error( $mmafc_f_user ) ) { throw new RuntimeException( $mmafc_f_user->get_error_message() ); }
		get_userdata( $mmafc_f_user )->set_role( $mmafc_f_role );
		update_user_meta( $mmafc_f_user, '_mmaf_email_verified', '1' );
		if ( 'fresh' !== $mmafc_f_label ) { $wpdb->update( $wpdb->users, array( 'user_registered' => gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ) ), array( 'ID' => $mmafc_f_user ) ); clean_user_cache( $mmafc_f_user ); }
		$mmafc_f_users[ $mmafc_f_label ] = (int) $mmafc_f_user;
	}
	$u     = $mmafc_f_users;
	$lists = new FanLists();
	$base  = count( fan_table() ); // Rows from other fixtures, if any, are not ours to judge.

	// Only the official Top 30 scores. A list may run on to 100, but place 31 and below earn nothing and back nobody.
	$mmafc_f_refused = static function ( callable $call ): bool { try { $call(); return false; } catch ( ValidationFailed $e ) { return true; } };
	$mmafc_f_deep    = array_slice( $f, 17, 31 );
	assert_fan( '' === fan_save( $u['deep'], 'male', $mmafc_f_deep, 0 ), 'A list longer than the official Top 30 could not be saved.' );
	$mmafc_f_view  = $lists->editable( $u['deep'], 'male' );
	$mmafc_f_table = fan_table();
	assert_fan( 31 === count( $mmafc_f_view['items'] ) && 30 === $mmafc_f_view['official_size'] && 100 === $mmafc_f_view['size'] && 275 === $mmafc_f_view['items'][0]['points'] && 71 === $mmafc_f_view['items'][29]['points'] && 0 === $mmafc_f_view['items'][30]['points'] && true === $mmafc_f_view['items'][30]['eligible'], 'Place 30 does not earn 0.71, or place 31 earns points.' );
	assert_fan( array( 275, 1, 1 ) === $mmafc_f_table[ $mmafc_f_deep[0] ] && array( 71, 1, 0 ) === $mmafc_f_table[ $mmafc_f_deep[29] ] && ! isset( $mmafc_f_table[ $mmafc_f_deep[30] ] ) && count( $mmafc_f_table ) === $base + 30, 'A fighter ranked below the official Top 30 is in the fan ranking, or one inside it is not.' );
	assert_fan( ! isset( ( new FanRanking() )->scores( array( $mmafc_f_deep[30] ) )[ $mmafc_f_deep[30] ] ) && isset( ( new FanRanking() )->scores( array( $mmafc_f_deep[29] ) )[ $mmafc_f_deep[29] ] ), 'A fighter’s page shows a fan rank earned from the extended list.' );
	$mmafc_f_swapped = $mmafc_f_deep;
	list( $mmafc_f_swapped[29], $mmafc_f_swapped[30] ) = array( $mmafc_f_deep[30], $mmafc_f_deep[29] );
	assert_fan( '' === fan_save( $u['deep'], 'male', $mmafc_f_swapped, 1 ) && array( 71, 1, 0 ) === fan_table()[ $mmafc_f_deep[30] ] && ! isset( fan_table()[ $mmafc_f_deep[29] ] ), 'Moving a fighter across place 30 does not change who scores.' );
	assert_fan( '' === fan_save( $u['deep'], 'male', array(), 2 ) && count( fan_table() ) === $base, 'A cleared list still counts.' );

	// The lists a reader keeps, and what a first men's list is worth.
	$mmafc_f_view = $lists->editable( $u['a'], 'male' );
	assert_fan( 0 === $mmafc_f_view['revision'] && array() === $mmafc_f_view['items'] && true === $mmafc_f_view['counts'] && true === $mmafc_f_view['scoring'] && false === $mmafc_f_view['private'] && 'Men’s Top 30' === $mmafc_f_view['title'] && 30 === count( $mmafc_f_view['points'] ) && array( 'male', 'female' ) === array_column( $mmafc_f_view['lists'], 'board' ), 'A reader without lists does not start from the two official lists, the men’s one scoring its Top 30.' );
	assert_fan( '' === fan_save( $u['a'], 'male', array_slice( $f, 0, 10 ), 0 ), 'A first men’s list could not be saved.' );
	$mmafc_f_view = $lists->editable( $u['a'], 'male' );
	assert_fan( 1 === $mmafc_f_view['revision'] && array_slice( $f, 0, 10 ) === array_column( $mmafc_f_view['items'], 'fighter_id' ) && array( 275, 242, 215, 193, 175, 160, 148, 139, 132, 127 ) === array_column( $mmafc_f_view['items'], 'points' ), 'The saved list does not come back in order with its points.' );
	assert_fan( $mmafc_f_view['items'][0]['display_name'] === 'Fan Fixture 01 ' . $mmafc_f_suffix && 1 === $mmafc_f_view['items'][0]['official_rank'] && '' !== $mmafc_f_view['items'][0]['permalink'], 'A pick is shown without the fighter’s public card data.' );
	$mmafc_f_table = fan_table();
	assert_fan( array( 275, 1, 1 ) === $mmafc_f_table[ $f[0] ] && array( 127, 1, 0 ) === $mmafc_f_table[ $f[9] ] && ! isset( $mmafc_f_table[ $f[10] ] ) && count( $mmafc_f_table ) === $base + 10, 'One list does not produce the expected standings.' );
	assert_fan( '' === fan_save( $u['a'], 'female', array( $f[12], $f[11] ), 0 ) && array( 275, 1, 1 ) === fan_table( 'female' )[ $f[12] ] && ! isset( fan_table()[ $f[12] ] ), 'The women’s list does not score in the women’s standings only.' );

	// A second reader: points add up, and a tie falls to the better official rank.
	assert_fan( '' === fan_save( $u['b'], 'male', array( $f[1], $f[0], $f[10] ), 0 ), 'A shorter list could not be saved.' );
	$mmafc_f_table = fan_table();
	assert_fan( array( 517, 2, 1 ) === $mmafc_f_table[ $f[0] ] && array( 517, 2, 1 ) === $mmafc_f_table[ $f[1] ] && array( 215, 1, 0 ) === $mmafc_f_table[ $f[10] ], 'Points from two lists were not added together.' );
	assert_fan( array_search( $f[0], array_keys( $mmafc_f_table ), true ) < array_search( $f[1], array_keys( $mmafc_f_table ), true ), 'A tie on points, first places and lists is not settled by the official rank.' );
	$mmafc_f_scores = ( new FanRanking() )->scores( array( $f[0], $f[12], $f[13] ) );
	assert_fan( isset( $mmafc_f_scores[ $f[0] ]['rank'] ) && 517 === $mmafc_f_scores[ $f[0] ]['points'] && 'male' === $mmafc_f_scores[ $f[0] ]['board'] && 'female' === $mmafc_f_scores[ $f[12] ]['board'] && ! isset( $mmafc_f_scores[ $f[13] ] ), 'Scores for a fighter page are wrong, or invent a score for an unpicked fighter.' );

	// What a save refuses.
	assert_fan( Conflict::class === fan_save( $u['a'], 'male', array( $f[5] ), 0 ), 'A save from a stale copy was accepted.' );
	assert_fan( Conflict::class === fan_save( $u['c'], 'male', array( $f[5] ), 4 ), 'A first save claimed a revision that never existed.' );
	assert_fan( array_slice( $f, 0, 10 ) === $lists->fighter_ids( $u['a'], 'male' ) && array() === $lists->fighter_ids( $u['c'], 'male' ), 'A refused save still changed a list.' );
	foreach ( array( 'a repeated fighter' => array( $f[0], $f[1], $f[0] ), '101 fighters' => range( 1, 101 ), 'an unranked fighter' => array( $f[0], $f[16] ), 'a woman' => array( $f[0], $f[11] ), 'an unknown fighter' => array( $f[0], 999999999 ), 'a zero' => array( $f[0], 0 ), 'a nested value' => array( $f[0], array( $f[1] ) ), 'not a list' => 'all' ) as $mmafc_f_what => $mmafc_f_bad ) {
		assert_fan( ValidationFailed::class === fan_save( $u['a'], 'male', $mmafc_f_bad, 1 ), "A men’s list with $mmafc_f_what was accepted." );
	}
	assert_fan( ValidationFailed::class === fan_save( $u['a'], 'female', array( $f[0] ), 1 ), 'A man was accepted on the women’s list.' );
	assert_fan( ValidationFailed::class === fan_save( $u['a'], 'overall', array( $f[0] ), 0 ) && ValidationFailed::class === fan_save( $u['a'], 'under_30', array( $f[0] ), 0 ), 'A list was saved on a board readers do not keep.' );
	assert_fan( 1 === $lists->editable( $u['a'], 'male' )['revision'], 'A rejected list advanced the revision.' );

	// A private division list (the single list per division of release 2.26.0): only that division, the men's divisions without women, and no points.
	$mmafc_f_light = $lists->editable( $u['a'], 'lightweight' );
	assert_fan( false === $mmafc_f_light['scoring'] && false === $mmafc_f_light['counts'] && 'private' === $mmafc_f_light['reason'] && array() === $mmafc_f_light['points'] && in_array( $f[15], $mmafc_f_light['field']['exclude'], true ), 'A division list is not private, or its field offers a woman.' );
	assert_fan( ValidationFailed::class === fan_save( $u['a'], 'lightweight', array( $f[15] ), 0 ) && ValidationFailed::class === fan_save( $u['a'], 'lightweight', array( $f[10] ), 0 ), 'A division list took a woman or a fighter from another division.' );
	$mmafc_f_before = fan_table();
	assert_fan( '' === fan_save( $u['a'], 'lightweight', array( $f[9], $f[8] ), 0 ) && $mmafc_f_before === fan_table(), 'A private division list moved the fan ranking.' );
	assert_fan( 'private' === $lists->standing( $u['a'], 'lightweight' )['reason'] && array( 0, 0 ) === array_column( $lists->items( $u['a'], 'lightweight' ), 'points' ), 'A division list is reported as counting, or its picks carry points.' );
	assert_fan( ValidationFailed::class === ( static function () use ( $lists, $u ): string { try { $lists->confirm( $u['a'], 'lightweight' ); return ''; } catch ( ValidationFailed $e ) { return get_class( $e ); } } )(), 'A private list could be confirmed as if it counted.' );

	// Private lists: any number in a category, each with a name, none of them counted.
	$mmafc_f_before = fan_table();
	$mmafc_f_one    = $lists->create( $u['a'], 'lightweight', "  Prospects <b>to</b>\n watch " );
	$mmafc_f_two    = $lists->create( $u['a'], 'lightweight' );
	$mmafc_f_men    = $lists->create( $u['a'], 'male', 'My men' );
	assert_fan( 'lightweight-1' === $mmafc_f_one && 'lightweight-2' === $mmafc_f_two && 'male-1' === $mmafc_f_men, 'New private lists are not numbered within their category.' );
	$mmafc_f_all = $lists->all( $u['a'] );
	assert_fan( array( 'male', 'female', 'male-1', 'lightweight', 'lightweight-1', 'lightweight-2' ) === array_keys( $mmafc_f_all ), 'A reader’s lists are not the official ones first, then the private ones by category.' );
	assert_fan( 'Prospects to watch' === $mmafc_f_all[ $mmafc_f_one ]['name'] && 'Lightweight list' === $mmafc_f_all['lightweight']['name'] && 'Lightweight list 2' === $mmafc_f_all[ $mmafc_f_two ]['name'] && 'My men' === $mmafc_f_all[ $mmafc_f_men ]['name'] && 'Men’s Top 30' === $mmafc_f_all['male']['name'], 'A private list is not named as its owner asked, or an unnamed one cannot be told from its neighbour.' );
	assert_fan( '' === fan_save( $u['a'], $mmafc_f_one, array( $f[3], $f[2] ), 0 ) && '' === fan_save( $u['a'], $mmafc_f_two, array( $f[4] ), 0 ) && '' === fan_save( $u['a'], $mmafc_f_men, array( $f[10], $f[0] ), 0 ) && $mmafc_f_before === fan_table(), 'A private list could not be saved, or moved the fan ranking.' );
	assert_fan( array( $f[3], $f[2] ) === $lists->fighter_ids( $u['a'], $mmafc_f_one ) && array( $f[4] ) === $lists->fighter_ids( $u['a'], $mmafc_f_two ) && array( $f[9], $f[8] ) === $lists->fighter_ids( $u['a'], 'lightweight' ), 'Two private lists in one category are not kept apart.' );
	assert_fan( array( 0, 0 ) === array_column( $lists->items( $u['a'], $mmafc_f_men ), 'points' ) && array( 11, 1 ) === array_column( $lists->items( $u['a'], $mmafc_f_men ), 'official_rank' ) && 'private' === $lists->standing( $u['a'], $mmafc_f_men )['reason'] && array_slice( $f, 0, 10 ) === $lists->fighter_ids( $u['a'], 'male' ), 'A private men’s list scores, has no official ranks, or touched the official men’s list.' );
	assert_fan( ValidationFailed::class === fan_save( $u['a'], $mmafc_f_one, array( $f[10] ), 1 ) && ValidationFailed::class === fan_save( $u['a'], $mmafc_f_men, array( $f[11] ), 1 ), 'A private list took a fighter from outside its category.' );
	assert_fan( ValidationFailed::class === fan_save( $u['a'], 'lightweight-77', array( $f[1] ), 0 ) && null === $lists->find( $u['a'], 'lightweight-77' ), 'A save started a private list that was never created.' );
	$mmafc_f_view = $lists->editable( $u['a'], $mmafc_f_one );
	assert_fan( true === $mmafc_f_view['private'] && false === $mmafc_f_view['scoring'] && false === $mmafc_f_view['counts'] && 'private' === $mmafc_f_view['reason'] && array() === $mmafc_f_view['points'] && 'Prospects to watch' === $mmafc_f_view['title'] && 'Prospects to watch' === $mmafc_f_view['name'] && 'lightweight' === $mmafc_f_view['category'] && 'lightweight' === $mmafc_f_view['field']['board'] && in_array( $f[15], $mmafc_f_view['field']['exclude'], true ), 'The editor is not told that a list is private, what it is called, or which board its field is.' );
	$mmafc_f_tabs = array_column( $mmafc_f_view['lists'], 'label', 'board' );
	assert_fan( array( 'male', 'female', 'male-1', 'lightweight', 'lightweight-1', 'lightweight-2' ) === array_keys( $mmafc_f_tabs ) && 'Men’s Top 30' === $mmafc_f_tabs['male'] && 'Women’s Top 30' === $mmafc_f_tabs['female'] && 'Lightweight list 2' === $mmafc_f_tabs[ $mmafc_f_two ], 'The editor’s tabs are not the official lists followed by every private list.' );
	assert_fan( '' === $lists->editable( $u['a'], 'lightweight' )['name'] && 'Lightweight list' === $lists->editable( $u['a'], 'lightweight' )['title'], 'An unnamed division list claims a name its owner never gave it.' );
	$lists->rename( $u['a'], $mmafc_f_two, ' Sleepers ' );
	assert_fan( 'Sleepers' === $lists->all( $u['a'] )[ $mmafc_f_two ]['name'] && 1 === (int) $lists->find( $u['a'], $mmafc_f_two )['revision'], 'A private list cannot be renamed, or renaming it changed its revision.' );
	assert_fan( $mmafc_f_refused( static fn() => $lists->rename( $u['a'], 'male', 'Mine' ) ) && $mmafc_f_refused( static fn() => $lists->rename( $u['a'], $mmafc_f_two, '   ' ) ) && $mmafc_f_refused( static fn() => $lists->rename( $u['a'], 'lightweight-77', 'Ghost' ) ) && 'Sleepers' === $lists->all( $u['a'] )[ $mmafc_f_two ]['name'], 'An official list, an empty name or a list that does not exist was accepted for renaming.' );
	$mmafc_f_gone = (int) $lists->find( $u['a'], $mmafc_f_two )['id'];
	$lists->delete( $u['a'], $mmafc_f_two );
	assert_fan( null === $lists->find( $u['a'], $mmafc_f_two ) && ! isset( $lists->names( $u['a'] )[ $mmafc_f_two ] ) && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$mmafc_f_tables['fan_list_items']} WHERE list_id=%d", $mmafc_f_gone ) ) && array( $f[3], $f[2] ) === $lists->fighter_ids( $u['a'], $mmafc_f_one ), 'A deleted private list left its row, its picks or its name, or took a neighbour with it.' );
	assert_fan( $mmafc_f_refused( static fn() => $lists->delete( $u['a'], 'male' ) ) && $mmafc_f_refused( static fn() => $lists->delete( $u['a'], 'female' ) ) && array_slice( $f, 0, 10 ) === $lists->fighter_ids( $u['a'], 'male' ), 'An official list can be deleted.' );
	$mmafc_f_two = $lists->create( $u['a'], 'lightweight' );
	assert_fan( 'lightweight-2' === $mmafc_f_two && array() === $lists->fighter_ids( $u['a'], $mmafc_f_two ) && 'Lightweight list 2' === $lists->all( $u['a'] )[ $mmafc_f_two ]['name'], 'A list started after a deletion inherits the deleted list’s picks or name.' );
	add_filter( 'mmaf_community_private_lists_max', static fn(): int => 4 );
	assert_fan( $mmafc_f_refused( static fn() => $lists->create( $u['a'], 'heavyweight' ) ) && null === $lists->find( $u['a'], 'heavyweight-1' ), 'The guard on the number of private lists does not hold.' );
	remove_all_filters( 'mmaf_community_private_lists_max' );
	assert_fan( $mmafc_f_refused( static fn() => $lists->create( $u['a'], 'overall' ) ) && $mmafc_f_refused( static fn() => $lists->create( $u['a'], 'lightweight-1' ) ) && $mmafc_f_refused( static fn() => $lists->create( $u['a'], '' ) ), 'A private list was started in a category that does not exist.' );
	assert_fan( $mmafc_f_before === fan_table(), 'Creating, renaming or deleting private lists moved the fan ranking.' );

	// Reordering keeps the date a fighter was first picked; a fighter nobody picks any more leaves the board.
	$mmafc_f_items = $mmafc_f_tables['fan_list_items'];
	$mmafc_f_list  = (int) $lists->find( $u['a'], 'male' )['id'];
	$wpdb->query( $wpdb->prepare( "UPDATE {$mmafc_f_items} SET picked_at='2026-01-02 03:04:05' WHERE list_id=%d AND fighter_id=%d", $mmafc_f_list, $f[9] ) );
	assert_fan( '' === fan_save( $u['a'], 'male', array_merge( array( $f[9] ), array_slice( $f, 0, 8 ), array( $f[10] ) ), 1 ), 'A reordered list could not be saved.' );
	assert_fan( '2026-01-02 03:04:05' === $wpdb->get_var( $wpdb->prepare( "SELECT picked_at FROM {$mmafc_f_items} WHERE list_id=%d AND fighter_id=%d", $mmafc_f_list, $f[9] ) ), 'Reordering reset the date a fighter was picked.' );
	assert_fan( array( 1, 10 ) === array_map( 'intval', (array) $wpdb->get_row( $wpdb->prepare( "SELECT MIN(position),COUNT(*) FROM {$mmafc_f_items} WHERE list_id=%d AND board_key='male'", $mmafc_f_list ), ARRAY_N ) ) && 2 === $lists->editable( $u['a'], 'male' )['revision'], 'The replaced list is not ten positions at revision 2.' );
	$mmafc_f_table = fan_table();
	assert_fan( ! isset( $mmafc_f_table[ $f[8] ] ) && array( 275, 1, 1 ) === $mmafc_f_table[ $f[9] ] && array( 342, 2, 0 ) === $mmafc_f_table[ $f[10] ], 'A fighter dropped from every list is still on the board, or the new order is not scored.' );

	// Lists that do not count: an account registered a moment ago, staff, and a reader a moderator has excluded.
	assert_fan( '' === fan_save( $u['fresh'], 'male', array( $f[10] ), 0 ) && '' === fan_save( $u['staff'], 'male', array( $f[10] ), 0 ), 'A new account or a staff account cannot keep a list.' );
	assert_fan( 'unlisted' === $lists->find( $u['staff'], 'male' )['status'] && false === $lists->editable( $u['staff'], 'male' )['counts'] && true === $lists->editable( $u['fresh'], 'male' )['counts'], 'A staff list is not marked as uncounted.' );
	assert_fan( null === $lists->editable( $u['a'], 'male' )['counts_from'] && strtotime( (string) $lists->editable( $u['fresh'], 'male' )['counts_from'] ) > time() + 23 * HOUR_IN_SECONDS, 'A fresh account is not told when its picks start to count, or an established one is.' );
	assert_fan( array( 342, 2, 0 ) === fan_table()[ $f[10] ], 'A brand-new account or a staff account moved the fan ranking.' );
	$mmafc_f_standings = ( new FanRanking() )->standings();
	assert_fan( $mmafc_f_standings['male']['waiting'] >= 1 && strtotime( (string) $mmafc_f_standings['male']['next_counts_at'] ) > time() + 23 * HOUR_IN_SECONDS, 'The standings do not say that a new account’s list is waiting, or when it starts to count.' );
	assert_fan( 'counts' === $lists->standing( $u['a'], 'male' )['reason'] && 'staff' === $lists->standing( $u['staff'], 'male' )['reason'] && 'no_list' === $lists->standing( $u['c'], 'male' )['reason'], 'The reason a list does or does not count is wrong.' );
	$mmafc_f_fresh = $lists->standing( $u['fresh'], 'male' );
	assert_fan( 'waiting' === $mmafc_f_fresh['reason'] && false === $mmafc_f_fresh['counts'] && null !== $mmafc_f_fresh['from'], 'A new account’s list is not reported as waiting.' );
	assert_fan( 'staff' === $lists->editable( $u['staff'], 'male' )['reason'] && '' === $lists->editable( $u['a'], 'male' )['reason'], 'The editor is not told why a list does not count.' );
	add_filter( 'mmaf_community_fan_min_account_hours', '__return_zero' );
	assert_fan( array( 617, 3, 1 ) === fan_table()[ $f[10] ], 'The account-age rule cannot be changed, or still blocks an account that is old enough.' );
	remove_filter( 'mmaf_community_fan_min_account_hours', '__return_zero' );
	// The admin setting moves the rule; the filter keeps the last word.
	assert_fan( 0 === Config::save_fan_min_account_hours( -5 ) && 0 === Config::fan_min_account_hours() && 720 === Config::save_fan_min_account_hours( 99999 ), 'The account-age setting is not stored within 0 to 720 hours.' );
	Config::save_fan_min_account_hours( 0 );
	assert_fan( array( 617, 3, 1 ) === fan_table()[ $f[10] ] && 0 === ( new FanRanking() )->standings()['male']['waiting'], 'The stored account-age setting is not used.' );
	add_filter( 'mmaf_community_fan_min_account_hours', static fn(): int => 48 );
	assert_fan( 48 === Config::fan_min_account_hours(), 'The filter does not override the stored setting.' );
	remove_all_filters( 'mmaf_community_fan_min_account_hours' );
	delete_option( Config::FAN_HOURS_OPTION );
	assert_fan( 24 === Config::fan_min_account_hours(), 'Without a stored setting the rule is not 24 hours.' );

	// Whether a list counts follows the account, without a new save: an email confirmed later, a role changed later.
	delete_user_meta( $u['a'], '_mmaf_email_verified' );
	assert_fan( 'unlisted' === $lists->find( $u['a'], 'male' )['status'] && 'unlisted' === $lists->find( $u['a'], 'female' )['status'] && 'email' === $lists->standing( $u['a'], 'male' )['reason'] && ! isset( fan_table()[ $f[9] ] ), 'A list still counts after its owner’s email stopped being confirmed.' );
	update_user_meta( $u['a'], '_mmaf_email_verified', '1' );
	assert_fan( 'active' === $lists->find( $u['a'], 'male' )['status'] && array( 275, 1, 1 ) === fan_table()[ $f[9] ], 'Confirming the email later does not make the saved list count.' );
	get_userdata( $u['a'] )->set_role( 'editor' );
	assert_fan( 'unlisted' === $lists->find( $u['a'], 'male' )['status'] && ! isset( fan_table()[ $f[9] ] ), 'A list still counts after its owner became staff.' );
	get_userdata( $u['a'] )->set_role( 'subscriber' );
	assert_fan( 'active' === $lists->find( $u['a'], 'male' )['status'] && isset( fan_table()[ $f[9] ] ), 'A list does not count again once its owner is a reader again.' );
	// Lists stored before the status followed the account are repaired by the admin recheck.
	$wpdb->update( $mmafc_f_tables['fan_lists'], array( 'status' => 'unlisted' ), array( 'user_id' => $u['a'], 'board_key' => 'male' ) );
	assert_fan( 'recheck' === $lists->standing( $u['a'], 'male' )['reason'], 'A list stored as uncounted for an eligible reader is not flagged for a recheck.' );
	assert_fan( $lists->restamp_all() >= 1 && 'active' === $lists->find( $u['a'], 'male' )['status'] && 0 === $lists->restamp_all(), 'The recheck does not repair a stale list, or changes lists that were right.' );
	assert_fan( 'unlisted' === $lists->find( $u['staff'], 'male' )['status'], 'The recheck counted a staff list.' );
	( new Profiles() )->save( $u['b'], array( 'handle' => 'fanb_' . $mmafc_f_suffix ) );
	foreach ( array( 'shadow' => 'An excluded', 'hidden' => 'A hidden' ) as $mmafc_f_status => $mmafc_f_who ) {
		$wpdb->update( $mmafc_f_tables['profiles'], array( 'status' => $mmafc_f_status ), array( 'user_id' => $u['b'] ) );
		FanRanking::changed();
		assert_fan( 242 === fan_table()[ $f[0] ][0] && 1 === fan_table()[ $f[10] ][1], "$mmafc_f_who reader’s picks still count." );
	}
	$wpdb->update( $mmafc_f_tables['profiles'], array( 'status' => 'active' ), array( 'user_id' => $u['b'] ) );
	FanRanking::changed();
	assert_fan( 484 === fan_table()[ $f[0] ][0], 'A reader shown again does not count again.' );

	// A year without a save or a confirmation: the list stops counting until its owner says it still stands.
	$mmafc_f_male_list = (int) $lists->find( $u['b'], 'male' )['id'];
	$wpdb->update( $mmafc_f_tables['fan_lists'], array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 350 * DAY_IN_SECONDS ) ), array( 'id' => $mmafc_f_male_list ) );
	FanRanking::changed();
	$mmafc_f_view = $lists->editable( $u['b'], 'male' );
	assert_fan( true === $mmafc_f_view['expiring'] && false === $mmafc_f_view['stale'] && true === $mmafc_f_view['counts'] && 484 === fan_table()[ $f[0] ][0], 'A list in its last month is not flagged as expiring, or stopped counting early.' );
	$wpdb->update( $mmafc_f_tables['fan_lists'], array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 366 * DAY_IN_SECONDS ) ), array( 'id' => $mmafc_f_male_list ) );
	FanRanking::changed();
	$mmafc_f_view = $lists->editable( $u['b'], 'male' );
	assert_fan( true === $mmafc_f_view['stale'] && false === $mmafc_f_view['counts'] && 'stale' === $mmafc_f_view['reason'] && 'stale' === $lists->standing( $u['b'], 'male' )['reason'], 'A list a year old is not reported as stale.' );
	assert_fan( 242 === fan_table()[ $f[0] ][0] && ( new FanRanking() )->standings()['male']['stale'] >= 1, 'A list a year old still counts, or is not counted as stale.' );
	$mmafc_f_revision = (int) $mmafc_f_view['revision'];
	$lists->confirm( $u['b'], 'male' );
	assert_fan( 484 === fan_table()[ $f[0] ][0] && $mmafc_f_revision === $lists->editable( $u['b'], 'male' )['revision'] && false === $lists->editable( $u['b'], 'male' )['stale'], 'Confirming a stale list does not bring it back, or changes its revision.' );

	// Boards: men's and women's are their own standings; a division board narrows its gender's and renumbers.
	$mmafc_f_ranking = new FanRanking();
	$mmafc_f_male    = $mmafc_f_ranking->board( 'male' );
	$mmafc_f_ours    = array_values( array_filter( $mmafc_f_male['items'], static fn( array $row ): bool => in_array( $row['fighter_id'], $f, true ) ) );
	// $f[1] leads here: 2.15 from a plus 2.75 from b beats $f[0]'s 2.42 twice.
	assert_fan( 'male' === $mmafc_f_male['gender'] && $f[1] === $mmafc_f_ours[0]['fighter_id'] && 490 === $mmafc_f_ours[0]['points'] && ! array_intersect( array_column( $mmafc_f_male['items'], 'fighter_id' ), array_slice( $f, 11, 5 ) ), 'The men’s board is out of order or lists a woman.' );
	$mmafc_f_light = $mmafc_f_ranking->board( 'lightweight' );
	$mmafc_f_ours  = array_values( array_filter( $mmafc_f_light['items'], static fn( array $row ): bool => in_array( $row['fighter_id'], $f, true ) ) );
	assert_fan( ! in_array( $f[10], array_column( $mmafc_f_light['items'], 'fighter_id' ), true ) && $f[1] === $mmafc_f_ours[0]['fighter_id'] && $mmafc_f_light['lists'] === $mmafc_f_male['lists'], 'The lightweight board is not the men’s standings narrowed to its own fighters.' );
	foreach ( $mmafc_f_light['items'] as $mmafc_f_index => $mmafc_f_row ) {
		assert_fan( $mmafc_f_index + 1 === $mmafc_f_row['fan_rank'] && $mmafc_f_row['board_rank'] - $mmafc_f_row['fan_rank'] === $mmafc_f_row['difference'], 'Fan ranks on a board are not numbered from one, or the difference from the official rank is wrong.' );
	}
	$mmafc_f_women = $mmafc_f_ranking->board( 'women_flyweight' );
	assert_fan( 'female' === $mmafc_f_women['gender'] && in_array( $f[12], array_column( $mmafc_f_women['items'], 'fighter_id' ), true ) && ! in_array( $f[0], array_column( $mmafc_f_women['items'], 'fighter_id' ), true ), 'A women’s division board does not come from the women’s lists.' );
	$mmafc_f_mixed = $mmafc_f_ranking->board( 'overall' );
	assert_fan( 'mixed' === $mmafc_f_mixed['gender'] && in_array( $f[12], array_column( $mmafc_f_mixed['items'], 'fighter_id' ), true ) && in_array( $f[0], array_column( $mmafc_f_mixed['items'], 'fighter_id' ), true ) && $mmafc_f_mixed['lists'] === $mmafc_f_mixed['lists_male'] + $mmafc_f_mixed['lists_female'], 'The mixed board does not hold both standings.' );
	assert_fan( 'male' === $mmafc_f_ranking->board( 'no_such_board' )['board'], 'An unknown board is not treated as the men’s board.' );
	$mmafc_f_short = $mmafc_f_ranking->board( 'male', 3 );
	assert_fan( 3 === count( $mmafc_f_short['items'] ) && $mmafc_f_short['total'] > 3 && 3 === $mmafc_f_short['items'][2]['fan_rank'], 'A board does not stop at its limit, or loses its total.' );
	assert_fan( count( $mmafc_f_ranking->board( 'male' )['items'] ) <= 30 && 30 === FanBoard::LIMIT, 'The public board is not capped at 30 places.' );

	// A fighter who signs with the UFC keeps his place until the next ranking activation (the public ranking changes only then);
	// after it he stays on the reader's list, greyed, but leaves the ranking.
	$wpdb->update( $mmafc_f_canon['fighters'], array( 'in_ufc' => 1 ), array( 'id' => $f[1] ) );
	FanRanking::changed();
	assert_fan( isset( fan_table()[ $f[1] ] ), 'A UFC signing left the fan board before the next ranking activation.' );
	$mmafc_f_signed_rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$mmafc_f_canon['ranking_snapshots']} WHERE ranking_run_id=%d AND fighter_id=%d", $mmafc_f_run, $f[1] ), ARRAY_A ) ?: array();
	$wpdb->delete( $mmafc_f_canon['ranking_snapshots'], array( 'ranking_run_id' => $mmafc_f_run, 'fighter_id' => $f[1] ) ); // the next activation leaves him out
	FanRanking::changed();
	assert_fan( ! isset( fan_table()[ $f[1] ] ), 'A fighter signed to the UFC is still on the fan board after the activation that left him out.' );
	$mmafc_f_signed = array_values( array_filter( $lists->editable( $u['a'], 'male' )['items'], static fn( array $item ): bool => $item['fighter_id'] === $f[1] ) )[0];
	assert_fan( false === $mmafc_f_signed['eligible'] && 0 === $mmafc_f_signed['points'] && 'Signed with the UFC' === $mmafc_f_signed['note'], 'A signed fighter still scores on the list, or the reader is not told why.' );
	assert_fan( '' === fan_save( $u['a'], 'male', $lists->fighter_ids( $u['a'], 'male' ), 2 ), 'A list holding a signed fighter can no longer be saved.' );
	assert_fan( ValidationFailed::class === fan_save( $u['c'], 'male', array( $f[1] ), 0 ), 'A signed fighter can be newly added to a list.' );
	$wpdb->update( $mmafc_f_canon['fighters'], array( 'in_ufc' => 0 ), array( 'id' => $f[1] ) );
	foreach ( $mmafc_f_signed_rows as $mmafc_f_row ) { unset( $mmafc_f_row['id'] ); $wpdb->insert( $mmafc_f_canon['ranking_snapshots'], $mmafc_f_row ); }
	FanRanking::changed();
	assert_fan( isset( fan_table()[ $f[1] ] ), 'A fighter back in the ranking does not score again from the lists that kept them.' );

	// The mixed Top 10 of earlier releases: split into a men's and a women's list, once.
	delete_option( FanLists::LAYOUT_OPTION );
	$mmafc_f_lists = $mmafc_f_tables['fan_lists'];
	$mmafc_f_legacy = static function ( int $user_id, array $ids, int $revision, string $updated ) use ( $wpdb, $mmafc_f_lists, $mmafc_f_items ): int {
		$wpdb->insert( $mmafc_f_lists, array( 'user_id' => $user_id, 'board_key' => 'overall', 'revision' => $revision, 'status' => 'active', 'created_at' => $updated, 'updated_at' => $updated ) );
		$id = (int) $wpdb->insert_id;
		foreach ( array_values( $ids ) as $index => $fighter_id ) { $wpdb->insert( $mmafc_f_items, array( 'list_id' => $id, 'board_key' => 'overall', 'position' => $index + 1, 'fighter_id' => $fighter_id, 'picked_at' => '2026-02-0' . ( $index + 1 ) . ' 10:00:00' ) ); }
		return $id;
	};
	$mmafc_f_old = $mmafc_f_legacy( $u['legacy'], array( $f[11], $f[0], $f[12], $f[2], $f[16] ), 3, '2026-03-01 12:00:00' );
	assert_fan( $lists->convert_list( $mmafc_f_old ) && false === $lists->convert_list( $mmafc_f_old ), 'A mixed list is not converted exactly once.' );
	$mmafc_f_men   = $lists->find( $u['legacy'], 'male' );
	$mmafc_f_women = $lists->find( $u['legacy'], 'female' );
	assert_fan( $mmafc_f_old === (int) $mmafc_f_men['id'] && 4 === (int) $mmafc_f_men['revision'] && '2026-03-01 12:00:00' === $mmafc_f_men['updated_at'] && array( $f[0], $f[2], $f[16] ) === $lists->fighter_ids( $u['legacy'], 'male' ), 'The men’s part does not keep the list’s id, date and order.' );
	assert_fan( $mmafc_f_women && 1 === (int) $mmafc_f_women['revision'] && '2026-03-01 12:00:00' === $mmafc_f_women['updated_at'] && array( $f[11], $f[12] ) === $lists->fighter_ids( $u['legacy'], 'female' ), 'The women’s part is not a list of its own with the same date.' );
	assert_fan( '2026-02-01 10:00:00' === $wpdb->get_var( $wpdb->prepare( "SELECT picked_at FROM {$mmafc_f_items} WHERE list_id=%d AND fighter_id=%d", (int) $mmafc_f_women['id'], $f[11] ) ), 'Splitting a list reset when a fighter was picked.' );
	// A reader who saved a new men's list before the split keeps it; only the women's picks are taken over.
	assert_fan( '' === fan_save( $u['both'], 'male', array( $f[5], $f[8] ), 0 ), 'The newer men’s list could not be saved.' );
	$mmafc_f_old = $mmafc_f_legacy( $u['both'], array( $f[3], $f[13] ), 2, '2026-01-01 12:00:00' );
	$lists->editable( $u['both'], 'female' ); // Opening the editor splits the reader's own list on the spot.
	assert_fan( null === $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$mmafc_f_lists} WHERE id=%d", $mmafc_f_old ) ) && array( $f[5], $f[8] ) === $lists->fighter_ids( $u['both'], 'male' ) && array( $f[13] ) === $lists->fighter_ids( $u['both'], 'female' ), 'A split overwrote a newer list, or lost the women’s picks.' );
	$mmafc_f_legacy( $u['c'], array( $f[4] ), 1, '2026-01-01 12:00:00' );
	FanLists::maybe_convert();
	assert_fan( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$mmafc_f_lists} WHERE board_key=%s", 'overall' ) ) && FanLists::LAYOUT === get_option( FanLists::LAYOUT_OPTION ) && array( $f[4] ) === $lists->fighter_ids( $u['c'], 'male' ), 'The background conversion leaves mixed lists, or does not record that it finished.' );

	// REST.
	wp_set_current_user( 0 );
	assert_fan( 401 === rest_do_request( new WP_REST_Request( 'GET', '/mma-future/v1/community/lists/male' ) )->get_status() && 401 === rest_do_request( new WP_REST_Request( 'GET', '/mma-future/v1/community/top-10' ) )->get_status() && 401 === rest_do_request( new WP_REST_Request( 'POST', '/mma-future/v1/community/lists' ) )->get_status() && 401 === rest_do_request( new WP_REST_Request( 'DELETE', '/mma-future/v1/community/lists/lightweight-1' ) )->get_status(), 'A signed-out visitor can read, start or delete a list.' );
	$mmafc_f_request = new WP_REST_Request( 'GET', '/mma-future/v1/community/fan-scores' );
	$mmafc_f_request->set_query_params( array( 'fighter_ids' => $f[0] . ',' . $f[15] . ',abc' ) );
	$mmafc_f_response = rest_do_request( $mmafc_f_request );
	$mmafc_f_scores   = (array) $mmafc_f_response->get_data()['scores'];
	assert_fan( 200 === $mmafc_f_response->get_status() && isset( $mmafc_f_scores[ $f[0] ]['rank'] ) && is_float( $mmafc_f_scores[ $f[0] ]['points'] ) && ! isset( $mmafc_f_scores[ $f[15] ] ) && $mmafc_f_response->get_data()['lists'] >= 2, 'The public fan-score route is closed, returns the wrong fighters, or hides the decimals.' );
	wp_set_current_user( $u['c'] );
	$mmafc_f_request = new WP_REST_Request( 'POST', '/mma-future/v1/community/lists/female' );
	$mmafc_f_request->set_body_params( array( 'fighter_ids' => array( $f[14], $f[13] ), 'revision' => 0 ) );
	$mmafc_f_response = rest_do_request( $mmafc_f_request );
	assert_fan( 200 === $mmafc_f_response->get_status() && 1 === $mmafc_f_response->get_data()['revision'] && 'female' === $mmafc_f_response->get_data()['board'] && array( $f[14], $f[13] ) === array_column( $mmafc_f_response->get_data()['items'], 'fighter_id' ), 'A women’s list cannot be saved over REST.' );
	assert_fan( 409 === rest_do_request( $mmafc_f_request )->get_status(), 'Sending the same save twice did not report a conflict.' );
	$mmafc_f_request = new WP_REST_Request( 'POST', '/mma-future/v1/community/lists/female' );
	$mmafc_f_request->set_body_params( array( 'fighter_ids' => array( $f[14], $f[14] ), 'revision' => 1 ) );
	$mmafc_f_response = rest_do_request( $mmafc_f_request );
	assert_fan( 400 === $mmafc_f_response->get_status() && isset( $mmafc_f_response->get_data()['data']['fields']['fighters'] ), 'An invalid list over REST does not say what is wrong.' );
	assert_fan( 404 === rest_do_request( new WP_REST_Request( 'GET', '/mma-future/v1/community/lists/overall' ) )->get_status(), 'A list nobody can keep answers over REST.' );
	$mmafc_f_alias = rest_do_request( new WP_REST_Request( 'GET', '/mma-future/v1/community/top-10' ) );
	assert_fan( 200 === $mmafc_f_alias->get_status() && 'male' === $mmafc_f_alias->get_data()['board'] && array( $f[4] ) === array_column( $mmafc_f_alias->get_data()['items'], 'fighter_id' ), 'The old Top 10 route does not answer with the men’s list.' );
	assert_fan( 200 === rest_do_request( new WP_REST_Request( 'POST', '/mma-future/v1/community/lists/male/confirm' ) )->get_status() && 400 === rest_do_request( new WP_REST_Request( 'POST', '/mma-future/v1/community/lists/lightweight/confirm' ) )->get_status(), 'Confirming a list over REST does not work, or works for a private list.' );

	// REST: private lists are started, saved, renamed and deleted by their owner; the official lists are neither renamed nor deleted.
	$mmafc_f_call = static function ( string $method, string $route, array $body = array() ) {
		$request = new WP_REST_Request( $method, '/mma-future/v1/community/' . $route );
		if ( $body ) { $request->set_body_params( $body ); }
		return rest_do_request( $request );
	};
	$mmafc_f_response = $mmafc_f_call( 'POST', 'lists', array( 'category' => 'women_flyweight', 'name' => 'Flyweights I rate' ) );
	$mmafc_f_key      = (string) ( $mmafc_f_response->get_data()['board'] ?? '' );
	assert_fan( 200 === $mmafc_f_response->get_status() && 'women_flyweight-1' === $mmafc_f_key && 'Flyweights I rate' === $mmafc_f_response->get_data()['title'] && true === $mmafc_f_response->get_data()['private'] && 0 === $mmafc_f_response->get_data()['revision'] && in_array( $mmafc_f_key, array_column( $mmafc_f_response->get_data()['lists'], 'board' ), true ), 'A private list cannot be started over REST.' );
	$mmafc_f_response = $mmafc_f_call( 'POST', 'lists/' . $mmafc_f_key, array( 'fighter_ids' => array( $f[12], $f[11] ), 'revision' => 0 ) );
	assert_fan( 200 === $mmafc_f_response->get_status() && 1 === $mmafc_f_response->get_data()['revision'] && array( $f[12], $f[11] ) === array_column( $mmafc_f_response->get_data()['items'], 'fighter_id' ) && array( 0, 0 ) === array_column( $mmafc_f_response->get_data()['items'], 'points' ), 'A private list cannot be saved over REST, or its picks carry points.' );
	$mmafc_f_response = $mmafc_f_call( 'POST', 'lists/' . $mmafc_f_key . '/rename', array( 'name' => 'Flyweights' ) );
	assert_fan( 200 === $mmafc_f_response->get_status() && 'Flyweights' === $mmafc_f_response->get_data()['title'] && 400 === $mmafc_f_call( 'POST', 'lists/male/rename', array( 'name' => 'Mine' ) )->get_status() && 400 === $mmafc_f_call( 'POST', 'lists/' . $mmafc_f_key . '/rename', array( 'name' => ' ' ) )->get_status(), 'Renaming over REST does not work, or works for an official list or an empty name.' );
	assert_fan( 400 === $mmafc_f_call( 'POST', 'lists', array( 'category' => 'overall' ) )->get_status() && 404 === $mmafc_f_call( 'GET', 'lists/women_flyweight-9' )->get_status() && 404 === $mmafc_f_call( 'GET', 'lists/male-0' )->get_status() && 404 === $mmafc_f_call( 'POST', 'lists/lightweight-3', array( 'fighter_ids' => array( $f[0] ), 'revision' => 0 ) )->get_status() && 404 === $mmafc_f_call( 'GET', 'lists/' . $mmafc_f_one )->get_status(), 'A list its reader never started, or another reader’s private list, answers over REST.' );
	assert_fan( 400 === $mmafc_f_call( 'DELETE', 'lists/male' )->get_status() && array( $f[4] ) === $lists->fighter_ids( $u['c'], 'male' ) && 200 === $mmafc_f_call( 'DELETE', 'lists/' . $mmafc_f_key )->get_status() && 404 === $mmafc_f_call( 'GET', 'lists/' . $mmafc_f_key )->get_status() && 404 === $mmafc_f_call( 'DELETE', 'lists/' . $mmafc_f_key )->get_status(), 'Deleting over REST removes an official list, or does not remove a private one.' );

	// Pages.
	$_GET = array();
	assert_fan( false === FanBoard::requested() && str_contains( FanBoard::source_toggle( 'official' ), 'aria-current="page">Official</a>' ), 'The official view is treated as the fan view, or has no switch.' );
	assert_fan( str_contains( FanBoard::chip( $f[0] ), 'data-mmafc-fan-chip="' . $f[0] . '"' ) && str_contains( FanBoard::chip( $f[0] ), ' hidden' ) && '' === FanBoard::chip( 0 ), 'The fighter page has no hidden fan-rank placeholder.' );
	$_GET = array( FanBoard::QUERY_VAR => 'fans', FanBoard::BOARD_VAR => 'lightweight' );
	assert_fan( true === FanBoard::requested(), 'The fan view is not recognised.' );
	ob_start();
	FanBoard::render();
	$mmafc_f_board = (string) ob_get_clean();
	assert_fan( str_contains( $mmafc_f_board, 'Fan Fixture 01 ' . $mmafc_f_suffix ) && ! str_contains( $mmafc_f_board, 'Fan Fixture 11 ' . $mmafc_f_suffix ) && ! str_contains( $mmafc_f_board, 'Fan Fixture 13 ' . $mmafc_f_suffix ) && str_contains( $mmafc_f_board, 'aria-current="page">Fans</a>' ), 'The fan board does not show the chosen division, or its switch.' );
	assert_fan( strpos( $mmafc_f_board, 'Fan Fixture 01 ' ) < strpos( $mmafc_f_board, 'Fan Fixture 03 ' ) && str_contains( $mmafc_f_board, 'men’s lists.' ) && str_contains( $mmafc_f_board, 'First place earns a fighter 2.75 points' ), 'The fan board is out of order or does not say what it rests on.' );
	// The men's board leads with the Top 10 as a fight card, then 11 onwards as rows.
	$_GET = array( FanBoard::QUERY_VAR => 'fans' );
	ob_start();
	FanBoard::render();
	$mmafc_f_board = (string) ob_get_clean();
	$mmafc_f_total = ( new FanRanking() )->board( 'male' )['total'];
	assert_fan( 1 === substr_count( $mmafc_f_board, 'mmafc-fightcard__pick--main' ) && 2 === substr_count( $mmafc_f_board, 'mmafc-fightcard__pick--co' ) && 7 === substr_count( $mmafc_f_board, 'mmafc-fightcard__pick--card' ), 'The fans’ Top 10 is not shown as a fight card.' );
	assert_fan( $mmafc_f_total > 10 && str_contains( $mmafc_f_board, 'The chasing pack' ) && str_contains( $mmafc_f_board, '<span>11–' . min( 30, $mmafc_f_total ) . '</span>' ) && ! str_contains( $mmafc_f_board, 'Fan Fixture 12 ' . $mmafc_f_suffix ), 'Places 11 to 30 are not listed below the Top 10, or a woman is on the men’s board.' );
	assert_fan( str_contains( $mmafc_f_board, '?list=male' ) || str_contains( $mmafc_f_board, '/account/my-rankings/' ), 'The fan board does not link to the editor.' );
	$_GET = array( FanBoard::QUERY_VAR => 'fans', FanBoard::BOARD_VAR => 'female' );
	ob_start();
	FanBoard::render();
	$mmafc_f_board = (string) ob_get_clean();
	assert_fan( str_contains( $mmafc_f_board, 'Fan Fixture 13 ' . $mmafc_f_suffix ) && ! str_contains( $mmafc_f_board, 'Fan Fixture 01 ' . $mmafc_f_suffix ) && str_contains( $mmafc_f_board, 'women’s list' ), 'The women’s fan board does not come from the women’s lists.' );
	$_GET = array();

	wp_set_current_user( $u['a'] );
	assert_fan( ! preg_match( '/\$(page|pages|s|post|posts|id|more|numpages|multipage|authordata|wp_query)\b\s*=(?!=)/', (string) file_get_contents( MMAF_PLUGIN_DIR . 'templates/community-top10.php' ) ), 'The rankings template assigns a WordPress global that get_header() resets.' );
	set_query_var( 'mmaf_community_page', 'account-top-10' );
	ob_start();
	include MMAF_PLUGIN_DIR . 'templates/community-top10.php';
	$mmafc_f_editor = (string) ob_get_clean();
	assert_fan( str_contains( $mmafc_f_editor, 'data-mmafc-editor' ) && str_contains( $mmafc_f_editor, 'data-size="100"' ) && str_contains( $mmafc_f_editor, 'data-official-size="30"' ) && str_contains( $mmafc_f_editor, 'data-mmafc-new-category' ) && str_contains( $mmafc_f_editor, 'value="women_flyweight"' ) && str_contains( $mmafc_f_editor, 'Only places 1–30 count toward the fan ranking.' ) && str_contains( $mmafc_f_editor, 'data-mmafc-poster' ) && str_contains( $mmafc_f_editor, 'aria-current="page">My rankings</a>' ) && MMAF_PLUGIN_DIR . 'templates/community-top10.php' === Routes::template( 'theme.php' ) && str_starts_with( Routes::document_title( 'Blog' ), 'My rankings - ' ), 'The rankings page is not routed, titled or rendered.' );
	assert_fan( isset( get_option( 'rewrite_rules' )['^account/my-rankings/?$'] ) || ! get_option( 'permalink_structure' ), 'The new address for the editor is not routed.' );

	// The public profile: the official Top 30, with the places below it set apart as an extended list that does not count.
	assert_fan( '' === fan_save( $u['a'], 'male', array_merge( $lists->fighter_ids( $u['a'], 'male' ), array_slice( $f, 17, 22 ) ), (int) $lists->editable( $u['a'], 'male' )['revision'] ) && 32 === count( $lists->fighter_ids( $u['a'], 'male' ) ), 'A list could not be extended past its official Top 30.' );
	( new Profiles() )->save( $u['a'], array( 'handle' => 'fana_' . $mmafc_f_suffix ) );
	wp_set_current_user( 0 );
	set_query_var( 'mmaf_community_page', 'profile' );
	set_query_var( 'mmaf_community_handle', 'fana_' . $mmafc_f_suffix );
	ob_start();
	include MMAF_PLUGIN_DIR . 'templates/community-profile.php';
	$mmafc_f_profile = (string) ob_get_clean();
	set_query_var( 'mmaf_community_page', '' );
	set_query_var( 'mmaf_community_handle', '' );
	assert_fan( str_contains( $mmafc_f_profile, 'id="mmafc-list-title-male"' ) && str_contains( $mmafc_f_profile, 'id="mmafc-list-title-female"' ) && strpos( $mmafc_f_profile, 'Fan Fixture 10 ' ) < strpos( $mmafc_f_profile, 'Fan Fixture 01 ' ) && str_contains( $mmafc_f_profile, 'Official #10' ), 'The public profile does not show the reader’s men’s and women’s lists in their order.' );
	assert_fan( 2 === substr_count( $mmafc_f_profile, 'mmafc-fightcard__pick--main' ) && str_contains( $mmafc_f_profile, '▲9' ) && str_contains( $mmafc_f_profile, '9 places higher than official' ) && str_contains( $mmafc_f_profile, 'mmafc-avatar-frame' ), 'The public lists are not laid out as fight cards with their distance from the official ranking.' );
	assert_fan( ! str_contains( $mmafc_f_profile, 'mmafc-list-title-lightweight' ) && ! str_contains( $mmafc_f_profile, 'Lightweight list' ) && ! str_contains( $mmafc_f_profile, 'Prospects to watch' ) && ! str_contains( $mmafc_f_profile, 'My men' ), 'A private list shows on the public profile.' );
	assert_fan( str_contains( $mmafc_f_profile, 'Men’s Top 30 <span class="mmafc-tag mmafc-tag--official">Official list</span>' ) && str_contains( $mmafc_f_profile, 'Women’s Top 2 <span' ) && 2 === substr_count( $mmafc_f_profile, 'Places 1–30 count toward the fan ranking.' ), 'The public profile does not present the lists as the reader’s official Top 30.' );
	assert_fan( str_contains( $mmafc_f_profile, '>Places 11–30</summary>' ) && str_contains( $mmafc_f_profile, '>Extended list: places 31–32, not counted in the fan ranking</summary>' ) && 1 === substr_count( $mmafc_f_profile, 'mmafc-rows--extended' ) && strpos( $mmafc_f_profile, 'mmafc-rows--extended' ) > strpos( $mmafc_f_profile, 'Places 11–30' ), 'Places below 30 are not set apart from the official Top 30 on the public profile.' );
	ob_start(); Module::account_nav( 'top-10' ); $mmafc_f_nav = (string) ob_get_clean();
	assert_fan( 3 === substr_count( $mmafc_f_nav, 'mmafc-tabs__link' ) && str_contains( $mmafc_f_nav, 'My rankings' ), 'The account tabs do not include My rankings.' );

	// Leaving: the export names every list, and a removed account takes its points with it.
	$mmafc_f_export = wp_json_encode( Privacy::export( get_userdata( $u['a'] )->user_email ), JSON_UNESCAPED_UNICODE );
	assert_fan( str_contains( $mmafc_f_export, 'Men’s list (places 1–30 are the official Top 30)' ) && str_contains( $mmafc_f_export, 'Women’s list (places 1–30 are the official Top 30)' ) && str_contains( $mmafc_f_export, 'Lightweight list (private list)' ) && str_contains( $mmafc_f_export, 'Prospects to watch (private list)' ) && str_contains( $mmafc_f_export, 'My men (private list)' ) && str_contains( $mmafc_f_export, '32. Fan Fixture 39 ' . $mmafc_f_suffix ), 'The privacy export omits one of the reader’s lists, or the extended places of an official one.' );
	assert_fan( str_contains( wp_json_encode( Privacy::export( get_userdata( $u['c'] )->user_email ) ), '1. Fan Fixture 05 ' . $mmafc_f_suffix ), 'The privacy export omits a list kept without a profile.' );
	$mmafc_f_before = fan_table()[ $f[0] ];
	wp_delete_user( $u['b'] );
	assert_fan( $mmafc_f_before[0] - 242 === fan_table()[ $f[0] ][0] && $mmafc_f_before[1] - 1 === fan_table()[ $f[0] ][1] && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$mmafc_f_tables['fan_lists']} WHERE user_id=%d", $u['b'] ) ), 'A deleted account still counts in the fan ranking.' );

	// Erasing a reader takes the private lists and their names too.
	( new Profiles() )->forget( $u['a'] );
	assert_fan( array() === $lists->all( $u['a'] ) && array() === $lists->names( $u['a'] ) && '' === get_user_meta( $u['a'], FanLists::NAMES_META, true ), 'An erased reader left a list or the name of a private list behind.' );

	$mmafc_f_done = true;
	echo wp_json_encode( array( 'ok' => true, 'fighters' => count( $f ) ), JSON_PRETTY_PRINT ) . PHP_EOL;
} finally {
	while ( ! $mmafc_f_done && ob_get_level() > 0 ) { ob_end_clean(); }
	$_GET = $mmafc_f_get;
	foreach ( array( 'mmaf_community_page', 'mmaf_community_handle' ) as $mmafc_f_var ) { set_query_var( $mmafc_f_var, '' ); }
	wp_set_current_user( 0 );
	foreach ( $mmafc_f_users as $mmafc_f_user ) { ( new Profiles() )->forget( $mmafc_f_user ); wp_delete_user( $mmafc_f_user ); delete_transient( 'mmafc_rl_top10_' . $mmafc_f_user ); delete_transient( 'mmafc_rl_list_new_' . $mmafc_f_user ); delete_transient( 'mmafc_rl_profile_' . $mmafc_f_user ); }
	if ( null === $mmafc_f_original ) { $wpdb->delete( $mmafc_f_canon['system_state'], array( 'state_key' => 'active_ranking_run_id' ) ); } else { $mmafc_f_runs->set_active_ranking_run_id( (int) $mmafc_f_original ); }
	if ( $mmafc_f_run ) { $wpdb->delete( $mmafc_f_canon['ranking_snapshots'], array( 'ranking_run_id' => $mmafc_f_run ) ); $wpdb->delete( $mmafc_f_canon['ranking_runs'], array( 'id' => $mmafc_f_run ) ); }
	foreach ( $mmafc_f_ids as $mmafc_f_id ) { $wpdb->delete( $mmafc_f_canon['fighters'], array( 'id' => $mmafc_f_id ) ); }
	foreach ( $mmafc_f_posts as $mmafc_f_post ) { wp_delete_post( $mmafc_f_post, true ); }
	if ( null === $mmafc_f_hours ) { delete_option( Config::FAN_HOURS_OPTION ); } else { update_option( Config::FAN_HOURS_OPTION, $mmafc_f_hours, false ); }
	if ( null === $mmafc_f_layout ) { delete_option( FanLists::LAYOUT_OPTION ); } else { update_option( FanLists::LAYOUT_OPTION, $mmafc_f_layout, true ); }
	if ( null === $mmafc_f_revision ) { delete_option( 'mmaf_fan_revision' ); } else { update_option( 'mmaf_fan_revision', $mmafc_f_revision, false ); }
	remove_filter( 'mmaf_community_fan_min_account_hours', '__return_zero' );
	remove_all_filters( 'mmaf_community_private_lists_max' );
	remove_filter( 'mmaf_community_area_enabled', '__return_true' );
	remove_filter( 'mmaf_community_feature_enabled', '__return_true' );
	remove_filter( 'mmaf_notifications_feature_enabled', '__return_true' );
	wp_cache_flush();
}
