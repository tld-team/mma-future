<?php
namespace MMAF\DataEngine\Services\Push;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Schema 1.22.0: the reader's devices and every push queued for them (which a later on-site inbox reads too). */
final class Schema {
	public static function tables(): array {
		global $wpdb;
		return array(
			'devices'  => $wpdb->prefix . 'mmaf_push_subscriptions',
			'messages' => $wpdb->prefix . 'mmaf_push_messages',
		);
	}

	public static function sql(): array {
		global $wpdb;
		$t = self::tables();
		$c = $wpdb->get_charset_collate();
		return array(
			"CREATE TABLE {$t['devices']} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL,
				endpoint TEXT NOT NULL,
				endpoint_hash CHAR(64) NOT NULL,
				p256dh VARCHAR(120) NOT NULL,
				auth VARCHAR(40) NOT NULL,
				key_id CHAR(16) NOT NULL,
				platform VARCHAR(20) NOT NULL DEFAULT 'other',
				browser VARCHAR(20) NOT NULL DEFAULT 'other',
				status VARCHAR(20) NOT NULL DEFAULT 'active',
				fail_count INT UNSIGNED NOT NULL DEFAULT 0,
				last_error VARCHAR(120) NULL,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				last_seen_at DATETIME NULL,
				last_success_at DATETIME NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY push_endpoint (endpoint_hash),
				KEY push_user_status (user_id, status)
			) $c;",
			"CREATE TABLE {$t['messages']} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL,
				kind VARCHAR(32) NOT NULL,
				dedupe_key CHAR(64) NOT NULL,
				bout_id BIGINT UNSIGNED NULL,
				event_id BIGINT UNSIGNED NULL,
				title VARCHAR(160) NOT NULL,
				body VARCHAR(255) NOT NULL,
				url TEXT NULL,
				payload_json LONGTEXT NULL,
				counts_toward_limit TINYINT(1) NOT NULL DEFAULT 1,
				send_after DATETIME NOT NULL,
				expires_at DATETIME NOT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'pending',
				attempts INT UNSIGNED NOT NULL DEFAULT 0,
				delivery_id CHAR(32) NULL,
				devices_sent INT UNSIGNED NOT NULL DEFAULT 0,
				error VARCHAR(120) NULL,
				sent_at DATETIME NULL,
				clicked_at DATETIME NULL,
				read_at DATETIME NULL,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY push_user_dedupe (user_id, dedupe_key),
				KEY push_queue (status, send_after),
				KEY push_user_sent (user_id, sent_at),
				KEY push_user_bout (user_id, bout_id),
				KEY push_delivery (delivery_id)
			) $c;",
		);
	}
}
