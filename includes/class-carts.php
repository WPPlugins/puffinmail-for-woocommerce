<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/**
 * Abandoned carts. Carts are stored locally once we know the shopper's email (logged in, or typed at checkout).
 * A job every five minutes sends `cart.abandoned` after the configured quiet period and, optionally,
 * `cart.abandoned.reminder` later with a single-use coupon. PuffinMail automations triggered by those events send
 * the emails. Each event carries the items and a restore link that rebuilds the cart on any device.
 *
 * The plugin owns the timing, so a cart that's bought or emptied never gets a reminder.
 */
final class Carts {
	const CHECK_HOOK  = 'puffinmail_carts_check';
	const QUERY_ARG   = 'puffinmail_cart';
	const EXPIRE_DAYS = 30;

	/** @var bool */
	private static $capture_pending = false;

	public static function init(): void {
		add_action( 'woocommerce_cart_updated', array( __CLASS__, 'queue_capture' ) );
		add_action( 'woocommerce_store_api_cart_update_customer_from_request', array( __CLASS__, 'queue_capture' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_script' ) );
		add_action( 'wp_ajax_puffinmail_capture_email', array( __CLASS__, 'ajax_capture_email' ) );
		add_action( 'wp_ajax_nopriv_puffinmail_capture_email', array( __CLASS__, 'ajax_capture_email' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'maybe_restore' ), 20 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'order_created' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'order_created' ) );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'order_paid' ), 10, 4 );
		add_action( self::CHECK_HOOK, array( __CLASS__, 'check' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	public static function schedule(): void {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::CHECK_HOOK ) ) {
			as_schedule_recurring_action( time() + 60, 5 * MINUTE_IN_SECONDS, self::CHECK_HOOK, array(), Queue::GROUP );
		}
	}

	// -- Capture ---------------------------------------------------------------------------------------------

	/** Cart hooks fire several times per request; capture once at the end. */
	public static function queue_capture(): void {
		if ( ! self::$capture_pending ) {
			self::$capture_pending = true;
			add_action( 'shutdown', array( __CLASS__, 'capture' ), 5 );
		}
	}

	public static function capture(): void {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->session ) {
			return;
		}
		global $wpdb;
		$table = Install::carts_table();
		$key   = self::session_key();
		if ( '' === $key ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE session_key = %s", $table, $key ), ARRAY_A );

		if ( WC()->cart->is_empty() ) {
			// Emptied by hand: forget it. Emptied by checkout (linked to an order): order_paid decides.
			if ( $row && ! (int) $row['order_id'] && in_array( $row['status'], array( 'active', 'abandoned' ), true ) ) {
				$wpdb->delete( $table, array( 'id' => (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			}
			return;
		}

		$email = self::shopper_email();
		if ( '' === $email && ! $row ) {
			return; // Nobody to remind.
		}
		$contents = self::contents();
		$hash     = md5( wp_json_encode( $contents ) );
		$now      = gmdate( 'Y-m-d H:i:s' );

		if ( ! $row ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
				$table,
				array(
					'session_key'   => $key,
					'user_id'       => get_current_user_id(),
					'email'         => $email,
					'token'         => bin2hex( random_bytes( 16 ) ),
					'contents'      => wp_json_encode( $contents ),
					'contents_hash' => $hash,
					'total'         => (float) WC()->cart->get_total( 'edit' ),
					'currency'      => get_woocommerce_currency(),
					'status'        => 'active',
					'created_at'    => $now,
					'updated_at'    => $now,
				)
			);
			return;
		}

		if ( 'recovered' === $row['status'] ) {
			// A new cart after a purchase in the same session: start over.
			$wpdb->delete( $table, array( 'id' => (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			self::capture();
			return;
		}
		$changed = $hash !== $row['contents_hash'] || ( '' !== $email && $email !== $row['email'] );
		if ( ! $changed ) {
			return;
		}
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$table,
			array(
				'user_id'       => get_current_user_id() ? get_current_user_id() : (int) $row['user_id'],
				'email'         => '' !== $email ? $email : $row['email'],
				'contents'      => wp_json_encode( $contents ),
				'contents_hash' => $hash,
				'total'         => (float) WC()->cart->get_total( 'edit' ),
				// Activity after a reminder makes the cart active again; reminders already sent aren't repeated.
				'status'        => 'active',
				'order_id'      => 0,
				'updated_at'    => $now,
			),
			array( 'id' => (int) $row['id'] )
		);
	}

	public static function enqueue_script(): void {
		if ( ! is_checkout() || is_user_logged_in() || ! Options::yes( 'cart_capture_guests' ) ) {
			return;
		}
		wp_enqueue_script( 'puffinmail-checkout', PUFFINMAIL_URL . 'assets/js/checkout.js', array( 'jquery' ), PUFFINMAIL_VERSION, true );
		wp_localize_script(
			'puffinmail-checkout',
			'puffinmailCheckout',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'puffinmail_capture' ),
			)
		);
	}

	/** Classic checkout: remember the email as soon as it's typed, so the cart can be recovered. */
	public static function ajax_capture_email(): void {
		check_ajax_referer( 'puffinmail_capture', 'nonce' );
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		// At most 10 addresses an hour from one IP, so the endpoint can't be used to queue reminders to strangers.
		$limit_key = 'puffinmail_capture_' . md5( class_exists( 'WC_Geolocation' ) ? \WC_Geolocation::get_ip_address() : '' );
		$attempts  = (int) get_transient( $limit_key );
		if ( $attempts >= 10 ) {
			wp_send_json_success();
		}
		set_transient( $limit_key, $attempts + 1, HOUR_IN_SECONDS );
		if ( is_email( $email ) && WC()->session ) {
			if ( ! WC()->session->has_session() ) {
				WC()->session->set_customer_session_cookie( true );
			}
			WC()->session->set( 'puffinmail_email', strtolower( $email ) );
			self::capture();
		}
		wp_send_json_success();
	}

	// -- Restore and recovery --------------------------------------------------------------------------------

	public static function restore_url( string $token ): string {
		return add_query_arg( self::QUERY_ARG, $token, home_url( '/' ) );
	}

	/** Rebuilds a cart from a reminder email's link, applies its coupon and goes to checkout. */
	public static function maybe_restore(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the token is the credential.
		$token = isset( $_GET[ self::QUERY_ARG ] ) ? preg_replace( '/[^a-f0-9]/', '', sanitize_key( wp_unslash( $_GET[ self::QUERY_ARG ] ) ) ) : '';
		if ( '' === $token || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}
		global $wpdb;
		$table = Install::carts_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE token = %s", $table, $token ), ARRAY_A );
		if ( ! $row || 'recovered' === $row['status'] ) {
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}

		if ( ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}
		WC()->cart->empty_cart();
		foreach ( (array) json_decode( $row['contents'], true ) as $item ) {
			WC()->cart->add_to_cart( (int) $item['product_id'], (int) $item['quantity'], (int) ( $item['variation_id'] ?? 0 ), (array) ( $item['variation'] ?? array() ) );
		}
		// The email first: the coupon is restricted to it, and WooCommerce checks that when it's applied.
		if ( ! is_user_logged_in() && $row['email'] && ! WC()->customer->get_billing_email() ) {
			WC()->session->set( 'puffinmail_email', $row['email'] );
			WC()->customer->set_billing_email( $row['email'] );
			WC()->customer->save();
		}
		if ( $row['coupon_code'] && ! WC()->cart->has_discount( $row['coupon_code'] ) ) {
			WC()->cart->apply_coupon( $row['coupon_code'] );
		}

		// This session now owns the cart row (drop any cart row the session already had).
		$key = self::session_key();
		if ( $key && $key !== $row['session_key'] ) {
			$wpdb->delete( $table, array( 'session_key' => $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$wpdb->update( $table, array( 'session_key' => $key ), array( 'id' => (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		}
		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}

	/**
	 * Links the session's cart to the new order. The cart only counts as recovered once the order is paid (see
	 * order_paid), so a failed payment still gets reminders.
	 */
	public static function order_created( $order_or_id, $posted = null, $order = null ): void {
		if ( ! $order instanceof \WC_Order ) {
			$order = $order_or_id instanceof \WC_Order ? $order_or_id : wc_get_order( $order_or_id );
		}
		$key = self::session_key();
		if ( ! $order instanceof \WC_Order || '' === $key ) {
			return;
		}
		global $wpdb;
		$wpdb->update( Install::carts_table(), array( 'order_id' => $order->get_id() ), array( 'session_key' => $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
	}

	/** A paid (or on-hold) order recovers its cart; after a reminder that also sends `cart.recovered`. */
	public static function order_paid( $order_id, $from, $to, $order ): void {
		if ( ! $order instanceof \WC_Order || ! in_array( $to, array_merge( wc_get_is_paid_statuses(), array( 'on-hold' ) ), true ) ) {
			return;
		}
		global $wpdb;
		$table = Install::carts_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE order_id = %d AND status <> 'recovered'", $table, $order->get_id() ), ARRAY_A );
		if ( ! $row ) {
			return;
		}
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$table,
			array(
				'status'     => 'recovered',
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => (int) $row['id'] )
		);
		if ( (int) $row['reminders_sent'] > 0 ) {
			$order->update_meta_data( '_puffinmail_recovered_cart', (int) $row['id'] );
			$order->save_meta_data();
			Queue::event(
				array(
					'type'        => 'cart.recovered',
					'id'          => 'cart:' . $row['id'],
					'email'       => $order->get_billing_email(),
					'occurred_at' => gmdate( 'c' ),
					'currency'    => $order->get_currency(),
					'properties'  => array(
						'cart_id'        => (int) $row['id'],
						'order_id'       => $order->get_id(),
						'order_number'   => $order->get_order_number(),
						'total'          => round( (float) $order->get_total(), 2 ),
						'reminders_sent' => (int) $row['reminders_sent'],
					),
				)
			);
		}
	}

	// -- Abandonment ------------------------------------------------------------------------------------------

	public static function check(): void {
		global $wpdb;
		$table = Install::carts_table();
		$now   = time();

		// First reminder after the quiet period (carts older than a week are left alone).
		$quiet = max( 15, Options::int( 'cart_abandon_minutes' ) ) * MINUTE_IN_SECONDS;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'active' AND reminders_sent = 0 AND email <> '' AND updated_at < %s AND updated_at > %s ORDER BY id LIMIT 100", $table, gmdate( 'Y-m-d H:i:s', $now - $quiet ), gmdate( 'Y-m-d H:i:s', $now - WEEK_IN_SECONDS ) ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			self::remind( $row, 1 );
		}

		// Second reminder (with coupon), counted from the first.
		if ( Options::yes( 'cart_second_reminder' ) ) {
			$wait = max( 1, Options::int( 'cart_second_after_hours' ) ) * HOUR_IN_SECONDS;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'abandoned' AND reminders_sent = 1 AND abandoned_at < %s AND abandoned_at > %s ORDER BY id LIMIT 100", $table, gmdate( 'Y-m-d H:i:s', $now - $wait ), gmdate( 'Y-m-d H:i:s', $now - WEEK_IN_SECONDS - $wait ) ), ARRAY_A );
			foreach ( (array) $rows as $row ) {
				self::remind( $row, 2 );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE updated_at < %s", $table, gmdate( 'Y-m-d H:i:s', $now - self::EXPIRE_DAYS * DAY_IN_SECONDS ) ) );
	}

	private static function remind( array $row, int $number ): void {
		global $wpdb;
		$table = Install::carts_table();

		// Bought on another device or session since the cart was last touched: nothing to remind about.
		if ( self::ordered_since( $row['email'], strtotime( $row['updated_at'] . ' UTC' ) ) ) {
			$wpdb->update( $table, array( 'status' => 'recovered' ), array( 'id' => (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			return;
		}

		$coupon = null;
		if ( 2 === $number && Options::yes( 'cart_coupon' ) ) {
			$coupon = Coupons::create( $row['email'], Options::get( 'cart_coupon_type' ), (float) Options::get( 'cart_coupon_amount' ), Options::int( 'cart_coupon_days' ), 'cart' );
		}

		$items = array();
		foreach ( (array) json_decode( $row['contents'], true ) as $item ) {
			$items[] = $item['line'];
		}
		Queue::event(
			array(
				'type'        => 1 === $number ? 'cart.abandoned' : 'cart.abandoned.reminder',
				'id'          => 'cart:' . $row['id'],
				'email'       => $row['email'],
				'occurred_at' => gmdate( 'c' ),
				'currency'    => $row['currency'],
				'notify'      => 'all' === Options::get( 'cart_audience' ) ? 'always' : 'subscribed',
				'properties'  => array(
					'cart_id'     => (int) $row['id'],
					'reminder'    => $number,
					'total'       => round( (float) $row['total'], 2 ),
					'item_count'  => array_sum( wp_list_pluck( $items, 'quantity' ) ),
					'items'       => $items,
					'restore_url' => self::restore_url( $row['token'] ),
					'coupon'      => $coupon,
				),
			)
		);

		$update = array(
			'status'         => 'abandoned',
			'reminders_sent' => $number,
		);
		if ( 1 === $number ) {
			$update['abandoned_at'] = gmdate( 'Y-m-d H:i:s' );
		}
		if ( $coupon ) {
			$update['coupon_code'] = $coupon['code'];
		}
		$wpdb->update( $table, $update, array( 'id' => (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
	}

	private static function ordered_since( string $email, int $since ): bool {
		$orders = wc_get_orders(
			array(
				'billing_email' => $email,
				'date_created'  => '>' . $since,
				'status'        => array_merge( wc_get_is_paid_statuses(), array( 'on-hold' ) ),
				'limit'         => 1,
				'return'        => 'ids',
			)
		);
		return ! empty( $orders );
	}

	// -- Helpers ---------------------------------------------------------------------------------------------

	private static function session_key(): string {
		if ( is_user_logged_in() ) {
			return 'u:' . get_current_user_id();
		}
		if ( ! WC()->session || ! WC()->session->has_session() ) {
			return '';
		}
		return 's:' . WC()->session->get_customer_id();
	}

	private static function shopper_email(): string {
		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			return strtolower( $user->user_email );
		}
		if ( ! Options::yes( 'cart_capture_guests' ) ) {
			return '';
		}
		$email = (string) WC()->session->get( 'puffinmail_email' );
		if ( '' === $email && WC()->customer ) {
			$email = (string) WC()->customer->get_billing_email(); // Set by the block checkout as it's typed.
		}
		$email = strtolower( trim( $email ) );
		return is_email( $email ) ? $email : '';
	}

	/** What's needed to rebuild the cart, plus a display line for emails. */
	private static function contents(): array {
		$contents = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			$product    = $item['data'] ?? null;
			$contents[] = array(
				'product_id'   => (int) $item['product_id'],
				'variation_id' => (int) ( $item['variation_id'] ?? 0 ),
				'variation'    => (array) ( $item['variation'] ?? array() ),
				'quantity'     => (int) $item['quantity'],
				'line'         => Mapper::product_line( $product, (int) $item['quantity'], $product instanceof \WC_Product ? (float) wc_get_price_including_tax( $product ) : 0.0 ),
			);
		}
		return $contents;
	}
}
