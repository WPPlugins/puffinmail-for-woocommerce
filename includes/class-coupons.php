<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/** Single-use, email-locked coupons for cart reminders and birthdays. Expired ones are cleaned up daily. */
final class Coupons {
	const META = '_puffinmail_generated';

	public static function init(): void {
		add_action( 'puffinmail_coupon_cleanup', array( __CLASS__, 'cleanup' ) );
		add_action(
			'init',
			static function () {
				if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( 'puffinmail_coupon_cleanup' ) ) {
					as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, 'puffinmail_coupon_cleanup', array(), Queue::GROUP );
				}
			}
		);
	}

	/**
	 * @param string $email   Only this customer can use it.
	 * @param string $type    percent|fixed_cart.
	 * @param float  $amount  Discount amount.
	 * @param int    $days    Valid for this many days.
	 * @param string $purpose cart|birthday (stored for reporting).
	 * @return array{code:string,amount:float,type:string,expires_at:string}|null
	 */
	public static function create( string $email, string $type, float $amount, int $days, string $purpose ): ?array {
		if ( $amount <= 0 ) {
			return null;
		}
		$type    = 'fixed' === $type || 'fixed_cart' === $type ? 'fixed_cart' : 'percent';
		$expires = time() + max( 1, $days ) * DAY_IN_SECONDS;

		$coupon = new \WC_Coupon();
		$coupon->set_code( self::unique_code( 'birthday' === $purpose ? 'BDAY' : 'COMEBACK' ) );
		$coupon->set_discount_type( $type );
		$coupon->set_amount( $amount );
		$coupon->set_usage_limit( 1 );
		$coupon->set_usage_limit_per_user( 1 );
		$coupon->set_email_restrictions( array( $email ) );
		$coupon->set_date_expires( $expires );
		$coupon->set_individual_use( true );
		$coupon->set_description( sprintf( 'PuffinMail %s coupon for %s', $purpose, $email ) );
		$coupon->update_meta_data( self::META, $purpose );
		$coupon->save();

		return array(
			'code'       => $coupon->get_code(),
			'amount'     => $amount,
			'type'       => 'percent' === $type ? 'percent' : 'fixed',
			'expires_at' => gmdate( 'c', $expires ),
		);
	}

	/** Deletes generated coupons that expired more than a week ago. */
	public static function cleanup(): void {
		$ids = get_posts(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => 200,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					'relation' => 'AND',
					array(
						'key'     => self::META,
						'compare' => 'EXISTS',
					),
					array(
						'key'     => 'date_expires',
						'value'   => time() - WEEK_IN_SECONDS,
						'compare' => '<',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		foreach ( $ids as $id ) {
			wp_delete_post( $id, true );
		}
	}

	private static function unique_code( string $prefix ): string {
		do {
			$code = $prefix . '-' . strtoupper( wp_generate_password( 8, false, false ) );
		} while ( wc_get_coupon_id_by_code( $code ) );
		return $code;
	}
}
