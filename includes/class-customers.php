<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps registered customers in sync as PuffinMail contacts. Syncing a contact doesn't subscribe it to the
 * newsletter (that only happens with consent, see Consent); it makes the customer's details and order stats
 * available for segments, abandoned-cart and order emails.
 */
final class Customers {
	const SYNC_HOOK = 'puffinmail_sync_customer';

	public static function init(): void {
		add_action( 'woocommerce_created_customer', array( __CLASS__, 'schedule' ) );
		add_action( 'woocommerce_update_customer', array( __CLASS__, 'schedule' ) );
		add_action( 'profile_update', array( __CLASS__, 'schedule' ) );
		add_action( self::SYNC_HOOK, array( __CLASS__, 'sync' ) );
	}

	/** Defers building the payload (it queries order stats) to a background job; repeat saves collapse. */
	public static function schedule( $user_id ): void {
		$user_id = (int) $user_id;
		if ( $user_id && self::is_customer( $user_id ) && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::SYNC_HOOK, array( $user_id ), Queue::GROUP, true );
		}
	}

	public static function sync( $user_id ): void {
		$user_id = (int) $user_id;
		if ( ! self::is_customer( $user_id ) ) {
			return;
		}
		$customer = new \WC_Customer( $user_id );
		Queue::contact( Mapper::contact_from_customer( $customer ) );
	}

	/** Customers and subscribers only; never sync staff accounts. */
	public static function is_customer( int $user_id ): bool {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}
		$roles = (array) apply_filters( 'puffinmail_customer_roles', array( 'customer', 'subscriber' ) );
		return (bool) array_intersect( $roles, (array) $user->roles );
	}

	/** Newsletter status we last knew for a customer: subscribed, pending, unsubscribed or '' (never asked). */
	public static function status( int $user_id ): string {
		return (string) get_user_meta( $user_id, 'puffinmail_status', true );
	}

	public static function set_status( int $user_id, string $status ): void {
		update_user_meta( $user_id, 'puffinmail_status', $status );
	}
}
