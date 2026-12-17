<?php
// Standalone renderer fixture: no WordPress bootstrap, database, or imported data.
namespace MMAF\DataEngine\Services\Upcoming {
	final class CalendarService {
		public static function timezones(): array { return array( 'Europe/Belgrade' => 'Belgrade', 'America/New_York' => 'New York', 'Asia/Tokyo' => 'Tokyo', 'UTC' => 'UTC' ); }
		public static function valid_timezone( ?string $zone ): string { return isset( self::timezones()[ $zone ?? '' ] ) ? $zone : 'Europe/Belgrade'; }
		public static function date_label( \DateTimeImmutable $date ): string { return $date->format( 'l, F j, Y' ); }
		public function month( string $month, string $timezone ): array {
			$first = new \DateTimeImmutable( $month . '-01' );
			$days = array();
			for ( $i = 1; $i <= (int) $first->format( 't' ); $i++ ) {
				$date = $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'm' ), $i );
				$count = $this->total( $date->format( 'Y-m-d' ) );
				$days[] = array( 'date' => $date->format( 'Y-m-d' ), 'day' => $i, 'weekday' => (int) $date->format( 'N' ), 'event_count' => $count, 'events' => array(), 'state' => $i < 5 ? 'past' : ( 7 === $i ? 'partial' : 'covered' ), 'is_today' => 5 === $i );
			}
			return array( 'month' => $month, 'label' => $first->format( 'F Y' ), 'days' => $days, 'coverage' => array( 'last_refreshed' => '2026-10-28T05:01:00Z' ) );
		}
		private function total( string $date ): int { return array( 1 => 0, 2 => 1, 3 => 3, 4 => 4, 5 => 19, 6 => 23, 7 => 1, 8 => 4, 9 => 4 )[ (int) substr( $date, -2 ) ] ?? 0; }
		// Days 1–4 have passed (today is the 5th). Result states per past event, by day and position, as Results::attach() reports them.
		private const PAST = array( 2 => array( 'final' ), 3 => array( 'none', 'pending', 'pending' ), 4 => array( 'final', 'pending', 'pending', 'partial' ) );
		private const LABELS = array( 'final' => 'Final', 'partial' => 'Results incoming', 'pending' => 'Result pending', 'none' => 'No result recorded' );
		/** Known outcomes cycle through a win for A, a win for B, a draw, a no contest; the ninth bout was cancelled. */
		private static function outcome( string $state, int $j ): array {
			if ( 'final' === $state || ( 'partial' === $state && $j < 4 ) ) {
				if ( 8 === $j ) return array( 'winner' => null, 'text' => 'Cancelled', 'known' => true );
				return array( array( 'winner' => 'a', 'text' => 'KO/TKO (Punches) · R2 · 3:14', 'known' => true ), array( 'winner' => 'b', 'text' => 'Decision (Unanimous) · R3 · 5:00', 'known' => true ), array( 'winner' => null, 'text' => 'Draw · Decision (Split) · R3 · 5:00', 'known' => true ), array( 'winner' => null, 'text' => 'No contest · R1 · 0:45', 'known' => true ) )[ $j % 4 ];
			}
			return array( 'winner' => null, 'text' => 'none' === $state ? 'No result recorded' : 'Result pending', 'known' => false );
		}
		public function day( string $date, string $timezone, int $page = 1, int $per_page = 20 ): array {
			$total = $this->total( $date );
			$day = (int) substr( $date, -2 );
			$past = $day < 5;
			$events = array();
			$titles = array( 'LFA 245: Khamzaev vs. Prescendo', 'Eternal MMA 111', 'OKTAGON 96: Gogoladze vs. Ayari', 'Motor City Cagefights 26', 'ACA 209: Frolov vs. Odilov', 'A very long event name that must wrap without hiding the time or overflowing the calendar column' );
			for ( $i = 0; $i < $total; $i++ ) {
				$bouts = array();
				$id = (int) substr( $date, -2 ) * 100 + $i;
				// Every third event (502, 505, ...) is postponed, so it offers no reminders, as in CalendarService.
				$postponed = 2 === $i % 3;
				// Fighter B of the third bout (2002) has an id but is not on the ranking, so the calendar offers no Follow for him.
				$state = $past ? ( self::PAST[ $day ][ $i ] ?? 'pending' ) : null;
				for ( $j = 0; $j < 9; $j++ ) $bouts[] = array( 'id' => $id * 10 + $j, 'late' => false, 'result' => $past ? self::outcome( $state, $j ) : null, 'fighter_a' => array( 'id' => 0 === $j ? 0 : 1000 + $j, 'followable' => 0 !== $j, 'name' => 'Fighter A ' . ( $j + 1 ), 'profile_url' => '/fighters/example-a/', 'source_url' => null ), 'fighter_b' => array( 'id' => 2000 + $j, 'followable' => 2 !== $j, 'name' => 'Fighter B ' . ( $j + 1 ), 'profile_url' => null, 'source_url' => 'https://www.tapology.com/' ), 'weight_class' => 'Lightweight', 'reminder_available' => ! $postponed && ! $past );
				// May 2's card gained a bout after it was announced: the results lane adds it, without a Tapology link.
				if ( 2 === $day ) $bouts[] = array( 'id' => 0, 'late' => true, 'result' => array( 'winner' => 'b', 'text' => 'Submission (Rear-Naked Choke) · R1 · 2:05', 'known' => true ), 'fighter_a' => array( 'id' => 3001, 'followable' => true, 'name' => 'Late Fighter A', 'profile_url' => '/fighters/late-a/', 'source_url' => null ), 'fighter_b' => array( 'id' => 0, 'followable' => false, 'name' => 'Late Fighter B', 'profile_url' => null, 'source_url' => null ), 'weight_class' => 'Featherweight', 'reminder_available' => false );
				$events[] = array( 'id' => $id, 'title' => $titles[ $i % count( $titles ) ], 'promotion' => 'Professional MMA', 'date' => $date, 'time' => 1 === $i ? null : ( 'Asia/Tokyo' === $timezone ? '23:30' : '18:30' ), 'venue' => 'Event Arena', 'location' => 'Belgrade, Serbia', 'status' => $postponed ? 'postponed' : 'scheduled', 'phase' => $past ? 'past' : 'upcoming', 'result' => $past ? array( 'state' => $state, 'label' => self::LABELS[ $state ], 'note' => 'pending' === $state ? 'Results appear here once they are confirmed.' : null ) : null, 'time_note' => 1 === $i ? 'Start time is not confirmed.' : null, 'source_url' => 'https://www.tapology.com/', 'bouts' => 1 === $i ? array() : $bouts );
			}
			return array( 'date' => $date, 'timezone' => $timezone, 'phase' => $past ? 'past' : 'upcoming', 'state' => $past ? 'past' : ( 7 === $day ? 'partial' : 'covered' ), 'events' => array_slice( $events, ( $page - 1 ) * $per_page, $per_page ), 'total' => $total, 'page' => $page, 'per_page' => $per_page, 'message' => ! $total ? ( $past ? 'No professional MMA events were listed for this day.' : 'No professional MMA events scheduled for this day.' ) : ( 7 === (int) substr( $date, -2 ) ? 'The full schedule for this day is not imported yet, so details may still change.' : null ) );
		}
	}
}
namespace MMAF\DataEngine\Services\Notifications {
	final class Config { public static function feature_enabled(): bool { return true; } }
}
namespace {
	$repo = dirname( __DIR__, 2 );
	define( 'ABSPATH', $repo . '/' );
	define( 'MMAF_PLUGIN_FILE', $repo . '/wp-content/plugins/mma-future-data-engine/mma-future-data-engine.php' );
	define( 'MMAF_PLUGIN_VERSION', 'fixture' );
	function sanitize_text_field( $value ) { return is_scalar( $value ) ? trim( (string) $value ) : ''; }
	function wp_unslash( $value ) { return $value; }
	function absint( $value ) { return abs( (int) $value ); }
	function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
	function esc_html( $value ) { return esc_attr( $value ); }
	function esc_url( $value ) { return esc_attr( $value ); }
	function wp_unique_id() { static $id = 0; return ++$id; }
	function rest_url( $path ) { return 'http://127.0.0.1:8098/fixture.php?api=' . ( str_ends_with( $path, '/day' ) ? 'day' : 'month' ); }
	function plugins_url( $path, $file ) { return '/fixture.php?asset=' . basename( $path ); }
	function wp_enqueue_style( ...$args ) {}
	function wp_enqueue_script( ...$args ) {}
	function wp_date( $format, $time ) { return gmdate( $format, $time ); }
	function selected( $a, $b ) { if ( $a === $b ) echo 'selected="selected"'; }
	function add_query_arg( $args ) { return '/fixture.php?' . http_build_query( array_merge( $_GET, $args ) ); }
	function remove_query_arg( $key, $url ) { $parts = parse_url( $url ); parse_str( $parts['query'] ?? '', $query ); unset( $query[ $key ] ); return $parts['path'] . '?' . http_build_query( $query ); }
	if ( PHP_SAPI === 'cli' && isset( $argv[1] ) ) parse_str( $argv[1], $_GET );
	// Defaults stand in for a bare preview URL; a link that names only the date keeps its month unset, as the email deep link may.
	if ( ! isset( $_GET['calendar_date'] ) ) $_GET += array( 'calendar_month' => '2027-05', 'calendar_date' => '2027-05-05' );
	$_GET += array( 'calendar_tz' => 'Europe/Belgrade' );
	if ( isset( $_GET['asset'] ) ) {
		$assets = array( 'event-calendar.js' => dirname( MMAF_PLUGIN_FILE ) . '/assets/event-calendar.js', 'event-calendar.css' => dirname( MMAF_PLUGIN_FILE ) . '/assets/event-calendar.css', 'notifications.css' => dirname( MMAF_PLUGIN_FILE ) . '/assets/notifications.css', 'color-scheme.css' => $repo . '/wp-content/themes/mma-future/assets/dist/css/color-scheme.css' );
		if ( ! isset( $assets[ $_GET['asset'] ] ) ) { http_response_code( 404 ); exit; }
		header( 'Content-Type: ' . ( str_ends_with( $_GET['asset'], '.js' ) ? 'text/javascript' : 'text/css' ) );
		readfile( $assets[ $_GET['asset'] ] ); exit;
	}
	if ( isset( $_GET['api'] ) ) {
		header( 'Content-Type: application/json' );
		$service = new \MMAF\DataEngine\Services\Upcoming\CalendarService();
		echo json_encode( 'day' === $_GET['api'] ? $service->day( $_GET['date'], $_GET['timezone'], max( 1, (int) ( $_GET['page'] ?? 1 ) ), max( 1, (int) ( $_GET['per_page'] ?? 20 ) ) ) : $service->month( $_GET['month'], $_GET['timezone'] ) ); exit;
	}
	require dirname( MMAF_PLUGIN_FILE ) . '/includes/Services/Upcoming/Renderer.php';
	require dirname( MMAF_PLUGIN_FILE ) . '/includes/Services/Notifications/Module.php';
	?>
<!doctype html><html lang="en" data-theme="<?php echo 'dark' === ( $_GET['theme'] ?? 'light' ) ? 'dark' : 'light'; ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>MMA Future — Calendar preview</title>
<link rel="stylesheet" href="http://mma-future.local/wp-content/themes/mma-future/assets/dist/css/output.css"><link rel="stylesheet" href="/fixture.php?asset=color-scheme.css"><link rel="stylesheet" href="/fixture.php?asset=event-calendar.css"><link rel="stylesheet" href="/fixture.php?asset=notifications.css">
<style>body{margin:0;background:var(--mmaf-canvas,#fff);color:var(--mmaf-text,#0f172a);font-family:Arial,sans-serif}main{padding:1px 0 32px}header.preview{padding:16px 24px;border-bottom:1px solid #64748b;font-size:12px}header.preview a{margin-left:12px;text-decoration:underline}</style></head><body><header class="preview">Calendar preview · isolated test data <a href="/fixture.php?theme=light">Light</a><a href="/fixture.php?theme=dark">Dark</a><a href="/fixture.php?nojs=1">Without JavaScript</a></header><main>
<?php \MMAF\DataEngine\Services\Upcoming\Renderer::render(); ?>
</main><?php if ( empty( $_GET['nojs'] ) ) : ?><script>window.mmafNotifications = { featureEnabled: true };</script><script src="/fixture.php?asset=event-calendar.js"></script><?php endif; ?></body></html>
<?php
}
