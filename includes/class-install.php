<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/** Database tables and scheduled jobs. */
final class Install {
	const DB_VERSION = '1';

	public static function activate(): void {
		self::create_tables();
		update_option( 'puffinmail_db_version', self::DB_VERSION, false );
	}

	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), Queue::GROUP );
		}
	}

	public static function maybe_upgrade(): void {
		if ( get_option( 'puffinmail_db_version' ) !== self::DB_VERSION ) {
			self::activate();
		}
	}

	public static function outbox_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'puffinmail_outbox';
	}

	public static function carts_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'puffinmail_carts';
	}

	private static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$collate = $wpdb->get_charset_collate();

		// Pending API calls. `dedupe_key` collapses repeated updates (e.g. a contact saved three times) into one.
		dbDelta(
			'CREATE TABLE ' . self::outbox_table() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				kind varchar(20) NOT NULL,
				dedupe_key varchar(191) NOT NULL,
				payload longtext NOT NULL,
				status varchar(10) NOT NULL DEFAULT 'pending',
				attempts smallint(5) unsigned NOT NULL DEFAULT 0,
				next_attempt_at datetime NOT NULL,
				last_error text NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY dedupe_key (dedupe_key),
				KEY due (status, next_attempt_at)
			) $collate;"
		);

		// Carts with a known email, for abandoned-cart reminders and restore links.
		dbDelta(
			'CREATE TABLE ' . self::carts_table() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				session_key varchar(64) NOT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				email varchar(190) NOT NULL DEFAULT '',
				token char(32) NOT NULL,
				contents longtext NOT NULL,
				contents_hash char(32) NOT NULL DEFAULT '',
				total decimal(19,4) NOT NULL DEFAULT 0,
				currency char(3) NOT NULL DEFAULT '',
				status varchar(12) NOT NULL DEFAULT 'active',
				reminders_sent tinyint(3) unsigned NOT NULL DEFAULT 0,
				coupon_code varchar(50) NOT NULL DEFAULT '',
				order_id bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				abandoned_at datetime NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY session_key (session_key),
				UNIQUE KEY token (token),
				KEY status_updated (status, updated_at),
				KEY email (email)
			) $collate;"
		);
	}
}
