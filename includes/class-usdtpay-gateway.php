<?php
/**
 * WooCommerce payment gateway: Zorvanx Payment Gateway for USDT (non-custodial).
 *
 * @package Zorvanx_Payment_Gateway_for_USDT
 */

defined( 'ABSPATH' ) || exit;

/**
 * Offline-style gateway: the customer pays USDT directly to the merchant
 * wallet and submits the transaction id; the plugin verifies it on-chain.
 * No private keys are ever requested or stored.
 */
class USDTPay_Gateway extends WC_Payment_Gateway {

	/**
	 * Whether the settings-change alert hooks were registered this request.
	 *
	 * @var bool
	 */
	private static $alert_hooks_registered = false;

	/** Settings errors/warnings raised during the current classic save. */
	private static $settings_save_errors = 0;
	private static $settings_save_warnings = 0;

	/**
	 * Hash of the last alert sent this request. Only an immediately
	 * repeated identical change (duplicate hook invocation) is
	 * deduplicated; a real flip-flop A->B->A->B alerts every time.
	 *
	 * @var string
	 */
	private static $last_alert_hash = '';

	/**
	 * Settings captured by the pre-delete `delete_option` hook, sent by
	 * the post-delete specific hook only if the deletion really happened.
	 *
	 * @var array|null
	 */
	private static $pending_deleted_settings = null;

	/**
	 * Owner verdicts pre-checked before the settings lock is taken
	 * (process_admin_options), keyed "network|canonical address", so
	 * the validators under the lock never wait on RPC.
	 *
	 * @var array<string,string>
	 */
	private static $owner_prechecked = array();

	/**
	 * Shared owner-check deadline (microtime) for one REST settings
	 * update, so Solana+TON together stay inside one budget instead
	 * of 4s each. Null outside that path.
	 *
	 * @var float|null
	 */
	private static $owner_check_deadline = null;

	/**
	 * Per-request memo of cached owner verdicts, so a failing
	 * set_transient() cannot turn every render into an RPC round.
	 *
	 * @var array<string,string>
	 */
	private static $owner_verdict_memo = array();

	/**
	 * Whether this request holds the settings lock for a REST
	 * settings update (released on the option update hook or at
	 * shutdown, whichever comes first).
	 *
	 * @var bool
	 */
	private static $rest_settings_lock_held = false;

	/**
	 * REST settings updates captured BEFORE WooCommerce merges them
	 * into a possibly stale gateway object (rest_pre_dispatch):
	 * queue of array{request_id:int,touched:array<string,bool>}.
	 * Only touched keys may be applied by rest_settings_values();
	 * every other key is taken from the fresh stored option under
	 * the settings lock, so a partial PUT can never revert a
	 * concurrent change (address, TronGrid key, test mode) it did
	 * not send. Entries are consumed by the settings filter and
	 * dropped on rest_post_dispatch when the controller errored
	 * before reaching it (batch-safe).
	 *
	 * @var array<int,array{request_id:int,touched:array<string,bool>}>
	 */
	private static $rest_touched_queue = array();

	/**
	 * Keys of the last REST settings update that were rejected /
	 * not applied (lock, validator, stale-merge guard), exposed
	 * truthfully on the response by rest_prepare_payment_gateway()
	 * instead of a silent 200. Consumed (cleared) by that prepare.
	 *
	 * @var string[]
	 */
	private static $rest_rejected_keys = array();

	/** Release the REST settings lock if this request holds it. */
	public static function rest_release_settings_lock() {
		if ( self::$rest_settings_lock_held ) {
			self::$rest_settings_lock_held = false;
			if ( function_exists( 'usdtpay_release_lock' ) ) {
				usdtpay_release_lock( 'usdtpay_settings_import' );
			}
		}
	}

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = 'usdtpay';
		$this->method_title       = __( 'Zorvanx Payment Gateway for USDT', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		$this->method_description = __( 'Accept USDT on TRON, BNB Smart Chain, Ethereum, Polygon, Arbitrum, Base, Solana and TON, paid directly to your own wallet. Non-custodial: this plugin never holds funds or keys; it verifies the customer transaction on-chain and marks the order paid. Store currency must be USD (1 USD = 1 USDT). Each order gets a unique amount (a fraction of a cent is added) so a payment can be matched to exactly one order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		$this->has_fields         = true;
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$title_option      = $this->get_option( 'title' );
		$this->title       = is_string( $title_option ) ? trim( $title_option ) : '';
		if ( '' === $this->title ) {
			$this->title = __( 'Pay with USDT (direct to our wallet)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		$description       = $this->get_option( 'description' );
		$this->description = is_string( $description ) ? $description : self::default_description();

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou_page' ) );
		add_action( 'woocommerce_view_order', array( $this, 'view_order_page' ) );
		add_action( 'woocommerce_email_before_order_table', array( $this, 'email_instructions' ), 10, 3 );
		self::register_settings_alert_hooks();
	}

	/**
	 * Email the site admin when sensitive settings are first created or change.
	 *
	 * Covers the first creation of the option (add_option_*) and later
	 * updates, with old/new values and the acting user, including the
	 * title/description/instructions/test-mode surface.
	 *
	 * Static and idempotent on purpose: the main plugin file calls this
	 * early (plugins_loaded) so the alert also fires for settings changes
	 * made without ever instantiating the gateway — the address importer
	 * (admin-post), the test-mode auto-expire (init/cron), WP-CLI or other
	 * code calling update_option(). The constructor calls it too; the
	 * once-per-request flag keeps a single pair of hooks either way, so
	 * the detailed alert is sent exactly once per change. The callbacks
	 * are static and never touch gateway instance state. (The main file's
	 * own hook on this option only does test-mode epoch/TTL bookkeeping
	 * and deliberately sends no email.)
	 */
	public static function register_settings_alert_hooks() {
		if ( self::$alert_hooks_registered ) {
			return;
		}
		self::$alert_hooks_registered = true;
		add_action( 'add_option_woocommerce_usdtpay_settings', array( __CLASS__, 'settings_created_alert' ), 10, 2 );
		add_action( 'update_option_woocommerce_usdtpay_settings', array( __CLASS__, 'settings_updated_alert' ), 10, 2 );
		// Deleting the whole option disables the gateway and drops every
		// wallet address: that is exactly the change the alert exists for.
		// WordPress hook order: the generic `delete_option` fires BEFORE
		// the row is removed, while `delete_option_{$option}` fires AFTER
		// deletion and cache cleanup (get_option() there returns the
		// default). Capture the values in the pre-delete hook and send
		// in the post-delete hook, so a failed deletion never alerts.
		add_action( 'delete_option', array( __CLASS__, 'settings_capture_before_delete' ), 10, 1 );
		add_action( 'delete_option_woocommerce_usdtpay_settings', array( __CLASS__, 'settings_deleted_alert' ), 10, 1 );
		add_action( 'admin_post_usdtpay_dismiss_mail_failed', array( __CLASS__, 'settings_mail_failed_dismiss' ) );
		add_action( 'admin_post_usdtpay_dismiss_welcome', array( __CLASS__, 'welcome_dismiss' ) );
		// A failed alert email must stay visible beyond the gateway
		// settings screen (and beyond a day): persistent option + a
		// global admin notice until a later alert is delivered.
		add_action( 'admin_notices', array( __CLASS__, 'settings_mail_failed_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'owner_verdict_admin_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'hidden_gateway_admin_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'welcome_admin_notice' ) );
		// WooCommerce REST payment_gateways update writes the option
		// directly and never calls validate_{key}_field(), where the
		// address lock, format checks and owner check live. Re-apply
		// them in the one filter that controller applies before
		// update_option(), and rebuild the response from what was
		// actually stored (also masking the TronGrid key) so a
		// rejected value is never presented as saved.
		add_filter( 'woocommerce_gateway_usdtpay_settings_values', array( __CLASS__, 'rest_settings_values' ), 10, 2 );
		add_filter( 'woocommerce_rest_prepare_payment_gateway', array( __CLASS__, 'rest_prepare_payment_gateway' ), 10, 3 );
		// Capture which keys a REST update actually sends BEFORE the
		// controller merges them into its (possibly stale) gateway
		// object: the settings filter alone cannot tell a sent value
		// from a stale merged one. Also pre-validate value types so
		// a non-scalar setting is a clean 400, not a TypeError 500
		// inside WooCommerce's generic validators.
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'rest_pre_dispatch_capture' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'rest_post_dispatch_cleanup' ), 10, 3 );
		// Owner verdicts for stored/constant Solana+TON addresses are
		// refreshed only in admin/cron context. Checkout and other
		// visitor renders read the cache only and never launch RPC.
		add_action( 'admin_init', array( __CLASS__, 'maybe_refresh_owner_verdicts_admin' ) );
		add_action( 'usdtpay_cron', array( __CLASS__, 'refresh_owner_verdicts_cron' ), 20 );
	}

	/**
	 * The checkout description used when none is stored. Single source of
	 * truth shared with Checkout Blocks: it must promise the unique exact
	 * amount (fraction of a cent), never the plain order total.
	 *
	 * @return string
	 */
	public static function default_description() {
		return __( 'Pay in USDT directly to our wallet, then submit your transaction ID so we can verify it on-chain. After placing the order you will see the exact amount to send: it includes a unique fraction of a cent that identifies your order, so send it exactly as shown and do not round it. No account or card needed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
	}

	/**
	 * Global admin notice: gateway enabled but hidden at checkout
	 * because the store currency is not USD and/or no usable wallet
	 * address is configured. The settings screen already explains
	 * both; everywhere else in wp-admin this was silent, so a store
	 * could run for weeks believing USDT was on offer. Cache/option
	 * reads only; no RPC. Suppressed on the gateway settings screen
	 * itself, where admin_options() shows the detailed warnings.
	 */
	public static function hidden_gateway_admin_notice() {
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check.
		$screen_page    = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$screen_section = isset( $_GET['section'] ) && is_string( $_GET['section'] ) ? sanitize_text_field( wp_unslash( $_GET['section'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'wc-settings' === $screen_page && 'usdtpay' === $screen_section ) {
			return;
		}
		$settings = function_exists( 'get_option' ) ? get_option( 'woocommerce_usdtpay_settings', array() ) : array();
		if ( ! is_array( $settings ) || ! isset( $settings['enabled'] ) || 'yes' !== $settings['enabled'] ) {
			return;
		}
		$reasons = array();
		if ( function_exists( 'get_woocommerce_currency' ) && 'USD' !== get_woocommerce_currency() ) {
			$reasons[] = sprintf(
				/* translators: %s: store currency code */
				__( 'the store currency is %s, not USD (1 USD = 1 USDT, no conversion)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				get_woocommerce_currency()
			);
		}
		if ( array() === self::networks_from_settings( $settings, true ) ) {
			$reasons[] = __( 'no usable wallet address is configured on any supported network', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		if ( array() === $reasons ) {
			return;
		}
		$settings_url = function_exists( 'admin_url' )
			? admin_url( 'admin.php?page=wc-settings&tab=checkout&section=usdtpay' ) : '';
		echo '<div class="notice notice-warning"><p><strong>'
			. esc_html( sprintf(
				/* translators: %s: comma-separated reasons the gateway is hidden */
				__( 'Zorvanx Payment Gateway for USDT is enabled but HIDDEN at checkout: %s. Customers cannot pay with USDT until this is fixed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				implode( '; ', $reasons )
			) )
			. '</strong>';
		if ( '' !== $settings_url ) {
			echo ' <a href="' . esc_url( $settings_url ) . '">'
				. esc_html__( 'Open Zorvanx Payment Gateway for USDT settings', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</a>';
		}
		echo '</p></div>';
	}

	/**
	 * One-time welcome after activation (transient set on install,
	 * 7 days): a freshly activated gateway is disabled with no
	 * wallet, so every other notice stays silent and the merchant
	 * gets no next step. Shown only while no usable wallet is
	 * configured; configuring one clears it for good.
	 */
	public static function welcome_admin_notice() {
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		// Guideline 11: onboarding guidance only where it is
		// relevant (Plugins and WooCommerce screens), never a
		// banner on every wp-admin page.
		if ( function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			$screen_id = $screen ? (string) $screen->id : '';
			if ( '' !== $screen_id && 'plugins' !== $screen_id && 0 !== strpos( $screen_id, 'woocommerce' ) && false === strpos( $screen_id, 'wc-' ) ) {
				return;
			}
		}
		if ( ! function_exists( 'get_transient' ) || ! get_transient( 'usdtpay_welcome' ) ) {
			return;
		}
		$settings = function_exists( 'get_option' ) ? get_option( 'woocommerce_usdtpay_settings', array() ) : array();
		if ( array() !== self::networks_from_settings( is_array( $settings ) ? $settings : array(), true ) ) {
			if ( function_exists( 'delete_transient' ) ) {
				delete_transient( 'usdtpay_welcome' );
			}
			return;
		}
		$settings_url = function_exists( 'admin_url' )
			? admin_url( 'admin.php?page=wc-settings&tab=checkout&section=usdtpay' ) : '';
		echo '<div class="notice notice-info is-dismissible"><p><strong>'
			. esc_html__( 'Zorvanx Payment Gateway for USDT is activated but not charging yet: paste at least one wallet address and enable it to start accepting USDT.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
			. '</strong>';
		if ( '' !== $settings_url ) {
			echo ' <a href="' . esc_url( $settings_url ) . '">'
				. esc_html__( 'Open Zorvanx Payment Gateway for USDT settings', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</a>';
		}
		if ( function_exists( 'admin_url' ) && function_exists( 'wp_nonce_field' ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
				. '<input type="hidden" name="action" value="usdtpay_dismiss_welcome">';
			wp_nonce_field( 'usdtpay_dismiss_welcome' );
			echo '<p><button type="submit" class="button">' . esc_html__( 'Dismiss', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</button></p></form>';
		}
		echo '</p></div>';
	}

	/**
	 * Dismiss the welcome notice for good (capability + nonce).
	 */
	public static function welcome_dismiss() {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			if ( function_exists( 'wp_die' ) ) {
				wp_die( esc_html__( 'Forbidden.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 403 );
			}
			return;
		}
		if ( function_exists( 'check_admin_referer' ) ) {
			check_admin_referer( 'usdtpay_dismiss_welcome' );
		}
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( 'usdtpay_welcome' );
		}
		if ( function_exists( 'wp_safe_redirect' ) && function_exists( 'admin_url' ) ) {
			wp_safe_redirect( admin_url( 'plugins.php' ) );
			exit;
		}
	}

	/**
	 * Global admin notice while a settings-alert email is undelivered.
	 */
	public static function settings_mail_failed_notice() {
		if ( function_exists( 'current_user_can' )
			&& ! current_user_can( 'manage_woocommerce' )
			&& ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$failed = function_exists( 'get_option' ) ? get_option( 'usdtpay_settings_mail_failed', '' ) : '';
		if ( ! $failed && function_exists( 'get_transient' ) ) {
			$failed = get_transient( 'usdtpay_settings_mail_failed' );
		}
		if ( ! $failed ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Zorvanx Payment Gateway for USDT: the last settings-change alert email could not be sent by WordPress, so a wallet-address or settings change may have gone unnoticed. Check that outgoing mail works and review WooCommerce > Settings > Payments > Zorvanx Payment Gateway for USDT immediately.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</strong></p>';
		// Only manage_woocommerce may dismiss the global notice: a
		// custom role with edit_shop_orders alone must not be able to
		// hide it from the people who can review the settings. Such a
		// role still sees the warning, without a dead button.
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			echo '<p>' . esc_html__( 'Ask a shop manager or administrator to review the gateway settings and dismiss this notice.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</p></div>';
			return;
		}
		if ( function_exists( 'admin_url' ) && function_exists( 'wp_nonce_field' ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
				. '<input type="hidden" name="action" value="usdtpay_dismiss_mail_failed">';
			wp_nonce_field( 'usdtpay_dismiss_mail_failed' );
			echo '<p><button type="submit" class="button">' . esc_html__( 'I have reviewed the settings — dismiss this notice', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</button></p></form>';
		}
		echo '</div>';
	}

	/**
	 * Dismiss the failed-alert-email notice (capability + nonce).
	 * Dismissing only clears the notice; it never touches settings.
	 */
	public static function settings_mail_failed_dismiss() {
		if ( ! function_exists( 'current_user_can' )
			|| ! current_user_can( 'manage_woocommerce' ) ) {
			if ( function_exists( 'wp_die' ) ) {
				wp_die( esc_html__( 'Forbidden.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 403 );
			}
			return;
		}
		if ( function_exists( 'check_admin_referer' ) ) {
			check_admin_referer( 'usdtpay_dismiss_mail_failed' );
		}
		// Record who dismissed the global notice (and when), so the
		// dismissal itself leaves a trace instead of silently
		// clearing the only sign of an undelivered alert.
		$had_failed = ( function_exists( 'get_option' ) && get_option( 'usdtpay_settings_mail_failed', '' ) )
			|| ( function_exists( 'get_transient' ) && get_transient( 'usdtpay_settings_mail_failed' ) );
		if ( $had_failed && function_exists( 'update_option' ) ) {
			$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
			$login   = '';
			if ( function_exists( 'wp_get_current_user' ) ) {
				$user  = wp_get_current_user();
				$login = $user && isset( $user->user_login ) && is_string( $user->user_login ) ? $user->user_login : '';
			}
			update_option(
				'usdtpay_settings_mail_failed_dismissed',
				array(
					'time'    => time(),
					'user_id' => $user_id,
					'login'   => $login,
				),
				false
			);
			if ( function_exists( 'wc_get_logger' ) ) {
				try {
					wc_get_logger()->warning(
						sprintf( 'Zorvanx Payment Gateway for USDT settings-alert mail-failure notice dismissed by user %d (%s).', $user_id, $login ),
						array( 'source' => 'usdtpay-admin' )
					);
				} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the option record above is the audit trail.
				}
			}
		}
		if ( function_exists( 'delete_option' ) ) {
			delete_option( 'usdtpay_settings_mail_failed' );
		}
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( 'usdtpay_settings_mail_failed' );
		}
		$target = function_exists( 'wp_get_referer' ) ? wp_get_referer() : false;
		if ( ! $target && function_exists( 'admin_url' ) ) {
			$target = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=usdtpay' );
		}
		if ( $target && function_exists( 'wp_safe_redirect' ) ) {
			wp_safe_redirect( $target );
			exit;
		}
	}

	/**
	 * rest_pre_dispatch: record the keys a REST gateway update
	 * actually sends, before WooCommerce merges them into a gateway
	 * object built earlier in the request (whose untouched fields
	 * may be stale). Also reject non-scalar setting values with a
	 * clean 400 (WooCommerce's generic text/checkbox validators
	 * TypeError on arrays, turning a bad request into a 500), and
	 * normalize the TronGrid clear flag forms the settings filter
	 * accepts ('1'/1/true) into the 'yes'/'no' the generic
	 * checkbox validator accepts.
	 *
	 * @param mixed $result  Pre-dispatch result (null to continue).
	 * @param mixed $server  REST server.
	 * @param mixed $request REST request.
	 * @return mixed
	 */
	public static function rest_pre_dispatch_capture( $result, $server, $request ) {
		if ( null !== $result || ! is_object( $request )
			|| ! method_exists( $request, 'get_route' ) || ! method_exists( $request, 'get_method' ) ) {
			return $result;
		}
		$route  = (string) $request->get_route();
		$method = strtoupper( (string) $request->get_method() );
		if ( ! in_array( $method, array( 'PUT', 'PATCH', 'POST' ), true )
			|| 1 !== preg_match( '#/payment_gateways/usdtpay/?$#', $route ) ) {
			return $result;
		}
		$params   = method_exists( $request, 'get_params' ) ? $request->get_params() : array();
		$params   = is_array( $params ) ? $params : array();
		$touched  = array();
		$settings = isset( $params['settings'] ) ? $params['settings'] : null;
		if ( null !== $settings && ! is_array( $settings ) ) {
			return self::rest_bad_setting_error( 'settings' );
		}
		if ( is_array( $settings ) ) {
			foreach ( $settings as $key => $value ) {
				if ( null === $value ) {
					continue; // Controller isset() skips nulls: not sent.
				}
				if ( ! is_string( $value ) && ! is_numeric( $value ) && ! is_bool( $value ) ) {
					return self::rest_bad_setting_error( (string) $key );
				}
				$touched[ (string) $key ] = true;
			}
			if ( isset( $settings['trongrid_api_key_clear'] )
				&& in_array( $settings['trongrid_api_key_clear'], array( '1', 1, true ), true )
				&& method_exists( $request, 'set_param' ) ) {
				$settings['trongrid_api_key_clear'] = 'yes';
				$request->set_param( 'settings', $settings );
			} elseif ( isset( $settings['trongrid_api_key_clear'] )
				&& in_array( $settings['trongrid_api_key_clear'], array( '0', 0, false ), true )
				&& method_exists( $request, 'set_param' ) ) {
				$settings['trongrid_api_key_clear'] = 'no';
				$request->set_param( 'settings', $settings );
			}
		}
		foreach ( array( 'enabled', 'title', 'description' ) as $top_key ) {
			if ( isset( $params[ $top_key ] ) ) {
				if ( ! is_string( $params[ $top_key ] ) && ! is_numeric( $params[ $top_key ] ) && ! is_bool( $params[ $top_key ] ) ) {
					return self::rest_bad_setting_error( $top_key );
				}
				$touched[ $top_key ] = true;
			}
		}
		self::$rest_touched_queue[] = array(
			'request_id' => spl_object_id( $request ),
			'touched'    => $touched,
		);
		return $result;
	}

	/**
	 * Clean 400 for a non-scalar REST setting value.
	 *
	 * @param string $key Setting key (name only, never the value).
	 * @return mixed WP_Error when available, else null.
	 */
	private static function rest_bad_setting_error( $key ) {
		if ( class_exists( 'WP_Error' ) ) {
			return new WP_Error(
				'usdtpay_rest_setting_not_scalar',
				sprintf(
					/* translators: %s: setting key */
					__( 'The %s setting must be a single value, not a list or object. Nothing was saved.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $key ) )
				),
				array( 'status' => 400 )
			);
		}
		return null;
	}

	/**
	 * rest_post_dispatch: drop a captured touched-keys entry whose
	 * request never reached the settings filter (controller 400),
	 * so a later update in the same request/batch cannot consume
	 * the wrong entry.
	 *
	 * @param mixed $response REST response.
	 * @param mixed $server   REST server.
	 * @param mixed $request  REST request.
	 * @return mixed
	 */
	public static function rest_post_dispatch_cleanup( $response, $server, $request ) {
		if ( is_object( $request ) && array() !== self::$rest_touched_queue ) {
			$request_id = spl_object_id( $request );
			foreach ( self::$rest_touched_queue as $index => $entry ) {
				if ( $entry['request_id'] === $request_id ) {
					unset( self::$rest_touched_queue[ $index ] );
				}
			}
			self::$rest_touched_queue = array_values( self::$rest_touched_queue );
		}
		return $response;
	}

	/**
	 * REST payment_gateways update guard.
	 *
	 * WooCommerce's REST controller validates settings only with its
	 * generic per-type checks and writes the option directly: it
	 * never calls validate_{key}_field(), where the
	 * USDTPAY_LOCK_ADDRESSES lock, address format, adjustment pair
	 * and Solana/TON owner check live. A manage_woocommerce REST
	 * client could therefore substitute a wallet address against
	 * the lock. This filter is the one the controller applies to
	 * the merged settings right before update_option(): re-run the
	 * real validators against the stored values and return what
	 * may actually be stored. Rejected keys keep their old value;
	 * rest_prepare_payment_gateway() then rebuilds the response
	 * from the stored option so the rejection is visible, not
	 * presented as saved. The classic settings save does not use
	 * this filter (it has its own sanitized-fields filter), so
	 * nothing is validated twice there.
	 *
	 * @param mixed $settings Merged settings from the controller.
	 * @param mixed $gateway  Gateway object from the controller.
	 * @return mixed Settings that may be stored.
	 */
	public static function rest_settings_values( $settings, $gateway ) {
		if ( ! is_array( $settings ) || ! is_object( $gateway )
			|| ! isset( $gateway->id ) || 'usdtpay' !== $gateway->id ) {
			return $settings;
		}
		self::$rest_rejected_keys = array();

		// Which keys did the client actually send? Captured in
		// rest_pre_dispatch, before WooCommerce merged them into a
		// gateway object built earlier in the request: untouched
		// merged values may be STALE (a concurrent import, address
		// rotation, TronGrid key rotation or test-mode auto-expire
		// landed after that object was built), and applying them
		// would silently revert the concurrent change or resurrect
		// an expired test mode with a fresh TTL. Only touched keys
		// are applied; everything else comes from the fresh stored
		// option read under the settings lock below.
		$touched = null;
		if ( array() !== self::$rest_touched_queue ) {
			$entry   = array_shift( self::$rest_touched_queue );
			$touched = $entry['touched'];
		} elseif ( isset( $gateway->settings ) && is_array( $gateway->settings )
			&& $gateway->settings !== $settings ) {
			// Direct call (no REST dispatch): the gateway object
			// still holds the pre-merge baseline, so keys whose
			// merged value differs from it (or that are new) are
			// the touched ones. In the real controller flow the
			// object settings ARE the merged array, so this branch
			// cannot masquerade as a baseline there.
			$touched = array();
			foreach ( $settings as $key => $value ) {
				if ( ! array_key_exists( $key, $gateway->settings )
					|| $gateway->settings[ $key ] !== $value ) {
					$touched[ (string) $key ] = true;
				}
			}
		}
		// $touched === null: no trustworthy baseline (capture
		// missed). Fail closed below: keep the stored settings and
		// signal every key that would have changed, never apply a
		// merged array that might be stale.

		// Serialize with every other settings writer (importer,
		// classic save, test-mode auto-expire): they all take
		// usdtpay_settings_import. The lock is held until the
		// controller's update_option() lands (the update hook
		// releases it; shutdown is the backstop when the value is
		// unchanged and no hook fires). If the lock cannot be
		// taken, reject the whole update by returning the stored
		// settings, with the touched keys signalled as rejected.
		if ( function_exists( 'usdtpay_acquire_lock' )
			&& ! self::$rest_settings_lock_held ) {
			if ( ! usdtpay_acquire_lock( 'usdtpay_settings_import', 5 ) ) {
				$stored = function_exists( 'get_option' ) ? get_option( 'woocommerce_usdtpay_settings', array() ) : array();
				$stored = is_array( $stored ) ? $stored : array();
				self::$rest_rejected_keys = null !== $touched
					? array_keys( $touched )
					: self::rest_changed_keys( $settings, $stored );
				return $stored;
			}
			self::$rest_settings_lock_held = true;
			if ( function_exists( 'add_action' ) ) {
				add_action( 'update_option_woocommerce_usdtpay_settings', array( __CLASS__, 'rest_release_settings_lock' ), 999 );
				add_action( 'shutdown', array( __CLASS__, 'rest_release_settings_lock' ), 999 );
			}
		}
		$old = function_exists( 'get_option' ) ? get_option( 'woocommerce_usdtpay_settings', array() ) : array();
		$old = is_array( $old ) ? $old : array();

		if ( null === $touched ) {
			self::$rest_rejected_keys = self::rest_changed_keys( $settings, $old );
			return $old;
		}

		// Effective settings: fresh stored values, with only the
		// touched keys overlaid from the merged array. Untouched
		// merged values that differ from the fresh stored ones are
		// stale by construction; signal them as not applied so the
		// response never implies they were saved.
		$effective = $old;
		foreach ( $settings as $key => $value ) {
			if ( isset( $touched[ $key ] ) ) {
				$effective[ $key ] = $value;
			} elseif ( array_key_exists( $key, $old ) && $old[ $key ] !== $value ) {
				// Present in the database with a different value:
				// the merged copy is stale and was not applied.
				// (Absent keys are just unmaterialized defaults.)
				if ( 'trongrid_api_key_clear' !== $key ) {
					self::$rest_rejected_keys[] = (string) $key;
				}
			}
		}

		// Work on a throwaway instance whose stored values are the
		// database ones, so validators compare against reality even
		// if the controller mutated the live gateway object.
		$validator = $gateway instanceof USDTPay_Gateway ? clone $gateway : new USDTPay_Gateway();
		if ( empty( $validator->form_fields ) || ! is_array( $validator->form_fields ) ) {
			$validator->init_form_fields();
		}
		$validator->settings = $old;

		// Unknown touched keys are not settings: drop and signal
		// them instead of persisting arbitrary option keys.
		foreach ( array_keys( $touched ) as $key ) {
			if ( ! isset( $validator->form_fields[ $key ] ) ) {
				unset( $effective[ $key ], $touched[ $key ] );
				self::$rest_rejected_keys[] = (string) $key;
			}
		}

		// TronGrid secret: REST reads mask the key as empty, so an
		// empty touched value means KEEP (a GET-then-PUT round-trip
		// must not clear it). Removal is the explicit
		// trongrid_api_key_clear=yes, one-shot.
		$clear_key = isset( $touched['trongrid_api_key_clear'] )
			&& isset( $effective['trongrid_api_key_clear'] )
			&& in_array( $effective['trongrid_api_key_clear'], array( 'yes', '1', 1, true ), true );
		if ( $clear_key ) {
			$effective['trongrid_api_key'] = '';
			$touched['trongrid_api_key']   = true;
		} elseif ( isset( $touched['trongrid_api_key'] )
			&& isset( $effective['trongrid_api_key'] )
			&& is_string( $effective['trongrid_api_key'] )
			&& '' === trim( $effective['trongrid_api_key'] )
			&& isset( $old['trongrid_api_key'] ) && is_string( $old['trongrid_api_key'] )
			&& '' !== trim( $old['trongrid_api_key'] ) ) {
			$effective['trongrid_api_key'] = $old['trongrid_api_key'];
		}

		// The adjustment pair validators read the sibling field from
		// $_POST in the classic save; mirror the EFFECTIVE pair
		// (touched value + fresh stored sibling, never a stale
		// merged sibling) there for the duration, then restore.
		$post_backup = array();
		foreach ( array( 'adjustment_type', 'adjustment_value', 'trongrid_api_key_clear', 'trongrid_api_key_form' ) as $pair_key ) {
			$post_key = 'woocommerce_usdtpay_' . $pair_key;
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- REST permission already checked by WooCommerce; mirroring effective values for the pair validators.
			$post_backup[ $post_key ] = isset( $_POST[ $post_key ] ) ? $_POST[ $post_key ] : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verbatim backup restored in finally; validators sanitize the mirrored values.
			if ( 'trongrid_api_key_clear' === $pair_key || 'trongrid_api_key_form' === $pair_key ) {
				// Classic-form markers must not leak into the REST
				// channel: only the validated settings decide here.
				unset( $_POST[ $post_key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			} elseif ( isset( $effective[ $pair_key ] ) && ( is_string( $effective[ $pair_key ] ) || is_numeric( $effective[ $pair_key ] ) ) ) {
				$_POST[ $post_key ] = (string) $effective[ $pair_key ]; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			} else {
				unset( $_POST[ $post_key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}
		}

		// Validate ONLY touched keys (untouched ones are the fresh
		// stored values, already validated when they were saved;
		// re-validating them here is what let a stale merged value
		// pass as an intentional revert). Solana+TON owner checks
		// share one budget in this request.
		$intended = $effective;
		$previous_deadline          = self::$owner_check_deadline;
		self::$owner_check_deadline = microtime( true ) + 4.0;
		try {
			foreach ( array_keys( $validator->form_fields ) as $key ) {
				if ( ! isset( $touched[ $key ] ) || ! array_key_exists( $key, $effective ) ) {
					continue;
				}
				$method = 'validate_' . $key . '_field';
				if ( method_exists( $validator, $method ) ) {
					$effective[ $key ] = $validator->$method( $key, $effective[ $key ] );
				}
			}
		} finally {
			self::$owner_check_deadline = $previous_deadline;
			foreach ( $post_backup as $post_key => $post_value ) {
				if ( null === $post_value ) {
					unset( $_POST[ $post_key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
				} else {
					$_POST[ $post_key ] = $post_value; // phpcs:ignore WordPress.Security.NonceVerification.Missing
				}
			}
		}
		// Truthful rejection signal: a touched key whose validated
		// value is not the value the client sent (lock, format,
		// owner verdict) was not applied as sent. Normalizations
		// that preserve meaning (trim, checkbox yes/no, decimal
		// formatting, empty-TronGrid-keep, clear one-shot) are not
		// rejections.
		foreach ( array_keys( $touched ) as $key ) {
			if ( 'trongrid_api_key_clear' === $key || ! array_key_exists( $key, $intended ) ) {
				continue;
			}
			$sent  = $intended[ $key ];
			$final = isset( $effective[ $key ] ) ? $effective[ $key ] : null;
			if ( 'trongrid_api_key' === $key && is_string( $sent ) && '' === trim( $sent ) && ! $clear_key ) {
				continue; // Empty means keep, by design.
			}
			if ( ! self::rest_values_equivalent( $sent, $final ) ) {
				self::$rest_rejected_keys[] = (string) $key;
			}
		}
		self::$rest_rejected_keys = array_values( array_unique( self::$rest_rejected_keys ) );
		// The clear flag is one-shot and never stored as ticked.
		$effective['trongrid_api_key_clear'] = 'no';
		return $effective;
	}

	/**
	 * Keys whose merged value differs from the stored one (for the
	 * fail-closed no-baseline / lock-failure rejection signal).
	 * Names only; values (secrets included) never leave here.
	 *
	 * @param array $merged Merged settings.
	 * @param array $stored Stored settings.
	 * @return string[]
	 */
	private static function rest_changed_keys( $merged, $stored ) {
		$changed = array();
		foreach ( $merged as $key => $value ) {
			if ( 'trongrid_api_key_clear' === $key ) {
				if ( in_array( $value, array( 'yes', '1', 1, true ), true ) ) {
					$changed[] = (string) $key;
				}
				continue;
			}
			if ( ! array_key_exists( $key, $stored ) || $stored[ $key ] !== $value ) {
				$changed[] = (string) $key;
			}
		}
		return $changed;
	}

	/**
	 * Whether a validated REST value is the value the client sent,
	 * allowing meaning-preserving normalization (trim, checkbox
	 * yes/no forms, numeric formatting).
	 *
	 * @param mixed $sent  Value from the merged request.
	 * @param mixed $final Value after validation.
	 * @return bool
	 */
	private static function rest_values_equivalent( $sent, $final ) {
		if ( $sent === $final ) {
			return true;
		}
		$normalize = static function ( $value ) {
			if ( is_bool( $value ) ) {
				return $value ? 'yes' : 'no';
			}
			if ( is_string( $value ) || is_numeric( $value ) ) {
				$text = trim( (string) $value );
				if ( in_array( $text, array( '1', 'true' ), true ) ) {
					return 'yes';
				}
				if ( in_array( $text, array( '0', 'false' ), true ) ) {
					return 'no';
				}
				return $text;
			}
			return null;
		};
		$sent_norm  = $normalize( $sent );
		$final_norm = $normalize( $final );
		if ( null === $sent_norm || null === $final_norm ) {
			return false;
		}
		if ( $sent_norm === $final_norm ) {
			return true;
		}
		// Numeric formatting only (confirmations '03' -> '3',
		// adjustment '0.50' -> '0.5'): same decimal value.
		$sent_parsed  = self::parse_decimal( $sent_norm );
		$final_parsed = self::parse_decimal( $final_norm );
		return null !== $sent_parsed && null !== $final_parsed
			&& self::format_decimal( $sent_parsed ) === self::format_decimal( $final_parsed );
	}

	/**
	 * REST payment gateway response, rebuilt from the stored option.
	 *
	 * The controller builds its response from the gateway object it
	 * mutated before the settings_values filter, so a value the
	 * filter rejected (lock, format, owner) would still be reported
	 * as saved. Rebuild title/description/enabled and every setting
	 * value from what is actually stored, and mask the TronGrid key
	 * (empty value, "(set, hidden)" placeholder) on reads and
	 * updates alike.
	 *
	 * @param mixed $response REST response (WP_REST_Response).
	 * @param mixed $gateway  Gateway object.
	 * @param mixed $request  REST request.
	 * @return mixed
	 */
	public static function rest_prepare_payment_gateway( $response, $gateway, $request ) {
		if ( ! is_object( $gateway ) || ! isset( $gateway->id ) || 'usdtpay' !== $gateway->id ) {
			return $response;
		}
		$is_object_response = is_object( $response ) && method_exists( $response, 'get_data' ) && method_exists( $response, 'set_data' );
		$data               = $is_object_response ? $response->get_data() : $response;
		if ( ! is_array( $data ) ) {
			return $response;
		}
		$stored = function_exists( 'get_option' ) ? get_option( 'woocommerce_usdtpay_settings', array() ) : array();
		$stored = is_array( $stored ) ? $stored : array();

		if ( array_key_exists( 'enabled', $data ) ) {
			$data['enabled'] = isset( $stored['enabled'] ) && 'yes' === $stored['enabled'];
		}
		if ( array_key_exists( 'title', $data ) ) {
			$title         = isset( $stored['title'] ) && is_string( $stored['title'] ) ? trim( $stored['title'] ) : '';
			$data['title'] = '' !== $title ? $title : __( 'Pay with USDT (direct to our wallet)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		if ( array_key_exists( 'description', $data ) ) {
			$data['description'] = isset( $stored['description'] ) && is_string( $stored['description'] )
				? $stored['description'] : self::default_description();
		}
		if ( isset( $data['settings'] ) && is_array( $data['settings'] ) ) {
			foreach ( $data['settings'] as $key => $setting ) {
				if ( ! is_array( $setting ) ) {
					continue;
				}
				if ( 'trongrid_api_key' === $key ) {
					$setting['value']       = '';
					$setting['placeholder'] = self::trongrid_placeholder( $stored );
					$data['settings'][ $key ] = $setting;
					continue;
				}
				if ( 'trongrid_api_key_clear' === $key ) {
					$setting['value']         = 'no';
					$data['settings'][ $key ] = $setting;
					continue;
				}
				$setting['value']         = isset( $stored[ $key ] ) && ( is_string( $stored[ $key ] ) || is_numeric( $stored[ $key ] ) || is_bool( $stored[ $key ] ) )
					? $stored[ $key ] : '';
				if ( 'trc20_address' === $key && is_string( $setting['value'] ) && '' !== trim( $setting['value'] ) ) {
					// Canonical base58check display form, even for a
					// legacy hex value still in the database.
					$canonical_tron = USDTPay_Validator::tron_address_normalize( trim( $setting['value'] ) );
					if ( '' !== $canonical_tron ) {
						$setting['value'] = $canonical_tron;
					}
				}
				$data['settings'][ $key ] = $setting;
			}
		}
		// Truthful rejection signal: keys the last update sent (or
		// stale merged keys) that were NOT applied as sent. Names
		// only, never values. The controller applies `order`
		// independently of settings, so say that too instead of
		// presenting a partial success as total.
		$rejected = self::$rest_rejected_keys;
		self::$rest_rejected_keys = array();
		if ( array() !== $rejected ) {
			$data['usdtpay_rejected_settings'] = $rejected;
		}
		if ( $is_object_response ) {
			$response->set_data( $data );
			// A saved address whose owner verdict is unknown stays
			// active but unverified; say so on the response instead
			// of letting the PUT look fully confirmed. Cache-only:
			// preparing a response never fires an RPC.
			if ( method_exists( $response, 'header' ) ) {
				$warnings = array();
				if ( array() !== $rejected ) {
					$warnings[] = 'settings not applied as sent: ' . implode( ',', $rejected )
						. ' (stored values kept; the order field, if sent, is applied independently)';
				}
				foreach ( self::effective_owner_addresses() as $network_id => $address ) {
					$verdict = self::token_account_verdict_cache_only( $network_id, $address );
					if ( 'unknown' === $verdict ) {
						$warnings[] = $network_id . ': owner address unverified (unknown verdict); network active, recheck runs in wp-admin/cron';
					} elseif ( 'token_account' === $verdict ) {
						$warnings[] = $network_id . ': owner address is a token account; network disabled';
					}
				}
				if ( ! empty( $warnings ) ) {
					$response->header( 'X-USDTPay-Warning', implode( '; ', $warnings ) );
				}
			}
			return $response;
		}
		return $data;
	}

	/**
	 * Which source provides the effective TronGrid key, replicating
	 * the verifier's first-valid-wins order (filter, constant,
	 * stored setting; same shape rule). The settings field and the
	 * REST placeholder must say when an external source wins:
	 * otherwise clearing/rotating the stored field looks like it
	 * revoked a key that is still in use. Never returns the key.
	 *
	 * @param array $stored Stored gateway settings.
	 * @return string filter|constant|settings|none
	 */
	private static function trongrid_effective_source( $stored ) {
		$candidates = array();
		if ( function_exists( 'apply_filters' ) ) {
			try {
				$candidates['filter'] = apply_filters( 'usdtpay_trongrid_api_key', '' );
			} catch ( Throwable $e ) {
				$candidates['filter'] = '';
			}
		}
		if ( defined( 'USDTPAY_TRONGRID_API_KEY' ) ) {
			$candidates['constant'] = USDTPAY_TRONGRID_API_KEY;
		}
		$candidates['settings'] = isset( $stored['trongrid_api_key'] ) ? $stored['trongrid_api_key'] : '';
		foreach ( $candidates as $source => $candidate ) {
			if ( is_string( $candidate ) ) {
				$candidate = trim( $candidate );
				if ( '' !== $candidate && strlen( $candidate ) <= 128
					&& 1 === preg_match( '/^[A-Za-z0-9._-]+$/', $candidate ) ) {
					return $source;
				}
			}
		}
		return 'none';
	}

	/**
	 * Placeholder for the masked TronGrid field (form + REST).
	 *
	 * @param array $stored Stored gateway settings.
	 * @return string
	 */
	private static function trongrid_placeholder( $stored ) {
		$source = self::trongrid_effective_source( $stored );
		if ( 'filter' === $source || 'constant' === $source ) {
			return __( '(set via filter/constant, hidden; this field does not control it)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		if ( 'settings' === $source ) {
			return __( '(set, hidden)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		return '';
	}

	/**
	 * Whether WooCommerce is at least the declared minimum (8.2).
	 * Below it the gateway hides itself (is_available/is_active) with an
	 * admin notice; existing orders keep their payment box/email.
	 *
	 * @return bool
	 */
	public static function woocommerce_version_ok() {
		return ! defined( 'WC_VERSION' ) || version_compare( (string) WC_VERSION, '8.2', '>=' );
	}

	/**
	 * Whether wallet/sensitive settings are locked by wp-config constant.
	 *
	 * @return bool
	 */
	private static function settings_locked() {
		return defined( 'USDTPAY_LOCK_ADDRESSES' ) && USDTPAY_LOCK_ADDRESSES;
	}

	/**
	 * Whether the USDTPAY_ADDRESSES constant is present at all.
	 *
	 * @return bool
	 */
	private static function addresses_constant_defined() {
		return defined( 'USDTPAY_ADDRESSES' );
	}

	/**
	 * Settings fields. Wallet addresses are validated on save.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'       => array(
				'title'   => __( 'Enable/Disable', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'type'    => 'checkbox',
				'label'       => __( 'Enable Zorvanx Payment Gateway for USDT', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'description' => __( 'Enable this only after pasting at least one wallet address below and making sure the store currency is USD; otherwise the gateway stays hidden at checkout. Disabling stops new checkout sales, but existing orders keep being re-verified and stored/constant Solana/TON addresses are still re-checked periodically in admin/cron (sent to their endpoints); remove a Solana/TON address to stop its owner re-checks.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'default'     => 'no',
			),
			'title'         => array(
				'title'       => _x( 'Title', 'gateway setting', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Payment method title shown at checkout.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'default'     => __( 'Pay with USDT (direct to our wallet)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'   => array(
				'title'       => _x( 'Description', 'gateway setting', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'Shown at checkout. The exact amount, network and wallet address are shown after placing the order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'default'     => self::default_description(),
			),
		);
		$addresses_readonly = self::settings_locked() || self::addresses_constant_defined();
		foreach ( USDTPay_Networks::all() as $network_id => $network ) {
			$address_description = sprintf(
				/* translators: 1: issuer status, 2: token contract/mint/master address */
				__( 'Your own wallet address on this network. Leave empty to disable it. Issuer: %1$s. Token contract: %2$s. Never enter a private key or seed phrase.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				isset( $network['issuer'] ) ? $network['issuer'] : '',
				isset( $network['contract'] ) ? $network['contract'] : ''
			);
			$endpoint_hosts = array();
			foreach ( isset( $network['rpcs'] ) && is_array( $network['rpcs'] ) ? $network['rpcs'] : array() as $rpc_url ) {
				$rpc_host = is_string( $rpc_url ) ? wp_parse_url( $rpc_url, PHP_URL_HOST ) : null;
				$rpc_path = is_string( $rpc_url ) ? wp_parse_url( $rpc_url, PHP_URL_PATH ) : null;
				if ( is_string( $rpc_host ) && '' !== $rpc_host ) {
					$endpoint_hosts[] = $rpc_host . ( is_string( $rpc_path ) && '/' !== $rpc_path ? rtrim( $rpc_path, '/' ) : '' );
				}
			}
			if ( array() !== $endpoint_hosts ) {
				$address_description .= ' ' . sprintf(
					/* translators: %s: comma-separated public endpoint hosts for this network */
					__( 'Configuring this network contacts %s from this server (the operators see the server IP address). The submitted TXID/signature is sent there for verification (TON: the merchant address is sent to Toncenter instead of the TXID), and each verification also sweeps the other configured networks.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					implode( ', ', $endpoint_hosts )
				);
			}
			if ( isset( $network['address_type'] ) && 'evm' === $network['address_type'] ) {
				$address_description .= ' ' . __( 'Paste the EIP-55 checksummed (mixed-case) form from your wallet if it offers one: an all-lowercase or all-uppercase address carries no checksum, so a single mistyped character cannot be detected and payments would go to the wrong address.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
			}
			if ( 'solana' === $network_id ) {
				$address_description .= ' ' . __( 'Solana addresses have no checksum: a single mistyped character is still a valid-looking address, just a different one. Paste, never retype, and compare the full address against your wallet after saving.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
				// Verification derives the USDT associated token account
				// (ATA) from the wallet owner address; an ATA pasted here
				// would derive a different account and never match.
				$address_description .= ' ' . __( 'Solana: enter your wallet (owner) address, NOT your USDT token account / associated token account (ATA) address. Verification derives the USDT ATA from the owner address, so payments to an ATA entered here cannot be credited automatically. Saving (including re-saving the same address) and importing check the candidate address on-chain (best effort), and a stored or USDTPAY_ADDRESSES constant address is re-checked periodically in admin/cron context (never during a customer checkout): the address is sent to the public Solana endpoints api.mainnet-beta.solana.com and solana-rpc.publicnode.com. A definitive SPL token account is rejected/disabled; if the check cannot decide, a persistent admin warning is shown and you must verify it is the owner address yourself.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
			}
			if ( 'ton' === $network_id ) {
				// Verification derives the USDT jetton wallet from the
				// owner address + jetton master; the jetton wallet itself
				// pasted here would derive a different account.
				$address_description .= ' ' . __( 'TON: enter your wallet (owner) address, NOT your USDT jetton wallet address. Verification asks Toncenter for incoming jetton transfers to this owner address and does not verify the receiving jetton wallet itself, so payments to a jetton wallet entered here cannot be credited automatically. Saving (including re-saving the same address) and importing check the candidate address on-chain (best effort), and a stored or USDTPAY_ADDRESSES constant address is re-checked periodically in admin/cron context (never during a customer checkout): the address is sent to toncenter.com. A definitive jetton wallet (USDT or any other jetton) is rejected/disabled; if the check cannot decide, a persistent admin warning is shown and you must verify it is the owner address yourself.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
			}
			$placeholders = array(
				'tron'   => __( 'T... (34 characters, starts with T)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'evm'    => __( '0x... (42 characters, starts with 0x)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'solana' => __( 'Wallet owner address (base58, no 0x)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'ton'    => __( 'UQ... / EQ... (wallet owner address)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			);
			$this->form_fields[ $network_id . '_address' ] = array(
				/* translators: %s: network label */
				'title'             => sprintf( __( 'USDT wallet — %s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), $network['label'] ),
				'type'              => 'text',
				'description'       => $address_description,
				'default'           => '',
				'placeholder'       => isset( $placeholders[ $network['address_type'] ] ) ? $placeholders[ $network['address_type'] ] : '',
				// Issuer status (native vs USDT0/bridged) must be visible, not hidden in a tooltip.
				'desc_tip'          => false,
				'custom_attributes' => $addresses_readonly ? array( 'readonly' => 'readonly' ) : array(),
			);
		}
		$this->form_fields = array_merge(
			$this->form_fields,
			array(
			'confirmations' => array(
				'title'             => __( 'Minimum confirmations', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'type'              => 'number',
				'description'       => __( 'Blocks required before an order is marked paid (1-100). Each network also has a built-in finality floor this setting cannot lower (for example Ethereum 12 blocks, TRON 19 plus a solidified receipt, Solana a finalized transaction), so a low value here does not make every network confirm that fast. The defaults are fine to start with.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'default'           => '3',
				'custom_attributes' => array(
					'min'  => '1',
					'max'  => '100',
					'step' => '1',
				),
			),
			'expiry_hours'  => array(
				'title'             => __( 'Payment window (hours)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'type'              => 'number',
				'description'       => __( 'Unpaid orders are cancelled after this many hours (1–720).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'default'           => '24',
				'custom_attributes' => array(
					'min'  => '1',
					'max'  => '720',
					'step' => '1',
				),
			),
			'adjustment_type' => array(
				'title'   => __( 'Crypto price adjustment', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'type'    => 'select',
				'options' => array(
					'none'    => _x( 'None', 'amount adjustment', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					'percent' => __( 'Percentage markup/discount', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					'fixed'   => __( 'Fixed markup/discount (USDT)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				),
				'default' => 'none',
			),
			'adjustment_value' => array(
				'title'       => __( 'Adjustment value', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Positive adds a markup, negative gives a discount. Example: -2 for 2% off with percent, or 0.50 fixed. A comma decimal separator is accepted (0,50), except a comma followed by exactly three digits (1,000), which is ambiguous with a thousands separator and is refused: write 1.000 or 1000. Percent must be above -100 and at most 1000; fixed must be between -1000000 and 1000000. Amounts are calculated to 6 decimal places and a unique fraction of a cent is added per order. If the adjustment would make an order total zero or negative, checkout is refused instead of charging a minimum amount.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'default'     => '0',
				'desc_tip'    => false,
			),
			'final_status' => array(
				'title'   => __( 'Order status after verified payment', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'type'    => 'select',
				'options' => array(
					'processing' => __( 'Processing (WooCommerce default)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					'completed'  => _x( 'Completed', 'order status', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					'on-hold'    => __( 'On hold (manual review)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				),
				'default' => 'processing',
			),
			'test_mode' => array(
				'title'       => __( 'Test mode', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Enable test mode (test orders are completed with a random per-order token generated by an admin in the order meta box, without any real payment)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'description' => __( 'For setup testing only. The word "test" is never accepted as a transaction ID: an admin must generate a random, single-use token for each test order from its meta box and submit that token as the transaction ID. Each token expires after 2 hours, test mode switches itself off 2 hours after being enabled, and switching it off invalidates any tokens already issued. Never leave test mode on in a live store.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'default'     => 'no',
			),
			'instructions'  => array(
				'title'       => __( 'Extra instructions', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'Optional extra text shown with the payment instructions. Placeholders: {amount} {network} {address} {order_id} {contract} {issuer}. Placeholder values are always escaped as plain text. Changing this text emails the site admin, and it cannot be changed while USDTPAY_LOCK_ADDRESSES is on.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'default'     => '',
			),
			'show_fee_estimate' => array(
				'title'       => __( 'Estimated network fee', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Show the estimated network fee in the payment box (EVM networks)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'description' => __( 'When on, rendering the payment box may query that network\'s public endpoints for the gas price (cached for 60 seconds, then served stale and labelled recent for up to 300 seconds; no address, amount or TXID is sent). When off, no fee-estimate requests are made and the box shows generic fee wording instead.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'default'     => 'yes',
				'desc_tip'    => false,
			),
			'trust_wallet_link' => array(
				'title'       => __( 'Trust Wallet link (TRON)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Show the Trust Wallet link/QR for TRON payments', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'description' => __( 'When on, the TRON payment box shows a link.trustwallet.com link and QR carrying the store address, exact amount and token contract; a customer who clicks or scans it exposes their IP address and browser user-agent to Trust Wallet. When off, TRON customers copy the address and amount manually and no Trust Wallet URL is shown. The assisted-refund link an admin explicitly requests is not affected.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'default'     => 'yes',
				'desc_tip'    => false,
			),
			'trongrid_api_key' => array(
				'title'       => __( 'TronGrid API key (optional)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'Optional. Without a key, TRON verification uses the keyless TronGrid limit and may be rate-limited (HTTP 429) on busy stores. If set, the key is stored in plain text in the database (gateway settings) and sent only to api.trongrid.io (TRON verification and the RPC health check) as the TRON-PRO-API-KEY header; it is never sent to any other endpoint, never shown at checkout, in this settings form or in REST responses (shown only as "set, hidden"), and settings-change alert emails only say that it changed, never the value. The usdtpay_trongrid_api_key filter and the USDTPAY_TRONGRID_API_KEY constant in wp-config.php take precedence over this field. Leave the field empty to keep the current key; type a new key to replace it; tick "Clear the TronGrid API key" below to remove it (via REST, send trongrid_api_key_clear as yes). Clearing is always allowed, even while settings are locked.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'default'     => '',
				'desc_tip'    => false,
			),
			'trongrid_api_key_clear' => array(
				'title'       => __( 'Clear TronGrid API key', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Clear the TronGrid API key on save (the key field above is never shown; leaving it empty keeps the current key)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'description' => __( 'One-shot action: ticking this and saving removes the stored key. It is never stored as ticked.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'default'     => 'no',
				'desc_tip'    => false,
			),
			)
		);
		if ( self::settings_locked() ) {
			// Visual half of the lock (the validators are the real guard):
			// everything that moves money or text next to the address.
			foreach ( array( 'title', 'description', 'instructions', 'adjustment_type', 'adjustment_value', 'final_status', 'confirmations', 'expiry_hours' ) as $locked_key ) {
				if ( isset( $this->form_fields[ $locked_key ] ) ) {
					$attrs = isset( $this->form_fields[ $locked_key ]['custom_attributes'] ) && is_array( $this->form_fields[ $locked_key ]['custom_attributes'] )
						? $this->form_fields[ $locked_key ]['custom_attributes'] : array();
					$attrs['readonly'] = 'readonly';
					$this->form_fields[ $locked_key ]['custom_attributes'] = $attrs;
				}
			}
		}
	}

	/**
	 * Why a submitted wallet address was rejected, in merchant terms.
	 *
	 * Only confident diagnoses are named (token contract pasted,
	 * address of another family, broken EIP-55 checksum); anything
	 * else falls back to the expected format for the network. The
	 * caller keeps the "not saved; previous value kept" sentence.
	 *
	 * @param string $network_id Network the address was entered for.
	 * @param string $value      Submitted address.
	 * @return string Diagnosis sentence, or '' when unsure.
	 */
	private static function address_rejection_hint( $network_id, $value ) {
		$network = USDTPay_Networks::get( $network_id );
		$type    = null !== $network && isset( $network['address_type'] ) ? $network['address_type'] : '';
		// The token contract/mint/master of any supported network,
		// pasted instead of the merchant's own wallet. It is printed
		// next to the field, so this is the most likely paste error.
		foreach ( USDTPay_Networks::all() as $candidate_id => $candidate ) {
			$contract = isset( $candidate['contract'] ) ? (string) $candidate['contract'] : '';
			if ( '' === $contract ) {
				continue;
			}
			$same = false;
			if ( 'evm' === $candidate['address_type'] ) {
				$same = 0 === strcasecmp( $value, $contract );
			} elseif ( 'tron' === $candidate['address_type'] ) {
				$same = USDTPay_Validator::tron_address_normalize( $value ) === $contract;
			} elseif ( 'ton' === $candidate['address_type'] ) {
				$raw  = USDTPay_Validator::ton_address_to_raw( $value );
				$same = '' !== $raw && $raw === USDTPay_Validator::ton_address_to_raw( $contract );
			} else {
				$same = $value === $contract;
			}
			if ( $same ) {
				return sprintf(
					/* translators: %s: network label of the pasted token contract */
					__( 'That is the USDT token contract on %s, not your wallet: paste the address of your own wallet instead.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					self::network_label( $candidate_id )
				);
			}
		}
		$is_evm_shape  = 1 === preg_match( '/^0[xX][0-9a-fA-F]{40}$/', $value );
		$is_tron_valid = USDTPay_Networks::is_valid_address( 'trc20', $value );
		if ( 'evm' === $type && $is_evm_shape ) {
			$hex = substr( $value, 2 );
			if ( 1 === preg_match( '/[a-f]/', $hex ) && 1 === preg_match( '/[A-F]/', $hex ) ) {
				return __( 'It looks like an EVM address but its mixed-case (EIP-55) checksum does not check out: copy the whole address again from your wallet without changing any letter case.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
			}
			return __( 'That address cannot be used as a merchant wallet on this network (for example a zero, burn, system or token-contract address). Paste your own wallet address.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		if ( 'evm' !== $type && $is_evm_shape ) {
			return __( 'That looks like an EVM (0x...) address, which does not belong on this network. Paste the wallet address for this network, or put that address in an EVM network field.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		if ( 'tron' !== $type && $is_tron_valid ) {
			return __( 'That looks like a TRON (T...) address, which does not belong on this network. Paste the wallet address for this network, or put that address in the TRON field.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		if ( 'solana' !== $type && USDTPay_Networks::is_valid_address( 'solana', $value ) ) {
			return __( 'That looks like a Solana address, which does not belong on this network. Paste the wallet address for this network, or put that address in the Solana field.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		if ( 'ton' !== $type && USDTPay_Networks::is_valid_address( 'ton', $value ) ) {
			return __( 'That looks like a TON address, which does not belong on this network. Paste the wallet address for this network, or put that address in the TON field.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		$formats = array(
			'tron'   => __( 'Expected format: a TRON address starting with T (34 characters).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'evm'    => __( 'Expected format: an EVM address starting with 0x (42 characters), ideally the mixed-case checksummed form from your wallet.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'solana' => __( 'Expected format: your Solana wallet (owner) address in base58, with no 0x prefix.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'ton'    => __( 'Expected format: your TON wallet (owner) address, usually starting with UQ or EQ.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
		);
		return isset( $formats[ $type ] ) ? $formats[ $type ] : '';
	}

	/**
	 * Validate a network address setting on save; invalid values are rejected.
	 *
	 * @param string $network_id Network id.
	 * @param string $value      Submitted value.
	 * @return string
	 */
	private function validate_network_address( $network_id, $value ) {
		$old       = (string) $this->get_option( $network_id . '_address', '' );
		$submitted = is_string( $value ) ? trim( wc_clean( wp_unslash( $value ) ) ) : null;
		if ( self::addresses_constant_defined() ) {
			// The constant is the only source of truth. Never persist a shadow
			// copy in the database: it would silently become the live address
			// if the constant were removed or broken. Clear any stored value.
			if ( null === $submitted || ( '' !== $submitted && $submitted !== $old ) ) {
				$this->add_settings_error( __( 'Wallet addresses are defined by the USDTPAY_ADDRESSES constant in wp-config.php, so the address fields were not saved and any stored copies were cleared. Change the constant to change an address.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			}
			return '';
		}
		if ( self::settings_locked() ) {
			if ( null === $submitted || $submitted !== trim( $old ) ) {
				$this->add_settings_error( __( 'Wallet addresses are locked by the USDTPAY_LOCK_ADDRESSES constant in wp-config.php. The submitted address change was NOT saved; the previous address is still the one being charged to.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			}
			return $old;
		}
		if ( null === $submitted ) {
			$this->add_settings_error( __( 'A wallet address was submitted in an invalid format and was not saved.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return $old;
		}
		$value = $submitted;
		if ( '' !== $value && ! USDTPay_Networks::is_valid_address( $network_id, $value ) ) {
			$network = USDTPay_Networks::get( $network_id );
			$message = sprintf(
				/* translators: %s: network label */
				__( 'The wallet address for %s is not valid for that network. It was not saved; the previous value was kept.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				null !== $network ? $network['label'] : $network_id
			);
			$hint = self::address_rejection_hint( $network_id, $value );
			if ( '' !== $hint ) {
				$message .= ' ' . $hint;
			}
			$this->add_settings_error( $message );
			return $old;
		}
		// Solana/TON owner-vs-token-account cannot be decided from the
		// address format: an ATA / jetton wallet pasted as the owner
		// derives a different (nested) account and funds can be stranded
		// there. Check on EVERY save of a non-empty value, including
		// re-saving the same value (a bad address stored before this
		// check existed must not sail through a title-only save): a
		// changed value is checked fresh, an unchanged value through the
		// transient cache so unrelated saves do not launch RPCs. Reject
		// only on a definitive token-account verdict, keeping the
		// previous address like any other invalid value (R4-INT-04);
		// clear only when there is no sound previous address to keep
		// (unchanged re-save of the bad address itself, no previous
		// value, or a previous value already known to be a token
		// account). Save with a loud warning on 'unknown'; never block
		// on RPC outage.
		if ( '' !== $value && in_array( $network_id, array( 'solana', 'ton' ), true ) ) {
			$changed = self::canonical_address( $network_id, $value ) !== self::canonical_address( $network_id, trim( $old ) );
			// Verdict source, cheapest first: the pre-check done
			// before the settings lock (classic save), a definitive
			// signed cache entry (import preview/confirm reuse), the
			// cache for an unchanged address, and only then a fresh
			// RPC round inside the shared deadline when one is set
			// (REST update: Solana+TON share one budget).
			$precheck_key = $network_id . '|' . self::canonical_address( $network_id, $value );
			if ( isset( self::$owner_prechecked[ $precheck_key ] ) ) {
				$verdict = self::$owner_prechecked[ $precheck_key ];
			} elseif ( ! $changed ) {
				$verdict = self::token_account_verdict_cached( $network_id, $value, self::$owner_check_deadline );
			} else {
				$cached_verdict = self::owner_verdict_cache_read( $network_id, $value );
				if ( in_array( $cached_verdict, array( 'ok', 'token_account' ), true ) ) {
					$verdict = $cached_verdict;
				} else {
					$verdict = self::token_account_verdict( $network_id, $value, self::$owner_check_deadline );
					self::cache_token_account_verdict( $network_id, $value, $verdict );
				}
			}
			if ( 'token_account' === $verdict ) {
				// Keep a sound previous address (classic save and REST
				// share this validator): rejecting the new ATA/jetton
				// wallet must not silently disable a working network.
				$keep_previous = $changed && '' !== trim( $old )
					&& USDTPay_Networks::is_valid_address( $network_id, trim( $old ) )
					&& 'token_account' !== self::token_account_verdict_cache_only( $network_id, trim( $old ) );
				if ( $keep_previous ) {
					$this->add_settings_error(
						'solana' === $network_id
							? __( 'The Solana address was NOT saved; the previous address was kept: on-chain the submitted address is an SPL token account (associated token account / ATA), not a wallet (owner) address. Enter the wallet owner address instead; verification derives the USDT ATA from the owner, so payments to an ATA entered here can be stranded in a nested account.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
							: __( 'The TON address was NOT saved; the previous address was kept: on-chain the submitted address is a USDT jetton wallet, not a wallet (owner) address. Enter the wallet owner address instead; verification looks up incoming transfers by owner address without verifying the receiving jetton wallet, so payments to a jetton wallet entered here can be stranded in a nested account.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
					);
					return $old;
				}
				$this->add_settings_error(
					'solana' === $network_id
						? __( 'The Solana address was NOT saved and the network was cleared: on-chain it is an SPL token account (associated token account / ATA), not a wallet (owner) address. Enter the wallet owner address instead; verification derives the USDT ATA from the owner, so payments to an ATA entered here can be stranded in a nested account.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
						: __( 'The TON address was NOT saved and the network was cleared: on-chain it is a USDT jetton wallet, not a wallet (owner) address. Enter the wallet owner address instead; verification looks up incoming transfers by owner address without verifying the receiving jetton wallet, so payments to a jetton wallet entered here can be stranded in a nested account.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
				);
				return '';
			}
			if ( 'unknown' === $verdict ) {
				$off_curve = 'solana' === $network_id
					&& method_exists( 'USDTPay_Validator', 'solana_address_on_curve' )
					&& false === USDTPay_Validator::solana_address_on_curve( $value );
				$this->add_settings_message(
					$off_curve
						? __( 'Warning: the Solana address could not be confirmed on-chain and it is off the ed25519 curve, like a program-derived account (every ATA is one) rather than a normal wallet keypair. It stays configured, but verify very carefully that it is the wallet owner address before accepting payments.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
						: ( 'solana' === $network_id
						? __( 'Warning: the Solana address could not be checked on-chain to confirm it is a wallet (owner) address and not an SPL token account / associated token account (ATA). It stays configured, but verify it is the owner address before accepting payments: an ATA entered here can strand funds in a nested account.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
						: __( 'Warning: the TON address could not be checked on-chain to confirm it is a wallet (owner) address and not a USDT jetton wallet. It stays configured, but verify it is the owner address before accepting payments: a jetton wallet entered here can strand funds in a nested account.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) )
				);
			}
		}
		// Canonical stored form for TRON is base58check (T...): the
		// hex form (41... / 0x41...) is accepted as input but never
		// stored or shown to customers, who expect the T... address
		// their wallet displays.
		if ( 'trc20' === $network_id && '' !== $value ) {
			$canonical = USDTPay_Validator::tron_address_normalize( $value );
			if ( '' !== $canonical ) {
				$value = $canonical;
			}
		}
		// No-checksum warnings, only when the address actually
		// changes (re-saving unrelated settings must not nag):
		// Solana base58 has no checksum at all, and a uniform-case
		// EVM address has no EIP-55 checksum. A typo in either is
		// a valid-looking address belonging to nobody here.
		if ( '' !== $value
			&& self::canonical_address( $network_id, $value ) !== self::canonical_address( $network_id, trim( $old ) ) ) {
			if ( 'solana' === $network_id ) {
				$this->add_settings_message( __( 'Warning: Solana addresses have no checksum, so a mistyped character cannot be detected. Compare the saved Solana address character by character against your wallet before accepting payments.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			} elseif ( in_array( $network_id, array( 'bep20', 'ethereum', 'polygon', 'arbitrum', 'base' ), true )
				&& 1 === preg_match( '/^0[xX][0-9a-fA-F]{40}$/', $value )
				&& ! ( 1 === preg_match( '/[a-f]/', substr( $value, 2 ) ) && 1 === preg_match( '/[A-F]/', substr( $value, 2 ) ) ) ) {
				$this->add_settings_message( sprintf(
					/* translators: %s: network label */
					__( 'Warning: the %s address was saved in uniform case, which carries no EIP-55 checksum, so a mistyped character cannot be detected. Compare it character by character against your wallet, or paste the checksummed mixed-case form instead.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					self::network_label( $network_id )
				) );
			}
		}
		return $value;
	}

	/**
	 * Save gateway settings under the same lock the address importer
	 * uses ('usdtpay_settings_import'), so a settings save and an import
	 * confirm can never interleave their read-modify-write of the
	 * settings option and silently drop each other's addresses. The
	 * lock helper is re-entrant within one process, and nothing in the
	 * parent save re-enters this method, so there is no deadlock; the
	 * lock is always released, including on error. Without the helper
	 * (main file not loaded) saving proceeds as before. On lock
	 * timeout nothing is saved and the merchant is told to retry.
	 *
	 * @return bool Whether the settings were saved.
	 */
	public function process_admin_options() {
		self::$settings_save_errors   = 0;
		self::$settings_save_warnings = 0;
		// Owner checks walk RPC endpoints: run them BEFORE taking
		// the settings lock so a hung RPC cannot hold the lock (and
		// stall a concurrent import) for seconds. The validators
		// under the lock consume these pre-checked verdicts.
		$this->precheck_owner_verdicts_from_post();
		if ( ! function_exists( 'usdtpay_acquire_lock' ) ) {
			try {
				$saved = parent::process_admin_options();
				$this->report_partial_save();
				return $saved;
			} finally {
				self::$owner_prechecked = array();
			}
		}
		try {
			$locked = (bool) usdtpay_acquire_lock( 'usdtpay_settings_import', 5 );
		} catch ( Throwable $e ) {
			$locked = false;
		}
		if ( ! $locked ) {
			$this->add_settings_error( __( 'Another settings change or address import is in progress, so these settings were NOT saved. Wait a moment and save again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return false;
		}
		try {
			$saved = parent::process_admin_options();
			$this->report_partial_save();
			return $saved;
		} finally {
			self::$owner_prechecked = array();
			if ( function_exists( 'usdtpay_release_lock' ) ) {
				usdtpay_release_lock( 'usdtpay_settings_import' );
			}
		}
	}

	/**
	 * After a classic settings save that rejected some fields, say
	 * plainly that the save was PARTIAL. WooCommerce suppresses its
	 * "settings saved" message whenever any error exists, so without
	 * this the merchant cannot tell "nothing saved" from "everything
	 * except the fields named above saved" — and may re-enter (or
	 * trust) the wrong values. Error-styled on purpose: a message
	 * would be suppressed by the very errors it summarises.
	 */
	private function report_partial_save() {
		if ( self::$settings_save_errors < 1 ) {
			return;
		}
		$errors   = self::$settings_save_errors;
		$warnings = self::$settings_save_warnings;
		// Count first, then report: the summary itself is an error
		// and must not inflate its own count.
		self::$settings_save_errors   = 0;
		self::$settings_save_warnings = 0;
		$this->add_settings_error( sprintf(
			/* translators: 1: number of rejected changes, 2: number of warnings */
			_n( 'Partial save: %1$d submitted change was NOT saved (see the error above); every other setting in this form WAS saved. Warnings shown: %2$d.', 'Partial save: %1$d submitted changes were NOT saved (see the errors above); every other setting in this form WAS saved. Warnings shown: %2$d.', $errors, 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			$errors,
			$warnings
		) );
	}

	/**
	 * Pre-check submitted Solana/TON addresses before the settings
	 * lock: a changed address gets a fresh verdict, an unchanged one
	 * the cached verdict (refreshing it here, outside the lock, on a
	 * cache miss). Skipped entirely when the constant/lock already
	 * decides the outcome without RPC.
	 */
	private function precheck_owner_verdicts_from_post() {
		self::$owner_prechecked = array();
		if ( self::settings_locked() || self::addresses_constant_defined() ) {
			return;
		}
		foreach ( array( 'solana', 'ton' ) as $network_id ) {
			$field_key = 'woocommerce_usdtpay_' . $network_id . '_address';
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the settings nonce before this hook; read-only pre-check.
			$raw_value = isset( $_POST[ $field_key ] ) ? wp_unslash( $_POST[ $field_key ] ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- type-checked next, sanitized below.
			if ( ! is_string( $raw_value ) ) {
				continue;
			}
			$value = trim( wc_clean( $raw_value ) );
			if ( '' === $value || ! USDTPay_Networks::is_valid_address( $network_id, $value ) ) {
				continue;
			}
			$old     = (string) $this->get_option( $network_id . '_address', '' );
			$changed = self::canonical_address( $network_id, $value ) !== self::canonical_address( $network_id, trim( $old ) );
			if ( $changed ) {
				$cached_verdict = self::owner_verdict_cache_read( $network_id, $value );
				if ( in_array( $cached_verdict, array( 'ok', 'token_account' ), true ) ) {
					$verdict = $cached_verdict;
				} else {
					$verdict = self::token_account_verdict( $network_id, $value );
					self::cache_token_account_verdict( $network_id, $value, $verdict );
				}
			} else {
				$verdict = self::token_account_verdict_cached( $network_id, $value );
			}
			self::$owner_prechecked[ $network_id . '|' . self::canonical_address( $network_id, $value ) ] = $verdict;
		}
	}

	/**
	 * Whether an address is a token account instead of a wallet owner.
	 *
	 * Fail-safe tri-state, shared with the address importer (which calls
	 * this BEFORE taking the settings lock): 'token_account' only on a
	 * definitive on-chain answer, 'ok' only on definitive proof of a
	 * non-token owner, 'unknown' on any doubt (transport/parse failure,
	 * endpoint disagreement, missing account, malformed rows). Callers
	 * reject/disable only 'token_account' and warn on 'unknown', so an
	 * RPC outage never blocks saving. Fresh (uncached); the cached
	 * wrapper below serves re-save/admin/cron checks, and checkout
	 * reads the cache only (token_account_verdict_cache_only()).
	 *
	 * @param string     $network_id solana|ton (others: 'unknown').
	 * @param string     $address    Candidate owner address.
	 * @param float|null $deadline   Shared overall budget (microtime);
	 *                               defaults to 4s from now.
	 * @return string token_account|ok|unknown
	 */
	public static function token_account_verdict( $network_id, $address, $deadline = null ) {
		if ( ! is_string( $network_id ) || ! is_string( $address )
			|| ! in_array( $network_id, array( 'solana', 'ton' ), true ) ) {
			return 'unknown';
		}
		$config = USDTPay_Networks::get( $network_id );
		if ( null === $config || ! isset( $config['rpcs'] ) || ! is_array( $config['rpcs'] )
			|| array() === $config['rpcs'] || ! USDTPay_Networks::is_valid_address( $network_id, trim( $address ) ) ) {
			return 'unknown';
		}
		if ( ! is_numeric( $deadline ) ) {
			$deadline = microtime( true ) + 4.0;
		}
		// Never let a caller-supplied deadline extend one verdict
		// beyond the usual 4s budget.
		$deadline = min( (float) $deadline, microtime( true ) + 4.0 );
		try {
			return 'solana' === $network_id
				? self::solana_token_account_verdict( $config, trim( $address ), $deadline )
				: self::ton_jetton_wallet_verdict( $config, trim( $address ), $deadline );
		} catch ( Throwable $e ) {
			return 'unknown';
		}
	}

	/**
	 * Transient cache key for an owner verdict, by hash of the
	 * canonical address (the address itself is not stored in the key).
	 *
	 * @param string $network_id Network id.
	 * @param string $address    Candidate address.
	 * @return string
	 */
	private static function owner_verdict_cache_key( $network_id, $address ) {
		return 'usdtpay_owner_' . substr( hash( 'sha256', $network_id . '|' . self::canonical_address( $network_id, $address ) ), 0, 32 );
	}

	/**
	 * Signature over a cached verdict, keyed with the site salt when
	 * WordPress provides one, so a seeded/poisoned transient cannot
	 * mint a trusted 'ok' for a token account. If wp_salt() exists
	 * but yields nothing the signature is '' and readers fail
	 * closed; only with no wp_salt() at all (unit tests) is it a
	 * plain hash. A legacy plain-string 'ok' is never honoured.
	 *
	 * @param string $network_id Network id.
	 * @param string $address    Candidate address.
	 * @param string $verdict    Verdict.
	 * @param int    $expires    Expiry timestamp stored with it.
	 * @return string
	 */
	private static function owner_verdict_signature( $network_id, $address, $verdict, $expires ) {
		$payload = $network_id . '|' . self::canonical_address( $network_id, $address ) . '|' . $verdict . '|' . (int) $expires;
		if ( function_exists( 'wp_salt' ) ) {
			try {
				$salt = wp_salt();
			} catch ( Throwable $e ) {
				$salt = '';
			}
			if ( is_string( $salt ) && '' !== $salt ) {
				return hash_hmac( 'sha256', $payload, $salt );
			}
			// wp_salt() exists but yields nothing: the site secret
			// is broken, so NO signature can be trusted. Return ''
			// and let readers fail closed (never honour 'ok')
			// instead of falling back to a public hash anyone who
			// can seed a transient can compute.
			return '';
		}
		// No wp_salt() at all (unit tests / non-WP harness): plain
		// hash keeps the shape enforced there; a legacy plain 'ok'
		// is still never honoured.
		return hash( 'sha256', 'usdtpay-owner|' . $payload );
	}

	/**
	 * Store an owner verdict in the transient cache, signed.
	 * Definitive verdicts (ok/token_account) are stable for a day — a
	 * token account does not become a wallet; 'unknown' retries
	 * within the hour so a recovered RPC re-decides soon.
	 *
	 * @param string $network_id Network id.
	 * @param string $address    Candidate address.
	 * @param string $verdict    token_account|ok|unknown.
	 */
	private static function cache_token_account_verdict( $network_id, $address, $verdict ) {
		if ( ! in_array( $verdict, array( 'token_account', 'ok', 'unknown' ), true ) ) {
			return;
		}
		self::$owner_verdict_memo[ $network_id . '|' . self::canonical_address( $network_id, $address ) ] = array(
			'v'     => $verdict,
			'fresh' => true,
		);
		if ( function_exists( 'set_transient' ) ) {
			$ttl     = 'unknown' === $verdict ? 3600 : 86400;
			$expires = time() + $ttl;
			set_transient(
				self::owner_verdict_cache_key( $network_id, $address ),
				array(
					'v'   => $verdict,
					'exp' => $expires,
					'h'   => self::owner_verdict_signature( $network_id, $address, $verdict, $expires ),
				),
				$ttl
			);
		}
	}

	/**
	 * Read a cached owner verdict WITHOUT any RPC, with freshness.
	 *
	 * Returns array{v:string|null,fresh:bool}: 'v' is the honoured
	 * verdict for checkout (null = no trustworthy entry), 'fresh'
	 * says whether admin/cron refresh may skip it. A legacy
	 * plain-string 'token_account'/'unknown' and a signed but
	 * expired 'token_account' are honoured for checkout
	 * (fail-closed / warn-only) but are NOT fresh: refresh
	 * re-decides them and rewrites a signed entry, so a legacy
	 * 'unknown' with a long transient TTL cannot suppress
	 * re-checking forever. A legacy plain 'ok' is never honoured,
	 * because that is exactly the value a poisoned transient
	 * would seed; neither is an 'ok' whose signature cannot be
	 * verified (broken/empty site salt).
	 *
	 * Cost is bounded: the canonical key is read first (the hot
	 * path is one read), legacy keys only on a miss and only for
	 * pure address forms (canonical, entered form, TON raw/EQ/UQ
	 * in each pure alphabet, TRON hex/base58) — never the full
	 * hybrid enumeration, whose miss here is safe ('unknown' +
	 * refresh) unlike the amount reservation. The result, hit or
	 * miss, is memoized for the request; a later write in the
	 * same request replaces the memo.
	 *
	 * @param string $network_id Network id.
	 * @param string $address    Candidate address.
	 * @return array{v:string|null,fresh:bool}
	 */
	private static function owner_verdict_cache_read_meta( $network_id, $address, $bypass_memo = false ) {
		$miss = array(
			'v'     => null,
			'fresh' => false,
		);
		if ( ! is_string( $network_id ) || ! is_string( $address )
			|| ! in_array( $network_id, array( 'solana', 'ton' ), true ) ) {
			return $miss;
		}
		$memo_key = $network_id . '|' . self::canonical_address( $network_id, $address );
		if ( ! $bypass_memo && array_key_exists( $memo_key, self::$owner_verdict_memo ) ) {
			$memo = self::$owner_verdict_memo[ $memo_key ];
			// Tolerate a plain-string memo (older in-request write).
			return is_array( $memo ) ? $memo : array(
				'v'     => $memo,
				'fresh' => true,
			);
		}
		if ( ! function_exists( 'get_transient' ) ) {
			self::$owner_verdict_memo[ $memo_key ] = $miss;
			return $miss;
		}
		$keys = array( self::owner_verdict_cache_key( $network_id, $address ) );
		// Legacy keys hashed under a pre-canonical PURE form only.
		if ( method_exists( 'USDTPay_Validator', 'address_forms' ) ) {
			foreach ( USDTPay_Validator::address_forms( $network_id, trim( $address ) ) as $form ) {
				if ( ! is_string( $form ) || '' === $form ) {
					continue;
				}
				// Hybrid TON friendly forms mix the standard (+/)
				// and url-safe (-_) alphabets; enumerating them
				// here cost up to 512 transient reads per render
				// for an address with many special chars.
				if ( 1 === preg_match( '/[+\/]/', $form ) && 1 === preg_match( '/[-_]/', $form ) ) {
					continue;
				}
				$legacy_key = 'usdtpay_owner_' . substr( hash( 'sha256', $network_id . '|' . $form ), 0, 32 );
				if ( ! in_array( $legacy_key, $keys, true ) ) {
					$keys[] = $legacy_key;
				}
			}
		}
		$stale = null;
		foreach ( $keys as $key ) {
			$cached = get_transient( $key );
			if ( is_string( $cached ) && in_array( $cached, array( 'token_account', 'unknown' ), true ) ) {
				// Legacy unsigned: honoured, never fresh. A
				// definitive stale entry outranks a later key's
				// 'unknown', so keep scanning for token_account.
				if ( 'token_account' === $cached ) {
					$result = array(
						'v'     => 'token_account',
						'fresh' => false,
					);
					self::$owner_verdict_memo[ $memo_key ] = $result;
					return $result;
				}
				$stale = null === $stale ? $cached : $stale;
				continue;
			}
			if ( ! is_array( $cached ) || ! isset( $cached['v'], $cached['exp'], $cached['h'] )
				|| ! in_array( $cached['v'], array( 'token_account', 'ok', 'unknown' ), true )
				|| ! is_int( $cached['exp'] ) || ! is_string( $cached['h'] ) ) {
				continue;
			}
			$signature = self::owner_verdict_signature( $network_id, $address, $cached['v'], $cached['exp'] );
			$signed    = '' !== $signature && '' !== $cached['h'] && hash_equals( $signature, $cached['h'] );
			if ( ! $signed ) {
				// Unverifiable signature (poisoned entry or broken
				// salt): 'ok' is never honoured; token_account /
				// unknown stay honoured-but-stale (fail-closed /
				// warn-only) and refresh re-decides them.
				if ( 'token_account' === $cached['v'] ) {
					$result = array(
						'v'     => 'token_account',
						'fresh' => false,
					);
					self::$owner_verdict_memo[ $memo_key ] = $result;
					return $result;
				}
				if ( 'unknown' === $cached['v'] ) {
					$stale = null === $stale ? 'unknown' : $stale;
				}
				continue;
			}
			// Expiry must be a plausible own-write value: not
			// stretched far beyond the 24h definitive TTL. An
			// expired signed token_account stays honoured
			// (definitive disable) but is stale, so refresh
			// re-confirms it instead of trusting it forever.
			if ( $cached['exp'] <= time() || $cached['exp'] > time() + 86400 + 300 ) {
				if ( 'token_account' === $cached['v'] && $cached['exp'] <= time() ) {
					$result = array(
						'v'     => 'token_account',
						'fresh' => false,
					);
					self::$owner_verdict_memo[ $memo_key ] = $result;
					return $result;
				}
				continue;
			}
			$result = array(
				'v'     => $cached['v'],
				'fresh' => true,
			);
			self::$owner_verdict_memo[ $memo_key ] = $result;
			return $result;
		}
		$result = null !== $stale
			? array(
				'v'     => $stale,
				'fresh' => false,
			)
			: $miss;
		self::$owner_verdict_memo[ $memo_key ] = $result;
		return $result;
	}

	/**
	 * Cached owner verdict or null (see
	 * owner_verdict_cache_read_meta() for freshness semantics).
	 *
	 * @param string $network_id Network id.
	 * @param string $address    Candidate address.
	 * @return string|null token_account|ok|unknown|null
	 */
	private static function owner_verdict_cache_read( $network_id, $address ) {
		$meta = self::owner_verdict_cache_read_meta( $network_id, $address );
		return $meta['v'];
	}

	/**
	 * Cache-only owner verdict for checkout/visitor paths and for
	 * the address importer warning on an unchanged stored address:
	 * never launches RPC. 'unknown' covers missing/stale/untrusted
	 * cache, so callers warn (importer/admin) or keep the network
	 * active (checkout) until an admin/cron refresh decides; only a
	 * definitive cached 'token_account' disables.
	 *
	 * @param string $network_id Network id.
	 * @param string $address    Candidate address.
	 * @return string token_account|ok|unknown
	 */
	public static function token_account_verdict_cache_only( $network_id, $address ) {
		$verdict = self::owner_verdict_cache_read( $network_id, $address );
		return null === $verdict ? 'unknown' : $verdict;
	}

	/**
	 * Owner verdict through the transient cache (unchanged re-saves,
	 * admin/cron refresh): at most one RPC round per address per
	 * TTL. Never call this from a visitor/checkout render; those
	 * paths use token_account_verdict_cache_only(). Public so the
	 * importer/refund paths can reuse a definitive cached verdict
	 * instead of paying a fresh RPC round per step. A stale
	 * (legacy/expired) entry is re-decided here; a stale
	 * token_account is never degraded to 'unknown' by an
	 * undecided re-check (only a quorum 'ok' re-enables it).
	 *
	 * @param string     $network_id Network id.
	 * @param string     $address    Candidate address.
	 * @param float|null $deadline   Shared overall budget (microtime).
	 * @return string token_account|ok|unknown
	 */
	public static function token_account_verdict_cached( $network_id, $address, $deadline = null ) {
		$meta = self::owner_verdict_cache_read_meta( $network_id, $address );
		if ( null !== $meta['v'] && $meta['fresh'] ) {
			return $meta['v'];
		}
		$verdict = self::token_account_verdict( $network_id, $address, $deadline );
		if ( 'token_account' === $meta['v'] && 'unknown' === $verdict ) {
			$verdict = 'token_account';
		}
		self::cache_token_account_verdict( $network_id, $address, $verdict );
		return $verdict;
	}

	/**
	 * Effective Solana/TON addresses (constant when defined, else
	 * database settings), valid forms only.
	 *
	 * @return array<string,string> network => address
	 */
	private static function effective_owner_addresses() {
		$addresses = array();
		if ( self::addresses_constant_defined() ) {
			if ( ! is_array( USDTPAY_ADDRESSES ) ) {
				return $addresses;
			}
			foreach ( array( 'solana', 'ton' ) as $network_id ) {
				if ( isset( USDTPAY_ADDRESSES[ $network_id ] ) && is_string( USDTPAY_ADDRESSES[ $network_id ] )
					&& USDTPay_Networks::is_valid_address( $network_id, trim( USDTPAY_ADDRESSES[ $network_id ] ) ) ) {
					$addresses[ $network_id ] = trim( USDTPAY_ADDRESSES[ $network_id ] );
				}
			}
			return $addresses;
		}
		$settings = function_exists( 'get_option' ) ? get_option( 'woocommerce_usdtpay_settings', array() ) : array();
		if ( ! is_array( $settings ) ) {
			return $addresses;
		}
		foreach ( array( 'solana', 'ton' ) as $network_id ) {
			$stored = isset( $settings[ $network_id . '_address' ] ) && is_string( $settings[ $network_id . '_address' ] )
				? trim( $settings[ $network_id . '_address' ] ) : '';
			if ( '' !== $stored && USDTPay_Networks::is_valid_address( $network_id, $stored ) ) {
				$addresses[ $network_id ] = $stored;
			}
		}
		return $addresses;
	}

	/**
	 * Raw effective addresses by network (constant when defined,
	 * else database settings), including invalid forms, for admin
	 * diagnostics such as the 32-bit mixed-case EVM warning.
	 *
	 * @return array<string,string> network => raw address
	 */
	private static function raw_effective_addresses() {
		$addresses = array();
		if ( self::addresses_constant_defined() ) {
			if ( is_array( USDTPAY_ADDRESSES ) ) {
				foreach ( USDTPAY_ADDRESSES as $network_id => $address ) {
					if ( is_string( $network_id ) && is_string( $address ) ) {
						$addresses[ $network_id ] = trim( $address );
					}
				}
			}
			return $addresses;
		}
		$settings = function_exists( 'get_option' ) ? get_option( 'woocommerce_usdtpay_settings', array() ) : array();
		if ( is_array( $settings ) ) {
			foreach ( array_keys( USDTPay_Networks::all() ) as $network_id ) {
				$stored = isset( $settings[ $network_id . '_address' ] ) && is_string( $settings[ $network_id . '_address' ] )
					? trim( $settings[ $network_id . '_address' ] ) : '';
				if ( '' !== $stored ) {
					$addresses[ $network_id ] = $stored;
				}
			}
		}
		return $addresses;
	}

	/**
	 * Refresh stale/missing owner verdicts for the effective
	 * Solana/TON addresses, inside one shared 4s budget and a
	 * non-blocking lock when the lock helper exists, so concurrent
	 * admin/cron requests cannot herd RPC rounds. Admin/cron only:
	 * checkout never calls this.
	 *
	 * @param bool $require_lock Skip when no lock helper is loaded
	 *                           (admin_init herd guard).
	 */
	public static function refresh_owner_verdicts( $require_lock = false ) {
		// Stale = missing, legacy unsigned, expired or unverifiable:
		// honoured for checkout where fail-closed, but re-decided
		// here so no legacy entry suppresses re-checking forever.
		// Bounded by construction: at most the two effective
		// Solana/TON addresses, one shared 4s budget, one lock.
		// Runs even when the gateway is disabled (callers gate on
		// admin capability / cron), so a token account saved while
		// disabled is decided and warned about BEFORE enabling,
		// instead of selling as 'unknown' after a direct enable.
		$stale = array();
		foreach ( self::effective_owner_addresses() as $network_id => $address ) {
			$meta = self::owner_verdict_cache_read_meta( $network_id, $address );
			if ( ! $meta['fresh'] ) {
				$stale[ $network_id ] = array( $address, $meta['v'] );
			}
		}
		if ( array() === $stale ) {
			return;
		}
		$locked = false;
		if ( function_exists( 'usdtpay_acquire_lock' ) ) {
			try {
				$locked = (bool) usdtpay_acquire_lock( 'usdtpay_owner_refresh', 0 );
			} catch ( Throwable $e ) {
				$locked = false;
			}
			if ( ! $locked ) {
				return; // Another admin/cron request is refreshing.
			}
		} elseif ( $require_lock ) {
			return;
		}
		try {
			$deadline = microtime( true ) + 4.0;
			foreach ( $stale as $network_id => $entry ) {
				list( $address, $previous ) = $entry;
				if ( $deadline - microtime( true ) < 0.5 ) {
					break; // Rest stays unknown + admin warning.
				}
				// Re-read inside the lock, bypassing this request's
				// memo: the previous holder may have just refreshed
				// this address in another request.
				$meta = self::owner_verdict_cache_read_meta( $network_id, $address, true );
				if ( $meta['fresh'] ) {
					continue;
				}
				$previous = null !== $meta['v'] ? $meta['v'] : $previous;
				$verdict  = self::token_account_verdict( $network_id, $address, $deadline );
				// Never degrade a definitive token_account to
				// active-unknown on an undecided re-check: only a
				// quorum 'ok' re-enables the network.
				if ( 'token_account' === $previous && 'unknown' === $verdict ) {
					$verdict = 'token_account';
				}
				self::cache_token_account_verdict( $network_id, $address, $verdict );
			}
		} finally {
			if ( $locked && function_exists( 'usdtpay_release_lock' ) ) {
				usdtpay_release_lock( 'usdtpay_owner_refresh' );
			}
		}
	}

	/**
	 * admin_init: refresh owner verdicts only for users who manage
	 * the shop, and only under the lock (no visitor RPC, no herd).
	 */
	public static function maybe_refresh_owner_verdicts_admin() {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		// Even with the gateway disabled: bounded to the configured
		// Solana/TON addresses under the refresh lock/budget, so a
		// bad address is decided before the gateway is enabled.
		self::refresh_owner_verdicts( true );
	}

	/**
	 * Cron: refresh owner verdicts so a stored token account is
	 * disabled (and an unknown resolved) even without admin visits.
	 */
	public static function refresh_owner_verdicts_cron() {
		// Even with the gateway disabled (see admin refresh): at
		// most two addresses, shared budget, non-blocking lock.
		self::refresh_owner_verdicts( false );
	}

	/**
	 * Persistent admin notice while an effective Solana/TON address
	 * is a definitive token account (network disabled) or its owner
	 * check is undecided (network active, verify manually). Cache
	 * reads only; the refresh happens on admin_init/cron.
	 */
	public static function owner_verdict_admin_notice() {
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		// Shown even while the gateway is disabled, so the warning
		// is visible before enabling, not only after. Cache reads
		// only; no RPC here.
		foreach ( self::effective_owner_addresses() as $network_id => $address ) {
			$verdict = self::token_account_verdict_cache_only( $network_id, $address );
			if ( 'token_account' === $verdict ) {
				echo '<div class="notice notice-error"><p><strong>' . esc_html( sprintf(
					/* translators: %s: network label */
					__( 'Zorvanx Payment Gateway for USDT: the configured %s address is a token account (Solana ATA / TON jetton wallet), not a wallet owner address, so that network is DISABLED for new orders. Replace it with the wallet owner address in WooCommerce > Settings > Payments > Zorvanx Payment Gateway for USDT (or in the USDTPAY_ADDRESSES constant). Pending orders on that network are told not to pay until the store confirms.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					self::network_label( $network_id )
				) ) . '</strong></p></div>';
			} elseif ( 'unknown' === $verdict ) {
				$off_curve = 'solana' === $network_id
					&& method_exists( 'USDTPay_Validator', 'solana_address_on_curve' )
					&& false === USDTPay_Validator::solana_address_on_curve( $address );
				echo '<div class="notice notice-warning"><p>' . esc_html( sprintf(
					/* translators: %s: network label */
					__( 'Zorvanx Payment Gateway for USDT: the configured %s address could not be checked on-chain to confirm it is a wallet owner address and not a token account (Solana ATA / TON jetton wallet). The network stays active; verify it is the owner address yourself, because payments to a token account entered as the owner can be stranded. The check retries automatically in admin/cron.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					self::network_label( $network_id )
				) )
					. ( $off_curve ? ' ' . esc_html__( 'This Solana address is also off the ed25519 curve, like a program-derived account (every ATA is one) rather than a normal wallet keypair: verify very carefully that it is the wallet owner address before accepting payments.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) : '' )
					. '</p></div>';
			}
		}
	}

	/**
	 * Solana: getAccountInfo (jsonParsed) on every configured endpoint.
	 * 'token_account' if ANY endpoint definitively reports the account
	 * owned by the SPL Token / Token-2022 program (fail-closed for
	 * funds; a lying endpoint only costs a re-save). 'ok' only with at
	 * least two concordant answers of an existing, non-executable,
	 * non-token account. Everything else — missing account (an ATA not
	 * yet created is indistinguishable from an unfunded wallet), a
	 * single answer, disagreement, executable program account, RPC
	 * failure — is 'unknown', never a silent 'ok'.
	 *
	 * @param array  $config   Network config.
	 * @param string $address  Candidate owner address.
	 * @param float  $deadline Overall time budget (microtime).
	 * @return string token_account|ok|unknown
	 */
	/**
	 * Solana native programs/precompiles/sysvars: an account OWNED by
	 * one of these (stake account, programdata, sysvar, ...) is not
	 * a merchant wallet owner. The system program is deliberately
	 * absent: it owns ordinary wallet accounts. Non-native program
	 * owners (e.g. a multisig PDA) stay acceptable.
	 *
	 * @return string[]
	 */
	private static function solana_native_program_owners() {
		return array(
			USDTPay_Validator::SOLANA_ATA_PROGRAM,
			'Vote111111111111111111111111111111111111111',
			'Stake11111111111111111111111111111111111111',
			'StakeConfig11111111111111111111111111111111',
			'Config1111111111111111111111111111111111111',
			'ComputeBudget111111111111111111111111111111',
			'AddressLookupTab1e1111111111111111111111111',
			'BPFLoader1111111111111111111111111111111111',
			'BPFLoader2111111111111111111111111111111111',
			'BPFLoaderUpgradeab1e11111111111111111111111',
			'NativeLoader1111111111111111111111111111111',
			'MemoSq4gqABAXKb96qnH8TysNcWxMyWCqXgDLGmfcHr',
			'Memo1UhkJRfHyvLMcVucJwxXeuD728EqVDDwQDxFMNo',
			'Ed25519SigVerify111111111111111111111111111',
			'KeccakSecp256k11111111111111111111111111111',
			'Sysvar1111111111111111111111111111111111111',
			'SysvarC1ock11111111111111111111111111111',
			'SysvarRent111111111111111111111111111111111',
			'SysvarEpochSchedu1e111111111111111111111111',
			'SysvarFees111111111111111111111111111111111',
			'Sysvar1nstructions1111111111111111111111111',
			'SysvarRecentB1ockHashes11111111111111111111',
			'SysvarS1otHashes111111111111111111111111111',
			'SysvarS1otHistory11111111111111111111111111',
			'SysvarStakeHistory1111111111111111111111111',
		);
	}

	private static function solana_token_account_verdict( $config, $address, $deadline ) {
		$ok_answers = 0;
		$doubt      = false;
		foreach ( $config['rpcs'] as $rpc_url ) {
			$remaining = $deadline - microtime( true );
			if ( $remaining < 0.2 ) {
				$doubt = true;
				break;
			}
			$response = self::settings_rpc_json(
				$rpc_url,
				array(
					'jsonrpc' => '2.0',
					'id'      => 1,
					'method'  => 'getAccountInfo',
					'params'  => array(
						$address,
						array(
							'encoding'   => 'jsonParsed',
							'commitment' => 'finalized',
						),
					),
				),
				min( 2.0, $remaining )
			);
			if ( ! is_array( $response )
				|| ( isset( $response['jsonrpc'] ) && '2.0' !== $response['jsonrpc'] )
				|| ( isset( $response['id'] ) && 1 !== $response['id'] && '1' !== $response['id'] )
				|| ! isset( $response['result'] ) || ! is_array( $response['result'] )
				|| ! array_key_exists( 'value', $response['result'] )
				|| ( isset( $response['error'] ) && null !== $response['error'] ) ) {
				$doubt = true;
				continue;
			}
			$value = $response['result']['value'];
			if ( null === $value ) {
				$doubt = true; // Unfunded wallet or not-yet-created ATA.
				continue;
			}
			if ( ! is_array( $value ) || ! isset( $value['owner'] ) || ! is_string( $value['owner'] ) ) {
				$doubt = true;
				continue;
			}
			if ( in_array(
				$value['owner'],
				array( USDTPay_Validator::SOLANA_TOKEN_PROGRAM, USDTPay_Validator::SOLANA_TOKEN_2022_PROGRAM ),
				true
			) ) {
				return 'token_account';
			}
			if ( ! isset( $value['executable'] ) || false !== $value['executable'] ) {
				// Missing/non-boolean executable is doubt, never ok:
				// a provider omitting the field must not mint proof.
				$doubt = true;
				continue;
			}
			if ( $value['owner'] === $address
				|| ! USDTPay_Networks::is_valid_address( 'solana', $value['owner'] )
				&& USDTPay_Validator::SOLANA_SYSTEM_PROGRAM !== $value['owner'] ) {
				// Self-owned or malformed owner (the system program
				// itself is denylisted as a merchant address but is
				// the normal owner of a wallet account).
				$doubt = true;
				continue;
			}
			if ( in_array( $value['owner'], self::solana_native_program_owners(), true ) ) {
				// Stake/vote/config/loader/sysvar-owned accounts are
				// not wallet owners whose USDT ATA can be credited
				// as a merchant wallet: undecided, never silent ok.
				$doubt = true;
				continue;
			}
			if ( isset( $value['lamports'] )
				&& ( ! is_int( $value['lamports'] ) || $value['lamports'] < 0 ) ) {
				$doubt = true; // Malformed balance field: not proof.
				continue;
			}
			// A durable-nonce account is System-owned and
			// non-executable like a wallet, but its ATA authority
			// is the nonce account, not a merchant key: funds
			// would strand. jsonParsed marks it data.parsed.type
			// = 'nonce'; an ordinary wallet has no parsed type.
			if ( isset( $value['data'] ) && is_array( $value['data'] )
				&& isset( $value['data']['parsed'] ) && is_array( $value['data']['parsed'] )
				&& isset( $value['data']['parsed']['type'] )
				&& 'nonce' === $value['data']['parsed']['type'] ) {
				$doubt = true;
				continue;
			}
			$ok_answers++;
		}
		return ( ! $doubt && $ok_answers >= 2 ) ? 'ok' : 'unknown';
	}

	/**
	 * TON: two Toncenter jetton-wallets queries (documented params:
	 * address / owner_address / jetton_address), evaluated in order.
	 * Query 1 asks whether the candidate IS a jetton wallet of ANY
	 * jetton (address=candidate, deliberately NO jetton_address
	 * filter): a jetton wallet of another jetton entered as the
	 * owner derives a nested USDT wallet exactly like the USDT one,
	 * so it is the same definitive rejection. A definitive first
	 * answer returns immediately; a failed second query can never
	 * discard it. Query 2 asks whether it OWNS a USDT jetton wallet
	 * (owner_address=candidate + jetton master), which proves a
	 * real owner, and the row must carry a valid jetton-wallet
	 * address distinct from owner and master. Zero rows, malformed
	 * rows/responses and transport failure are 'unknown', never a
	 * silent 'ok'.
	 *
	 * @param array  $config   Network config.
	 * @param string $address  Candidate owner address.
	 * @param float  $deadline Overall time budget (microtime).
	 * @return string token_account|ok|unknown
	 */
	private static function ton_jetton_wallet_verdict( $config, $address, $deadline ) {
		$entered_raw = USDTPay_Validator::ton_address_to_raw( $address );
		$master_raw  = USDTPay_Validator::ton_address_to_raw( (string) $config['contract'] );
		if ( '' === $entered_raw || '' === $master_raw || array() === $config['rpcs'] ) {
			return 'unknown';
		}
		$base = rtrim( (string) $config['rpcs'][0], '/' ) . '/api/v3/jetton/wallets?';
		// One canonical form towards the provider (EQ, like the
		// master), whatever form was stored/entered (raw, hybrid
		// base64, UQ): identity comparisons stay on the raw form,
		// and the stored/snapshot address is never rewritten here.
		$provider_address = self::canonical_address( 'ton', $address );
		if ( '' === $provider_address ) {
			return 'unknown';
		}

		// Query 1: is the candidate itself a jetton wallet (any jetton)?
		$remaining = $deadline - microtime( true );
		if ( $remaining < 0.2 ) {
			return 'unknown';
		}
		$response = self::settings_rpc_json(
			$base . http_build_query(
				array(
					'address'              => $provider_address,
					'exclude_zero_balance' => 'false',
					'limit'                => 10,
				)
			),
			null,
			min( 2.0, $remaining )
		);
		if ( ! is_array( $response ) || ! isset( $response['jetton_wallets'] )
			|| ! is_array( $response['jetton_wallets'] ) || count( $response['jetton_wallets'] ) > 10 ) {
			return 'unknown';
		}
		// Scan ALL rows: a row proving address=candidate is a
		// definitive token_account even if another row is
		// malformed or the jetton field does not parse (any
		// jetton counts; its identity does not matter). Malformed
		// rows only keep the verdict at 'unknown' when no row
		// decides. Query 2 (the 'ok' proof) stays strict.
		foreach ( $response['jetton_wallets'] as $wallet ) {
			if ( is_array( $wallet ) && isset( $wallet['address'] )
				&& is_string( $wallet['address'] )
				&& USDTPay_Validator::ton_address_to_raw( $wallet['address'] ) === $entered_raw ) {
				return 'token_account';
			}
		}
		if ( array() !== $response['jetton_wallets'] ) {
			return 'unknown'; // Rows, but none is the candidate: indexer doubt.
		}

		// Query 2: does the candidate own a USDT jetton wallet?
		$remaining = $deadline - microtime( true );
		if ( $remaining < 0.2 ) {
			return 'unknown';
		}
		$response = self::settings_rpc_json(
			$base . http_build_query(
				array(
					'owner_address'        => $provider_address,
					'jetton_address'       => (string) $config['contract'],
					'exclude_zero_balance' => 'false',
					'limit'                => 1,
				)
			),
			null,
			min( 2.0, $remaining )
		);
		if ( ! is_array( $response ) || ! isset( $response['jetton_wallets'] )
			|| ! is_array( $response['jetton_wallets'] ) || count( $response['jetton_wallets'] ) > 1 ) {
			return 'unknown';
		}
		foreach ( $response['jetton_wallets'] as $wallet ) {
			if ( ! is_array( $wallet ) || ! isset( $wallet['address'], $wallet['owner'], $wallet['jetton'] )
				|| ! is_string( $wallet['address'] ) || ! is_string( $wallet['owner'] )
				|| ! is_string( $wallet['jetton'] ) ) {
				return 'unknown';
			}
			$wallet_raw = USDTPay_Validator::ton_address_to_raw( $wallet['address'] );
			if ( '' === $wallet_raw || $wallet_raw === $entered_raw || $wallet_raw === $master_raw ) {
				return 'unknown'; // Jetton wallet must be a distinct account.
			}
			if ( USDTPay_Validator::ton_address_to_raw( $wallet['owner'] ) === $entered_raw
				&& USDTPay_Validator::ton_address_to_raw( $wallet['jetton'] ) === $master_raw ) {
				return 'ok'; // Proven owner of a USDT jetton wallet.
			}
			return 'unknown';
		}
		return 'unknown'; // No rows either way: unproven, warn.
	}

	/**
	 * One JSON request to a configured endpoint for the owner check:
	 * HTTPS only, no redirects, TLS verification on, neutral user
	 * agent, bounded timeout, response size capped.
	 *
	 * @param string     $url     Endpoint URL.
	 * @param array|null $body    JSON body for POST, null for GET.
	 * @param float      $timeout Seconds (caller deadline share).
	 * @return array|null Decoded JSON or null on any failure.
	 */
	private static function settings_rpc_json( $url, $body, $timeout = 2.0 ) {
		if ( ! is_string( $url ) || 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) )
			|| $timeout < 0.2 ) {
			return null;
		}
		$args = array(
			'timeout'             => min( 2.0, $timeout ),
			'redirection'         => 0,
			'sslverify'           => true,
			'limit_response_size' => 65536,
			'user-agent'          => 'Zorvanx-Payment-Gateway-for-USDT',
			'headers'             => array( 'Accept' => 'application/json' ),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
			$response                        = function_exists( 'wp_safe_remote_post' )
				? wp_safe_remote_post( $url, $args )
				: wp_remote_post( $url, $args );
		} else {
			$response = function_exists( 'wp_safe_remote_get' )
				? wp_safe_remote_get( $url, $args )
				: wp_remote_get( $url, $args );
		}
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return null;
		}
		$raw = wp_remote_retrieve_body( $response );
		if ( ! is_string( $raw ) || strlen( $raw ) > 65536 ) {
			return null;
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Add a settings error if the WooCommerce admin helper is available.
	 *
	 * @param string $message Error message.
	 */
	private function add_settings_error( $message ) {
		self::$settings_save_errors++;
		if ( class_exists( 'WC_Admin_Settings' ) && method_exists( 'WC_Admin_Settings', 'add_error' ) ) {
			WC_Admin_Settings::add_error( $message );
		}
	}

	/**
	 * Add a settings warning/message if the WooCommerce admin helper
	 * is available (falls back to an error-styled notice, never silent).
	 *
	 * @param string $message Warning message.
	 */
	private function add_settings_message( $message ) {
		if ( class_exists( 'WC_Admin_Settings' ) && method_exists( 'WC_Admin_Settings', 'add_message' ) ) {
			self::$settings_save_warnings++;
			WC_Admin_Settings::add_message( $message );
			return;
		}
		$this->add_settings_error( $message );
	}

	/**
	 * Validate a free-text sensitive field (title/description/instructions).
	 *
	 * These texts are printed next to the wallet address, so they are part of
	 * the anti-substitution surface: the address lock covers them too, and
	 * changes are emailed to the admin (see the settings alert hooks).
	 *
	 * @param string $key       Field key.
	 * @param mixed  $value     Submitted value.
	 * @param bool   $allow_html Whether limited HTML is allowed (textarea fields).
	 * @return string
	 */
	private function validate_sensitive_text( $key, $value, $allow_html ) {
		$old = (string) $this->get_option( $key, '' );
		if ( ! is_string( $value ) ) {
			$this->add_settings_error( __( 'A settings field was submitted in an invalid format and was not saved.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return $old;
		}
		$value = trim( wp_unslash( $value ) );
		$value = $allow_html ? wp_kses_post( $value ) : sanitize_text_field( $value );
		if ( self::settings_locked() && $value !== trim( $old ) ) {
			$this->add_settings_error( __( 'Settings are locked by the USDTPAY_LOCK_ADDRESSES constant in wp-config.php. The submitted change to the title, description, instructions, test mode, final status, price adjustment or enabled state was NOT saved.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return $old;
		}
		return $value;
	}

	/**
	 * Validate the checkout title.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Submitted value.
	 * @return string
	 */
	public function validate_title_field( $key, $value ) {
		return $this->validate_sensitive_text( $key, $value, false );
	}

	/**
	 * Validate the checkout description.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Submitted value.
	 * @return string
	 */
	public function validate_description_field( $key, $value ) {
		return $this->validate_sensitive_text( $key, $value, true );
	}

	/**
	 * Validate the extra payment instructions.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Submitted value.
	 * @return string
	 */
	public function validate_instructions_field( $key, $value ) {
		return $this->validate_sensitive_text( $key, $value, true );
	}

	/**
	 * Validate the optional TronGrid API key (a secret). Same shape
	 * the verifier accepts (<=128 chars, [A-Za-z0-9._-]); anything
	 * else is refused and the previous value kept. Clearing is
	 * always allowed (even under the settings lock); setting or
	 * replacing it is locked with the other sensitive fields. The
	 * value itself never goes into an error, log or email.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Submitted value.
	 * @return string
	 */
	public function validate_trongrid_api_key_field( $key, $value ) {
		$old = $this->get_option( 'trongrid_api_key', '' );
		$old = is_string( $old ) ? trim( $old ) : '';
		if ( ! is_string( $value ) ) {
			$this->add_settings_error( __( 'The TronGrid API key was submitted in an invalid format and was not saved.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return $old;
		}
		$new = trim( wc_clean( wp_unslash( $value ) ) );
		// Explicit clear checkbox (classic form) wins over anything
		// typed: clearing a secret always reduces risk, even locked.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the settings nonce.
		$clear_flag = isset( $_POST['woocommerce_usdtpay_trongrid_api_key_clear'] ) && is_scalar( $_POST['woocommerce_usdtpay_trongrid_api_key_clear'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
			? sanitize_text_field( (string) wp_unslash( $_POST['woocommerce_usdtpay_trongrid_api_key_clear'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( in_array( $clear_flag, array( 'yes', '1' ), true ) ) {
			return '';
		}
		if ( '' === $new ) {
			// The settings form never prints the stored key (empty
			// field, "(set, hidden)" placeholder), so an empty field
			// from that form means KEEP, not clear; removal needs
			// the explicit clear checkbox. A direct/legacy call
			// without the form marker keeps the old empty=clear
			// meaning, and the REST filter applies keep-unless-clear
			// before this validator runs.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- presence marker only.
			if ( isset( $_POST['woocommerce_usdtpay_trongrid_api_key_form'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- presence marker only, value never used.
				return $old;
			}
			return '';
		}
		if ( strlen( $new ) > 128 || 1 !== preg_match( '/^[A-Za-z0-9._-]+$/', $new ) ) {
			$this->add_settings_error( __( 'The TronGrid API key is not valid (letters, digits, dot, underscore and hyphen only, at most 128 characters) and was not saved; the previous value was kept.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return $old;
		}
		if ( self::settings_locked() && $new !== $old ) {
			$this->add_settings_error( __( 'The TronGrid API key is locked by the USDTPAY_LOCK_ADDRESSES constant in wp-config.php. The submitted change was NOT saved (clearing it is always allowed).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return $old;
		}
		return $new;
	}

	/**
	 * The clear-key checkbox is a one-shot action, never a stored
	 * state: whatever was submitted, the stored value resets to no
	 * so the next save cannot clear a newly typed key by accident.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Submitted value.
	 * @return string Always 'no'.
	 */
	public function validate_trongrid_api_key_clear_field( $key, $value ) {
		return 'no';
	}

	/**
	 * Settings HTML for password fields. WooCommerce's default
	 * prints the stored value into the input; for the TronGrid key
	 * that would expose the secret in the page source to anyone who
	 * can view the settings screen. Render an empty field with a
	 * "(set, hidden)" placeholder when a key exists, plus the form
	 * marker the validator uses for empty=keep semantics.
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 * @return string
	 */
	public function generate_password_html( $key, $data ) {
		if ( 'trongrid_api_key' !== $key ) {
			return parent::generate_password_html( $key, $data );
		}
		$field_key = method_exists( $this, 'get_field_key' ) ? $this->get_field_key( $key ) : 'woocommerce_usdtpay_' . $key;
		$stored    = $this->get_option( 'trongrid_api_key', '' );
		// Placeholder names the EFFECTIVE source: a key from the
		// filter/constant is not controlled by this field, and
		// clearing the field must not look like revoking it.
		$placeholder = self::trongrid_placeholder(
			array( 'trongrid_api_key' => is_string( $stored ) ? $stored : '' )
		);
		$title     = isset( $data['title'] ) && is_string( $data['title'] ) ? $data['title'] : '';
		$desc      = '';
		if ( method_exists( $this, 'get_description_html' ) ) {
			$desc = $this->get_description_html( $data );
		} elseif ( isset( $data['description'] ) && is_string( $data['description'] ) && '' !== $data['description'] ) {
			$desc = '<p class="description">' . wp_kses_post( $data['description'] ) . '</p>';
		}
		return '<tr valign="top"><th scope="row" class="titledesc">'
			. '<label for="' . esc_attr( $field_key ) . '">' . wp_kses_post( $title ) . '</label></th>'
			. '<td class="forminp"><fieldset><legend class="screen-reader-text"><span>' . wp_kses_post( $title ) . '</span></legend>'
			. '<input class="input-text regular-input" type="password" name="' . esc_attr( $field_key ) . '" id="' . esc_attr( $field_key ) . '" value="" placeholder="'
			. esc_attr( $placeholder )
			. '" autocomplete="new-password" />'
			. '<input type="hidden" name="woocommerce_usdtpay_trongrid_api_key_form" value="1" />'
			. $desc
			. '</fieldset></td></tr>';
	}

	/**
	 * Validate test mode; locked together with the addresses.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Submitted value.
	 * @return string 'yes' or 'no'.
	 */
	public function validate_test_mode_field( $key, $value ) {
		$new = ( 'yes' === $value || 1 === $value || '1' === $value || true === $value ) ? 'yes' : 'no';
		$old = 'yes' === $this->get_option( 'test_mode', 'no' ) ? 'yes' : 'no';
		// Switching test mode OFF is always allowed, lock or not: it only
		// ever reduces risk, and an emergency off must not wait for a
		// wp-config edit. Switching it ON stays locked.
		if ( 'no' === $new ) {
			return 'no';
		}
		if ( self::settings_locked() && $new !== $old ) {
			$this->add_settings_error( __( 'Test mode is locked by the USDTPAY_LOCK_ADDRESSES constant in wp-config.php. The submitted change was NOT saved.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return $old;
		}
		return $new;
	}

	/**
	 * Validate the final order status; locked together with the addresses.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Submitted value.
	 * @return string
	 */
	public function validate_final_status_field( $key, $value ) {
		$old = (string) $this->get_option( 'final_status', 'processing' );
		if ( ! is_string( $value ) || ! in_array( $value, array( 'processing', 'completed', 'on-hold' ), true ) ) {
			$this->add_settings_error( __( 'The order status after verified payment was not valid and was not saved.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			// Under the lock, preserve even a corrupt stored value instead
			// of silently normalizing it; unlocked, repair to the default.
			return self::settings_locked() ? $old
				: ( in_array( $old, array( 'processing', 'completed', 'on-hold' ), true ) ? $old : 'processing' );
		}
		if ( self::settings_locked() && $value !== $old ) {
			$this->add_settings_error( __( 'Settings are locked by the USDTPAY_LOCK_ADDRESSES constant in wp-config.php. The submitted change was NOT saved.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return $old;
		}
		return $value;
	}

	/**
	 * Validate the enabled flag; locked together with the addresses, so a
	 * compromised shop-manager session cannot silently disable charging
	 * (or enable a gateway the owner deliberately left off) under the lock.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Submitted value.
	 * @return string 'yes' or 'no'.
	 */
	public function validate_enabled_field( $key, $value ) {
		$new = ( 'yes' === $value || 1 === $value || '1' === $value || true === $value ) ? 'yes' : 'no';
		$old = 'yes' === $this->get_option( 'enabled', 'no' ) ? 'yes' : 'no';
		if ( self::settings_locked() && $new !== $old ) {
			$this->add_settings_error( __( 'Zorvanx Payment Gateway for USDT enabled/disabled is locked by the USDTPAY_LOCK_ADDRESSES constant in wp-config.php. The submitted change was NOT saved.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return $old;
		}
		return $new;
	}

	/**
	 * Validate the adjustment type.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Submitted value.
	 * @return string
	 */
	public function validate_adjustment_type_field( $key, $value ) {
		$old_raw = $this->get_option( 'adjustment_type', 'none' );
		$old     = is_string( $old_raw ) && in_array( $old_raw, array( 'none', 'percent', 'fixed' ), true ) ? $old_raw : 'none';
		if ( ! is_string( $value ) || ! in_array( $value, array( 'none', 'percent', 'fixed' ), true ) ) {
			$this->add_settings_error( __( 'The crypto price adjustment type was not valid and was not saved.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			// Under the lock preserve even a corrupt stored type.
			return self::settings_locked() && is_string( $old_raw ) ? $old_raw : $old;
		}
		if ( self::settings_locked() && $value !== $old ) {
			$this->add_settings_error( __( 'The crypto price adjustment is locked by the USDTPAY_LOCK_ADDRESSES constant in wp-config.php. The submitted change was NOT saved; orders keep being charged with the previous adjustment.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return self::settings_locked() && is_string( $old_raw ) && $old_raw !== $old ? $old_raw : $old;
		}
		// Validate type+value as a PAIR: if the value that will be
		// stored with the new type is not valid for it (e.g. fixed
		// 500000 re-saved as percent), keep the old type too, instead
		// of storing an invalid pair that hides the gateway
		// fail-closed. When the value field does not travel in this
		// save (partial classic submit, REST type-only update), the
		// STORED value is the one that will remain, so cross against
		// that; a non-scalar submitted value also keeps the old type.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce settings nonce already verified by WooCommerce.
		if ( $value !== $old ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( isset( $_POST['woocommerce_usdtpay_adjustment_value'] )
				&& ! is_string( $_POST['woocommerce_usdtpay_adjustment_value'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce settings nonce already verified.
				&& ! is_numeric( $_POST['woocommerce_usdtpay_adjustment_value'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$this->add_settings_error( __( 'The crypto price adjustment was NOT saved: the submitted value is not valid for the selected adjustment type, so the previous type and value were both kept. Enter a value that fits the new type and save again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return $old;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			$submitted_value = isset( $_POST['woocommerce_usdtpay_adjustment_value'] )
				// phpcs:ignore WordPress.Security.NonceVerification.Missing
				? trim( sanitize_text_field( (string) wp_unslash( $_POST['woocommerce_usdtpay_adjustment_value'] ) ) )
				: ( is_string( $this->get_option( 'adjustment_value', '0' ) ) || is_numeric( $this->get_option( 'adjustment_value', '0' ) ) ? trim( (string) $this->get_option( 'adjustment_value', '0' ) ) : '' );
			$parsed          = self::parse_decimal( $submitted_value );
			$ambiguous       = self::is_ambiguous_comma_decimal( $submitted_value );
			if ( $ambiguous || null === $parsed || strlen( $parsed['frac'] ) > 6
				|| ! self::adjustment_in_range( $value, $parsed ) ) {
				$this->add_settings_error( __( 'The crypto price adjustment was NOT saved: the submitted value is not valid for the selected adjustment type, so the previous type and value were both kept. Enter a value that fits the new type and save again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return $old;
			}
		}
		return $value;
	}

	/**
	 * Validate the adjustment value: decimal with dot or comma, no scientific
	 * notation, no inf/nan, at most 6 decimal places, bounded range.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Submitted value.
	 * @return string Normalized decimal string with a dot separator.
	 */
	public function validate_adjustment_value_field( $key, $value ) {
		$old_raw    = $this->get_option( 'adjustment_value', '0' );
		$old_parsed = ( is_string( $old_raw ) || is_numeric( $old_raw ) ) ? self::parse_decimal( (string) $old_raw ) : null;
		// Never hand back a stored value that is itself invalid: that
		// perpetuates a fail-closed gateway with no path to repair by
		// saving. Fall back to a safe zero instead.
		$old = ( null !== $old_parsed && strlen( $old_parsed['frac'] ) <= 6 )
			? self::format_decimal( $old_parsed )
			: '0';
		// Under the lock a corrupt stored value is preserved verbatim
		// (fail-closed) rather than silently normalized to 0.
		$old_preserved = self::settings_locked() && ( is_string( $old_raw ) || is_numeric( $old_raw ) )
			? (string) $old_raw : $old;
		if ( ! is_string( $value ) && ! is_numeric( $value ) ) {
			$this->add_settings_error( __( 'The adjustment value was submitted in an invalid format and was not saved.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return $old_preserved;
		}
		if ( is_string( $value ) && self::is_ambiguous_comma_decimal( $value ) ) {
			// Ambiguous: "1,000" reads as 1.000 with a comma decimal
			// separator but as one thousand with a thousands separator.
			// Refuse to guess which amount of money was meant.
			$this->add_settings_error( __( 'The adjustment value is ambiguous (a comma followed by exactly three digits could be a thousands separator) and was not saved. Write it with a dot decimal separator, for example 1.000 or 1000.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return $old_preserved;
		}
		// The type submitted in the same save decides the valid range; fall
		// back to the stored type. WooCommerce already verified its nonce.
		$type = (string) $this->get_option( 'adjustment_type', 'none' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce settings nonce already verified by WooCommerce.
		$submitted_type = isset( $_POST['woocommerce_usdtpay_adjustment_type'] ) && is_string( $_POST['woocommerce_usdtpay_adjustment_type'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
			? sanitize_text_field( wp_unslash( $_POST['woocommerce_usdtpay_adjustment_type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( '' !== $submitted_type ) {
			if ( in_array( $submitted_type, array( 'none', 'percent', 'fixed' ), true ) ) {
				$type = $submitted_type;
			}
		}
		$parsed = self::parse_decimal( (string) $value );
		if ( null === $parsed || strlen( $parsed['frac'] ) > 6 || ! self::adjustment_in_range( $type, $parsed ) ) {
			$this->add_settings_error( __( 'The adjustment value is not valid and was not saved. Use a plain decimal number (dot or comma, no scientific notation, up to 6 decimal places). Percent must be above -100 and at most 1000; fixed must be between -1000000 and 1000000.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return $old_preserved;
		}
		$normalized = self::format_decimal( $parsed );
		if ( self::settings_locked() && $normalized !== $old ) {
			$this->add_settings_error( __( 'The crypto price adjustment is locked by the USDTPAY_LOCK_ADDRESSES constant in wp-config.php. The submitted change was NOT saved; orders keep being charged with the previous adjustment.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return $old_preserved;
		}
		return $normalized;
	}

	/**
	 * Whether a decimal text is an ambiguous comma form: a comma
	 * followed by exactly three digits (1,000 / 1000,000 / -12,345)
	 * reads as a decimal comma in some locales and as a thousands
	 * separator in others. Refuse to guess which amount was meant,
	 * whatever the length of the whole part.
	 *
	 * @param string $value Raw decimal text.
	 * @return bool
	 */
	private static function is_ambiguous_comma_decimal( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^[+-]?\d+,\d{3}$/', trim( $value ) );
	}

	/**
	 * Whether a parsed adjustment value is inside the allowed range.
	 *
	 * @param string $type   Adjustment type: none|percent|fixed.
	 * @param array  $parsed Parsed decimal from parse_decimal().
	 * @return bool
	 */
	private static function adjustment_in_range( $type, $parsed ) {
		$micro = self::decimal_to_micro( $parsed, false );
		if ( null === $micro ) {
			return false;
		}
		if ( 'percent' === $type ) {
			// (-100, 1000] percent, in micro-percent.
			return self::signed_compare( $micro, '-100000000' ) > 0
				&& self::signed_compare( $micro, '1000000000' ) <= 0;
		}
		// Fixed (and the stored value while type is none): [-1000000, 1000000] USDT.
		return self::signed_compare( $micro, '-1000000000000' ) >= 0
			&& self::signed_compare( $micro, '1000000000000' ) <= 0;
	}

	/**
	 * The configured adjustment, validated, or null if it is invalid.
	 *
	 * @return array{type:string,value:array|null}|null Null when the stored
	 *         configuration cannot be used safely (checkout must fail closed).
	 */
	private function adjustment_config() {
		return self::adjustment_config_from_settings(
			array(
				'adjustment_type'  => $this->get_option( 'adjustment_type', 'none' ),
				'adjustment_value' => $this->get_option( 'adjustment_value', '0' ),
			)
		);
	}

	/**
	 * Validate an adjustment from raw settings. Shared with Checkout
	 * Blocks so both checkouts fail closed on exactly the same stored
	 * configuration instead of Blocks offering a method the gateway
	 * declares unavailable.
	 *
	 * The value is validated even when the type is "none": a latent
	 * invalid value must not sit in settings until someone flips only
	 * the type and starts charging a guessed amount.
	 *
	 * @param array $settings Raw gateway settings.
	 * @return array{type:string,value:array|null}|null
	 */
	public static function adjustment_config_from_settings( $settings ) {
		$type = isset( $settings['adjustment_type'] ) && is_string( $settings['adjustment_type'] )
			? $settings['adjustment_type']
			: 'none';
		if ( ! in_array( $type, array( 'none', 'percent', 'fixed' ), true ) ) {
			return null;
		}
		$raw    = isset( $settings['adjustment_value'] ) ? $settings['adjustment_value'] : '0';
		// A stored ambiguous comma value (1,000 written by other
		// code, an import or an older version) must fail closed
		// like any invalid adjustment, never be read as 1.000.
		if ( is_string( $raw ) && self::is_ambiguous_comma_decimal( $raw ) ) {
			return null;
		}
		$parsed = ( is_string( $raw ) || is_numeric( $raw ) ) ? self::parse_decimal( (string) $raw ) : null;
		if ( null === $parsed || strlen( $parsed['frac'] ) > 6 || ! self::adjustment_in_range( $type, $parsed ) ) {
			return null;
		}
		if ( 'none' === $type ) {
			return array(
				'type'  => 'none',
				'value' => null,
			);
		}
		return array(
			'type'  => $type,
			'value' => $parsed,
		);
	}

	/**
	 * Customer-facing adjustment notice, or '' when there is none.
	 * Shared wording for classic checkout and Checkout Blocks.
	 *
	 * @param array|null $adjustment Validated adjustment config.
	 * @return string
	 */
	public static function adjustment_notice_text( $adjustment ) {
		if ( ! is_array( $adjustment ) || 'none' === $adjustment['type'] || null === $adjustment['value'] ) {
			return '';
		}
		$value_text = self::format_decimal( $adjustment['value'] );
		return 'percent' === $adjustment['type']
			? sprintf(
				/* translators: %s: percent value */
				__( 'A crypto price adjustment of %s%% applies to the USDT amount. The exact amount is shown after placing the order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$value_text
			)
			: sprintf(
				/* translators: %s: fixed USDT value */
				__( 'A crypto price adjustment of %s USDT applies to the amount. The exact amount is shown after placing the order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$value_text
			);
	}

	/**
	 * Whether the gateway is enabled in settings. Reads the WooCommerce
	 * property when it holds a definitive value and falls back to the
	 * stored option, so a stale instance cannot resurrect a disabled
	 * gateway (or hide an enabled one).
	 *
	 * @return bool
	 */
	private function gateway_enabled() {
		if ( isset( $this->enabled ) && in_array( $this->enabled, array( 'yes', 'no' ), true ) ) {
			return 'yes' === $this->enabled;
		}
		return 'yes' === $this->get_option( 'enabled', 'no' );
	}

	/**
	 * Validate the trc20 address setting.
	 *
	 * @param string $key   Field key.
	 * @param string $value Submitted value.
	 * @return string
	 */
	public function validate_trc20_address_field( $key, $value ) {
		return $this->validate_network_address( 'trc20', $value );
	}

	/**
	 * Validate the bep20 address setting.
	 *
	 * @param string $key   Field key.
	 * @param string $value Submitted value.
	 * @return string
	 */
	public function validate_bep20_address_field( $key, $value ) {
		return $this->validate_network_address( 'bep20', $value );
	}

	/**
	 * Validate the ethereum address setting.
	 *
	 * @param string $key   Field key.
	 * @param string $value Submitted value.
	 * @return string
	 */
	public function validate_ethereum_address_field( $key, $value ) {
		return $this->validate_network_address( 'ethereum', $value );
	}

	/**
	 * Validate the polygon address setting.
	 *
	 * @param string $key   Field key.
	 * @param string $value Submitted value.
	 * @return string
	 */
	public function validate_polygon_address_field( $key, $value ) {
		return $this->validate_network_address( 'polygon', $value );
	}

	/**
	 * Validate the arbitrum address setting.
	 *
	 * @param string $key   Field key.
	 * @param string $value Submitted value.
	 * @return string
	 */
	public function validate_arbitrum_address_field( $key, $value ) {
		return $this->validate_network_address( 'arbitrum', $value );
	}

	/**
	 * Validate the base address setting.
	 *
	 * @param string $key   Field key.
	 * @param string $value Submitted value.
	 * @return string
	 */
	public function validate_base_address_field( $key, $value ) {
		return $this->validate_network_address( 'base', $value );
	}

	/**
	 * Validate the solana address setting.
	 *
	 * @param string $key   Field key.
	 * @param string $value Submitted value.
	 * @return string
	 */
	public function validate_solana_address_field( $key, $value ) {
		return $this->validate_network_address( 'solana', $value );
	}

	/**
	 * Validate the ton address setting.
	 *
	 * @param string $key   Field key.
	 * @param string $value Submitted value.
	 * @return string
	 */
	public function validate_ton_address_field( $key, $value ) {
		return $this->validate_network_address( 'ton', $value );
	}

	/**
	 * Effective confirmations/expiry value: clamped int with default,
	 * so '03', 3 and a corrupt stored value all compare by the value
	 * actually in force.
	 *
	 * @param mixed $raw     Raw stored/submitted value.
	 * @param int   $default Default when absent/non-numeric.
	 * @param int   $max     Upper clamp.
	 * @return int
	 */
	private static function effective_int_setting( $raw, $default, $max ) {
		if ( ! is_numeric( $raw ) ) {
			return $default;
		}
		return max( 1, min( $max, (int) $raw ) );
	}

	/**
	 * Validate confirmations (1-100, default 3); locked with addresses.
	 *
	 * @param string $key   Field key.
	 * @param string $value Submitted value.
	 * @return string
	 */
	public function validate_confirmations_field( $key, $value ) {
		$old = self::effective_int_setting( $this->get_option( 'confirmations', '3' ), 3, 100 );
		$new = self::effective_int_setting( $value, 3, 100 );
		if ( self::settings_locked() && $new !== $old ) {
			$this->add_settings_error( __( 'Minimum confirmations are locked by the USDTPAY_LOCK_ADDRESSES constant in wp-config.php. The submitted change was NOT saved.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return (string) $old;
		}
		if ( ! self::is_clean_int_setting( $value, 1, 100 ) ) {
			// Same policy as addresses/adjustment: an out-of-range
			// value is an error and the previous value stays, never
			// a silent clamp dressed as a success message.
			$this->add_settings_error( sprintf(
				/* translators: %d: confirmations value still in force */
				__( 'Minimum confirmations must be a whole number from 1 to 100. It was not saved; it stays at %d.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$old
			) );
			return (string) $old;
		}
		return (string) $new;
	}

	/**
	 * Whether a submitted integer setting is already a clean whole
	 * number inside its range (no normalization needed).
	 *
	 * @param mixed $value Submitted value.
	 * @param int   $min   Minimum.
	 * @param int   $max   Maximum.
	 * @return bool
	 */
	private static function is_clean_int_setting( $value, $min, $max ) {
		if ( is_int( $value ) ) {
			return $value >= $min && $value <= $max;
		}
		if ( is_float( $value ) ) {
			// 3.0 (e.g. decoded JSON) is the whole number 3; 3.5 is
			// not a clean integer setting.
			return is_finite( $value ) && floor( $value ) === $value
				&& $value >= $min && $value <= $max;
		}
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{1,9}$/', trim( $value ) ) ) {
			return false;
		}
		$int = (int) trim( $value );
		return $int >= $min && $int <= $max;
	}

	/**
	 * Validate expiry hours (1-720, default 24); locked with addresses.
	 *
	 * @param string $key   Field key.
	 * @param string $value Submitted value.
	 * @return string
	 */
	public function validate_expiry_hours_field( $key, $value ) {
		$old = self::effective_int_setting( $this->get_option( 'expiry_hours', '24' ), 24, 720 );
		$new = self::effective_int_setting( $value, 24, 720 );
		if ( self::settings_locked() && $new !== $old ) {
			$this->add_settings_error( __( 'The payment window is locked by the USDTPAY_LOCK_ADDRESSES constant in wp-config.php. The submitted change was NOT saved.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return (string) $old;
		}
		if ( ! self::is_clean_int_setting( $value, 1, 720 ) ) {
			$this->add_settings_error( sprintf(
				/* translators: %d: payment window in hours still in force */
				__( 'The payment window must be a whole number of hours from 1 to 720. It was not saved; it stays at %d.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$old
			) );
			return (string) $old;
		}
		return (string) $new;
	}

	/**
	 * Configured networks with valid addresses.
	 *
	 * @return array<string,string> network => address
	 */
	public function configured_networks( $for_new_checkout = false ) {
		$settings = array();
		foreach ( array_keys( USDTPay_Networks::all() ) as $network_id ) {
			$settings[ $network_id . '_address' ] = $this->get_option( $network_id . '_address', '' );
		}
		return self::networks_from_settings( $settings, $for_new_checkout );
	}

	/**
	 * Whether a network may be offered for a NEW order on this
	 * PHP build. Solana verification derives the USDT ATA with
	 * 64-bit field arithmetic; on 32-bit PHP that derivation
	 * cannot run, so a new Solana snapshot could never verify
	 * and must not be sold. Existing Solana snapshots are NOT
	 * affected: configured_networks() without the new-checkout
	 * flag (snapshot mismatch/STOP, resume, sweep) still returns
	 * Solana, and their box/email/verification behave as before
	 * (verification fails closed as unavailable there, never a
	 * guessed credit).
	 *
	 * @param string $network_id Network id.
	 * @return bool
	 */
	public static function network_offerable_for_new_orders( $network_id ) {
		return ! ( 'solana' === $network_id && PHP_INT_SIZE < 8 );
	}

	/**
	 * Effective networks from raw settings, shared with Checkout
	 * Blocks so both checkouts offer exactly the same networks.
	 *
	 * USDTPAY_ADDRESSES is a total override (never a database
	 * fallback). Solana/TON entries from EITHER source pass the
	 * owner check through the transient cache READ ONLY here: this
	 * runs on visitor checkout renders, so it never launches RPC.
	 * A definitive cached token account disables that network;
	 * 'unknown'/missing leaves it active with a persistent admin
	 * warning, and admin/cron refresh resolves it.
	 *
	 * @param array $settings         Raw gateway settings.
	 * @param bool  $for_new_checkout Exclude networks not offerable for new orders (Solana on 32-bit PHP).
	 * @return array<string,string> network => address
	 */
	public static function networks_from_settings( $settings, $for_new_checkout = false ) {
		$networks = array();
		if ( self::addresses_constant_defined() ) {
			// Fail closed: a defined but malformed constant (not an array)
			// must never fall back to database addresses. The admin screen
			// explains the misconfiguration; checkout simply has no networks.
			if ( ! is_array( USDTPAY_ADDRESSES ) ) {
				return array();
			}
			foreach ( USDTPAY_ADDRESSES as $network_id => $address ) {
				if ( $for_new_checkout && is_string( $network_id ) && ! self::network_offerable_for_new_orders( $network_id ) ) {
					continue; // e.g. Solana on 32-bit PHP: not sold new.
				}
				if ( ! is_string( $network_id ) || ! is_string( $address )
					|| ! USDTPay_Networks::is_valid_address( $network_id, trim( $address ) ) ) {
					continue;
				}
				if ( in_array( $network_id, array( 'solana', 'ton' ), true )
					&& 'token_account' === self::token_account_verdict_cache_only( $network_id, trim( $address ) ) ) {
					continue; // Definitive ATA/jetton wallet in the constant.
				}
				$networks[ $network_id ] = 'trc20' === $network_id ? USDTPay_Validator::tron_address_normalize( trim( $address ) ) : trim( $address );
			}
			return $networks;
		}
		foreach ( array_keys( USDTPay_Networks::all() ) as $network_id ) {
			if ( $for_new_checkout && ! self::network_offerable_for_new_orders( $network_id ) ) {
				continue; // e.g. Solana on 32-bit PHP: not sold new.
			}
			$stored  = isset( $settings[ $network_id . '_address' ] ) ? $settings[ $network_id . '_address' ] : '';
			$address = is_string( $stored ) ? trim( $stored ) : '';
			if ( ! USDTPay_Networks::is_valid_address( $network_id, $address ) ) {
				continue;
			}
			if ( in_array( $network_id, array( 'solana', 'ton' ), true )
				&& 'token_account' === self::token_account_verdict_cache_only( $network_id, $address ) ) {
				continue; // Definitive ATA/jetton wallet in the database.
			}
			// Display/snapshot form for TRON is base58check even
			// when a legacy stored value is hex (41...).
			$networks[ $network_id ] = 'trc20' === $network_id ? USDTPay_Validator::tron_address_normalize( $address ) : $address;
		}
		return $networks;
	}

	/**
	 * Network ids present in USDTPAY_ADDRESSES whose address is invalid.
	 *
	 * @return string[]
	 */
	private function invalid_constant_networks() {
		$invalid = array();
		if ( ! self::addresses_constant_defined() || ! is_array( USDTPAY_ADDRESSES ) ) {
			return $invalid;
		}
		foreach ( USDTPAY_ADDRESSES as $network_id => $address ) {
			if ( ! is_string( $network_id ) || ! is_string( $address ) || ! USDTPay_Networks::is_valid_address( $network_id, trim( $address ) ) ) {
				$invalid[] = is_string( $network_id ) ? $network_id : gettype( $network_id );
			}
		}
		return $invalid;
	}

	/**
	 * Human label for a network.
	 *
	 * @param string $network Network key.
	 * @return string
	 */
	public static function network_label( $network ) {
		$config = is_string( $network ) ? USDTPay_Networks::get( $network ) : null;
		return null !== $config ? $config['label'] : (string) $network;
	}

	/**
	 * Issuer status for a network (native vs USDT0/bridged), or empty string.
	 *
	 * @param string $network Network key.
	 * @return string
	 */
	public static function network_issuer( $network ) {
		$config = is_string( $network ) ? USDTPay_Networks::get( $network ) : null;
		return null !== $config && isset( $config['issuer'] ) ? (string) $config['issuer'] : '';
	}

	/**
	 * Canonical form of an address for equality checks, so re-saving the same
	 * EVM address with different case (or TON raw vs friendly form) is not
	 * reported as an address change.
	 *
	 * @param string $network Network key.
	 * @param string $address Address.
	 * @return string
	 */
	private static function canonical_address( $network, $address ) {
		$address = trim( (string) $address );
		// ONE canonicalization, validator-owned (EVM lower, TRON
		// base58, TON url-safe friendly EQ..., Solana as-is). No
		// zone-local fallback form: a raw/lower fallback here is
		// exactly how reservation/STOP/refund hashes diverged.
		// Invalid input stays literal so distinct invalid strings
		// never compare equal.
		if ( is_string( $network ) && method_exists( 'USDTPay_Validator', 'canonical_address' ) ) {
			try {
				$canonical = USDTPay_Validator::canonical_address( $network, $address );
			} catch ( Throwable $e ) {
				$canonical = '';
			}
			if ( is_string( $canonical ) && '' !== $canonical ) {
				return $canonical;
			}
		}
		return $address;
	}


	/**
	 * Whether an order's snapshot address no longer matches the configured
	 * address for its network (changed, or the network was removed).
	 *
	 * @param string $network  Snapshot network.
	 * @param string $address  Snapshot address.
	 * @return bool
	 */
	private function snapshot_address_mismatch( $network, $address ) {
		$configured = $this->configured_networks();
		if ( ! isset( $configured[ $network ] ) ) {
			return true;
		}
		return self::canonical_address( $network, $configured[ $network ] )
			!== self::canonical_address( $network, $address );
	}

	/**
	 * Gateway is available only with a valid wallet and a USD store.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( ! self::woocommerce_version_ok() ) {
			return false; // Declared minimum WooCommerce 8.2; admin notice explains.
		}
		if ( ! $this->gateway_enabled() ) {
			return false;
		}
		if ( 'USD' !== get_woocommerce_currency() ) {
			return false; // MVP: 1 USD = 1 USDT, no FX conversion.
		}
		if ( null === $this->adjustment_config() ) {
			return false; // Invalid adjustment: fail closed, never charge a guessed amount.
		}
		if ( $this->test_mode_active_now() && ! self::current_user_can_test_checkout()
			&& ! ( function_exists( 'get_query_var' ) && absint( get_query_var( 'order-pay' ) ) > 0 ) ) {
			// Test mode is staff-only: do not offer a method a real
			// customer can only fail with. Order-pay stays reachable
			// so an existing order's snapshot can still be resumed.
			return false;
		}
		return array() !== $this->configured_networks( true );
	}

	/**
	 * WooCommerce payments-list marker: setup is incomplete while no
	 * usable wallet is configured or the store currency is not USD,
	 * so a freshly activated gateway does not look ready to charge.
	 *
	 * @return bool
	 */
	public function needs_setup() {
		if ( function_exists( 'get_woocommerce_currency' ) && 'USD' !== get_woocommerce_currency() ) {
			return true;
		}
		return array() === $this->configured_networks( true );
	}

	/**
	 * Admin options screen with setup warnings.
	 */
	public function admin_options() {
		// Setup checklist + verdict, from option/cache reads only
		// (no RPC): a merchant who just saved must be able to tell
		// "I am charging now" from "still hidden, and why" without
		// opening the storefront. Derived from the same conditions
		// is_available() enforces, so the verdict cannot lie.
		$panel_networks = $this->configured_networks( true );
		$panel_labels   = array();
		foreach ( array_keys( $panel_networks ) as $panel_network ) {
			$panel_labels[] = self::network_label( $panel_network );
		}
		$panel_currency_ok = 'USD' === get_woocommerce_currency();
		$panel_enabled     = $this->gateway_enabled();
		$panel_test_on     = 'yes' === $this->get_option( 'test_mode', 'no' );
		$panel_visible     = self::woocommerce_version_ok() && $panel_enabled
			&& $panel_currency_ok && null !== $this->adjustment_config()
			&& array() !== $panel_networks;
		echo '<div class="notice ' . ( $panel_visible ? 'notice-success' : 'notice-warning' ) . '"><p><strong>'
			. esc_html( $panel_visible
				? __( 'Zorvanx Payment Gateway for USDT is visible at checkout.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
				: __( 'Zorvanx Payment Gateway for USDT is hidden at checkout. Complete the checklist below, then save.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) )
			. '</strong></p><ul>';
		echo '<li>' . ( $panel_currency_ok ? '&#10003; ' : '&#10007; ' )
			. esc_html__( 'Store currency is USD (1 USD = 1 USDT).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</li>';
		echo '<li>' . ( array() !== $panel_labels ? '&#10003; ' : '&#10007; ' )
			. esc_html( array() !== $panel_labels
				? sprintf(
					/* translators: %s: comma-separated active network labels */
					__( 'Wallet configured for: %s.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					implode( ', ', $panel_labels )
				)
				: __( 'Paste at least one wallet address below (leave a network empty to keep it off; never paste a private key or seed phrase).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) )
			. '</li>';
		echo '<li>' . ( $panel_enabled ? '&#10003; ' : '&#10007; ' )
			. esc_html__( 'Gateway enabled (Enable Zorvanx Payment Gateway for USDT, below).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</li>';
		echo '<li>' . ( $panel_test_on ? '&#9888; ' : '&#10003; ' )
			. esc_html( $panel_test_on
				? __( 'Test mode is ON: only staff can check out with this gateway. Turn it off before selling.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
				: __( 'Test mode is off.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ) . '</li>';
		echo '</ul><p>'
			. esc_html__( 'To test before opening: enable test mode below, place an order as staff, generate its token in the order meta box and submit that token as the transaction ID (test mode switches itself off after 2 hours). Then turn test mode off and make one small real payment per network you open, from your own wallet.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		if ( function_exists( 'admin_url' ) ) {
			echo ' <a href="' . esc_url( admin_url( 'admin.php?page=usdtpay-reconciliation' ) ) . '">'
				. esc_html__( 'Check RPC health and import wallet addresses', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</a>';
		}
		echo '</p></div>';
		$external_list = array();
		foreach ( USDTPay_Networks::all() as $external_id => $external_network ) {
			$external_hosts = array();
			foreach ( isset( $external_network['rpcs'] ) && is_array( $external_network['rpcs'] ) ? $external_network['rpcs'] : array() as $rpc_url ) {
				$rpc_host = is_string( $rpc_url ) ? wp_parse_url( $rpc_url, PHP_URL_HOST ) : null;
				$rpc_path = is_string( $rpc_url ) ? wp_parse_url( $rpc_url, PHP_URL_PATH ) : null;
				if ( is_string( $rpc_host ) && '' !== $rpc_host ) {
					$external_hosts[] = $rpc_host . ( is_string( $rpc_path ) && '/' !== $rpc_path ? rtrim( $rpc_path, '/' ) : '' );
				}
			}
			$external_list[] = self::network_label( $external_id ) . ': ' . implode( ', ', $external_hosts );
		}
		echo '<div class="notice notice-info"><p>' . esc_html( sprintf(
			/* translators: %s: per-network public endpoint hosts, generated from the network registry */
			__( 'External services: configuring a network instructs this server to contact that network\'s public endpoints (%s). Verification sends the customer\'s TXID/signature to the configured networks, wrong-network sweep included (for TON the merchant address is sent to Toncenter instead of the TXID), the operators see this server\'s IP address, and Solana/TON candidate addresses are sent for the wallet-owner check when saved, imported (including the import preview) or typed as a refund address. Do not configure a network whose endpoints or terms you do not accept; see External services in the plugin readme for the operators, their terms and exactly what is sent.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			implode( '; ', $external_list )
		) ) . '</p></div>';
		if ( ! self::woocommerce_version_ok() ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Zorvanx Payment Gateway for USDT requires WooCommerce 8.2 or later, so the gateway is hidden at checkout. Existing orders keep their payment instructions. Update WooCommerce to re-enable checkout.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</strong></p></div>';
		}
		if ( self::settings_locked() ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'Wallet addresses, title, description, extra instructions, test mode (switching it OFF is always allowed), the final order status, the crypto price adjustment, minimum confirmations, the payment window and the enabled/disabled state are locked by the USDTPAY_LOCK_ADDRESSES constant in wp-config.php and cannot be changed here. Emergency: to disable the gateway or change a locked value, remove or set USDTPAY_LOCK_ADDRESSES to false in wp-config.php first. Verify the effective addresses below are really yours before relying on the lock.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</p></div>';
		}
		if ( self::addresses_constant_defined() && ! is_array( USDTPAY_ADDRESSES ) ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'USDTPAY_ADDRESSES is defined in wp-config.php but is not an array, so Zorvanx Payment Gateway for USDT is DISABLED (fail-closed): no network is offered and the addresses stored in the database are NOT used as a fallback. Fix the constant to an array like array( \'trc20\' => \'T...\' ) or remove it.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</strong></p></div>';
		} elseif ( self::addresses_constant_defined() ) {
			if ( ! self::settings_locked() ) {
				// Strong warning: the constant locks ADDRESSES only.
				echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'USDTPAY_ADDRESSES locks only the wallet addresses. Sensitive settings (test mode, enabled, adjustment, title/description/instructions, final status, confirmations, expiry, TronGrid API key) can still be changed here and via REST. Define USDTPAY_LOCK_ADDRESSES as true in wp-config.php to lock them too.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</strong></p></div>';
			}
			echo '<div class="notice notice-info"><p>' . esc_html__( 'Wallet addresses are defined by the USDTPAY_ADDRESSES constant in wp-config.php and are the only ones used. The address fields below are read-only, are not saved, and any copies stored in the database are cleared on save so they cannot silently become live if the constant is removed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</p></div>';
			$invalid = $this->invalid_constant_networks();
			if ( array() !== $invalid ) {
				echo '<div class="notice notice-error"><p><strong>' . esc_html(
					sprintf(
						/* translators: %s: comma-separated network ids */
						__( 'USDTPAY_ADDRESSES contains invalid entries for: %s. Those networks are not offered. Check the network ids and that each address is valid for its network.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						implode( ', ', $invalid )
					)
				) . '</strong></p></div>';
			}
		}
		// Owner verdicts for effective Solana/TON addresses, from
		// the constant OR the database alike: definitive token
		// account = network disabled, unknown = active with a
		// persistent warning. This screen is admin context, so it
		// refreshes a stale/missing verdict (shared budget, locked)
		// instead of leaving the decision to a visitor render.
		self::refresh_owner_verdicts( false );
		foreach ( self::effective_owner_addresses() as $owner_network => $owner_address ) {
			$verdict = self::token_account_verdict_cache_only( $owner_network, $owner_address );
			if ( 'token_account' === $verdict ) {
				echo '<div class="notice notice-error"><p><strong>' . esc_html( sprintf(
					/* translators: %s: network label */
					__( 'The configured %s address is a token account (Solana ATA / TON jetton wallet), not a wallet owner address, so that network is DISABLED for new orders and pending orders on it are told not to pay. Replace it with the wallet owner address.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					self::network_label( $owner_network )
				) ) . '</strong></p></div>';
			} elseif ( 'unknown' === $verdict ) {
				echo '<div class="notice notice-warning"><p>' . esc_html( sprintf(
					/* translators: %s: network label */
					__( 'Warning: the configured %s address could not be checked on-chain to confirm it is a wallet owner address and not a token account. The network stays active; verify it is the owner address yourself. The check retries automatically in admin/cron.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					self::network_label( $owner_network )
				) ) . '</p></div>';
			}
		}
		$configured = $this->configured_networks();
		if ( array() !== $configured && ( self::settings_locked() || self::addresses_constant_defined() ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'Effective wallet addresses currently being charged to:', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</p><ul>';
			foreach ( $configured as $network_id => $address ) {
				echo '<li>' . esc_html( self::network_label( $network_id ) ) . ' (' . esc_html( self::network_issuer( $network_id ) ) . '): <code style="word-break:break-all">' . esc_html( $address ) . '</code></li>';
			}
			echo '</ul></div>';
		}
		if ( null === $this->adjustment_config() ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'The crypto price adjustment is invalid (check the type and value: plain decimal, dot or comma, percent above -100 and at most 1000, fixed between -1000000 and 1000000). The gateway stays hidden at checkout until it is fixed; no amount is guessed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</strong></p></div>';
		}
		if ( ( function_exists( 'get_option' ) && get_option( 'usdtpay_settings_mail_failed', '' ) )
			|| ( function_exists( 'get_transient' ) && get_transient( 'usdtpay_settings_mail_failed' ) ) ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'The last settings-change alert email could not be sent by WordPress. Check that outgoing mail works, or address changes may go unnoticed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</strong></p></div>';
		}
		if ( 'yes' === $this->get_option( 'test_mode', 'no' ) ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Test mode is ON: test orders can be completed with no real payment by submitting a random per-order token generated by an admin in the order meta box (single use; the word "test" is not accepted). Test mode switches itself off 2 hours after it was enabled. Turn it off before selling.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</strong></p></div>';
		}
		if ( 'USD' !== get_woocommerce_currency() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Zorvanx Payment Gateway for USDT requires the store currency to be USD (1 USD = 1 USDT). The gateway stays hidden at checkout until the currency is USD.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</p></div>';
		}
		$raw_addresses = self::raw_effective_addresses();
		if ( PHP_INT_SIZE < 8 ) {
			if ( isset( $raw_addresses['solana'] ) && '' !== $raw_addresses['solana'] ) {
				echo '<div class="notice notice-warning"><p>' . esc_html__( 'This server runs 32-bit PHP, so Solana is not offered for new orders: its USDT token account cannot be derived or verified there. Existing Solana orders keep their instructions and are never auto-credited on this build; reconcile them manually or move to 64-bit PHP.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</p></div>';
			}
			// Mixed-case (EIP-55 checksummed) EVM addresses also fail
			// closed on 32-bit PHP: the checksum needs 64-bit Keccak
			// lanes, so those networks silently disappear from
			// checkout unless this is said out loud.
			$mixed_evm = array();
			foreach ( USDTPay_Networks::all() as $network_id => $network_config ) {
				if ( 'evm' !== $network_config['address_type'] || ! isset( $raw_addresses[ $network_id ] ) ) {
					continue;
				}
				$candidate = trim( $raw_addresses[ $network_id ] );
				if ( 1 === preg_match( '/^0[xX][0-9a-fA-F]{40}$/', $candidate )
					&& 1 === preg_match( '/[a-f]/', substr( $candidate, 2 ) )
					&& 1 === preg_match( '/[A-F]/', substr( $candidate, 2 ) ) ) {
					$mixed_evm[] = self::network_label( $network_id );
				}
			}
			if ( array() !== $mixed_evm ) {
				echo '<div class="notice notice-error"><p><strong>' . esc_html( sprintf(
					/* translators: %s: comma-separated network labels */
					__( 'This server runs 32-bit PHP, so the EIP-55 checksum of mixed-case EVM addresses cannot be verified and these networks are NOT offered: %s. Move to 64-bit PHP to use checksummed addresses. Do not simply lowercase an address to make it appear unless you have verified every character against your wallet: uniform-case addresses carry no typo protection.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					implode( ', ', $mixed_evm )
				) ) . '</strong></p></div>';
			}
		}
		if ( array() === $configured && ! self::addresses_constant_defined()
			&& array() === array_filter( $raw_addresses ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Add at least one valid wallet address on any supported network or the gateway stays hidden at checkout. Use an address you control; never enter a private key or seed phrase.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</p></div>';
		}
		parent::admin_options();
	}

	/**
	 * Network submitted at checkout, sanitized but not yet whitelisted.
	 *
	 * WooCommerce verifies the checkout / order-pay nonce before
	 * validate_fields() and process_payment() run; payment_fields() only
	 * uses the value to preselect a radio. Callers must still whitelist the
	 * result against configured_networks(): an explicitly submitted network
	 * that is not configured is an error, never silently replaced, so this
	 * helper must not collapse unknown values into "absent".
	 *
	 * @return string|false|null Sanitized network id, false when the field
	 *                           was submitted in a non-scalar form (array),
	 *                           null when it was not submitted at all.
	 */
	private function submitted_network() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce; see docblock.
		if ( ! isset( $_POST['usdtpay_network'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- presence only.
			return null;
		}
		$raw_network = wp_unslash( $_POST['usdtpay_network'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- type-checked next, strict regex below.
		if ( ! is_string( $raw_network ) ) {
			return false;
		}
		// Strict: trim + lowercase only. sanitize_key() would silently
		// "correct" 'ton!' to 'ton'; an explicitly submitted value that
		// is not a clean network id is invalid (false), never repaired.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce; see docblock.
		$raw = strtolower( trim( $raw_network ) );
		return 1 === preg_match( '/^[a-z0-9_-]+$/', $raw ) ? $raw : false;
	}

	/**
	 * Network choice carried inside the serialized checkout form.
	 *
	 * On a classic-checkout fragment refresh (?wc-ajax=update_order_review)
	 * WooCommerce sends the whole form serialized in $_POST['post_data'];
	 * custom fields do not exist as top-level POST keys there, so reading
	 * only $_POST['usdtpay_network'] silently resets the customer's radio
	 * to the first network. This is preselection only: validation and
	 * process_payment() keep using the top-level field of the real submit.
	 *
	 * @return string|null Sanitized network id, or null when absent/invalid.
	 */
	private function submitted_network_from_post_data() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- preselection only; WooCommerce verifies the checkout nonce.
		$raw = isset( $_POST['post_data'] ) ? wp_unslash( $_POST['post_data'] ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- serialized form, parsed and regex-validated below.
		if ( ! is_string( $raw ) || strlen( $raw ) > 65536 ) {
			return null;
		}
		$parsed = array();
		parse_str( $raw, $parsed );
		if ( ! isset( $parsed['usdtpay_network'] ) || ! is_string( $parsed['usdtpay_network'] ) ) {
			return null;
		}
		$raw = strtolower( trim( $parsed['usdtpay_network'] ) );
		return 1 === preg_match( '/^[a-z0-9_-]+$/', $raw ) ? $raw : null;
	}

	/**
	 * Classic checkout fields: description + network choice.
	 */
	/**
	 * Checkout-terms fingerprint: everything a customer agrees to
	 * at render (networks+addresses+contract/decimals, adjustment,
	 * test mode, enabled, currency, title/description). A stale
	 * form whose terms changed since render is rejected on a
	 * fresh snapshot; an existing snapshot resumes frozen terms.
	 */
	public static function checkout_fingerprint( $settings, $configured ) {
		$networks = array();
		foreach ( (array) $configured as $id => $address ) {
			$def = USDTPay_Networks::get( $id );
			$networks[] = array(
				$id,
				USDTPay_Validator::canonical_address( $id, (string) $address ),
				$def ? (string) $def['contract'] : '',
				$def ? (int) $def['decimals'] : 0,
			);
		}
		sort( $networks );
		$settings = is_array( $settings ) ? $settings : array();
		// The real settings key is adjustment_value (the form field);
		// hashing a non-existent 'adjustment' key left the value the
		// customer agreed to outside the fingerprint (z2 / 03-H1).
		// Normalize through the same validated config both checkouts
		// charge with, so equivalent spellings (1, 1.0, 1,0) keep a
		// legitimate form valid while a real change invalidates it.
		// An invalid stored adjustment hashes as its raw text: it can
		// never match a fingerprint minted from a valid config.
		$adjustment = self::adjustment_config_from_settings( $settings );
		if ( null !== $adjustment ) {
			$adjustment_key = 'none' === $adjustment['type']
				? 'none'
				: $adjustment['type'] . ':' . self::format_decimal( $adjustment['value'] );
		} else {
			$raw_value = isset( $settings['adjustment_value'] ) && is_scalar( $settings['adjustment_value'] )
				? (string) $settings['adjustment_value'] : '';
			$raw_type = isset( $settings['adjustment_type'] ) && is_string( $settings['adjustment_type'] )
				? $settings['adjustment_type'] : '';
			$adjustment_key = 'invalid:' . $raw_type . ':' . trim( $raw_value );
		}
		$test = function_exists( 'usdtpay_test_mode_active' )
			? usdtpay_test_mode_active()
			: self::test_stamp_valid( $settings );
		return hash( 'sha256', (string) wp_json_encode( array(
			$networks,
			$adjustment_key,
			$test ? 'test' : 'live',
			(string) ( $settings['enabled'] ?? '' ),
			function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			(string) ( $settings['title'] ?? '' ),
			(string) ( $settings['description'] ?? '' ),
		) ) );
	}

	/** Fail-closed test stamp check without the main helper. */
	public static function test_stamp_valid( $settings ) {
		if ( ! is_array( $settings ) || 'yes' !== ( $settings['enabled'] ?? '' )
			|| 'yes' !== ( $settings['test_mode'] ?? '' ) ) {
			return false;
		}
		$enabled_at = (int) get_option( 'usdtpay_test_enabled_at', 0 );
		$ttl = defined( 'USDTPAY_TEST_MODE_TTL' ) ? USDTPAY_TEST_MODE_TTL : 2 * HOUR_IN_SECONDS;
		return $enabled_at > 0 && $enabled_at <= time() && time() <= $enabled_at + $ttl;
	}

	public static function current_user_can_test_checkout() {
		return function_exists( 'current_user_can' )
			&& ( current_user_can( 'manage_woocommerce' ) || current_user_can( 'edit_shop_orders' ) );
	}

	public function payment_fields() {
		if ( $this->test_mode_active_now() ) {
			echo '<p role="alert"><strong>' . esc_html__( 'TEST MODE: this is a test order. Do NOT send real USDT; it will not be fulfilled as a real paid order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</strong></p>';
		}
		echo '<input type="hidden" name="usdtpay_config_fingerprint" value="'
			. esc_attr( self::checkout_fingerprint( $this->settings, $this->configured_networks() ) ) . '" />';
		if ( $this->description ) {
			echo wp_kses_post( wpautop( wptexturize( $this->description ) ) );
		}
		echo '<p><small>' . esc_html__( 'We verify your transaction ID by querying the public endpoints of this network (and, for wrong-network detection, the other networks this store has configured); for TON the store wallet address is sent to Toncenter instead of the TXID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</small></p>';
		$networks   = $this->configured_networks( true );
		$adjustment = $this->adjustment_config();
		$notice     = self::adjustment_notice_text( $adjustment );
		if ( '' !== $notice ) {
			echo '<p>' . esc_html( $notice ) . '</p>';
		}
		if ( null !== $adjustment ) {
			$cart_total = $this->cart_total_for_precheck();
			if ( null !== $cart_total && null === $this->adjusted_amount( $cart_total ) ) {
				echo '<p role="alert"><strong>' . esc_html__( 'USDT payment cannot be used for this cart total with the current price adjustment. Please choose another payment method or contact the store.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</strong></p>';
			} elseif ( null !== $cart_total && 'none' !== $adjustment['type'] ) {
				$estimated = $this->adjusted_amount( $cart_total );
				if ( null !== $estimated ) {
					echo '<p>' . esc_html( sprintf(
						/* translators: %s: estimated USDT amount before the unique fraction */
						__( 'Estimated amount for this cart: about %s USDT, plus a unique fraction of less than 0.01 USDT that identifies your order. The exact amount is shown after placing the order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						$estimated
					) ) . '</p>';
				}
			}
		}
		if ( array() === $networks ) {
			return;
		}
		// Always name the network(s) before the order exists, including when
		// only one is configured, with issuer status and token contract so
		// USDT0/bridged deployments are never mistaken for native Tether.
		// Preselect the customer's submitted choice (checkout fragment
		// refreshes re-render these fields) or, on order-pay, the network of
		// the order's existing snapshot, which cannot be changed there.
		$preselected      = null;
		$snapshot_locked  = null;
		$submitted_choice = $this->submitted_network();
		if ( ! is_string( $submitted_choice ) ) {
			// Fragment refresh: the choice travels inside post_data.
			$submitted_choice = $this->submitted_network_from_post_data();
		}
		if ( is_string( $submitted_choice ) && isset( $networks[ $submitted_choice ] ) ) {
			$preselected = $submitted_choice;
		}
		if ( null === $preselected && function_exists( 'get_query_var' ) ) {
			$pay_order_id = absint( get_query_var( 'order-pay' ) );
			if ( $pay_order_id > 0 ) {
				$pay_order = wc_get_order( $pay_order_id );
				// Only reveal an existing order's snapshot network to a
				// request authorized for that order (owner/staff/key).
				if ( $pay_order && $this->id === $pay_order->get_payment_method() && $this->can_view_payment_box( $pay_order ) ) {
					$snapshot_network = $pay_order->get_meta( '_usdtpay_network' );
					if ( is_string( $snapshot_network ) && isset( $networks[ $snapshot_network ] ) ) {
						// The snapshot network is frozen: it wins over
						// any submitted choice, which process_payment
						// would only reject after the fact.
						$preselected     = $snapshot_network;
						$snapshot_locked = $snapshot_network;
					}
				}
			}
		}
		$expiry_hours = self::effective_int_setting( $this->get_option( 'expiry_hours', '24' ), 24, 720 );
		echo '<p>' . esc_html( sprintf(
			/* translators: %d: payment window in hours */
			__( 'After placing the order you will see the exact USDT amount, the wallet address and a QR/wallet link. You will have %d hour(s) to pay on the network you choose here; the network cannot be changed after the order is created, so choose the network where your USDT is. You also need that network coin for the transfer fee, on top of the USDT amount. Pay from your own wallet, not directly from an exchange (an exchange may deduct its fee from the amount sent). After paying, paste the transaction ID on the order page; verification then takes as long as that network needs to confirm.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			$expiry_hours
		) ) . '</p>';
		if ( null !== $snapshot_locked ) {
			echo '<p>' . esc_html( sprintf(
				/* translators: %s: network label frozen in the order snapshot */
				__( 'This order already has payment instructions on %s, so the network cannot be changed here.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				self::network_label( $snapshot_locked )
			) ) . '</p>';
		}
		echo '<fieldset class="form-row form-row-wide usdtpay-networks"><legend>' . esc_html__( 'Network you will pay on', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</legend>';
		$first = true;
		foreach ( array_keys( $networks ) as $network ) {
			$config   = USDTPay_Networks::get( $network );
			$issuer   = self::network_issuer( $network );
			$contract = null !== $config && isset( $config['contract'] ) ? (string) $config['contract'] : '';
			$detail   = '' !== $issuer ? ' — ' . $issuer : '';
			if ( null !== $config && ! empty( $config['native'] ) ) {
				$detail .= ' · ' . sprintf(
					/* translators: %s: native coin symbol for the network fee */
					__( 'network fee in %s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$config['native']
				);
			}
			$detail_id = function_exists( 'wp_unique_id' ) ? wp_unique_id( 'usdtpay-network-detail-' ) : 'usdtpay-network-detail-' . $network;
			if ( count( $networks ) > 1 ) {
				$disabled = null !== $snapshot_locked && $network !== $snapshot_locked;
				printf(
					'<label style="display:block;min-height:44px;padding:10px 12px;cursor:%s"><input type="radio" name="usdtpay_network" value="%s"%s%s required aria-describedby="%s"> %s%s</label>',
					$disabled ? 'default' : 'pointer',
					esc_attr( $network ),
					( null !== $preselected ? $network === $preselected : $first ) ? ' checked' : '',
					$disabled ? ' disabled' : '',
					esc_attr( $detail_id ),
					esc_html( self::network_label( $network ) ),
					esc_html( $detail )
				);
			} else {
				// Single network still submits its id: if the configured
				// network changes between render and submit, process_payment
				// rejects the mismatch instead of silently substituting the
				// new network. On order-pay with a snapshot on another
				// network this likewise rejects explicitly, as it should.
				printf(
					'<span style="display:block"><strong>%s</strong>%s</span><input type="hidden" name="usdtpay_network" value="%s">',
					esc_html( self::network_label( $network ) ),
					esc_html( $detail ),
					esc_attr( $network )
				);
			}
			if ( '' !== $contract ) {
				printf(
					'<span id="%s" style="display:block"><small>%s <code dir="ltr" style="word-break:break-all">%s</code></small></span>',
					esc_attr( $detail_id ),
					esc_html__( 'Token contract:', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					esc_html( $contract )
				);
			}
			if ( 'trc20' === $network ) {
				echo '<span style="display:block"><small>' . esc_html__( 'TRON transfers also need energy/bandwidth: keep some extra TRX in your wallet, as the network fee may be burned in TRX if you have no energy. The fee is not deducted from the USDT amount.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</small></span>';
			}
			if ( 'solana' === $network ) {
				echo '<span style="display:block"><small>' . esc_html__( 'Solana: the address shown after placing the order is the store wallet (owner) address. Send to that address exactly as shown; do not substitute a USDT token account / associated token account (ATA) address.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</small></span>';
			}
			if ( 'ton' === $network ) {
				echo '<span style="display:block"><small>' . esc_html__( 'TON: the address shown after placing the order is the store wallet (owner) address. Send USDT as a jetton transfer to that address exactly as shown; do not substitute a USDT jetton wallet address, and do not send native TON.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</small></span>';
			}
			$first = false;
		}
		echo '</fieldset>';
	}

	/**
	 * Current cart total as a decimal string for adjustment prechecks,
	 * or null when there is no usable cart (order-pay, tests, empty).
	 *
	 * @return string|null
	 */
	private function cart_total_for_precheck() {
		// On order-pay the cart may hold an unrelated purchase; the
		// order total is judged in process_payment() instead. The same
		// applies under REST (Blocks payment of an existing order has
		// no order-pay query var and may carry an unrelated cart).
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return null;
		}
		if ( function_exists( 'get_query_var' ) && absint( get_query_var( 'order-pay' ) ) > 0 ) {
			return null;
		}
		if ( ! function_exists( 'WC' ) || ! WC() || ! isset( WC()->cart ) || ! WC()->cart
			|| ! method_exists( WC()->cart, 'get_total' ) ) {
			return null;
		}
		try {
			$total = WC()->cart->get_total( 'edit' );
		} catch ( Throwable $e ) {
			return null;
		}
		if ( is_float( $total ) ) {
			return is_finite( $total ) && $total > 0 ? sprintf( '%.6F', $total ) : null;
		}
		if ( ! is_string( $total ) && ! is_numeric( $total ) ) {
			return null;
		}
		$parsed = self::parse_decimal( (string) $total );
		if ( null === $parsed || $parsed['negative'] ) {
			return null;
		}
		$micro = self::decimal_to_micro( $parsed, true );
		return null !== $micro && '0' !== $micro ? (string) $total : null;
	}

	/**
	 * Validate the classic checkout network choice before an order is created.
	 *
	 * An explicitly submitted network that is not configured is an error,
	 * never silently replaced with another network. The adjustment is
	 * also prechecked against the cart total here, so an impossible
	 * amount fails before an order exists instead of in process_payment().
	 *
	 * @return bool
	 */
	public function validate_fields() {
		if ( $this->test_mode_active_now() && ! self::current_user_can_test_checkout() ) {
			wc_add_notice( __( 'TEST MODE: this gateway is in test mode and is not accepting real orders. Do NOT send real USDT.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return false;
		}
		$submitted_fingerprint = isset( $_POST['usdtpay_config_fingerprint'] ) && is_string( $_POST['usdtpay_config_fingerprint'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Woo checkout nonce verified by core.
			? strtolower( trim( sanitize_text_field( wp_unslash( $_POST['usdtpay_config_fingerprint'] ) ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! hash_equals( self::checkout_fingerprint( $this->settings, $this->configured_networks() ), $submitted_fingerprint ) ) {
			wc_add_notice( __( 'The USDT payment terms changed since this checkout was loaded. Reload the checkout and review them before ordering.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return false;
		}
		if ( ! self::woocommerce_version_ok()
			|| ! $this->gateway_enabled()
			|| ( function_exists( 'get_woocommerce_currency' ) && 'USD' !== get_woocommerce_currency() )
			|| null === $this->adjustment_config() ) {
			wc_add_notice( __( 'USDT payment is temporarily unavailable. Please choose another payment method or contact the store.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return false;
		}
		$networks = $this->configured_networks( true );
		if ( array() === $networks ) {
			wc_add_notice( __( 'USDT payment is temporarily unavailable. Please choose another payment method or contact the store.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return false;
		}
		$cart_total = $this->cart_total_for_precheck();
		if ( null !== $cart_total && null === $this->adjusted_amount( $cart_total ) ) {
			wc_add_notice( __( 'USDT payment cannot be used for this cart total with the current price adjustment. Please choose another payment method or contact the store.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return false;
		}
		$chosen = $this->submitted_network();
		if ( null === $chosen ) {
			// Required even with a single configured network: the
			// classic form always submits it (radio or hidden field),
			// so a missing field means a cached/stale form or a
			// stripped field, and silently assuming the only network
			// could charge on a network that changed after render.
			wc_add_notice( __( 'Please choose the USDT network you will pay on. If no network choice is shown, reload the checkout page and try again; your payment network was not assumed for you.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return false;
		}
		if ( ! is_string( $chosen ) || ! isset( $networks[ $chosen ] ) ) {
			wc_add_notice( __( 'The USDT network you selected is not available. Please choose one of the networks shown and try again; your payment network was not changed for you.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return false;
		}
		return true;
	}

	/**
	 * Whether a stored snapshot is internally coherent and still matches
	 * the order it claims to pay for: network/address valid, contract and
	 * decimals equal to the current registry, base + suffix = expected
	 * amount, base recomputed from the CURRENT order total with the
	 * SNAPSHOT adjustment, a real expiry, and a test flag. Anything else
	 * (edited total/currency, cloned or corrupted meta, legacy snapshot
	 * without expiry) fails closed instead of being resumed, emailed or
	 * shown as payable instructions. Public static so the verifier
	 * (main file) can require the same coherence before any
	 * auto-payment/claim, not only resume/box/email.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $network Snapshot network.
	 * @param string   $address Snapshot address.
	 * @param string   $amount  Snapshot expected amount.
	 * @return bool
	 */
	/**
	 * Strict integer from order meta: an int, or a decimal integer
	 * string. Floats, "123abc", arrays and booleans are not
	 * integers here, however (int) would cast them.
	 *
	 * @param mixed $value Meta value.
	 * @return int|null
	 */
	private static function strict_meta_int( $value ) {
		if ( is_int( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^-?\d{1,18}$/', trim( $value ) ) ) {
			return (int) trim( $value );
		}
		return null;
	}

	public static function snapshot_is_coherent( $order, $network, $address, $amount ) {
		$config = is_string( $network ) ? USDTPay_Networks::get( $network ) : null;
		if ( null === $config || ! USDTPay_Networks::is_valid_address( $network, $address ) ) {
			return false;
		}
		if ( method_exists( $order, 'get_currency' ) && 'USD' !== $order->get_currency() ) {
			return false;
		}
		$expires_at = self::strict_meta_int( $order->get_meta( '_usdtpay_expires_at' ) );
		if ( null === $expires_at || $expires_at <= 0 ) {
			return false; // No expiry is never an infinite payment window.
		}
		// A legitimate snapshot never expires more than the maximum
		// payment window (720h) from now, stamp or no stamp: a
		// legacy/cloned snapshot with no creation stamp and an
		// expiry years out is not payable for a decade.
		if ( $expires_at > time() + 720 * 3600 + 300 ) {
			return false;
		}
		// Snapshot creation time (the verifier's not_before anchor):
		// the sealed stamp AND the legacy stamps an older version
		// may have left (_usdtpay_created_at/_usdtpay_snapshot_at)
		// are all validated the same way. A legacy stamp must not
		// skip validation just because the sealed one is absent or
		// valid: whichever stamp a consumer picks, it has passed
		// here. Each present stamp must be a strict integer, a real
		// past instant inside the payment window, and not predate
		// the order (cloned/imported meta). All absent is a
		// pre-seal legacy snapshot; the main file falls back to the
		// order creation time there.
		$date_created  = method_exists( $order, 'get_date_created' ) ? $order->get_date_created() : null;
		$order_created = is_object( $date_created ) && method_exists( $date_created, 'getTimestamp' )
			? (int) $date_created->getTimestamp() : 0;
		if ( $order_created > 0 && $expires_at > $order_created + 720 * 3600 + 300 ) {
			return false; // Window longer than any snapshot may have.
		}
		foreach ( array( '_usdtpay_snapshot_created_at', '_usdtpay_created_at', '_usdtpay_snapshot_at' ) as $created_key ) {
			$created_raw = $order->get_meta( $created_key );
			if ( null === $created_raw || '' === $created_raw ) {
				continue;
			}
			$created_at = self::strict_meta_int( $created_raw );
			if ( null === $created_at
				|| $created_at <= 300
				|| $created_at > $expires_at
				|| $created_at > time() + 300
				|| $expires_at - $created_at > 720 * 3600
				|| ( $order_created > 0 && $created_at < $order_created - 300 ) ) {
				return false;
			}
		}
		// TON coherence: the sealed random comment is the binding the
		// verifier enforces, so a TON snapshot without one (or with a
		// guessable/order-derived one) is not payable instructions.
		// Bounded length: the emitted comment is 12 hex chars and
		// the deep-link text caps at 64, so a longer sealed comment
		// could never survive the QR intact.
		if ( 'ton' === $network ) {
			$ton_comment = $order->get_meta( '_usdtpay_ton_comment' );
			if ( ! is_string( $ton_comment )
				|| 1 !== preg_match( '/^USDT payment [0-9a-f]{12,51}$/', trim( $ton_comment ) ) ) {
				return false;
			}
		}
		$contract = $order->get_meta( '_usdtpay_contract' );
		if ( ! is_string( $contract ) || '' === trim( $contract )
			|| self::canonical_address( $network, trim( $contract ) )
				!== self::canonical_address( $network, (string) $config['contract'] ) ) {
			return false;
		}
		$decimals = self::strict_meta_int( $order->get_meta( '_usdtpay_decimals' ) );
		if ( null === $decimals || $decimals !== (int) $config['decimals'] ) {
			return false;
		}
		$test_meta = $order->get_meta( '_usdtpay_test' );
		if ( ! in_array( $test_meta, array( 'yes', 'no' ), true ) ) {
			return false;
		}
		// A test snapshot must carry its sealed epoch; without it a
		// later test window could re-arm this order. Epochs are
		// counters: a negative one is corrupt, never coherent.
		$test_epoch = self::strict_meta_int( $order->get_meta( '_usdtpay_test_epoch' ) );
		if ( 'yes' === $test_meta && ( null === $test_epoch || $test_epoch < 0 ) ) {
			return false;
		}
		$snapshot_epoch_raw = $order->get_meta( '_usdtpay_test_snapshot_epoch' );
		if ( null !== $snapshot_epoch_raw && '' !== $snapshot_epoch_raw ) {
			$snapshot_epoch = self::strict_meta_int( $snapshot_epoch_raw );
			if ( null === $snapshot_epoch || $snapshot_epoch < 0 ) {
				return false;
			}
		}
		// Issuer sealed in the snapshot must match the registry.
		// When the registry names an issuer, an absent/empty sealed
		// issuer is not a legacy pass: the distinction protected
		// nothing, and every snapshot this plugin writes seals it.
		$issuer          = $order->get_meta( '_usdtpay_issuer' );
		$registry_issuer = self::network_issuer( $network );
		if ( '' !== $registry_issuer ) {
			if ( ! is_string( $issuer ) || trim( $issuer ) !== $registry_issuer ) {
				return false;
			}
		} elseif ( null !== $issuer && '' !== $issuer
			&& ( ! is_string( $issuer ) || trim( $issuer ) !== $registry_issuer ) ) {
			return false;
		}
		$base   = $order->get_meta( '_usdtpay_base_amount' );
		$suffix = $order->get_meta( '_usdtpay_amount_suffix' );
		// Sealed amount format is strict: plain dot decimal, no
		// comma separator, no sign, no float. A comma amount may
		// parse here yet be unreservable/unverifiable downstream
		// (reservation keys and base-unit conversion are dot-only),
		// so "coherent" instructions must not carry one.
		$sealed_amount = static function ( $value ) {
			if ( is_int( $value ) ) {
				return $value >= 0;
			}
			return is_string( $value )
				&& 1 === preg_match( '/^\d+(\.\d+)?$/', trim( $value ) );
		};
		if ( ! $sealed_amount( $base ) || ! $sealed_amount( $suffix )
			|| ! $sealed_amount( $amount ) ) {
			return false;
		}
		$base_parsed   = self::parse_decimal( trim( (string) $base ) );
		$suffix_parsed = self::parse_decimal( trim( (string) $suffix ) );
		$amount_parsed = self::parse_decimal( trim( (string) $amount ) );
		if ( null === $base_parsed || null === $suffix_parsed || null === $amount_parsed
			|| $base_parsed['negative'] || $suffix_parsed['negative'] || $amount_parsed['negative'] ) {
			return false;
		}
		$base_micro   = self::decimal_to_micro( $base_parsed, false );
		$suffix_micro = self::decimal_to_micro( $suffix_parsed, false );
		$amount_micro = self::decimal_to_micro( $amount_parsed, false );
		if ( null === $base_micro || null === $suffix_micro || null === $amount_micro
			|| '0' === $base_micro
			|| self::signed_compare( $suffix_micro, '1' ) < 0
			|| self::signed_compare( $suffix_micro, '9999' ) > 0
			|| USDTPay_Validator::decimal_add( $base_micro, $suffix_micro ) !== $amount_micro ) {
			return false;
		}
		// The snapshot adjustment must reproduce the snapshot base from
		// the order total as it stands now: an edited total (or currency,
		// checked above) invalidates the frozen amount.
		$adjustment_meta_raw = $order->get_meta( '_usdtpay_adjustment' );
		$adjustment_meta     = is_string( $adjustment_meta_raw ) ? $adjustment_meta_raw : '';
		if ( 'none' === $adjustment_meta ) {
			$snapshot_adjustment = array(
				'type'  => 'none',
				'value' => null,
			);
		} elseif ( 1 === preg_match( '/^(percent|fixed):(-?\d+(\.\d+)?)$/', $adjustment_meta, $m ) ) {
			// Sealed adjustment value: strict dot decimal, as written
			// by process_payment (a comma form is corrupt meta).
			$snapshot_adjustment = self::adjustment_config_from_settings(
				array(
					'adjustment_type'  => $m[1],
					'adjustment_value' => $m[2],
				)
			);
			if ( null === $snapshot_adjustment ) {
				return false;
			}
		} else {
			return false;
		}
		$recomputed = self::adjusted_amount_with_adjustment( $order->get_total(), $snapshot_adjustment );
		if ( null === $recomputed ) {
			return false;
		}
		$recomputed_parsed = self::parse_decimal( $recomputed );
		return null !== $recomputed_parsed
			&& self::decimal_to_micro( $recomputed_parsed, false ) === $base_micro;
	}

	/**
	 * Whether this order has already been paid, including the persistent
	 * paid_at marker (a cleared status marker must not re-open payment).
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private function order_already_paid( $order ) {
		if ( function_exists( 'usdtpay_order_is_paid' ) ) {
			try {
				if ( usdtpay_order_is_paid( $order ) ) {
					return true;
				}
			} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- fall through to local checks.
			}
		}
		return $order->is_paid()
			|| ( method_exists( $order, 'get_date_paid' ) && $order->get_date_paid() )
			|| (int) $order->get_meta( '_usdtpay_paid_at' ) > 0
			|| in_array( (string) $order->get_meta( '_usdtpay_status' ), array( 'paid', 'paid_test', 'paid_manual' ), true );
	}

	/**
	 * Whether test mode is usable right now (TTL-aware when the main
	 * plugin helper is loaded, never the raw option alone).
	 *
	 * @return bool
	 */
	private function test_mode_active_now() {
		if ( function_exists( 'usdtpay_test_mode_active' ) ) {
			try {
				return (bool) usdtpay_test_mode_active();
			} catch ( Throwable $e ) {
				return false;
			}
		}
		// Fail closed without the main helper: valid stamp required.
		return self::test_stamp_valid( $this->settings );
	}

	/**
	 * Empty the checkout cart only when it is this order's cart: never on
	 * order-pay (query var, or the classic pay form outside REST), never
	 * when the order's cart hash proves the cart is a different purchase
	 * (Blocks order-pay / Store API payment of an existing order), and
	 * never from a client-controlled payment_data key alone.
	 *
	 * @param WC_Order $order Order just placed/resumed.
	 */
	private function maybe_empty_checkout_cart( $order ) {
		if ( ! function_exists( 'WC' ) || ! WC() || ! isset( WC()->cart ) || ! WC()->cart
			|| ! method_exists( WC()->cart, 'empty_cart' ) ) {
			return;
		}
		$is_rest = defined( 'REST_REQUEST' ) && REST_REQUEST;
		if ( function_exists( 'get_query_var' ) && absint( get_query_var( 'order-pay' ) ) === (int) $order->get_id() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- presence check only; WooCommerce verified the request. Ignored under REST, where payment_data keys are client-controlled.
		if ( ! $is_rest && isset( $_POST['woocommerce_pay'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- presence only, value never used.
			return;
		}
		// _cart_hash is internal Woo meta: get_meta() on it emits an
		// is_internal_meta_key doing-it-wrong notice on every checkout.
		// The dedicated getter reads the same prop without the notice.
		$order_cart_hash = method_exists( $order, 'get_cart_hash' )
			? (string) $order->get_cart_hash() : '';
		if ( '' !== $order_cart_hash && method_exists( WC()->cart, 'get_cart_hash' ) ) {
			$cart_hash = WC()->cart->get_cart_hash();
			if ( is_string( $cart_hash ) && '' !== $cart_hash && ! hash_equals( $order_cart_hash, $cart_hash ) ) {
				return;
			}
		}
		WC()->cart->empty_cart();
	}

	/**
	 * Place the order on hold pending on-chain verification.
	 *
	 * Serialized per order (same lock verification/expiry use) with a
	 * fresh re-read inside the lock, so concurrent submits, a cron
	 * cancellation or an admin edit between WooCommerce loading the
	 * order and this call cannot produce two snapshots, resurrect a
	 * cancelled order, or freeze a stale total/currency.
	 *
	 * @param int $order_id Order id.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$lock_name = 'usdtpay_o_' . (int) $order_id;
		$locked    = false;
		if ( function_exists( 'usdtpay_acquire_lock' ) ) {
			try {
				$locked = (bool) usdtpay_acquire_lock( $lock_name, 10 );
			} catch ( Throwable $e ) {
				$locked = false;
			}
			if ( ! $locked ) {
				wc_add_notice( __( 'This order is being processed right now. Please wait a moment and check your order page before paying again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
				return array( 'result' => 'failure' );
			}
		}
		try {
			return $this->process_payment_locked( $order_id );
		} finally {
			if ( $locked && function_exists( 'usdtpay_release_lock' ) ) {
				usdtpay_release_lock( $lock_name );
			}
		}
	}

	/**
	 * process_payment() body; caller holds the per-order lock.
	 *
	 * @param int $order_id Order id.
	 * @return array
	 */
	private function process_payment_locked( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( function_exists( 'usdtpay_fresh_order' ) ) {
			try {
				$fresh = usdtpay_fresh_order( (int) $order_id, $order );
				if ( $fresh && is_object( $fresh ) ) {
					$order = $fresh;
				}
			} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- keep the WooCommerce-loaded order.
			}
		}
		if ( ! $order || ! method_exists( $order, 'get_total' ) || ! method_exists( $order, 'get_meta' ) ) {
			wc_add_notice( __( 'Order not found.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		// Never take over an order that belongs to another payment method.
		$method = (string) $order->get_payment_method();
		if ( '' !== $method && $this->id !== $method ) {
			wc_add_notice( __( 'This order was placed with a different payment method and cannot be paid with USDT here. Please contact the store.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$status         = (string) $order->get_status();
		$snapshot_net_raw = $order->get_meta( '_usdtpay_network' );
		$snapshot_net   = is_string( $snapshot_net_raw ) ? $snapshot_net_raw : '';
		$snapshot_addr  = $order->get_meta( '_usdtpay_address' );
		$snapshot_addr  = is_string( $snapshot_addr ) ? trim( $snapshot_addr ) : '';
		$snapshot_amt   = $order->get_meta( '_usdtpay_expected_amount' );
		$snapshot_amt   = is_string( $snapshot_amt ) || is_numeric( $snapshot_amt ) ? trim( (string) $snapshot_amt ) : '';
		$usdt_status    = (string) $order->get_meta( '_usdtpay_status' );
		$submitted_txid = $order->get_meta( '_usdtpay_txid' );
		$submitted_txid = is_string( $submitted_txid ) ? trim( $submitted_txid ) : '';
		$has_snapshot   = '' !== $snapshot_net && '' !== $snapshot_addr && '' !== $snapshot_amt;

		if ( ! $has_snapshot ) {
			// Fresh snapshot only (resume keeps frozen terms):
			// test checkout is admin-only, and the rendered terms
			// fingerprint must still match (stale form / REST).
			if ( $this->test_mode_active_now() && ! self::current_user_can_test_checkout() ) {
				wc_add_notice( __( 'TEST MODE: this gateway is in test mode and is not accepting real orders. Do NOT send real USDT.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
				return array( 'result' => 'failure' );
			}
			$submitted_fingerprint = '';
			if ( isset( $_POST['usdtpay_config_fingerprint'] ) && is_string( $_POST['usdtpay_config_fingerprint'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Woo checkout nonce verified by core.
				$submitted_fingerprint = strtolower( trim( sanitize_text_field( wp_unslash( $_POST['usdtpay_config_fingerprint'] ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			} elseif ( '' !== (string) $order->get_meta( '_usdtpay_config_fingerprint' ) ) {
				$submitted_fingerprint = strtolower( trim( (string) $order->get_meta( '_usdtpay_config_fingerprint' ) ) );
			}
			if ( ! hash_equals( self::checkout_fingerprint( $this->settings, $this->configured_networks() ), $submitted_fingerprint ) ) {
				wc_add_notice( __( 'The USDT payment terms changed since this checkout was loaded. Reload the checkout and review them before ordering.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
				return array( 'result' => 'failure' );
			}
		}

		// Idempotency: a paid order is never re-snapshotted or charged
		// again — but only a compatible Woo status earns success. A
		// cancelled/refunded/failed order with a paid marker is terminal:
		// success there would lie to the customer and skip the cart.
		if ( $this->order_already_paid( $order ) ) {
			if ( in_array( $status, array( 'processing', 'completed', 'on-hold' ), true ) ) {
				$this->maybe_empty_checkout_cart( $order );
				return array(
					'result'   => 'success',
					'redirect' => $this->get_return_url( $order ),
				);
			}
			wc_add_notice( __( 'This order can no longer be paid. Please contact the store.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		// Explicit network choice (classic POST; Blocks payment data is also
		// surfaced through POST by WooCommerce and captured in order meta).
		$explicit_choice = $this->submitted_network();
		if ( false === $explicit_choice ) {
			wc_add_notice( __( 'The USDT network you selected is not valid. Please choose one of the networks shown and try again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		if ( $has_snapshot ) {
			// A payment attempt already exists for this order. Its network,
			// address, amount and expiry are frozen: re-entering checkout or
			// order-pay must not rewrite them (a payment may already have
			// been sent to the snapshot), extend the window, or clear a
			// submitted TXID. Resume the same instructions instead — but
			// only after revalidating that the order, the gateway and the
			// snapshot still agree with each other.
			if ( null !== $explicit_choice && $explicit_choice !== $snapshot_net ) {
				wc_add_notice(
					sprintf(
						/* translators: %s: network label */
						__( 'This order already has USDT payment instructions on %s, so the network cannot be changed here. Use the instructions on your order page, or contact the store before paying on any other network.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						self::network_label( $snapshot_net )
					),
					'error'
				);
				return array( 'result' => 'failure' );
			}
			if ( ! in_array( $status, array( 'pending', 'failed', 'on-hold' ), true ) ) {
				wc_add_notice( __( 'This order can no longer be paid. Please contact the store.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
				return array( 'result' => 'failure' );
			}
			if ( ! $this->gateway_enabled()
				|| ( function_exists( 'get_woocommerce_currency' ) && 'USD' !== get_woocommerce_currency() )
				|| 'USD' !== $order->get_currency() ) {
				wc_add_notice( __( 'USDT payment is not available for this order right now. Please contact the store before paying; do not send USDT yet.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
				return array( 'result' => 'failure' );
			}
			if ( ! self::snapshot_is_coherent( $order, $snapshot_net, $snapshot_addr, $snapshot_amt ) ) {
				wc_add_notice( __( 'The payment instructions for this order could not be verified against the current order total. Please contact the store before paying; do not send USDT yet.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
				return array( 'result' => 'failure' );
			}
			$expires = (int) $order->get_meta( '_usdtpay_expires_at' );
			if ( time() > $expires && '' === $submitted_txid ) {
				wc_add_notice( __( 'The payment window for this order has expired. Please contact the store before paying; do not send USDT to the old instructions.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
				return array( 'result' => 'failure' );
			}
			// Classified/terminal attempts never resume as payable: the
			// store must review them (overpaid/partial no longer
			// auto-complete). Confirming/underpaid may resume to the box.
			if ( in_array( $usdt_status, array( 'needs_review', 'overpaid', 'wrong_network', 'wrong_network_pending', 'failed', 'no_usdt', 'wrong_recipient' ), true ) ) {
				wc_add_notice( __( 'A USDT payment for this order is under review by the store. Do not pay again; please contact the store with your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
				return array( 'result' => 'failure' );
			}
			if ( '' !== $usdt_status && ! in_array( $usdt_status, array( 'awaiting_payment', 'confirming', 'underpaid', 'expired' ), true ) ) {
				wc_add_notice( __( 'The payment state for this order could not be verified. Please contact the store before paying; do not send USDT yet.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
				return array( 'result' => 'failure' );
			}
			if ( '' === $submitted_txid && $this->snapshot_address_mismatch( $snapshot_net, $snapshot_addr ) ) {
				wc_add_notice( __( 'The store wallet for this network changed after this order was placed. Please contact the store and wait for them to confirm the current address and amount before paying; do not send USDT to the old instructions.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
				return array( 'result' => 'failure' );
			}
			// The exact amount must still be reserved for THIS order
			// (legacy pre-reservation snapshot, clone, or a reservation
			// stolen after expiry): insert-or-fail, never resume payable
			// instructions another live order also holds. The reservation
			// outlives the window by the classified-review grace.
			if ( ! function_exists( 'usdtpay_reserve_unique_amount' ) ) {
				wc_add_notice( __( 'USDT payment is temporarily unavailable. Please contact the store before paying; do not send USDT yet.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
				return array( 'result' => 'failure' );
			}
			try {
				$reserved = usdtpay_reserve_unique_amount(
					$snapshot_net,
					$snapshot_addr,
					$snapshot_amt,
					(int) $order->get_id(),
					max( $expires, time() + 3600 ) + 30 * 86400
				);
			} catch ( Throwable $e ) {
				$reserved = null;
			}
			if ( true !== $reserved ) {
				wc_add_notice( __( 'The exact USDT amount for this order could not be reserved, so these instructions are not payable. Please contact the store before paying; do not send USDT yet.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
				return array( 'result' => 'failure' );
			}
			if ( '' === $method && method_exists( $order, 'set_payment_method' ) ) {
				$order->set_payment_method( $this->id );
				if ( method_exists( $order, 'set_payment_method_title' ) ) {
					$order->set_payment_method_title( $this->title );
				}
				if ( false === $order->save() ) {
					wc_add_notice( __( 'This order could not be updated. Please contact the store before paying; do not send USDT yet.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
					return array( 'result' => 'failure' );
				}
			}
			if ( '' === $submitted_txid && in_array( $usdt_status, array( '', 'expired' ), true ) ) {
				$order->update_meta_data( '_usdtpay_status', 'awaiting_payment' );
				if ( false === $order->save() ) {
					wc_add_notice( __( 'This order could not be updated. Please contact the store before paying; do not send USDT yet.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
					return array( 'result' => 'failure' );
				}
			}
			if ( 'on-hold' !== $status ) {
				$transitioned = $order->update_status(
					'on-hold',
					__( 'Resumed the existing USDT payment instructions for this order without changing the network, address, amount or expiry.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
				);
				if ( false === $transitioned ) {
					wc_add_notice( __( 'This order could not be placed on hold. Please contact the store before paying; do not send USDT yet.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
					return array( 'result' => 'failure' );
				}
				// A failed/pending order may have had stock restored;
				// re-reduce it if Woo does not record it as reduced.
				if ( 'yes' !== (string) $order->get_meta( '_order_stock_reduced' ) && function_exists( 'wc_reduce_stock_levels' ) ) {
					wc_reduce_stock_levels( $order_id );
				}
			}
			$this->maybe_empty_checkout_cart( $order );
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		// A TXID without a complete snapshot is still an attempt in progress.
		if ( '' !== $submitted_txid
			|| in_array( $usdt_status, array( 'confirming', 'wrong_network', 'underpaid', 'overpaid' ), true ) ) {
			wc_add_notice( __( 'A USDT payment attempt is already in progress for this order. Please contact the store before paying again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		if ( ! self::woocommerce_version_ok() || ! $this->gateway_enabled() ) {
			wc_add_notice( __( 'USDT payment is not available for this order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}
		// On-hold WITHOUT a snapshot (manual hold, Blocks capture only)
		// may start fresh here; on-hold with a snapshot resumed above.
		if ( ! in_array( $status, array( 'pending', 'failed', 'on-hold' ), true ) ) {
			wc_add_notice( __( 'This order is not awaiting payment and cannot be paid with USDT here. Please contact the store.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}
		$networks = $this->configured_networks( true );
		if ( array() === $networks || 'USD' !== $order->get_currency()
			|| ( function_exists( 'get_woocommerce_currency' ) && 'USD' !== get_woocommerce_currency() ) ) {
			wc_add_notice( __( 'USDT payment is not available for this order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		// Resolve the network without ever substituting a different one.
		// A captured Blocks network (meta, no snapshot yet) is still the
		// customer's explicit choice: if it is no longer configured, or
		// was captured in a non-string form, reject and let them choose
		// again instead of silently paying on another network.
		if ( null !== $explicit_choice ) {
			$chosen = $explicit_choice;
		} elseif ( null !== $snapshot_net_raw && '' !== $snapshot_net_raw ) {
			if ( ! is_string( $snapshot_net_raw ) || ! isset( $networks[ $snapshot_net ] ) ) {
				wc_add_notice( __( 'The USDT network you selected is not available. Please choose one of the networks shown and try again; your payment network was not changed for you.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
				return array( 'result' => 'failure' );
			}
			$chosen = $snapshot_net; // Blocks capture: network only, no snapshot yet.
		} else {
			// No explicit choice and no Blocks capture: never assume
			// the single configured network. Both checkouts always
			// submit the field, so its absence is a stale/stripped
			// form and the network may have changed since render.
			wc_add_notice( __( 'Please choose the USDT network you will pay on. If no network choice is shown, reload the checkout page and try again; your payment network was not assumed for you.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}
		if ( ! isset( $networks[ $chosen ] ) ) {
			wc_add_notice( __( 'The USDT network you selected is not available. Please choose one of the networks shown and try again; your payment network was not changed for you.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$adjustment  = $this->adjustment_config();
		$base_amount = self::adjusted_amount_with_adjustment( $order->get_total(), $adjustment );
		if ( null === $base_amount ) {
			wc_add_notice( __( 'The USDT amount for this order could not be calculated, so no payment was started. Please choose another payment method or contact the store.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		// The exact amount must be reserved atomically for this
		// network/address before any snapshot is written: a deterministic
		// suffix alone collides across different bases (percent
		// adjustment, >2dp prices) and beyond a 9999-order window, which
		// would let one customer's payment be claimed for another order.
		// Without the reservation helper there is no safe amount, so
		// fail closed instead of charging a merely probable-unique one.
		if ( ! function_exists( 'usdtpay_reserve_unique_amount' ) ) {
			wc_add_notice( __( 'USDT payment is temporarily unavailable. Please choose another payment method or contact the store.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}
		$config       = USDTPay_Networks::get( $chosen );
		$reference    = '';
		if ( 'ton' === $chosen ) {
			// Random reference, not the order id: the comment is public
			// on-chain and must not disclose which store order it pays.
			// No weak fallback: without random_bytes, fail closed before
			// reserving anything.
			try {
				$reference = 'USDT payment ' . bin2hex( random_bytes( 6 ) );
			} catch ( Throwable $e ) {
				wc_add_notice( __( 'USDT payment is temporarily unavailable. Please choose another payment method or contact the store.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
				return array( 'result' => 'failure' );
			}
		}
		$expiry_hours = self::effective_int_setting( $this->get_option( 'expiry_hours', 24 ), 24, 720 );
		$expires_at   = time() + $expiry_hours * HOUR_IN_SECONDS;
		// Reservation outlives the window by the classified-review grace
		// (a payment sent in-window but claimed late must stay unique).
		$reserve_until = $expires_at + 30 * 86400;
		$unique       = null;
		$db_error     = false;
		$start_suffix = 1 + ( ( abs( (int) $order->get_id() ) * 7919 ) % 9999 );
		for ( $attempt = 0; $attempt < 9999; $attempt++ ) {
			// 7919 is coprime with 9999, so this walks every suffix once.
			$suffix_micro = 1 + ( ( $start_suffix - 1 + $attempt * 7919 ) % 9999 );
			$candidate    = self::unique_amount_with_suffix( $base_amount, $suffix_micro );
			if ( null === $candidate ) {
				break;
			}
			try {
				$reserved = usdtpay_reserve_unique_amount( $chosen, $networks[ $chosen ], $candidate['amount'], (int) $order->get_id(), $reserve_until );
			} catch ( Throwable $e ) {
				$db_error = true;
				break;
			}
			if ( true === $reserved ) {
				$unique = $candidate;
				break;
			}
			// Distinguish occupied (false: try the next suffix) from a
			// database error (WP_Error / non-bool / $wpdb error): cutting
			// the loop on a DB error avoids up to 9999 doomed queries
			// inside one checkout.
			global $wpdb;
			if ( false !== $reserved
				|| ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->last_error ) ) ) {
				$db_error = true;
				break;
			}
		}
		if ( null === $unique ) {
			wc_add_notice( $db_error
				? __( 'USDT payment is temporarily unavailable due to a store database error, so no payment was started. Please try again in a few minutes or contact the store.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
				: __( 'A unique USDT amount could not be reserved for this order, so no payment was started. Please try again in a few minutes or contact the store.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$test_now = $this->test_mode_active_now();
		if ( '' === $method && method_exists( $order, 'set_payment_method' ) ) {
			$order->set_payment_method( $this->id );
			if ( method_exists( $order, 'set_payment_method_title' ) ) {
				$order->set_payment_method_title( $this->title );
			}
		}
		$order->update_meta_data( '_usdtpay_network', $chosen );
		$order->update_meta_data( '_usdtpay_address', $networks[ $chosen ] );
		$order->update_meta_data( '_usdtpay_base_amount', $base_amount );
		$order->update_meta_data( '_usdtpay_amount_suffix', $unique['suffix'] );
		$order->update_meta_data( '_usdtpay_expected_amount', $unique['amount'] );
		$order->update_meta_data( '_usdtpay_contract', null !== $config && isset( $config['contract'] ) ? (string) $config['contract'] : '' );
		$order->update_meta_data( '_usdtpay_decimals', null !== $config && isset( $config['decimals'] ) ? (int) $config['decimals'] : 6 );
		$order->update_meta_data( '_usdtpay_issuer', self::network_issuer( $chosen ) );
		$order->update_meta_data(
			'_usdtpay_adjustment',
			null !== $adjustment && 'none' !== $adjustment['type'] && null !== $adjustment['value']
				? $adjustment['type'] . ':' . self::format_decimal( $adjustment['value'] )
				: 'none'
		);
		if ( 'ton' === $chosen ) {
			$order->update_meta_data( '_usdtpay_ton_comment', $reference );
		} else {
			$order->delete_meta_data( '_usdtpay_ton_comment' );
		}
		$order->update_meta_data( '_usdtpay_test', $test_now ? 'yes' : 'no' );
		if ( $test_now ) {
			// Seal the test window this order belongs to: minting a token
			// in a later window must not re-arm an old test order.
			$order->update_meta_data( '_usdtpay_test_epoch', function_exists( 'get_option' ) ? (int) get_option( 'usdtpay_test_epoch', 0 ) : 0 );
		} else {
			$order->delete_meta_data( '_usdtpay_test_epoch' );
		}
		$order->update_meta_data( '_usdtpay_expires_at', $expires_at );
		// Seal when these instructions were created: verification uses
		// it as not_before, so a payment sent before this snapshot
		// existed can never satisfy this order. Derived from the same
		// expiry instant the reservation was made with, so
		// created_at + window == expires_at exactly.
		$order->update_meta_data( '_usdtpay_snapshot_created_at', $expires_at - $expiry_hours * HOUR_IN_SECONDS );
		$order->update_meta_data( '_usdtpay_status', 'awaiting_payment' );
		// Clear stale attempt data from any incomplete earlier attempt.
		$order->delete_meta_data( '_usdtpay_txid' );
		$order->delete_meta_data( '_usdtpay_detected_txid' );
		$order->delete_meta_data( '_usdtpay_confirmations' );
		$order->delete_meta_data( '_usdtpay_received_base_units' );
		$order->delete_meta_data( '_usdtpay_partial_payments' );
		$order->delete_meta_data( '_usdtpay_remaining_amount' );
		$order->delete_meta_data( '_usdtpay_remaining_network' );
		$order->delete_meta_data( '_usdtpay_remaining_address' );
		$order->delete_meta_data( '_usdtpay_remaining_accepted_at' );
		$order->delete_meta_data( '_usdtpay_last_check' );
		$order->delete_meta_data( '_usdtpay_next_check_at' );
		$order->delete_meta_data( '_usdtpay_test_token_hash' );
		$order->delete_meta_data( '_usdtpay_test_token_expires' );
		if ( false === $order->save() ) {
			wc_add_notice( __( 'This order could not be updated, so no payment was started. Please contact the store; do not send USDT yet.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$transitioned = 'on-hold' === $status ? true : $order->update_status(
			'on-hold',
			sprintf(
				/* translators: 1: network label, 2: exact USDT amount */
				__( 'Awaiting USDT payment on %1$s. Exact unique amount for this order: %2$s USDT. The order will be marked paid after on-chain verification of the customer transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				self::network_label( $chosen ),
				$unique['amount']
			)
		);
		if ( false === $transitioned ) {
			// Snapshot is saved; a resume can complete the transition.
			wc_add_notice( __( 'This order could not be placed on hold. Please contact the store before paying; do not send USDT yet.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}
		if ( 'yes' !== (string) $order->get_meta( '_order_stock_reduced' ) ) {
			wc_reduce_stock_levels( $order_id );
		}
		$this->maybe_empty_checkout_cart( $order );

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/**
	 * Instructions + TXID form on the thank-you page.
	 *
	 * @param int $order_id Order id.
	 */
	public function thankyou_page( $order_id ) {
		$order = wc_get_order( $order_id );
		// Same authorization as view-order: this hook can be fired by a
		// theme/plugin outside the order-received flow, and the box
		// carries the order key, a nonce, the amount and the address.
		if ( $order && $this->id === $order->get_payment_method() && $this->can_view_payment_box( $order ) ) {
			$this->render_payment_box( $order );
		}
	}

	/**
	 * Whether the current request may see this order's payment box, which
	 * contains the order key and a nonce. The woocommerce_view_order hook is
	 * also fired by the order-tracking template after only an order number +
	 * billing email lookup, so the box must authorize on its own: order
	 * owner, shop staff, or a valid order key in the request.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private function can_view_payment_box( $order ) {
		return self::request_can_view_order( $order );
	}

	/**
	 * Shared payment-box authorization: order owner, shop staff, or a
	 * valid order key in $_REQUEST ('key' or 'order_key', GET or POST
	 * alike). Public static so any render guard in the main file uses
	 * exactly this criterion instead of a narrower $_GET-only copy.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function request_can_view_order( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_order_key' ) ) {
			return false;
		}
		$customer_id = method_exists( $order, 'get_customer_id' ) ? (int) $order->get_customer_id() : 0;
		$current_id  = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $customer_id > 0 && $current_id === $customer_id ) {
			return true;
		}
		// Staff: both the shop capability and object-level access
		// to THIS order (a restricted shop role must not receive
		// another order's key/nonce through the box).
		if ( function_exists( 'current_user_can' ) && current_user_can( 'edit_shop_orders' )
			&& ( ! method_exists( $order, 'get_id' ) || current_user_can( 'edit_shop_order', (int) $order->get_id() ) ) ) {
			return true;
		}
		$order_key = (string) $order->get_order_key();
		if ( '' === $order_key ) {
			return false;
		}
		foreach ( array( 'key', 'order_key' ) as $param ) {
			$provided = isset( $_REQUEST[ $param ] ) && is_string( $_REQUEST[ $param ] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- order key is the credential being checked.
				? sanitize_text_field( wp_unslash( $_REQUEST[ $param ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( '' !== $provided ) {
				if ( '' !== $provided && hash_equals( $order_key, $provided ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Instructions + TXID form on My Account > View order.
	 *
	 * @param int $order_id Order id.
	 */
	public function view_order_page( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order && $this->id === $order->get_payment_method() && $this->can_view_payment_box( $order ) ) {
			$this->render_payment_box( $order );
		}
	}

	/**
	 * Expiry as a human string with the store timezone named, so a
	 * customer in another timezone cannot misread the deadline.
	 *
	 * @param int $expires Unix timestamp.
	 * @return string
	 */
	private static function expiry_text( $expires ) {
		$format = 'Y-m-d H:i';
		if ( function_exists( 'get_option' ) ) {
			$date_format = get_option( 'date_format' );
			$time_format = get_option( 'time_format' );
			if ( is_string( $date_format ) && '' !== $date_format && is_string( $time_format ) && '' !== $time_format ) {
				$format = $date_format . ' ' . $time_format;
			}
		}
		$when = function_exists( 'wp_date' ) ? wp_date( $format, $expires ) : gmdate( $format, $expires );
		$zone = '';
		if ( function_exists( 'wp_timezone_string' ) ) {
			$zone = (string) wp_timezone_string();
		} elseif ( function_exists( 'get_option' ) ) {
			$zone = (string) get_option( 'timezone_string', '' );
		}
		if ( '' === $zone ) {
			$zone = 'UTC';
		}
		$remaining = $expires - time();
		if ( $remaining > 0 ) {
			$hours = max( 1, (int) ceil( $remaining / 3600 ) );
			return sprintf(
				/* translators: 1: date/time, 2: timezone, 3: hours remaining */
				_n( '%1$s (%2$s, in about %3$d hour)', '%1$s (%2$s, in about %3$d hours)', $hours, 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$when,
				$zone,
				$hours
			);
		}
		return sprintf( '%s (%s)', $when, $zone );
	}

	/**
	 * Exact remainder still owed on an underpaid order, ONLY from the
	 * _usdtpay_remaining_amount meta the store/verifier sets when a
	 * partial payment is accepted. A detected-but-unaccepted partial
	 * (no remaining meta) yields null: the box/email then show "under
	 * review" with no remainder QR, never a guessed remainder and
	 * never the full amount again.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $network Snapshot network.
	 * @param string   $amount  Snapshot expected amount (decimal USDT).
	 * @return array{received:string,remaining:string}|null
	 */
	private function underpaid_remainder( $order, $network, $amount ) {
		$remaining_raw = $order->get_meta( '_usdtpay_remaining_amount' );
		if ( ! is_string( $remaining_raw ) && ! is_numeric( $remaining_raw ) ) {
			return null;
		}
		$remaining = trim( (string) $remaining_raw );
		$amount    = trim( (string) $amount );
		// 18-decimal scale: a BSC remainder with more than 6
		// decimals is exact money, not a corrupt value. The old
		// micro (6-decimal) arithmetic returned null for it, so
		// the box/email showed STOP instead of the honest
		// remainder on its payment network.
		$remaining_units = USDTPay_Validator::amount_to_base_units( $remaining, 18 );
		$amount_units    = USDTPay_Validator::amount_to_base_units( $amount, 18 );
		if ( null === $remaining_units || null === $amount_units
			|| '0' === ltrim( $remaining_units, '0' )
			|| USDTPay_Validator::decimal_compare( $remaining_units, $amount_units ) >= 0 ) {
			return null;
		}
		$received_units = self::unsigned_subtract( $amount_units, $remaining_units );
		$format18 = static function ( $units ) {
			$units = ltrim( (string) $units, '0' );
			if ( '' === $units ) {
				return '0';
			}
			$units = str_pad( $units, 19, '0', STR_PAD_LEFT );
			$whole = ltrim( substr( $units, 0, -18 ), '0' );
			$frac  = rtrim( substr( $units, -18 ), '0' );
			return ( '' === $whole ? '0' : $whole ) . ( '' === $frac ? '' : '.' . $frac );
		};
		return array(
			'received'  => $format18( $received_units ),
			'remaining' => $format18( $remaining_units ),
		);
	}

	/**
	 * Human label for a stored _usdtpay_status value, shared by
	 * the reconciliation list/filter and the order meta box so
	 * raw state keys are never shown untranslated. Unknown values
	 * pass through unchanged (admin diagnostic, escaped by the
	 * caller); known values keep their raw key available to
	 * callers that want it alongside.
	 *
	 * @param string $state Stored payment state.
	 * @return string Translated label, or the raw value if unknown.
	 */
	public static function payment_state_label( $state ) {
		$labels = array(
			'awaiting_payment'      => _x( 'Awaiting payment', 'payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'awaiting_txid'         => _x( 'Awaiting transaction ID', 'payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'confirming'            => _x( 'Confirming', 'payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'wrong_network'         => _x( 'Paid on wrong network', 'payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'wrong_network_pending' => _x( 'Wrong-network payment confirming', 'payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'overpaid'              => _x( 'Overpaid', 'payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'underpaid'             => _x( 'Underpaid', 'payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'underpaid_review'      => _x( 'Underpaid (review)', 'payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'needs_review'          => _x( 'Needs review', 'payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'failed'                => _x( 'Failed', 'payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'no_usdt'               => _x( 'No USDT in transaction', 'payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'wrong_recipient'       => _x( 'Wrong recipient', 'payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'expired'               => _x( 'Expired', 'payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'paid'                  => _x( 'Paid', 'payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'paid_manual'           => _x( 'Paid (manual)', 'payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'paid_test'             => _x( 'Paid (test)', 'payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'second_payment'        => _x( 'Second payment detected', 'payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'address_changed'       => _x( 'Wallet address changed', 'payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'no_payment'            => _x( 'No payment received', 'payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
		);
		$state = is_string( $state ) ? $state : '';
		return isset( $labels[ $state ] ) ? $labels[ $state ] : $state;
	}

	/**
	 * Single payable-state decision shared by the payment box and the
	 * customer email, so both surfaces agree exactly (there is no
	 * separate render guard re-deciding this in the main file). Fail-closed allowlist: payable
	 * only when the gateway is enabled, store/order currency is USD,
	 * the snapshot is coherent and still matches the configured
	 * wallet, and the state is awaiting payment without a submitted
	 * TXID, or underpaid with an accepted remainder meta. Unknown /
	 * corrupt / expired states, a disabled gateway, mismatch,
	 * incoherence and classified states are all STOP (no address, no
	 * QR, no send imperative). Existing orders are not broken by a
	 * WooCommerce version below 8.2: that only hides new checkout.
	 *
	 * @param WC_Order $order Order.
	 * @return array{network:string,amount:string,address:string,expires:int,submitted:string,usdt_status:string,is_test:bool,do_not_pay:bool,reason:string,remainder:array|null,pay_amount:string}
	 */
	private function payment_state( $order ) {
		$network = $order->get_meta( '_usdtpay_network' );
		$network = is_string( $network ) ? $network : '';
		$amount  = $order->get_meta( '_usdtpay_expected_amount' );
		$amount  = is_string( $amount ) || is_numeric( $amount ) ? trim( (string) $amount ) : '';
		$address = $order->get_meta( '_usdtpay_address' );
		$address = is_string( $address ) ? trim( $address ) : '';
		$expires   = (int) $order->get_meta( '_usdtpay_expires_at' );
		$submitted = $order->get_meta( '_usdtpay_txid' );
		$submitted = is_string( $submitted ) ? trim( $submitted ) : '';
		$usdt_status = (string) $order->get_meta( '_usdtpay_status' );
		$is_test     = 'yes' === $order->get_meta( '_usdtpay_test' );
		$remainder   = 'underpaid' === $usdt_status ? $this->underpaid_remainder( $order, $network, $amount ) : null;
		// Where the NEXT payment must go. Normally the snapshot
		// network/address; for an accepted remainder that only the
		// payment network can represent exactly, the remainder is
		// payable ONLY there, to the address SEALED at acceptance
		// (_usdtpay_remaining_network + _usdtpay_remaining_address,
		// set by the admin accept) and only while the configured
		// address of that network still matches the seal in
		// canonical form — the same mismatch rule that protects
		// the snapshot. The currently configured address alone is
		// never invited: a rotation/substitution of just that
		// network must STOP the remainder, not redirect it. A
		// legacy remainder without a sealed address is STOP too
		// (sealing the current address now could seal an
		// attacker's); the store confirms it manually. Inviting
		// it on the order network would ask for an amount that
		// network cannot express.
		$pay_network = $network;
		$pay_address = $address;
		$remainder_unpayable = false;
		if ( null !== $remainder ) {
			$order_cfg = USDTPay_Networks::get( $network );
			$on_order  = null !== $order_cfg
				&& null !== USDTPay_Validator::amount_to_base_units( $remainder['remaining'], (int) $order_cfg['decimals'] );
			if ( ! $on_order ) {
				$remaining_network = $order->get_meta( '_usdtpay_remaining_network' );
				$remaining_network = is_string( $remaining_network ) ? trim( $remaining_network ) : '';
				$sealed_address    = $order->get_meta( '_usdtpay_remaining_address' );
				$sealed_address    = is_string( $sealed_address ) ? trim( $sealed_address ) : '';
				$remaining_cfg     = '' !== $remaining_network ? USDTPay_Networks::get( $remaining_network ) : null;
				$configured        = $this->configured_networks();
				$candidate         = isset( $configured[ $remaining_network ] ) ? trim( (string) $configured[ $remaining_network ] ) : '';
				$semantic          = '';
				if ( '' !== $sealed_address && '' !== $remaining_network
					&& method_exists( 'USDTPay_Validator', 'address_semantic_error' ) ) {
					try {
						$semantic = (string) USDTPay_Validator::address_semantic_error( $remaining_network, $sealed_address );
					} catch ( Throwable $e ) {
						$semantic = 'error';
					}
				}
				if ( null !== $remaining_cfg && $remaining_network !== $network
					&& null !== USDTPay_Validator::amount_to_base_units( $remainder['remaining'], (int) $remaining_cfg['decimals'] )
					&& '' !== $sealed_address
					&& USDTPay_Networks::is_valid_address( $remaining_network, $sealed_address )
					&& '' === $semantic
					&& '' !== $candidate
					&& self::canonical_address( $remaining_network, $candidate )
						=== self::canonical_address( $remaining_network, $sealed_address )
					&& ! ( in_array( $remaining_network, array( 'solana', 'ton' ), true )
						&& 'token_account' === self::token_account_verdict_cache_only( $remaining_network, $sealed_address ) ) ) {
					$pay_network = $remaining_network;
					$pay_address = $sealed_address;
				} else {
					$remainder_unpayable = true;
				}
			}
		}
		$blocked     = array( 'confirming', 'wrong_network', 'wrong_network_pending', 'overpaid', 'needs_review', 'failed', 'no_usdt', 'wrong_recipient' );
		$reason      = '';
		if ( $is_test ) {
			$reason = 'test';
		} elseif ( ! $this->gateway_enabled()
			|| ( function_exists( 'get_woocommerce_currency' ) && 'USD' !== get_woocommerce_currency() )
			|| 'USD' !== $order->get_currency() ) {
			$reason = 'disabled';
		} elseif ( $this->snapshot_address_mismatch( $network, $address ) ) {
			$reason = 'mismatch';
		} elseif ( ! self::snapshot_is_coherent( $order, $network, $address, $amount ) ) {
			$reason = 'incoherent';
		} elseif ( in_array( $usdt_status, $blocked, true ) ) {
			$reason = 'blocked';
		} elseif ( 'underpaid' === $usdt_status ) {
			// The remainder stays payable only until expiry + the
			// classified grace the cron uses (same filter), judged
			// HERE so a stopped/broken cron cannot leave the box or
			// email inviting a remainder payment forever.
			if ( null === $remainder || $remainder_unpayable ) {
				$reason = 'underpaid_review';
			} elseif ( $expires <= 0 || time() > self::underpaid_pay_deadline( $order, $expires ) ) {
				$reason = 'expired';
			}
		} elseif ( in_array( $usdt_status, array( '', 'awaiting_payment' ), true ) ) {
			if ( '' !== $submitted ) {
				$reason = 'awaiting_txid';
			} elseif ( $expires <= 0 || time() > $expires ) {
				$reason = 'expired';
			}
		} else {
			$reason = 'unknown_status';
		}
		if ( '' === $reason ) {
			// The exact amount invited must not be live-reserved by
			// ANOTHER order (clone/import without the conflict flag,
			// backfill still pending, remainder reservation lapsed
			// and stolen): paying it could claim for the other
			// order and leave this one in review. Read-only check;
			// a lookup error or a missing helper fails closed.
			$pay_amount_check = null !== $remainder ? $remainder['remaining'] : $amount;
			$reserve_conflict = $order->get_meta( '_usdtpay_remaining_reserve_conflict' );
			if ( null !== $remainder && is_string( $reserve_conflict )
				&& trim( $reserve_conflict ) === $pay_network ) {
				$reason = 'reservation_conflict';
			} elseif ( ! function_exists( 'usdtpay_amount_reserved_by_other' ) ) {
				$reason = 'reservation_conflict';
			} else {
				try {
					if ( usdtpay_amount_reserved_by_other( $pay_network, $pay_address, $pay_amount_check, (int) $order->get_id() ) ) {
						$reason = 'reservation_conflict';
					}
				} catch ( Throwable $e ) {
					$reason = 'reservation_conflict';
				}
			}
		}
		return array(
			'network'     => $network,
			'amount'      => $amount,
			'address'     => $address,
			'expires'     => $expires,
			'submitted'   => $submitted,
			'usdt_status' => $usdt_status,
			'is_test'     => $is_test,
			'do_not_pay'  => '' !== $reason,
			'reason'      => $reason,
			'remainder'   => $remainder,
			'pay_amount'  => null !== $remainder ? $remainder['remaining'] : $amount,
			'pay_deadline' => 'underpaid' === $usdt_status && null !== $remainder
				? self::underpaid_pay_deadline( $order, $expires ) : $expires,
			'pay_network' => $pay_network,
			'pay_address' => $pay_address,
			// Presentation form: TON UQ (non-bounceable) for humans
			// and wallets; EQ stays the canonical/storage key.
			'display_address' => 'ton' === $pay_network
				? ( '' !== USDTPay_Validator::ton_friendly_address( $pay_address, false )
					? USDTPay_Validator::ton_friendly_address( $pay_address, false ) : $pay_address )
				: $pay_address,
		);
	}

	/**
	 * Last instant an underpaid remainder may be sent: payment
	 * window expiry + classified grace days (the cron deadline,
	 * same usdtpay_classified_grace_days filter, bounded).
	 *
	 * @param WC_Order $order   Order.
	 * @param int      $expires Snapshot expiry timestamp.
	 * @return int Unix timestamp, 0 when there is no expiry.
	 */
	private static function underpaid_pay_deadline( $order, $expires ) {
		if ( $expires <= 0 ) {
			return 0;
		}
		$days = 7;
		if ( function_exists( 'apply_filters' ) ) {
			$days = (int) apply_filters( 'usdtpay_classified_grace_days', 7, 'underpaid', $order );
		}
		$days = max( 1, min( 90, $days ) );
		return $expires + $days * ( defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400 );
	}


	/**
	 * Extra instructions setting as a string ('' when stored in a
	 * non-string form by other code).
	 *
	 * @return string
	 */
	private function instructions_text() {
		$extra = $this->get_option( 'instructions', '' );
		return is_string( $extra ) ? trim( $extra ) : '';
	}

	/**
	 * Remove wallet addresses from extra instructions shown in a
	 * STOP state. Placeholders are already withheld there, but a
	 * literal address typed into the merchant text would otherwise
	 * print next to "do NOT pay" and invite exactly the payment
	 * being stopped. The snapshot/configured addresses and generic
	 * address shapes (EVM, TRON, TON friendly/raw, Solana base58)
	 * are replaced; contact text around them stays.
	 *
	 * @param string   $extra Template text.
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function scrub_stop_extra( $extra, $order ) {
		// Known addresses in EVERY accepted form (TRON hex/0x41,
		// TON raw/EQ/UQ/standard/hybrid, EVM case variants), keyed
		// by network so address_forms() can enumerate them.
		$known = array();
		$snapshot_network = $order->get_meta( '_usdtpay_network' );
		$snapshot_address = $order->get_meta( '_usdtpay_address' );
		if ( is_string( $snapshot_address ) && '' !== trim( $snapshot_address ) ) {
			$known[] = array(
				is_string( $snapshot_network ) ? $snapshot_network : '',
				trim( $snapshot_address ),
			);
		}
		$remaining_network = $order->get_meta( '_usdtpay_remaining_network' );
		$remaining_address = $order->get_meta( '_usdtpay_remaining_address' );
		if ( is_string( $remaining_address ) && '' !== trim( $remaining_address ) ) {
			$known[] = array(
				is_string( $remaining_network ) ? $remaining_network : '',
				trim( $remaining_address ),
			);
		}
		foreach ( self::raw_effective_addresses() as $network_id => $address ) {
			$known[] = array( (string) $network_id, $address );
		}
		$forms = array();
		foreach ( $known as $pair ) {
			list( $network_id, $address ) = $pair;
			if ( '' === $address ) {
				continue;
			}
			$forms[] = $address;
			if ( '' !== $network_id && method_exists( 'USDTPay_Validator', 'address_forms' ) ) {
				try {
					foreach ( USDTPay_Validator::address_forms( $network_id, $address ) as $form ) {
						if ( is_string( $form ) && '' !== $form ) {
							$forms[] = $form;
						}
					}
				} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- literal form above still scrubbed.
				}
			}
		}
		$forms = array_values( array_unique( $forms ) );
		// Longest first, so a full form wins over a substring form.
		usort(
			$forms,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		foreach ( $forms as $form ) {
			$extra = str_replace( $form, '[address withheld]', $extra );
		}
		// Generic address shapes, including the forms this plugin
		// itself accepts: TRON hex with or without 0x (41 + 40
		// hex), TON friendly in standard (+/), url-safe (-_) or
		// hybrid alphabets. Lookarounds, not \b: a TON form may
		// end in '+'/'/' where \b never fires.
		$generic = array(
			'/(?<![0-9A-Za-z])(?:0[xX])?41[0-9a-fA-F]{40}(?![0-9A-Za-z])/', // TRON hex.
			'/(?<![0-9A-Za-z])0[xX][0-9a-fA-F]{40}(?![0-9A-Za-z])/',        // EVM.
			'/(?<![0-9A-Za-z])T[1-9A-HJ-NP-Za-km-z]{33}(?![0-9A-Za-z])/',    // TRON base58.
			'/(?<![A-Za-z0-9+\/_-])[EU]Q[A-Za-z0-9+\/_-]{46}(?![A-Za-z0-9+\/_-])/', // TON friendly.
			'/(?<![0-9A-Za-z:-])-?\d:[0-9a-fA-F]{64}(?![0-9A-Za-z])/',      // TON raw.
			'/(?<![0-9A-Za-z])[1-9A-HJ-NP-Za-km-z]{32,44}(?![0-9A-Za-z])/',  // Solana base58.
		);
		foreach ( $generic as $pattern ) {
			$scrubbed = preg_replace( $pattern, '[address withheld]', $extra );
			if ( is_string( $scrubbed ) ) {
				$extra = $scrubbed;
			}
		}
		// Split forms: an address broken by an HTML tag, an entity
		// or a whitespace gap reads continuous in the box and is
		// REJOINED by the plain-text email strip, so scrub on the
		// visible-text stream and map matches back to original
		// offsets. Only the matched span is replaced; contact
		// HTML around it (links, bold) is preserved untouched.
		return self::scrub_split_addresses( $extra, $forms, $generic );
	}

	/**
	 * Scrub addresses split by tags/entities/whitespace in STOP
	 * extra instructions, preserving surrounding HTML.
	 *
	 * Builds the visible character stream (tags skipped, entities
	 * decoded) with each character's byte span in the original,
	 * searches it for known forms and generic shapes — contiguous
	 * (tag/entity split) and with a single whitespace gap between
	 * two substantial chunks (space split) — then replaces the
	 * original spans. A single-gap rule with fixed total lengths
	 * keeps ordinary contact sentences from matching.
	 *
	 * @param string   $extra   Extra instructions (HTML allowed).
	 * @param string[] $forms   Known address forms.
	 * @param string[] $generic Generic shape patterns (contiguous).
	 * @return string
	 */
	private static function scrub_split_addresses( $extra, $forms, $generic ) {
		if ( '' === $extra ) {
			return $extra;
		}
		$visible = '';
		$spans   = array(); // visible byte offset => array(start,end) in $extra.
		$length  = strlen( $extra );
		$i       = 0;
		while ( $i < $length ) {
			if ( '<' === $extra[ $i ]
				&& 1 === preg_match( '/\G<[^>]*>/', $extra, $m, 0, $i ) ) {
				$i += strlen( $m[0] ); // Tag: invisible, joins halves.
				continue;
			}
			if ( '&' === $extra[ $i ]
				&& 1 === preg_match( '/\G&(?:#\d+|#x[0-9a-fA-F]+|[A-Za-z][A-Za-z0-9]+);/', $extra, $m, 0, $i ) ) {
				$decoded = html_entity_decode( $m[0], ENT_QUOTES, 'UTF-8' );
				if ( $decoded !== $m[0] && '' !== $decoded ) {
					for ( $j = 0; $j < strlen( $decoded ); $j++ ) {
						$spans[ strlen( $visible ) ] = array( $i, $i + strlen( $m[0] ) );
						$visible .= $decoded[ $j ];
					}
					$i += strlen( $m[0] );
					continue;
				}
			}
			$spans[ strlen( $visible ) ] = array( $i, $i + 1 );
			$visible .= $extra[ $i ];
			$i++;
		}
		if ( '' === $visible ) {
			return $extra;
		}
		$matches = array(); // array(visible_start, visible_end)
		$collect = static function ( $pattern ) use ( $visible, &$matches ) {
			if ( preg_match_all( $pattern, $visible, $found, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $found[0] as $hit ) {
					$matches[] = array( $hit[1], $hit[1] + strlen( $hit[0] ) );
				}
			}
		};
		// Known forms, contiguous or with whitespace between any
		// characters (exact known value: no false positives).
		foreach ( $forms as $form ) {
			if ( strlen( $form ) < 8 ) {
				continue;
			}
			// Pure forms only here: hybrid TON forms (mixed +/ and
			// -_ alphabets) were already replaced contiguously
			// above, and enumerating up to 512 split regexes per
			// render is a cost with no matching benefit.
			if ( 1 === preg_match( '/[+\/]/', $form ) && 1 === preg_match( '/[-_]/', $form ) ) {
				continue;
			}
			$chars   = array_map(
				static function ( $char ) {
					return preg_quote( $char, '/' );
				},
				str_split( $form )
			);
			$collect( '/' . implode( '\\s*', $chars ) . '/' );
		}
		// Generic shapes contiguous in visible text (tag/entity
		// split), plus a single whitespace gap splitting the shape
		// into two chunks of at least 8 chars each.
		foreach ( $generic as $pattern ) {
			$collect( $pattern );
		}
		$gap_shapes = array(
			// prefix, body class, total body length (min,max)
			array( '(?:0[xX])?41', '[0-9a-fA-F]', 40, 40 ),
			array( '0[xX]', '[0-9a-fA-F]', 40, 40 ),
			array( 'T', '[1-9A-HJ-NP-Za-km-z]', 33, 33 ),
			array( '[EU]Q', '[A-Za-z0-9+\/_-]', 46, 46 ),
			array( '-?\d:', '[0-9a-fA-F]', 64, 64 ),
			array( '', '[1-9A-HJ-NP-Za-km-z]', 32, 44 ),
		);
		foreach ( $gap_shapes as $shape ) {
			list( $prefix, $class, $min, $max ) = $shape;
			// The gap may fall inside the prefix too (0x + gap +
			// hex): allow it after the prefix or inside the body.
			$collect(
				'/(?<![0-9A-Za-z+\/_-])' . $prefix . '\\s+' . $class . '{' . $min . ',' . $max . '}(?![0-9A-Za-z+\/_-])/'
			);
			for ( $first = 8; $first <= $max - 8; $first++ ) {
				$rest_min = max( 8, $min - $first );
				$rest_max = $max - $first;
				if ( $rest_max < $rest_min ) {
					continue;
				}
				$collect(
					'/(?<![0-9A-Za-z+\/_-])' . $prefix . $class . '{' . $first . '}\\s+'
					. $class . '{' . $rest_min . ',' . $rest_max . '}(?![0-9A-Za-z+\/_-])/'
				);
			}
		}
		if ( array() === $matches ) {
			return $extra;
		}
		// Map to original spans, longest first at each start, then
		// replace non-overlapping spans from the end backwards.
		$original = array();
		foreach ( $matches as $match ) {
			list( $v_start, $v_end ) = $match;
			if ( ! isset( $spans[ $v_start ], $spans[ $v_end - 1 ] ) ) {
				continue;
			}
			$original[] = array( $spans[ $v_start ][0], $spans[ $v_end - 1 ][1] );
		}
		usort(
			$original,
			static function ( $a, $b ) {
				return $a[0] === $b[0] ? $b[1] - $a[1] : $a[0] - $b[0];
			}
		);
		$kept       = array();
		$covered_to = -1;
		foreach ( $original as $span ) {
			if ( $span[0] < $covered_to ) {
				continue;
			}
			$kept[]     = $span;
			$covered_to = $span[1];
		}
		for ( $k = count( $kept ) - 1; $k >= 0; $k-- ) {
			$extra = substr( $extra, 0, $kept[ $k ][0] )
				. '[address withheld]'
				. substr( $extra, $kept[ $k ][1] );
		}
		return $extra;
	}

	/**
	 * Payment instructions in customer emails for unpaid orders.
	 *
	 * Same payable-state decision as the payment box (payment_state):
	 * gateway disabled, unknown/corrupt status, mismatch, expiry,
	 * incoherence and classified states are STOP with no address or
	 * amount; underpaid shows the exact remainder only when the
	 * accepted-remainder meta is set, otherwise "under review".
	 * Extra instructions print in STOP states too, with amount /
	 * address / contract placeholders withheld. Plain-text mail is
	 * never HTML-escaped into entities.
	 *
	 * @param WC_Order $order         Order.
	 * @param bool     $sent_to_admin Whether the email goes to admin.
	 * @param bool     $plain_text    Plain text email.
	 */
	public function email_instructions( $order, $sent_to_admin, $plain_text = false ) {
		if ( $sent_to_admin || ! is_object( $order ) || $this->id !== $order->get_payment_method() ) {
			return;
		}
		if ( $this->order_already_paid( $order )
			|| ! in_array( (string) $order->get_status(), array( 'pending', 'on-hold' ), true ) ) {
			return;
		}
		$state   = $this->payment_state( $order );
		$network = $state['network'];
		$amount  = $state['amount'];
		$address = $state['address'];
		if ( '' === $network || '' === $amount || '' === $address ) {
			return;
		}
		$extra = $this->instructions_text();
		if ( $state['do_not_pay'] ) {
			switch ( $state['reason'] ) {
				case 'test':
					$text = __( 'This is a TEST order: do NOT send real USDT for it. Test orders are completed with a test token generated by the store admin; if you already sent an exact real payment, contact the store, as it may be credited as a real payment after review.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
					break;
				case 'blocked':
				case 'underpaid_review':
				case 'awaiting_txid':
					$text = $this->status_guidance_text( $order, $state['usdt_status'] );
					break;
				case 'disabled':
					$text = __( 'IMPORTANT: do NOT pay for this order yet. USDT payment is currently unavailable at this store, so please contact the store before sending anything. If you already paid, open your order page and submit the transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
					break;
				default:
					$text = sprintf(
						/* translators: %s: network label */
						__( 'IMPORTANT: do NOT pay for this order yet. The store wallet for %s changed after this order was placed, the payment window expired, or the payment instructions could not be verified, so the address and amount on this order must be confirmed by the store before you send anything. Please contact the store and do not send USDT until they confirm the current address and amount. If you already paid, open your order page and submit the transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						self::network_label( $network )
					);
					break;
			}
			$this->echo_email_text( $text, $plain_text );
			if ( '' !== $extra ) {
				$this->echo_email_extra( $extra, $order, $plain_text, null, true );
			}
			return;
		}
		// Remainder may be payable on its payment network, not the
		// snapshot network: label/contract/address/warnings follow
		// the network the money must actually go to.
		$network    = isset( $state['pay_network'] ) && '' !== $state['pay_network'] ? $state['pay_network'] : $network;
		$address    = isset( $state['display_address'] ) && '' !== $state['display_address'] ? $state['display_address'] : $address;
		$config     = USDTPay_Networks::get( $network );
		$contract   = null !== $config && isset( $config['contract'] ) ? (string) $config['contract'] : '';
		$pay_amount = $state['pay_amount'];
		$prefix = '';
		if ( null !== $state['remainder'] ) {
			$prefix = sprintf(
				/* translators: 1: received amount, 2: expected amount */
				__( 'We received %1$s of %2$s USDT and the store confirmed the remainder below. Send only the remaining amount, not the full amount again; the order is confirmed by the store after review, not automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$state['remainder']['received'],
				$amount
			) . ' ';
		}
		// One complete sentence per variant: no " before %s"
		// fragment glued into a placeholder, which translators
		// cannot reorder.
		$pay_deadline = isset( $state['pay_deadline'] ) ? (int) $state['pay_deadline'] : $state['expires'];
		$text = $prefix . ( $pay_deadline > time()
			? sprintf(
				/* translators: 1: amount, 2: network label, 3: issuer, 4: address, 5: token contract, 6: expiry date/time */
				__( 'Pay exactly %1$s USDT on %2$s (%3$s) to %4$s before %6$s, then open your order page and submit the transaction ID so we can verify it. The amount identifies this order: send it exactly as shown and do not round it. Token contract: %5$s. Sending on any other network, or a different token, may not be credited and may be unrecoverable; contact the store if that happens.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$pay_amount,
				self::network_label( $network ),
				self::network_issuer( $network ),
				$address,
				$contract,
				self::expiry_text( $pay_deadline )
			)
			: sprintf(
				/* translators: 1: amount, 2: network label, 3: issuer, 4: address, 5: token contract */
				__( 'Pay exactly %1$s USDT on %2$s (%3$s) to %4$s, then open your order page and submit the transaction ID so we can verify it. The amount identifies this order: send it exactly as shown and do not round it. Token contract: %5$s. Sending on any other network, or a different token, may not be credited and may be unrecoverable; contact the store if that happens.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$pay_amount,
				self::network_label( $network ),
				self::network_issuer( $network ),
				$address,
				$contract
			) );
		if ( 'trc20' === $network ) {
			$text .= ' ' . __( 'TRON transfers also need energy/bandwidth: keep some extra TRX in your wallet, as the network fee may be burned in TRX if you have no energy. The fee is not deducted from the USDT amount.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		if ( 'solana' === $network ) {
			$text .= ' ' . __( 'Solana: the address above is the store wallet (owner) address. Send to that address exactly as shown; do not substitute a USDT token account / associated token account (ATA) address, or the payment may not be credited automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		if ( 'ton' === $network ) {
			$comment = trim( (string) $order->get_meta( '_usdtpay_ton_comment' ) );
			$text   .= ' ' . ( '' !== $comment
				? sprintf(
					/* translators: %s: payment comment */
					__( 'TON: the address above is the store wallet (owner) address; do not substitute a USDT jetton wallet address. Send USDT as a jetton transfer (not native TON) to the owner address and include this comment: %s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$comment
				)
				: __( 'TON: the address above is the store wallet (owner) address; do not substitute a USDT jetton wallet address. Send USDT as a jetton transfer (not native TON) to the owner address.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		}
		$this->echo_email_text( $text, $plain_text );
		if ( '' !== $extra ) {
			$this->echo_email_extra( $extra, $order, $plain_text, $pay_amount, false, $network, $address );
		}
	}

	/**
	 * Print the merchant extra instructions in an email.
	 *
	 * @param string      $extra           Extra instructions template.
	 * @param WC_Order    $order           Order.
	 * @param bool        $plain_text      Plain text email.
	 * @param string|null $amount_override Amount placeholder override.
	 * @param bool        $withhold        Withhold amount/address/contract.
	 */
	private function echo_email_extra( $extra, $order, $plain_text, $amount_override, $withhold, $pay_network = null, $pay_address = null ) {
		if ( $withhold ) {
			$extra = $this->scrub_stop_extra( $extra, $order );
		}
		if ( $plain_text ) {
			$plain_extra = $this->fill_placeholders( $extra, $order, true, $amount_override, $withhold, $pay_network, $pay_address );
			$plain_extra = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $plain_extra ) : strip_tags( $plain_extra ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback when WP helper is absent.
			$plain_extra = html_entity_decode( $plain_extra, ENT_QUOTES, 'UTF-8' );
			echo trim( $plain_extra ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain-text email body, tags stripped and entities decoded above.
		} else {
			echo wp_kses_post( wpautop( $this->fill_placeholders( $extra, $order, false, $amount_override, $withhold, $pay_network, $pay_address ) ) );
		}
	}

	/**
	 * Print one email paragraph in the requested format. Plain text is
	 * printed as-is: esc_html() there would deliver literal entities
	 * (&amp;, &#039;) to the customer.
	 *
	 * @param string $text       Paragraph text (plain, unescaped).
	 * @param bool   $plain_text Plain text email.
	 */
	private function echo_email_text( $text, $plain_text ) {
		if ( $plain_text ) {
			echo $text . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain-text email body.
		} else {
			echo '<p>' . esc_html( $text ) . '</p>';
		}
	}

	/**
	 * Customer guidance for a non-payable attempt state, shared by the
	 * payment box and email so a reload/re-read never falls back to a
	 * generic "verifying" line or a fresh send instruction.
	 *
	 * @param WC_Order $order       Order.
	 * @param string   $usdt_status Snapshot status meta.
	 * @return string
	 */
	private function status_guidance_text( $order, $usdt_status ) {
		switch ( $usdt_status ) {
			case 'confirming':
				$confirmations = (int) $order->get_meta( '_usdtpay_confirmations' );
				return $confirmations > 0
					? sprintf(
						/* translators: %d: confirmations so far */
						_n( 'We found your payment and it is confirming on-chain (%d confirmation so far). Do not pay again; the store will confirm your order once it reaches the required confirmations.', 'We found your payment and it is confirming on-chain (%d confirmations so far). Do not pay again; the store will confirm your order once it reaches the required confirmations.', $confirmations, 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						$confirmations
					)
					: __( 'We found your payment and it is confirming on-chain. Do not pay again; the store will confirm your order once it reaches the required confirmations.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
			case 'wrong_network':
			case 'wrong_network_pending':
				return __( 'That transaction looks like a payment on a different network than this order requires, so it cannot be credited automatically. Do not pay again yet; contact the store with your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
			case 'overpaid':
				return __( 'We received more than the exact amount for this order. Do not pay again; the store will review and confirm your order manually. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
			case 'needs_review':
				return __( 'We found a payment for this order, but it needs manual review by the store before it can be confirmed. Do not pay again; keep your transaction ID and contact the store if you have not heard back.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
			case 'failed':
			case 'no_usdt':
			case 'wrong_recipient':
				return __( 'The transaction ID submitted for this order could not be credited as a USDT payment to the store wallet on the required network. Do not pay again yet; contact the store with your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
			case 'underpaid':
				return __( 'We received part of your USDT payment and it is under review by the store. Do not send anything more until the store confirms the exact remainder; a partial payment does not complete the order automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
			default:
				return __( 'We received your transaction ID and are verifying it on-chain. Do not pay again; the store will confirm your order after verification.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
	}


	/**
	 * Parse a plain decimal string (dot or comma separator).
	 *
	 * Rejects scientific notation, inf/nan, thousands separators and any
	 * trailing garbage instead of silently truncating like a (float) cast.
	 *
	 * @param string $raw Raw value.
	 * @return array{negative:bool,whole:string,frac:string}|null
	 */
	private static function parse_decimal( $raw ) {
		$raw = trim( (string) $raw );
		if ( 1 !== preg_match( '/^([+-])?(\d*)(?:[.,](\d+))?$/', $raw, $m ) ) {
			return null;
		}
		$whole = isset( $m[2] ) ? $m[2] : '';
		$frac  = isset( $m[3] ) ? $m[3] : '';
		if ( '' === $whole && '' === $frac ) {
			return null;
		}
		$whole = ltrim( $whole, '0' );
		return array(
			'negative' => isset( $m[1] ) && '-' === $m[1] && ( '' !== $whole || '' !== trim( $frac, '0' ) ),
			'whole'    => '' === $whole ? '0' : $whole,
			'frac'     => $frac,
		);
	}

	/**
	 * Format a parsed decimal canonically (dot separator, no trailing zeros).
	 *
	 * @param array $parsed Parsed decimal.
	 * @return string
	 */
	private static function format_decimal( $parsed ) {
		$frac = rtrim( $parsed['frac'], '0' );
		$text = $parsed['whole'] . ( '' !== $frac ? '.' . $frac : '' );
		return $parsed['negative'] ? '-' . $text : $text;
	}

	/**
	 * Convert a parsed decimal to signed micro-units (6 decimal places) as an
	 * integer string. Exact string math; no float anywhere.
	 *
	 * @param array $parsed       Parsed decimal.
	 * @param bool  $round_half_up Round excess precision half-up instead of
	 *                            rejecting it (used for order totals, which
	 *                            may carry more than 6 decimal places).
	 * @return string|null Signed integer string, or null on excess precision.
	 */
	private static function decimal_to_micro( $parsed, $round_half_up ) {
		$frac = $parsed['frac'];
		$up   = false;
		if ( strlen( $frac ) > 6 ) {
			$excess = substr( $frac, 6 );
			if ( '' !== trim( $excess, '0' ) ) {
				if ( ! $round_half_up ) {
					return null;
				}
				$up = $excess[0] >= '5';
			}
			$frac = substr( $frac, 0, 6 );
		}
		$micro = ltrim( $parsed['whole'] . str_pad( $frac, 6, '0' ), '0' );
		$micro = '' === $micro ? '0' : $micro;
		if ( $up ) {
			$micro = USDTPay_Validator::decimal_add( $micro, '1' );
		}
		if ( $parsed['negative'] && '0' !== $micro ) {
			return '-' . $micro;
		}
		return $micro;
	}

	/**
	 * Format signed micro-units as a decimal string with exactly 6 places.
	 *
	 * @param string $micro Signed integer string.
	 * @return string
	 */
	private static function micro_to_decimal( $micro ) {
		$negative = isset( $micro[0] ) && '-' === $micro[0];
		$digits   = str_pad( ltrim( $micro, '-0' ), 7, '0', STR_PAD_LEFT );
		if ( '' === trim( $digits, '0' ) ) {
			$negative = false;
		}
		$text = substr( $digits, 0, -6 ) . '.' . substr( $digits, -6 );
		$text = ltrim( $text, '0' );
		if ( '' === $text || '.' === $text[0] ) {
			$text = '0' . $text;
		}
		return $negative ? '-' . $text : $text;
	}

	/**
	 * Compare two signed integer strings: -1, 0 or 1.
	 *
	 * @param string $a First integer string.
	 * @param string $b Second integer string.
	 * @return int
	 */
	private static function signed_compare( $a, $b ) {
		$a_neg = isset( $a[0] ) && '-' === $a[0];
		$b_neg = isset( $b[0] ) && '-' === $b[0];
		$a_abs = ltrim( $a, '-0' );
		$b_abs = ltrim( $b, '-0' );
		$a_abs = '' === $a_abs ? '0' : $a_abs;
		$b_abs = '' === $b_abs ? '0' : $b_abs;
		if ( '0' === $a_abs ) {
			$a_neg = false;
		}
		if ( '0' === $b_abs ) {
			$b_neg = false;
		}
		if ( $a_neg !== $b_neg ) {
			return $a_neg ? -1 : 1;
		}
		$cmp = USDTPay_Validator::decimal_compare( $a_abs, $b_abs );
		return $a_neg ? -$cmp : $cmp;
	}

	/**
	 * Add two signed integer strings exactly.
	 *
	 * @param string $a First integer string.
	 * @param string $b Second integer string.
	 * @return string
	 */
	private static function signed_add( $a, $b ) {
		$a_neg = isset( $a[0] ) && '-' === $a[0];
		$b_neg = isset( $b[0] ) && '-' === $b[0];
		$a_abs = ltrim( $a, '-0' );
		$b_abs = ltrim( $b, '-0' );
		$a_abs = '' === $a_abs ? '0' : $a_abs;
		$b_abs = '' === $b_abs ? '0' : $b_abs;
		if ( $a_neg === $b_neg ) {
			$sum = USDTPay_Validator::decimal_add( $a_abs, $b_abs );
			return $a_neg && '0' !== $sum ? '-' . $sum : $sum;
		}
		$cmp = USDTPay_Validator::decimal_compare( $a_abs, $b_abs );
		if ( 0 === $cmp ) {
			return '0';
		}
		if ( $cmp > 0 ) {
			$diff = self::unsigned_subtract( $a_abs, $b_abs );
			return $a_neg ? '-' . $diff : $diff;
		}
		$diff = self::unsigned_subtract( $b_abs, $a_abs );
		return $b_neg ? '-' . $diff : $diff;
	}

	/**
	 * Subtract unsigned integer strings ($a >= $b) exactly.
	 *
	 * @param string $a Minuend.
	 * @param string $b Subtrahend.
	 * @return string
	 */
	private static function unsigned_subtract( $a, $b ) {
		$i      = strlen( $a ) - 1;
		$j      = strlen( $b ) - 1;
		$borrow = 0;
		$result = '';
		while ( $i >= 0 ) {
			$digit = (int) $a[ $i ] - $borrow - ( $j >= 0 ? (int) $b[ $j ] : 0 );
			if ( $digit < 0 ) {
				$digit += 10;
				$borrow = 1;
			} else {
				$borrow = 0;
			}
			$result = $digit . $result;
			$i--;
			$j--;
		}
		$result = ltrim( $result, '0' );
		return '' === $result ? '0' : $result;
	}

	/**
	 * Multiply an unsigned integer string by a small non-negative int.
	 *
	 * @param string $a          Integer string.
	 * @param int    $multiplier Small multiplier (fits a PHP int).
	 * @return string
	 */
	private static function unsigned_multiply_small( $a, $multiplier ) {
		if ( 0 === $multiplier || '0' === ltrim( $a, '0' ) ) {
			return '0';
		}
		$carry  = 0;
		$result = '';
		for ( $i = strlen( $a ) - 1; $i >= 0; $i-- ) {
			$product = (int) $a[ $i ] * $multiplier + $carry;
			$result  = ( $product % 10 ) . $result;
			$carry   = intdiv( $product, 10 );
		}
		while ( $carry > 0 ) {
			$result = ( $carry % 10 ) . $result;
			$carry  = intdiv( $carry, 10 );
		}
		$result = ltrim( $result, '0' );
		return '' === $result ? '0' : $result;
	}

	/**
	 * Divide an unsigned integer string by a small positive int, rounding
	 * half-up. Used for percent adjustments at micro precision.
	 *
	 * @param string $a       Integer string.
	 * @param int    $divisor Small positive divisor.
	 * @return string
	 */
	private static function unsigned_divide_small_round( $a, $divisor ) {
		$remainder = 0;
		$result    = '';
		for ( $i = 0; $i < strlen( $a ); $i++ ) {
			$current   = $remainder * 10 + (int) $a[ $i ];
			$quotient  = intdiv( $current, $divisor );
			$remainder = $current - $quotient * $divisor;
			$result   .= $quotient;
		}
		$result = ltrim( $result, '0' );
		$result = '' === $result ? '0' : $result;
		if ( $remainder * 2 >= $divisor ) {
			$result = USDTPay_Validator::decimal_add( $result, '1' );
		}
		return $result;
	}

	/**
	 * Apply the configured markup/discount to an order total.
	 *
	 * Exact decimal string math at 6 decimal places (the precision every
	 * supported network can represent). Returns null — never a silently
	 * floored minimum — when the total or the adjustment is invalid, or the
	 * result would be zero or negative, so checkout fails closed.
	 *
	 * @param string|float $total Order total.
	 * @return string|null Adjusted USDT amount with 6 decimals, or null.
	 */
	public function adjusted_amount( $total ) {
		return self::adjusted_amount_with_adjustment( $total, $this->adjustment_config() );
	}

	/**
	 * adjusted_amount() with an explicit adjustment (the snapshot's own,
	 * when revalidating a frozen amount against a possibly edited total).
	 *
	 * @param string|float $total      Order total.
	 * @param array|null   $adjustment Validated adjustment config.
	 * @return string|null
	 */
	private static function adjusted_amount_with_adjustment( $total, $adjustment ) {
		if ( is_float( $total ) ) {
			if ( ! is_finite( $total ) ) {
				return null;
			}
			$total = sprintf( '%.6F', $total );
		}
		if ( ! is_string( $total ) && ! is_numeric( $total ) ) {
			return null;
		}
		$parsed_total = self::parse_decimal( (string) $total );
		if ( null === $parsed_total || $parsed_total['negative'] ) {
			return null;
		}
		$total_micro = self::decimal_to_micro( $parsed_total, true );
		if ( null === $total_micro || '0' === $total_micro ) {
			return null; // A free/zero order must not be charged a minimum amount.
		}
		if ( null === $adjustment ) {
			return null;
		}
		if ( 'none' === $adjustment['type'] ) {
			return self::micro_to_decimal( $total_micro );
		}
		$value_micro = self::decimal_to_micro( $adjustment['value'], false );
		if ( null === $value_micro ) {
			return null;
		}
		if ( 'fixed' === $adjustment['type'] ) {
			$result_micro = self::signed_add( $total_micro, $value_micro );
		} else {
			// Percent: total * (1 + value/100). With value in micro-percent,
			// the factor is (100000000 + value_micro) / 100000000, and the
			// range check guarantees the numerator is a positive PHP int.
			$factor       = 100000000 + (int) $value_micro;
			$result_micro = self::unsigned_divide_small_round(
				self::unsigned_multiply_small( $total_micro, $factor ),
				100000000
			);
		}
		if ( self::signed_compare( $result_micro, '0' ) <= 0 ) {
			return null;
		}
		return self::micro_to_decimal( $result_micro );
	}


	/**
	 * Base amount plus one candidate suffix (1–9999 micro-USDT).
	 * process_payment() walks candidates until one is atomically
	 * reserved; amount and suffix in the snapshot always come from the
	 * same candidate, so base + suffix = expected amount by construction.
	 *
	 * @param string $base_amount  Adjusted amount with 6 decimals.
	 * @param int    $suffix_micro Suffix in micro-USDT (1–9999).
	 * @return array{amount:string,suffix:string}|null
	 */
	private static function unique_amount_with_suffix( $base_amount, $suffix_micro ) {
		$parsed = self::parse_decimal( (string) $base_amount );
		if ( null === $parsed || $parsed['negative'] ) {
			return null;
		}
		$base_micro = self::decimal_to_micro( $parsed, false );
		if ( null === $base_micro || '0' === $base_micro
			|| $suffix_micro < 1 || $suffix_micro > 9999 ) {
			return null;
		}
		$amount_micro = USDTPay_Validator::decimal_add( $base_micro, (string) $suffix_micro );
		return array(
			'amount' => self::micro_to_decimal( $amount_micro ),
			'suffix' => self::micro_to_decimal( (string) $suffix_micro ),
		);
	}

	/**
	 * Wallet deep link / payment URI for an order, or empty string.
	 *
	 * EVM uses EIP-681 (MetaMask/Trust Wallet), Solana uses Solana Pay,
	 * TRON uses the Trust Wallet universal link, and TON uses the official
	 * jetton deep link (ton://transfer/<address>?jetton=<master>&amount=
	 * <micro-units>&text=<comment>) so the QR opens a USDT jetton transfer
	 * with the exact amount instead of a native-TON send to a bare address.
	 *
	 * Fail-closed: the address is semantically re-validated for the
	 * network (denylist/contract/burn/mint/master/testnet/checksum),
	 * canonicalized (TRON base58, TON url-safe), and the amount is
	 * normalized and must convert exactly to base units, so corrupt
	 * meta or a pasted contract address can never produce a URI.
	 *
	 * @param string $network   Network id.
	 * @param string $address   Merchant address.
	 * @param string $amount    Decimal USDT amount.
	 * @param string $reference Optional order reference (TON comment text).
	 * @return string
	 */
	public static function payment_uri( $network, $address, $amount, $reference = '' ) {
		if ( ! is_string( $network ) || ! is_string( $address ) || ( ! is_string( $amount ) && ! is_numeric( $amount ) ) ) {
			return '';
		}
		$address = trim( $address );
		$amount  = trim( (string) $amount );
		$config  = USDTPay_Networks::get( $network );
		if ( null === $config ) {
			return '';
		}
		// Semantic validation BEFORE any URI exists: denylist, token
		// contract/mint/master, burn/zero/system, testnet and checksum
		// forms are refused here, not only at configuration time, so a
		// refund/deep link can never point at a stranded-funds address.
		if ( method_exists( 'USDTPay_Validator', 'address_semantic_error' ) ) {
			try {
				$semantic_error = USDTPay_Validator::address_semantic_error( $network, $address );
			} catch ( Throwable $e ) {
				return '';
			}
			if ( is_string( $semantic_error ) && '' !== $semantic_error ) {
				return '';
			}
		}
		if ( ! USDTPay_Networks::is_valid_address( $network, $address ) ) {
			return '';
		}
		// A definitive cached owner verdict (admin/cron refreshed)
		// blocks the deep link for a token account entered as the
		// owner, cache-read only: rendering never launches RPC, and
		// unknown/ok generate exactly as before.
		if ( in_array( $network, array( 'solana', 'ton' ), true )
			&& 'token_account' === self::token_account_verdict_cache_only( $network, $address ) ) {
			return '';
		}
		// Canonical form in the URI: TRON hex -> base58, TON friendly
		// (+/ or raw) -> url-safe friendly, EVM -> lower. The URI then
		// names exactly the address that registration/comparison sees.
		$canonical = self::canonical_address( $network, $address );
		if ( '' !== $canonical ) {
			$address = $canonical;
		}
		// Normalized decimal (1.5000000 -> 1.5, 00010.50 -> 10.5);
		// exact base-unit conversion still gates precision/zero.
		$parsed_amount = self::parse_decimal( $amount );
		if ( null === $parsed_amount || $parsed_amount['negative'] ) {
			return '';
		}
		$amount = self::format_decimal( $parsed_amount );
		$units  = USDTPay_Validator::amount_to_base_units( $amount, (int) $config['decimals'] );
		if ( null === $units || '0' === ltrim( $units, '0' ) ) {
			return '';
		}
		if ( 'evm' === $config['family'] ) {
			return sprintf(
				'ethereum:%s@%d/transfer?address=%s&uint256=%s',
				rawurlencode( (string) $config['contract'] ),
				(int) $config['chain_id'],
				rawurlencode( $address ),
				$units
			);
		}
		if ( 'solana' === $network ) {
			return 'solana:' . rawurlencode( $address )
				. '?amount=' . rawurlencode( $amount )
				. '&spl-token=' . rawurlencode( (string) $config['contract'] );
		}
		if ( 'trc20' === $network ) {
			return 'https://link.trustwallet.com/send?coin=195&address=' . rawurlencode( $address )
				. '&amount=' . rawurlencode( $amount )
				. '&token_id=' . rawurlencode( (string) $config['contract'] );
		}
		if ( 'ton' === $network ) {
			// Canonicalization above yields the url-safe friendly form
			// (also from +/ friendly or raw input); anything else fails.
			if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{48}$/', $address ) ) {
				return '';
			}
			$text = is_string( $reference ) ? trim( $reference ) : '';
			if ( '' !== $text ) {
				// A reference that would not survive sanitizing /
				// truncation intact must not become a DIFFERENT
				// comment in the QR/deep link: the box shows the
				// sealed comment for manual copy, and a QR carrying
				// another text would credit as needs_review. No
				// URI is the honest outcome.
				$clean = trim( substr( (string) preg_replace( '/[^A-Za-z0-9 _#.\-]/', '', $text ), 0, 64 ) );
				if ( $clean !== $text ) {
					return '';
				}
				$text = $clean;
			} else {
				$text = 'USDT payment';
			}
			// UQ presentation in the URI; EQ remains the canonical
			// internal key (owner cache, snapshot, claims).
			$display = USDTPay_Validator::ton_friendly_address( $address, false );
			return 'ton://transfer/' . rawurlencode( '' !== $display ? $display : $address )
				. '?jetton=' . rawurlencode( (string) $config['contract'] )
				. '&amount=' . $units
				. '&text=' . rawurlencode( $text );
		}
		return '';
	}

	/**
	 * Order meta value as a string, '' for non-scalar forms.
	 *
	 * @param mixed $value Meta value.
	 * @return string
	 */
	private static function scalar_meta_string( $value ) {
		return is_string( $value ) || is_numeric( $value ) ? (string) $value : '';
	}

	/**
	 * Replace instruction placeholders.
	 *
	 * Placeholder values come from order meta and are always escaped as
	 * plain text, so they can never inject markup into the instructions
	 * (the merchant-authored template itself still goes through wp_kses_post
	 * at the render site).
	 *
	 * @param string   $text       Template text.
	 * @param WC_Order $order      Order.
	 * @param bool     $plain_text Plain-text context: values unescaped
	 *                             (the caller strips tags/decodes entities).
	 * @return string
	 */
	private function fill_placeholders( $text, $order, $plain_text = false, $amount_override = null, $withhold = false, $pay_network = null, $pay_address = null ) {
		$network_meta = $order->get_meta( '_usdtpay_network' );
		$network      = is_string( $pay_network ) && '' !== $pay_network ? $pay_network
			: ( is_string( $network_meta ) ? $network_meta : '' );
		$config   = USDTPay_Networks::get( $network );
		// Single contract source: the registry contract the QR/deep link
		// and the verifier use. A snapshot contract that disagrees stops
		// payment (snapshot_is_coherent) instead of being printed here.
		$contract = null !== $config && isset( $config['contract'] ) ? (string) $config['contract'] : '';
		$values   = array(
			// Underpaid: {amount} is the exact remainder to send now,
			// never the full expected amount again. In a STOP state the
			// amount/address/contract placeholders are withheld so extra
			// instructions cannot re-issue payable details.
			'{amount}'   => $withhold ? '' : ( null !== $amount_override ? (string) $amount_override : self::scalar_meta_string( $order->get_meta( '_usdtpay_expected_amount' ) ) ),
			'{network}'  => self::network_label( $network ),
			'{address}'  => $withhold ? '' : ( is_string( $pay_address ) && '' !== $pay_address ? $pay_address
				: ( 'ton' === $network && '' !== USDTPay_Validator::ton_friendly_address( self::scalar_meta_string( $order->get_meta( '_usdtpay_address' ) ), false )
					? USDTPay_Validator::ton_friendly_address( self::scalar_meta_string( $order->get_meta( '_usdtpay_address' ) ), false )
					: self::scalar_meta_string( $order->get_meta( '_usdtpay_address' ) ) ) ),
			'{order_id}' => (string) $order->get_id(),
			'{contract}' => $withhold ? '' : $contract,
			'{issuer}'   => self::network_issuer( $network ),
		);
		if ( ! $plain_text ) {
			foreach ( $values as $key => $value ) {
				$values[ $key ] = esc_html( $value );
			}
		}
		return strtr( $text, $values );
	}

	/**
	 * Estimated network fee for display.
	 *
	 * Display-only, but still not a single RPC's word: gas price is the
	 * median of the network's endpoints (at least two must answer when
	 * two are configured), capped to a plausible range, inside a total
	 * time budget so dead RPCs cannot stall the payment page. Success
	 * and failure are both cached for a minute; a per-network lock
	 * stops a thundering herd of page views from each launching their
	 * own RPC round when the cache expires (latecomers get the stale
	 * value or the generic fee text). On Base the L1 data fee
	 * (GasPriceOracle getL1FeeUpperBound for a typical ERC-20 transfer
	 * size) is added to the L2 execution fee; the amount is rounded
	 * half-up to 8 decimals and a sub-1e-8 fee is shown as
	 * "<0.00000001", never as a misleading exact zero.
	 *
	 * @param string $network Network id.
	 * @return array{amount:string,symbol:string,l1_included:bool}|null
	 */
	private function estimate_fee( $network ) {
		$config = is_string( $network ) ? USDTPay_Networks::get( $network ) : null;
		if ( null === $config || 'evm' !== $config['family'] ) {
			return null;
		}
		if ( 'no' === $this->get_option( 'show_fee_estimate', 'yes' ) ) {
			return null; // Merchant opt-out: no render-time RPC at all.
		}
		$cache_key = 'usdtpay_fee_gw_' . $network;
		$fail_key  = 'usdtpay_fee_fail_' . $network;
		$cached    = function_exists( 'get_transient' ) ? get_transient( $cache_key ) : false;
		$stale     = $this->valid_fee_shape( $cached, $config, $network ) ? $cached : null;
		if ( null !== $stale ) {
			$stale['stale'] = (int) $stale['fresh_until'] <= time();
			if ( ! $stale['stale'] ) {
				return $stale;
			}
		}
		if ( function_exists( 'get_transient' ) && get_transient( $fail_key ) ) {
			return $stale;
		}

		$lock_name = 'usdtpay_fee_' . $network;
		$locked    = false;
		if ( function_exists( 'usdtpay_acquire_lock' ) ) {
			try {
				$locked = (bool) usdtpay_acquire_lock( $lock_name, 0 );
			} catch ( Throwable $e ) {
				$locked = false;
			}
			if ( ! $locked ) {
				return $stale; // Another view is refreshing; do not herd.
			}
		}
		try {
			// Re-check inside the lock: the previous holder may have
			// just refreshed the cache or recorded a failure.
			$cached = function_exists( 'get_transient' ) ? get_transient( $cache_key ) : false;
			if ( $this->valid_fee_shape( $cached, $config, $network )
				&& isset( $cached['fresh_until'] ) && (int) $cached['fresh_until'] > time() ) {
				$cached['stale'] = false;
				return $cached;
			}
			if ( function_exists( 'get_transient' ) && get_transient( $fail_key ) ) {
				return $stale;
			}
			$fee = $this->fetch_fee_estimate( $network, $config );
		} finally {
			if ( $locked && function_exists( 'usdtpay_release_lock' ) ) {
				usdtpay_release_lock( $lock_name );
			}
		}
		if ( null === $fee ) {
			if ( function_exists( 'set_transient' ) ) {
				set_transient( $fail_key, '1', defined( 'MINUTE_IN_SECONDS' ) ? MINUTE_IN_SECONDS : 60 );
			}
			return $stale;
		}
		$fee['fresh_until'] = time() + 60;
		$fee['sig']         = self::fee_signature( $network, $fee );
		if ( function_exists( 'set_transient' ) ) {
			// Keep the value a few minutes past freshness so lock
			// latecomers and brief RPC outages can serve it stale
			// (labelled stale, never "right now").
			set_transient( $cache_key, $fee, 300 );
		}
		$fee['stale'] = false;
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( $fail_key );
		}
		return $fee;
	}

	/**
	 * Signature over a cached fee estimate, keyed with the site
	 * salt when WordPress provides one ('' when wp_salt() exists
	 * but is broken, so readers fail closed; plain hash only with
	 * no wp_salt() at all, as in unit tests).
	 *
	 * @param string $network Network id.
	 * @param array  $fee     Fee array with amount/symbol/l1/fresh_until.
	 * @return string
	 */
	private static function fee_signature( $network, $fee ) {
		$payload = $network . '|' . ( isset( $fee['amount'] ) ? (string) $fee['amount'] : '' )
			. '|' . ( isset( $fee['symbol'] ) ? (string) $fee['symbol'] : '' )
			. '|' . ( ! empty( $fee['l1_included'] ) ? '1' : '0' )
			. '|' . ( isset( $fee['fresh_until'] ) ? (int) $fee['fresh_until'] : 0 );
		if ( function_exists( 'wp_salt' ) ) {
			try {
				$salt = wp_salt();
			} catch ( Throwable $e ) {
				$salt = '';
			}
			return is_string( $salt ) && '' !== $salt
				? hash_hmac( 'sha256', 'usdtpay-fee|' . $payload, $salt ) : '';
		}
		return hash( 'sha256', 'usdtpay-fee|' . $payload );
	}

	/**
	 * Whether a cached fee value has the exact expected shape (a
	 * poisoned transient must never reach the render).
	 *
	 * @param mixed $fee    Cached value.
	 * @param array $config Network config.
	 * @return bool
	 */
	private function valid_fee_shape( $fee, $config, $network = '' ) {
		if ( ! is_array( $fee ) || 5 !== count( $fee )
			|| ! isset( $fee['amount'], $fee['symbol'], $fee['l1_included'], $fee['fresh_until'], $fee['sig'] )
			|| ! is_string( $fee['amount'] ) || $fee['symbol'] !== $config['native']
			|| ! is_bool( $fee['l1_included'] ) || ! is_int( $fee['fresh_until'] )
			|| ! is_string( $fee['sig'] ) ) {
			return false;
		}
		// Signed like the owner verdict (network included, so a
		// value cannot be transplanted between networks): a
		// plausible-but-unsigned transient is not served as a
		// current fee. Unsigned legacy entries simply refresh.
		$signature = self::fee_signature( (string) $network, $fee );
		if ( '' === $signature || '' === $fee['sig'] || ! hash_equals( $signature, $fee['sig'] ) ) {
			return false;
		}
		// Own writes are fresh for 60s and kept 300s total: a
		// fresh_until far in the future (poisoned transient trying
		// to pin a fee) or long past is not our shape.
		if ( $fee['fresh_until'] > time() + 300 || $fee['fresh_until'] < time() - 300 ) {
			return false;
		}
		// Own-calculation cap: 10000 gwei x 65000 gas = 0.65, plus L1
		// capped at 1 => at most 1.65 coins, at most 8 decimals.
		if ( '<0.00000001' === $fee['amount'] ) {
			return true;
		}
		if ( 1 !== preg_match( '/^\d+(\.\d{1,8})?$/', $fee['amount'] ) ) {
			return false;
		}
		$parsed = self::parse_decimal( $fee['amount'] );
		if ( null === $parsed ) {
			return false;
		}
		$micro = self::decimal_to_micro( $parsed, false );
		return null !== $micro && '0' !== $micro
			&& self::signed_compare( $micro, '1650000' ) <= 0;
	}

	/**
	 * One JSON-RPC call to a configured endpoint, HTTPS only, no
	 * redirects, neutral user agent, response size capped.
	 *
	 * @param string $url     RPC URL.
	 * @param string $method  JSON-RPC method.
	 * @param array  $params  JSON-RPC params.
	 * @param float  $timeout Seconds.
	 * @return string|null Hex result string, or null on any failure.
	 */
	private function fee_rpc_call( $url, $method, $params, $timeout ) {
		if ( ! is_string( $url ) || 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) )
			|| $timeout <= 0 ) {
			return null;
		}
		$args = array(
			'timeout'             => min( 1.0, $timeout ), // No floor: the caller deadline is hard.
			'redirection'         => 0,
			'sslverify'           => true,
			'limit_response_size' => 65536,
			'user-agent'          => 'Zorvanx-Payment-Gateway-for-USDT',
			'headers'             => array(
				'Accept'       => 'application/json',
				'Content-Type' => 'application/json',
			),
			'body'                => wp_json_encode(
				array(
					'jsonrpc' => '2.0',
					'id'      => 1,
					'method'  => $method,
					'params'  => $params,
				)
			),
		);
		$response = function_exists( 'wp_safe_remote_post' )
			? wp_safe_remote_post( $url, $args )
			: wp_remote_post( $url, $args );
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return null;
		}
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['result'] )
			|| ( isset( $decoded['error'] ) && null !== $decoded['error'] )
			|| ! is_string( $decoded['result'] )
			|| 1 !== preg_match( '/^0x[0-9a-fA-F]{1,64}$/', $decoded['result'] ) ) {
			return null;
		}
		return $decoded['result'];
	}

	/**
	 * Honest central value of fee answers (wei integer strings).
	 * Three or more: the median, so one lying endpoint on either
	 * side cannot move it. Exactly two: their mean, but only when
	 * they are close (ratio at most 2 — at ratio 4 the mean is
	 * 37.5% under the high answer or 150% over the low one, which
	 * is total disagreement dressed as an estimate); far apart,
	 * one is lying and neither the low nor the high one may be
	 * presented as the fee, so the caller falls back to generic
	 * text. One answer is returned as-is (single-endpoint networks
	 * only; callers enforce their quorum).
	 *
	 * @param string[] $values Wei integer strings.
	 * @return string|null
	 */
	private static function fee_quorum_median( $values ) {
		if ( array() === $values ) {
			return null;
		}
		usort(
			$values,
			static function ( $a, $b ) {
				return USDTPay_Validator::decimal_compare( $a, $b );
			}
		);
		if ( 2 === count( $values ) ) {
			$low  = $values[0];
			$high = $values[1];
			if ( self::signed_compare( $high, self::unsigned_multiply_small( $low, 2 ) ) > 0 ) {
				return null;
			}
			return self::unsigned_divide_small_round(
				USDTPay_Validator::decimal_add( $low, $high ),
				2
			);
		}
		return $values[ intdiv( count( $values ), 2 ) ];
	}

	/**
	 * Fetch and compute the fee estimate (median gas price quorum).
	 *
	 * @param string $network Network id.
	 * @param array  $config  Network config.
	 * @return array{amount:string,symbol:string,l1_included:bool}|null
	 */
	private function fetch_fee_estimate( $network, $config ) {
		$rpcs = isset( $config['rpcs'] ) && is_array( $config['rpcs'] ) ? $config['rpcs'] : array();
		if ( array() === $rpcs ) {
			return null;
		}
		$deadline   = microtime( true ) + 2.5;
		$gas_prices = array();
		foreach ( $rpcs as $rpc_url ) {
			$remaining = $deadline - microtime( true );
			if ( $remaining < 0.2 ) {
				break;
			}
			$hex = $this->fee_rpc_call( $rpc_url, 'eth_gasPrice', array(), $remaining );
			if ( null === $hex ) {
				continue;
			}
			$wei = USDTPay_Validator::hex_to_decimal_string( $hex );
			// Plausible range: above near-zero (0.0001 gwei) and at
			// most 10000 gwei. A lying-low 0/1-wei answer is a
			// non-answer, discarded like a lying-high one, so it
			// cannot drag the estimate to "<0.00000001" while an
			// honest endpoint reports a real fee.
			if ( null !== $wei
				&& self::signed_compare( $wei, '100000' ) > 0
				&& self::signed_compare( $wei, '10000000000000' ) <= 0 ) {
				$gas_prices[] = $wei;
			}
		}
		$quorum = min( 2, count( $rpcs ) );
		if ( count( $gas_prices ) < $quorum ) {
			return null;
		}
		$median_gas = self::fee_quorum_median( $gas_prices );
		if ( null === $median_gas ) {
			return null; // Two answers too far apart: generic text.
		}
		$fee_wei    = self::unsigned_multiply_small( $median_gas, 65000 );
		$l1_included = false;
		if ( 'base' === $network ) {
			// OP-Stack GasPriceOracle predeploy, getL1FeeUpperBound(180):
			// selector f1c7a58b, unsigned size of a typical ERC-20
			// transfer transaction. Upper bound, display only, capped.
			$data       = '0xf1c7a58b' . str_pad( dechex( 180 ), 64, '0', STR_PAD_LEFT );
			$l1_answers = array();
			foreach ( $rpcs as $rpc_url ) {
				// Recalculate the remaining budget for EVERY L1 call:
				// reusing one stale $remaining let up to 3 calls each
				// spend the full share and break the 2.5s deadline.
				$remaining = $deadline - microtime( true );
				if ( $remaining < 0.2 ) {
					break;
				}
				$hex = $this->fee_rpc_call(
					$rpc_url,
					'eth_call',
					array(
						array(
							'to'   => '0x420000000000000000000000000000000000000F',
							'data' => $data,
						),
						'latest',
					),
					$remaining
				);
				if ( null === $hex ) {
					continue;
				}
				$l1_wei = USDTPay_Validator::hex_to_decimal_string( $hex );
				// Zero and over-cap answers are discarded and the
				// remaining endpoints still get asked: one broken
				// RPC must neither suppress the L1 warning with a
				// fake 0 nor veto an honest answer by breaking.
				if ( null !== $l1_wei
					&& self::signed_compare( $l1_wei, '0' ) > 0
					&& self::signed_compare( $l1_wei, '1000000000000000000' ) <= 0 ) {
					$l1_answers[] = $l1_wei;
				}
			}
			// Same quorum as the gas price: at least two answers in
			// agreement, or the L1 component is left out and the
			// box prints its L1 warning instead of a false total.
			if ( count( $l1_answers ) >= 2 ) {
				$l1_median = self::fee_quorum_median( $l1_answers );
				if ( null !== $l1_median ) {
					$fee_wei     = USDTPay_Validator::decimal_add( $fee_wei, $l1_median );
					$l1_included = true;
				}
			}
		}
		return array(
			'amount'      => self::format_fee_wei( $fee_wei ),
			'symbol'      => $config['native'],
			'l1_included' => $l1_included,
		);
	}

	/**
	 * Format a wei fee as a coin amount rounded half-up to 8 decimals.
	 * A positive fee below half of 1e-8 is "<0.00000001", never "0".
	 *
	 * @param string $fee_wei Integer wei.
	 * @return string
	 */
	private static function format_fee_wei( $fee_wei ) {
		$padded = str_pad( ltrim( (string) $fee_wei, '0' ), 19, '0', STR_PAD_LEFT );
		$whole  = ltrim( substr( $padded, 0, -18 ), '0' );
		$frac18 = substr( $padded, -18 );
		$frac8  = substr( $frac18, 0, 8 );
		if ( substr( $frac18, 8, 1 ) >= '5' ) {
			$rounded = USDTPay_Validator::decimal_add( ( '' === $whole ? '0' : $whole ) . $frac8, '1' );
			$rounded = str_pad( $rounded, 9, '0', STR_PAD_LEFT );
			$whole   = ltrim( substr( $rounded, 0, -8 ), '0' );
			$frac8   = substr( $rounded, -8 );
		}
		$frac = rtrim( $frac8, '0' );
		if ( '' === $whole && '' === $frac ) {
			return '<0.00000001';
		}
		return ( '' === $whole ? '0' : $whole ) . ( '' !== $frac ? '.' . $frac : '' );
	}


	/**
	 * Alert when the settings option is created for the first time.
	 *
	 * WordPress fires add_option_{$option} with ($option, $value); this is
	 * the moment the first wallet address enters the store.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  New settings.
	 */
	public static function settings_created_alert( $option, $value ) {
		self::send_settings_alert( array(), is_array( $value ) ? $value : array(), 'created' );
	}

	/**
	 * Alert when the settings option changes.
	 *
	 * @param mixed $old_value Previous settings.
	 * @param mixed $new_value New settings.
	 */
	public static function settings_updated_alert( $old_value, $new_value ) {
		self::send_settings_alert(
			is_array( $old_value ) ? $old_value : array(),
			is_array( $new_value ) ? $new_value : array(),
			'updated'
		);
	}

	/**
	 * Capture settings in the PRE-delete generic `delete_option` hook.
	 * The specific delete_option_{$option} hook fires after deletion,
	 * when get_option() already returns the default.
	 *
	 * @param string $option Option name being deleted.
	 */
	public static function settings_capture_before_delete( $option ) {
		if ( 'woocommerce_usdtpay_settings' !== $option ) {
			return;
		}
		$old = function_exists( 'get_option' ) ? get_option( 'woocommerce_usdtpay_settings', array() ) : array();
		self::$pending_deleted_settings = is_array( $old ) ? $old : array();
	}

	/**
	 * Alert when the settings option was deleted (post-delete hook).
	 * Sends exactly once with the captured old values; a deletion
	 * that never happened (no capture, option still present with no
	 * captured values) does not cry wolf. Direct calls without the
	 * capture hook fall back to reading the still-present option.
	 *
	 * @param string $option Option name.
	 */
	public static function settings_deleted_alert( $option ) {
		if ( 'woocommerce_usdtpay_settings' !== $option ) {
			return;
		}
		if ( null !== self::$pending_deleted_settings ) {
			$old = self::$pending_deleted_settings;
			self::$pending_deleted_settings = null;
		} else {
			$current = function_exists( 'get_option' ) ? get_option( 'woocommerce_usdtpay_settings', null ) : null;
			if ( null === $current ) {
				return; // Nothing captured and nothing there: no alert.
			}
			$old = is_array( $current ) ? $current : array();
		}
		self::send_settings_alert( $old, array(), 'deleted' );
	}

	/**
	 * Canonical form of a sensitive setting for change comparison, so
	 * materializing a default, reformatting a decimal (0.50 -> 0.5) or
	 * collapsing whitespace in a text is not reported as a compromise.
	 * An absent key is the field default.
	 *
	 * @param string $key   Setting key.
	 * @param array  $values Settings array.
	 * @return string
	 */
	private static function canonical_setting_value( $key, $values ) {
		$defaults = array(
			'enabled'          => 'no',
			'title'            => __( 'Pay with USDT (direct to our wallet)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'description'      => self::default_description(),
			'instructions'     => '',
			'test_mode'        => 'no',
			'final_status'     => 'processing',
			'adjustment_type'  => 'none',
			'adjustment_value' => '0',
			'confirmations'    => '3',
			'expiry_hours'     => '24',
			'trongrid_api_key' => '',
			'show_fee_estimate' => 'yes',
			'trust_wallet_link' => 'yes',
		);
		// English literals: a default stored under another locale (or
		// before translation) is still just the default.
		$english_defaults = array(
			'title'       => 'Pay with USDT (direct to our wallet)',
			'description' => 'Pay in USDT directly to our wallet, then submit your transaction ID so we can verify it on-chain. After placing the order you will see the exact amount to send: it includes a unique fraction of a cent that identifies your order, so send it exactly as shown and do not round it. No account or card needed.',
		);
		if ( ! isset( $values[ $key ] ) ) {
			return isset( $defaults[ $key ] ) ? $defaults[ $key ] : '';
		}
		if ( ! is_string( $values[ $key ] ) && ! is_numeric( $values[ $key ] ) && ! is_bool( $values[ $key ] ) ) {
			// Present but non-scalar: a distinct invalid state, not
			// the default, so writing it alerts. The TronGrid key
			// is the exception: its consumer treats any non-string
			// as "no stored key", so canonical follows it.
			return 'trongrid_api_key' === $key ? '' : 'invalid:' . gettype( $values[ $key ] );
		}
		if ( 'trongrid_api_key' === $key && ! is_string( $values[ $key ] ) ) {
			return ''; // Consumer: non-string stored key = no key.
		}
		// Canonical form follows the CONSUMER's semantics, so a
		// change that changes behaviour can never compare equal:
		// only the exact string 'yes' enables (gateway/Blocks/test
		// mode), adjustment/final-status values are case-sensitive
		// allowlists, and confirmations/expiry must be clean whole
		// numbers. Invalid forms get a distinct marker and alert
		// instead of masquerading as the previous valid value.
		if ( in_array( $key, array( 'enabled', 'test_mode', 'show_fee_estimate', 'trust_wallet_link' ), true ) ) {
			return 'yes' === $values[ $key ] ? 'yes' : 'no';
		}
		$value = is_bool( $values[ $key ] ) ? ( $values[ $key ] ? 'yes' : 'no' ) : trim( (string) $values[ $key ] );
		if ( 'adjustment_value' === $key ) {
			$parsed = self::parse_decimal( $value );
			return null !== $parsed ? self::format_decimal( $parsed ) : 'invalid:' . $value;
		}
		if ( 'adjustment_type' === $key ) {
			return in_array( $value, array( 'none', 'percent', 'fixed' ), true ) ? $value : 'invalid:' . $value;
		}
		if ( 'final_status' === $key ) {
			return in_array( $value, array( 'processing', 'completed', 'on-hold' ), true ) ? $value : 'invalid:' . $value;
		}
		if ( 'confirmations' === $key ) {
			return self::is_clean_int_setting( $values[ $key ], 1, 100 )
				? (string) (int) $values[ $key ] : 'invalid:' . $value;
		}
		if ( 'expiry_hours' === $key ) {
			return self::is_clean_int_setting( $values[ $key ], 1, 720 )
				? (string) (int) $values[ $key ] : 'invalid:' . $value;
		}
		if ( in_array( $key, array( 'instructions', 'description' ), true ) ) {
			// Paragraph structure is customer-visible (wpautop /
			// email lines): normalize line endings and per-line
			// spacing, but a paragraph break is a real change,
			// never collapsed into a space. 3+ blank lines and a
			// single blank line render the same, so they compare
			// equal; CRLF vs LF and trailing spaces do not alert.
			$text  = str_replace( array( "\r\n", "\r" ), "\n", (string) $values[ $key ] );
			$lines = array_map(
				static function ( $line ) {
					return trim( (string) preg_replace( '/[ \t]+/u', ' ', $line ) );
				},
				explode( "\n", $text )
			);
			$value = trim( (string) preg_replace( "/\n{3,}/", "\n\n", implode( "\n", $lines ) ) );
		} else {
			$value = (string) preg_replace( '/\s+/u', ' ', $value );
		}
		if ( '' === $value && 'title' === $key ) {
			// The title consumer falls back to the default text on
			// empty, so absent -> '' materializes nothing. (An
			// empty description is shown empty; it stays distinct.)
			return $defaults[ $key ];
		}
		if ( isset( $english_defaults[ $key ] ) && $value === $english_defaults[ $key ] ) {
			return $defaults[ $key ];
		}
		return $value;
	}

	/**
	 * Whether settings arm charging/customer instructions.
	 *
	 * @param array $values Settings.
	 * @return bool
	 */
	private static function settings_are_armed( $values ) {
		if ( 'yes' === self::canonical_setting_value( 'enabled', $values )
			|| 'yes' === self::canonical_setting_value( 'test_mode', $values )
			|| '' !== self::canonical_setting_value( 'instructions', $values ) ) {
			return true;
		}
		foreach ( array_keys( USDTPay_Networks::all() ) as $network_id ) {
			$address = isset( $values[ $network_id . '_address' ] ) && is_string( $values[ $network_id . '_address' ] )
				? trim( $values[ $network_id . '_address' ] ) : '';
			if ( '' !== $address ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Truncate an alert value by characters (never splitting UTF-8),
	 * keeping head and tail with an explicit marker so an address at
	 * the end of long instructions stays visible. Wallet-address
	 * changes themselves are never truncated (separate loop).
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function truncate_alert_value( $value ) {
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
		if ( $length <= 1000 ) {
			return $value;
		}
		// Head + centre + tail, with the omission declared (total
		// length and hash of the full value) so content inserted in
		// the middle can neither hide silently nor be mistaken for
		// the whole text: the merchant is told to review the full
		// value in settings, and the hash identifies it exactly.
		$marker = sprintf(
			/* translators: 1: total characters, 2: sha256 of the full value */
			__( '…[truncated: %1$d characters total, sha256 %2$s; parts not shown — review the full value in settings]…', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			$length,
			hash( 'sha256', $value )
		);
		if ( function_exists( 'mb_substr' ) ) {
			$centre_start = max( 0, intdiv( $length, 2 ) - 150 );
			return mb_substr( $value, 0, 300, 'UTF-8' )
				. ' ' . $marker . ' '
				. mb_substr( $value, $centre_start, 300, 'UTF-8' )
				. ' ' . $marker . ' '
				. mb_substr( $value, -300, null, 'UTF-8' );
		}
		$centre_start = max( 0, intdiv( $length, 2 ) - 150 );
		return substr( $value, 0, 300 )
			. ' ' . $marker . ' '
			. substr( $value, $centre_start, 300 )
			. ' ' . $marker . ' '
			. substr( $value, -300 );
	}

	/**
	 * Alert display form of a setting value: secrets are reported
	 * as set/cleared only, never by value, in alert emails and in
	 * the dedupe hash input built from them.
	 *
	 * @param string $key   Setting key.
	 * @param string $value Canonical value.
	 * @return string
	 */
	private static function alert_display_value( $key, $value ) {
		if ( '' === $value ) {
			return __( '(empty)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		if ( 'trongrid_api_key' === $key ) {
			return __( '(set, hidden)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		return self::truncate_alert_value( $value );
	}

	/**
	 * Email the admin about sensitive settings changes, with old/new values
	 * and who made the change, so a substitution can be spotted and undone.
	 *
	 * @param array  $old_value Previous settings (empty on first creation).
	 * @param array  $new_value New settings (empty on deletion).
	 * @param string $mode      created|updated|deleted.
	 */
	private static function send_settings_alert( $old_value, $new_value, $mode ) {
		$created = 'created' === $mode;
		$deleted = 'deleted' === $mode;
		// No "armed" early return: creating the option with only a
		// pre-seeded sensitive value (attacker title, extreme
		// adjustment, changed final status/confirmations/expiry) must
		// alert then, not hide until a later arming change shows only
		// that moment's diff. Defaults alone produce no changes below
		// and return there.

		$changes      = array();
		// Full canonical old/new pairs for the dedupe hash: the
		// display values are truncated/masked, so hashing those
		// would collapse distinct changes (a second TronGrid key
		// rotation, an edit in the truncated middle) into one.
		// Secrets enter the hash only as their sha256.
		$full_changes = array();
		// With USDTPAY_ADDRESSES defined, database addresses are a shadow
		// copy that never reaches checkout; clearing or editing them is
		// not an effective address change and must not cry wolf.
		if ( ! self::addresses_constant_defined() ) {
			foreach ( array_keys( USDTPay_Networks::all() ) as $network_id ) {
				$old = isset( $old_value[ $network_id . '_address' ] ) && is_string( $old_value[ $network_id . '_address' ] ) ? trim( $old_value[ $network_id . '_address' ] ) : '';
				$new = isset( $new_value[ $network_id . '_address' ] ) && is_string( $new_value[ $network_id . '_address' ] ) ? trim( $new_value[ $network_id . '_address' ] ) : '';
				if ( self::canonical_address( $network_id, $old ) !== self::canonical_address( $network_id, $new ) ) {
					$changes[]      = array(
						'label' => sprintf(
							/* translators: %s: network label */
							__( 'Wallet address — %s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
							self::network_label( $network_id )
						),
						'old'   => '' === $old ? __( '(empty)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) : $old,
						'new'   => '' === $new ? __( '(empty)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) : $new,
					);
					$full_changes[] = array( $network_id . '_address', self::canonical_address( $network_id, $old ), self::canonical_address( $network_id, $new ) );
				}
			}
		}
		$sensitive = array(
			'enabled'          => __( 'Gateway enabled', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'title'            => __( 'Checkout title', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'description'      => __( 'Checkout description', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'instructions'     => __( 'Extra payment instructions', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'test_mode'        => __( 'Test mode', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'final_status'     => __( 'Order status after verified payment', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'adjustment_type'  => __( 'Crypto price adjustment type', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'adjustment_value' => __( 'Crypto price adjustment value', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'confirmations'    => __( 'Minimum confirmations', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'expiry_hours'     => __( 'Payment window (hours)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'trongrid_api_key' => __( 'TronGrid API key', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'show_fee_estimate' => __( 'Show estimated network fee', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'trust_wallet_link' => __( 'Trust Wallet link/QR for TRON', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
		);
		$changed_keys = array();
		foreach ( $sensitive as $key => $label ) {
			$old = self::canonical_setting_value( $key, $old_value );
			$new = self::canonical_setting_value( $key, $new_value );
			if ( $old !== $new ) {
				$changed_keys[ $key ] = true;
				$changes[]            = array(
					'label' => $label,
					'old'   => self::alert_display_value( $key, $old ),
					'new'   => self::alert_display_value( $key, $new ),
				);
				$full_changes[]       = 'trongrid_api_key' === $key
					? array( $key, hash( 'sha256', $old ), hash( 'sha256', $new ) )
					: array( $key, $old, $new );
			}
		}
		// Arming transition (update that first enables/test/instructions/
		// address): also list every sensitive value already present
		// that differs from its default, so pre-seeded values cannot
		// hide behind the diff of the arming moment alone.
		if ( ! $created && ! $deleted ) {
			$was_armed = self::settings_are_armed( $old_value );
			$now_armed = self::settings_are_armed( $new_value );
			if ( ! $was_armed && $now_armed ) {
				foreach ( $sensitive as $key => $label ) {
					if ( isset( $changed_keys[ $key ] ) ) {
						continue;
					}
					$new     = self::canonical_setting_value( $key, $new_value );
					$default = self::canonical_setting_value( $key, array() );
					if ( $new !== $default ) {
						$changes[]      = array(
							'label' => $label . ' ' . __( '(pre-existing value, now armed)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
							'old'   => self::alert_display_value( $key, self::canonical_setting_value( $key, $old_value ) ),
							'new'   => self::alert_display_value( $key, $new ),
						);
						$full_changes[] = 'trongrid_api_key' === $key
							? array( $key . ':armed', hash( 'sha256', self::canonical_setting_value( $key, $old_value ) ), hash( 'sha256', $new ) )
							: array( $key . ':armed', self::canonical_setting_value( $key, $old_value ), $new );
					}
				}
			}
		}
		if ( array() === $changes ) {
			return;
		}
		// Deduplicate only an immediately repeated identical change
		// (duplicate hook invocation). A flip-flop A->B->A->B is three
		// real changes and alerts three times; the hash is recorded
		// only after a successful send, so a failed mail can retry.
		$hash = hash( 'sha256', (string) wp_json_encode( array( $mode, $full_changes ) ) );
		if ( $hash === self::$last_alert_hash ) {
			return;
		}

		$actor      = __( 'unknown (no logged-in user: WP-CLI, cron or other code)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		$actor_known = false;
		if ( function_exists( 'wp_get_current_user' ) ) {
			$user = wp_get_current_user();
			if ( $user && isset( $user->ID ) && (int) $user->ID > 0 ) {
				$actor_known = true;
				$roles       = isset( $user->roles ) && is_array( $user->roles ) ? implode( ', ', $user->roles ) : '';
				$actor       = sprintf(
					'%s (ID %d, %s%s)',
					isset( $user->user_login ) ? $user->user_login : '',
					(int) $user->ID,
					isset( $user->user_email ) ? $user->user_email : '',
					'' !== $roles ? ', ' . $roles : ''
				);
			}
		}
		$ip = '';
		if ( isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ) {
			$candidate = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
			if ( false !== filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
				$ip = $candidate;
			}
		}
		$lines   = array();
		$lines[] = $created
			? __( 'Zorvanx Payment Gateway for USDT was configured for the first time. If you did not do this, your site may be compromised.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
			: ( $deleted
				? __( 'Zorvanx Payment Gateway for USDT settings were just DELETED: the gateway is disabled and its wallet addresses are gone. If you did not do this, your site may be compromised.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
				: __( 'Zorvanx Payment Gateway for USDT settings were just changed. If you did not make this change, your site may be compromised: check WooCommerce > Settings > Payments > Zorvanx Payment Gateway for USDT immediately and review recent admin activity.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		$lines[] = '';
		foreach ( $changes as $change ) {
			$lines[] = $change['label'] . ':';
			$lines[] = '  ' . sprintf(
				/* translators: %s: old value */
				__( 'Old: %s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$change['old']
			);
			$lines[] = '  ' . sprintf(
				/* translators: %s: new value */
				__( 'New: %s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$change['new']
			);
		}
		$lines[] = '';
		$lines[] = sprintf(
			/* translators: %s: actor description */
			__( 'Changed by: %s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			$actor
		);
		if ( '' !== $ip ) {
			$lines[] = $actor_known
				? sprintf(
					/* translators: %s: IP address */
					__( 'IP address: %s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$ip
				)
				: sprintf(
					/* translators: %s: IP address */
					__( 'Request IP address: %s (no logged-in user: this may be the cron/proxy/auto-expire request that triggered the change, not necessarily the actor)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$ip
				);
		}
		$lines[] = sprintf(
			/* translators: %s: date/time */
			__( 'Time: %s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' )
		);
		if ( self::addresses_constant_defined() ) {
			$lines[] = __( 'Note: USDTPAY_ADDRESSES is defined in wp-config.php, so database address values do not affect checkout; the effective addresses come from the constant.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		$lines[] = __( 'Pending orders keep the address that was shown when they were placed; customers with a changed address are told not to pay until the store confirms. Review pending USDT orders after any unexpected change.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );

		$recipient = get_option( 'admin_email' );
		$sent      = false;
		if ( is_string( $recipient ) && '' !== $recipient && function_exists( 'wp_mail' ) ) {
			if ( $created ) {
				$subject = sprintf(
					/* translators: %s: site name */
					__( '[%s] Zorvanx Payment Gateway for USDT configured for the first time', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					get_bloginfo( 'name' )
				);
			} elseif ( $deleted ) {
				$subject = sprintf(
					/* translators: %s: site name */
					__( '[%s] Zorvanx Payment Gateway for USDT settings DELETED', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					get_bloginfo( 'name' )
				);
			} else {
				$subject = sprintf(
					/* translators: %s: site name */
					__( '[%s] Zorvanx Payment Gateway for USDT settings changed', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					get_bloginfo( 'name' )
				);
			}
			$sent = wp_mail( $recipient, $subject, implode( "\n", $lines ) );
		}
		if ( $sent ) {
			self::$last_alert_hash = $hash;
			if ( function_exists( 'delete_option' ) ) {
				delete_option( 'usdtpay_settings_mail_failed' );
			}
			if ( function_exists( 'delete_transient' ) ) {
				delete_transient( 'usdtpay_settings_mail_failed' );
			}
		} else {
			// Persistent, not a 1-day transient: the global admin notice
			// stays until a later alert is actually delivered.
			if ( function_exists( 'update_option' ) ) {
				update_option( 'usdtpay_settings_mail_failed', (string) time(), false );
			}
			if ( function_exists( 'set_transient' ) ) {
				set_transient( 'usdtpay_settings_mail_failed', '1', defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400 );
			}
		}
	}

	/**
	 * Render instructions and the TXID submission form.
	 *
	 * Payable states are only awaiting payment and underpaid (with the
	 * exact remainder as the amount to send, QR and copy included).
	 * Every other state — substituted/expired/incoherent snapshot, test
	 * order, confirming, wrong network, overpaid, review — hides the
	 * address, the send imperative, QR/deep link and every copy button
	 * (contract included) and shows state guidance instead; the TXID
	 * form stays for a payment already sent.
	 *
	 * @param WC_Order $order Order.
	 */
	private function render_payment_box( $order ) {
		if ( $this->order_already_paid( $order ) ) {
			echo '<p>' . esc_html__( 'Your USDT payment has been verified on-chain. Thank you!', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</p>';
			if ( ! $order->is_paid() ) {
				echo '<p>' . esc_html__( 'Your order is awaiting review by the store. Please do not pay again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</p>';
			}
			return;
		}
		if ( ! in_array( $order->get_status(), array( 'pending', 'on-hold' ), true ) ) {
			return;
		}
		// One shared payable-state decision with the email: gateway
		// disabled / unknown status / mismatch / expired / incoherent /
		// classified / underpaid-without-accepted-remainder are STOP
		// here exactly as there, with no address/QR/send imperative.
		$state      = $this->payment_state( $order );
		$network    = $state['network'];
		$amount     = $state['amount'];
		$address    = $state['address'];
		$expires    = $state['expires'];
		$submitted  = $state['submitted'];
		$usdt_status = $state['usdt_status'];
		$is_test    = $state['is_test'];
		$remainder  = $state['remainder'];
		$do_not_pay = $state['do_not_pay'];
		$pay_amount = $state['pay_amount'];
		$suffix     = (string) $order->get_meta( '_usdtpay_amount_suffix' );
		if ( '' === $network || '' === $amount || '' === $address ) {
			return;
		}
		// Payable network/address: snapshot normally, remainder
		// payment network when precision requires it (see
		// payment_state). Label/contract/URI/fee/warnings and the
		// copied address all follow where the money must go.
		$pay_network = isset( $state['pay_network'] ) && '' !== $state['pay_network'] ? $state['pay_network'] : $network;
		$pay_address = isset( $state['pay_address'] ) && '' !== $state['pay_address'] ? $state['pay_address'] : $address;
		$display_address = isset( $state['display_address'] ) && '' !== $state['display_address'] ? $state['display_address'] : $pay_address;
		$config   = USDTPay_Networks::get( $pay_network );
		$contract = null !== $config && isset( $config['contract'] ) ? (string) $config['contract'] : '';
		$issuer   = self::network_issuer( $pay_network );
		$blocked_status = 'blocked' === $state['reason'];
		// Only the sealed random TON comment: never invent a generic
		// one the verifier does not expect (coherence requires the
		// sealed comment before TON instructions are payable).
		$reference  = trim( (string) $order->get_meta( '_usdtpay_ton_comment' ) );
		$uri = $do_not_pay ? '' : self::payment_uri( $pay_network, $pay_address, $pay_amount, 'ton' === $pay_network && 'ton' === $network ? $reference : '' );
		if ( 'trc20' === $pay_network && 'no' === $this->get_option( 'trust_wallet_link', 'yes' ) ) {
			$uri = ''; // Copy-only TRON: no Trust Wallet link/QR shown.
		}
		$fee = $do_not_pay ? null : $this->estimate_fee( $pay_network );
		$txid_input_id = function_exists( 'wp_unique_id' ) ? wp_unique_id( 'usdtpay_txid_' ) : 'usdtpay_txid_' . (int) $order->get_id();
		wp_enqueue_script( 'usdtpay-qr', plugins_url( 'assets/js/qrcode-generator.js', USDTPAY_PLUGIN_FILE ), array(), USDTPAY_VERSION, true );
		wp_enqueue_script( 'usdtpay-paybox', plugins_url( 'assets/js/paybox.js', USDTPAY_PLUGIN_FILE ), array( 'usdtpay-qr' ), USDTPAY_VERSION, true );
		$box_deadline = isset( $state['pay_deadline'] ) ? (int) $state['pay_deadline'] : $expires;
		?>
		<section class="usdtpay-box"<?php if ( ! $do_not_pay && $box_deadline > time() ) : ?> data-usdtpay-seconds-left="<?php echo esc_attr( max( 0, $box_deadline - time() ) ); ?>" data-usdtpay-countdown-text="<?php /* translators: %s: remaining time to pay, formatted as a countdown */ esc_attr_e( 'Time left to pay: %s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>" data-usdtpay-expired-text="<?php esc_attr_e( 'The payment window for this order has ended. Do not pay now: reload this page and contact the store before sending anything.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>"<?php endif; ?>>
			<h2><?php esc_html_e( 'Pay with USDT', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></h2>
			<?php if ( $is_test ) : ?>
				<p role="alert"><strong><?php esc_html_e( 'TEST ORDER: do NOT send real USDT for this order. Test orders are completed with a test token generated by the store admin; if you already sent an exact real payment, contact the store, as it may be credited as a real payment after review.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></strong></p>
			<?php elseif ( $do_not_pay ) : ?>
				<p role="alert"><strong>
					<?php
					if ( $blocked_status || 'underpaid_review' === $state['reason'] || 'awaiting_txid' === $state['reason'] ) {
						echo esc_html( $this->status_guidance_text( $order, $usdt_status ) );
					} elseif ( 'disabled' === $state['reason'] ) {
						esc_html_e( 'STOP: do NOT pay yet. USDT payment is currently unavailable at this store. Contact the store before sending anything; if you already paid, submit your transaction ID below.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
					} elseif ( 'mismatch' === $state['reason'] ) {
						esc_html_e( 'STOP: do NOT pay yet. The store wallet address for this network changed (or was removed) after this order was placed, so the address on this order may no longer belong to the store. The amount and address are withheld until the store confirms them. Contact the store and wait for them to confirm the current address and amount before sending anything. Sending USDT to the old address could lose your funds.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
					} elseif ( 'expired' === $state['reason'] ) {
						esc_html_e( 'STOP: do NOT pay yet. The payment window for this order has expired. Contact the store before sending anything; a late payment may not be credited automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
					} else {
						esc_html_e( 'STOP: do NOT pay yet. The payment instructions for this order could not be verified against the current order. Contact the store before sending anything.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
					}
					?>
				</strong></p>
			<?php endif; ?>
			<?php if ( ! $do_not_pay ) : ?>
				<?php if ( null !== $remainder ) : ?>
					<p>
						<?php
						printf(
							/* translators: 1: received amount, 2: expected amount, 3: remaining amount, 4: network label */
							esc_html__( 'We received %1$s of %2$s USDT and the store confirmed the remainder. Send exactly the remaining %3$s USDT on %4$s to this wallet address; the order is confirmed by the store after review, not automatically:', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
							'<strong>' . esc_html( $remainder['received'] ) . '</strong>',
							'<strong>' . esc_html( $amount ) . '</strong>',
							'<strong>' . esc_html( $remainder['remaining'] ) . '</strong>',
							'<strong>' . esc_html( self::network_label( $pay_network ) ) . '</strong>'
						);
						?>
					</p>
				<?php else : ?>
					<p>
						<?php
						printf(
							/* translators: 1: amount, 2: network label */
							esc_html__( 'Send exactly %1$s USDT on %2$s to this wallet address:', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
							'<strong>' . esc_html( $amount ) . '</strong>',
							'<strong>' . esc_html( self::network_label( $network ) ) . '</strong>'
						);
						?>
					</p>
					<?php if ( '' !== $suffix ) : ?>
						<p>
							<?php
							printf(
								/* translators: %s: unique suffix amount */
								esc_html__( 'This amount includes a unique fraction (%s USDT) that identifies this order. Send the full amount exactly as shown, with all decimal places, and do not round it to the order total or the payment cannot be matched automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
								esc_html( $suffix )
							);
							?>
						</p>
					<?php endif; ?>
				<?php endif; ?>
				<?php if ( '' !== $issuer ) : ?>
					<p>
						<?php
						printf(
							/* translators: %s: issuer status */
							esc_html__( 'Token issuer: %s. Make sure your wallet is sending this exact token on this network.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
							'<strong>' . esc_html( $issuer ) . '</strong>'
						);
						?>
					</p>
				<?php endif; ?>
				<?php if ( '' !== $contract ) : ?>
					<p>
						<?php esc_html_e( 'Token contract:', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>
						<code dir="ltr" style="word-break:break-all"><?php echo esc_html( $contract ); ?></code>
						<button type="button" class="button usdtpay-copy" data-copy="<?php echo esc_attr( $contract ); ?>" data-copied="<?php esc_attr_e( 'Contract copied', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>" data-copy-failed="<?php esc_attr_e( 'Copy failed — copy it manually', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>"><?php esc_html_e( 'Copy contract', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></button>
					</p>
				<?php endif; ?>
				<?php if ( '' !== $uri ) : ?>
					<div class="usdtpay-qr" role="img" data-payload="<?php echo esc_attr( $uri ); ?>" data-qr-failed="<?php esc_attr_e( 'QR code unavailable. Copy the address and amount below instead.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: 1: amount, 2: network label */ __( 'QR code to pay %1$s USDT on %2$s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), $pay_amount, self::network_label( $pay_network ) ) ); ?>"><?php esc_html_e( 'QR code loading. If it does not appear, copy the address and amount below and send manually.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></div>
					<p><small><?php echo esc_html( 'trc20' === $pay_network ? __( 'Scan with Trust Wallet on another device. The QR/link goes to link.trustwallet.com with the store address, exact amount and token contract; opening or scanning it exposes your IP address and browser user-agent to Trust Wallet.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) : __( 'Scan with your wallet app on another device.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ); ?></small></p>
				<?php else : ?>
					<p><strong><?php esc_html_e( 'No QR code or wallet link is available for this network/address form. Copy the address and amount below and send manually, checking the network and token contract carefully.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></strong></p>
				<?php endif; ?>
				<p><code dir="ltr" style="word-break:break-all"><?php echo esc_html( $display_address ); ?></code></p>
				<p>
					<button type="button" class="button usdtpay-copy" data-copy="<?php echo esc_attr( $display_address ); ?>" data-copied="<?php esc_attr_e( 'Address copied', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>" data-copy-failed="<?php esc_attr_e( 'Copy failed — copy it manually', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>"><?php esc_html_e( 'Copy address', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></button>
					<button type="button" class="button usdtpay-copy" data-copy="<?php echo esc_attr( $pay_amount ); ?>" data-copied="<?php esc_attr_e( 'Amount copied', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>" data-copy-failed="<?php esc_attr_e( 'Copy failed — copy it manually', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>"><?php esc_html_e( 'Copy amount', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></button>
					<?php if ( '' !== $uri ) : ?>
						<a class="button alt" href="<?php echo esc_url( $uri, array( 'https', 'ethereum', 'solana', 'ton' ) ); ?>"<?php if ( 0 === strpos( $uri, 'https://' ) ) : ?> target="_blank" rel="noopener noreferrer"<?php endif; ?>><?php echo esc_html( 'trc20' === $pay_network ? __( 'Open in Trust Wallet', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) : __( 'Open in wallet app', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ); ?></a>
					<?php endif; ?>
				</p>
				<?php if ( '' !== $uri ) : ?>
					<p><small><?php esc_html_e( 'If your wallet does not open or does not fill in the details, copy the address and amount above and send manually. Before confirming in your wallet, check that the network, token and exact amount match this page; then come back here and paste the transaction ID below. Pay from your own wallet, not directly from an exchange, which may deduct its fee from the amount sent.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></small></p>
				<?php endif; ?>
				<?php if ( 'ton' === $pay_network ) : ?>
					<p>
						<?php if ( 'ton' === $network && '' !== $reference ) : ?>
							<?php
							printf(
								/* translators: %s: payment comment */
								esc_html__( 'TON: the address above is the store wallet (owner) address; do not substitute a USDT jetton wallet address. Send USDT as a jetton transfer, not native TON, to the owner address. Include this comment so the store can match your payment: %s. If your wallet includes the comment, it becomes public on-chain and linkable to this payment.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
								'<strong>' . esc_html( $reference ) . '</strong>'
							);
							?>
							<button type="button" class="button usdtpay-copy" data-copy="<?php echo esc_attr( $reference ); ?>" data-copied="<?php esc_attr_e( 'Comment copied', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>" data-copy-failed="<?php esc_attr_e( 'Copy failed — copy it manually', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>"><?php esc_html_e( 'Copy comment', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></button>
						<?php else : ?>
							<?php esc_html_e( 'TON: the address above is the store wallet (owner) address; do not substitute a USDT jetton wallet address. Send USDT as a jetton transfer, not native TON, to the owner address, for exactly the amount shown.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>
						<?php endif; ?>
					</p>
				<?php endif; ?>
				<?php if ( 'solana' === $pay_network ) : ?>
					<p><strong><?php esc_html_e( 'Solana: the address above is the store wallet (owner) address, and the QR/wallet link already targets its USDT token account. If you send manually, send to the owner address exactly as shown; do not substitute a USDT token account / associated token account (ATA) address, or the payment may not be credited automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></strong></p>
				<?php endif; ?>
				<?php if ( 'trc20' === $pay_network ) : ?>
					<p><strong><?php esc_html_e( 'TRON fee warning: a USDT (TRC-20) transfer also needs energy/bandwidth. If your wallet has no energy, the network fee is burned in TRX, so keep extra TRX in your wallet or the transfer may fail. The fee is paid in TRX on top of the USDT amount; it is not deducted from the amount above, so still send the full exact USDT amount.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></strong></p>
				<?php endif; ?>
				<p>
					<?php
					if ( null !== $fee ) {
						if ( ! empty( $fee['stale'] ) ) {
							printf(
								/* translators: 1: fee amount, 2: native coin symbol */
								esc_html__( 'Recent estimated network fee (may have changed since): about %1$s %2$s for a typical USDT transfer (65,000 gas), paid by you in that coin on top of the USDT amount. It varies with network congestion.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
								esc_html( $fee['amount'] ),
								esc_html( $fee['symbol'] )
							);
						} else {
							printf(
								/* translators: 1: fee amount, 2: native coin symbol */
								esc_html__( 'Estimated network fee right now: about %1$s %2$s for a typical USDT transfer (65,000 gas), paid by you in that coin on top of the USDT amount. It varies with network congestion.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
								esc_html( $fee['amount'] ),
								esc_html( $fee['symbol'] )
							);
						}
						if ( in_array( $pay_network, array( 'base', 'arbitrum' ), true ) && empty( $fee['l1_included'] ) ) {
							echo ' ' . esc_html__( 'On this network there is also a small L1 data fee on top of that estimate.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
						}
					} elseif ( 'trc20' !== $pay_network ) {
						esc_html_e( 'You also pay the network fee of your transfer, in that network coin, on top of the USDT amount; it varies with congestion.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
					}
					?>
				</p>
				<p><strong><?php esc_html_e( 'Warning: send only on the network shown above, and only the token contract shown above. USDT sent on any other network, or a different token, may not be credited and may be unrecoverable; contact the store immediately if that happens.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></strong></p>
				<?php $pay_deadline = $box_deadline; ?>
				<?php if ( $pay_deadline > time() ) : ?>
					<p>
						<?php
						if ( null !== $remainder ) {
							printf(
								/* translators: %s: remainder deadline date/time with timezone */
								esc_html__( 'Please send the remainder before %s and submit the new transaction ID below. After that time do not send it: contact the store instead, as a late remainder may not be credited. The order is confirmed by the store after review, not automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
								esc_html( self::expiry_text( $pay_deadline ) )
							);
						} else {
							printf(
								/* translators: %s: expiry date/time with timezone */
								esc_html__( 'Please pay before %s, or the order will be cancelled.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
								esc_html( self::expiry_text( $pay_deadline ) )
							);
						}
						?>
					</p>
					<p class="usdtpay-countdown"></p>
				<?php endif; ?>
			<?php endif; ?>
			<?php
			// Extra instructions/contact also in STOP states, with
			// amount/address/contract placeholders withheld there.
			$extra = $this->instructions_text();
			if ( '' !== $extra ) {
				if ( $do_not_pay ) {
					$extra = $this->scrub_stop_extra( $extra, $order );
				}
				echo wp_kses_post( wpautop( $this->fill_placeholders( $extra, $order, false, $pay_amount, $do_not_pay, $pay_network, $display_address ) ) );
			}
			?>

			<p><small><?php esc_html_e( 'We verify your transaction ID by querying the public endpoints of this network (and, for wrong-network detection, the other networks this store has configured); for TON the store wallet address is sent to Toncenter instead of the TXID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></small></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="usdtpay_submit_txid">
				<input type="hidden" name="order_id" value="<?php echo esc_attr( $order->get_id() ); ?>">
				<input type="hidden" name="order_key" value="<?php echo esc_attr( $order->get_order_key() ); ?>">
				<?php wp_nonce_field( 'usdtpay_submit_txid_' . $order->get_id() ); ?>
				<p>
					<?php
					$txid_help_id = $txid_input_id . '_help';
					if ( 'solana' === $pay_network ) {
						$txid_placeholder = __( 'Transaction signature', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
						$txid_help        = __( 'Paste the Solana transaction signature exactly as your wallet shows it; letter case matters.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
					} elseif ( 'trc20' === $pay_network ) {
						$txid_placeholder = __( '64 hexadecimal characters, no 0x', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
						$txid_help        = __( 'Paste the TRON transaction ID: 64 hexadecimal characters, without any 0x prefix.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
					} elseif ( 'ton' === $pay_network ) {
						$txid_placeholder = __( 'Transaction hash', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
						$txid_help        = __( 'Paste the TON transaction hash exactly as your wallet shows it; letter case matters.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
					} else {
						$txid_placeholder = '0xa1b2…';
						$txid_help        = __( 'Paste the transaction hash, starting with 0x.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
					}
					?>
					<label for="<?php echo esc_attr( $txid_input_id ); ?>"><?php esc_html_e( 'Transaction ID (TXID / hash) after paying', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></label><br>
					<input type="text" id="<?php echo esc_attr( $txid_input_id ); ?>" name="usdtpay_txid" required autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" dir="ltr" aria-describedby="<?php echo esc_attr( $txid_help_id ); ?>" style="width:100%" placeholder="<?php echo esc_attr( $txid_placeholder ); ?>">
					<small id="<?php echo esc_attr( $txid_help_id ); ?>"><?php echo esc_html( $txid_help ); ?></small>
				</p>
				<p><button type="submit" class="button alt"><?php esc_html_e( 'Verify my payment', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></button></p>
			</form>
		</section>
		<?php
	}
}

