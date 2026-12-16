<?php
namespace MMAF\DataEngine\Admin;

use MMAF\DataEngine\Repositories\FighterRepository;
use MMAF\DataEngine\Repositories\RankingCurrentRepository;
use MMAF\DataEngine\Repositories\RankingRunRepository;
use MMAF\DataEngine\Services\Operations\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only guide shown on the admin screens that lead to the official ranking:
 * 1 approve fighters (Fighters) → 2 confirm the operation (Operations) → 3 activate (Rankings).
 * It only reads counts and links to the existing screens; it never submits anything.
 */
final class RankingFlow {
	public const PAGES = array( 'mmaf', 'mmaf-health', 'mmaf-fighters', 'mmaf-operations', 'mmaf-rankings' );
	private const AWAITING_CACHE = 'mmaf_flow_awaiting_count';

	public static function enqueue_assets(): void {
		if ( ! in_array( sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ), self::PAGES, true ) ) { return; }
		wp_enqueue_style( 'mmaf-admin-flow', plugins_url( 'assets/admin-flow.css', MMAF_PLUGIN_FILE ), array(), (string) filemtime( MMAF_PLUGIN_DIR . 'assets/admin-flow.css' ) );
	}

	/**
	 * Newest completed calculation with rows that is newer than the live ranking, or null when the live one is current.
	 *
	 * @param array<int,array<string,mixed>> $recent   Runs ordered by id, newest first.
	 * @param callable(int):int               $rows_for Snapshot row count for a run id.
	 */
	public static function pending_draft( array $recent, int $active_id, callable $rows_for ): ?array {
		foreach ( $recent as $run ) {
			$id = (int) ( $run['id'] ?? 0 );
			if ( $id <= 0 ) { continue; }
			if ( $active_id > 0 && $id <= $active_id ) { return null; }
			if ( ( $run['status'] ?? '' ) !== 'completed' ) { continue; }
			if ( $rows_for( $id ) > 0 ) { return $run; }
		}
		return null;
	}

	/** Newest calculation that is still being built and is newer than the live ranking. */
	public static function running_draft( array $recent, int $active_id ): ?array {
		foreach ( $recent as $run ) {
			$id = (int) ( $run['id'] ?? 0 );
			if ( $active_id > 0 && $id <= $active_id ) { return null; }
			if ( in_array( $run['status'] ?? '', array( 'draft', 'running' ), true ) ) { return $run; }
			if ( ( $run['status'] ?? '' ) === 'completed' ) { return null; }
		}
		return null;
	}

	/**
	 * @param array{recent?:array,active_id?:int,snapshot_counts?:array<int,int>} $context Values a page already loaded.
	 */
	public static function state( array $context = array() ): array {
		global $wpdb;

		$awaiting = get_transient( self::AWAITING_CACHE );
		if ( ! is_numeric( $awaiting ) ) {
			$awaiting = ( new FighterRepository() )->count( '', array( 'review_scope' => 'awaiting_approval' ) );
			set_transient( self::AWAITING_CACHE, (int) $awaiting, 2 * MINUTE_IN_SECONDS );
		}

		$jobs = Schema::tables()['jobs'];
		$rows = $wpdb->get_results( "SELECT status, COUNT(*) AS total, MAX(id) AS latest FROM {$jobs} WHERE kind = 'fighters' AND status IN ('previewing','ready','running','paused') GROUP BY status", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$operations = array( 'ready' => 0, 'ready_id' => 0, 'busy' => 0 );
		foreach ( (array) $rows as $row ) {
			if ( $row['status'] === 'ready' ) {
				$operations['ready'] = (int) $row['total'];
				$operations['ready_id'] = (int) $row['latest'];
			} else {
				$operations['busy'] += (int) $row['total'];
			}
		}

		$runs = new RankingRunRepository();
		$recent = $context['recent'] ?? $runs->recent( 10 );
		if ( array_key_exists( 'active_id', $context ) ) {
			$active_id = (int) $context['active_id'];
		} else {
			$active = $runs->active();
			$active_id = (int) ( $active['id'] ?? 0 );
		}
		$counts = $context['snapshot_counts'] ?? array();
		$current = new RankingCurrentRepository();
		$rows_for = static function ( int $id ) use ( $counts, $current ): int {
			return array_key_exists( $id, $counts ) ? (int) $counts[ $id ] : $current->snapshot_count_for_run( $id );
		};
		$pending = self::pending_draft( $recent, $active_id, $rows_for );
		$running = $pending ? null : self::running_draft( $recent, $active_id );
		$excluded = $pending ? \MMAF\DataEngine\Services\RankingActivationService::excluded_in_run( (int) $pending['id'] ) : array( 'ufc' => 0, 'tracking' => 0 );
		$blocked = (int) $excluded['ufc'] + (int) $excluded['tracking'];

		return array(
			'awaiting'   => (int) $awaiting,
			'operations' => $operations,
			'ranking'    => array(
				'active_id'  => $active_id,
				'pending_id' => (int) ( $pending['id'] ?? 0 ),
				// A draft calculated before a UFC signing or exclusion cannot be activated; the flow must not call it ready.
				'pending_blocked' => $blocked,
				'running_id' => (int) ( $running['id'] ?? 0 ),
			),
		);
	}

	/** Serbian count form: 1 borac, 2–4 borca, 5+ boraca (11–14 take the plural). */
	public static function plural( int $n, string $one, string $few, string $many ): string {
		$mod10 = $n % 10; $mod100 = $n % 100;
		if ( $mod10 === 1 && $mod100 !== 11 ) { return $one; }
		if ( $mod10 >= 2 && $mod10 <= 4 && ( $mod100 < 12 || $mod100 > 14 ) ) { return $few; }
		return $many;
	}

	public static function markup( array $state, string $current ): string {
		$awaiting = (int) $state['awaiting'];
		$ops = $state['operations'];
		$rank = $state['ranking'];

		$steps = array();
		$steps[] = array(
			'key'    => 'fighters',
			'name'   => 'Odobri borce',
			'do'     => 'Izaberi borce i klikni „Odobri izabrane za ranking”.',
			'status' => $awaiting > 0 ? $awaiting . ' ' . self::plural( $awaiting, 'borac čeka', 'borca čekaju', 'boraca čeka' ) . ' odobrenje' : 'Nema boraca koji čekaju odobrenje',
			'work'   => $awaiting > 0,
			'url'    => admin_url( 'admin.php?page=mmaf-fighters&review_scope=awaiting_approval' ),
			'link'   => 'Otvori borce koji čekaju',
		);

		$ready = (int) $ops['ready'];
		$busy = (int) $ops['busy'];
		$parts = array();
		if ( $ready > 0 ) { $parts[] = $ready . ' ' . self::plural( $ready, 'čeka', 'čekaju', 'čeka' ) . ' potvrdu'; }
		if ( $busy > 0 ) { $parts[] = $busy . ' u obradi'; }
		$steps[] = array(
			'key'    => 'operations',
			'name'   => 'Potvrdi operaciju',
			'do'     => 'Pregledaj spisak boraca i klikni „Potvrdi i pokreni”.',
			'status' => $parts ? implode( ' · ', $parts ) : 'Nema operacija koje čekaju potvrdu',
			'work'   => $ready > 0,
			'url'    => $ready === 1 ? admin_url( 'admin.php?page=mmaf-operations&operation_id=' . (int) $ops['ready_id'] ) : admin_url( 'admin.php?page=mmaf-operations' ),
			'link'   => $ready === 1 ? 'Otvori operaciju #' . (int) $ops['ready_id'] : 'Otvori operacije',
		);

		$active_id = (int) $rank['active_id'];
		$pending_id = (int) $rank['pending_id'];
		$running_id = (int) $rank['running_id'];
		$blocked = (int) ( $rank['pending_blocked'] ?? 0 );
		if ( $pending_id > 0 && $blocked > 0 ) {
			$status = 'Obračun #' . $pending_id . ' ne može da se aktivira: ' . $blocked . ' ' . self::plural( $blocked, 'borac je', 'borca su', 'boraca je' ) . ' u međuvremenu ' . self::plural( $blocked, 'isključen', 'isključena', 'isključeno' ) . ' (UFC ili praćenje). Pripremi novi obračun.';
		} elseif ( $pending_id > 0 ) {
			$status = 'Obračun #' . $pending_id . ' je spreman' . ( $active_id > 0 ? ', javni je i dalje #' . $active_id : '' );
		} elseif ( $running_id > 0 ) {
			$status = 'Obračun #' . $running_id . ' se još računa';
		} else {
			$status = $active_id > 0 ? 'Javni ranking #' . $active_id . ' je ažuran' : 'Javni ranking još nije aktiviran';
		}
		$steps[] = array(
			'key'    => 'rankings',
			'name'   => 'Aktiviraj ranking',
			'do'     => 'Pregledaj obračun i klikni „Aktiviraj ranking”. Tek tada se menja javni ranking.',
			'status' => $status,
			'work'   => $pending_id > 0,
			'url'    => admin_url( 'admin.php?page=mmaf-rankings' ) . '#mmaf-activate-panel',
			'link'   => $pending_id > 0 ? ( $blocked > 0 ? 'Pripremi novi obračun' : 'Pregledaj i aktiviraj' ) : 'Otvori Rankings',
		);

		$html = '<nav class="mmaf-flow" aria-label="Kako borac ulazi u zvanični ranking">';
		$html .= '<p class="mmaf-flow-title"><strong>Kako borac ulazi u zvanični ranking</strong> <span>Tri koraka, ovim redom. Javni ranking se menja tek u trećem.</span></p>';
		$html .= '<ol class="mmaf-flow-steps">';
		foreach ( $steps as $index => $step ) {
			$is_current = $step['key'] === $current;
			$classes = 'mmaf-flow-step' . ( $is_current ? ' is-current' : '' ) . ( $step['work'] ? ' has-work' : '' );
			$html .= '<li class="' . esc_attr( $classes ) . '"' . ( $is_current ? ' aria-current="step"' : '' ) . '>';
			$html .= '<span class="mmaf-flow-head"><span class="mmaf-flow-num">' . (int) ( $index + 1 ) . '.</span> <strong class="mmaf-flow-name">' . esc_html( $step['name'] ) . '</strong>' . ( $is_current ? ' <span class="mmaf-flow-here">ovde si</span>' : '' ) . '</span>';
			$html .= '<span class="mmaf-flow-do">' . esc_html( $step['do'] ) . '</span>';
			$html .= '<span class="mmaf-flow-status">' . esc_html( $step['status'] ) . '</span>';
			$html .= '<a class="mmaf-flow-action" href="' . esc_url( $step['url'] ) . '">' . esc_html( $step['link'] ) . '</a>';
			$html .= '</li>';
		}
		return $html . '</ol></nav>';
	}

	/** Prints the guide; any read failure prints nothing instead of breaking the page. */
	public static function render( string $current = '', array $context = array() ): void {
		global $wpdb;
		if ( version_compare( (string) get_option( 'mmaf_db_version' ), '1.8.0', '<' ) ) { return; }
		$suppressed = isset( $wpdb ) ? $wpdb->suppress_errors( true ) : null;
		try {
			$html = self::markup( self::state( $context ), $current );
		} catch ( \Throwable $error ) {
			return;
		} finally {
			if ( isset( $wpdb ) ) { $wpdb->suppress_errors( (bool) $suppressed ); }
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in markup().
	}
}
