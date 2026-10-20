<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/**
 * Client for the PuffinMail Store API (`/api/v1`, see portal/docs/store-api.md). Authenticates with the store's API
 * key from the PuffinMail portal. The plugin never talks to the email engine directly.
 */
class Api_Client {
	/** @var string */
	private $api_key;

	/** @var string */
	private $base_url;

	public function __construct( string $api_key, string $base_url = PUFFINMAIL_API_URL ) {
		$this->api_key  = $api_key;
		$this->base_url = untrailingslashit( $base_url );
	}

	/** @return array|Api_Error */
	public function get_store() {
		return $this->request( 'GET', '/api/v1/store' );
	}

	/** @return array|Api_Error */
	public function update_store( array $details ) {
		return $this->request( 'PATCH', '/api/v1/store', $details );
	}

	/**
	 * Upserts up to 100 contacts.
	 *
	 * @return array|Api_Error `{results: [{email, ok, error?}]}`
	 */
	public function upsert_contacts( array $contacts ) {
		return $this->request( 'POST', '/api/v1/contacts', array( 'contacts' => array_values( $contacts ) ) );
	}

	/** @return array|Api_Error */
	public function unsubscribe( string $email ) {
		return $this->request( 'POST', '/api/v1/contacts/unsubscribe', array( 'email' => $email ) );
	}

	/** @return array|Api_Error */
	public function delete_contact( string $email ) {
		return $this->request( 'POST', '/api/v1/contacts/delete', array( 'email' => $email ) );
	}

	/**
	 * Records up to 50 events (orders, refunds, carts, birthdays).
	 *
	 * @return array|Api_Error `{count}`
	 */
	public function send_events( array $events ) {
		return $this->request( 'POST', '/api/v1/events', array( 'events' => array_values( $events ) ) );
	}

	/** @return array|Api_Error */
	public function upsert_products( array $products ) {
		return $this->request( 'POST', '/api/v1/products', array( 'products' => array_values( $products ) ) );
	}

	/** @return array|Api_Error */
	public function upsert_coupons( array $coupons ) {
		return $this->request( 'POST', '/api/v1/coupons', array( 'coupons' => array_values( $coupons ) ) );
	}

	/**
	 * @param string     $method HTTP method.
	 * @param string     $path   Path under the API base URL.
	 * @param array|null $body   JSON body.
	 * @return array|Api_Error Decoded JSON response.
	 */
	public function request( string $method, string $path, ?array $body = null ) {
		if ( '' === $this->api_key ) {
			return new Api_Error( 'not_connected', __( 'No PuffinMail API key is set.', 'puffinmail-for-woocommerce' ), 0 );
		}

		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->api_key,
				'Accept'        => 'application/json',
				'User-Agent'    => sprintf( 'PuffinMail-WooCommerce/%s WordPress/%s WooCommerce/%s', PUFFINMAIL_VERSION, get_bloginfo( 'version' ), defined( 'WC_VERSION' ) ? WC_VERSION : '?' ),
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $this->base_url . $path, $args );
		if ( is_wp_error( $response ) ) {
			return new Api_Error( 'http_error', $response->get_error_message(), 0 );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status >= 200 && $status < 300 ) {
			return is_array( $data ) ? $data : array();
		}

		$message = is_array( $data ) && isset( $data['error'] ) ? (string) $data['error'] : sprintf( 'HTTP %d', $status );
		$code    = is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : 'api_error';
		$retry   = (int) wp_remote_retrieve_header( $response, 'retry-after' );
		return new Api_Error( $code, $message, $status, $retry );
	}
}
