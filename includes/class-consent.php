<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/**
 * Newsletter consent: an opt-in checkbox at checkout (classic and block checkout), on the My Account
 * registration form, and a subscribe/unsubscribe toggle in My Account > Account details.
 *
 * Only an explicit opt-in subscribes someone. Consent details (when, where, the wording shown and the IP) are
 * sent with the subscription so PuffinMail keeps a record of it.
 */
final class Consent {
	const FIELD       = 'puffinmail_optin';
	const BLOCK_FIELD = 'puffinmail/optin';
	const ORDER_META  = '_puffinmail_optin';

	public static function init(): void {
		if ( Options::yes( 'optin_enabled' ) ) {
			// Classic checkout.
			add_action( 'woocommerce_review_order_before_submit', array( __CLASS__, 'render_checkout_field' ) );
			add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_classic_checkout' ) );
			add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'checkout_processed' ), 20, 3 );
			// Block checkout.
			add_action( 'woocommerce_init', array( __CLASS__, 'register_block_field' ) );
			add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'checkout_processed' ), 20 );
		}
		if ( Options::yes( 'optin_account' ) ) {
			add_action( 'woocommerce_register_form', array( __CLASS__, 'render_register_field' ) );
			add_action( 'woocommerce_created_customer', array( __CLASS__, 'save_registration' ), 5 );
			add_action( 'woocommerce_edit_account_form', array( __CLASS__, 'render_account_field' ) );
			add_action( 'woocommerce_save_account_details', array( __CLASS__, 'save_account' ) );
		}
	}

	public static function label(): string {
		return Options::get( 'optin_label' );
	}

	// -- Checkout ---------------------------------------------------------------------------------------------

	public static function render_checkout_field(): void {
		$user_id = get_current_user_id();
		if ( $user_id && 'subscribed' === Customers::status( $user_id ) ) {
			return; // Already subscribed; don't ask again.
		}
		woocommerce_form_field(
			self::FIELD,
			array(
				'type'  => 'checkbox',
				'class' => array( 'form-row-wide', 'puffinmail-optin' ),
				'label' => esc_html( self::label() ),
			),
			Options::yes( 'optin_checked' ) ? 1 : 0
		);
	}

	public static function save_classic_checkout( \WC_Order $order ): void {
		// Nonce verified by WooCommerce's checkout processing.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! empty( $_POST[ self::FIELD ] ) ) {
			self::mark_order( $order );
		}
	}

	public static function register_block_field(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'       => self::BLOCK_FIELD,
				'label'    => self::label(),
				'location' => 'order',
				'type'     => 'checkbox',
			)
		);
	}

	/**
	 * Runs for both checkouts once the order exists. Classic passes ($order_id, $posted, $order); the block
	 * checkout passes ($order).
	 */
	public static function checkout_processed( $order_or_id, $posted = null, $order = null ): void {
		if ( ! $order instanceof \WC_Order ) {
			$order = $order_or_id instanceof \WC_Order ? $order_or_id : wc_get_order( $order_or_id );
		}
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( 'yes' !== $order->get_meta( self::ORDER_META ) && self::block_field_checked( $order ) ) {
			self::mark_order( $order );
			$order->save();
		}
		if ( 'yes' !== $order->get_meta( self::ORDER_META ) ) {
			return;
		}

		$contact                 = Mapper::contact_from_order( $order );
		$contact['subscription'] = self::subscription( 'checkout', (string) $order->get_meta( '_puffinmail_optin_at' ), $order->get_customer_ip_address() );
		Queue::contact( $contact );
		if ( $order->get_customer_id() ) {
			Customers::set_status( $order->get_customer_id(), 'subscribed' );
		}
	}

	private static function mark_order( \WC_Order $order ): void {
		$order->update_meta_data( self::ORDER_META, 'yes' );
		$order->update_meta_data( '_puffinmail_optin_at', gmdate( 'c' ) );
	}

	private static function block_field_checked( \WC_Order $order ): bool {
		if ( class_exists( \Automattic\WooCommerce\Blocks\Package::class ) && class_exists( \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class ) ) {
			$fields = \Automattic\WooCommerce\Blocks\Package::container()->get( \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class );
			return (bool) $fields->get_field_from_object( self::BLOCK_FIELD, $order, 'other' );
		}
		return false;
	}

	// -- My Account ------------------------------------------------------------------------------------------

	public static function render_register_field(): void {
		woocommerce_form_field(
			self::FIELD,
			array(
				'type'  => 'checkbox',
				'class' => array( 'form-row-wide', 'puffinmail-optin' ),
				'label' => esc_html( self::label() ),
			),
			Options::yes( 'optin_checked' ) ? 1 : 0
		);
	}

	public static function save_registration( $user_id ): void {
		// Nonce verified by WooCommerce's registration handler.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( empty( $_POST[ self::FIELD ] ) || isset( $_POST['woocommerce-process-checkout-nonce'] ) ) {
			return; // Checkout sign-ups are handled with the order.
		}
		self::subscribe_user( (int) $user_id, 'registration' );
	}

	public static function render_account_field(): void {
		$status = Customers::status( get_current_user_id() );
		woocommerce_form_field(
			self::FIELD,
			array(
				'type'        => 'checkbox',
				'class'       => array( 'form-row-wide', 'puffinmail-optin' ),
				'label'       => esc_html( self::label() ),
				'description' => 'pending' === $status ? esc_html__( 'Check your inbox to confirm your subscription.', 'puffinmail-for-woocommerce' ) : '',
			),
			in_array( $status, array( 'subscribed', 'pending' ), true ) ? 1 : 0
		);
		echo '<input type="hidden" name="puffinmail_optin_shown" value="1" />';
	}

	public static function save_account( $user_id ): void {
		// Nonce verified by WooCommerce's account details handler.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( empty( $_POST['puffinmail_optin_shown'] ) ) {
			return;
		}
		$user_id = (int) $user_id;
		$wants   = ! empty( $_POST[ self::FIELD ] );
		// phpcs:enable
		$status = Customers::status( $user_id );
		$is_in  = in_array( $status, array( 'subscribed', 'pending' ), true );

		if ( $wants && ! $is_in ) {
			self::subscribe_user( $user_id, 'account' );
		} elseif ( ! $wants && $is_in ) {
			$user = get_userdata( $user_id );
			if ( $user ) {
				Queue::unsubscribe( $user->user_email );
				Customers::set_status( $user_id, 'unsubscribed' );
			}
		}
	}

	private static function subscribe_user( int $user_id, string $source ): void {
		$contact                 = Mapper::contact_from_customer( new \WC_Customer( $user_id ) );
		$contact['subscription'] = self::subscription( $source, gmdate( 'c' ), \WC_Geolocation::get_ip_address() );
		Queue::contact( $contact );
		Customers::set_status( $user_id, 'subscribed' );
	}

	/** The consent record sent with an opt-in. */
	private static function subscription( string $source, string $at, string $ip ): array {
		return array(
			'source'     => $source,
			'consent_at' => $at ? $at : gmdate( 'c' ),
			'ip'         => $ip,
			'text'       => self::label(),
		);
	}
}
