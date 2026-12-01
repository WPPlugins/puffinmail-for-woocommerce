<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/**
 * Catalogue sync (Store API `POST /products`), for product blocks and recommendations in emails. Changes are
 * queued as they happen; the whole catalogue is sent once after connecting (paged, in the background).
 */
final class Products {
	const HOOK      = 'puffinmail_product_sync';
	const OPTION    = 'puffinmail_product_sync';
	const PAGE_SIZE = 100;

	public static function init(): void {
		add_action( 'woocommerce_new_product', array( __CLASS__, 'changed' ) );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'changed' ) );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'changed' ) );
		add_action( 'wp_trash_post', array( __CLASS__, 'removed' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'removed' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'changed' ) );
		add_action( self::HOOK, array( __CLASS__, 'step' ) );

		// The first sync starts once Action Scheduler is ready: the plugin boots on plugins_loaded, and jobs queued
		// before then are dropped.
		add_action( 'action_scheduler_init', array( __CLASS__, 'maybe_start' ) );
	}

	/** Queues the product (or its removal, if it's no longer published). */
	public static function changed( $product_id ): void {
		$product = wc_get_product( (int) $product_id );
		if ( ! $product || $product->get_parent_id() ) {
			// Variations are covered by their parent product.
			if ( $product && $product->get_parent_id() ) {
				self::changed( $product->get_parent_id() );
			}
			return;
		}
		Queue::product( Mapper::product( $product ) );
	}

	public static function removed( $post_id ): void {
		if ( 'product' !== get_post_type( (int) $post_id ) ) {
			return;
		}
		$product = wc_get_product( (int) $post_id );
		if ( $product ) {
			$payload            = Mapper::product( $product );
			$payload['deleted'] = true;
			Queue::product( $payload );
		}
	}

	/**
	 * Stores connected before catalogue sync existed send their catalogue once. A sync marked as running without a job (0.3.0 and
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

	/** Starts (or restarts) sending the whole catalogue. */
	public static function start(): void {
		update_option(
			self::OPTION,
			array(
				'status'     => 'running',
				'cursor'     => 0,
				'products'   => 0,
				'started_at' => time(),
			),
			false
		);
		as_unschedule_all_actions( self::HOOK, array(), Queue::GROUP );
		as_enqueue_async_action( self::HOOK, array(), Queue::GROUP );
	}

	/** @return array{status?:string,cursor?:int,products?:int,started_at?:int,finished_at?:int} */
	public static function state(): array {
		$state = get_option( self::OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	public static function step(): void {
		$state = self::state();
		if ( 'running' !== ( $state['status'] ?? '' ) ) {
			return;
		}
		$ids = wc_get_products(
			array(
				'status'  => 'publish',
				'type'    => array_keys( wc_get_product_types() ),
				'orderby' => 'ID',
				'order'   => 'ASC',
				'limit'   => self::PAGE_SIZE,
				'offset'  => (int) $state['cursor'],
				'return'  => 'ids',
			)
		);
		foreach ( $ids as $id ) {
			self::changed( (int) $id );
		}
		$state['products'] += count( $ids );
		$state['cursor']   += count( $ids );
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
