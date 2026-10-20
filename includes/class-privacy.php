<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress privacy tools (Tools > Erase/Export Personal Data): erasing a person also deletes their PuffinMail
 * contact and their stored carts; exporting includes their newsletter status and carts.
 */
final class Privacy {
	public static function init(): void {
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_action( 'admin_init', array( __CLASS__, 'policy_text' ) );
	}

	public static function register_eraser( array $erasers ): array {
		$erasers['puffinmail'] = array(
			'eraser_friendly_name' => __( 'PuffinMail', 'puffinmail-for-woocommerce' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	public static function register_exporter( array $exporters ): array {
		$exporters['puffinmail'] = array(
			'exporter_friendly_name' => __( 'PuffinMail', 'puffinmail-for-woocommerce' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	public static function erase( string $email, int $page = 1 ): array {
		global $wpdb;
		$removed = (int) $wpdb->delete( Install::carts_table(), array( 'email' => strtolower( $email ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$user    = get_user_by( 'email', $email );
		if ( $user ) {
			delete_user_meta( $user->ID, 'puffinmail_status' );
			delete_user_meta( $user->ID, Birthdays::META );
			delete_user_meta( $user->ID, Birthdays::DAY_META );
			delete_user_meta( $user->ID, Birthdays::SENT_META );
		}
		if ( Options::connected() ) {
			Queue::delete_contact( $email );
		}
		return array(
			'items_removed'  => $removed > 0 || $user || Options::connected(),
			'items_retained' => false,
			'messages'       => Options::connected() ? array( __( 'The contact will be deleted from PuffinMail.', 'puffinmail-for-woocommerce' ) ) : array(),
			'done'           => true,
		);
	}

	public static function export( string $email, int $page = 1 ): array {
		global $wpdb;
		$data = array();
		$user = get_user_by( 'email', $email );
		if ( $user ) {
			$data[] = array(
				'group_id'    => 'puffinmail',
				'group_label' => __( 'Newsletter', 'puffinmail-for-woocommerce' ),
				'item_id'     => 'puffinmail-' . $user->ID,
				'data'        => array(
					array(
						'name'  => __( 'Newsletter status', 'puffinmail-for-woocommerce' ),
						'value' => Customers::status( $user->ID ) ? Customers::status( $user->ID ) : __( 'not subscribed', 'puffinmail-for-woocommerce' ),
					),
					array(
						'name'  => __( 'Birthday', 'puffinmail-for-woocommerce' ),
						'value' => (string) Birthdays::get( $user->ID ),
					),
				),
			);
		}
		$table = Install::carts_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$carts = $wpdb->get_results( $wpdb->prepare( "SELECT id, contents, total, currency, status, updated_at FROM %i WHERE email = %s", $table, strtolower( $email ) ), ARRAY_A );
		foreach ( (array) $carts as $cart ) {
			$names  = wp_list_pluck( wp_list_pluck( (array) json_decode( $cart['contents'], true ), 'line' ), 'name' );
			$data[] = array(
				'group_id'    => 'puffinmail-carts',
				'group_label' => __( 'Saved carts', 'puffinmail-for-woocommerce' ),
				'item_id'     => 'puffinmail-cart-' . $cart['id'],
				'data'        => array(
					array(
						'name'  => __( 'Products', 'puffinmail-for-woocommerce' ),
						'value' => implode( ', ', $names ),
					),
					array(
						'name'  => __( 'Total', 'puffinmail-for-woocommerce' ),
						'value' => $cart['total'] . ' ' . $cart['currency'],
					),
					array(
						'name'  => __( 'Last updated', 'puffinmail-for-woocommerce' ),
						'value' => $cart['updated_at'] . ' UTC',
					),
				),
			);
		}
		return array(
			'data' => $data,
			'done' => true,
		);
	}

	public static function policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			'PuffinMail',
			wp_kses_post(
				wpautop(
					__( 'We use PuffinMail to send newsletters and order-related emails. When you place an order, create an account or subscribe, your name, email address, address and order history are shared with PuffinMail. If you start a checkout, we save your cart and email address so we can remind you about it. You can unsubscribe from marketing emails at any time using the link in each email. To understand which emails are useful, PuffinMail records the pages you visit on this website, using a first-party cookie (pm_vid) that lasts a year; if you arrived from one of our emails, those visits are linked to you.', 'puffinmail-for-woocommerce' )
				)
			)
		);
	}
}
