<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/**
 * One-off historical sync started from the settings page: every registered customer, then paid orders from the
 * chosen period (purchases and refunds only, see Orders::sync). Runs page by page in Action Scheduler.
 */
final class Backfill {
	const HOOK          = 'puffinmail_backfill_step';
	const OPTION        = 'puffinmail_backfill';
	const CUSTOMER_PAGE = 100;
	const ORDER_PAGE    = 50;

	public static function init(): void {
		add_action( self::HOOK, array( __CLASS__, 'step' ) );
	}

	/** @return array{status:string,phase?:string,cursor?:int,customers?:int,orders?:int,since?:int,started_at?:int,finished_at?:int} */
	public static function state(): array {
		$state = get_option( self::OPTION, array() );
		return is_array( $state ) && isset( $state['status'] ) ? $state : array( 'status' => 'idle' );
	}

	public static function start( int $months ): void {
		update_option(
			self::OPTION,
			array(
				'status'     => 'running',
				'phase'      => 'customers',
				'cursor'     => 0,
				'customers'  => 0,
				'orders'     => 0,
				'since'      => $months > 0 ? strtotime( "-{$months} months" ) : 0,
				'started_at' => time(),
			),
			false
		);
		as_unschedule_all_actions( self::HOOK, array(), Queue::GROUP );
		as_enqueue_async_action( self::HOOK, array(), Queue::GROUP );
	}

	public static function cancel(): void {
		as_unschedule_all_actions( self::HOOK, array(), Queue::GROUP );
		$state           = self::state();
		$state['status'] = 'cancelled';
		update_option( self::OPTION, $state, false );
	}

	public static function step(): void {
		$state = self::state();
		if ( 'running' !== $state['status'] ) {
			return;
		}
		if ( 'customers' === $state['phase'] ) {
			$state = self::customers( $state );
		} else {
			$state = self::orders( $state );
		}
		update_option( self::OPTION, $state, false );
		if ( 'running' === $state['status'] ) {
			as_enqueue_async_action( self::HOOK, array(), Queue::GROUP );
		}
	}

	/** Offset paging ordered by ID is stable here: customers and orders created meanwhile land at the end. */
	private static function customers( array $state ): array {
		$ids = get_users(
			array(
				'role__in' => (array) apply_filters( 'puffinmail_customer_roles', array( 'customer', 'subscriber' ) ),
				'fields'   => 'ID',
				'orderby'  => 'ID',
				'order'    => 'ASC',
				'number'   => self::CUSTOMER_PAGE,
				'offset'   => (int) $state['cursor'],
			)
		);
		foreach ( $ids as $id ) {
			Customers::sync( (int) $id );
		}
		$state['customers'] += count( $ids );
		$state['cursor']    += count( $ids );
		if ( count( $ids ) < self::CUSTOMER_PAGE ) {
			$state['phase']  = 'orders';
			$state['cursor'] = 0;
		}
		return $state;
	}

	private static function orders( array $state ): array {
		$args = array(
			'type'    => 'shop_order',
			'status'  => wc_get_is_paid_statuses(),
			'orderby' => 'ID',
			'order'   => 'ASC',
			'limit'   => self::ORDER_PAGE,
			'offset'  => (int) $state['cursor'],
			'return'  => 'ids',
		);
		if ( ! empty( $state['since'] ) ) {
			$args['date_created'] = '>' . (int) $state['since'];
		}
		$ids = wc_get_orders( $args );
		foreach ( $ids as $id ) {
			Orders::sync( (int) $id, true );
		}
		$state['orders'] += count( $ids );
		$state['cursor'] += count( $ids );
		if ( count( $ids ) < self::ORDER_PAGE ) {
			$state['status']      = 'done';
			$state['finished_at'] = time();
		}
		return $state;
	}
}
