<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/** Builds Store API payloads (portal/docs/store-api.md) from WooCommerce objects. */
final class Mapper {
	/** Contact details from a registered customer. */
	public static function contact_from_customer( \WC_Customer $customer ): array {
		$email = $customer->get_email() ? $customer->get_email() : $customer->get_billing_email();
		return array(
			'email'          => $email,
			'external_id'    => (string) $customer->get_id(),
			'first_name'     => $customer->get_first_name() ? $customer->get_first_name() : $customer->get_billing_first_name(),
			'last_name'      => $customer->get_last_name() ? $customer->get_last_name() : $customer->get_billing_last_name(),
			'phone'          => $customer->get_billing_phone(),
			'address_line_1' => $customer->get_billing_address_1(),
			'address_line_2' => $customer->get_billing_address_2(),
			'city'           => $customer->get_billing_city(),
			'state'          => $customer->get_billing_state(),
			'postcode'       => $customer->get_billing_postcode(),
			'country'        => $customer->get_billing_country(),
			'language'       => self::language( get_user_locale( $customer->get_id() ) ),
			'birthday'       => Birthdays::get( $customer->get_id() ),
			'stats'          => self::stats_for( $customer->get_id(), $email ),
		);
	}

	/** Contact details from an order (guests, or the latest billing details of a customer). */
	public static function contact_from_order( \WC_Order $order ): array {
		$user_id = $order->get_customer_id();
		$email   = $order->get_billing_email();
		return array(
			'email'          => $email,
			'external_id'    => $user_id ? (string) $user_id : null,
			'first_name'     => $order->get_billing_first_name(),
			'last_name'      => $order->get_billing_last_name(),
			'phone'          => $order->get_billing_phone(),
			'address_line_1' => $order->get_billing_address_1(),
			'address_line_2' => $order->get_billing_address_2(),
			'city'           => $order->get_billing_city(),
			'state'          => $order->get_billing_state(),
			'postcode'       => $order->get_billing_postcode(),
			'country'        => $order->get_billing_country(),
			'stats'          => self::stats_for( $user_id, $email ),
		);
	}

	/**
	 * Order totals for a customer: by account when registered, otherwise by billing email (guest orders).
	 *
	 * @return array{orders_count:int,total_spent:float,first_order_at:?string,last_order_at:?string}
	 */
	public static function stats_for( int $user_id, string $email ): array {
		$args = array(
			'status' => wc_get_is_paid_statuses(),
			'type'   => 'shop_order',
			'limit'  => -1,
			'return' => 'objects',
		);
		if ( $user_id ) {
			$args['customer_id'] = $user_id;
		} else {
			$args['billing_email'] = $email;
			$args['customer_id']   = 0;
		}
		$orders = wc_get_orders( $args );

		$count = 0;
		$spent = 0.0;
		$first = null;
		$last  = null;
		foreach ( $orders as $order ) {
			++$count;
			$spent += (float) $order->get_total() - (float) $order->get_total_refunded();
			$date   = $order->get_date_created();
			if ( $date ) {
				$ts    = $date->getTimestamp();
				$first = null === $first ? $ts : min( $first, $ts );
				$last  = null === $last ? $ts : max( $last, $ts );
			}
		}
		return array(
			'orders_count'   => $count,
			'total_spent'    => round( $spent, 2 ),
			'first_order_at' => $first ? gmdate( 'c', $first ) : null,
			'last_order_at'  => $last ? gmdate( 'c', $last ) : null,
		);
	}

	/** `order.placed`: counts as a purchase (revenue) in PuffinMail. */
	public static function order_event( \WC_Order $order, string $type ): array {
		$created = $order->get_date_created();
		$paid    = $order->get_date_paid();
		$when    = 'order.placed' === $type && $paid ? $paid : ( $created ? $created : null );
		if ( 'order.completed' === $type && $order->get_date_completed() ) {
			$when = $order->get_date_completed();
		}
		if ( 'order.cancelled' === $type ) {
			$when = null; // Now.
		}

		$event = array(
			'type'        => $type,
			'id'          => 'order:' . $order->get_id(),
			'email'       => $order->get_billing_email(),
			'occurred_at' => $when ? gmdate( 'c', $when->getTimestamp() ) : gmdate( 'c' ),
			'currency'    => $order->get_currency(),
			'properties'  => self::order_properties( $order ),
		);
		if ( 'order.placed' === $type ) {
			$event['value'] = round( (float) $order->get_total(), 2 );
		}
		return $event;
	}

	/** `order.refunded`: a negative value, so PuffinMail's lifetime value stays right. */
	public static function refund_event( \WC_Order $order, \WC_Order_Refund $refund ): array {
		$date = $refund->get_date_created();
		return array(
			'type'        => 'order.refunded',
			'id'          => 'refund:' . $refund->get_id(),
			'email'       => $order->get_billing_email(),
			'occurred_at' => $date ? gmdate( 'c', $date->getTimestamp() ) : gmdate( 'c' ),
			'currency'    => $order->get_currency(),
			'value'       => -1 * round( abs( (float) $refund->get_amount() ), 2 ),
			'properties'  => array(
				'order_id'     => $order->get_id(),
				'order_number' => $order->get_order_number(),
				'reason'       => $refund->get_reason(),
				'full_refund'  => (float) $order->get_total_refunded() >= (float) $order->get_total(),
			),
		);
	}

	public static function order_properties( \WC_Order $order ): array {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$items[] = self::product_line(
				$item->get_product(),
				(int) $item->get_quantity(),
				(float) $order->get_item_subtotal( $item, true ),
				$item->get_name()
			);
		}
		return array(
			'order_id'        => $order->get_id(),
			'order_number'    => $order->get_order_number(),
			'status'          => $order->get_status(),
			'total'           => round( (float) $order->get_total(), 2 ),
			'subtotal'        => round( (float) $order->get_subtotal(), 2 ),
			'discount'        => round( (float) $order->get_discount_total(), 2 ),
			'shipping'        => round( (float) $order->get_shipping_total(), 2 ),
			'tax'             => round( (float) $order->get_total_tax(), 2 ),
			'coupons'         => array_values( $order->get_coupon_codes() ),
			'payment_method'  => $order->get_payment_method_title(),
			'shipping_method' => $order->get_shipping_method(),
			'customer_type'   => $order->get_customer_id() ? 'registered' : 'guest',
			'order_url'       => $order->get_customer_id() ? $order->get_view_order_url() : '',
			'items'           => $items,
			'item_count'      => array_sum( wp_list_pluck( $items, 'quantity' ) ),
		);
	}

	/** A product line for orders and carts: enough for an email to show the product. */
	public static function product_line( $product, int $quantity, float $price, string $fallback_name = '' ): array {
		$line = array(
			'product_id' => 0,
			'sku'        => '',
			'name'       => $fallback_name,
			'quantity'   => $quantity,
			'price'      => round( $price, 2 ),
			'url'        => '',
			'image_url'  => '',
		);
		if ( $product instanceof \WC_Product ) {
			$image_id = $product->get_image_id();
			if ( ! $image_id && $product->get_parent_id() ) {
				$parent   = wc_get_product( $product->get_parent_id() );
				$image_id = $parent ? $parent->get_image_id() : 0;
			}
			$line['product_id'] = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
			$line['variant_id'] = $product->get_parent_id() ? $product->get_id() : null;
			$line['sku']        = $product->get_sku();
			$line['name']       = $fallback_name ? $fallback_name : $product->get_name();
			$line['url']        = $product->get_permalink();
			$line['image_url']  = $image_id ? (string) wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' ) : '';
		}
		return $line;
	}

	/** A discount code (POST /api/v1/coupons). Switched off unless published. */
	public static function coupon( \WC_Coupon $coupon ): array {
		$type    = $coupon->get_discount_type();
		$amount  = round( (float) $coupon->get_amount(), 2 );
		$expires = $coupon->get_date_expires();
		$minimum = (float) $coupon->get_minimum_amount();
		$limit   = (int) $coupon->get_usage_limit();
		if ( ! in_array( $type, array( 'percent', 'fixed_cart', 'fixed_product' ), true ) ) {
			$type = 'other';
		}
		if ( $amount <= 0 && $coupon->get_free_shipping() ) {
			$type = 'free_shipping';
		}
		return array(
			'code'          => $coupon->get_code(),
			'id'            => (string) $coupon->get_id(),
			'description'   => mb_substr( (string) $coupon->get_description(), 0, 300 ),
			'type'          => $type,
			'amount'        => $amount,
			'free_shipping' => (bool) $coupon->get_free_shipping(),
			'minimum_spend' => $minimum > 0 ? round( $minimum, 2 ) : null,
			'expires_at'    => $expires ? gmdate( 'c', $expires->getTimestamp() ) : null,
			'usage_limit'   => $limit > 0 ? $limit : null,
			'usage_count'   => (int) $coupon->get_usage_count(),
			'active'        => 'publish' === get_post_status( $coupon->get_id() ),
		);
	}

	/** A catalogue product (POST /api/v1/products). Variable products use their current (lowest) price. */
	public static function product( \WC_Product $product ): array {
		$image_id = $product->get_image_id();
		$price    = (float) $product->get_price();
		$regular  = (float) $product->get_regular_price();
		if ( $product->is_type( 'variable' ) ) {
			$regular = (float) $product->get_variation_regular_price( 'min' );
		}
		return array(
			'id'            => (string) $product->get_id(),
			'name'          => $product->get_name(),
			'url'           => $product->get_permalink(),
			'image_url'     => $image_id ? (string) wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' ) : null,
			'price'         => round( $price, 2 ),
			'regular_price' => $regular > $price ? round( $regular, 2 ) : null,
			'currency'      => get_woocommerce_currency(),
			'sku'           => $product->get_sku(),
			'categories'    => self::category_names( $product->get_id() ),
			'in_stock'      => $product->is_in_stock(),
			'deleted'       => 'publish' !== $product->get_status() || 'hidden' === $product->get_catalog_visibility(),
		);
	}

	/** @return string[] Up to 20 product category names. */
	private static function category_names( int $product_id ): array {
		$terms = get_the_terms( $product_id, 'product_cat' );
		return is_array( $terms ) ? array_slice( array_values( wp_list_pluck( $terms, 'name' ) ), 0, 20 ) : array();
	}

	/** "en_AU" -> "en". */
	public static function language( string $locale ): string {
		return strtolower( substr( $locale, 0, 2 ) );
	}
}
