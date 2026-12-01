<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/**
 * The store's discount codes (Store API `POST /coupons`), so PuffinMail's forms and emails can offer them and warn
 * about codes that don't exist, have expired or are used up. Changes are queued as they happen; every coupon is sent
 * once after connecting (paged, in the background). Codes made for one customer (the plugin's own cart and birthday
 * coupons, and any single-use code locked to an email address) are never sent.
 */
final class Coupon_Sync {
	const HOOK      = 'puffinmail_coupon_sync';
	const OPTION    = 'puffinmail_coupon_sync';
	const PAGE_SIZE = 100;

	public static function init(): void {
		add_action( 'woocommerce_new_coupon', array( __CLASS__, 'changed' ) );
		add_action( 'woocommerce_update_coupon', array( __CLASS__, 'changed' ) );
		add_action( 'wp_trash_post', array( __CLASS__, 'removed' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'removed' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'changed' ) );
		add_action( self::HOOK, array( __CLASS__, 'step' ) );

		// The first sync starts once Action Scheduler is ready: the plugin boots on plugins_loaded, and jobs queued
		// before then are dropped.
		add_action( 'action_scheduler_init', array( __CLASS__, 'maybe_start' ) );
	}

	/** Codes made for one customer stay out of PuffinMail. */
	public static function personal( \WC_Coupon $coupon ): bool {
		if ( $coupon->get_meta( Coupons::META ) ) {
			return true;
		}
		return 1 === (int) $coupon->get_usage_limit() && array() !== (array) $coupon->get_email_restrictions();
	}

	/** Queues the coupon (as switched off if it isn't published). */
	public static function changed( $coupon_id ): void {
		if ( 'shop_coupon' !== get_post_type( (int) $coupon_id ) ) {
			return;
		}
		$coupon = new \WC_Coupon( (int) $coupon_id );
		if ( ! $coupon->get_id() || '' === $coupon->get_code() || self::personal( $coupon ) ) {
			return;
		}
		Queue::coupon( Mapper::coupon( $coupon ) );
	}

	public static function removed( $post_id ): void {
		if ( 'shop_coupon' !== get_post_type( (int) $post_id ) ) {
			return;
		}
		$coupon = new \WC_Coupon( (int) $post_id );
		if ( ! $coupon->get_id() || '' === $coupon->get_code() || self::personal( $coupon ) ) {
			return;
		}
		$payload            = Mapper::coupon( $coupon );
		$payload['deleted'] = true;
		Queue::coupon( $payload );
	}

	/**
	 * Stores connected before coupon sync existed send their coupons once. A sync marked as running without a job (0.3.0 and
	 * earlier queued it too early) carries on where it stopped.
	 */
	public static function maybe_start(): void {
		$state = self::state();
		if ( empty( $state['status'] ) ) {
			self::start();
		} elseif ( 'running' === $state['status'] && ! as_has_scheduled_action( self::HOOK, array(), Queue::GROUP ) ) {
			as_enqueue_async_action( self::HOOK, array(), Queue::GROUP );
		}
	}

	/** Starts (or restarts) sending every coupon. */
	public static function start(): void {
		update_option(
			self::OPTION,
			array(
				'status'     => 'running',
				'cursor'     => 0,
				'coupons'    => 0,
				'started_at' => time(),
			),
			false
		);
		as_unschedule_all_actions( self::HOOK, array(), Queue::GROUP );
		as_enqueue_async_action( self::HOOK, array(), Queue::GROUP );
	}

	/** @return array{status?:string,cursor?:int,coupons?:int,started_at?:int,finished_at?:int} */
	public static function state(): array {
		$state = get_option( self::OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	public static function step(): void {
		$state = self::state();
		if ( 'running' !== ( $state['status'] ?? '' ) ) {
			return;
		}
		$ids = get_posts(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'posts_per_page' => self::PAGE_SIZE,
				'offset'         => (int) $state['cursor'],
				'fields'         => 'ids',
			)
		);
		foreach ( $ids as $id ) {
			self::changed( (int) $id );
		}
		$state['coupons'] += count( $ids );
		$state['cursor']  += count( $ids );
		if ( count( $ids ) < self::PAGE_SIZE ) {
			$state['status']      = 'done';
			$state['finished_at'] = time();
		}
		update_option( self::OPTION, $state, false );
		if ( 'running' === $state['status'] ) {
			as_enqueue_async_action( self::HOOK, array(), Queue::GROUP );
		}
	}
}
