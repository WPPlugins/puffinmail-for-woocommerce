<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin together. Every outbound call to PuffinMail goes through the Action Scheduler queue
 * (Queue), so shop requests never wait on the network and failed calls are retried.
 */
final class Plugin {
	/** @var Plugin|null */
	private static $instance = null;

	/** @var Api_Client */
	public $api;

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function boot(): void {
		Install::maybe_upgrade();
		$this->api = new Api_Client( Options::api_key() );

		Queue::init();
		Webhooks::init();
		Privacy::init();
		// The storefront script honours the WP Consent API (statistics) when a consent plugin provides it.
		add_filter( 'wp_consent_api_registered_' . plugin_basename( PUFFINMAIL_FILE ), '__return_true' );
		if ( is_admin() ) {
			Admin::init();
		}

		// Data sync and storefront features only run once the store is connected.
		if ( ! Options::connected() ) {
			return;
		}
		Customers::init();
		Orders::init();
		Consent::init();
		Backfill::init();
		Products::init();
		Coupon_Sync::init();
		if ( Options::yes( 'storefront_enabled' ) ) {
			Storefront::init();
		}
		if ( Options::yes( 'cart_enabled' ) ) {
			Carts::init();
		}
		if ( Options::yes( 'birthday_enabled' ) ) {
			Birthdays::init();
		}
		if ( Options::yes( 'cart_enabled' ) || Options::yes( 'birthday_enabled' ) ) {
			Coupons::init();
		}
	}

	/**
	 * Logs to WooCommerce > Status > Logs (source "puffinmail"). Debug messages only when debug logging is on.
	 *
	 * @param string $level   debug|info|warning|error.
	 * @param string $message Message.
	 * @param array  $context Extra data.
	 */
	public static function log( string $level, string $message, array $context = array() ): void {
		if ( 'debug' === $level && ! Options::yes( 'debug' ) ) {
			return;
		}
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array_merge( array( 'source' => 'puffinmail' ), $context ) );
		}
	}
}
