<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/**
 * The PuffinMail storefront script on every page: website visits (recognising customers who came from an email),
 * product views (browse abandonment) and signup forms. It also tells the script which product a page shows, and who
 * a signed-in customer is (their email with an HMAC made with the store's webhook secret, so it can't be forged).
 *
 * Signup forms made in PuffinMail go in a page with the shortcode [puffinmail_form id="..."].
 */
final class Storefront {
	public static function init(): void {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_refresh' ) );
		add_shortcode( 'puffinmail_form', array( __CLASS__, 'form_shortcode' ) );
	}

	/**
	 * The script URL from the connection, only if it's on PuffinMail's own host (the readme promises
	 * my.puffinmail.co/s.js, so nothing else is ever loaded).
	 */
	public static function script_url(): string {
		$url = (string) ( Options::connection()['script_url'] ?? '' );
		return self::trusted( $url ) ? $url : '';
	}

	private static function trusted( string $url ): bool {
		$api = wp_parse_url( PUFFINMAIL_API_URL );
		$own = wp_parse_url( $url );
		return isset( $api['host'], $api['scheme'], $own['host'], $own['scheme'] )
			&& strtolower( $own['host'] ) === strtolower( $api['host'] ) && $own['scheme'] === $api['scheme'];
	}

	/** Stores connected before the script existed get its URL once, in the admin (never during a shop page load). */
	public static function maybe_refresh(): void {
		$connection = Options::connection();
		if ( ! empty( $connection['script_url'] ) || get_transient( 'puffinmail_storefront_checked' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		set_transient( 'puffinmail_storefront_checked', 1, DAY_IN_SECONDS );
		$store = Plugin::instance()->api->get_store();
		if ( is_array( $store ) && ! empty( $store['storefront']['script_url'] ) && self::trusted( (string) $store['storefront']['script_url'] ) ) {
			$connection['site_key']   = (string) $store['storefront']['site_key'];
			$connection['script_url'] = (string) $store['storefront']['script_url'];
			Options::set_connection( $connection );
		}
	}

	/** The script (async, no version: PuffinMail serves it), with the page's hints in an inline script before it. */
	public static function enqueue(): void {
		$url = self::script_url();
		if ( '' === $url ) {
			return;
		}
		// With a consent plugin that supports the WP Consent API, only for visitors who allow statistics cookies.
		if ( function_exists( 'wp_has_consent' ) && ! wp_has_consent( 'statistics' ) ) {
			return;
		}
		$hints = array();
		if ( function_exists( 'is_product' ) && is_product() ) {
			$hints['product'] = array( 'id' => (string) get_queried_object_id() );
		}
		$user   = wp_get_current_user();
		$secret = (string) ( Options::connection()['webhook_secret'] ?? '' );
		if ( $user && $user->exists() && $user->user_email && '' !== $secret ) {
			$email             = strtolower( trim( $user->user_email ) );
			$hints['identity'] = array(
				'email' => $email,
				'sig'   => hash_hmac( 'sha256', $email, $secret ),
			);
		}
		// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- the script is versioned by PuffinMail.
		wp_enqueue_script( 'puffinmail-storefront', esc_url_raw( $url ), array(), null, array( 'strategy' => 'async' ) );
		if ( $hints ) {
			wp_add_inline_script( 'puffinmail-storefront', 'window.PuffinMail = ' . wp_json_encode( $hints, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		}
	}

	/** [puffinmail_form id="<form id from PuffinMail>"] */
	public static function form_shortcode( $atts ): string {
		$atts = shortcode_atts( array( 'id' => '' ), (array) $atts, 'puffinmail_form' );
		$id   = preg_replace( '/[^0-9a-f-]/i', '', (string) $atts['id'] );
		return $id ? sprintf( '<div data-puffinmail-form="%s"></div>', esc_attr( $id ) ) : '';
	}
}
