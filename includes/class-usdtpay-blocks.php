<?php
/**
 * Checkout Blocks integration for Zorvanx Payment Gateway for USDT.
 *
 * Requires WooCommerce 8.2 or later (the declared plugin minimum);
 * below that is_active() hides the method and the gateway settings
 * screen explains why. Existing orders keep their payment box/email.
 *
 * @package Zorvanx_Payment_Gateway_for_USDT
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Registers the gateway with the WooCommerce Checkout block.
 */
class USDTPay_Blocks extends AbstractPaymentMethodType {

	/**
	 * Payment method name (must match gateway id).
	 *
	 * @var string
	 */
	protected $name = 'usdtpay';

	/**
	 * Gateway settings.
	 *
	 * @var array
	 */
	protected $settings = array();

	/**
	 * Load settings.
	 */
	public function initialize() {
		$settings       = get_option( 'woocommerce_usdtpay_settings', array() );
		$this->settings = is_array( $settings ) ? $settings : array();
	}

	/**
	 * Whether the method is active in Blocks checkout.
	 *
	 * @return bool
	 */
	public function is_active() {
		if ( defined( 'WC_VERSION' ) && version_compare( (string) WC_VERSION, '8.2', '<' ) ) {
			return false; // Declared minimum WooCommerce 8.2.
		}
		if ( empty( $this->settings['enabled'] ) || 'yes' !== $this->settings['enabled'] ) {
			return false;
		}
		if ( 'USD' !== get_woocommerce_currency() ) {
			return false;
		}
		// Same fail-closed gate as the classic gateway: an invalid
		// stored price adjustment hides the method here too, instead of
		// offering a checkout that only fails when submitted.
		if ( null === $this->adjustment_config() ) {
			return false;
		}
		if ( $this->test_mode_active()
			&& ! ( class_exists( 'USDTPay_Gateway' ) && USDTPay_Gateway::current_user_can_test_checkout() )
			&& ! ( function_exists( 'get_query_var' ) && absint( get_query_var( 'order-pay' ) ) > 0 ) ) {
			// Test mode is staff-only (same gate as classic): do not
			// offer a method a real customer can only fail with.
			// Order-pay stays reachable for snapshot resume.
			return false;
		}
		return array() !== $this->networks();
	}

	/**
	 * Validated price adjustment from settings, or null when invalid.
	 * Delegates to the gateway's shared validator when it is loaded so
	 * both checkouts agree exactly; the fallback mirrors its rules
	 * (plain decimal, dot/comma, <=6dp, percent (-100,1000], fixed
	 * [-1000000,1000000], value validated even for type "none").
	 *
	 * @return array{type:string,value:mixed}|null
	 */
	private function adjustment_config() {
		if ( class_exists( 'USDTPay_Gateway' ) && method_exists( 'USDTPay_Gateway', 'adjustment_config_from_settings' ) ) {
			return USDTPay_Gateway::adjustment_config_from_settings( $this->settings );
		}
		$type = isset( $this->settings['adjustment_type'] ) && is_string( $this->settings['adjustment_type'] )
			? $this->settings['adjustment_type']
			: 'none';
		if ( ! in_array( $type, array( 'none', 'percent', 'fixed' ), true ) ) {
			return null;
		}
		$raw = isset( $this->settings['adjustment_value'] ) ? $this->settings['adjustment_value'] : '0';
		if ( ! is_string( $raw ) && ! is_numeric( $raw ) ) {
			return null;
		}
		$text = trim( (string) $raw );
		if ( 1 !== preg_match( '/^[+-]?(\d*)(?:[.,](\d+))?$/', $text, $m )
			|| ( '' === $m[1] && ( ! isset( $m[2] ) || '' === $m[2] ) )
			|| ( isset( $m[2] ) && strlen( $m[2] ) > 6 ) ) {
			return null;
		}
		$value = (float) str_replace( ',', '.', $text );
		if ( 'percent' === $type && ( $value <= -100 || $value > 1000 ) ) {
			return null;
		}
		if ( 'percent' !== $type && ( $value < -1000000 || $value > 1000000 ) ) {
			return null;
		}
		return array(
			'type'  => $type,
			'value' => 'none' === $type ? null : $text,
		);
	}

	/**
	 * Adjustment notice text, shared wording with classic checkout.
	 *
	 * @return string
	 */
	private function adjustment_notice() {
		$adjustment = $this->adjustment_config();
		if ( null === $adjustment || 'none' === $adjustment['type'] ) {
			return '';
		}
		if ( class_exists( 'USDTPay_Gateway' ) && method_exists( 'USDTPay_Gateway', 'adjustment_notice_text' ) ) {
			return USDTPay_Gateway::adjustment_notice_text( $adjustment );
		}
		$value = str_replace( ',', '.', trim( (string) $adjustment['value'] ) );
		return 'percent' === $adjustment['type']
			? sprintf(
				/* translators: %s: percent value */
				__( 'A crypto price adjustment of %s%% applies to the USDT amount. The exact amount is shown after placing the order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$value
			)
			: sprintf(
				/* translators: %s: fixed USDT value */
				__( 'A crypto price adjustment of %s USDT applies to the amount. The exact amount is shown after placing the order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$value
			);
	}

	/**
	 * Configured networks with valid addresses.
	 *
	 * This must resolve exactly like USDTPay_Gateway::configured_networks():
	 * when the USDTPAY_ADDRESSES constant is defined it is a total
	 * override and the saved settings are never consulted, so Blocks can
	 * neither hide a constant-only setup nor offer a network the constant
	 * removed (which process_payment() would then not honour). A defined
	 * but non-array constant fails closed with no networks at all, exactly
	 * like the gateway: it must never fall back to the database addresses,
	 * which would offer a checkout the gateway then refuses (or, worse,
	 * charge to a shadow copy the constant was meant to replace).
	 *
	 * @return array<string,string>
	 */
	private function networks() {
		// Single source of truth with the classic gateway, including
		// the USDTPAY_ADDRESSES total override and its cached Solana/
		// TON owner verdict (definitive token account disables the
		// network in Blocks exactly as in classic checkout).
		if ( class_exists( 'USDTPay_Gateway' ) && method_exists( 'USDTPay_Gateway', 'networks_from_settings' ) ) {
			return USDTPay_Gateway::networks_from_settings( $this->settings, true ); // Blocks is new checkout only.
		}
		// Without the gateway class there is no owner verdict
		// (cache-only or otherwise), so Solana/TON fail closed here
		// instead of being offered on format alone. In the real
		// plugin flow the gateway is loaded before Blocks registers,
		// so this only covers a broken/partial load.
		$networks = array();
		if ( defined( 'USDTPAY_ADDRESSES' ) ) {
			if ( ! is_array( USDTPAY_ADDRESSES ) ) {
				return array();
			}
			foreach ( USDTPAY_ADDRESSES as $network_id => $address ) {
				if ( in_array( $network_id, array( 'solana', 'ton' ), true ) ) {
					continue;
				}
				if ( is_string( $network_id ) && is_string( $address ) && USDTPay_Networks::is_valid_address( $network_id, trim( $address ) ) ) {
					$networks[ $network_id ] = trim( $address );
				}
			}
			return $networks;
		}
		foreach ( array_keys( USDTPay_Networks::all() ) as $network_id ) {
			if ( in_array( $network_id, array( 'solana', 'ton' ), true ) ) {
				continue; // No owner verdict without the gateway.
			}
			$raw     = isset( $this->settings[ $network_id . '_address' ] ) ? $this->settings[ $network_id . '_address' ] : '';
			$address = is_string( $raw ) ? trim( $raw ) : '';
			if ( USDTPay_Networks::is_valid_address( $network_id, $address ) ) {
				$networks[ $network_id ] = $address;
			}
		}
		return $networks;
	}

	/**
	 * Short plain-text description for the block-editor registration
	 * (one or two sentences), separate from the long checkout
	 * description with per-network terms. The Blocks script should
	 * register this instead of plainText(description).
	 *
	 * @return string
	 */
	private function short_description() {
		return __( 'Accept USDT paid directly to your own wallet on the configured networks. The customer sees the exact amount and address after placing the order and submits a transaction ID for on-chain verification.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
	}

	/**
	 * Checkout title, with the same default as the gateway form field.
	 *
	 * @return string
	 */
	private function title() {
		$title = isset( $this->settings['title'] ) && is_string( $this->settings['title'] ) ? trim( $this->settings['title'] ) : '';
		if ( '' === $title ) {
			$title = __( 'Pay with USDT (direct to our wallet)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		return $title;
	}

	/**
	 * Checkout description, with the same default as the gateway form field.
	 *
	 * A description the merchant explicitly cleared stays empty; only a
	 * missing or non-string value falls back to the default. The result is
	 * sanitized exactly like the classic checkout renders it
	 * (wp_kses_post + wpautop + wptexturize) because blocks.js inserts it
	 * as HTML; it is merchant-authored settings text, never customer input.
	 *
	 * @return string
	 */
	private function test_mode_active() {
		if ( function_exists( 'usdtpay_test_mode_active' ) ) {
			try {
				return (bool) usdtpay_test_mode_active();
			} catch ( Throwable $e ) {
				return false;
			}
		}
		return class_exists( 'USDTPay_Gateway' )
			? USDTPay_Gateway::test_stamp_valid( is_array( $this->settings ) ? $this->settings : array() )
			: false;
	}

	private function description() {
		if ( ! isset( $this->settings['description'] ) || ! is_string( $this->settings['description'] ) ) {
			$description = ( class_exists( 'USDTPay_Gateway' ) && method_exists( 'USDTPay_Gateway', 'default_description' ) )
				? USDTPay_Gateway::default_description()
				: __( 'Pay in USDT directly to our wallet, then submit your transaction ID so we can verify it on-chain. After placing the order you will see the exact amount to send: it includes a unique fraction of a cent that identifies your order, so send it exactly as shown and do not round it. No account or card needed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		} else {
			$description = $this->settings['description'];
		}
		$html = '' === trim( $description )
			? ''
			: wp_kses_post( wpautop( wptexturize( $description ) ) );
		// Terms the classic checkout shows before the order exists must
		// be visible here too: the price adjustment, and per network the
		// issuer status, token contract and owner-address warnings. The
		// Blocks script renders this description as HTML, so appending
		// server-escaped paragraphs needs no JS change; the same data is
		// the single via for these terms (no structured duplicate).
		if ( $this->test_mode_active() ) {
			$html .= '<p><strong>' . esc_html__( 'TEST MODE: this is a test order. Do NOT send real USDT; it will not be fulfilled as a real paid order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</strong></p>';
		}
		$notice = $this->adjustment_notice();
		if ( '' !== $notice ) {
			$html .= '<p>' . esc_html( $notice ) . '</p>';
		}
		$expiry_raw   = isset( $this->settings['expiry_hours'] ) ? $this->settings['expiry_hours'] : '24';
		$expiry_hours = is_numeric( $expiry_raw ) ? max( 1, min( 720, (int) $expiry_raw ) ) : 24;
		$html .= '<p>' . esc_html( sprintf(
			/* translators: %d: payment window in hours */
			__( 'After placing the order you will see the exact USDT amount, the wallet address and a QR/wallet link. You will have %d hour(s) to pay on the network you choose here; the network cannot be changed after the order is created, so choose the network where your USDT is. You also need that network coin for the transfer fee, on top of the USDT amount. Pay from your own wallet, not directly from an exchange (an exchange may deduct its fee from the amount sent). After paying, paste the transaction ID on the order page; verification then takes as long as that network needs to confirm.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			$expiry_hours
		) ) . '</p>';
		$html .= '<p><small>' . esc_html__( 'We verify your transaction ID by querying the public endpoints of this network (and, for wrong-network detection, the other networks this store has configured); for TON the store wallet address is sent to Toncenter instead of the TXID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</small></p>';
		foreach ( $this->network_details() as $detail ) {
			$html .= '<p><strong>' . esc_html( $detail['label'] ) . '</strong>';
			if ( '' !== $detail['issuer'] ) {
				$html .= ' — ' . esc_html( $detail['issuer'] );
			}
			if ( '' !== $detail['native'] ) {
				$html .= ' · ' . esc_html( sprintf(
					/* translators: %s: native coin symbol for the network fee */
					__( 'network fee in %s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$detail['native']
				) );
			}
			if ( '' !== $detail['contract'] ) {
				$html .= '<br><small>' . esc_html__( 'Token contract:', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
					. ' <code dir="ltr" style="word-break:break-all">' . esc_html( $detail['contract'] ) . '</code></small>';
			}
			if ( '' !== $detail['warning'] ) {
				$html .= '<br><small>' . esc_html( $detail['warning'] ) . '</small>';
			}
			$html .= '</p>';
		}
		return $html;
	}

	/**
	 * Per-network terms shown before ordering: label, issuer, contract
	 * and the owner-address warning where one applies. No wallet
	 * addresses are exposed.
	 *
	 * @return array<string,array{label:string,issuer:string,contract:string,warning:string,native:string}>
	 */
	private function network_details() {
		$details = array();
		foreach ( array_keys( $this->networks() ) as $network_id ) {
			$config  = USDTPay_Networks::get( $network_id );
			$warning = '';
			if ( 'solana' === $network_id ) {
				$warning = __( 'Solana: the address shown after placing the order is the store wallet (owner) address. Send to that address exactly as shown; do not substitute a USDT token account / associated token account (ATA) address.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
			} elseif ( 'ton' === $network_id ) {
				$warning = __( 'TON: the address shown after placing the order is the store wallet (owner) address. Send USDT as a jetton transfer to that address exactly as shown; do not substitute a USDT jetton wallet address, and do not send native TON.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
			} elseif ( 'trc20' === $network_id ) {
				$warning = __( 'TRON transfers also need energy/bandwidth: keep some extra TRX in your wallet, as the network fee may be burned in TRX if you have no energy. The fee is not deducted from the USDT amount.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
			}
			$details[ $network_id ] = array(
				'label'    => null !== $config ? $config['label'] : $network_id,
				'issuer'   => null !== $config && isset( $config['issuer'] ) ? (string) $config['issuer'] : '',
				'contract' => null !== $config && isset( $config['contract'] ) ? (string) $config['contract'] : '',
				'warning'  => $warning,
				'native'   => null !== $config && isset( $config['native'] ) ? (string) $config['native'] : '',
			);
		}
		return $details;
	}

	/**
	 * Script handles for the Blocks checkout.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'usdtpay-blocks',
			plugins_url( 'assets/js/blocks.js', USDTPAY_PLUGIN_FILE ),
			array( 'wp-element', 'wp-i18n', 'wp-html-entities', 'wc-blocks-registry', 'wc-settings' ),
			USDTPAY_VERSION,
			true
		);
		// Point at the bundled languages/ directory so translations also
		// load on a manual (non-WordPress.org) install, where WordPress
		// would otherwise only look in the global languages directory.
		wp_set_script_translations(
			'usdtpay-blocks',
			'zorvanx-payment-gateway-for-usdt-and-woocommerce',
			plugin_dir_path( USDTPAY_PLUGIN_FILE ) . 'languages'
		);
		return array( 'usdtpay-blocks' );
	}

	/**
	 * Data exposed to the Blocks checkout script.
	 *
	 * Only the title, descriptions, configured networks and labels are
	 * exposed: no wallet addresses, test mode or other settings reach
	 * the browser.
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		$networks = $this->networks();
		$labels   = array();
		foreach ( array_keys( $networks ) as $network_id ) {
			$config              = USDTPay_Networks::get( $network_id );
			$labels[ $network_id ] = null !== $config ? $config['label'] : $network_id;
		}
		// One via for adjustment/network terms: the HTML description
		// the script renders. The former structured duplicates
		// (network_details/adjustment_notice) had no JS consumer and
		// could diverge, so they are gone; short_description is the
		// editor-registration text.
		$snapshot = $this->order_pay_snapshot_network( $networks );
		$fingerprint_networks = function_exists( 'usdtpay_configured_networks_from_settings' )
			? usdtpay_configured_networks_from_settings( $this->settings ) : $networks;
		return array(
			'config_fingerprint' => class_exists( 'USDTPay_Gateway' )
				? USDTPay_Gateway::checkout_fingerprint( $this->settings, $fingerprint_networks ) : '',
			'title'             => $this->title(),
			'description'       => $this->description(),
			'short_description' => $this->short_description(),
			'networks'          => array_keys( $networks ),
			// Always present: false ONLY when the store deliberately
			// has no configured network, so the script can tell
			// "settings not loaded yet" (key absent / networks empty
			// while this is not false) from "nothing to offer".
			'networks_configured' => array() !== $networks,
			'labels'            => $labels,
			'supports'          => array( 'products' ),
			// Order-pay only, and only to a request authorized for
			// that order (owner/staff/order key, the gateway's own
			// criterion): the network frozen in the order snapshot,
			// so Blocks preselects it instead of a choice inherited
			// from an earlier checkout. '' on a new checkout, when
			// unauthorized, or when there is no snapshot; the script
			// must not fall back to a stored choice in that case
			// when is_order_pay is true.
			'is_order_pay'      => $snapshot['is_order_pay'],
			'snapshot_network'  => $snapshot['network'],
			'snapshot_network_available' => $snapshot['available'],
			// Opaque per-user scope for the script's sessionStorage
			// network choice: on a shared browser, user B must not
			// inherit user A's preselected network. Salted hash
			// only — never the user/customer id itself, which is
			// small and enumerable. '' when no stable identity is
			// available (script falls back to its guest scope).
			'user_scope'        => $this->user_scope(),
		);
	}

	/**
	 * Salted hash identifying the current shopper for client-side
	 * storage scoping: logged-in user id, else the WooCommerce
	 * guest session customer id. wp_hash() is keyed with the site
	 * salt, so the value is not reversible by enumerating ids
	 * (it is still a stable pseudonymous identifier for this
	 * site, which is exactly what storage scoping needs). No
	 * wp_hash() or no identity => '' rather than a bare hash of a
	 * small id.
	 *
	 * @return string
	 */
	private function user_scope() {
		if ( ! function_exists( 'wp_hash' ) ) {
			return '';
		}
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $user_id > 0 ) {
			return wp_hash( 'usdtpay-user-scope|u|' . $user_id );
		}
		if ( function_exists( 'WC' ) ) {
			try {
				$woocommerce = WC();
				$session     = is_object( $woocommerce ) && isset( $woocommerce->session )
					? $woocommerce->session : null;
				$customer_id = is_object( $session ) && method_exists( $session, 'get_customer_id' )
					? (string) $session->get_customer_id() : '';
				if ( '' !== $customer_id ) {
					return wp_hash( 'usdtpay-user-scope|g|' . $customer_id );
				}
			} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- no scope is the fallback.
			}
		}
		return '';
	}

	/**
	 * Snapshot network of the order being paid (order-pay), or an
	 * empty network. Authorization is the gateway's shared
	 * request_can_view_order() (owner, staff with object access, or
	 * valid order key); without it nothing about the order is
	 * revealed, not even that a snapshot exists.
	 *
	 * @param array<string,string> $networks Configured networks.
	 * @return array{is_order_pay:bool,network:string,available:bool}
	 */
	private function order_pay_snapshot_network( $networks ) {
		$result   = array(
			'is_order_pay' => false,
			'network'      => '',
			'available'    => false,
		);
		$order_id = 0;
		if ( function_exists( 'get_query_var' ) ) {
			$order_id = absint( get_query_var( 'order-pay' ) );
		}
		if ( $order_id <= 0 ) {
			return $result;
		}
		$result['is_order_pay'] = true;
		if ( ! function_exists( 'wc_get_order' )
			|| ! class_exists( 'USDTPay_Gateway' )
			|| ! method_exists( 'USDTPay_Gateway', 'request_can_view_order' ) ) {
			return $result;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || 'usdtpay' !== $order->get_payment_method()
			|| ! USDTPay_Gateway::request_can_view_order( $order ) ) {
			return $result;
		}
		$snapshot_network = $order->get_meta( '_usdtpay_network' );
		if ( is_string( $snapshot_network )
			&& 1 === preg_match( '/^[a-z0-9_-]+$/', $snapshot_network )
			&& null !== USDTPay_Networks::get( $snapshot_network ) ) {
			$result['network']   = $snapshot_network;
			$result['available'] = isset( $networks[ $snapshot_network ] );
		}
		return $result;
	}
}
