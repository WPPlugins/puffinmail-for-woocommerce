<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/**
 * Outbox for PuffinMail API calls. Shop code enqueues contacts and events (a quick DB write); an Action Scheduler
 * job sends them in batches, retries failures with backoff and keeps permanently failed items for the admin page.
 */
final class Queue {
	const GROUP          = 'puffinmail';
	const FLUSH_HOOK     = 'puffinmail_flush';
	const MAX_ATTEMPTS   = 8;
	const CONTACT_BATCH  = 100;
	const EVENT_BATCH    = 50;
	const PRODUCT_BATCH  = 100;
	const COUPON_BATCH   = 100;
	const TIME_BUDGET    = 20;

	public static function init(): void {
		add_action( self::FLUSH_HOOK, array( __CLASS__, 'flush' ) );
		add_action( 'init', array( __CLASS__, 'schedule_recurring' ) );
	}

	public static function schedule_recurring(): void {
		if ( Options::connected() && function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( 'puffinmail_flush_recurring' ) ) {
			as_schedule_recurring_action( time() + 300, 5 * MINUTE_IN_SECONDS, 'puffinmail_flush_recurring', array(), self::GROUP );
		}
		add_action( 'puffinmail_flush_recurring', array( __CLASS__, 'flush' ) );
	}

	/**
	 * Queues a contact upsert. Pending updates for the same email are merged, so the latest details win and an
	 * earlier subscribe isn't lost.
	 *
	 * @param array $contact See portal/docs/store-api.md (POST /api/v1/contacts).
	 */
	public static function contact( array $contact ): void {
		$email = self::email( $contact['email'] ?? '' );
		if ( '' === $email ) {
			return;
		}
		$contact['email'] = $email;
		if ( isset( $contact['subscription'] ) ) {
			// A newer opt-in overrides an unsubscribe that hasn't been sent yet.
			self::delete_pending( 'unsubscribe:' . $email );
		}
		self::put( 'contact', 'contact:' . $email, $contact, true );
	}

	/** Queues an event (order, refund, cart, birthday). Re-queuing the same type and id replaces it. */
	public static function event( array $event ): void {
		$event['email'] = self::email( $event['email'] ?? '' );
		if ( '' === $event['email'] || empty( $event['type'] ) || empty( $event['id'] ) ) {
			return;
		}
		self::put( 'event', 'event:' . $event['type'] . ':' . $event['id'], $event, false );
	}

	/** Queues a catalogue product. Re-queuing the same product replaces it. */
	public static function product( array $product ): void {
		if ( empty( $product['id'] ) ) {
			return;
		}
		self::put( 'product', 'product:' . $product['id'], $product, false );
	}

	/** Queues a discount code. Re-queuing the same code replaces it. */
	public static function coupon( array $coupon ): void {
		if ( empty( $coupon['code'] ) ) {
			return;
		}
		self::put( 'coupon', 'coupon:' . strtolower( (string) $coupon['code'] ), $coupon, false );
	}

	public static function unsubscribe( string $email ): void {
		$email = self::email( $email );
		if ( '' === $email ) {
			return;
		}
		self::strip_pending_subscription( $email );
		self::put( 'unsubscribe', 'unsubscribe:' . $email, array( 'email' => $email ), false );
	}

	/** Queues a contact deletion (privacy erasure) and drops anything still pending for that email. */
	public static function delete_contact( string $email ): void {
		global $wpdb;
		$email = self::email( $email );
		if ( '' === $email ) {
			return;
		}
		$table = Install::outbox_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, payload FROM %i WHERE status IN ('pending','failed') AND payload LIKE %s", $table, '%' . $wpdb->esc_like( wp_json_encode( $email ) ) . '%' ), ARRAY_A );
		foreach ( $rows as $row ) {
			$payload = json_decode( $row['payload'], true );
			if ( is_array( $payload ) && ( $payload['email'] ?? '' ) === $email ) {
				$wpdb->delete( $table, array( 'id' => (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			}
		}
		self::put( 'delete', 'delete:' . $email, array( 'email' => $email ), false );
	}

	/** Sends due items until the queue is empty or the time budget is used. */
	public static function flush(): void {
		if ( ! Options::connected() ) {
			return;
		}
		$started = time();
		$api     = Plugin::instance()->api;
		do {
			$sent  = self::flush_kind( 'contact', self::CONTACT_BATCH, array( $api, 'upsert_contacts' ), 'email' );
			$sent += self::flush_kind( 'event', self::EVENT_BATCH, array( $api, 'send_events' ), 'id' );
			$sent += self::flush_kind( 'product', self::PRODUCT_BATCH, array( $api, 'upsert_products' ), 'id' );
			$sent += self::flush_kind( 'coupon', self::COUPON_BATCH, array( $api, 'upsert_coupons' ), 'code' );
			$sent += self::flush_singles( 'unsubscribe', array( $api, 'unsubscribe' ) );
			$sent += self::flush_singles( 'delete', array( $api, 'delete_contact' ) );
		} while ( $sent > 0 && time() - $started < self::TIME_BUDGET && ! get_option( 'puffinmail_auth_error' ) );

		if ( self::due_count() > 0 ) {
			self::schedule_flush( 30 );
		}
	}

	/** @return array{pending:int,failed:int} */
	public static function stats(): array {
		global $wpdb;
		$table = Install::outbox_table();
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i GROUP BY status', $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$stats = array(
			'pending' => 0,
			'failed'  => 0,
		);
		foreach ( (array) $rows as $row ) {
			$stats[ $row['status'] ] = (int) $row['n'];
		}
		return $stats;
	}

	/** @return array<int,array{kind:string,dedupe_key:string,last_error:string,updated_at:string}> */
	public static function recent_failures( int $limit = 20 ): array {
		global $wpdb;
		$table = Install::outbox_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, kind, dedupe_key, last_error, updated_at FROM %i WHERE status = 'failed' ORDER BY updated_at DESC LIMIT %d", $table, $limit ), ARRAY_A );
	}

	public static function retry_failed(): void {
		global $wpdb;
		$table = Install::outbox_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'pending', attempts = 0, next_attempt_at = %s WHERE status = 'failed'", $table, self::now() ) );
		self::schedule_flush();
	}

	public static function schedule_flush( int $delay = 0 ): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || as_has_scheduled_action( self::FLUSH_HOOK, array(), self::GROUP ) ) {
			return;
		}
		if ( $delay > 0 ) {
			as_schedule_single_action( time() + $delay, self::FLUSH_HOOK, array(), self::GROUP );
		} else {
			as_enqueue_async_action( self::FLUSH_HOOK, array(), self::GROUP );
		}
	}

	// ---------------------------------------------------------------------------------------------------------

	/**
	 * Sends one batch of a kind. The API answers with a result per item (keyed by $id_field).
	 *
	 * @return int Number of items attempted.
	 */
	private static function flush_kind( string $kind, int $limit, callable $send, string $id_field ): int {
		$rows = self::due( $kind, $limit );
		if ( ! $rows ) {
			return 0;
		}
		$payloads = array();
		foreach ( $rows as $row ) {
			$payloads[] = json_decode( $row['payload'], true );
		}

		$response = call_user_func( $send, $payloads );
		if ( $response instanceof Api_Error ) {
			self::handle_error( $rows, $response );
			return $response->retryable() || $response->unauthorized() ? 0 : count( $rows );
		}
		self::clear_auth_error();

		// Match per-item results by id; anything without a result is treated as sent.
		$errors = array();
		foreach ( (array) ( $response['results'] ?? array() ) as $result ) {
			if ( empty( $result['ok'] ) && isset( $result[ $id_field ] ) ) {
				$errors[ (string) $result[ $id_field ] ] = (string) ( $result['error'] ?? 'Rejected' );
			}
			// A returning subscriber who had unsubscribed must confirm by email first ("pending").
			if ( 'contact' === $kind && ! empty( $result['subscription'] ) && ! empty( $result['email'] ) ) {
				$user = get_user_by( 'email', (string) $result['email'] );
				if ( $user ) {
					Customers::set_status( (int) $user->ID, 'pending' === $result['subscription'] ? 'pending' : 'subscribed' );
				}
			}
		}
		foreach ( $rows as $i => $row ) {
			$key = (string) ( $payloads[ $i ][ $id_field ] ?? '' );
			if ( isset( $errors[ $key ] ) ) {
				self::mark_failed( (int) $row['id'], $errors[ $key ] );
				Plugin::log( 'warning', sprintf( 'PuffinMail rejected %s %s: %s', $kind, $key, $errors[ $key ] ) );
			} else {
				self::remove( (int) $row['id'] );
			}
		}
		return count( $rows );
	}

	/** Sends items one call each (unsubscribe, delete). */
	private static function flush_singles( string $kind, callable $send ): int {
		$rows = self::due( $kind, 20 );
		foreach ( $rows as $row ) {
			$payload  = json_decode( $row['payload'], true );
			$response = call_user_func( $send, (string) ( $payload['email'] ?? '' ) );
			if ( $response instanceof Api_Error && 404 !== $response->status ) {
				self::handle_error( array( $row ), $response );
				if ( $response->retryable() || $response->unauthorized() ) {
					return 0;
				}
			} else {
				self::clear_auth_error();
				self::remove( (int) $row['id'] );
			}
		}
		return count( $rows );
	}

	private static function handle_error( array $rows, Api_Error $error ): void {
		global $wpdb;
		if ( $error->unauthorized() ) {
			// Key revoked: keep everything and stop until the store is reconnected.
			update_option( 'puffinmail_auth_error', (string) $error, false );
			Plugin::log( 'error', 'PuffinMail rejected the API key: ' . $error );
			return;
		}
		foreach ( $rows as $row ) {
			$attempts = (int) $row['attempts'] + 1;
			if ( ! $error->retryable() || $attempts >= self::MAX_ATTEMPTS ) {
				self::mark_failed( (int) $row['id'], (string) $error );
				continue;
			}
			$delay = max( $error->retry_after, min( 6 * HOUR_IN_SECONDS, 60 * ( 2 ** $attempts ) ) );
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
				Install::outbox_table(),
				array(
					'attempts'        => $attempts,
					'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + $delay ),
					'last_error'      => (string) $error,
					'updated_at'      => self::now(),
				),
				array( 'id' => (int) $row['id'] )
			);
		}
		Plugin::log( 'warning', 'PuffinMail API call failed: ' . $error );
	}

	private static function clear_auth_error(): void {
		if ( get_option( 'puffinmail_auth_error' ) ) {
			delete_option( 'puffinmail_auth_error' );
		}
	}

	private static function put( string $kind, string $dedupe_key, array $payload, bool $merge ): void {
		global $wpdb;
		$table = Install::outbox_table();
		$now   = self::now();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT id, payload, status FROM %i WHERE dedupe_key = %s", $table, $dedupe_key ), ARRAY_A );
		if ( $existing ) {
			if ( $merge && 'pending' === $existing['status'] ) {
				$old     = json_decode( $existing['payload'], true );
				$payload = array_merge( is_array( $old ) ? $old : array(), $payload );
			}
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
				$table,
				array(
					'payload'         => wp_json_encode( $payload ),
					'status'          => 'pending',
					'attempts'        => 0,
					'next_attempt_at' => $now,
					'last_error'      => null,
					'updated_at'      => $now,
				),
				array( 'id' => (int) $existing['id'] )
			);
		} else {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
				$table,
				array(
					'kind'            => $kind,
					'dedupe_key'      => $dedupe_key,
					'payload'         => wp_json_encode( $payload ),
					'status'          => 'pending',
					'attempts'        => 0,
					'next_attempt_at' => $now,
					'created_at'      => $now,
					'updated_at'      => $now,
				)
			);
		}
		self::schedule_flush();
	}

	private static function strip_pending_subscription( string $email ): void {
		global $wpdb;
		$table = Install::outbox_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, payload FROM %i WHERE dedupe_key = %s AND status = 'pending'", $table, 'contact:' . $email ), ARRAY_A );
		if ( $row ) {
			$payload = json_decode( $row['payload'], true );
			unset( $payload['subscription'] );
			$wpdb->update( $table, array( 'payload' => wp_json_encode( $payload ) ), array( 'id' => (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		}
	}

	private static function delete_pending( string $dedupe_key ): void {
		global $wpdb;
		$wpdb->delete( Install::outbox_table(), array( 'dedupe_key' => $dedupe_key, 'status' => 'pending' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
	}

	private static function due( string $kind, int $limit ): array {
		global $wpdb;
		$table = Install::outbox_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, payload, attempts FROM %i WHERE kind = %s AND status = 'pending' AND next_attempt_at <= %s ORDER BY id LIMIT %d", $table, $kind, self::now(), $limit ), ARRAY_A );
	}

	private static function due_count(): int {
		global $wpdb;
		$table = Install::outbox_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'pending' AND next_attempt_at <= %s", $table, self::now() ) );
	}

	private static function remove( int $id ): void {
		global $wpdb;
		$wpdb->delete( Install::outbox_table(), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
	}

	private static function mark_failed( int $id, string $error ): void {
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			Install::outbox_table(),
			array(
				'status'     => 'failed',
				'last_error' => $error,
				'updated_at' => self::now(),
			),
			array( 'id' => $id )
		);
	}

	private static function email( string $email ): string {
		$email = strtolower( trim( $email ) );
		return is_email( $email ) ? $email : '';
	}

	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}
}
