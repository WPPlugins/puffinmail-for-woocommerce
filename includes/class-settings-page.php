<?php
namespace PuffinMail;

defined( 'ABSPATH' ) || exit;

/** The PuffinMail tab in WooCommerce > Settings. Loaded through `woocommerce_get_settings_pages` only. */
class Settings_Page extends \WC_Settings_Page {
	public function __construct() {
		$this->id    = 'puffinmail';
		$this->label = __( 'PuffinMail', 'puffinmail-for-woocommerce' );
		add_action( 'woocommerce_admin_field_puffinmail_status', array( $this, 'render_status' ) );
		parent::__construct();
	}

	protected function get_own_sections() {
		return array(
			''          => __( 'Connection', 'puffinmail-for-woocommerce' ),
			'newsletter' => __( 'Newsletter sign-up', 'puffinmail-for-woocommerce' ),
			'carts'     => __( 'Abandoned carts', 'puffinmail-for-woocommerce' ),
			'birthdays' => __( 'Birthdays', 'puffinmail-for-woocommerce' ),
			'advanced'  => __( 'Advanced', 'puffinmail-for-woocommerce' ),
		);
	}

	protected function get_settings_for_default_section() {
		return array(
			array(
				'title' => __( 'PuffinMail', 'puffinmail-for-woocommerce' ),
				'type'  => 'title',
				'desc'  => sprintf(
					/* translators: %s: portal link */
					__( 'Connect this store to PuffinMail. Create an API key under <strong>Stores</strong> at %s and paste it here.', 'puffinmail-for-woocommerce' ),
					'<a href="https://my.puffinmail.co/stores" target="_blank" rel="noopener">my.puffinmail.co</a>'
				),
				'id'    => 'puffinmail_connection_title',
			),
			array(
				'title'       => __( 'API key', 'puffinmail-for-woocommerce' ),
				'id'          => 'puffinmail_api_key',
				'type'        => 'password',
				'placeholder' => 'pm_sk_…',
				'autoload'    => true,
			),
			array( 'type' => 'puffinmail_status' ),
			array(
				'type' => 'sectionend',
				'id'   => 'puffinmail_connection_title',
			),
		);
	}

	protected function get_settings_for_newsletter_section() {
		return array(
			array(
				'title' => __( 'Newsletter sign-up', 'puffinmail-for-woocommerce' ),
				'type'  => 'title',
				'desc'  => __( 'Customers are only subscribed when they tick the box. Every customer is still synced as a contact, so order and cart emails work.', 'puffinmail-for-woocommerce' ),
				'id'    => 'puffinmail_newsletter',
			),
			array(
				'title'   => __( 'Checkout', 'puffinmail-for-woocommerce' ),
				'desc'    => __( 'Show a sign-up checkbox at checkout', 'puffinmail-for-woocommerce' ),
				'id'      => 'puffinmail_optin_enabled',
				'type'    => 'checkbox',
				'default' => Options::DEFAULTS['optin_enabled'],
			),
			array(
				'title'   => __( 'My Account', 'puffinmail-for-woocommerce' ),
				'desc'    => __( 'Show the checkbox on registration and let customers subscribe or unsubscribe under Account details', 'puffinmail-for-woocommerce' ),
				'id'      => 'puffinmail_optin_account',
				'type'    => 'checkbox',
				'default' => Options::DEFAULTS['optin_account'],
			),
			array(
				'title'    => __( 'Checkbox text', 'puffinmail-for-woocommerce' ),
				'desc_tip' => __( 'Saved with each sign-up as the consent wording.', 'puffinmail-for-woocommerce' ),
				'id'       => 'puffinmail_optin_label',
				'type'     => 'text',
				'css'      => 'min-width:420px',
				'default'  => Options::DEFAULTS['optin_label'],
			),
			array(
				'title'   => __( 'Pre-ticked', 'puffinmail-for-woocommerce' ),
				'desc'    => __( 'Tick the box by default (not allowed under GDPR; leave off if you sell to the EU or UK)', 'puffinmail-for-woocommerce' ),
				'id'      => 'puffinmail_optin_checked',
				'type'    => 'checkbox',
				'default' => Options::DEFAULTS['optin_checked'],
			),
			array(
				'title'   => __( 'Website', 'puffinmail-for-woocommerce' ),
				'desc'    => __( 'Add the PuffinMail script to your store: visits from emails, browse-abandonment emails, and signup forms (shortcode [puffinmail_form id="…"]). It sets a first-party cookie.', 'puffinmail-for-woocommerce' ),
				'id'      => 'puffinmail_storefront_enabled',
				'type'    => 'checkbox',
				'default' => Options::DEFAULTS['storefront_enabled'],
			),
			array(
				'type' => 'sectionend',
				'id'   => 'puffinmail_newsletter',
			),
		);
	}

	protected function get_settings_for_carts_section() {
		return array(
			array(
				'title' => __( 'Abandoned carts', 'puffinmail-for-woocommerce' ),
				'type'  => 'title',
				'desc'  => __( 'When a shopper with a known email leaves items in their cart, PuffinMail sends a reminder with a link that restores the cart, and optionally a second one with a single-use coupon. You edit the two emails and turn them on under Store emails in PuffinMail.', 'puffinmail-for-woocommerce' ),
				'id'    => 'puffinmail_carts',
			),
			array(
				'title'   => __( 'Enable', 'puffinmail-for-woocommerce' ),
				'desc'    => __( 'Track carts and send abandoned-cart reminders', 'puffinmail-for-woocommerce' ),
				'id'      => 'puffinmail_cart_enabled',
				'type'    => 'checkbox',
				'default' => Options::DEFAULTS['cart_enabled'],
			),
			array(
				'title'   => __( 'Guest shoppers', 'puffinmail-for-woocommerce' ),
				'desc'    => __( 'Remember the email guests type at checkout (mention this in your privacy policy)', 'puffinmail-for-woocommerce' ),
				'id'      => 'puffinmail_cart_capture_guests',
				'type'    => 'checkbox',
				'default' => Options::DEFAULTS['cart_capture_guests'],
			),
			array(
				'title'   => __( 'Send reminders to', 'puffinmail-for-woocommerce' ),
				'id'      => 'puffinmail_cart_audience',
				'type'    => 'select',
				'options' => array(
					'subscribers' => __( 'Newsletter subscribers only', 'puffinmail-for-woocommerce' ),
					'all'         => __( 'Everyone with a known email', 'puffinmail-for-woocommerce' ),
				),
				'default' => Options::DEFAULTS['cart_audience'],
			),
			array(
				'title'             => __( 'First reminder after', 'puffinmail-for-woocommerce' ),
				'desc'              => __( 'minutes without cart activity (at least 15)', 'puffinmail-for-woocommerce' ),
				'id'                => 'puffinmail_cart_abandon_minutes',
				'type'              => 'number',
				'custom_attributes' => array( 'min' => 15 ),
				'css'               => 'width:90px',
				'default'           => Options::DEFAULTS['cart_abandon_minutes'],
			),
			array(
				'title'   => __( 'Second reminder', 'puffinmail-for-woocommerce' ),
				'desc'    => __( 'Send a second reminder', 'puffinmail-for-woocommerce' ),
				'id'      => 'puffinmail_cart_second_reminder',
				'type'    => 'checkbox',
				'default' => Options::DEFAULTS['cart_second_reminder'],
			),
			array(
				'title'             => __( 'Second reminder after', 'puffinmail-for-woocommerce' ),
				'desc'              => __( 'hours after the first', 'puffinmail-for-woocommerce' ),
				'id'                => 'puffinmail_cart_second_after_hours',
				'type'              => 'number',
				'custom_attributes' => array( 'min' => 1 ),
				'css'               => 'width:90px',
				'default'           => Options::DEFAULTS['cart_second_after_hours'],
			),
			array(
				'title'   => __( 'Coupon', 'puffinmail-for-woocommerce' ),
				'desc'    => __( 'Include a single-use coupon in the second reminder', 'puffinmail-for-woocommerce' ),
				'id'      => 'puffinmail_cart_coupon',
				'type'    => 'checkbox',
				'default' => Options::DEFAULTS['cart_coupon'],
			),
			self::coupon_type( 'puffinmail_cart_coupon_type', Options::DEFAULTS['cart_coupon_type'] ),
			self::number( __( 'Coupon amount', 'puffinmail-for-woocommerce' ), 'puffinmail_cart_coupon_amount', Options::DEFAULTS['cart_coupon_amount'], '' ),
			self::number( __( 'Coupon valid for', 'puffinmail-for-woocommerce' ), 'puffinmail_cart_coupon_days', Options::DEFAULTS['cart_coupon_days'], __( 'days', 'puffinmail-for-woocommerce' ) ),
			array(
				'type' => 'sectionend',
				'id'   => 'puffinmail_carts',
			),
		);
	}

	protected function get_settings_for_birthdays_section() {
		return array(
			array(
				'title' => __( 'Birthdays', 'puffinmail-for-woocommerce' ),
				'type'  => 'title',
				'desc'  => __( 'Adds an optional birthday field to My Account. On their birthday, customers get the Birthday email (under Store emails in PuffinMail) with a single-use coupon.', 'puffinmail-for-woocommerce' ),
				'id'    => 'puffinmail_birthdays',
			),
			array(
				'title'   => __( 'Enable', 'puffinmail-for-woocommerce' ),
				'desc'    => __( 'Collect birthdays and send birthday coupons', 'puffinmail-for-woocommerce' ),
				'id'      => 'puffinmail_birthday_enabled',
				'type'    => 'checkbox',
				'default' => Options::DEFAULTS['birthday_enabled'],
			),
			array(
				'title'   => __( 'Send to', 'puffinmail-for-woocommerce' ),
				'id'      => 'puffinmail_birthday_audience',
				'type'    => 'select',
				'options' => array(
					'subscribers' => __( 'Newsletter subscribers only', 'puffinmail-for-woocommerce' ),
					'all'         => __( 'Every customer with a birthday', 'puffinmail-for-woocommerce' ),
				),
				'default' => Options::DEFAULTS['birthday_audience'],
			),
			self::coupon_type( 'puffinmail_birthday_coupon_type', Options::DEFAULTS['birthday_coupon_type'] ),
			self::number( __( 'Coupon amount', 'puffinmail-for-woocommerce' ), 'puffinmail_birthday_coupon_amount', Options::DEFAULTS['birthday_coupon_amount'], '' ),
			self::number( __( 'Coupon valid for', 'puffinmail-for-woocommerce' ), 'puffinmail_birthday_coupon_days', Options::DEFAULTS['birthday_coupon_days'], __( 'days', 'puffinmail-for-woocommerce' ) ),
			array(
				'type' => 'sectionend',
				'id'   => 'puffinmail_birthdays',
			),
		);
	}

	protected function get_settings_for_advanced_section() {
		return array(
			array(
				'title' => __( 'Advanced', 'puffinmail-for-woocommerce' ),
				'type'  => 'title',
				'id'    => 'puffinmail_advanced',
			),
			array(
				'title'   => __( 'Debug log', 'puffinmail-for-woocommerce' ),
				'desc'    => sprintf(
					/* translators: %s: logs link */
					__( 'Log every sync to <a href="%s">WooCommerce > Status > Logs</a> (source “puffinmail”). Errors are always logged.', 'puffinmail-for-woocommerce' ),
					esc_url( admin_url( 'admin.php?page=wc-status&tab=logs' ) )
				),
				'id'      => 'puffinmail_debug',
				'type'    => 'checkbox',
				'default' => Options::DEFAULTS['debug'],
			),
			array(
				'type' => 'sectionend',
				'id'   => 'puffinmail_advanced',
			),
		);
	}

	/** Connection, queue and historical-sync status under the API key field. */
	public function render_status(): void {
		$connection = Options::connection();
		$stats      = Queue::stats();
		$backfill   = Backfill::state();
		echo '<tr valign="top"><th scope="row" class="titledesc">' . esc_html__( 'Status', 'puffinmail-for-woocommerce' ) . '</th><td class="forminp">';

		if ( ! Options::connected() ) {
			echo '<p><span class="dashicons dashicons-warning" style="color:#d63638"></span> ' . esc_html__( 'Not connected. Paste your API key above and save.', 'puffinmail-for-woocommerce' ) . '</p></td></tr>';
			return;
		}

		if ( get_option( 'puffinmail_auth_error' ) ) {
			echo '<p><span class="dashicons dashicons-warning" style="color:#d63638"></span> ' . esc_html__( 'PuffinMail rejected the API key. Syncing is paused.', 'puffinmail-for-woocommerce' ) . '</p>';
		} else {
			printf(
				'<p><span class="dashicons dashicons-yes-alt" style="color:#00a32a"></span> %s</p>',
				wp_kses_post(
					sprintf(
						/* translators: 1: store name, 2: PuffinMail account name */
						__( 'Connected as <strong>%1$s</strong> (%2$s).', 'puffinmail-for-woocommerce' ),
						esc_html( $connection['store_name'] ?? '' ),
						esc_html( $connection['organization'] ?? '' )
					)
				)
			);
		}
		if ( ! empty( $connection['list_name'] ) ) {
			/* translators: %s: list name */
			echo '<p>' . esc_html( sprintf( __( 'Newsletter sign-ups go to the “%s” list.', 'puffinmail-for-woocommerce' ), $connection['list_name'] ) ) . '</p>';
		}

		/* translators: 1: pending count, 2: failed count */
		echo '<p>' . esc_html( sprintf( __( 'Waiting to sync: %1$d · Failed: %2$d', 'puffinmail-for-woocommerce' ), $stats['pending'], $stats['failed'] ) ) . '</p>';
		if ( $stats['failed'] ) {
			echo '<details style="margin:4px 0 8px"><summary>' . esc_html__( 'Recent failures', 'puffinmail-for-woocommerce' ) . '</summary><ul style="margin-left:16px;list-style:disc">';
			foreach ( Queue::recent_failures( 10 ) as $failure ) {
				echo '<li><code>' . esc_html( $failure['dedupe_key'] ) . '</code>: ' . esc_html( (string) $failure['last_error'] ) . '</li>';
			}
			echo '</ul></details>';
		}

		echo '<p style="margin-top:12px"><strong>' . esc_html__( 'Existing customers and orders', 'puffinmail-for-woocommerce' ) . '</strong><br/>';
		switch ( $backfill['status'] ) {
			case 'running':
				/* translators: 1: customers synced, 2: orders synced */
				echo esc_html( sprintf( __( 'Syncing… %1$d customers and %2$d orders so far.', 'puffinmail-for-woocommerce' ), $backfill['customers'], $backfill['orders'] ) );
				break;
			case 'done':
				/* translators: 1: customers, 2: orders, 3: date */
				echo esc_html( sprintf( __( 'Synced %1$d customers and %2$d orders on %3$s.', 'puffinmail-for-woocommerce' ), $backfill['customers'], $backfill['orders'], wp_date( get_option( 'date_format' ), (int) $backfill['finished_at'] ) ) );
				break;
			default:
				esc_html_e( 'Send your existing customers and order history so segments and lifetime value are complete from day one. This doesn’t subscribe anyone.', 'puffinmail-for-woocommerce' );
		}
		echo '</p><p>';
		if ( 'running' === $backfill['status'] ) {
			echo wp_kses( Admin::action_link( 'backfill_cancel', __( 'Stop', 'puffinmail-for-woocommerce' ) ), Admin::LINK_HTML );
		} else {
			echo wp_kses( Admin::action_link( 'backfill', __( 'Sync last 12 months', 'puffinmail-for-woocommerce' ), 'button', array( 'months' => 12 ) ), Admin::LINK_HTML );
			echo wp_kses( Admin::action_link( 'backfill', __( 'Sync last 3 years', 'puffinmail-for-woocommerce' ), 'button', array( 'months' => 36 ) ), Admin::LINK_HTML );
			echo wp_kses( Admin::action_link( 'backfill', __( 'Sync everything', 'puffinmail-for-woocommerce' ), 'button', array( 'months' => 0 ) ), Admin::LINK_HTML );
		}
		echo '</p><p style="margin-top:12px">';
		if ( $stats['failed'] ) {
			echo wp_kses( Admin::action_link( 'retry', __( 'Retry failed', 'puffinmail-for-woocommerce' ) ), Admin::LINK_HTML );
		}
		echo wp_kses( Admin::action_link( 'reconnect', __( 'Refresh connection', 'puffinmail-for-woocommerce' ) ), Admin::LINK_HTML );
		echo wp_kses( Admin::action_link( 'disconnect', __( 'Disconnect', 'puffinmail-for-woocommerce' ), 'button-link-delete' ), Admin::LINK_HTML );
		echo '</p></td></tr>';
	}

	private static function coupon_type( string $id, string $default ): array {
		return array(
			'title'   => __( 'Coupon type', 'puffinmail-for-woocommerce' ),
			'id'      => $id,
			'type'    => 'select',
			'options' => array(
				'percent' => __( 'Percentage discount', 'puffinmail-for-woocommerce' ),
				'fixed'   => __( 'Fixed amount off the cart', 'puffinmail-for-woocommerce' ),
			),
			'default' => $default,
		);
	}

	private static function number( string $title, string $id, string $default, string $desc ): array {
		return array(
			'title'             => $title,
			'desc'              => $desc,
			'id'                => $id,
			'type'              => 'number',
			'custom_attributes' => array(
				'min'  => 0,
				'step' => 'any',
			),
			'css'               => 'width:90px',
			'default'           => $default,
		);
	}
}
