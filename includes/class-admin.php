<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/** WooCommerce > Settings > PuffinMail, admin actions and notices. */
final class Admin {
	/** The HTML action_link() produces, for wp_kses() where it's printed. */
	const LINK_HTML = array(
		'a' => array(
			'href'  => true,
			'class' => true,
			'style' => true,
		),
	);

	public static function init(): void {
		add_filter( 'woocommerce_get_settings_pages', array( __CLASS__, 'add_settings_page' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PUFFINMAIL_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_post_puffinmail_action', array( __CLASS__, 'handle_action' ) ); // GET links with a nonce.
		add_action( 'update_option_puffinmail_api_key', array( __CLASS__, 'api_key_changed' ), 10, 2 );
		add_action( 'add_option_puffinmail_api_key', array( __CLASS__, 'api_key_added' ), 10, 2 );
	}

	public static function add_settings_page( array $pages ): array {
		$pages[] = new Settings_Page();
		return $pages;
	}

	public static function settings_url( string $section = '' ): string {
		return admin_url( 'admin.php?page=wc-settings&tab=puffinmail' . ( $section ? '&section=' . $section : '' ) );
	}

	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::settings_url() ) . '">' . esc_html__( 'Settings', 'puffinmail-for-woocommerce' ) . '</a>' );
		return $links;
	}

	public static function api_key_added( $option, $value ): void {
		self::api_key_changed( '', $value );
	}

	/** Saving a new key connects (or disconnects, when cleared) straight away. */
	public static function api_key_changed( $old, $new ): void {
		if ( trim( (string) $old ) === trim( (string) $new ) && Options::connected() ) {
			return;
		}
		Options::clear_connection();
		delete_option( 'puffinmail_auth_error' );
		if ( '' === trim( (string) $new ) ) {
			return;
		}
		$error = self::connect( trim( (string) $new ) );
		if ( $error ) {
			\WC_Admin_Settings::add_error( sprintf( /* translators: %s: error */ __( 'Couldn’t connect to PuffinMail: %s', 'puffinmail-for-woocommerce' ), $error ) );
		} else {
			\WC_Admin_Settings::add_message( __( 'Connected to PuffinMail.', 'puffinmail-for-woocommerce' ) );
		}
	}

	/**
	 * Verifies the key, stores the connection details and tells PuffinMail about this store.
	 *
	 * @return string|null Error message, or null when connected.
	 */
	public static function connect( string $api_key ): ?string {
		$api   = new Api_Client( $api_key );
		$store = $api->get_store();
		if ( $store instanceof Api_Error ) {
			return $store->unauthorized() ? __( 'the API key wasn’t recognised. Copy it again from my.puffinmail.co.', 'puffinmail-for-woocommerce' ) : (string) $store;
		}
		$updated = $api->update_store(
			array(
				'name'              => get_bloginfo( 'name' ),
				'url'               => home_url( '/' ),
				'webhook_url'       => Webhooks::url(),
				'platform'          => 'woocommerce',
				'platform_version'  => defined( 'WC_VERSION' ) ? WC_VERSION : '',
				'wordpress_version' => get_bloginfo( 'version' ),
				'plugin_version'    => PUFFINMAIL_VERSION,
				'currency'          => get_woocommerce_currency(),
				'timezone'          => wp_timezone_string(),
			)
		);
		if ( $updated instanceof Api_Error ) {
			return (string) $updated;
		}
		$store = array_merge( $store, $updated );
		Options::set_connection(
			array(
				'store_id'       => (string) ( $store['store']['id'] ?? '' ),
				'store_name'     => (string) ( $store['store']['name'] ?? '' ),
				'organization'   => (string) ( $store['organization']['name'] ?? '' ),
				'list_name'      => (string) ( $store['newsletter']['list_name'] ?? '' ),
				'webhook_secret' => (string) ( $store['webhook_secret'] ?? '' ),
				'site_key'       => (string) ( $store['storefront']['site_key'] ?? '' ),
				'script_url'     => (string) ( $store['storefront']['script_url'] ?? '' ),
				'connected_at'   => time(),
			)
		);
		Products::start();
		return null;
	}

	public static function handle_action(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You can’t do that.', 'puffinmail-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'puffinmail_action' );
		$do = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';

		switch ( $do ) {
			case 'backfill':
				$months = isset( $_GET['months'] ) ? absint( $_GET['months'] ) : 24;
				Backfill::start( $months );
				break;
			case 'backfill_cancel':
				Backfill::cancel();
				break;
			case 'retry':
				Queue::retry_failed();
				break;
			case 'reconnect':
				$error = self::connect( Options::api_key() );
				if ( $error ) {
					set_transient( 'puffinmail_notice', $error, 60 );
				} else {
					delete_option( 'puffinmail_auth_error' );
					Queue::schedule_flush();
				}
				break;
			case 'disconnect':
				Options::clear_connection();
				update_option( 'puffinmail_api_key', '' );
				break;
			case 'dismiss_connect':
				update_user_meta( get_current_user_id(), 'puffinmail_connect_notice_dismissed', 1 );
				wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'plugins.php' ) );
				exit;
		}
		wp_safe_redirect( self::settings_url() );
		exit;
	}

	public static function notices(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$notice = get_transient( 'puffinmail_notice' );
		if ( $notice ) {
			delete_transient( 'puffinmail_notice' );
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( sprintf( /* translators: %s: error */ __( 'PuffinMail: %s', 'puffinmail-for-woocommerce' ), $notice ) ) . '</p></div>';
		}
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}
		// Only on the Dashboard, the Plugins screen and WooCommerce's own screens (the settings tab is one of them).
		if ( get_option( 'puffinmail_auth_error' ) && in_array( $screen->id, array_merge( array( 'dashboard', 'plugins' ), wc_get_screen_ids() ), true ) ) {
			printf(
				'<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'PuffinMail stopped syncing: the store’s API key was rejected. Nothing is lost; syncing resumes once you reconnect.', 'puffinmail-for-woocommerce' ),
				esc_url( self::settings_url() ),
				esc_html__( 'Reconnect', 'puffinmail-for-woocommerce' )
			);
			return;
		}
		// Until the store is connected, on the Plugins screen only, until dismissed.
		if ( ! Options::connected() && 'plugins' === $screen->id && ! get_user_meta( get_current_user_id(), 'puffinmail_connect_notice_dismissed', true ) ) {
			printf(
				'<div class="notice notice-info"><p>%s <a href="%s">%s</a> · %s</p></div>',
				esc_html__( 'PuffinMail is installed. Connect your store to start syncing customers and orders.', 'puffinmail-for-woocommerce' ),
				esc_url( self::settings_url() ),
				esc_html__( 'Connect now', 'puffinmail-for-woocommerce' ),
				wp_kses( self::action_link( 'dismiss_connect', __( 'Dismiss', 'puffinmail-for-woocommerce' ), '' ), self::LINK_HTML )
			);
		}
	}

	/**
	 * A nonce-protected link to one of the actions above (links, because the settings page is already a form).
	 *
	 * @param array $args Extra query args.
	 */
	public static function action_link( string $do, string $label, string $class = 'button', array $args = array() ): string {
		$url = wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'puffinmail_action', 'do' => $do ), $args ), admin_url( 'admin-post.php' ) ), 'puffinmail_action' );
		return sprintf( '<a href="%s" class="%s" style="margin:0 6px 6px 0">%s</a>', esc_url( $url ), esc_attr( $class ), esc_html( $label ) );
	}
}
