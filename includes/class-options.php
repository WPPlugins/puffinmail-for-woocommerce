<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin settings. Each setting is its own `puffinmail_<key>` option (the WooCommerce settings API saves them
 * that way); the connection details returned by PuffinMail live together in `puffinmail_connection`.
 */
final class Options {
	const DEFAULTS = array(
		'api_key'                 => '',
		'optin_enabled'           => 'yes',
		'optin_label'             => 'Email me news and offers. You can unsubscribe at any time.',
		'optin_checked'           => 'no',
		'optin_account'           => 'yes',
		'cart_enabled'            => 'yes',
		'cart_capture_guests'     => 'yes',
		'cart_audience'           => 'subscribers',
		'cart_abandon_minutes'    => '60',
		'cart_second_reminder'    => 'yes',
		'cart_second_after_hours' => '24',
		'cart_coupon'             => 'yes',
		'cart_coupon_type'        => 'percent',
		'cart_coupon_amount'      => '10',
		'cart_coupon_days'        => '7',
		'birthday_enabled'        => 'no',
		'birthday_audience'       => 'subscribers',
		'birthday_coupon_type'    => 'percent',
		'birthday_coupon_amount'  => '15',
		'birthday_coupon_days'    => '14',
		'storefront_enabled'      => 'yes',
		'debug'                   => 'no',
	);

	public static function get( string $key ): string {
		$default = self::DEFAULTS[ $key ] ?? '';
		return (string) get_option( 'puffinmail_' . $key, $default );
	}

	public static function yes( string $key ): bool {
		return 'yes' === self::get( $key );
	}

	public static function int( string $key ): int {
		return max( 0, (int) self::get( $key ) );
	}

	public static function api_key(): string {
		return trim( self::get( 'api_key' ) );
	}

	/**
	 * Connection details from PuffinMail (`GET /api/v1/store`): store id/name, organisation name, newsletter list
	 * name and the secret PuffinMail signs webhooks with.
	 *
	 * @return array{store_id?:string,store_name?:string,organization?:string,list_name?:string,webhook_secret?:string,site_key?:string,script_url?:string,connected_at?:int}
	 */
	public static function connection(): array {
		$value = get_option( 'puffinmail_connection', array() );
		return is_array( $value ) ? $value : array();
	}

	public static function connected(): bool {
		$c = self::connection();
		return '' !== self::api_key() && ! empty( $c['store_id'] );
	}

	public static function set_connection( array $connection ): void {
		update_option( 'puffinmail_connection', $connection, false );
	}

	public static function clear_connection(): void {
		delete_option( 'puffinmail_connection' );
	}
}
