<?php
namespace MMAF\DataEngine\Services\Push;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** What the reader wants pushed, per group. Everything is on until they switch it off; email settings are separate. */
final class Preferences {
	public const META = '_mmaf_push_prefs';

	/** @return array<string,bool> */
	public static function get( int $user_id ): array {
		$stored = json_decode( (string) get_user_meta( $user_id, self::META, true ), true );
		$prefs  = array();
		foreach ( Config::GROUPS as $group ) { $prefs[ $group ] = ! is_array( $stored ) || ! array_key_exists( $group, $stored ) || (bool) $stored[ $group ]; }
		return $prefs;
	}

	public static function wants( int $user_id, string $group ): bool {
		return self::get( $user_id )[ $group ] ?? false;
	}

	/** @param array<string,mixed> $changes Only known groups are read; the others keep their value. */
	public static function update( int $user_id, array $changes ): array {
		$prefs = self::get( $user_id );
		foreach ( Config::GROUPS as $group ) { if ( array_key_exists( $group, $changes ) ) { $prefs[ $group ] = rest_sanitize_boolean( $changes[ $group ] ); } }
		update_user_meta( $user_id, self::META, wp_json_encode( $prefs ) );
		return $prefs;
	}

	/** The group a kind of message belongs to. */
	public static function group( string $kind ): string {
		return array( 'new_bout' => 'fights', 'ufc_signed' => 'fights', 'cancelled' => 'fights', 'postponed' => 'fights', 'reminder_day' => 'reminders', 'reminder_soon' => 'reminders' )[ $kind ] ?? 'news';
	}
}
