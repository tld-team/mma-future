<?php
/** Who is emailed about which calendar change, and when two calendar rows are the same fight. Plain rules; no database. */
namespace {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
	$GLOBALS['filters'] = array();
	function apply_filters( $hook, $value, ...$args ) { return isset( $GLOBALS['filters'][ $hook ] ) ? $GLOBALS['filters'][ $hook ]( $value, ...$args ) : $value; }
	function get_option( $name, $default = false ) { return $default; }
}

namespace MMAF\DataEngine\Services\Notifications {
	final class Schema { public static function tables(): array { return array(); } }
	$includes = ABSPATH . 'wp-content/plugins/mma-future-data-engine/includes/Services/Notifications/';
	require $includes . 'Config.php';
	require $includes . 'Repository.php';
}

namespace {
	use MMAF\DataEngine\Services\Notifications\Config;
	use MMAF\DataEngine\Services\Notifications\Repository;

	function rules_check( bool $ok, string $label ): void {
		if ( ! $ok ) { throw new RuntimeException( $label ); }
		echo "PASS: $label\n";
	}

	// One email per fight: the announcement. Later changes are recorded but not sent; a fight that will not happen as planned
	// is reported only to the readers who asked for its reminder.
	rules_check( 'followers' === Config::change_audience( 'new_bout' ), 'A new fight goes to the followers of its fighters' );
	rules_check( 'reminders' === Config::change_audience( 'cancelled' ) && 'reminders' === Config::change_audience( 'postponed' ), 'A cancellation or postponement goes only to readers who asked for the reminder' );
	rules_check( 'none' === Config::change_audience( 'schedule_changed' ) && 'none' === Config::change_audience( 'opponent_changed' ), 'A moved date or a new opponent is not emailed' );
	rules_check( 'none' === Config::change_audience( 'something_new' ), 'An unknown change type is not emailed' );
	$GLOBALS['filters']['mmaf_notifications_change_audience'] = static fn( string $audience, string $type ): string => 'schedule_changed' === $type ? 'followers' : ( 'opponent_changed' === $type ? 'everyone' : $audience );
	rules_check( 'followers' === Config::change_audience( 'schedule_changed' ), 'A site can choose to email a change type again' );
	rules_check( 'none' === Config::change_audience( 'opponent_changed' ), 'An unknown audience falls back to the default' );
	unset( $GLOBALS['filters']['mmaf_notifications_change_audience'] );

	$fight = static fn( int $a_id, string $a, int $b_id, string $b ): array => array( 'fighter_a_id' => $a_id, 'fighter_a_name' => $a, 'fighter_b_id' => $b_id, 'fighter_b_name' => $b );
	rules_check( Repository::same_pair( $fight( 11, 'Alpha One', 12, 'Beta Two' ), $fight( 11, 'Alpha One', 12, 'Beta Two' ) ), 'Two rows with the same linked fighters are the same fight' );
	rules_check( Repository::same_pair( $fight( 11, 'Alpha One', 12, 'Beta Two' ), $fight( 12, 'Beta Two', 11, 'Alpha One' ) ), 'The order of the corners does not matter' );
	rules_check( Repository::same_pair( $fight( 11, 'Alpha One', 0, 'Beta  Two' ), $fight( 11, 'Alpha One', 12, 'beta two' ) ), 'An unlinked corner is matched by name' );
	rules_check( ! Repository::same_pair( $fight( 11, 'Alpha One', 12, 'Beta Two' ), $fight( 11, 'Alpha One', 13, 'Beta Two' ) ), 'Two linked fighters with the same name are different fighters' );
	rules_check( ! Repository::same_pair( $fight( 11, 'Alpha One', 12, 'Beta Two' ), $fight( 11, 'Alpha One', 14, 'Gamma Three' ) ), 'A different opponent is a different fight' );
	rules_check( ! Repository::same_pair( $fight( 11, 'Alpha One', 0, '' ), $fight( 11, 'Alpha One', 0, '' ) ), 'Two empty corners are not a match' );

	echo "Notification rules are consistent.\n";
}
