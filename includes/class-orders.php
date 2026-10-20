<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/**
 * Sends order lifecycle events. `order.placed` carries the order total as purchase revenue; cancelling a paid
 * order withdraws that revenue again, and refunds are sent as negative values.
 */
final class Orders {
	const SYNC_HOOK   = 'puffinmail_sync_order';
	const REFUND_HOOK = 'puffinmail_sync_refund';
	const PLACED_META = '_puffinmail_placed_sent';

	public static function init(): void {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'schedule' ), 10, 1 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'schedule_refund' ), 10, 2 );
		add_action( 'woocommerce_refund_deleted', array( __CLASS__, 'refund_deleted' ), 10, 2 );
		add_action( self::SYNC_HOOK, array( __CLASS__, 'sync' ) );
		add_action( self::REFUND_HOOK, array( __CLASS__, 'sync_refund' ), 10, 2 );
	}

	public static function schedule( $order_id ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::SYNC_HOOK, array( (int) $order_id ), Queue::GROUP, true );
		}
	}

	public static function schedule_refund( $order_id, $refund_id ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::REFUND_HOOK, array( (int) $order_id, (int) $refund_id ), Queue::GROUP, true );
		}
	}

	/**
	 * Queues the events an order's current status calls for, plus a contact update (stats change with orders).
	 *
	 * @param int  $order_id Order id.
	 * @param bool $backfill Historical sync: only the purchase and refunds, flagged as imported.
	 */
	public static function sync( $order_id, bool $backfill = false ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || $order instanceof \WC_Order_Refund || ! $order->get_billing_email() ) {
			return;
		}

		$status = $order->get_status();
		$paid   = in_array( $status, wc_get_is_paid_statuses(), true );
		$placed = 'yes' === $order->get_meta( self::PLACED_META );

		if ( $backfill ) {
			// History only feeds revenue and segments; lifecycle events (completed, cancelled) would set off
			// automations for old orders.
			if ( $paid && ! $placed ) {
				$event             = Mapper::order_event( $order, 'order.placed' );
				$event['backfill'] = true;
				Queue::event( $event );
				foreach ( $order->get_refunds() as $refund ) {
					$event             = Mapper::refund_event( $order, $refund );
					$event['backfill'] = true;
					Queue::event( $event );
				}
				// Re-sending an event re-runs its automations, so later status changes must not send it again.
				$order->update_meta_data( self::PLACED_META, 'yes' );
				$order->save_meta_data();
			}
			Queue::contact( Mapper::contact_from_order( $order ) );
			return;
		}

		if ( $paid && ! $placed ) {
			Queue::event( Mapper::order_event( $order, 'order.placed' ) );
			$order->update_meta_data( self::PLACED_META, 'yes' );
			$order->save_meta_data();
			$placed = true;
		}
		if ( 'completed' === $status ) {
			Queue::event( Mapper::order_event( $order, 'order.completed' ) );
		}
		if ( in_array( $status, array( 'cancelled', 'failed' ), true ) && $placed ) {
			// Withdraw the purchase (deleting the event removes its revenue), then record the cancellation.
			$withdraw            = Mapper::order_event( $order, 'order.placed' );
			$withdraw['deleted'] = true;
			Queue::event( $withdraw );
			Queue::event( Mapper::order_event( $order, 'order.cancelled' ) );
			$order->delete_meta_data( self::PLACED_META );
			$order->save_meta_data();
		}

		Queue::contact( Mapper::contact_from_order( $order ) );
	}

	public static function sync_refund( $order_id, $refund_id ): void {
		$order  = wc_get_order( (int) $order_id );
		$refund = wc_get_order( (int) $refund_id );
		if ( $order instanceof \WC_Order && $refund instanceof \WC_Order_Refund && $order->get_billing_email() ) {
			Queue::event( Mapper::refund_event( $order, $refund ) );
			Queue::contact( Mapper::contact_from_order( $order ) );
		}
	}

	public static function refund_deleted( $refund_id, $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || ! $order->get_billing_email() ) {
			return;
		}
		Queue::event(
			array(
				'type'        => 'order.refunded',
				'id'          => 'refund:' . (int) $refund_id,
				'email'       => $order->get_billing_email(),
				'occurred_at' => gmdate( 'c' ),
				'deleted'     => true,
			)
		);
		self::schedule( $order_id );
	}
}
