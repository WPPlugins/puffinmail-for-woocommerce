<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/**
 * Receives subscription changes from PuffinMail (e.g. someone unsubscribed from an email) at
 * POST /wp-json/puffinmail/v1/webhook, so My Account and checkout show the right newsletter status.
 *
 * Signed like `PuffinMail-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256 of "<t>.<raw body>">` with the
 * webhook secret PuffinMail handed over when the store connected.
 */
final class Webhooks {
	const TOLERANCE = 300;

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
	}

	public static function register(): void {
		register_rest_route(
			'puffinmail/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => array( __CLASS__, 'verify' ),
			)
		);
	}

	public static function url(): string {
		return rest_url( 'puffinmail/v1/webhook' );
	}

	/** @return bool|\WP_Error */
	public static function verify( \WP_REST_Request $request ) {
		$secret = (string) ( Options::connection()['webhook_secret'] ?? '' );
		if ( '' === $secret ) {
			return new \WP_Error( 'puffinmail_not_connected', 'Not connected', array( 'status' => 503 ) );
		}
		return self::valid_signature( (string) $request->get_header( 'puffinmail_signature' ), $request->get_body(), $secret, time() )
			? true
			: new \WP_Error( 'puffinmail_bad_signature', 'Invalid signature', array( 'status' => 401 ) );
	}

	public static function valid_signature( string $header, string $body, string $secret, int $now ): bool {
		$parts = array();
		foreach ( explode( ',', $header ) as $part ) {
			$pair = explode( '=', trim( $part ), 2 );
			if ( 2 === count( $pair ) ) {
				$parts[ $pair[0] ] = $pair[1];
			}
		}
		if ( empty( $parts['t'] ) || empty( $parts['v1'] ) || ! ctype_digit( $parts['t'] ) ) {
			return false;
		}
		if ( abs( $now - (int) $parts['t'] ) > self::TOLERANCE ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $parts['t'] . '.' . $body, $secret );
		return hash_equals( $expected, $parts['v1'] );
	}

	public static function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$payload = json_decode( $request->get_body(), true );
		$type    = (string) ( $payload['type'] ?? '' );
		$email   = sanitize_email( (string) ( $payload['data']['email'] ?? '' ) );
		$status  = array(
			'contact.unsubscribed' => 'unsubscribed',
			'contact.subscribed'   => 'subscribed',
			'contact.pending'      => 'pending',
		)[ $type ] ?? null;

		if ( $status && $email ) {
			$user = get_user_by( 'email', $email );
			if ( $user ) {
				Customers::set_status( (int) $user->ID, $status );
			}
			do_action( 'puffinmail_subscription_changed', $email, $status, $payload );
		}
		return new \WP_REST_Response( array( 'ok' => true ), 200 );
	}
}
