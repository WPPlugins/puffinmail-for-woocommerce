<?php
/**
 * Plugin Name:          PuffinMail for WooCommerce
 * Description:          Syncs your WooCommerce customers, orders and carts to PuffinMail for newsletters, abandoned-cart emails and automations.
 * Version:              0.3.0
 * Author:               PuffinMail
 * Author URI:           https://puffinmail.co
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          puffinmail-for-woocommerce
 * Domain Path:          /languages
 * Requires at least:    6.3
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.0
 * WC tested up to:      11.2
 */

defined( 'ABSPATH' ) || exit;

define( 'PUFFINMAIL_VERSION', '0.3.0' );
define( 'PUFFINMAIL_FILE', __FILE__ );
define( 'PUFFINMAIL_DIR', plugin_dir_path( __FILE__ ) );
define( 'PUFFINMAIL_URL', plugin_dir_url( __FILE__ ) );

// Overridable in wp-config.php for local development against a dev portal.
if ( ! defined( 'PUFFINMAIL_API_URL' ) ) {
	define( 'PUFFINMAIL_API_URL', 'https://my.puffinmail.co' );
}

spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'PuffinMail\\' ) ) {
			return;
		}
		// PuffinMail\Foo_Bar -> includes/class-foo-bar.php
		$name = strtolower( str_replace( '_', '-', substr( $class, strlen( 'PuffinMail\\' ) ) ) );
		$file = PUFFINMAIL_DIR . 'includes/class-' . $name . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

// HPOS (custom order tables) and cart/checkout blocks compatibility.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

register_activation_hook( __FILE__, array( 'PuffinMail\\Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'PuffinMail\\Install', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'PuffinMail for WooCommerce needs WooCommerce to be installed and active.', 'puffinmail-for-woocommerce' ) . '</p></div>';
				}
			);
			return;
		}
		PuffinMail\Plugin::instance()->boot();
	}
);
