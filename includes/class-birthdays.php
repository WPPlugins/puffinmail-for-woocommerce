<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/**
 * Optional birthday field in My Account > Account details, and a daily job that sends `customer.birthday` with a
 * single-use coupon on the customer's birthday.
 */
final class Birthdays {
	const META      = 'puffinmail_birthday';    // YYYY-MM-DD.
	const DAY_META  = 'puffinmail_birthday_md'; // MM-DD, for the daily lookup.
	const SENT_META = 'puffinmail_birthday_sent';
	const HOOK      = 'puffinmail_birthdays';

	public static function init(): void {
		add_action( 'woocommerce_edit_account_form', array( __CLASS__, 'render_field' ), 5 );
		add_action( 'woocommerce_save_account_details', array( __CLASS__, 'save_field' ) );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/** Birthday as YYYY-MM-DD, or null. Used by the contact sync whether or not the feature is on. */
	public static function get( int $user_id ): ?string {
		$value = $user_id ? (string) get_user_meta( $user_id, self::META, true ) : '';
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : null;
	}

	/** Daily at 9am store time. */
	public static function schedule(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || as_has_scheduled_action( self::HOOK ) ) {
			return;
		}
		$next = new \DateTime( 'today 09:00', wp_timezone() );
		if ( $next->getTimestamp() <= time() ) {
			$next->modify( '+1 day' );
		}
		as_schedule_recurring_action( $next->getTimestamp(), DAY_IN_SECONDS, self::HOOK, array(), Queue::GROUP );
	}

	public static function render_field(): void {
		woocommerce_form_field(
			self::META,
			array(
				'type'        => 'date',
				'label'       => esc_html__( 'Birthday', 'puffinmail-for-woocommerce' ),
				'description' => esc_html__( 'Optional. We’ll send you a treat on your birthday.', 'puffinmail-for-woocommerce' ),
				'class'       => array( 'form-row-wide' ),
			),
			(string) get_user_meta( get_current_user_id(), self::META, true )
		);
	}

	public static function save_field( $user_id ): void {
		// Nonce verified by WooCommerce's account details handler.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$value = isset( $_POST[ self::META ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META ] ) ) : '';
		if ( '' === $value ) {
			delete_user_meta( $user_id, self::META );
			delete_user_meta( $user_id, self::DAY_META );
			return;
		}
		$date = \DateTime::createFromFormat( '!Y-m-d', $value );
		if ( ! $date || $date->format( 'Y-m-d' ) !== $value || $date > new \DateTime() ) {
			wc_add_notice( __( 'Please enter a valid birthday.', 'puffinmail-for-woocommerce' ), 'error' );
			return;
		}
		update_user_meta( $user_id, self::META, $value );
		update_user_meta( $user_id, self::DAY_META, $date->format( 'm-d' ) );
		Customers::schedule( $user_id );
	}

	public static function run(): void {
		$today = new \DateTime( 'now', wp_timezone() );
		$days  = array( $today->format( 'm-d' ) );
		// Leap-day birthdays are celebrated on 28 February in other years.
		if ( '02-28' === $days[0] && ! $today->format( 'L' ) ) {
			$days[] = '02-29';
		}
		$year  = $today->format( 'Y' );
		$users = get_users(
			array(
				'fields'     => array( 'ID', 'user_email' ),
				'number'     => 500,
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array(
						'key'     => self::DAY_META,
						'value'   => $days,
						'compare' => 'IN',
					),
				),
			)
		);
		foreach ( $users as $user ) {
			if ( get_user_meta( $user->ID, self::SENT_META, true ) === $year || ! Customers::is_customer( (int) $user->ID ) ) {
				continue;
			}
			$coupon = Coupons::create( $user->user_email, Options::get( 'birthday_coupon_type' ), (float) Options::get( 'birthday_coupon_amount' ), Options::int( 'birthday_coupon_days' ), 'birthday' );
			Queue::event(
				array(
					'type'        => 'customer.birthday',
					'id'          => 'birthday:' . $user->ID . ':' . $year,
					'email'       => $user->user_email,
					'occurred_at' => gmdate( 'c' ),
					'notify'      => 'all' === Options::get( 'birthday_audience' ) ? 'always' : 'subscribed',
					'properties'  => array(
						'first_name' => (string) get_user_meta( $user->ID, 'first_name', true ),
						'coupon'     => $coupon,
						'shop_url'   => wc_get_page_permalink( 'shop' ),
					),
				)
			);
			update_user_meta( $user->ID, self::SENT_META, $year );
		}
	}
}
