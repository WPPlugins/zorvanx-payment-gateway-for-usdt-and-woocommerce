<?php
/**
 * Admin tools: reconciliation, CSV export, RPC health, address import,
 * assisted refunds. All actions capability + per-action nonce gated.
 *
 * Capability split: viewing/re-verifying needs edit_shop_orders (+ the
 * per-object edit_shop_order check); accepting a payment manually,
 * exporting, importing addresses and the RPC health check additionally
 * need manage_woocommerce, the same bar as changing wallet addresses.
 *
 * @package Zorvanx_Payment_Gateway_for_USDT
 */

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce > USDT Payments admin page.
 */
class USDTPay_Admin {

	/** Per-request claim-owner cache. */
	private static $claim_owner_cache = array();

	/** Per-request cache: legacy partial identity => order ids listing it. */
	private static $partial_elsewhere_cache = array();

	/** Warnings from the last queue_follow_payments() calls (cap/age). */
	private static $follow_queue_warnings = array();

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_script' ) );
		add_action( 'admin_post_usdtpay_admin_action', array( __CLASS__, 'handle_action' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		// Logged-in only: no nopriv variant is ever registered.
		add_action( 'wp_ajax_usdtpay_refund_link', array( __CLASS__, 'refund_link_ajax' ) );
	}

	/**
	 * Enqueue the admin refund-link script (external file, no inline
	 * JS) only on the screens that render refund/confirm forms: the
	 * reconciliation page and the order edit screens (legacy + HPOS).
	 */
	public static function enqueue_admin_script() {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$screen_id = $screen ? (string) $screen->id : '';
		if ( ! in_array( $screen_id, array( 'woocommerce_page_usdtpay-reconciliation', 'shop_order', 'woocommerce_page_wc-orders' ), true ) ) {
			return;
		}
		wp_enqueue_script(
			'usdtpay-admin-refund-link',
			plugins_url( 'assets/js/admin-refund-link.js', USDTPAY_PLUGIN_FILE ),
			array(),
			USDTPAY_VERSION,
			true
		);
		wp_localize_script(
			'usdtpay-admin-refund-link',
			'usdtpayRefundLink',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'i18n'    => array(
					'badAmount'  => __( 'Enter a positive refund amount no greater than the refundable remainder.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					'badAddress' => __( 'Enter the customer refund address.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					'stale'      => __( 'Refund details changed while the link was being issued, so the stale link was discarded. Request a new link.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					'noLink'     => __( 'The server did not issue a wallet link for these details. No funds were sent.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					'openWallet' => __( 'Open refund in wallet app', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					'reusable'   => __( 'This wallet link does not expire and does not reserve the refundable balance: opening it again can send the same refund twice. Use it once, then record the refund TXID; if you already sent this refund, do not open the link again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					'failed'     => __( 'The server did not issue a wallet link. No funds were sent.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Add submenu under WooCommerce.
	 */
	public static function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'USDT Payments', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			__( 'USDT Payments', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'edit_shop_orders',
			'usdtpay-reconciliation',
			array( __CLASS__, 'render' )
		);
	}

	/* ------------------------------------------------------------------
	 * Small helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Read a scalar string from $_POST (arrays become '').
	 *
	 * @param string $key Field name.
	 * @return string
	 */
	private static function post_string( $key, $max_length = 0 ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in handle_action() before any action; preparatory reads only pick which nonce/capability to verify.
		if ( ! isset( $_POST[ $key ] ) || ! is_string( $_POST[ $key ] ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$value = trim( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) );
		return $max_length > 0 ? substr( $value, 0, $max_length ) : $value;
	}

	/**
	 * Raw (unslashed) POST string length, checked before sanitizing so an
	 * oversized field is rejected instead of silently truncated into a
	 * note, log line or transient.
	 *
	 * @param string $key Field name.
	 * @return int Length, or -1 when absent / not a string.
	 */
	private static function post_length( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in handle_action() before any action; preparatory reads only pick which nonce/capability to verify.
		if ( ! isset( $_POST[ $key ] ) || ! is_string( $_POST[ $key ] ) ) {
			return -1;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		return strlen( wp_unslash( $_POST[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- length only, checked before sanitizing so oversized input is rejected.
	}

	/**
	 * Order meta as a string, tolerating corrupt stored types (arrays or
	 * objects in meta must never reach string contexts).
	 *
	 * @param mixed  $order Order object.
	 * @param string $key   Meta key.
	 * @return string
	 */
	private static function meta_string( $order, $key ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return '';
		}
		$value = $order->get_meta( $key );
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Validate a USDT decimal amount for a network and canonicalize it.
	 *
	 * @param string $amount  Raw amount.
	 * @param string $network Network id (decimals / precision cap).
	 * @return string Canonical amount, or '' when invalid / zero / too long.
	 */
	private static function canonical_amount( $amount, $network ) {
		$amount = trim( (string) $amount );
		$config = USDTPay_Networks::get( $network );
		if ( null === $config || '' === $amount || strlen( $amount ) > 32
			|| 1 !== preg_match( '/^\d+(?:\.\d+)?$/', $amount ) ) {
			return '';
		}
		$units = USDTPay_Validator::amount_to_base_units( $amount, $config['decimals'] );
		if ( null === $units ) {
			return '';
		}
		return function_exists( 'usdtpay_format_base_units' )
			? usdtpay_format_base_units( $units, $config['decimals'] )
			: $amount;
	}

	/**
	 * Compare two USDT decimal amounts exactly (scaled to 18 decimals).
	 *
	 * @param string $a Amount.
	 * @param string $b Amount.
	 * @return int -1|0|1, or 2 when either is unparseable.
	 */
	private static function amount_compare( $a, $b ) {
		$ua = USDTPay_Validator::amount_to_base_units( trim( (string) $a ), 18 );
		$ub = USDTPay_Validator::amount_to_base_units( trim( (string) $b ), 18 );
		// amount_to_base_units() rejects zero; treat a literal zero here.
		if ( null === $ua && 1 === preg_match( '/^0+(?:\.0+)?$/', trim( (string) $a ) ) ) {
			$ua = '0';
		}
		if ( null === $ub && 1 === preg_match( '/^0+(?:\.0+)?$/', trim( (string) $b ) ) ) {
			$ub = '0';
		}
		if ( null === $ua || null === $ub ) {
			return 2;
		}
		return USDTPay_Validator::decimal_compare( $ua, $ub );
	}

	/** Exact decimal addition at 18-decimal scale ('' when unparseable). */
	private static function amount_add( $a, $b ) {
		$ua = USDTPay_Validator::amount_to_base_units( trim( (string) $a ), 18 );
		$ub = USDTPay_Validator::amount_to_base_units( trim( (string) $b ), 18 );
		if ( null === $ua && 1 === preg_match( '/^0+(?:\.0+)?$/', trim( (string) $a ) ) ) {
			$ua = '0';
		}
		if ( null === $ub && 1 === preg_match( '/^0+(?:\.0+)?$/', trim( (string) $b ) ) ) {
			$ub = '0';
		}
		if ( null === $ua || null === $ub || ! function_exists( 'usdtpay_format_base_units' ) ) {
			return '';
		}
		return usdtpay_format_base_units( USDTPay_Validator::decimal_add( $ua, $ub ), 18 );
	}

	/** Exact decimal subtraction $a-$b ('' when negative/unparseable). */
	private static function amount_subtract( $a, $b ) {
		if ( 2 === self::amount_compare( $a, $b ) || self::amount_compare( $a, $b ) < 0 ) {
			return '';
		}
		$ua = USDTPay_Validator::amount_to_base_units( trim( (string) $a ), 18 );
		$ub = USDTPay_Validator::amount_to_base_units( trim( (string) $b ), 18 );
		if ( null === $ua ) {
			$ua = '0';
		}
		if ( null === $ub ) {
			$ub = '0';
		}
		if ( ! function_exists( 'usdtpay_format_base_units' ) ) {
			return '';
		}
		$diff = function_exists( 'usdtpay_decimal_subtract' )
			? usdtpay_decimal_subtract( $ua, $ub )
			: USDTPay_Validator::decimal_subtract_signed( $ua, $ub );
		return usdtpay_format_base_units( ltrim( (string) $diff, '-' ), 18 );
	}

	/** Amount multiplied by a small integer (magnitude caps). */
	private static function amount_times( $amount, $factor ) {
		$total = '0';
		for ( $i = 0; $i < (int) $factor; $i++ ) {
			$total = self::amount_add( $total, $amount );
			if ( '' === $total ) {
				return '';
			}
		}
		return $total;
	}

	/** Amount from base units for a network ('' when unreadable). */
	private static function units_amount( $units, $network ) {
		$config = USDTPay_Networks::get( $network );
		if ( null === $config || ! is_scalar( $units ) || ! ctype_digit( trim( (string) $units ) )
			|| ! function_exists( 'usdtpay_format_base_units' ) ) {
			return '';
		}
		return usdtpay_format_base_units( trim( (string) $units ), (int) $config['decimals'] );
	}

	/**
	 * Canonical TXID key across formats: a 64-hex hash is the same key
	 * with or without 0x and in any case (TRON/EVM/TON forms); other
	 * forms (Solana base58) stay case-sensitive and exact.
	 */
	private static function canonical_txid_key( $txid ) {
		$txid = trim( (string) $txid );
		$bare = 0 === stripos( $txid, '0x' ) ? substr( $txid, 2 ) : $txid;
		if ( 1 === preg_match( '/^[0-9a-fA-F]{64}$/', $bare ) ) {
			return strtolower( $bare );
		}
		return $txid;
	}

	/**
	 * Identity key of a TXID ON A KNOWN NETWORK: network|canonical
	 * normalized form. TON base64 and hex are the same payment here;
	 * a 64-hex hash on another network is a different identity and is
	 * never merged by guessing a network from the format.
	 */
	private static function txid_identity_key( $network, $txid ) {
		$network = is_string( $network ) ? $network : '';
		$normalized = '' !== $network && null !== USDTPay_Networks::get( $network )
			? USDTPay_Validator::normalize_txid( (string) $txid, $network ) : '';
		return $network . '|' . self::canonical_txid_key( '' !== $normalized ? $normalized : (string) $txid );
	}

	/** Whether a present meta value has a corrupt non-scalar type. */
	private static function meta_non_scalar( $order, $key ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return false;
		}
		$value = $order->get_meta( $key );
		return null !== $value && '' !== $value && ! is_scalar( $value );
	}

	/** Partial kinds/states that can be settled money (allowlist). */
	private static function partial_is_settled_form( $entry ) {
		return in_array( isset( $entry['state'] ) ? $entry['state'] : '', array( '', 'final' ), true )
			&& in_array( isset( $entry['kind'] ) ? $entry['kind'] : '', array( '', 'partial', 'accepted_partial', 'manual' ), true );
	}

	/** Normalized forms of a TXID on one network (bare/0x variants). */
	private static function txid_forms_for_network( $txid, $network ) {
		$bare  = self::canonical_txid_key( $txid );
		$forms = array();
		foreach ( array_unique( array( (string) $txid, $bare, '0x' . $bare ) ) as $candidate ) {
			$form = USDTPay_Validator::normalize_txid( $candidate, $network );
			if ( '' !== $form && ! in_array( $form, $forms, true ) ) {
				$forms[] = $form;
			}
		}
		return $forms;
	}

	/** TXID safe for notes/notices: a test token is never shown. */
	private static function shown_txid( $txid ) {
		$txid = trim( (string) $txid );
		if ( '' === $txid ) {
			return '—';
		}
		if ( 0 === strpos( strtolower( $txid ), 'test_' ) || 'test' === strtolower( $txid ) ) {
			return __( '(test token)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		return $txid;
	}

	/** Redact any test-token-shaped substring from free text. */
	private static function redact_test_tokens( $text ) {
		$text = (string) $text;
		$redacted = preg_replace( '/\btest_token\s*=\s*\S+/i', 'test_token=(test token)', $text );
		$redacted = null === $redacted ? $text
			: preg_replace( '/\btest_[A-Za-z0-9_-]+\b/i', '(test token)', $redacted );
		return null === $redacted ? $text : $redacted;
	}

	/**
	 * Raw JSON-list meta with parse-error reporting. usdtpay_meta_list()
	 * hides corruption as an empty list; money evidence must fail closed.
	 *
	 * @return array{0:array,1:bool} List and error flag.
	 */
	private static function raw_meta_list( $order, $key ) {
		$value = $order->get_meta( $key );
		if ( null === $value || '' === $value ) {
			return array( array(), false );
		}
		if ( is_array( $value ) ) {
			return array( $value, false );
		}
		if ( is_string( $value ) ) {
			$decoded = json_decode( $value, true );
			return is_array( $decoded ) ? array( $decoded, false ) : array( array(), true );
		}
		return array( array(), true );
	}

	/** Whether a present base-units value is malformed (not digits). */
	private static function units_malformed( $units ) {
		if ( null === $units || '' === $units ) {
			return false; // Absent/empty = unknown amount, not corruption.
		}
		if ( is_int( $units ) ) {
			return $units < 0;
		}
		return ! is_string( $units ) || 1 !== preg_match( '/^\d+$/', trim( $units ) );
	}

	/** Decimal amount from an evidence entry ('' when unknown). */
	private static function entry_amount( $entry, $network ) {
		if ( isset( $entry['amount'] ) && is_scalar( $entry['amount'] )
			&& '' !== trim( (string) $entry['amount'] ) ) {
			$amount = trim( (string) $entry['amount'] );
			return 1 === preg_match( '/^\d+(?:\.\d+)?$/', $amount ) ? $amount : '';
		}
		return isset( $entry['received_base_units'] )
			? self::units_amount( $entry['received_base_units'], $network ) : '';
	}

	/** Whether an entry amount field is present but malformed. */
	private static function entry_amount_malformed( $entry ) {
		if ( isset( $entry['received_base_units'] )
			&& self::units_malformed( $entry['received_base_units'] ) ) {
			return true;
		}
		if ( isset( $entry['amount'] ) && is_scalar( $entry['amount'] )
			&& '' !== trim( (string) $entry['amount'] )
			&& 1 !== preg_match( '/^\d+(?:\.\d+)?$/', trim( (string) $entry['amount'] ) ) ) {
			return true;
		}
		return isset( $entry['amount'] ) && ! is_scalar( $entry['amount'] );
	}

	/**
	 * Whether stored money evidence exists but cannot be parsed.
	 * Fail closed: malformed amounts, unknown networks, unnormalizable
	 * TXIDs and corrupt JSON in detected/partial/second/follow/history
	 * evidence all block acceptance and make totals unknown, instead of
	 * silently dropping a payment that may be somebody else's money.
	 */
	private static function detected_evidence_error( $order ) {
		// Corrupt non-scalar money metas are unreadable evidence, not
		// absence: meta_string() would otherwise hide them as ''.
		foreach ( array(
			'_usdtpay_network', '_usdtpay_address', '_usdtpay_expected_amount',
			'_usdtpay_txid', '_usdtpay_status', '_usdtpay_detected_network',
			'_usdtpay_detected_txid', '_usdtpay_detected_received_base_units',
			'_usdtpay_detected_confirmations', '_usdtpay_detected_required_confirmations',
			'_usdtpay_received_base_units', '_usdtpay_partials_total_base_units',
			'_usdtpay_accepted_partial_total', '_usdtpay_accept_received_amount',
			'_usdtpay_accept_network', '_usdtpay_accept_at', '_usdtpay_remaining_amount',
			'_usdtpay_remaining_network', '_usdtpay_remaining_address',
			'_usdtpay_follow_txid', '_usdtpay_follow_network',
			'_usdtpay_accept_included_txids', '_usdtpay_partial_archived_txids',
		) as $scalar_key ) {
			if ( self::meta_non_scalar( $order, $scalar_key ) ) {
				return true;
			}
		}
		$network = self::meta_string( $order, '_usdtpay_detected_network' );
		$txid    = self::meta_string( $order, '_usdtpay_detected_txid' );
		if ( ( '' === $network ) !== ( '' === $txid ) ) {
			return true;
		}
		if ( '' !== $network && ( null === USDTPay_Networks::get( $network )
			|| '' === USDTPay_Validator::normalize_txid( $txid, $network ) ) ) {
			return true;
		}
		if ( self::units_malformed( self::meta_string( $order, '_usdtpay_detected_received_base_units' ) )
			|| self::units_malformed( self::meta_string( $order, '_usdtpay_received_base_units' ) )
			|| self::units_malformed( self::meta_string( $order, '_usdtpay_partials_total_base_units' ) ) ) {
			return true;
		}
		$known_kinds = array( '', 'amount_mismatch', 'wrong_network', 'also_other_network', 'configured_address', 'incoherent', 'second_payment', 'accepted_partial', 'accepted_payment', 'manual', 'partial', 'follow', 'pending_second', 'reserved', 'replay_detected', 'displaced_primary', 'claim_error_detected', 'partial_ambiguous' );
		foreach ( array( '_usdtpay_detected_all', '_usdtpay_partial_payments', '_usdtpay_second_payments', '_usdtpay_follow_payments' ) as $key ) {
			list( $list, $error ) = self::raw_meta_list( $order, $key );
			if ( $error ) {
				return true;
			}
			if ( '_usdtpay_detected_all' === $key && count( $list ) > 16 ) {
				return true; // Never silently truncate money evidence.
			}
			$seen = array(); // identity => array(amount,kind,state)
			foreach ( $list as $entry ) {
				if ( ! is_array( $entry ) || ! isset( $entry['network'], $entry['txid'] )
					|| ! is_string( $entry['network'] ) || ! is_string( $entry['txid'] )
					|| null === USDTPay_Networks::get( $entry['network'] )
					|| '' === USDTPay_Validator::normalize_txid( $entry['txid'], $entry['network'] )
					|| self::entry_amount_malformed( $entry ) ) {
					return true;
				}
				if ( isset( $entry['kind'] ) && ( ! is_string( $entry['kind'] )
					|| ! in_array( $entry['kind'], $known_kinds, true ) ) ) {
					return true;
				}
				if ( isset( $entry['state'] ) && ! is_string( $entry['state'] ) ) {
					return true;
				}
				$kind  = isset( $entry['kind'] ) ? $entry['kind'] : '';
				$state = isset( $entry['state'] ) ? $entry['state'] : '';
				$amount = self::entry_amount( $entry, $entry['network'] );
				if ( '_usdtpay_partial_payments' === $key ) {
					// Settled partials are an allowlist (automatic
					// ''/'' and accepted_partial/final). Known
					// non-settled states are excluded, never counted;
					// any other state/kind (reserved,
					// wrong_recipient, amount_mismatch, garbage) is
					// unreadable money evidence.
					$non_settled = in_array( $state, array( 'pending', 'failed', 'replay', 'void', 'voided' ), true );
					if ( ! $non_settled && ! self::partial_is_settled_form(
						array( 'state' => $state, 'kind' => $kind )
					) ) {
						return true;
					}
					if ( ! $non_settled && '' === $amount ) {
						return true; // Settled partial, unknown amount.
					}
					// A zero accepted_partial is the old zero-increment
					// artefact: no money, excluded downstream, but it
					// must not brick the order as unreadable.
				}
				if ( '_usdtpay_second_payments' === $key ) {
					if ( isset( $entry['state'] )
						&& ! in_array( $entry['state'], array( 'final', 'pending', 'failed', 'wrong_recipient', 'no_usdt', 'replay', 'reserved' ), true ) ) {
						return true;
					}
					if ( 'final' === $state && ( '' === $amount
						|| self::amount_compare( $amount, '0' ) <= 0 ) ) {
						return true; // Final second, unknown/zero amount.
					}
				}
				// Duplicate identity with conflicting amount/kind/state
				// is unreadable: first-wins or max-wins would invent
				// the total the typed amount and refund cap use.
				$identity = self::txid_identity_key( $entry['network'], $entry['txid'] );
				if ( isset( $seen[ $identity ] ) ) {
					$prev = $seen[ $identity ];
					if ( '' !== $prev['amount'] && '' !== $amount
						&& 0 !== self::amount_compare( $prev['amount'], $amount ) ) {
						return true;
					}
					if ( '_usdtpay_detected_all' === $key && '' !== $prev['kind'] && '' !== $kind
						&& $prev['kind'] !== $kind ) {
						$unlinked = array( 'amount_mismatch', 'second_payment', 'incoherent' );
						if ( in_array( $prev['kind'], $unlinked, true ) !== in_array( $kind, $unlinked, true ) ) {
							return true;
						}
					}
					if ( '_usdtpay_partial_payments' === $key
						&& ( $prev['state'] !== $state || $prev['kind'] !== $kind )
						&& '' !== $prev['state'] && '' !== $state ) {
						return true;
					}
					if ( '_usdtpay_second_payments' === $key && $prev['state'] !== $state
						&& '' !== $prev['state'] && '' !== $state ) {
						return true;
					}
				} else {
					$seen[ $identity ] = array( 'amount' => $amount, 'kind' => $kind, 'state' => $state );
				}
			}
		}
		list( $history, $error ) = self::raw_meta_list( $order, '_usdtpay_txids_seen' );
		if ( $error ) {
			return true;
		}
		foreach ( $history as $entry ) {
			if ( is_array( $entry ) && isset( $entry['result'] )
				&& in_array( $entry['result'], array( 'second_payment', 'ok', 'wrong_network' ), true ) ) {
				if ( ! isset( $entry['network'], $entry['txid'] )
					|| ! is_string( $entry['network'] ) || ! is_string( $entry['txid'] )
					|| null === USDTPay_Networks::get( $entry['network'] )
					|| '' === USDTPay_Validator::normalize_txid( $entry['txid'], $entry['network'] )
					|| self::entry_amount_malformed( $entry ) ) {
					return true;
				}
			}
		}
		// Legacy pre-claim partial listed on ANOTHER order too (clone /
		// copied meta): counting it here would give two refund caps
		// for one payment. Fail closed until reviewed; a legacy
		// partial listed only here still counts and is claimed on
		// acceptance (migration), so pre-claim orders are not broken.
		foreach ( self::partial_entries( $order ) as $partial ) {
			if ( ! self::partial_is_settled_form( $partial )
				|| '' === $partial['amount']
				|| self::amount_compare( $partial['amount'], '0' ) <= 0 ) {
				continue;
			}
			if ( 0 === self::claim_owner_cached( $partial['network'], $partial['txid'] )
				&& self::partial_listed_elsewhere( $order, $partial['network'], $partial['txid'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether another order also lists this partial identity as a
	 * settled-form partial. Bounded LIKE probes (legacy unclaimed
	 * partials only), one clause per TXID form, confirmed entry by
	 * entry, cached per request. No wc_get_orders (unit harness)
	 * means no evidence of a clone.
	 *
	 * The cache key carries the blog id; the identity compared
	 * against each candidate entry must NOT (z2 / 08-1: comparing
	 * "network|txid" with "blog|network|txid" never matched, so the
	 * guard was dead and a cloned legacy partial counted as settled
	 * money, with its own refund cap, on every order listing it).
	 * A probe window that fills (21 rows for a 20-row budget), an
	 * unreadable candidate or a failed probe cannot prove
	 * uniqueness, so it fails closed (marked -1) instead of letting
	 * false LIKE mentions push a real clone out of the window.
	 */
	private static function partial_listed_elsewhere( $order, $network, $txid ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return false;
		}
		$blog      = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		$identity  = self::txid_identity_key( $network, $txid );
		$cache_key = $blog . '|' . $identity;
		if ( ! isset( self::$partial_elsewhere_cache[ $cache_key ] ) ) {
			$ids       = array();
			$unproven  = false;
			$forms     = array();
			foreach ( self::txid_forms_for_network( $txid, $network ) as $form ) {
				$forms[] = $form;
				$forms[] = self::canonical_txid_key( $form );
			}
			if ( 'ton' === $network ) {
				$hex = self::canonical_txid_key( $txid );
				if ( 1 === preg_match( '/^[0-9a-f]{64}$/', $hex ) ) {
					$raw = hex2bin( $hex );
					if ( false !== $raw ) {
						$forms[] = base64_encode( $raw );
						$forms[] = rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
					}
				}
			}
			$forms = array_values( array_unique( array_filter(
				$forms,
				static function ( $form ) {
					return '' !== $form && false === strpos( $form, '"' );
				}
			) ) );
			if ( array() === $forms ) {
				$unproven = true; // Nothing searchable: cannot prove uniqueness.
			}
			$candidate_ids = array();
			foreach ( $forms as $form ) {
				$quoted = '"' . $form . '"';
				try {
					$found = wc_get_orders(
						array(
							'limit'      => 21,
							'status'     => self::all_order_statuses(),
							'orderby'    => 'ID',
							'order'      => 'ASC',
							'return'     => 'ids',
							'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- legacy-clone guard, one clause per query.
								array(
									'key'     => '_usdtpay_partial_payments',
									'value'   => function_exists( 'esc_like' ) ? esc_like( $quoted ) : $quoted,
									'compare' => 'LIKE',
								),
							),
						)
					);
				} catch ( Throwable $e ) {
					$found = null;
				}
				if ( ! is_array( $found ) ) {
					$unproven = true;
					continue;
				}
				if ( count( $found ) > 20 ) {
					$unproven = true; // Window full: a clone may sit past it.
				}
				foreach ( $found as $candidate ) {
					$candidate_id = is_object( $candidate ) && method_exists( $candidate, 'get_id' )
						? (int) $candidate->get_id() : (int) $candidate;
					if ( $candidate_id > 0 ) {
						$candidate_ids[ $candidate_id ] = true;
					}
				}
			}
			foreach ( array_keys( $candidate_ids ) as $candidate_id ) {
				$other = function_exists( 'wc_get_order' ) ? wc_get_order( $candidate_id ) : false;
				if ( ! is_object( $other ) || ! method_exists( $other, 'get_id' ) ) {
					$unproven = true; // Mentioned it but unreadable: unproven.
					continue;
				}
				foreach ( self::partial_entries( $other ) as $entry ) {
					if ( self::partial_is_settled_form( $entry )
						&& self::txid_identity_key( $entry['network'], $entry['txid'] ) === $identity ) {
						$ids[] = (int) $other->get_id();
						break;
					}
				}
			}
			if ( $unproven ) {
				$ids[] = -1;
			}
			self::$partial_elsewhere_cache[ $cache_key ] = $ids;
		}
		foreach ( self::$partial_elsewhere_cache[ $cache_key ] as $id ) {
			if ( $id < 0 || $id !== (int) $order->get_id() ) {
				return true;
			}
		}
		return false;
	}

	/** Exact-amount test against expected / accepted-partial remainder. */
	private static function amount_is_exact_for_order( $order, $amount ) {
		if ( '' === $amount ) {
			return false;
		}
		foreach ( array( '_usdtpay_expected_amount', '_usdtpay_remaining_amount' ) as $key ) {
			$target = self::meta_string( $order, $key );
			if ( '' !== $target && 0 === self::amount_compare( $amount, $target ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a detected pair is LINKED to this order by the exact
	 * unique amount (wrong-network / also-other-network / configured
	 * address exacts, plus legacy exacts). Mismatch, second-payment and
	 * incoherent detections are never linked, however exact they look:
	 * they go to follow-up, never to a blind claim.
	 */
	private static function detected_is_linked( $order, $pair ) {
		$kind = isset( $pair['kind'] ) ? (string) $pair['kind'] : '';
		if ( in_array( $kind, array( 'amount_mismatch', 'second_payment', 'incoherent' ), true ) ) {
			return false;
		}
		if ( in_array( $kind, array( 'wrong_network', 'also_other_network', 'configured_address' ), true ) ) {
			return '' === $pair['amount'] || self::amount_is_exact_for_order( $order, $pair['amount'] );
		}
		// Legacy entry without kind: only an exact amount on another
		// network (or a wrong-network classification) binds it.
		$state = self::meta_string( $order, '_usdtpay_status' );
		if ( '' !== $pair['amount'] && self::amount_is_exact_for_order( $order, $pair['amount'] )
			&& ( $pair['network'] !== self::meta_string( $order, '_usdtpay_network' )
				|| in_array( $state, array( 'wrong_network', 'wrong_network_pending' ), true ) ) ) {
			return true;
		}
		return '' === $pair['amount']
			&& in_array( $state, array( 'wrong_network', 'wrong_network_pending' ), true )
			&& $pair['network'] === self::meta_string( $order, '_usdtpay_detected_network' )
			&& self::canonical_txid_key( $pair['txid'] ) === self::canonical_txid_key( self::meta_string( $order, '_usdtpay_detected_txid' ) );
	}

	/**
	 * Detected pairs as a LIST (same network may carry two TXIDs; they
	 * are never collapsed), with kind and linked classification.
	 *
	 * @return array<int,array{network:string,txid:string,amount:string,kind:string,linked:bool,at:int}>
	 */
	private static function detected_pairs_list( $order ) {
		$list = array();
		$seen = array();
		$add  = static function ( $network, $txid, $amount, $kind, $at ) use ( &$list, &$seen, $order ) {
			$normalized = USDTPay_Validator::normalize_txid( (string) $txid, (string) $network );
			if ( '' === $normalized || null === USDTPay_Networks::get( $network ) ) {
				return;
			}
			$key = $network . '|' . self::canonical_txid_key( $normalized );
			if ( isset( $seen[ $key ] ) ) {
				$i = $seen[ $key ];
				if ( '' === $list[ $i ]['amount'] && '' !== $amount ) {
					$list[ $i ]['amount'] = $amount;
				}
				// A later explicit kind wins over a legacy blank, but an
				// unlinked kind always wins over a linked one: the same
				// pair reclassified as mismatch/second/incoherent must
				// stop being claimable.
				if ( '' === $list[ $i ]['kind'] && '' !== $kind ) {
					$list[ $i ]['kind'] = $kind;
				} elseif ( in_array( $kind, array( 'amount_mismatch', 'second_payment', 'incoherent' ), true ) ) {
					$list[ $i ]['kind'] = $kind;
				}
				$list[ $i ]['linked'] = self::detected_is_linked( $order, $list[ $i ] );
				return;
			}
			$seen[ $key ] = count( $list );
			$pair = array(
				'network' => $network,
				'txid'    => $normalized,
				'amount'  => $amount,
				'kind'    => $kind,
				'at'      => (int) $at,
			);
			$pair['linked'] = self::detected_is_linked( $order, $pair );
			$list[] = $pair;
		};
		list( $all ) = self::raw_meta_list( $order, '_usdtpay_detected_all' );
		foreach ( $all as $entry ) {
			if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'] )
				&& is_string( $entry['network'] ) && is_string( $entry['txid'] ) ) {
				$add(
					$entry['network'],
					$entry['txid'],
					self::entry_amount( $entry, $entry['network'] ),
					isset( $entry['kind'] ) && is_string( $entry['kind'] ) ? $entry['kind'] : '',
					isset( $entry['at'] ) ? (int) $entry['at'] : 0
				);
			}
		}
		$network = self::meta_string( $order, '_usdtpay_detected_network' );
		$txid    = self::meta_string( $order, '_usdtpay_detected_txid' );
		if ( '' !== $network && '' !== $txid ) {
			$add( $network, $txid, self::units_amount( self::meta_string( $order, '_usdtpay_detected_received_base_units' ), $network ), '', 0 );
		}
		return $list;
	}

	/** Partial-payment entries (automatic claimed + accepted_partial). */
	private static function partial_entries( $order ) {
		$entries = array();
		list( $list ) = self::raw_meta_list( $order, '_usdtpay_partial_payments' );
		foreach ( $list as $entry ) {
			if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'] )
				&& is_string( $entry['network'] ) && is_string( $entry['txid'] )
				&& null !== USDTPay_Networks::get( $entry['network'] ) ) {
				$normalized = USDTPay_Validator::normalize_txid( $entry['txid'], $entry['network'] );
				if ( '' === $normalized ) {
					continue;
				}
				$entries[] = array(
					'network' => $entry['network'],
					'txid'    => $normalized,
					'amount'  => self::entry_amount( $entry, $entry['network'] ),
					'received_base_units' => isset( $entry['received_base_units'] ) && is_string( $entry['received_base_units'] ) ? $entry['received_base_units'] : '',
					'kind'    => isset( $entry['kind'] ) && is_string( $entry['kind'] ) ? $entry['kind'] : '',
					'state'   => isset( $entry['state'] ) && is_string( $entry['state'] ) ? $entry['state'] : '',
					'at'      => isset( $entry['at'] ) ? (int) $entry['at'] : 0,
				);
			}
		}
		return $entries;
	}

	/** Second-payment entries with their settlement state. */
	private static function second_entries( $order ) {
		$entries = array();
		list( $list ) = self::raw_meta_list( $order, '_usdtpay_second_payments' );
		foreach ( $list as $entry ) {
			if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'] )
				&& is_string( $entry['network'] ) && is_string( $entry['txid'] )
				&& null !== USDTPay_Networks::get( $entry['network'] ) ) {
				$normalized = USDTPay_Validator::normalize_txid( $entry['txid'], $entry['network'] );
				if ( '' === $normalized ) {
					continue;
				}
				$entries[] = array(
					'network' => $entry['network'],
					'txid'    => $normalized,
					'amount'  => self::entry_amount( $entry, $entry['network'] ),
					'state'   => isset( $entry['state'] ) && is_string( $entry['state'] ) ? $entry['state'] : '',
					'at'      => isset( $entry['at'] ) ? (int) $entry['at'] : 0,
				);
			}
		}
		return $entries;
	}

	/** Follow-up queue entries (unlinked money cron must keep watching). */
	private static function follow_entries( $order ) {
		$entries = array();
		$seen    = array();
		list( $list ) = self::raw_meta_list( $order, '_usdtpay_follow_payments' );
		foreach ( $list as $entry ) {
			if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'] )
				&& is_string( $entry['network'] ) && is_string( $entry['txid'] )
				&& null !== USDTPay_Networks::get( $entry['network'] ) ) {
				$normalized = USDTPay_Validator::normalize_txid( $entry['txid'], $entry['network'] );
				if ( '' === $normalized ) {
					continue;
				}
				$key = $entry['network'] . '|' . self::canonical_txid_key( $normalized );
				$attempts = isset( $entry['attempts'] ) ? max( 0, (int) $entry['attempts'] ) : 0;
				$first = isset( $entry['first_attempt_at'] ) ? max( 0, (int) $entry['first_attempt_at'] ) : 0;
				$at = isset( $entry['at'] ) ? (int) $entry['at'] : 0;
				if ( isset( $seen[ $key ] ) ) {
					$i = $seen[ $key ];
					$entries[ $i ]['attempts'] = max( $entries[ $i ]['attempts'], $attempts );
					if ( $first > 0 && ( 0 === $entries[ $i ]['first_attempt_at'] || $first < $entries[ $i ]['first_attempt_at'] ) ) {
						$entries[ $i ]['first_attempt_at'] = $first;
					}
					if ( $at > 0 && ( 0 === $entries[ $i ]['at'] || $at < $entries[ $i ]['at'] ) ) {
						$entries[ $i ]['at'] = $at;
					}
					continue;
				}
				$seen[ $key ] = count( $entries );
				$entries[] = array(
					'network' => $entry['network'],
					'txid'    => $normalized,
					'amount'  => self::entry_amount( $entry, $entry['network'] ),
					'kind'    => isset( $entry['kind'] ) && is_string( $entry['kind'] ) ? $entry['kind'] : 'follow',
					'state'   => isset( $entry['state'] ) && is_string( $entry['state'] ) && '' !== $entry['state'] ? $entry['state'] : 'follow',
					'at'      => $at,
					'attempts' => $attempts,
					'first_attempt_at' => $first,
				);
			}
		}
		// Legacy singular marker without the queue list.
		$follow_txid    = self::meta_string( $order, '_usdtpay_follow_txid' );
		$follow_network = self::meta_string( $order, '_usdtpay_follow_network' );
		if ( '' === $follow_network ) {
			$follow_network = self::meta_string( $order, '_usdtpay_network' );
		}
		if ( '' !== $follow_txid && null !== USDTPay_Networks::get( $follow_network ) ) {
			$normalized = USDTPay_Validator::normalize_txid( $follow_txid, $follow_network );
			$key = $follow_network . '|' . self::canonical_txid_key( '' !== $normalized ? $normalized : $follow_txid );
			if ( '' !== $normalized && ! isset( $seen[ $key ] ) ) {
				$entries[] = array(
					'network' => $follow_network,
					'txid'    => $normalized,
					'amount'  => '',
					'kind'    => 'follow',
					'state'   => 'follow',
					'at'      => (int) self::meta_string( $order, '_usdtpay_follow_since' ),
					'attempts' => max( 0, (int) self::meta_string( $order, '_usdtpay_follow_attempts' ) ),
					'first_attempt_at' => (int) self::meta_string( $order, '_usdtpay_follow_since' ),
				);
			}
		}
		return $entries;
	}

	/**
	 * Merge entries into the follow-up queue and assert the singular
	 * marker cron keys on. Caller saves. Follow semantics: cron claims
	 * only if the payment settles exact/linked for this order; it never
	 * completes or reclassifies the order on its own (main-file side).
	 */
	private static function queue_follow_payments( $order, $new_entries ) {
		$existing = self::follow_entries( $order );
		$existing_by_id = array();
		foreach ( $existing as $entry ) {
			$existing_by_id[ self::txid_identity_key( $entry['network'], $entry['txid'] ) ] = $entry;
		}
		$attempts = (int) self::meta_string( $order, '_usdtpay_follow_attempts' );
		foreach ( (array) $new_entries as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['network'], $entry['txid'] ) ) {
				continue;
			}
			$identity = self::txid_identity_key( $entry['network'], $entry['txid'] );
			if ( isset( $existing_by_id[ $identity ] ) ) {
				$age_days = $existing_by_id[ $identity ]['at'] > 0
					? (int) floor( ( time() - $existing_by_id[ $identity ]['at'] ) / DAY_IN_SECONDS ) : 0;
				$entry_attempts = max( $attempts, isset( $existing_by_id[ $identity ]['attempts'] ) ? (int) $existing_by_id[ $identity ]['attempts'] : 0 );
				if ( $age_days >= 25 || $entry_attempts >= 25 ) {
					self::$follow_queue_warnings[] = sprintf(
						/* translators: 1: txid, 2: days in follow queue, 3: follow attempts */
						__( 'Follow-up TXID %1$s was already queued %2$d day(s) ago with %3$d attempt(s); re-accepting does not renew its follow-up budget and it may be retired soon.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						self::shown_txid( $entry['txid'] ),
						$age_days,
						$entry_attempts
					);
				}
			} elseif ( array() !== $existing && $attempts >= 25 ) {
				self::$follow_queue_warnings[] = sprintf(
					/* translators: 1: txid, 2: follow attempts */
					__( 'Follow-up TXID %1$s joins a queue that already used %2$d attempt(s); its follow-up budget is shared and may run out soon.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					self::shown_txid( $entry['txid'] ),
					$attempts
				);
			}
		}
		$merged = array();
		$seen   = array();
		foreach ( array_merge( $existing, (array) $new_entries ) as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['network'], $entry['txid'] )
				|| null === USDTPay_Networks::get( $entry['network'] ) ) {
				continue;
			}
			$normalized = USDTPay_Validator::normalize_txid( (string) $entry['txid'], (string) $entry['network'] );
			if ( '' === $normalized ) {
				continue;
			}
			$key = $entry['network'] . '|' . self::canonical_txid_key( $normalized );
			$attempts = isset( $entry['attempts'] ) ? max( 0, (int) $entry['attempts'] ) : 0;
			$first = isset( $entry['first_attempt_at'] ) ? max( 0, (int) $entry['first_attempt_at'] ) : 0;
			$at = isset( $entry['at'] ) && (int) $entry['at'] > 0 ? (int) $entry['at'] : time();
			if ( isset( $seen[ $key ] ) ) {
				$i = $seen[ $key ];
				$merged[ $i ]['attempts'] = max( $merged[ $i ]['attempts'], $attempts );
				if ( $first > 0 && ( 0 === $merged[ $i ]['first_attempt_at'] || $first < $merged[ $i ]['first_attempt_at'] ) ) {
					$merged[ $i ]['first_attempt_at'] = $first;
				}
				$merged[ $i ]['at'] = min( $merged[ $i ]['at'], $at );
				if ( '' === $merged[ $i ]['amount'] && isset( $entry['amount'] ) ) {
					$merged[ $i ]['amount'] = (string) $entry['amount'];
				}
				continue;
			}
			$seen[ $key ] = count( $merged );
			$merged[] = array(
				'network' => $entry['network'],
				'txid'    => $normalized,
				'amount'  => isset( $entry['amount'] ) ? (string) $entry['amount'] : '',
				'kind'    => isset( $entry['kind'] ) && '' !== $entry['kind'] ? (string) $entry['kind'] : 'follow',
				'state'   => isset( $entry['state'] ) && is_string( $entry['state'] ) && '' !== $entry['state'] ? $entry['state'] : 'follow',
				'at'      => $at,
				'attempts' => $attempts,
				'first_attempt_at' => $first,
			);
		}
		if ( array() === $merged ) {
			return array();
		}
		if ( count( $merged ) > 32 ) {
			$evicted = array_slice( $merged, 0, count( $merged ) - 32 );
			foreach ( $evicted as $entry ) {
				self::$follow_queue_warnings[] = sprintf(
					/* translators: 1: txid, 2: network label */
					__( 'Follow-up queue is full (32): TXID %1$s on %2$s was evicted and will no longer be followed. Review it manually.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					self::shown_txid( $entry['txid'] ),
					USDTPay_Gateway::network_label( $entry['network'] )
				);
			}
			$merged = array_slice( $merged, -32 );
		}
		if ( function_exists( 'usdtpay_set_meta_list' ) ) {
			usdtpay_set_meta_list( $order, '_usdtpay_follow_payments', $merged, 32 );
		} else {
			$order->update_meta_data( '_usdtpay_follow_payments', wp_json_encode( $merged ) );
		}
		$first = $merged[0];
		$order->update_meta_data( '_usdtpay_follow_txid', $first['txid'] );
		$order->update_meta_data( '_usdtpay_follow_network', $first['network'] );
		if ( array() === $existing ) {
			// Fresh queue: the follow clock/attempt budget starts at
			// this assertion, never inherited from a resolved queue.
			$order->update_meta_data( '_usdtpay_follow_since', time() );
			$order->update_meta_data( '_usdtpay_follow_attempts', 0 );
		} elseif ( (int) self::meta_string( $order, '_usdtpay_follow_since' ) <= 0 ) {
			$order->update_meta_data( '_usdtpay_follow_since', time() );
		}
		$order->update_meta_data( '_usdtpay_last_submitted_txid', $first['txid'] );
		$next = (int) self::meta_string( $order, '_usdtpay_next_check_at' );
		if ( $next <= 0 || $next > time() + 15 * MINUTE_IN_SECONDS ) {
			$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
		}
		return $merged;
	}

	/** Claim owner with a per-request cache (evidence reads are many). */
	private static function claim_owner_cached( $network, $txid ) {
		// Blog-scoped: a switch_to_blog() in the same request must never
		// read another site's claim ledger through this static cache.
		$blog = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		$key = $blog . '|' . $network . '|' . self::canonical_txid_key( $txid );
		if ( isset( self::$claim_owner_cache[ $key ] ) ) {
			return self::$claim_owner_cache[ $key ];
		}
		$owner = self::claim_owner( $network, $txid );
		// Cache positives only: a claim inserted later in this same
		// request must be visible, never masked by a stale zero.
		if ( $owner > 0 ) {
			self::$claim_owner_cache[ $key ] = $owner;
		}
		return $owner;
	}

	/** Whether an exact amount on a network is reserved by another order. */
	private static function amount_reserved_by_other( $order, $network, $amount ) {
		if ( ! function_exists( 'usdtpay_amount_reserved_by_other' ) || '' === $amount ) {
			return false;
		}
		$address = $network === self::meta_string( $order, '_usdtpay_network' )
			? self::meta_string( $order, '_usdtpay_address' ) : '';
		if ( '' === $address ) {
			$configured = self::configured_networks();
			$address = isset( $configured[ $network ] ) ? $configured[ $network ] : '';
		}
		if ( '' === $address || ! USDTPay_Networks::is_valid_address( $network, $address ) ) {
			return false;
		}
		try {
			return (bool) usdtpay_amount_reserved_by_other( $network, $address, $amount, (int) $order->get_id() );
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/**
	 * SETTLED money evidence only, keyed network|canonical-txid:
	 * exact final primary, wrong-network exact claimed+final, accepted
	 * partials (incl. kind accepted_partial), claimed automatic
	 * partials and final second payments. Pending, failed, replay
	 * (claimed by another order), reserved-by-other and mismatch /
	 * second / incoherent detections never count.
	 *
	 * @return array<string,array{network:string,txid:string,amount:string,source:string,kind:string,state:string,at:int}>
	 */
	/**
	 * Identities known NOT settled yet: pending second payments and
	 * wrong-network unsettled markers. A detected/history copy of the
	 * same identity must not count as settled money (refund cap)
	 * before finality, even when claimed early and the order status
	 * has since moved on (also-other / wrong-network).
	 *
	 * @return array<string,bool>
	 */
	private static function unsettled_identities( $order ) {
		$set = array();
		foreach ( self::second_entries( $order ) as $entry ) {
			if ( 'pending' === $entry['state'] ) {
				$set[ self::txid_identity_key( $entry['network'], $entry['txid'] ) ] = true;
			}
		}
		list( $wrongnet ) = self::raw_meta_list( $order, '_usdtpay_wrongnet_unsettled' );
		foreach ( $wrongnet as $entry ) {
			if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'] )
				&& is_string( $entry['network'] ) && is_string( $entry['txid'] )
				&& null !== USDTPay_Networks::get( $entry['network'] )
				&& '' !== USDTPay_Validator::normalize_txid( $entry['txid'], $entry['network'] ) ) {
				$set[ self::txid_identity_key( $entry['network'], $entry['txid'] ) ] = true;
			}
		}
		return $set;
	}

	private static function payment_evidence( $order ) {
		$payments = array();
		if ( self::detected_evidence_error( $order ) ) {
			return $payments;
		}
		$order_id = (int) $order->get_id();
		$state    = self::meta_string( $order, '_usdtpay_status' );
		$add = static function ( $network, $txid, $amount, $source, $kind = '', $entry_state = '', $at = 0, $legacy_unclaimed = false ) use ( &$payments ) {
			if ( ! is_string( $network ) || ! is_string( $txid ) || '' === $txid
				|| null === USDTPay_Networks::get( $network ) ) {
				return;
			}
			$normalized = USDTPay_Validator::normalize_txid( $txid, $network );
			if ( '' === $normalized ) {
				return;
			}
			$key = $network . '|' . self::canonical_txid_key( $normalized );
			if ( ! isset( $payments[ $key ] ) ) {
				$payments[ $key ] = array(
					'network' => $network,
					'txid'    => $normalized,
					'amount'  => $amount,
					'source'  => $source,
					'kind'    => $kind,
					'state'   => $entry_state,
					'at'      => (int) $at,
					'legacy_unclaimed' => (bool) $legacy_unclaimed,
				);
			} elseif ( '' === $payments[ $key ]['amount'] && '' !== $amount ) {
				$payments[ $key ]['amount'] = $amount;
			}
		};

		// Partials: settled form only (allowlist state/kind; other
		// forms are evidence errors above). A claim owned by another
		// order is a replay and never counts. An unclaimed legacy
		// pre-claim partial listed only here counts, marked
		// legacy_unclaimed, and is claimed on acceptance (migration);
		// listed on another order too it is an evidence error, so a
		// clone never gets a second refund cap from the same money.
		foreach ( self::partial_entries( $order ) as $entry ) {
			if ( ! self::partial_is_settled_form( $entry )
				|| '' === $entry['amount']
				|| self::amount_compare( $entry['amount'], '0' ) <= 0 ) {
				continue; // Non-settled, or zero-increment artefact.
			}
			$owner = self::claim_owner_cached( $entry['network'], $entry['txid'] );
			if ( $owner > 0 && $owner !== $order_id ) {
				continue;
			}
			$add( $entry['network'], $entry['txid'], $entry['amount'], 'partial', $entry['kind'], 'final', $entry['at'], 0 === $owner );
		}

		// Detected linked exacts: only claimed for THIS order and final.
		$pending_state = in_array( $state, array( 'wrong_network_pending', 'confirming' ), true );
		$unsettled = self::unsettled_identities( $order );
		foreach ( self::detected_pairs_list( $order ) as $pair ) {
			if ( ! $pair['linked'] || $pending_state
				|| isset( $unsettled[ self::txid_identity_key( $pair['network'], $pair['txid'] ) ] ) ) {
				continue;
			}
			if ( self::claim_owner_cached( $pair['network'], $pair['txid'] ) !== $order_id ) {
				continue; // Unclaimed, reserved or replay: not settled here.
			}
			// Scalar confirmation counters gate the scalar pair.
			if ( $pair['network'] === self::meta_string( $order, '_usdtpay_detected_network' )
				&& self::txid_identity_key( $pair['network'], $pair['txid'] )
					=== self::txid_identity_key( $pair['network'], self::meta_string( $order, '_usdtpay_detected_txid' ) ) ) {
				$conf = (int) self::meta_string( $order, '_usdtpay_detected_confirmations' );
				$req  = (int) self::meta_string( $order, '_usdtpay_detected_required_confirmations' );
				if ( $req > 0 && $conf < $req ) {
					continue;
				}
			}
			$add( $pair['network'], $pair['txid'], $pair['amount'], 'detected', $pair['kind'], 'final', $pair['at'] );
		}

		// Second payments: final and claimed for this order only.
		foreach ( self::second_entries( $order ) as $entry ) {
			if ( 'final' !== $entry['state'] ) {
				continue;
			}
			if ( self::claim_owner_cached( $entry['network'], $entry['txid'] ) !== $order_id ) {
				continue;
			}
			$add( $entry['network'], $entry['txid'], $entry['amount'], 'second_payment', 'second_payment', 'final', $entry['at'] );
		}

		// History positives not covered above: only when claimed here.
		// second_payment history alone never counts (state lives in
		// second_payments; history is written before finality/replay).
		list( $history ) = self::raw_meta_list( $order, '_usdtpay_txids_seen' );
		foreach ( $history as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['network'], $entry['txid'], $entry['result'] )
				|| ! in_array( $entry['result'], array( 'ok', 'wrong_network' ), true )
				|| ! is_string( $entry['network'] ) || ! is_string( $entry['txid'] ) ) {
				continue;
			}
			if ( isset( $unsettled[ self::txid_identity_key( $entry['network'], $entry['txid'] ) ] )
				|| ( 'wrong_network' === $entry['result'] && $pending_state ) ) {
				continue;
			}
			if ( self::claim_owner_cached( $entry['network'], $entry['txid'] ) !== $order_id ) {
				continue;
			}
			$add( $entry['network'], $entry['txid'], self::entry_amount( $entry, $entry['network'] ), 'history', $entry['result'], 'final', isset( $entry['last_seen'] ) ? (int) $entry['last_seen'] : 0 );
		}

		// Primary: exact final (paid) only. A wrong-amount / needs_review
		// / confirming primary is not settled money here; detected and
		// partial sources above already cover their claimed forms.
		$network = self::meta_string( $order, '_usdtpay_network' );
		$primary = self::meta_string( $order, '_usdtpay_txid' );
		if ( 'paid' === $state && '' !== $primary && null !== USDTPay_Networks::get( $network ) ) {
			$owner = self::claim_owner_cached( $network, $primary );
			if ( 0 === $owner || $owner === $order_id ) {
				$received = self::units_amount( self::meta_string( $order, '_usdtpay_received_base_units' ), $network );
				$partials = '0';
				foreach ( self::partial_entries( $order ) as $entry ) {
					if ( $entry['network'] === $network && '' !== $entry['amount']
						&& self::partial_is_settled_form( $entry )
						&& self::txid_identity_key( $network, $entry['txid'] ) !== self::txid_identity_key( $network, $primary ) ) {
						$partials = self::amount_add( $partials, $entry['amount'] );
					}
				}
				$amount = '';
				if ( '' !== $received && '' !== $partials && self::amount_compare( $received, $partials ) > 0 ) {
					$amount = self::amount_subtract( $received, $partials );
				} elseif ( '' !== $received && '0' === $partials ) {
					$amount = $received;
				}
				$add( $network, $primary, $amount, 'primary', '', 'final', (int) self::meta_string( $order, '_usdtpay_paid_at' ) );
			}
		}

		// Manual full acceptance: the asserted total minus settled money
		// that already existed at acceptance is this TXID's increment.
		$accept_total = self::meta_string( $order, '_usdtpay_accept_received_amount' );
		$accept_at    = (int) self::meta_string( $order, '_usdtpay_accept_at' );
		if ( 'paid_manual' === $state && '' !== $accept_total
			&& 2 !== self::amount_compare( $accept_total, '0' )
			&& self::amount_compare( $accept_total, '0' ) > 0 ) {
			$accept_network = self::meta_string( $order, '_usdtpay_accept_network' );
			if ( null === USDTPay_Networks::get( $accept_network ) ) {
				$accept_network = $network;
			}
			$accept_txid = $primary;
			// A displaced follow primary restored over the primary meta
			// (no-payment) never reaches here: accept_total is empty then.
			if ( '' !== $accept_txid && null !== USDTPay_Networks::get( $accept_network ) ) {
				$owner = self::claim_owner_cached( $accept_network, $accept_txid );
				if ( 0 === $owner || $owner === $order_id ) {
					// Increment by identity, not detection time: a
					// payment detected after acceptance may be the
					// very money the asserted total already included.
					// Marked floors list the included identities;
					// unmarked legacy counts every settled payment as
					// prior (fail toward a smaller increment, never a
					// duplicated total). Genuine post-acceptance money
					// is added back by the marked floor below.
					$included = self::floor_included_identities( $order );
					$prior = '0';
					foreach ( $payments as $key => $payment ) {
						if ( '' !== $payment['amount']
							&& ( null === $included || isset( $included[ $key ] ) ) ) {
							$prior = self::amount_add( $prior, $payment['amount'] );
						}
					}
					$increment = '' !== $prior && self::amount_compare( $accept_total, $prior ) > 0
						? self::amount_subtract( $accept_total, $prior ) : '';
					$add( $accept_network, $accept_txid, $increment, 'accepted_manual', 'accepted_payment', 'final', $accept_at );
				}
			}
		}
		return $payments;
	}

	/**
	 * Detected/pending money that is NOT settled here and must stay in
	 * follow-up (never claimed blind, never counted): mismatch, second,
	 * incoherent, reserved/replay linked exacts and pending seconds.
	 */
	private static function unlinked_payments( $order ) {
		$entries = array();
		$seen    = array();
		$settled = self::payment_evidence( $order );
		$push = static function ( $network, $txid, $amount, $kind, $at = 0 ) use ( &$entries, &$seen, $settled ) {
			$normalized = USDTPay_Validator::normalize_txid( (string) $txid, (string) $network );
			if ( '' === $normalized || null === USDTPay_Networks::get( $network ) ) {
				return;
			}
			$key = $network . '|' . self::canonical_txid_key( $normalized );
			if ( isset( $seen[ $key ] ) || isset( $settled[ $key ] ) ) {
				return;
			}
			$seen[ $key ] = true;
			$entries[] = array(
				'network' => $network,
				'txid'    => $normalized,
				'amount'  => (string) $amount,
				'kind'    => (string) $kind,
				'at'      => (int) $at,
			);
		};
		foreach ( self::detected_pairs_list( $order ) as $pair ) {
			if ( $pair['linked'] ) {
				$owner = self::claim_owner_cached( $pair['network'], $pair['txid'] );
				if ( $owner === (int) $order->get_id() ) {
					continue; // Owned here (settled, or pending/low-conf): never follow as if foreign.
				}
				$reserved_amount = '' !== $pair['amount'] ? $pair['amount']
					: self::meta_string( $order, '_usdtpay_expected_amount' );
				$kind = $owner > 0 && $owner !== (int) $order->get_id() ? 'replay_detected'
					: ( self::amount_reserved_by_other( $order, $pair['network'], $reserved_amount ) ? 'reserved' : $pair['kind'] );
				$push( $pair['network'], $pair['txid'], $pair['amount'], '' !== $kind ? $kind : 'wrong_network', $pair['at'] );
			} else {
				$push( $pair['network'], $pair['txid'], $pair['amount'], '' !== $pair['kind'] ? $pair['kind'] : 'amount_mismatch', $pair['at'] );
			}
		}
		foreach ( self::second_entries( $order ) as $entry ) {
			if ( 'pending' === $entry['state'] ) {
				$push( $entry['network'], $entry['txid'], $entry['amount'], 'pending_second', $entry['at'] );
			}
		}
		foreach ( self::follow_entries( $order ) as $entry ) {
			$push( $entry['network'], $entry['txid'], $entry['amount'], $entry['kind'], $entry['at'] );
		}
		return $entries;
	}

	/**
	 * Total SETTLED received amount ('' when unknown, '0' when known
	 * none). Floors: manual-accept asserted total plus settled money
	 * after acceptance, automatic-partials scalar (list eviction) and
	 * exact-paid received scalar. Mismatch/pending/replay never floor.
	 */
	/**
	 * Identities a marked floor already includes, or null when the
	 * floor is unmarked legacy (no identity list was stored).
	 * Written on acceptance: every settled identity at acceptance
	 * plus the accepted TXID, so later-detected copies of the same
	 * money are never added twice and genuine later money is.
	 *
	 * @return array<string,bool>|null
	 */
	private static function floor_included_identities( $order ) {
		$raw = self::meta_string( $order, '_usdtpay_accept_included_txids' );
		if ( '' === $raw ) {
			return null;
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return null;
		}
		$set = array();
		foreach ( $decoded as $identity ) {
			if ( is_string( $identity ) && false !== strpos( $identity, '|' ) ) {
				$set[ $identity ] = true;
			}
		}
		return $set;
	}

	/** Identities of partials evicted from the list by an admin rewrite. */
	private static function partial_archived_identities( $order ) {
		$set = array();
		$raw = self::meta_string( $order, '_usdtpay_partial_archived_txids' );
		$decoded = '' !== $raw ? json_decode( $raw, true ) : null;
		if ( is_array( $decoded ) ) {
			foreach ( $decoded as $identity ) {
				if ( is_string( $identity ) && false !== strpos( $identity, '|' ) ) {
					$set[ $identity ] = true;
				}
			}
		}
		foreach ( self::partial_entries( $order ) as $entry ) {
			$set[ self::txid_identity_key( $entry['network'], $entry['txid'] ) ] = true;
		}
		return $set;
	}

	/**
	 * Whether a scalar floor is bound to THIS order by claim.
	 * A clone copies paid_at/date_paid and every scalar floor, but
	 * the claim ledger still belongs to the original: when the
	 * floor's identities are claimed by another order (and none by
	 * this one) the floor must not raise this order's refund cap.
	 * Legacy unclaimed identities keep counting (pre-claim orders),
	 * as does any floor with an identity claimed here.
	 *
	 * @param array $identities Identity keys network|canonical-txid.
	 */
	private static function floor_bound( $order, $identities ) {
		$identities = array_filter( (array) $identities, 'is_string' );
		if ( array() === $identities ) {
			return false;
		}
		$order_id = (int) $order->get_id();
		$foreign  = false;
		foreach ( $identities as $identity ) {
			$pos = strpos( $identity, '|' );
			if ( false === $pos ) {
				continue;
			}
			$owner = self::claim_owner_cached( substr( $identity, 0, $pos ), substr( $identity, $pos + 1 ) );
			if ( $owner === $order_id ) {
				return true;
			}
			if ( $owner > 0 ) {
				$foreign = true;
			}
		}
		return ! $foreign;
	}

	private static function total_received_amount( $order ) {
		if ( self::detected_evidence_error( $order ) ) {
			return '';
		}
		$evidence = self::payment_evidence( $order );
		// Settled money of unknown amount makes the total unknown,
		// never a partial sum presented as the whole.
		foreach ( $evidence as $payment ) {
			if ( '' === $payment['amount']
				&& in_array( $payment['source'], array( 'partial', 'second_payment', 'detected', 'history' ), true ) ) {
				return '';
			}
		}
		$total    = '';
		foreach ( $evidence as $payment ) {
			if ( '' !== $payment['amount'] && self::amount_compare( $payment['amount'], '0' ) > 0 ) {
				$total = '' === $total ? $payment['amount'] : self::amount_add( $total, $payment['amount'] );
			}
		}
		$state    = self::meta_string( $order, '_usdtpay_status' );
		$included = self::floor_included_identities( $order );
		$partial_ids = self::partial_archived_identities( $order );
		// Money a floor may add on top: settled evidence whose
		// identity the floor does NOT already include. Unmarked
		// legacy floors add nothing by identity (the scalar itself
		// is the candidate; evidence sum may still exceed it) --
		// detection time never proves a payment is new money.
		$floor_additions = static function ( $sources ) use ( $evidence, $included, $partial_ids ) {
			if ( null === $included ) {
				return '0';
			}
			$sum = '0';
			foreach ( $evidence as $key => $payment ) {
				if ( '' === $payment['amount'] || isset( $included[ $key ] )
					|| ! in_array( $payment['source'], $sources, true ) ) {
					continue;
				}
				$sum = self::amount_add( $sum, $payment['amount'] );
			}
			return $sum;
		};
		$raise = static function ( $candidate ) use ( &$total ) {
			if ( '' !== $candidate && self::amount_compare( $candidate, '0' ) > 0
				&& ( '' === $total || self::amount_compare( $candidate, $total ) > 0 ) ) {
				$total = $candidate;
			}
		};
		$accept_total = self::meta_string( $order, '_usdtpay_accept_received_amount' );
		$accept_ids   = null !== $included ? array_keys( $included ) : array();
		if ( array() === $accept_ids ) {
			$accept_net = self::meta_string( $order, '_usdtpay_accept_network' );
			if ( null === USDTPay_Networks::get( $accept_net ) ) {
				$accept_net = self::meta_string( $order, '_usdtpay_network' );
			}
			$accept_txid = self::meta_string( $order, '_usdtpay_txid' );
			if ( '' !== $accept_txid && null !== USDTPay_Networks::get( $accept_net ) ) {
				$accept_ids[] = self::txid_identity_key( $accept_net, $accept_txid );
			}
		}
		if ( '' !== $accept_total && 2 !== self::amount_compare( $accept_total, '0' )
			&& self::amount_compare( $accept_total, '0' ) > 0
			&& self::floor_bound( $order, $accept_ids )
			&& in_array( $state, array( 'paid_manual', 'underpaid' ), true ) ) {
			$add = $floor_additions( array( 'second_payment', 'detected', 'history', 'partial' ) );
			$raise( '' !== $add ? self::amount_add( $accept_total, $add ) : $accept_total );
		}
		// Legacy accepted-partial scalar alone (no list entry, no
		// accept_received_amount): the scalar is the floor. With a
		// marked identity list, genuine later money adds by identity;
		// the listed increment itself is already inside the scalar.
		$accepted_partial = self::meta_string( $order, '_usdtpay_accepted_partial_total' );
		if ( '' !== $accepted_partial && 2 !== self::amount_compare( $accepted_partial, '0' )
			&& self::amount_compare( $accepted_partial, '0' ) > 0
			&& '1' !== self::meta_string( $order, '_usdtpay_accept_no_payment' )
			&& self::floor_bound( $order, array() !== $accept_ids ? $accept_ids : array_keys( $partial_ids ) )
			&& in_array( $state, array( 'paid_manual', 'underpaid' ), true ) ) {
			$add = $floor_additions( array( 'second_payment', 'detected', 'history' ) );
			$raise( '' !== $add ? self::amount_add( $accepted_partial, $add ) : $accepted_partial );
		}
		// Automatic partials scalar survives list capping/eviction.
		// It already includes every listed/archived partial identity,
		// so only non-partial money outside those identities may add,
		// and only final second payments add unmarked (a detected/
		// history copy may be an evicted partial reappearing).
		$network = self::meta_string( $order, '_usdtpay_network' );
		$partials_scalar = self::units_amount( self::meta_string( $order, '_usdtpay_partials_total_base_units' ), $network );
		if ( '' !== $partials_scalar && self::amount_compare( $partials_scalar, '0' ) > 0
			&& self::floor_bound( $order, array_keys( $partial_ids ) ) ) {
			$add = '0';
			foreach ( $evidence as $key => $payment ) {
				if ( '' === $payment['amount'] || isset( $partial_ids[ $key ] )
					|| 'partial' === $payment['source']
					|| 'primary' === $payment['source']
					|| 'accepted_manual' === $payment['source'] ) {
					continue;
				}
				if ( null === $included && 'second_payment' !== $payment['source'] ) {
					continue;
				}
				if ( null !== $included && isset( $included[ $key ] ) ) {
					continue;
				}
				$add = self::amount_add( $add, $payment['amount'] );
			}
			$raise( '' !== $add ? self::amount_add( $partials_scalar, $add ) : $partials_scalar );
		}
		if ( 'paid' === $state ) {
			$received = self::units_amount( self::meta_string( $order, '_usdtpay_received_base_units' ), $network );
			$primary_id = '' !== self::meta_string( $order, '_usdtpay_txid' ) && null !== USDTPay_Networks::get( $network )
				? array( self::txid_identity_key( $network, self::meta_string( $order, '_usdtpay_txid' ) ) )
				: array_keys( $partial_ids );
			if ( '' !== $received && self::amount_compare( $received, '0' ) > 0
				&& self::floor_bound( $order, $primary_id ) ) {
				// Exact-paid cumulative plus final seconds that are
				// not a listed/archived partial identity reappearing.
				$with_seconds = $received;
				foreach ( $evidence as $key => $payment ) {
					if ( 'second_payment' === $payment['source'] && '' !== $payment['amount']
						&& ! isset( $partial_ids[ $key ] ) ) {
						$with_seconds = self::amount_add( $with_seconds, $payment['amount'] );
					}
				}
				$raise( $with_seconds );
				$raise( $received );
			}
		}
		if ( '' === $total
			&& ( '1' === self::meta_string( $order, '_usdtpay_accept_no_payment' )
				|| 'paid_test' === $state ) ) {
			return '0'; // Known none, unless settled real money above said otherwise.
		}
		return $total;
	}

	/**
	 * Refund records list (legacy scalar synthesized as first record).
	 * Preserves external_funds, void and pending_record state.
	 */
	private static function refund_records( $order ) {
		$records = array();
		list( $list ) = self::raw_meta_list( $order, '_usdtpay_refund_records' );
		foreach ( $list as $entry ) {
			if ( is_array( $entry ) && isset( $entry['txid'] ) && is_string( $entry['txid'] ) && '' !== $entry['txid'] ) {
				$records[] = array(
					'txid'           => $entry['txid'],
					'network'        => isset( $entry['network'] ) && is_string( $entry['network'] ) ? $entry['network'] : '',
					'amount'         => isset( $entry['amount'] ) && is_scalar( $entry['amount'] ) ? (string) $entry['amount'] : '',
					'address'        => isset( $entry['address'] ) && is_string( $entry['address'] ) ? $entry['address'] : '',
					'at'             => isset( $entry['at'] ) ? (int) $entry['at'] : 0,
					'by'             => isset( $entry['by'] ) && is_string( $entry['by'] ) ? $entry['by'] : '',
					'verified'       => false, // No on-chain refund verification exists; a stored/forged flag is never honoured.
					'external_funds' => ! empty( $entry['external_funds'] ),
					'state'          => isset( $entry['state'] ) && is_string( $entry['state'] ) ? $entry['state'] : 'recorded',
					'voided'         => ! empty( $entry['voided'] ) || ( isset( $entry['state'] ) && 'voided' === $entry['state'] ),
					'voided_at'      => isset( $entry['voided_at'] ) ? (int) $entry['voided_at'] : 0,
					'voided_by'      => isset( $entry['voided_by'] ) && is_string( $entry['voided_by'] ) ? $entry['voided_by'] : '',
					'void_reason'    => isset( $entry['void_reason'] ) && is_string( $entry['void_reason'] ) ? $entry['void_reason'] : '',
				);
			}
		}
		if ( array() === $records ) {
			$txid = self::meta_string( $order, '_usdtpay_refund_txid' );
			if ( '' !== $txid ) {
				$records[] = array(
					'txid'           => $txid,
					'network'        => self::meta_string( $order, '_usdtpay_refund_network' ),
					'amount'         => self::meta_string( $order, '_usdtpay_refund_amount' ),
					'address'        => self::meta_string( $order, '_usdtpay_refund_address' ),
					'at'             => (int) self::meta_string( $order, '_usdtpay_refund_at' ),
					'by'             => self::meta_string( $order, '_usdtpay_refund_by' ),
					'verified'       => false, // See above: never honoured from meta.
					'external_funds' => '1' === self::meta_string( $order, '_usdtpay_refund_external_funds' ),
					'state'          => 'recorded',
					'voided'         => false,
					'voided_at'      => 0,
					'voided_by'      => '',
					'void_reason'    => '',
				);
			}
		}
		return $records;
	}

	/** Archived refund totals (records evicted by the 100-record cap). */
	private static function refund_archived( $order ) {
		$count = (int) self::meta_string( $order, '_usdtpay_refund_archived_count' );
		$voided_count = (int) self::meta_string( $order, '_usdtpay_refund_archived_voided_count' );
		$total = self::meta_string( $order, '_usdtpay_refund_archived_total' );
		$voided_total = self::meta_string( $order, '_usdtpay_refund_archived_voided_total' );
		return array(
			// '' with a positive count is malformed/unknown; no
			// archive at all is a known zero.
			'total'        => '' === $total && 0 === $count ? '0' : $total,
			'count'        => $count,
			'voided_total' => '' === $voided_total && 0 === $voided_count ? '0' : $voided_total,
			'voided_count' => $voided_count,
		);
	}

	/**
	 * Cumulative recorded refund amount, or '' when unknown (legacy
	 * record without a parseable amount, conflicting duplicates or a
	 * malformed archived total must never read as zero and free the cap).
	 * Voided records are excluded; pending_record records RESERVE cap
	 * (a crash before activation must not let a second refund spend
	 * the same balance); duplicates of the same TXID count once.
	 */
	private static function refunded_total( $order ) {
		$archived = self::refund_archived( $order );
		$total    = '0';
		if ( '' !== $archived['total'] ) {
			if ( 2 === self::amount_compare( $archived['total'], '0' ) ) {
				return '';
			}
			$total = $archived['total'];
		}
		$seen = array();
		foreach ( self::refund_records( $order ) as $record ) {
			if ( $record['voided'] ) {
				continue;
			}
			$key = self::txid_identity_key( $record['network'], $record['txid'] );
			if ( isset( $seen[ $key ] ) ) {
				if ( $seen[ $key ] !== $record['amount'] ) {
					return ''; // Conflicting duplicates: unknown, fail closed.
				}
				continue;
			}
			$seen[ $key ] = $record['amount'];
			if ( '' === $record['amount'] || 2 === self::amount_compare( $record['amount'], '0' )
				|| self::amount_compare( $record['amount'], '0' ) <= 0 ) {
				return '';
			}
			$sum = self::amount_add( $total, $record['amount'] );
			if ( '' === $sum ) {
				return '';
			}
			$total = $sum;
		}
		return $total;
	}

	/** Remaining refundable ('' when received or refunded is unknown). */
	private static function remaining_refundable( $order ) {
		$total    = self::total_received_amount( $order );
		$refunded = self::refunded_total( $order );
		if ( '' === $total || '' === $refunded ) {
			return '';
		}
		$remaining = self::amount_subtract( $total, $refunded );
		return '' === $remaining ? '0' : $remaining;
	}

	/**
	 * External-funds allowance: expected amount minus already refunded,
	 * or the known remaining when that is larger. '' when unknowable.
	 */
	private static function external_refund_allowance( $order ) {
		$refunded = self::refunded_total( $order );
		if ( '' === $refunded ) {
			return '';
		}
		$expected = self::meta_string( $order, '_usdtpay_expected_amount' );
		$allowance = '';
		if ( '' !== $expected && 2 !== self::amount_compare( $expected, '0' ) ) {
			$allowance = self::amount_subtract( $expected, $refunded );
			if ( '' === $allowance ) {
				$allowance = '0';
			}
		}
		$remaining = self::remaining_refundable( $order );
		if ( '' !== $remaining && ( '' === $allowance || self::amount_compare( $remaining, $allowance ) > 0 ) ) {
			$allowance = $remaining;
		}
		return $allowance;
	}

	/**
	 * Shared refund balance model for the list and the order meta box
	 * (zone B): settled total received, recorded refunded total,
	 * remaining refundable, external-funds allowance and the principal
	 * payment network (largest settled amount; order network wins ties).
	 * Amounts are decimal strings; '' means unknown, never zero.
	 *
	 * @param mixed $order Order object.
	 * @return array<string,mixed>
	 */
	public static function refund_balance( $order ) {
		$total     = self::total_received_amount( $order );
		$refunded  = self::refunded_total( $order );
		$remaining = self::remaining_refundable( $order );
		$external  = self::external_refund_allowance( $order );
		$evidence  = self::payment_evidence( $order );
		$evidence_error = self::detected_evidence_error( $order );
		// Settled partials under the SAME definition the accept path,
		// the reconciliation list and the CSV use (payment_evidence:
		// settled, amount > 0, not owned by another order), so the
		// order metabox never shows a divergent partial sum. Unknown
		// ('') when the evidence itself is unreadable/conflicting.
		$settled_partials_total = $evidence_error ? '' : '0';
		$settled_partials_count = 0;
		foreach ( $evidence as $payment ) {
			if ( 'partial' === $payment['source'] && '' !== $payment['amount']
				&& self::amount_compare( $payment['amount'], '0' ) > 0 ) {
				++$settled_partials_count;
				if ( '' !== $settled_partials_total ) {
					$settled_partials_total = self::amount_add( $settled_partials_total, $payment['amount'] );
				}
			}
		}
		$by_network = array();
		foreach ( $evidence as $payment ) {
			if ( '' !== $payment['amount'] && self::amount_compare( $payment['amount'], '0' ) > 0 ) {
				$by_network[ $payment['network'] ] = isset( $by_network[ $payment['network'] ] )
					? self::amount_add( $by_network[ $payment['network'] ], $payment['amount'] )
					: $payment['amount'];
			}
		}
		$order_network = self::meta_string( $order, '_usdtpay_network' );
		$principal     = '';
		$best          = '';
		foreach ( $by_network as $network_id => $amount ) {
			if ( '' === $best || self::amount_compare( $amount, $best ) > 0
				|| ( 0 === self::amount_compare( $amount, $best ) && $network_id === $order_network ) ) {
				$best      = $amount;
				$principal = $network_id;
			}
		}
		if ( '' === $principal ) {
			$detected = self::meta_string( $order, '_usdtpay_detected_network' );
			$principal = '' !== $total && self::amount_compare( $total, '0' ) > 0
				&& null !== USDTPay_Networks::get( $detected ) && '' === $order_network
				? $detected : $order_network;
		}
		$records = self::refund_records( $order );
		$active  = 0;
		foreach ( $records as $record ) {
			if ( ! $record['voided'] && 'pending_record' !== $record['state'] ) {
				++$active;
			}
		}
		$legacy_unclaimed = array();
		foreach ( $evidence as $key => $payment ) {
			if ( ! empty( $payment['legacy_unclaimed'] ) ) {
				$legacy_unclaimed[] = $key;
			}
		}
		return array(
			'evidence_error'       => $evidence_error,
			'settled_partials_total' => $settled_partials_total,
			'settled_partials_count' => $settled_partials_count,
			'legacy_unclaimed_partials' => $legacy_unclaimed,
			'refund_records_overflow' => (int) self::meta_string( $order, '_usdtpay_refund_records_overflow' ),
			'total_received'       => $total,
			'received'             => $total,
			'refunded_total'       => $refunded,
			'refunded'             => $refunded,
			'remaining_refundable' => $remaining,
			'remaining'            => $remaining,
			'external_remaining'   => $external,
			'external_allowance'   => $external,
			'network'              => $principal,
			'principal_network'    => $principal,
			'default_network'      => $principal,
			'has_known_funds'      => '' !== $total && self::amount_compare( $total, '0' ) > 0,
			'records_count'        => count( $records ),
			'active_records_count' => $active,
			'archived'             => self::refund_archived( $order ),
		);
	}

	/**
	 * Reusable-link warning shown next to every issued refund wallet
	 * link (panel and order meta box) and returned by the AJAX issuer
	 * (z2 / 08-9): the URI neither expires nor reserves balance.
	 *
	 * @return string
	 */
	public static function refund_link_warning() {
		return __( 'This wallet link does not expire and does not reserve the refundable balance: opening it again can send the same refund twice. Use it once, then record the refund TXID; if you already sent this refund, do not open the link again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
	}

	/**
	 * Label for one refund record, identical on every surface.
	 *
	 * @param array $record Normalized refund record.
	 * @return string
	 */
	public static function refund_record_label( $record ) {
		if ( ! empty( $record['voided'] ) ) {
			return __( 'Refund VOIDED (not counted; claim kept):', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		if ( isset( $record['state'] ) && 'pending_record' === $record['state'] ) {
			return __( 'Refund pending record (reserves refundable balance until activated or voided):', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		return __( 'Refund recorded (not verified on-chain):', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
	}

	/**
	 * Shared refund UI state for the reconciliation panel and the
	 * order meta box (z2 / 08-2 + 08-4): one definition of block
	 * reason, pending records, archived totals and whether a new
	 * refund can be recorded, so the two surfaces cannot diverge
	 * (the meta box used to offer a form the server then rejected
	 * for paid_test/evidence-error orders, and both surfaces called
	 * a pending_record that reserved the whole balance "fully
	 * refunded" with no way to resume it).
	 *
	 * A pending_record is detected BEFORE "fully refunded": it
	 * reserves cap, so remaining/external can both read 0 while the
	 * exact re-submit that activates it is still owed. fully_refunded
	 * therefore requires no pending record.
	 *
	 * @param mixed      $order   Order object.
	 * @param array|null $balance Precomputed refund_balance(), if any.
	 * @param array|null $records Precomputed refund_records(), if any.
	 * @return array<string,mixed>
	 */
	public static function refund_ui_state( $order, $balance = null, $records = null ) {
		$balance = is_array( $balance ) ? $balance : self::refund_balance( $order );
		$records = is_array( $records ) ? $records : self::refund_records( $order );
		$pending = array();
		foreach ( $records as $record ) {
			if ( empty( $record['voided'] ) && isset( $record['state'] )
				&& 'pending_record' === $record['state'] ) {
				$pending[] = $record;
			}
		}
		$remaining = isset( $balance['remaining_refundable'] ) ? (string) $balance['remaining_refundable'] : '';
		$external  = isset( $balance['external_remaining'] ) ? (string) $balance['external_remaining'] : '';
		$refunded  = isset( $balance['refunded_total'] ) ? (string) $balance['refunded_total'] : '';
		$block     = self::refund_block_reason( $order, $balance );
		$can_record_new = '' === $block
			&& ( ( '' !== $remaining && self::amount_compare( $remaining, '0' ) > 0 )
				|| ( '' !== $external && self::amount_compare( $external, '0' ) > 0 ) );
		return array(
			'balance'         => $balance,
			'records'         => $records,
			'pending_records' => $pending,
			'has_pending'     => array() !== $pending,
			'archived'        => isset( $balance['archived'] ) && is_array( $balance['archived'] )
				? $balance['archived'] : self::refund_archived( $order ),
			'block_reason'    => $block,
			'evidence_error'  => ! empty( $balance['evidence_error'] ),
			'remaining'       => $remaining,
			'external'        => $external,
			'refunded_total'  => $refunded,
			'can_record_new'  => $can_record_new,
			'fully_refunded'  => '' === $block && array() === $pending
				&& '' !== $refunded && self::amount_compare( $refunded, '0' ) > 0
				&& ! $can_record_new,
		);
	}

	/**
	 * Exact re-submit form(s) for pending_record refunds (z2 / 08-2).
	 * The server already resumes a pending record on an exact
	 * re-submit; this is the missing UI exit when the pending record
	 * reserves the whole balance and no new-refund form is offered.
	 * Fields are prefilled exactly as stored (hidden: editing them
	 * would only produce the different-details rejection) and post
	 * to the same refund_record action with the same nonce.
	 *
	 * @param mixed      $order          Order object.
	 * @param array|null $return_context Panel return fields
	 *                                   (status,state,search,order,page)
	 *                                   or null on the order screen.
	 */
	public static function render_pending_refund_resume_forms( $order, $return_context = null ) {
		$state = self::refund_ui_state( $order );
		if ( ! $state['has_pending'] || '' !== $state['block_reason'] ) {
			return;
		}
		foreach ( $state['pending_records'] as $record ) {
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline" data-usdtpay-confirm="<?php echo esc_attr( __( 'Resume recording this exact refund? It does not send any funds; it only finishes recording a refund already sent from your own wallet.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ); ?>">
				<input type="hidden" name="action" value="usdtpay_admin_action">
				<input type="hidden" name="usdtpay_action" value="refund_record">
				<input type="hidden" name="order_id" value="<?php echo esc_attr( $order->get_id() ); ?>">
				<?php wp_nonce_field( self::nonce_action( 'refund_record', $order->get_id() ) ); ?>
				<?php if ( is_array( $return_context ) ) { self::return_fields( $return_context[0], $return_context[1], $return_context[2], $return_context[3], $return_context[4] ); } ?>
				<input type="hidden" name="refund_amount" value="<?php echo esc_attr( $record['amount'] ); ?>">
				<input type="hidden" name="refund_address" value="<?php echo esc_attr( $record['address'] ); ?>">
				<input type="hidden" name="refund_network" value="<?php echo esc_attr( $record['network'] ); ?>">
				<input type="hidden" name="refund_txid" value="<?php echo esc_attr( $record['txid'] ); ?>">
				<?php if ( ! empty( $record['external_funds'] ) ) : ?><input type="hidden" name="refund_external_funds_confirm" value="1"><?php endif; ?>
				<p><strong><?php esc_html_e( 'A refund record is pending activation and reserves the refundable balance. It is not fully refunded yet: finish recording the exact refund already sent, do not send another one.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></strong><br>
				<?php printf( /* translators: 1: refund amount, 2: refund network label, 3: refund address, 4: refund txid */ esc_html__( '%1$s USDT on %2$s to %3$s (TXID %4$s)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), esc_html( $record['amount'] ), esc_html( USDTPay_Gateway::network_label( $record['network'] ) ), esc_html( $record['address'] ), esc_html( $record['txid'] ) ); ?><br>
				<button class="button"><?php esc_html_e( 'Resume recording this refund', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></button></p>
			</form>
			<?php
		}
	}

	/**
	 * Owner-vs-token-account verdict via the gateway (zone C contract):
	 * 'token_account' definitive, 'unknown' undecidable, 'ok' fine.
	 * Without the gateway method, solana/ton are 'unknown', never ok.
	 */
	private static function owner_verdict( $network, $address ) {
		if ( ! in_array( $network, array( 'solana', 'ton' ), true ) ) {
			return 'ok';
		}
		// ONE owner cache, owned by the gateway: HMAC-signed verdicts
		// with a request memo. Reading/writing the transient directly
		// here honoured a seeded plain 'ok' the gateway rejects and
		// overwrote its signed entries with plain strings, so the
		// two zones disagreed on the same address.
		if ( class_exists( 'USDTPay_Gateway' )
			&& method_exists( 'USDTPay_Gateway', 'token_account_verdict_cached' ) ) {
			try {
				$verdict = USDTPay_Gateway::token_account_verdict_cached( $network, $address );
			} catch ( Throwable $e ) {
				$verdict = 'unknown';
			}
			return in_array( $verdict, array( 'token_account', 'unknown', 'ok' ), true )
				? $verdict : 'unknown';
		}
		return 'unknown';
	}

	/** All Woo order statuses incl. custom and trash, minus drafts. */
	private static function all_order_statuses() {
		$statuses = array( 'pending', 'on-hold', 'cancelled', 'failed', 'processing', 'completed', 'refunded' );
		if ( function_exists( 'wc_get_order_statuses' ) ) {
			foreach ( array_keys( (array) wc_get_order_statuses() ) as $status ) {
				$status = preg_replace( '/^wc-/', '', (string) $status );
				if ( '' !== $status && ! in_array( $status, array( 'checkout-draft', 'draft', 'auto-draft' ), true )
					&& ! in_array( $status, $statuses, true ) ) {
					$statuses[] = $status;
				}
			}
		}
		if ( ! in_array( 'trash', $statuses, true ) ) {
			$statuses[] = 'trash';
		}
		return $statuses;
	}



	/**
	 * Total received USDT with evidence ('' when unknown, '0' for a
	 * known no-payment acceptance): sum of distinct partial, detected,
	 * second and primary payments, floored by cumulative scalars.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private static function received_amount( $order ) {
		return self::total_received_amount( $order );
	}

	/**
	 * Acquire a main-file lock when available.
	 *
	 * @param string $name    Lock name.
	 * @param int    $timeout Seconds to wait.
	 * @return bool
	 */
	private static function acquire_lock( $name, $timeout = 3 ) {
		return function_exists( 'usdtpay_acquire_lock' )
			? (bool) usdtpay_acquire_lock( $name, $timeout ) : true;
	}

	/**
	 * Release a lock acquired with acquire_lock().
	 *
	 * @param string $name Lock name.
	 */
	private static function release_lock( $name ) {
		if ( function_exists( 'usdtpay_release_lock' ) ) {
			usdtpay_release_lock( $name );
		}
	}

	/**
	 * Fresh copy of an order (re-read inside locks / after verify).
	 *
	 * @param WC_Order $order Fallback order.
	 * @return WC_Order
	 */
	private static function fresh_order( $order ) {
		if ( function_exists( 'usdtpay_fresh_order' ) ) {
			$fresh = usdtpay_fresh_order( $order->get_id(), $order );
			if ( $fresh && is_object( $fresh ) && method_exists( $fresh, 'get_meta' ) ) {
				return $fresh;
			}
		}
		if ( method_exists( $order, 'read_meta_data' ) ) {
			$order->read_meta_data( true );
		}
		return $order;
	}

	/**
	 * Reconciliation URL preserving the list context posted back by the
	 * action forms (filter / page / search / sort), whitelist-validated.
	 *
	 * @param int $order_id Optional row anchor.
	 * @return string
	 */
	private static function return_url( $order_id = 0 ) {
		$args = array( 'page' => 'usdtpay-reconciliation' );
		$status = self::post_string( 'usdtpay_return_status', 32 );
		if ( in_array( $status, self::all_order_statuses(), true ) ) {
			$args['usdtpay_order_status'] = $status;
		}
		$state = self::post_string( 'usdtpay_return_state', 32 );
		if ( 1 === preg_match( '/^[a-z_]+$/', $state ) ) {
			$args['usdtpay_payment_state'] = $state;
		}
		$search = self::post_string( 'usdtpay_return_search', 128 );
		if ( '' !== $search ) {
			$args['usdtpay_search'] = $search;
		}
		$args['usdtpay_order'] = 'DESC' === strtoupper( self::post_string( 'usdtpay_return_order', 8 ) ) ? 'DESC' : 'ASC';
		$page = absint( self::post_string( 'usdtpay_return_page', 8 ) );
		if ( $page > 1 ) {
			$args['usdtpay_page'] = $page;
		}
		$url = add_query_arg( $args, admin_url( 'admin.php' ) );
		return $order_id > 0 ? $url . '#usdtpay-order-' . $order_id : $url;
	}

	/**
	 * Hidden fields carrying the current list context into action forms.
	 *
	 * @param string $status Order-status filter.
	 * @param string $state  Payment-state filter.
	 * @param string $search Search term.
	 * @param string $order  Sort direction.
	 * @param int    $page   Page number.
	 */
	private static function return_fields( $status, $state, $search, $order, $page ) {
		printf(
			'<input type="hidden" name="usdtpay_return_status" value="%s"><input type="hidden" name="usdtpay_return_state" value="%s"><input type="hidden" name="usdtpay_return_search" value="%s"><input type="hidden" name="usdtpay_return_order" value="%s"><input type="hidden" name="usdtpay_return_page" value="%d">',
			esc_attr( $status ),
			esc_attr( $state ),
			esc_attr( $search ),
			esc_attr( $order ),
			absint( $page )
		);
	}

	/**
	 * Read a scalar string from $_GET (arrays become '').
	 *
	 * @param string $key Field name.
	 * @return string
	 */
	private static function get_string( $key, $max_length = 128 ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filters.
		if ( ! isset( $_GET[ $key ] ) || ! is_string( $_GET[ $key ] ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return substr( trim( sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) ), 0, $max_length );
	}

	/**
	 * Nonce action name bound to the action (and order, when relevant).
	 *
	 * @param string $action   Admin action.
	 * @param int    $order_id Order id, 0 for non-order actions.
	 * @return string
	 */
	private static function nonce_action( $action, $order_id = 0 ) {
		return $order_id > 0 ? 'usdtpay_admin_' . $action . '_' . $order_id : 'usdtpay_admin_' . $action;
	}

	/**
	 * Whether an order has actually been paid, regardless of Woo status.
	 *
	 * WooCommerce is_paid() is false again for a real payment whose
	 * final_status is on-hold (manual review), so it must never gate
	 * accept/re-verify/refund or the "Paid" UI on its own. Delegates to
	 * the main file's usdtpay_order_is_paid() when it is loaded; the
	 * fallback mirrors it (paid meta marker, paid-at stamp, is_paid,
	 * date_paid) so this class stays safe if it ever loads first.
	 *
	 * @param mixed $order Order object.
	 * @return bool
	 */
	private static function order_is_paid( $order ) {
		if ( function_exists( 'usdtpay_order_is_paid' ) ) {
			return usdtpay_order_is_paid( $order );
		}
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return false;
		}
		if ( in_array( self::meta_string( $order, '_usdtpay_status' ), array( 'paid', 'paid_manual', 'paid_test' ), true ) ) {
			return true;
		}
		if ( (int) self::meta_string( $order, '_usdtpay_paid_at' ) > 0 ) {
			return true;
		}
		if ( method_exists( $order, 'is_paid' ) && $order->is_paid() ) {
			return true;
		}
		return method_exists( $order, 'get_date_paid' ) && (bool) $order->get_date_paid();
	}

	/**
	 * Stash a one-shot admin notice for the current user.
	 *
	 * @param string   $type    success|error|warning|info.
	 * @param string   $message Headline.
	 * @param string[] $details Optional detail lines.
	 */
	private static function notice( $type, $message, $details = array() ) {
		// A test token must never reach a notice, whatever the caller put
		// in the message/details.
		$details = array_map(
			static function ( $line ) {
				return is_scalar( $line ) ? self::redact_test_tokens( (string) $line ) : $line;
			},
			array_values( (array) $details )
		);
		set_transient(
			'usdtpay_admin_notice_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => self::redact_test_tokens( (string) $message ),
				'details' => $details,
			),
			5 * MINUTE_IN_SECONDS
		);
	}

	/**
	 * Print and clear the stashed notice (admin_notices).
	 */
	public static function render_notice() {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		// Only consume (delete) the notice on a surface that can show
		// it: the reconciliation page or an order edit screen (legacy
		// post.php?action=edit&post=N, HPOS
		// admin.php?page=wc-orders&action=edit&id=N). Actions taken
		// from the order meta box redirect back to the order, so a
		// panel-only notice was invisible there and surfaced stale
		// in the panel minutes later (z2 / 08-5), inviting retries.
		// Any other admin URL must not steal it before the merchant
		// sees it; whichever of the two surfaces is visited first
		// consumes it exactly once.
		$page   = self::get_string( 'page', 64 );
		$action = self::get_string( 'action', 32 );
		$is_order_screen = 'edit' === $action
			&& ( ( '' === $page && absint( self::get_string( 'post', 20 ) ) > 0 )
				|| ( 'wc-orders' === $page && absint( self::get_string( 'id', 20 ) ) > 0 ) );
		if ( 'usdtpay-reconciliation' !== $page && ! $is_order_screen ) {
			return;
		}
		$notice = get_transient( 'usdtpay_admin_notice_' . get_current_user_id() );
		if ( ! is_array( $notice ) || ! isset( $notice['message'] ) || ! is_string( $notice['message'] ) || '' === $notice['message'] ) {
			return;
		}
		delete_transient( 'usdtpay_admin_notice_' . get_current_user_id() );
		$type = isset( $notice['type'] ) && in_array( $notice['type'], array( 'success', 'error', 'warning', 'info' ), true ) ? $notice['type'] : 'info';
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $notice['message'] ) . '</p>';
		if ( ! empty( $notice['details'] ) && is_array( $notice['details'] ) ) {
			echo '<ul style="list-style:disc;margin-inline-start:20px">';
			foreach ( array_slice( $notice['details'], 0, 20 ) as $line ) {
				if ( is_scalar( $line ) ) {
					echo '<li>' . esc_html( (string) $line ) . '</li>';
				}
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	/**
	 * Audit log line (WooCommerce logger when available).
	 *
	 * @param string $message Message (already contains actor where relevant).
	 */
	private static function log( $message ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->info( self::redact_test_tokens( (string) $message ), array( 'source' => 'usdtpay-admin' ) );
		}
	}

	/**
	 * "login (#id)" for the current user, for notes/logs.
	 *
	 * @return string
	 */
	private static function actor() {
		$user = wp_get_current_user();
		return $user && $user->ID ? $user->user_login . ' (#' . $user->ID . ')' : 'unknown';
	}

	/**
	 * Redirect back to the reconciliation page (optionally a given URL).
	 *
	 * @param string $url Destination; defaults to the reconciliation page.
	 */
	private static function redirect( $url = '' ) {
		wp_safe_redirect( '' !== $url ? $url : admin_url( 'admin.php?page=usdtpay-reconciliation' ) );
		exit;
	}

	/**
	 * Which order owns the anti-replay claim for (network, txid), if any.
	 *
	 * @param string $network Network id.
	 * @param string $txid    Normalized txid.
	 * @return int Order id, 0 when unclaimed.
	 */
	private static function claim_owner( $network, $txid ) {
		global $wpdb;
		if ( '' === $network || '' === $txid || ! isset( $wpdb ) ) {
			return 0;
		}
		$table = function_exists( 'usdtpay_table_name' ) ? usdtpay_table_name() : $wpdb->prefix . 'usdtpay_txids';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom anti-replay table, prepared query.
		$owner = $wpdb->get_var( $wpdb->prepare( "SELECT order_id FROM {$table} WHERE network = %s AND txid = %s", $network, $txid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		return null === $owner ? 0 : (int) $owner;
	}

	/**
	 * Networks with a valid configured address (constant wins, like the gateway).
	 *
	 * @return array<string,string> network id => address
	 */
	private static function configured_networks() {
		$networks = array();
		if ( defined( 'USDTPAY_ADDRESSES' ) ) {
			// Fail closed like the gateway: a malformed (non-array)
			// constant means NO network is configured; never fall back
			// to database addresses (ghost networks in health/import).
			if ( ! is_array( USDTPAY_ADDRESSES ) ) {
				return $networks;
			}
			foreach ( USDTPAY_ADDRESSES as $network_id => $address ) {
				if ( is_string( $network_id ) && is_string( $address ) && USDTPay_Networks::is_valid_address( $network_id, trim( $address ) ) ) {
					$networks[ $network_id ] = trim( $address );
				}
			}
			return $networks;
		}
		$settings = get_option( 'woocommerce_usdtpay_settings', array() );
		if ( ! is_array( $settings ) ) {
			return $networks;
		}
		foreach ( array_keys( USDTPay_Networks::all() ) as $network_id ) {
			$address = isset( $settings[ $network_id . '_address' ] ) && is_string( $settings[ $network_id . '_address' ] )
				? trim( $settings[ $network_id . '_address' ] ) : '';
			if ( '' !== $address && USDTPay_Networks::is_valid_address( $network_id, $address ) ) {
				$networks[ $network_id ] = $address;
			}
		}
		return $networks;
	}

	/** Configured address for one network, '' when none. */
	private static function configured_address( $network_id ) {
		$configured = self::configured_networks();
		return isset( $configured[ $network_id ] ) ? $configured[ $network_id ] : '';
	}

	/**
	 * Whether a remainder carries a unique sub-cent suffix. A round
	 * remainder (exact multiple of 0.01) is claimed for manual review
	 * and never auto-completes, so admin text must not promise
	 * auto-verification for it. Mirrors the main-plugin rule.
	 *
	 * @param string $amount Decimal amount.
	 * @return bool
	 */
	private static function amount_has_unique_suffix( $amount ) {
		if ( function_exists( 'usdtpay_amount_has_unique_micro_suffix' ) ) {
			return (bool) usdtpay_amount_has_unique_micro_suffix( (string) $amount );
		}
		$amount = trim( (string) $amount );
		if ( 1 !== preg_match( '/^\d+(?:\.(\d+))?$/', $amount, $m ) ) {
			return false;
		}
		$fraction = isset( $m[1] ) ? $m[1] : '';
		return '' !== trim( substr( $fraction, 2 ), '0' );
	}

	/**
	 * Whether wallet addresses are pinned by a wp-config constant, so the
	 * importer must not write the (ignored, later-resurrecting) option.
	 *
	 * @return string '' when importable, else a human-readable reason.
	 */
	private static function import_block_reason() {
		if ( defined( 'USDTPAY_LOCK_ADDRESSES' ) && USDTPAY_LOCK_ADDRESSES ) {
			return __( 'Wallet addresses are locked by the USDTPAY_LOCK_ADDRESSES constant in wp-config.php.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		if ( defined( 'USDTPAY_ADDRESSES' ) && ! is_array( USDTPAY_ADDRESSES ) ) {
			return __( 'USDTPAY_ADDRESSES is defined in wp-config.php but is not an array, so Zorvanx Payment Gateway for USDT is disabled (fail-closed) and importing is blocked. Fix the constant to an array like array( \'trc20\' => \'T...\' ) or remove it, then import.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		if ( defined( 'USDTPAY_ADDRESSES' ) ) {
			return __( 'Wallet addresses are defined by the USDTPAY_ADDRESSES constant in wp-config.php, so importing into settings would have no effect now and could silently take over if the constant is removed. Edit wp-config.php instead.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		return '';
	}

	/* ------------------------------------------------------------------
	 * Reconciliation page
	 * ------------------------------------------------------------------ */

	/**
	 * Searchable forms of an exact TXID search term, or array() when
	 * the term is not a full TXID on any supported network (z2 /
	 * 08-3). A keyword like "second_payment" normalizes nowhere and
	 * must never be searched: the old code always appended the raw
	 * term, so it LIKE-matched the kind field inside evidence JSON,
	 * against its own comment, and $search_invalid was dead.
	 * Forms: every network's normalized form, the bare/0x pair for a
	 * 64-hex hash, TON base64/base64url, and the term itself only
	 * when it did normalize somewhere (a legacy stored spelling of
	 * a real TXID, never a keyword).
	 *
	 * @param string $search_term Raw search term.
	 * @return string[]
	 */
	private static function search_txid_forms( $search_term ) {
		$forms = array();
		foreach ( array_keys( USDTPay_Networks::all() ) as $candidate ) {
			$normalized = USDTPay_Validator::normalize_txid( $search_term, $candidate );
			if ( '' !== $normalized ) {
				$forms[] = $normalized;
			}
		}
		if ( array() === $forms ) {
			return array();
		}
		$bare = self::canonical_txid_key( $search_term );
		if ( 1 === preg_match( '/^[0-9a-f]{64}$/', $bare ) ) {
			$forms[] = $bare;
			$forms[] = '0x' . $bare;
			$raw_bytes = hex2bin( $bare );
			if ( false !== $raw_bytes ) {
				$forms[] = base64_encode( $raw_bytes );
				$forms[] = rtrim( strtr( base64_encode( $raw_bytes ), '+/', '-_' ), '=' );
			}
		}
		$ton_hex = USDTPay_Validator::normalize_txid( $search_term, 'ton' );
		if ( '' !== $ton_hex ) {
			$forms[] = $ton_hex;
			$forms[] = '0x' . $ton_hex;
			$raw_bytes = hex2bin( $ton_hex );
			if ( false !== $raw_bytes ) {
				$forms[] = base64_encode( $raw_bytes );
				$forms[] = rtrim( strtr( base64_encode( $raw_bytes ), '+/', '-_' ), '=' );
			}
		}
		if ( false === strpos( $search_term, '"' ) && false === strpos( $search_term, '\\' ) ) {
			$forms[] = $search_term; // Legacy stored spelling of a real TXID.
		}
		return array_values( array_unique( array_filter( $forms, 'strlen' ) ) );
	}

	/**
	 * Order ids mentioning an exact TXID, via one bounded probe per
	 * clause (single meta key + form, ids only, limit 101) instead
	 * of one meta_query OR with up to ~64 clauses self-joining the
	 * order-meta table (z2 / 08-3, same pattern as
	 * refund_duplicate_elsewhere). Scalar metas match exactly; list
	 * metas LIKE-match with JSON quote boundaries so the whole TXID
	 * must be a stored value, not a substring of one.
	 *
	 * @param string[] $forms    Forms from search_txid_forms().
	 * @param string[] $statuses Order statuses to search.
	 * @return array{ids:int[],truncated:bool,error:bool}
	 */
	private static function search_order_ids_by_txid( $forms, $statuses ) {
		$ids       = array();
		$truncated = false;
		$error     = false;
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array( 'ids' => array(), 'truncated' => false, 'error' => true );
		}
		$clauses = array();
		foreach ( $forms as $form ) {
			foreach ( array( '_usdtpay_txid', '_usdtpay_detected_txid', '_usdtpay_refund_txid', '_usdtpay_last_submitted_txid', '_usdtpay_completion_txid', '_usdtpay_follow_txid', '_usdtpay_follow_retired_txid' ) as $key ) {
				$clauses[] = array( 'key' => $key, 'value' => $form );
			}
			foreach ( array( '_usdtpay_detected_all', '_usdtpay_partial_payments', '_usdtpay_txids_seen', '_usdtpay_refund_records', '_usdtpay_refund_archived_txids', '_usdtpay_refund_archived_voided_txids', '_usdtpay_second_payments', '_usdtpay_follow_payments', '_usdtpay_claim_retry' ) as $key ) {
				$quoted    = '"' . $form . '"';
				$clauses[] = array(
					'key'     => $key,
					'value'   => function_exists( 'esc_like' ) ? esc_like( $quoted ) : $quoted,
					'compare' => 'LIKE',
				);
			}
		}
		foreach ( $clauses as $clause ) {
			try {
				$found = wc_get_orders(
					array(
						'limit'          => 101,
						'status'         => $statuses,
						'payment_method' => 'usdtpay',
						'orderby'        => 'ID',
						'order'          => 'ASC',
						'return'         => 'ids',
						'meta_query'     => array( $clause ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- exact TXID search, one clause per query.
					)
				);
			} catch ( Throwable $e ) {
				$found = null;
			}
			if ( ! is_array( $found ) ) {
				$error = true;
				continue;
			}
			if ( count( $found ) > 100 ) {
				$truncated = true;
			}
			foreach ( $found as $candidate ) {
				$candidate_id = is_object( $candidate ) && method_exists( $candidate, 'get_id' )
					? (int) $candidate->get_id() : (int) $candidate;
				if ( $candidate_id > 0 ) {
					$ids[ $candidate_id ] = true;
				}
			}
		}
		$ids = array_keys( $ids );
		sort( $ids, SORT_NUMERIC );
		return array( 'ids' => $ids, 'truncated' => $truncated, 'error' => $error );
	}

	/**
	 * Render the page: filterable/paginated orders, import, health, export.
	 */
	public static function render() {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 403 );
		}
		$can_manage = current_user_can( 'manage_woocommerce' );

		$page          = max( 1, absint( self::get_string( 'usdtpay_page', 8 ) ) );
		$per_page      = 50;
		$order_status  = self::get_string( 'usdtpay_order_status', 32 );
		$payment_state = self::get_string( 'usdtpay_payment_state', 32 );
		$search        = self::get_string( 'usdtpay_search', 128 );
		$direction_raw = self::get_string( 'usdtpay_order', 8 );
		$direction     = 'DESC' === strtoupper( $direction_raw ) ? 'DESC' : 'ASC';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filters.
		$search_too_long = isset( $_GET['usdtpay_search'] ) && is_string( $_GET['usdtpay_search'] ) && strlen( wp_unslash( $_GET['usdtpay_search'] ) ) > 128; // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- length only; value sanitized in get_string().

		// Paid orders land in processing/completed (or refunded), so those
		// statuses must be reachable; the unfiltered default still shows
		// the reconcilable unpaid set first.
		$status_options = self::all_order_statuses(); // Incl. custom statuses and trash; drafts excluded.
		$default_status = array( 'pending', 'on-hold', 'cancelled', 'failed' );
		$state_options  = array( 'awaiting_payment', 'confirming', 'wrong_network', 'wrong_network_pending', 'overpaid', 'underpaid', 'needs_review', 'failed', 'no_usdt', 'wrong_recipient', 'expired', 'paid', 'paid_manual', 'paid_test' );
		$invalid_filter = ( '' !== $order_status && ! in_array( $order_status, $status_options, true ) )
			|| ( '' !== $payment_state && ! in_array( $payment_state, $state_options, true ) )
			|| ( '' !== $direction_raw && ! in_array( strtoupper( $direction_raw ), array( 'ASC', 'DESC' ), true ) )
			|| $search_too_long;

		// An explicit status wins. Otherwise a paid* state filter or an
		// exact search must see every status (a paid order in processing
		// or a needs_review order later refunded is exactly what
		// reconciliation looks for); only the plain list defaults to the
		// unpaid reconcilable set.
		if ( in_array( $order_status, $status_options, true ) ) {
			$query_status = array( $order_status );
		} elseif ( '' !== $search || '' !== $payment_state ) {
			// Any payment-state filter or search sees every status
			// (custom and trash included): an underpaid order moved to
			// processing must not vanish from its own filter.
			$query_status = $status_options;
		} else {
			$query_status = $default_status;
		}

		$args = array(
			'limit'          => $per_page,
			'page'           => $page,
			'paginate'       => true,
			'status'         => $query_status,
			'payment_method' => 'usdtpay',
			// wc_get_orders() orderby takes a single string, so there
			// is no date+ID composite: ID alone is the total order
			// (creation order), and offset pages cannot repeat or skip
			// rows sharing a creation second.
			'orderby'        => 'ID',
			'order'          => $direction,
		);
		$meta_query = array();
		if ( in_array( $payment_state, $state_options, true ) ) {
			$meta_query[] = array(
				'key'   => '_usdtpay_status',
				'value' => $payment_state,
			);
		}
		$search_term = ltrim( trim( $search ), '#' );
		$search_invalid = false;
		$search_forms = array();
		if ( '' !== $search_term && ctype_digit( $search_term ) ) {
			// post__in, not include: wc_get_orders() ignores 'include'
			// on WooCommerce 11.4/HPOS (verified live, R4-INT-03).
			$args['post__in'] = array( absint( $search_term ) );
		} elseif ( '' !== $search_term ) {
			// Exact TXID only: a fragment or keyword is invalid and
			// runs zero order queries (z2 / 08-3).
			$search_forms = self::search_txid_forms( $search_term );
			$search_invalid = array() === $search_forms;
		}
		if ( array() !== $meta_query ) {
			$args['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin reconciliation filter.
		}

		$can_view_others = current_user_can( 'edit_others_shop_orders' );
		$search_rate_limited = false;
		$search_truncated = false;
		$skip_query = $search_invalid;
		if ( '' !== $search_term && ! $search_invalid ) {
			// Rate limit BEFORE any search probe runs.
			$search_allowed = self::rate_sliding_allows( 'admin_search_user_' . get_current_user_id(), 30 );
			if ( true !== $search_allowed ) {
				$search_rate_limited = true;
				$skip_query = true;
			}
		}
		if ( ! $skip_query && array() !== $search_forms ) {
			$probe = self::search_order_ids_by_txid( $search_forms, $query_status );
			$search_truncated = $probe['truncated'] || $probe['error'];
			if ( $probe['error'] && array() === $probe['ids'] ) {
				$skip_query = true; // Search could not run: say so, show none.
			} else {
				$args['post__in'] = array() !== $probe['ids'] ? $probe['ids'] : array( 0 );
			}
		}
		$result = null;
		$orders = array();
		$total  = 0;
		$pages  = 1;
		if ( ! $skip_query ) {
			$result = function_exists( 'wc_get_orders' ) ? wc_get_orders( $args ) : null;
			$orders = $result && isset( $result->orders ) && is_array( $result->orders ) ? $result->orders : array();
			$total  = $result && isset( $result->total ) ? (int) $result->total : count( $orders );
			$pages  = $result && isset( $result->max_num_pages ) ? max( 1, (int) $result->max_num_pages ) : 1;
			if ( $page > $pages && $can_view_others ) {
				// Clamp an out-of-range page to the last valid one. For a
				// role that cannot see totals, clamping would print the
				// last page number and reveal the count: leave the
				// requested page empty instead.
				$page         = $pages;
				$args['page'] = $page;
				$result       = wc_get_orders( $args );
				$orders       = $result && isset( $result->orders ) && is_array( $result->orders ) ? $result->orders : array();
			}
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'USDT Payments — reconciliation', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></h1>
			<p><?php esc_html_e( 'Unpaid and unmatched USDT orders, oldest first by default so stuck payments surface before new ones. Re-verify a submitted transaction, enter a transaction ID manually, or accept a payment manually (overpaid, wrong network, late) after checking it yourself. Manual acceptance requires the manage_woocommerce capability, a reason, and is recorded in the order notes with TXID and amounts. A TXID already claimed by another order can never be accepted again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></p>
			<?php if ( $invalid_filter ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'One of the filters was not recognized and was ignored.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! empty( $search_invalid ) ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'Search needs an order number or a full exact TXID; fragments and keywords are not searched.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! empty( $search_truncated ) ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'The exact TXID search matched too many orders or could not be completed, so these results may be incomplete.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! $can_view_others ) : ?>
				<p><em><?php esc_html_e( 'Your role can list USDT orders but cannot edit all of them: orders you cannot edit are shown as a single blind placeholder and exact totals are hidden. An exact TXID/order search can still confirm that a matching order exists; no order data is shown.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></em></p>
			<?php endif; ?>
			<?php if ( ! empty( $search_rate_limited ) ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'Too many exact searches in the last minute; wait before searching again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></p></div>
			<?php endif; ?>

			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" style="margin-bottom:12px">
				<input type="hidden" name="page" value="usdtpay-reconciliation">
				<label><?php esc_html_e( 'Order status', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>
					<select name="usdtpay_order_status">
						<option value=""><?php esc_html_e( 'Default: pending/on-hold/cancelled/failed (any filter or search sees all statuses)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></option>
						<?php foreach ( $status_options as $status ) : ?>
							<option value="<?php echo esc_attr( $status ); ?>" <?php selected( $order_status, $status ); ?>><?php echo esc_html( wc_get_order_status_name( $status ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label><?php esc_html_e( 'Payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>
					<select name="usdtpay_payment_state">
						<option value=""><?php echo esc_html( _x( 'All', 'payment state filter', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ); ?></option>
						<?php foreach ( $state_options as $state ) : ?>
							<option value="<?php echo esc_attr( $state ); ?>" <?php selected( $payment_state, $state ); ?>><?php echo esc_html( USDTPay_Gateway::payment_state_label( $state ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label><?php esc_html_e( 'Order # or exact TXID', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>
					<input type="search" name="usdtpay_search" value="<?php echo esc_attr( $search ); ?>" size="24" maxlength="128">
				</label>
				<label><?php esc_html_e( 'Sort', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>
					<select name="usdtpay_order">
						<option value="ASC" <?php selected( $direction, 'ASC' ); ?>><?php esc_html_e( 'Oldest first', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></option>
						<option value="DESC" <?php selected( $direction, 'DESC' ); ?>><?php esc_html_e( 'Newest first', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></option>
					</select>
				</label>
				<button class="button"><?php esc_html_e( 'Filter', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></button>
				<span>
					<?php if ( $can_view_others ) : ?>
						<?php
						printf(
							/* translators: 1: orders shown, 2: total matching */
							esc_html( _n( 'Showing %1$d of %2$d order.', 'Showing %1$d of %2$d orders.', absint( $total ), 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ),
							count( $orders ),
							absint( $total )
						);
						echo ' ';
						printf(
							/* translators: 1: current page, 2: total pages */
							esc_html__( 'Page %1$d of %2$d.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
							absint( $page ),
							absint( $pages )
						);
						?>
					<?php else : ?>
						<?php printf( /* translators: %d: page number */ esc_html__( 'Page %d (exact total hidden for your role).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), absint( $page ) ); ?>
					<?php endif; ?>
				</span>
			</form>

			<table class="widefat striped">
				<thead><tr>
					<th><?php esc_html_e( 'Order', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Status', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Network', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Expected', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Payment state', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'TXID', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Actions', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></th>
				</tr></thead>
				<tbody>
				<?php if ( array() === $orders ) : ?>
					<tr><td colspan="7"><?php esc_html_e( 'No USDT orders match this filter.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></td></tr>
				<?php endif; ?>
				<?php $blind_shown = false; ?>
				<?php foreach ( $orders as $order ) : ?>
					<?php
					if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
						continue;
					}
					if ( ! $can_view_others && ! current_user_can( 'edit_shop_order', $order->get_id() ) ) {
						// Bounded oracle: at most one blind placeholder,
						// no ID, no count of hidden orders.
						if ( $blind_shown ) {
							continue;
						}
						$blind_shown = true;
					}
					// Per-object capability: edit_shop_orders alone does not
					// expose another shop's TXIDs/amounts or action forms.
					$can_edit = current_user_can( 'edit_shop_order', $order->get_id() );
					$network  = $can_edit ? self::meta_string( $order, '_usdtpay_network' ) : '';
					$detected = $can_edit ? self::meta_string( $order, '_usdtpay_detected_network' ) : '';
					$txid     = $can_edit ? self::meta_string( $order, '_usdtpay_txid' ) : '';
					$detected_list  = $can_edit ? self::detected_pairs_list( $order ) : array();
					$partials       = $can_edit ? self::partial_entries( $order ) : array();
					$payments       = $can_edit ? self::payment_evidence( $order ) : array();
					$refund_records = $can_edit ? self::refund_records( $order ) : array();
					$balance        = $can_edit ? self::refund_balance( $order ) : array();
					$remaining_ref  = $can_edit ? $balance['remaining_refundable'] : '';
					$external_ref   = $can_edit ? $balance['external_remaining'] : '';
					$unlinked_list  = $can_edit ? self::unlinked_payments( $order ) : array();
					$no_payment     = $can_edit && '1' === self::meta_string( $order, '_usdtpay_accept_no_payment' );
					// Replay warning covers primary AND every detected pair.
					$owner = 0;
					$owner_txid = '';
					if ( $can_edit ) {
						$candidates = array();
						if ( '' !== $txid ) {
							$candidates[] = array( $network, $txid );
							if ( '' !== $detected && $detected !== $network ) {
								$candidates[] = array( $detected, $txid );
							}
						}
						foreach ( $detected_list as $pair ) {
							$candidates[] = array( $pair['network'], $pair['txid'] );
						}
						foreach ( $candidates as $candidate ) {
							$found = self::claim_owner( $candidate[0], $candidate[1] );
							if ( $found > 0 && $found !== $order->get_id() ) {
								$owner = $found;
								$owner_txid = $candidate[1];
								break;
							}
						}
					}
					$refund_state   = $can_edit ? self::refund_ui_state( $order, $balance, $refund_records ) : array();
					$is_paid        = $can_edit && self::order_is_paid( $order );
					$pay_state      = $can_edit ? self::meta_string( $order, '_usdtpay_status' ) : '';
					?>
					<tr<?php if ( $can_edit ) : ?> id="usdtpay-order-<?php echo esc_attr( $order->get_id() ); ?>"<?php endif; ?>>
						<td><?php if ( $can_edit ) : ?><a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">#<?php echo esc_html( $order->get_id() ); ?></a><?php else : ?>—<?php endif; ?></td>
						<td>
							<?php // Blind placeholder without per-object access: no ID/status/paid/count oracle.
							echo $can_edit ? esc_html( wc_get_order_status_name( $order->get_status() ) ) : '—'; ?>
							<?php if ( $is_paid ) : ?>
								<br><strong><?php esc_html_e( 'Paid', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></strong>
							<?php endif; ?>
						</td>
						<td>
							<?php echo $can_edit ? esc_html( USDTPay_Gateway::network_label( $network ) ) : '—'; ?>
							<?php foreach ( $detected_list as $pair ) : ?>
								<br><?php printf( /* translators: 1: detected network label, 2: amount or empty, 3: kind, 4: linked or follow-up */ esc_html__( 'detected: %1$s %2$s [%3$s, %4$s]', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), esc_html( USDTPay_Gateway::network_label( $pair['network'] ) ), esc_html( '' !== $pair['amount'] ? '(' . $pair['amount'] . ' USDT)' : '' ), esc_html( '' !== $pair['kind'] ? $pair['kind'] : 'legacy' ), esc_html( $pair['linked'] ? __( 'exact linked', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) : __( 'not counted, follow-up', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ) ); ?>
								<br><span style="word-break:break-all"><?php echo esc_html( $pair['txid'] ); ?></span>
							<?php endforeach; ?>
							<?php foreach ( $partials as $partial ) : ?>
								<br><?php printf( /* translators: 1: network label, 2: amount, 3: kind */ esc_html__( 'partial: %1$s %2$s USDT [%3$s]', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), esc_html( USDTPay_Gateway::network_label( $partial['network'] ) ), esc_html( $partial['amount'] ), esc_html( '' !== $partial['kind'] ? $partial['kind'] : 'claimed' ) ); ?>
								<br><span style="word-break:break-all"><?php echo esc_html( $partial['txid'] ); ?></span>
							<?php endforeach; ?>
							<?php foreach ( $unlinked_list as $follow ) : ?>
								<br><?php printf( /* translators: 1: network label, 2: kind */ esc_html__( 'follow-up (not counted/claimed): %1$s [%2$s]', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), esc_html( USDTPay_Gateway::network_label( $follow['network'] ) ), esc_html( $follow['kind'] ) ); ?>
								<br><span style="word-break:break-all"><?php echo esc_html( $follow['txid'] ); ?></span>
							<?php endforeach; ?>
						</td>
						<td><?php echo $can_edit ? esc_html( self::meta_string( $order, '_usdtpay_expected_amount' ) . ' USDT' ) : '—'; ?>
							<?php $received = $can_edit ? self::received_amount( $order ) : ''; ?>
							<?php if ( '' !== $received ) : ?>
								<br><?php printf( /* translators: %s: total received USDT amount */ esc_html__( 'received total: %s USDT', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), esc_html( $received ) ); ?>
							<?php endif; ?>
							<?php if ( $can_edit && '' !== self::meta_string( $order, '_usdtpay_remaining_amount' ) ) : ?>
								<br><?php printf( /* translators: %s: remaining USDT amount */ esc_html__( 'remaining: %s USDT', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), esc_html( self::meta_string( $order, '_usdtpay_remaining_amount' ) ) ); ?>
								<?php if ( ! self::amount_has_unique_suffix( self::meta_string( $order, '_usdtpay_remaining_amount' ) ) ) : ?>
									<br><em><?php esc_html_e( 'Round remainder: an exact payment is claimed for manual review, not auto-completed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></em>
								<?php endif; ?>
							<?php endif; ?>
							<?php if ( $can_edit && ! empty( $balance['evidence_error'] ) ) : ?>
								<br><strong style="color:#b32d2e"><?php esc_html_e( 'Payment evidence unreadable/conflicting: acceptance and refunds are blocked until reviewed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></strong>
							<?php endif; ?>
							<?php if ( $can_edit && ! empty( $balance['legacy_unclaimed_partials'] ) ) : ?>
								<br><em><?php esc_html_e( 'Includes a legacy pre-claim partial (counted here only; claimed on acceptance).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></em>
							<?php endif; ?>
							<?php if ( $can_edit && ! empty( $balance['refund_records_overflow'] ) ) : ?>
								<br><strong style="color:#b32d2e"><?php printf( /* translators: %d: record count */ esc_html__( 'Refund records overflow: %d records kept beyond the archive cap (pending/unreadable); review.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), absint( $balance['refund_records_overflow'] ) ); ?></strong>
							<?php endif; ?>
							<?php if ( $can_edit && array() !== $refund_records ) : ?>
								<br><?php printf( /* translators: 1: refunded total, 2: remaining refundable */ esc_html__( 'refunded: %1$s USDT (not verified on-chain); refundable left: %2$s USDT', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), esc_html( '' !== $balance['refunded_total'] ? $balance['refunded_total'] : '?' ), esc_html( '' !== $remaining_ref ? $remaining_ref : '?' ) ); ?>
							<?php endif; ?>
						</td>
						<td><?php echo $can_edit ? esc_html( USDTPay_Gateway::payment_state_label( $pay_state ) ) : '—'; ?></td>
						<td style="word-break:break-all">
							<?php echo $can_edit ? esc_html( $txid ) : '—'; ?>
							<?php if ( $owner > 0 && $owner !== $order->get_id() ) : ?>
								<br><strong style="color:#b32d2e">
									<?php printf( /* translators: 1: txid, 2: order id that claimed it */ esc_html__( 'TXID %1$s already claimed by order #%2$d — replay, do not accept.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), esc_html( $owner_txid ), absint( $owner ) ); ?>
								</strong>
							<?php endif; ?>
							<?php foreach ( $refund_records as $record ) : ?>
								<br><strong><?php echo esc_html( self::refund_record_label( $record ) ); ?></strong>
								<?php echo esc_html( $record['txid'] ); ?>
								<br><?php printf( /* translators: 1: refund amount, 2: refund network label, 3: refund address */ esc_html__( '%1$s USDT on %2$s to %3$s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), esc_html( $record['amount'] ), esc_html( USDTPay_Gateway::network_label( $record['network'] ) ), esc_html( $record['address'] ) ); ?>
								<?php if ( $record['external_funds'] ) : ?><br><em><?php esc_html_e( 'External funds (received outside this plugin).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></em><?php endif; ?>
								<?php if ( $record['voided'] ) : ?><br><em><?php printf( /* translators: 1: voided by, 2: void reason */ esc_html__( 'Voided by %1$s: %2$s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), esc_html( $record['voided_by'] ), esc_html( $record['void_reason'] ) ); ?></em><?php endif; ?>
							<?php endforeach; ?>
							<?php if ( $can_edit && ( (int) $refund_state['archived']['count'] > 0 || (int) $refund_state['archived']['voided_count'] > 0 ) ) : ?>
								<br><em><?php printf( /* translators: 1: archived refund count, 2: archived refund total, 3: archived voided count, 4: archived voided total */ esc_html__( 'Archived refund records beyond the list cap: %1$d totalling %2$s USDT (%3$d voided, %4$s USDT, not counted).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), absint( $refund_state['archived']['count'] ), esc_html( '' !== $refund_state['archived']['total'] ? $refund_state['archived']['total'] : '?' ), absint( $refund_state['archived']['voided_count'] ), esc_html( '' !== $refund_state['archived']['voided_total'] ? $refund_state['archived']['voided_total'] : '?' ) ); ?></em>
							<?php endif; ?>
						</td>
						<td>
							<?php if ( ! $can_edit ) : ?>
								<em><?php esc_html_e( 'No access to this order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></em>
							<?php elseif ( ! $is_paid ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
								<input type="hidden" name="action" value="usdtpay_admin_action">
								<input type="hidden" name="usdtpay_action" value="reverify">
								<input type="hidden" name="order_id" value="<?php echo esc_attr( $order->get_id() ); ?>">
								<?php wp_nonce_field( self::nonce_action( 'reverify', $order->get_id() ) ); ?>
								<?php self::return_fields( $order_status, $payment_state, $search, $direction, $page ); ?>
								<input type="text" name="usdtpay_txid" placeholder="<?php esc_attr_e( 'TXID (optional)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>" size="18" maxlength="128">
								<button class="button"><?php esc_html_e( 'Verify', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></button>
							</form>
							<?php if ( $can_manage ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline" data-usdtpay-confirm="<?php echo esc_attr( __( 'Mark this order paid manually? Only do this after checking the payment yourself. A TXID claimed by another order will be refused.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ); ?>">
								<input type="hidden" name="action" value="usdtpay_admin_action">
								<input type="hidden" name="usdtpay_action" value="accept">
								<input type="hidden" name="order_id" value="<?php echo esc_attr( $order->get_id() ); ?>">
								<?php wp_nonce_field( self::nonce_action( 'accept', $order->get_id() ) ); ?>
								<?php self::return_fields( $order_status, $payment_state, $search, $direction, $page ); ?>
								<input type="text" name="usdtpay_accept_txid" value="<?php echo esc_attr( $txid ); ?>" placeholder="<?php esc_attr_e( 'TXID', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>" size="18" maxlength="128">
								<select name="usdtpay_detected_network" title="<?php esc_attr_e( 'Network the payment actually arrived on (required for wrong-network payments)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>">
									<option value=""><?php esc_html_e( 'Paid on: order network', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></option>
									<?php foreach ( USDTPay_Networks::all() as $network_id => $config ) : ?>
										<option value="<?php echo esc_attr( $network_id ); ?>" <?php selected( $detected, $network_id ); ?>><?php echo esc_html( $config['label'] ); ?></option>
									<?php endforeach; ?>
								</select>
								<select name="usdtpay_accept_reason" required>
									<option value=""><?php esc_html_e( 'Reason…', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></option>
									<option value="overpaid"><?php esc_html_e( 'Overpaid', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></option>
									<option value="underpaid"><?php esc_html_e( 'Underpaid, difference accepted', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></option>
									<option value="wrong_network"><?php esc_html_e( 'Wrong network', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></option>
									<option value="late"><?php esc_html_e( 'Late payment', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></option>
									<option value="other"><?php esc_html_e( 'Other payment (explain in note)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></option>
									<option value="no_payment"><?php esc_html_e( 'No on-chain payment (goodwill)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></option>
								</select>
								<input type="text" name="usdtpay_received_amount" placeholder="<?php esc_attr_e( 'TOTAL received USDT (all payments)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>" size="10" maxlength="32">
								<input type="text" name="usdtpay_accept_note" placeholder="<?php esc_attr_e( 'Note', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>" size="14" maxlength="500">
								<label><input type="checkbox" name="usdtpay_accept_as_partial" value="1"> <?php esc_html_e( 'Accept as partial payment (order stays unpaid; remaining amount still due)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></label>
								<label><input type="checkbox" name="usdtpay_accept_amount_discrepancy_confirm" value="1"> <?php esc_html_e( 'Total includes money not detected / differs from settled evidence (explain in note)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></label>
								<label><input type="checkbox" name="usdtpay_accept_displace_primary_confirm" value="1"> <?php esc_html_e( 'Stored TXID is not this payment; keep following it (and any unlinked detected payment) as a possible second payment, without claiming it (explain in note)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></label>
								<label><input type="checkbox" name="usdtpay_accept_network_confirm" value="1"> <?php esc_html_e( 'I confirm the payment arrived on the selected network (required when no detected payment backs that network)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></label>
								<label><input type="checkbox" name="usdtpay_accept_no_payment_confirm" value="1"> <?php esc_html_e( 'No payment received', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></label>
								<button class="button"><?php esc_html_e( 'Accept manually', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></button>
							</form>
							<?php endif; ?>
							<?php elseif ( $can_manage && $is_paid && ! empty( $refund_state['can_record_new'] ) ) : ?>
								<?php if ( ! empty( $refund_state['has_pending'] ) ) { self::render_pending_refund_resume_forms( $order, array( $order_status, $payment_state, $search, $direction, $page ) ); } ?>
								<em><?php printf( /* translators: 1: remaining refundable or ?, 2: external allowance or ? */ esc_html__( 'Refundable left: %1$s USDT (external-funds allowance: %2$s USDT). Records are not verified on-chain and do not create a WooCommerce refund or restock items. Check exchange memo/tag requirements and that the address is the customer wallet owner (not a token account) before sending.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), esc_html( '' !== $remaining_ref ? $remaining_ref : '?' ), esc_html( '' !== $external_ref ? $external_ref : '?' ) ); ?></em><br>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline" data-usdtpay-confirm="<?php echo esc_attr( __( 'Record this refund? It does not send any funds; it only records a refund you already sent from your own wallet.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ); ?>">
								<input type="hidden" name="action" value="usdtpay_admin_action">
								<input type="hidden" name="usdtpay_action" value="refund_record">
								<input type="hidden" name="order_id" value="<?php echo esc_attr( $order->get_id() ); ?>">
								<?php wp_nonce_field( self::nonce_action( 'refund_record', $order->get_id() ) ); ?>
								<?php self::return_fields( $order_status, $payment_state, $search, $direction, $page ); ?>
								<input type="text" name="refund_amount" value="<?php echo esc_attr( '' !== $remaining_ref && self::amount_compare( $remaining_ref, '0' ) > 0 ? $remaining_ref : $external_ref ); ?>" placeholder="<?php esc_attr_e( 'Refund USDT', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>" size="10" maxlength="32" required>
								<input type="text" name="refund_address" placeholder="<?php esc_attr_e( 'Customer refund address', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>" size="18" maxlength="128" required><br><small><?php esc_html_e( 'For Solana/TON, requesting a wallet link or recording the refund sends the candidate refund address to that network\'s public endpoints for the wallet-owner check, even if no link is issued or the address is then rejected.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></small>
								<select name="refund_network" title="<?php esc_attr_e( 'Network the refund was sent on', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>">
									<?php // Principal settled network from the shared balance model.
									$refund_default = '' !== $balance['principal_network'] ? $balance['principal_network'] : $network; ?>
									<?php foreach ( USDTPay_Networks::all() as $network_id => $config ) : ?>
										<option value="<?php echo esc_attr( $network_id ); ?>" <?php selected( $refund_default, $network_id ); ?>><?php echo esc_html( $config['label'] ); ?></option>
									<?php endforeach; ?>
								</select>
								<label><input type="checkbox" name="refund_external_funds_confirm" value="1"> <?php esc_html_e( 'External funds: received outside this plugin (record is labelled external; capped at the expected amount minus refunds already recorded)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></label>
								<?php wp_nonce_field( 'usdtpay_refund_link_' . $order->get_id(), '_usdtpay_refund_link_nonce' ); ?>
								<button type="button" class="button" data-usdtpay-refund-link data-order-id="<?php echo esc_attr( $order->get_id() ); ?>"><?php esc_html_e( 'Get wallet link (server-validated)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></button>
								<span data-usdtpay-refund-uri style="word-break:break-all"></span>
								<input type="text" name="refund_txid" placeholder="<?php esc_attr_e( 'Refund TXID', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>" size="18" maxlength="128" required>
								<button class="button"><?php esc_html_e( 'Record refund', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></button>
							</form>
							<?php elseif ( $can_manage && $is_paid ) : ?>
								<?php if ( ! empty( $refund_state['has_pending'] ) && '' === $refund_state['block_reason'] ) : ?>
									<?php self::render_pending_refund_resume_forms( $order, array( $order_status, $payment_state, $search, $direction, $page ) ); ?>
								<?php else : ?>
								<em><?php echo esc_html( '' !== $refund_state['block_reason']
									? $refund_state['block_reason']
									: ( '' === $refund_state['refunded_total']
										? __( 'Recorded refunds include a legacy record without a readable amount, so the refundable balance is unknown and no refund assistant is offered until it is reviewed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
										: ( ! empty( $refund_state['fully_refunded'] )
										? __( 'Fully refunded (recorded total reached the received/external total).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
										: __( 'No refundable balance is known for this order, so no refund assistant is offered until it is reviewed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ) ) ); ?></em>
								<?php endif; ?>
							<?php endif; ?>
							<?php if ( $can_manage && $can_edit ) : ?>
								<?php foreach ( $refund_records as $record ) : ?>
									<?php if ( $record['voided'] || 'pending_record' === $record['state'] ) { continue; } ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline" data-usdtpay-confirm="<?php echo esc_attr( __( 'Void this refund record? It stops counting toward the refunded total, but its TXID claim is kept and can never pay another order. Record the corrected refund afterwards.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ); ?>">
										<input type="hidden" name="action" value="usdtpay_admin_action">
										<input type="hidden" name="usdtpay_action" value="refund_void">
										<input type="hidden" name="order_id" value="<?php echo esc_attr( $order->get_id() ); ?>">
										<input type="hidden" name="refund_void_txid" value="<?php echo esc_attr( $record['txid'] ); ?>">
										<input type="hidden" name="refund_void_at" value="<?php echo esc_attr( $record['at'] ); ?>">
										<?php wp_nonce_field( self::nonce_action( 'refund_void', $order->get_id() ) ); ?>
										<?php self::return_fields( $order_status, $payment_state, $search, $direction, $page ); ?>
										<input type="text" name="refund_void_reason" placeholder="<?php esc_attr_e( 'Void reason (required)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>" size="16" maxlength="500" required>
										<button class="button"><?php printf( /* translators: %s: refund txid */ esc_html__( 'Void refund %s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), esc_html( substr( $record['txid'], 0, 12 ) . '…' ) ); ?></button>
									</form>
								<?php endforeach; ?>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<?php if ( $pages > 1 || ( ! $can_view_others && ( $page > 1 || count( $orders ) >= $per_page ) ) ) : ?>
				<p>
					<?php
					$base_args = array(
						'page'                   => 'usdtpay-reconciliation',
						'usdtpay_order_status'   => $order_status,
						'usdtpay_payment_state'  => $payment_state,
						'usdtpay_search'         => $search,
						'usdtpay_order'          => $direction,
					);
					if ( $page > 1 ) {
						echo '<a class="button" href="' . esc_url( add_query_arg( array_merge( $base_args, array( 'usdtpay_page' => $page - 1 ) ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( '← Previous', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</a> ';
					}
					if ( $can_view_others ) {
						printf( /* translators: 1: current page, 2: total pages */ esc_html__( 'Page %1$d of %2$d', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), absint( $page ), absint( $pages ) );
					} else {
						printf( /* translators: %d: page number */ esc_html__( 'Page %d', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), absint( $page ) );
					}
					if ( $can_view_others ? $page < $pages : count( $orders ) >= $per_page ) {
						echo ' <a class="button" href="' . esc_url( add_query_arg( array_merge( $base_args, array( 'usdtpay_page' => $page + 1 ) ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Next →', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</a>';
					}
					?>
				</p>
			<?php endif; ?>
		<?php
		?>
		<?php
		self::render_tools( $can_manage, array( $order_status, $payment_state, $search, $direction, $page ) );
		echo '</div>';
	}

	/**
	 * Export / import / health sections (manage_woocommerce only).
	 *
	 * @param bool $can_manage Whether the user has manage_woocommerce.
	 */
	private static function render_tools( $can_manage, $context = array( '', '', '', 'ASC', 1 ) ) {
		?>
		<h2><?php esc_html_e( 'Export payments (CSV)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></h2>
		<?php if ( $can_manage && current_user_can( 'edit_others_shop_orders' ) ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="usdtpay_admin_action">
			<input type="hidden" name="usdtpay_action" value="export">
			<?php wp_nonce_field( self::nonce_action( 'export' ) ); ?>
			<?php self::return_fields( $context[0], $context[1], $context[2], $context[3], $context[4] ); ?>
			<button class="button"><?php esc_html_e( 'Download CSV — ALL USDT orders, all statuses incl. custom/trash (ignores the list filter above; received = total of all payments, breakdown columns are detail — do not add them)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></button>
		</form>
		<?php else : ?>
		<p><?php esc_html_e( 'Exporting requires the manage_woocommerce and edit_others_shop_orders capabilities (it exports every USDT order).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></p>
		<?php endif; ?>

		<h2 id="usdtpay-import"><?php esc_html_e( 'Import wallet addresses', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></h2>
		<?php
		$block_reason = self::import_block_reason();
		if ( '' !== $block_reason ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $block_reason ) . '</p></div>';
		} elseif ( ! $can_manage ) {
			echo '<p>' . esc_html__( 'Importing addresses requires the manage_woocommerce capability.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</p>';
		} else {
			self::render_import_preview( $context );
			?>
			<p><?php esc_html_e( 'Coming from MyCryptoCheckout or another gateway? Paste one address per line as "network address", "network:address" or "network=address" (networks: trc20, bep20, ethereum, polygon, arbitrum, base, solana, ton; aliases like tron, bsc, erc20, matic, sol also work). Use "network -" to clear a network. A trailing "# comment" is allowed. Nothing is saved yet: you first get a preview showing old → new per network and every rejected line, and only confirming that preview writes the addresses. The preview already checks changed Solana/TON candidate addresses on-chain, so those candidates are sent to that network\'s public endpoints during the preview, even if you then cancel the import. For Solana/TON paste the wallet OWNER address, not the USDT token account / ATA / jetton wallet (checked on-chain when it changes). Never paste a seed phrase or private key.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="usdtpay_admin_action">
				<input type="hidden" name="usdtpay_action" value="import_preview">
				<?php wp_nonce_field( self::nonce_action( 'import_preview' ) ); ?>
				<?php self::return_fields( $context[0], $context[1], $context[2], $context[3], $context[4] ); ?>
				<textarea name="usdtpay_import" rows="6" cols="80" maxlength="8192" placeholder="trc20 T...&#10;bep20 0x...&#10;ethereum 0x..."></textarea>
				<p><button class="button button-primary"><?php esc_html_e( 'Preview import (does not save yet)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></button></p>
			</form>
			<?php
		}
		?>

		<h2><?php esc_html_e( 'RPC health check', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></h2>
		<?php if ( defined( 'USDTPAY_ADDRESSES' ) && ! is_array( USDTPAY_ADDRESSES ) ) : ?>
		<div class="notice notice-error inline"><p><?php esc_html_e( 'USDTPAY_ADDRESSES is defined in wp-config.php but is not an array, so no network is configured (fail-closed) and there are no endpoints to test. Fix the constant or remove it.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></p></div>
		<?php elseif ( $can_manage ) : ?>
		<p><?php esc_html_e( 'Tests the public endpoints of your configured networks only, with a short timeout, at most once a minute. OK means the endpoint is live and fresh for its chain and answers the verification method where probed; it does not guarantee quota. Runs only when you click, from your server. For TON it also sends your configured TON wallet address to Toncenter as owner_address (limit 1), exactly as verification does; the other probes use dummy TXIDs/signatures and send no address.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="usdtpay_admin_action">
			<input type="hidden" name="usdtpay_action" value="health">
			<?php wp_nonce_field( self::nonce_action( 'health' ) ); ?>
			<?php self::return_fields( $context[0], $context[1], $context[2], $context[3], $context[4] ); ?>
			<button class="button"><?php esc_html_e( 'Test configured endpoints', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></button>
		</form>
		<?php else : ?>
		<p><?php esc_html_e( 'The health check requires the manage_woocommerce capability.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></p>
		<?php endif; ?>
		<?php
		$health = $can_manage ? get_transient( 'usdtpay_health_' . get_current_user_id() ) : false;
		if ( $can_manage && is_array( $health ) ) {
			delete_transient( 'usdtpay_health_' . get_current_user_id() );
			echo '<table class="widefat striped"><tbody>';
			foreach ( array_slice( $health, 0, 64 ) as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$cells = array();
				for ( $i = 0; $i < 3; $i++ ) {
					$cells[] = isset( $row[ $i ] ) && is_scalar( $row[ $i ] ) ? (string) $row[ $i ] : '';
				}
				echo '<tr><td>' . esc_html( $cells[0] ) . '</td><td style="word-break:break-all">' . esc_html( $cells[1] ) . '</td><td>' . esc_html( $cells[2] ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
	}

	/**
	 * Validate a stashed import preview's shape and age. Transients are
	 * stored data: a corrupt or tampered value must fail closed, and a
	 * preview older than 10 minutes is expired even if the transient
	 * backend kept it longer.
	 *
	 * @param mixed $preview Raw transient value.
	 * @return array|null Valid preview or null.
	 */
	private static function valid_preview( $preview ) {
		if ( ! is_array( $preview )
			|| ! isset( $preview['token'], $preview['report'], $preview['entries'], $preview['old'], $preview['created'], $preview['entries_hash'], $preview['settings_existed'] )
			|| ! is_string( $preview['entries_hash'] )
			|| 1 !== preg_match( '/^[0-9a-f]{64}$/', $preview['entries_hash'] )
			|| ! is_bool( $preview['settings_existed'] )
			|| ! is_string( $preview['token'] ) || '' === $preview['token'] || strlen( $preview['token'] ) > 128
			|| ! is_array( $preview['report'] ) || ! is_array( $preview['entries'] ) || ! is_array( $preview['old'] )
			|| ! is_numeric( $preview['created'] )
			|| (int) $preview['created'] > time() + 60
			|| time() - (int) $preview['created'] > 10 * MINUTE_IN_SECONDS ) {
			return null;
		}
		foreach ( $preview['entries'] as $network_id => $address ) {
			if ( ! is_string( $network_id ) || null === USDTPay_Networks::get( $network_id )
				|| ! is_string( $address ) || strlen( $address ) > 128 ) {
				return null;
			}
		}
		foreach ( $preview['old'] as $network_id => $address ) {
			if ( ! is_string( $network_id ) || ! is_string( $address ) || strlen( $address ) > 128 ) {
				return null;
			}
		}
		foreach ( $preview['report'] as $row ) {
			if ( ! is_array( $row ) ) {
				return null;
			}
			foreach ( array( 'line', 'raw', 'network', 'old', 'address', 'status', 'message' ) as $field ) {
				if ( ! isset( $row[ $field ] ) || ! is_scalar( $row[ $field ] ) ) {
					return null;
				}
			}
			if ( ! in_array( (string) $row['status'], array( 'change', 'clear', 'unchanged', 'error' ), true ) ) {
				return null;
			}
		}
		return $preview;
	}

	/**
	 * Show a pending import preview (step 2: confirm or cancel).
	 */
	private static function render_import_preview( $context = array( '', '', '', 'ASC', 1 ) ) {
		$preview = self::valid_preview( get_transient( 'usdtpay_import_preview_' . get_current_user_id() ) );
		if ( null === $preview ) {
			return;
		}
		$changes = 0;
		$errors  = 0;
		foreach ( $preview['report'] as $row ) {
			if ( 'change' === $row['status'] || 'clear' === $row['status'] ) {
				++$changes;
			}
			if ( 'error' === $row['status'] ) {
				++$errors;
			}
		}
		?>
		<div class="notice notice-info inline" style="padding:12px">
			<p><strong><?php esc_html_e( 'Import preview — nothing has been saved yet.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></strong>
			<?php
			printf(
				/* translators: %d: networks that will change */
				esc_html( _n( '%d network will change.', '%d networks will change.', absint( $changes ), 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ),
				absint( $changes )
			);
			echo ' ';
			printf(
				/* translators: %d: rejected lines */
				esc_html( _n( '%d line was rejected and will be skipped.', '%d lines were rejected and will be skipped.', absint( $errors ), 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ),
				absint( $errors )
			);
			echo ' ' . esc_html__( 'Check every new address character by character before confirming: future payments go to these wallets.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
			?>
			</p>
			<table class="widefat striped">
				<thead><tr>
					<th><?php echo esc_html( _x( 'Line', 'import line number', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ); ?></th>
					<th><?php esc_html_e( 'Network', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'Current address', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></th>
					<th><?php esc_html_e( 'New address / result', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $preview['report'] as $row ) : ?>
					<tr>
						<td><?php echo esc_html( $row['line'] ); ?></td>
						<td><?php echo esc_html( '' !== $row['network'] ? USDTPay_Gateway::network_label( $row['network'] ) : '—' ); ?></td>
						<td style="word-break:break-all"><?php echo esc_html( '' !== $row['old'] ? $row['old'] : '—' ); ?></td>
						<td style="word-break:break-all">
							<?php if ( 'error' === $row['status'] ) : ?>
								<strong style="color:#b32d2e"><?php echo esc_html( $row['message'] ); ?></strong>
								<br><code><?php echo esc_html( $row['raw'] ); ?></code>
							<?php elseif ( 'clear' === $row['status'] ) : ?>
								<strong><?php esc_html_e( 'Will be cleared (network disabled).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></strong>
							<?php elseif ( 'unchanged' === $row['status'] ) : ?>
								<?php echo esc_html( $row['address'] ); ?> <em><?php esc_html_e( '(unchanged)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></em>
							<?php else : ?>
								<strong><?php echo esc_html( $row['address'] ); ?></strong>
								<?php if ( '' !== $row['message'] ) : ?>
									<br><em><?php echo esc_html( $row['message'] ); ?></em>
								<?php endif; ?>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php
			// Networks that stay live exactly as configured (omitted,
			// rejected or in conflict) must be visible before confirming:
			// confirming does not disable them.
			$kept = array();
			foreach ( $preview['old'] as $kept_network => $kept_address ) {
				if ( '' !== $kept_address && ! array_key_exists( $kept_network, $preview['entries'] ) ) {
					$kept[ $kept_network ] = $kept_address;
				}
			}
			if ( array() !== $kept ) :
				?>
				<p><strong><?php esc_html_e( 'Kept unchanged (still enabled, payments keep going to these wallets):', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></strong></p>
				<ul style="list-style:disc;margin-inline-start:20px">
				<?php foreach ( $kept as $kept_network => $kept_address ) : ?>
					<li><?php echo esc_html( USDTPay_Gateway::network_label( $kept_network ) ); ?> → <code style="word-break:break-all"><?php echo esc_html( $kept_address ); ?></code></li>
				<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( $changes > 0 ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline" data-usdtpay-confirm="<?php echo esc_attr( __( 'Save these wallet addresses? New orders will pay to them.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ); ?>">
				<input type="hidden" name="action" value="usdtpay_admin_action">
				<input type="hidden" name="usdtpay_action" value="import_confirm">
				<input type="hidden" name="usdtpay_import_token" value="<?php echo esc_attr( $preview['token'] ); ?>">
				<?php wp_nonce_field( self::nonce_action( 'import_confirm' ) ); ?>
				<?php self::return_fields( $context[0], $context[1], $context[2], $context[3], $context[4] ); ?>
				<button class="button button-primary">
					<?php
					if ( $errors > 0 ) {
						printf(
							/* translators: %d: number of networks */
							esc_html( _n( 'Confirm: save %d network change', 'Confirm: save %d network changes', absint( $changes ), 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ),
							absint( $changes )
						);
						echo ', ';
						printf(
							/* translators: %d: rejected lines */
							esc_html( _n( 'skipping %d rejected line', 'skipping %d rejected lines', absint( $errors ), 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ),
							absint( $errors )
						);
					} else {
						printf(
							/* translators: %d: number of networks */
							esc_html( _n( 'Confirm: save %d network change', 'Confirm: save %d network changes', absint( $changes ), 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ),
							absint( $changes )
						);
					}
					?>
				</button>
			</form>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
				<input type="hidden" name="action" value="usdtpay_admin_action">
				<input type="hidden" name="usdtpay_action" value="import_cancel">
				<input type="hidden" name="usdtpay_import_token" value="<?php echo esc_attr( $preview['token'] ); ?>">
				<?php wp_nonce_field( self::nonce_action( 'import_cancel' ) ); ?>
				<?php self::return_fields( $context[0], $context[1], $context[2], $context[3], $context[4] ); ?>
				<button class="button"><?php esc_html_e( 'Cancel preview', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></button>
			</form>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------
	 * Action dispatch
	 * ------------------------------------------------------------------ */

	/**
	 * Handle admin actions: capability first, then the per-action nonce.
	 */
	public static function handle_action() {
		$action   = self::post_string( 'usdtpay_action' );
		$order_id = isset( $_POST['order_id'] ) && is_scalar( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below before acting.

		$order_actions  = array( 'reverify', 'accept', 'refund_record', 'refund_void' );
		$manage_actions = array( 'accept', 'refund_record', 'refund_void', 'export', 'import_preview', 'import_confirm', 'import_cancel', 'health' );
		$known          = array_merge( $order_actions, $manage_actions );
		if ( ! in_array( $action, $known, true ) ) {
			wp_die( esc_html__( 'Invalid request.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 403 );
		}
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 403 );
		}
		if ( in_array( $action, $manage_actions, true ) && ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 403 );
		}
		if ( 'export' === $action && ! current_user_can( 'edit_others_shop_orders' ) ) {
			// Whole-store export: the blind list must not be bypassed.
			wp_die( esc_html__( 'Forbidden.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 403 );
		}
		$nonce = self::post_string( '_wpnonce' );
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::nonce_action( $action, in_array( $action, $order_actions, true ) ? $order_id : 0 ) ) ) {
			wp_die( esc_html__( 'Invalid request.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 403 );
		}

		switch ( $action ) {
			case 'export':
				self::export_csv();
				break;
			case 'import_preview':
				self::import_preview();
				break;
			case 'import_confirm':
				self::import_confirm();
				break;
			case 'import_cancel':
				// Bound to the preview token like confirm, so a stray or
				// cross-tab submit cannot cancel another preview.
				$preview = self::valid_preview( get_transient( 'usdtpay_import_preview_' . get_current_user_id() ) );
				$token   = self::post_string( 'usdtpay_import_token', 128 );
				if ( null === $preview || '' === $token || ! hash_equals( $preview['token'], $token ) ) {
					self::notice( 'error', __( 'That import preview expired or does not match; nothing was cancelled or changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				} else {
					delete_transient( 'usdtpay_import_preview_' . get_current_user_id() );
					self::notice( 'info', __( 'Import preview cancelled; no addresses were changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				}
				self::redirect( self::return_url() . '#usdtpay-import' );
				break;
			case 'health':
				self::health_check();
				break;
		}

		// Order actions: method, object capability and state are all checked
		// here, not just in the list that linked to them.
		$order = $order_id && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order || ! ( $order instanceof WC_Order ) || $order instanceof WC_Order_Refund
			|| 'usdtpay' !== $order->get_payment_method()
			|| ! current_user_can( 'edit_shop_order', $order_id ) ) {
			self::notice( 'error', __( 'That is not a Zorvanx Payment Gateway for USDT order you can edit; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			self::redirect( self::return_url() );
		}

		if ( 'reverify' === $action ) {
			self::reverify( $order );
		} elseif ( 'accept' === $action ) {
			self::accept( $order );
		} elseif ( 'refund_record' === $action ) {
			self::refund_record( $order ); // Redirects itself (referer or list).
		} elseif ( 'refund_void' === $action ) {
			self::refund_void( $order ); // Redirects itself (referer or list).
		}
		self::redirect( self::return_url( $order_id ) );
	}

	/**
	 * Sliding-window rate check over 10-second buckets: hits in the
	 * last ~60 s, so a fixed minute boundary cannot double the budget.
	 * Returns true when allowed (and counted), false over limit,
	 * -1 on table error (fail closed at the caller).
	 */
	private static function rate_sliding_allows( $bucket, $limit ) {
		if ( ! function_exists( 'usdtpay_rate_increment' ) ) {
			return true;
		}
		$now_window = (int) ( floor( time() / 10 ) * 10 );
		if ( function_exists( 'usdtpay_rate_peek' ) ) {
			$hits = 0;
			for ( $i = 1; $i < 6; $i++ ) {
				$peek = usdtpay_rate_peek( $bucket, $now_window - $i * 10 );
				if ( $peek < 0 ) {
					return -1;
				}
				$hits += $peek;
			}
			$current = usdtpay_rate_increment( $bucket, $now_window );
			if ( $current < 0 ) {
				return -1;
			}
			return $hits + $current <= $limit;
		}
		$current = usdtpay_rate_increment( $bucket, $now_window );
		return $current < 0 ? -1 : $current <= $limit;
	}

	/**
	 * Re-verify a TXID, preserving the previous one in a note (and restoring
	 * it when the new attempt does not match this order, so the cron does
	 * not keep chasing a wrong TXID and the customer's TXID is not lost).
	 *
	 * The verify routine works on its own fresh copies and persists to the
	 * database, so the order is re-read before and after; comparing the
	 * stale in-memory object would make the restore dead code. Results
	 * that classify/claim the attempted TXID for this order are matches
	 * and are kept; only non-matches restore the full prior meta set.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function reverify( $order ) {
		if ( self::post_length( 'usdtpay_txid' ) > 128 ) {
			self::notice( 'error', __( 'That TXID is too long; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return;
		}
		$submitted = self::post_string( 'usdtpay_txid', 128 );
		// Validate the submitted form before consuming any budget.
		if ( '' !== $submitted ) {
			$known_form = 0 === strpos( strtolower( $submitted ), 'test_' ) || 'test' === strtolower( $submitted );
			if ( ! $known_form ) {
				foreach ( array_keys( USDTPay_Networks::all() ) as $candidate ) {
					if ( '' !== USDTPay_Validator::normalize_txid( $submitted, $candidate ) ) {
						$known_form = true;
						break;
					}
				}
			}
			if ( ! $known_form ) {
				self::notice( 'error', __( 'That does not look like a transaction ID on any supported network; nothing was changed and it was not stored.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
		}

		// Serialize re-verifications of this order for the whole run.
		// Everything stateful (fresh read, paid/status check, old TXID,
		// snapshot) happens INSIDE this lock: a copy read before the
		// lock can be stale by the time the lock is acquired.
		$lock_name = 'usdtpay_rv_' . $order->get_id();
		if ( ! self::acquire_lock( $lock_name, 0 ) ) {
			self::notice( 'warning', __( 'A verification for this order is already running; wait for it to finish.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return;
		}
		try {
			$order = self::fresh_order( $order );
			if ( self::order_is_paid( $order ) || ! in_array( $order->get_status(), array( 'pending', 'on-hold', 'cancelled', 'failed' ), true ) ) {
				self::notice( 'error', __( 'Only unpaid USDT orders (pending, on-hold, cancelled or failed) can be re-verified.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			$old_txid = self::meta_string( $order, '_usdtpay_txid' );
			$txid     = '' !== $submitted ? $submitted : $old_txid;
			if ( '' === $txid ) {
				self::notice( 'error', __( 'No TXID to verify: paste one or wait for the customer to submit it.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			$cooldown_key = 'usdtpay_reverify_cooldown_' . $order->get_id();
			if ( get_transient( $cooldown_key ) ) {
				self::notice( 'warning', __( 'A verification for this order just ran; wait a few seconds before retrying.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			// Sliding window (10 s buckets): no minute-boundary doubling.
			// User bucket first so an over-quota user burns no global budget.
			$user_allowed = self::rate_sliding_allows( 'admin_reverify_user_' . get_current_user_id(), 10 );
			if ( true !== $user_allowed ) {
				if ( -1 === $user_allowed ) {
					self::log( 'reverify rate table error (user bucket), actor ' . self::actor() );
				}
				self::notice( 'warning', __( 'Too many re-verifications in the last minute; wait before retrying.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			$global_allowed = self::rate_sliding_allows( 'admin_reverify_global', 60 );
			if ( true !== $global_allowed ) {
				if ( -1 === $global_allowed ) {
					self::log( 'reverify rate table error (global bucket), actor ' . self::actor() );
				}
				self::notice( 'warning', __( 'Too many re-verifications in the last minute; wait before retrying.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			set_transient( $cooldown_key, 1, 10 );

			// Snapshot (raw values, types preserved) from the fresh
			// copy inside the lock.
			$snapshot_keys = array(
				'_usdtpay_txid', '_usdtpay_status', '_usdtpay_detected_network',
				'_usdtpay_detected_txid', '_usdtpay_detected_received_base_units',
				'_usdtpay_detected_all', '_usdtpay_detected_confirmations',
				'_usdtpay_detected_required_confirmations',
				'_usdtpay_received_base_units', '_usdtpay_partial_payments',
				'_usdtpay_partials_total_base_units', '_usdtpay_txids_seen',
				'_usdtpay_confirmations', '_usdtpay_next_check_at',
				'_usdtpay_review_reason', '_usdtpay_last_submitted_txid',
				'_usdtpay_check_attempts', '_usdtpay_last_check',
				'_usdtpay_wrongnet_checked', '_usdtpay_wrongnet_amount_mismatch',
				'_usdtpay_classified_at', '_usdtpay_completion_pending',
				'_usdtpay_completion_txid', '_usdtpay_final_status_pending',
				'_usdtpay_paid_at', '_usdtpay_accepted_partial_total',
				'_usdtpay_remaining_amount',
			);
			$snapshot = array();
			foreach ( $snapshot_keys as $key ) {
				$snapshot[ $key ] = $order->get_meta( $key );
			}
			$snapshot_partials = count( self::partial_entries( $order ) );
			// Compare-only snapshot: a concurrent manual accept (partial
			// or full), follow/second/claim-retry work or a refund must
			// never be rewound by the restore below. These keys are
			// compared, never restored.
			$compare_keys = array(
				'_usdtpay_accepted_partial_total', '_usdtpay_remaining_amount',
				'_usdtpay_remaining_network', '_usdtpay_remaining_address',
				'_usdtpay_remaining_accepted_at', '_usdtpay_accept_received_amount',
				'_usdtpay_accept_network', '_usdtpay_accept_reason',
				'_usdtpay_accept_by', '_usdtpay_accept_at',
				'_usdtpay_accept_no_payment', '_usdtpay_follow_txid',
				'_usdtpay_follow_network', '_usdtpay_follow_since',
				'_usdtpay_follow_payments', '_usdtpay_second_payments',
				'_usdtpay_claim_retry', '_usdtpay_refund_records',
				'_usdtpay_partial_payments',
			);
			$compare_snapshot = array();
			foreach ( $compare_keys as $key ) {
				$value = $order->get_meta( $key );
				$compare_snapshot[ $key ] = is_scalar( $value ) || null === $value
					? (string) $value : (string) wp_json_encode( $value );
			}
			$compare_changed = static function ( $candidate ) use ( $compare_keys, $compare_snapshot ) {
				foreach ( $compare_keys as $key ) {
					$value = $candidate->get_meta( $key );
					$now = is_scalar( $value ) || null === $value
						? (string) $value : (string) wp_json_encode( $value );
					if ( $now !== $compare_snapshot[ $key ] ) {
						return true;
					}
				}
				return false;
			};

			$snapshot_woo_status = $order->get_status();
			$order_network = self::meta_string( $order, '_usdtpay_network' );
			// Identities in a raw list meta (detected/history).
			$list_identities = static function ( $raw ) {
				$entries = array();
				if ( is_string( $raw ) && '' !== $raw ) {
					$decoded = json_decode( $raw, true );
					$entries = is_array( $decoded ) ? $decoded : array();
				} elseif ( is_array( $raw ) ) {
					$entries = $raw;
				}
				$ids = array();
				foreach ( $entries as $entry ) {
					if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'] )
						&& is_string( $entry['network'] ) && is_string( $entry['txid'] ) ) {
						$ids[ self::txid_identity_key( $entry['network'], $entry['txid'] ) ] = true;
					}
				}
				return $ids;
			};
			$snapshot_detected_ids = $list_identities( $snapshot['_usdtpay_detected_all'] );
			$snapshot_history_ids = $list_identities( $snapshot['_usdtpay_txids_seen'] );
			$is_attempted = static function ( $network, $candidate ) use ( $txid ) {
				return self::txid_identity_key( $network, $candidate )
					=== self::txid_identity_key( $network, $txid );
			};
			// Concurrent work = compare-set change, partial change,
			// classified status change, Woo status change, or new
			// detected/history evidence that is not the attempted TXID
			// (a mismatch registered during the RPC is real evidence
			// and must never be rewound by the restore).
			$has_concurrent = static function ( $candidate ) use (
				$compare_changed, $snapshot_partials, $snapshot, $snapshot_woo_status,
				$snapshot_detected_ids, $snapshot_history_ids, $list_identities, $is_attempted
			) {
				if ( $compare_changed( $candidate )
					|| count( self::partial_entries( $candidate ) ) !== $snapshot_partials
					|| $candidate->get_status() !== $snapshot_woo_status
					|| ( in_array( self::meta_string( $candidate, '_usdtpay_status' ), array( 'confirming', 'underpaid', 'overpaid', 'wrong_network', 'wrong_network_pending', 'needs_review' ), true )
						&& self::meta_string( $candidate, '_usdtpay_status' ) !== ( is_scalar( $snapshot['_usdtpay_status'] ) ? (string) $snapshot['_usdtpay_status'] : '' ) ) ) {
					return true;
				}
				foreach ( array(
					array( '_usdtpay_detected_all', $snapshot_detected_ids ),
					array( '_usdtpay_txids_seen', $snapshot_history_ids ),
				) as $pair ) {
					foreach ( $list_identities( $candidate->get_meta( $pair[0] ) ) as $identity => $unused ) {
						if ( isset( $pair[1][ $identity ] ) ) {
							continue;
						}
						$parts = explode( '|', $identity, 2 );
						if ( ! $is_attempted( $parts[0], isset( $parts[1] ) ? $parts[1] : '' ) ) {
							return true;
						}
					}
				}
				$detected_network = self::meta_string( $candidate, '_usdtpay_detected_network' );
				$detected_txid = self::meta_string( $candidate, '_usdtpay_detected_txid' );
				$snapshot_detected = is_scalar( $snapshot['_usdtpay_detected_txid'] )
					? (string) $snapshot['_usdtpay_detected_txid'] : '';
				if ( '' !== $detected_txid && '' !== $detected_network
					&& ! $is_attempted( $detected_network, $detected_txid )
					&& self::txid_identity_key( $detected_network, $detected_txid )
						!== self::txid_identity_key( $detected_network, $snapshot_detected ) ) {
					return true;
				}
				return false;
			};
			// Prune only what this attempt added (history entry +
			// last_submitted pointer), keeping concurrent work and
			// the primary's backoff. No-op when attempted == primary.
			$prune_attempted = static function ( $candidate ) use ( $snapshot, $snapshot_history_ids, $txid, $old_txid, $order_network, $is_attempted ) {
				if ( '' !== $old_txid && $is_attempted( $order_network, $old_txid ) ) {
					return false;
				}
				$changed = false;
				if ( function_exists( 'usdtpay_meta_list' ) && function_exists( 'usdtpay_set_meta_list' ) ) {
					$kept = array();
					foreach ( usdtpay_meta_list( $candidate, '_usdtpay_txids_seen' ) as $entry ) {
						if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'] )
							&& $is_attempted( (string) $entry['network'], (string) $entry['txid'] )
							&& ! isset( $snapshot_history_ids[ self::txid_identity_key( (string) $entry['network'], (string) $entry['txid'] ) ] ) ) {
							$changed = true;
							continue;
						}
						$kept[] = $entry;
					}
					if ( $changed ) {
						usdtpay_set_meta_list( $candidate, '_usdtpay_txids_seen', $kept, 100 );
					}
				}
				$last = self::meta_string( $candidate, '_usdtpay_last_submitted_txid' );
				if ( '' !== $last && $is_attempted( $order_network, $last ) ) {
					$snapshot_last = is_scalar( $snapshot['_usdtpay_last_submitted_txid'] )
						? (string) $snapshot['_usdtpay_last_submitted_txid'] : '';
					if ( '' === $snapshot_last ) {
						$candidate->delete_meta_data( '_usdtpay_last_submitted_txid' );
					} else {
						$candidate->update_meta_data( '_usdtpay_last_submitted_txid', $snapshot_last );
					}
					$changed = true;
				}
				return $changed;
			};

			$result = function_exists( 'usdtpay_verify_order_payment' )
				? usdtpay_verify_order_payment( $order, $txid ) : null;
			if ( ! is_array( $result ) || ! isset( $result['status'] ) || ! is_string( $result['status'] ) ) {
				$result = array( 'status' => 'unavailable', 'message' => '' );
			}
			$fresh    = self::fresh_order( $order );
			$new_txid = self::meta_string( $fresh, '_usdtpay_txid' );
			$matches  = in_array(
				$result['status'],
				array( 'ok', 'already_paid', 'pending_confirmations', 'confirming', 'underpaid', 'overpaid', 'wrong_amount', 'wrong_network', 'wrong_network_pending', 'needs_review' ),
				true
			);

			$details = array();
			if ( ! $matches && ! self::order_is_paid( $fresh ) ) {
				// A concurrent classification/partial that appeared
				// during the RPC always wins over the restore: a
				// non-match verify creates neither, so their presence
				// means somebody else classified real money.
				// A non-match verify creates no partial/accept/follow/
				// second/claim-retry work, so any change in the
				// compare-only set is concurrent work that wins.
				$concurrent = $has_concurrent( $fresh );
				$lock_held = ! function_exists( 'usdtpay_lock_still_held' )
					|| usdtpay_lock_still_held( $lock_name );
				// The attempt may have touched only last/history/
				// next_check (primary protected): that still needs
				// pruning so cron does not chase the wrong TXID.
				$attempt_touched = $new_txid !== $old_txid
					|| self::meta_string( $fresh, '_usdtpay_status' ) !== ( is_scalar( $snapshot['_usdtpay_status'] ) ? (string) $snapshot['_usdtpay_status'] : '' )
					|| ( '' !== self::meta_string( $fresh, '_usdtpay_last_submitted_txid' )
						&& ! ( '' !== $old_txid && $is_attempted( $order_network, $old_txid ) )
						&& $is_attempted( $order_network, self::meta_string( $fresh, '_usdtpay_last_submitted_txid' ) ) )
					|| ( '' !== $old_txid && ! $is_attempted( $order_network, $old_txid )
						&& array() !== array_diff_key(
							$list_identities( $fresh->get_meta( '_usdtpay_txids_seen' ) ),
							$snapshot_history_ids
						) );
				if ( $concurrent && $lock_held ) {
					$order_lock = 'usdtpay_o_' . $order->get_id();
					if ( self::acquire_lock( $order_lock, 5 ) ) {
						try {
							$current = self::fresh_order( $fresh );
							if ( $prune_attempted( $current ) ) {
								$current->save();
							}
							$fresh = $current;
						} finally {
							self::release_lock( $order_lock );
						}
					}
					$details[] = __( 'A concurrent verification classified a payment for this order meanwhile; that classification was kept and the previous state was NOT restored over it. The attempted TXID was not kept.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
				} elseif ( ! $lock_held ) {
					$details[] = __( 'The verification lock was lost during the check, so the previous state was NOT restored; review the order before retrying.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
					self::log( sprintf( 'reverify lock lost: order #%d actor %s', $order->get_id(), self::actor() ) );
				} elseif ( $attempt_touched ) {
					// Restore under the order lock, re-reading inside
					// it and aborting if a third party changed the
					// classification in the meantime.
					$order_lock = 'usdtpay_o_' . $order->get_id();
					if ( self::acquire_lock( $order_lock, 5 ) ) {
						try {
							$current = self::fresh_order( $fresh );
							$still_concurrent = $has_concurrent( $current )
								|| self::order_is_paid( $current );
							if ( ! $still_concurrent ) {
								foreach ( $snapshot as $key => $value ) {
									if ( in_array( $key, array( '_usdtpay_txids_seen', '_usdtpay_partial_payments', '_usdtpay_accepted_partial_total', '_usdtpay_remaining_amount' ), true ) ) {
										continue; // Merged/compare-only, never rewound.
									}
									if ( 'unavailable' === $result['status']
										&& in_array( $key, array( '_usdtpay_next_check_at', '_usdtpay_check_attempts', '_usdtpay_last_check' ), true ) ) {
										continue; // Keep RPC backoff; no retry loop.
									}
									if ( null === $value || '' === $value ) {
										$current->delete_meta_data( $key );
									} else {
										$current->update_meta_data( $key, $value );
									}
								}
								// History: drop only the attempted entry
								// this run added (so cron does not chase
								// it); keep everything else, including
								// concurrent entries.
								if ( function_exists( 'usdtpay_meta_list' ) && function_exists( 'usdtpay_set_meta_list' ) ) {
									$before = array();
									$raw_before = $snapshot['_usdtpay_txids_seen'];
									if ( is_string( $raw_before ) && '' !== $raw_before ) {
										$decoded = json_decode( $raw_before, true );
										$before = is_array( $decoded ) ? $decoded : array();
									} elseif ( is_array( $raw_before ) ) {
										$before = $raw_before;
									}
									$kept = array();
									foreach ( usdtpay_meta_list( $current, '_usdtpay_txids_seen' ) as $entry ) {
										if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'] )
											&& $is_attempted( (string) $entry['network'], (string) $entry['txid'] )
											&& ! isset( $snapshot_history_ids[ self::txid_identity_key( (string) $entry['network'], (string) $entry['txid'] ) ] )
											&& ! ( '' !== $old_txid && $is_attempted( $order_network, $old_txid ) ) ) {
											continue;
										}
										$kept[] = $entry;
									}
									usdtpay_set_meta_list( $current, '_usdtpay_txids_seen', $kept, 100 );
								}
								$current->save();
								$fresh    = $current;
								$new_txid = $old_txid;
								$details[] = sprintf(
									/* translators: 1: previous txid, 2: attempted txid */
									__( 'Previous TXID %1$s restored; attempted TXID %2$s was not kept.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
									self::shown_txid( $old_txid ),
									self::shown_txid( $txid )
								);
							} else {
								if ( $prune_attempted( $current ) ) {
									$current->save();
								}
								$fresh = $current;
								$details[] = __( 'A concurrent payment classification was kept; the previous state was NOT restored over it. The attempted TXID was not kept.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
							}
						} finally {
							self::release_lock( $order_lock );
						}
					} else {
						$details[] = __( 'Could not take the order lock to restore the previous TXID; review the order before retrying.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
					}
				}
			} elseif ( '' !== $old_txid && $new_txid !== $old_txid ) {
				$details[] = sprintf(
					/* translators: 1: previous txid, 2: new txid */
					__( 'TXID changed from %1$s to %2$s.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					self::shown_txid( $old_txid ),
					self::shown_txid( $new_txid )
				);
			} elseif ( '' === $old_txid && '' !== $submitted ) {
				$details[] = sprintf(
					/* translators: %s: submitted txid */
					__( 'TXID submitted by admin: %s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					self::shown_txid( $submitted )
				);
			}

			// Never write a test token into the permanent order note.
			$shown_txid = self::shown_txid( $txid );
			$details = array_map( array( __CLASS__, 'redact_test_tokens' ), $details );
			$fresh->add_order_note(
				sprintf(
					/* translators: 1: actor, 2: txid tried, 3: result status, 4: extra detail */
					__( 'Admin re-verification by %1$s. TXID tried: %2$s. Result: %3$s. %4$s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					self::actor(),
					$shown_txid,
					$result['status'],
					implode( ' ', $details )
				)
			);
			self::notice(
				'ok' === $result['status'] ? 'success' : 'warning',
				sprintf(
					/* translators: 1: order id, 2: result status, 3: result message */
					__( 'Order #%1$d re-verification: %2$s — %3$s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$fresh->get_id(),
					$result['status'],
					isset( $result['message'] ) && is_string( $result['message'] ) ? self::redact_test_tokens( $result['message'] ) : ''
				),
				$details
			);
		} finally {
			self::release_lock( $lock_name );
		}
	}

	/**
	 * Accept a payment manually, serialized under the order lock with a
	 * fresh re-read inside it (no TOCTOU against verify/cron/double
	 * submit). The anti-replay claim is authoritative: every real
	 * network the stored evidence points at (detected primary +
	 * detected_all, in wrong_network_pending / needs_review / overpaid
	 * as much as in wrong_network) is claimed, whatever reason or
	 * network the admin selected, and a TXID already claimed by another
	 * order can never be accepted again.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function accept( $order ) {
		$lock_name = 'usdtpay_o_' . $order->get_id();
		if ( ! self::acquire_lock( $lock_name, 5 ) ) {
			self::notice( 'warning', __( 'Another verification or acceptance for this order is in progress; wait a moment and retry. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return;
		}
		try {
			self::accept_locked( self::fresh_order( $order ) );
		} finally {
			self::release_lock( $lock_name );
		}
	}

	/**
	 * Manual acceptance body. Caller holds the order lock and passes a
	 * fresh order.
	 *
	 * @param WC_Order $order Fresh order.
	 */
	/**
	 * Queue a wrong-network sweep after a manual acceptance.
	 * The admin confirmed ONE network for a 64-hex TXID that fits
	 * several; the same hash may be an exact payment on another
	 * network, so cron must sweep every other configured network
	 * (including the order network) instead of leaving that copy
	 * unclaimed. Existing attempts/at are preserved; re-accepting
	 * never resets or increments the sweep budget. Caller saves.
	 *
	 * @return bool Whether a sweep entry is queued.
	 */
	private static function queue_accept_sweep( $order, $txid, $payment_network ) {
		if ( '' === (string) $txid
			|| 1 !== preg_match( '/^[0-9a-f]{64}$/', self::canonical_txid_key( (string) $txid ) ) ) {
			return false;
		}
		if ( function_exists( 'usdtpay_sweep_remaining' ) ) {
			try {
				if ( array() === usdtpay_sweep_remaining( $order, hash( 'sha256', (string) $txid ), $payment_network ) ) {
					return false; // Already swept under current config.
				}
			} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- queue anyway.
			}
		}
		list( $entries ) = self::raw_meta_list( $order, '_usdtpay_sweep_pending' );
		$kept  = array();
		$found = false;
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['txid'] ) || ! is_string( $entry['txid'] ) ) {
				continue;
			}
			if ( self::canonical_txid_key( $entry['txid'] ) === self::canonical_txid_key( (string) $txid ) ) {
				$entry['network'] = $payment_network;
				if ( empty( $entry['at'] ) ) {
					$entry['at'] = time();
				}
				if ( ! isset( $entry['attempts'] ) ) {
					$entry['attempts'] = 0;
				}
				$found = true;
			}
			$kept[] = $entry;
		}
		if ( ! $found ) {
			$kept[] = array( 'txid' => (string) $txid, 'network' => $payment_network, 'at' => time(), 'attempts' => 0 );
		}
		if ( function_exists( 'usdtpay_set_meta_list' ) ) {
			usdtpay_set_meta_list( $order, '_usdtpay_sweep_pending', $kept, 8 );
		} else {
			$order->update_meta_data( '_usdtpay_sweep_pending', wp_json_encode( $kept ) );
		}
		$next = (int) self::meta_string( $order, '_usdtpay_next_check_at' );
		if ( $next <= 0 || $next > time() + 15 * MINUTE_IN_SECONDS ) {
			$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
		}
		return true;
	}

	private static function accept_locked( $order ) {
		self::$follow_queue_warnings = array();
		$was_status = $order->get_status();
		// Retryable completion: marker + completion_pending without
		// date_paid may be re-accepted; a truly paid order may not.
		$completion_retry = '1' === self::meta_string( $order, '_usdtpay_completion_pending' )
			&& ! ( method_exists( $order, 'get_date_paid' ) && $order->get_date_paid() )
			&& ! ( method_exists( $order, 'is_paid' ) && $order->is_paid() );
		if ( ( self::order_is_paid( $order ) && ! $completion_retry )
			|| ! in_array( $was_status, array( 'pending', 'on-hold', 'cancelled', 'failed' ), true ) ) {
			self::notice( 'error', __( 'Only unpaid USDT orders (pending, on-hold, cancelled or failed) can be accepted manually.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return;
		}
		if ( self::post_length( 'usdtpay_accept_txid' ) > 128
			|| self::post_length( 'usdtpay_accept_note' ) > 500
			|| self::post_length( 'usdtpay_received_amount' ) > 32 ) {
			self::notice( 'error', __( 'A field is too long (TXID max 128, amount max 32, note max 500 characters); nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return;
		}
		$reasons = array(
			'overpaid'      => __( 'Overpaid', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'underpaid'     => __( 'Underpaid, difference accepted', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'wrong_network' => __( 'Wrong network', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'late'          => __( 'Late payment', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'other'         => __( 'Other payment', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'no_payment'    => __( 'No on-chain payment (goodwill)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
		);
		$reason  = self::post_string( 'usdtpay_accept_reason', 32 );
		if ( ! isset( $reasons[ $reason ] ) ) {
			self::notice( 'error', __( 'Choose a reason for the manual acceptance; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return;
		}
		$note_text     = self::post_string( 'usdtpay_accept_note', 500 );
		$as_partial    = '1' === self::post_string( 'usdtpay_accept_as_partial', 8 );
		$discrepancy   = '1' === self::post_string( 'usdtpay_accept_amount_discrepancy_confirm', 8 );
		$displace      = '1' === self::post_string( 'usdtpay_accept_displace_primary_confirm', 8 );
		$network_confirm = '1' === self::post_string( 'usdtpay_accept_network_confirm', 8 );
		if ( in_array( $reason, array( 'other', 'no_payment' ), true ) && '' === $note_text ) {
			self::notice( 'error', __( 'That reason needs an explanatory note; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return;
		}
		if ( ( $discrepancy || $displace ) && '' === $note_text ) {
			self::notice( 'error', __( 'Confirming a discrepancy or displacing the stored TXID needs an explanatory note; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return;
		}
		if ( $as_partial && in_array( $reason, array( 'overpaid', 'no_payment' ), true ) ) {
			self::notice( 'error', __( 'A partial acceptance cannot use the overpaid/no-payment reason; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return;
		}

		$network         = self::meta_string( $order, '_usdtpay_network' );
		$stored_txid     = self::meta_string( $order, '_usdtpay_txid' );
		$submitted       = self::post_string( 'usdtpay_accept_txid', 128 );
		$expected        = self::meta_string( $order, '_usdtpay_expected_amount' );
		$detected_list   = self::detected_pairs_list( $order );
		$stored_detected = self::meta_string( $order, '_usdtpay_detected_network' );
		$evidence        = self::payment_evidence( $order );
		$evidence_total  = self::total_received_amount( $order );

		// Fail closed on unreadable money evidence.
		if ( self::detected_evidence_error( $order ) ) {
			self::notice( 'error', __( 'Stored detected-payment evidence for this order cannot be parsed, so acceptance is blocked until it is reviewed; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return;
		}
		$selected = self::post_string( 'usdtpay_detected_network', 32 );
		if ( '' !== $selected && null === USDTPay_Networks::get( $selected ) ) {
			self::notice( 'error', __( 'Unknown detected network; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return;
		}
		if ( null === USDTPay_Networks::get( $network ) ) {
			self::notice( 'error', __( 'This order has no valid USDT network; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return;
		}

		$no_payment = 'no_payment' === $reason;
		$raw_txid   = $no_payment ? '' : ( '' !== $submitted ? $submitted : $stored_txid );

		// Network coherence: if the accepted TXID is a detected pair,
		// its real network wins and a contradictory selection is
		// refused. A distinct TXID is NOT labelled with the detected
		// network of a different payment.
		$matched_detected = array();
		if ( '' !== $raw_txid ) {
			foreach ( $detected_list as $pair ) {
				if ( self::txid_identity_key( $pair['network'], $pair['txid'] )
					=== self::txid_identity_key( $pair['network'], $raw_txid ) ) {
					$matched_detected[] = $pair['network'];
				}
			}
		}
		if ( array() !== $matched_detected ) {
			if ( '' !== $selected && ! in_array( $selected, $matched_detected, true ) ) {
				self::notice( 'error', __( 'That TXID was detected on a different network than the one selected; select its real network. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			$payment_network = '' !== $selected ? $selected
				: ( in_array( $stored_detected, $matched_detected, true ) ? $stored_detected : $matched_detected[0] );
		} else {
			$payment_network = '' !== $selected ? $selected : $network;
		}
		if ( 'wrong_network' === $reason && $payment_network === $network ) {
			self::notice( 'error', __( 'Reason "Wrong network" needs the network the payment actually arrived on; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return;
		}

		$received = '';
		$txid     = '';
		// Primary disposition: exact-evidence primaries are claimed;
		// an unverified distinct primary blocks displacement unless
		// explicitly confirmed, and then stays in follow-up.
		$primary_key       = '' !== $stored_txid ? self::txid_identity_key( $network, $stored_txid ) : '';
		$primary_is_exact  = '' !== $primary_key && isset( $evidence[ $primary_key ] );
		// Same payment in another form on the order network (TON
		// base64 stored, hex typed, or vice versa) is not distinct.
		$primary_distinct  = '' !== $stored_txid
			&& self::txid_identity_key( $network, $stored_txid )
				!== self::txid_identity_key( $network, $raw_txid );
		$follow_primary    = false;
		if ( $primary_distinct && ! $primary_is_exact ) {
			if ( ! $displace ) {
				self::notice( 'error', __( 'A different TXID is stored for this order and is not claimed yet. Accepting another TXID (or no payment) would leave it free to pay a second order. Verify it first, or confirm explicitly that it is not this payment and explain in the note; it will stay in follow-up as a possible second payment. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			$follow_primary = true;
		}

		if ( $no_payment ) {
			if ( '1' !== self::post_string( 'usdtpay_accept_no_payment_confirm', 8 ) ) {
				self::notice( 'error', __( 'Confirm explicitly that no on-chain payment was received; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			if ( '' !== $submitted ) {
				self::notice( 'error', __( 'A TXID was given with the "no payment" reason; choose a payment reason instead. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			// Only settled/claimed money blocks a goodwill acceptance.
			// Mismatch/second/pending/reserved money is not this
			// order's settled payment: it is queued for follow-up
			// below instead of being claimed or silently freed.
			$settled_unknown = false;
			foreach ( $evidence as $settled ) {
				if ( '' === $settled['amount'] ) {
					$settled_unknown = true;
				}
			}
			$owned_pending = false;
			foreach ( $detected_list as $pair ) {
				if ( ! empty( $pair['linked'] )
					&& self::claim_owner_cached( $pair['network'], $pair['txid'] ) === (int) $order->get_id() ) {
					$owned_pending = true; // Claimed here, not yet settled evidence.
				}
			}
			if ( $settled_unknown || $owned_pending
				|| ( '' !== $evidence_total && self::amount_compare( $evidence_total, '0' ) > 0 ) ) {
				self::notice( 'error', __( 'Settled payment evidence exists for this order, so it cannot be accepted as "no payment". Accept it with its TXID so every settled payment is claimed. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
		} else {
			if ( '' === $raw_txid ) {
				self::notice( 'error', __( 'That reason asserts a payment was received, so its TXID is required; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			$received_raw = self::post_string( 'usdtpay_received_amount', 32 );
			if ( '' === $received_raw ) {
				self::notice( 'error', __( 'That reason asserts a payment was received, so the TOTAL received USDT amount is required; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			// The typed amount is the TOTAL received for the order.
			$received = self::canonical_amount( $received_raw, $payment_network );
			if ( '' === $received ) {
				self::notice( 'error', __( 'Total received amount must be a positive decimal within the precision of the payment network; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			$compare = self::amount_compare( $received, $expected );
			if ( 2 === $compare ) {
				self::notice( 'error', __( 'The expected amount of this order is unreadable, so the received amount cannot be checked; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			if ( 'overpaid' === $reason && $compare <= 0 ) {
				self::notice( 'error', __( 'Reason "Overpaid" needs a total received greater than the expected amount; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			if ( 'underpaid' === $reason && $compare >= 0 ) {
				self::notice( 'error', __( 'Reason "Underpaid" needs a total received smaller than the expected amount; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			if ( 'late' === $reason && $compare < 0 && ! $as_partial ) {
				self::notice( 'error', __( 'Reason "Late" needs at least the expected amount; for less, accept as partial or use underpaid. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			if ( $as_partial && $compare >= 0 ) {
				self::notice( 'error', __( 'A partial acceptance needs a total received smaller than the expected amount; accept it as a full payment instead. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			// Typed total against evidence: never below known money,
			// never silently above it, never absurdly large. The
			// typed figure must not invent a refund cap.
			if ( '' !== $evidence_total && self::amount_compare( $evidence_total, '0' ) > 0 ) {
				if ( self::amount_compare( $received, $evidence_total ) < 0 ) {
					self::notice( 'error', sprintf(
						/* translators: 1: typed total, 2: evidence total */
						__( 'Total received %1$s USDT is less than the %2$s USDT already evidenced for this order (partials/detected/second payments). Enter the TOTAL of all payments. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						$received,
						$evidence_total
					) );
					return;
				}
				if ( self::amount_compare( $received, $evidence_total ) > 0 && ! $discrepancy ) {
					// No false discrepancy: an increment explained by
					// the TXID being accepted now is a real second
					// payment/partial, not a discrepancy. Explained
					// when the TXID is brand new to this order, or a
					// known unlinked payment whose known amount is
					// exactly the increment. Re-accepting the same
					// already-settled TXID with invented extra money
					// still needs the discrepancy confirmation.
					$increment = self::amount_subtract( $received, $evidence_total );
					$raw_key = self::txid_identity_key( $payment_network, $raw_txid );
					$known_txid = false;
					$explained = false;
					foreach ( $detected_list as $pair ) {
						if ( self::txid_identity_key( $pair['network'], $pair['txid'] ) === $raw_key ) {
							$known_txid = true;
							if ( '' !== $pair['amount'] && 0 === self::amount_compare( $pair['amount'], $increment ) ) {
								$explained = true;
							}
						}
					}
					foreach ( self::partial_entries( $order ) as $known_partial ) {
						if ( self::txid_identity_key( $known_partial['network'], $known_partial['txid'] ) === $raw_key ) {
							$known_txid = true;
						}
					}
					foreach ( self::second_entries( $order ) as $known_second ) {
						if ( self::txid_identity_key( $known_second['network'], $known_second['txid'] ) === $raw_key ) {
							$known_txid = true;
							if ( '' !== $known_second['amount'] && 0 === self::amount_compare( $known_second['amount'], $increment ) ) {
								$explained = true;
							}
						}
					}
					if ( '' !== $stored_txid && self::txid_identity_key( $network, $stored_txid ) === $raw_key
						&& ! isset( $evidence[ $raw_key ] ) ) {
						$known_txid = true;
						$explained = true; // Primary being accepted now.
					}
					if ( ! $known_txid ) {
						$explained = true; // Brand-new TXID = new money.
					}
					if ( ! $explained ) {
						self::notice( 'error', sprintf(
							/* translators: 1: typed total, 2: evidence total */
							__( 'Total received %1$s USDT differs from the %2$s USDT settled for this order, and the extra is not explained by a new TXID. If the extra money is real, tick the discrepancy confirmation and explain in the note. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
							$received,
							$evidence_total
						) );
						return;
					}
				}
			}
			// Zero increment: typed total equals settled evidence but
			// the accepted TXID is not part of that evidence. It adds
			// nothing to the declared total, so claiming it blind
			// would burn money that may be another order's. Require
			// the discrepancy confirmation + note (or correct the
			// total). Re-accepting an evidenced TXID stays idempotent.
			if ( '' !== $evidence_total && self::amount_compare( $evidence_total, '0' ) > 0
				&& 0 === self::amount_compare( $received, $evidence_total )
				&& ! isset( $evidence[ self::txid_identity_key( $payment_network, $raw_txid ) ] )
				&& ! $discrepancy ) {
				self::notice( 'error', sprintf(
					/* translators: %s: evidence total */
					__( 'Total received equals the %s USDT already evidenced, but the accepted TXID is not part of that evidence: it would be claimed while adding nothing to the declared total. Correct the total, or tick the discrepancy confirmation and explain in the note. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$evidence_total
				) );
				return;
			}
			$cap_base = '' !== $evidence_total && self::amount_compare( $evidence_total, $expected ) > 0
				? $evidence_total : $expected;
			$cap = self::amount_times( $cap_base, 100 );
			if ( '' !== $cap && self::amount_compare( $received, $cap ) > 0 ) {
				self::notice( 'error', __( 'Total received is implausibly large for this order (over 100x the expected/evidenced amount); nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			$normalized = USDTPay_Validator::normalize_txid( $raw_txid, $payment_network );
			if ( '' === $normalized ) {
				self::notice( 'error', __( 'That TXID does not have the right format for the payment network; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			$txid = $normalized;
			// Wrong selected network must not free the real money: a
			// 64-hex TXID fits several networks, so without detected
			// evidence on the selected network the admin must confirm
			// that network explicitly (any detected copy on another
			// network is followed there, never claimed blindly).
			$detected_on_selected = false;
			foreach ( $detected_list as $pair ) {
				if ( $pair['network'] === $payment_network
					&& self::txid_identity_key( $pair['network'], $pair['txid'] )
						=== self::txid_identity_key( $payment_network, $txid ) ) {
					$detected_on_selected = true;
				}
			}
			if ( ! $detected_on_selected && 1 === preg_match( '/^[0-9a-f]{64}$/', self::canonical_txid_key( $txid ) )
				&& ! $network_confirm ) {
				self::notice( 'error', __( 'No detected payment backs the selected network for this TXID, and the same TXID form fits other networks. Confirm explicitly that the payment arrived on the selected network; any detected copy on another network will stay in follow-up there. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
		}

		// Claim set: ONLY settled/linked money. The accepted TXID on
		// its payment network, detected exact linked payments,
		// settled partials and settled evidence. Mismatch,
		// second_payment and incoherent detected payments are never
		// claimed blindly: they go to follow-up on their real
		// network. The order network form of a TXID paid elsewhere
		// is not claimed either (that would burn a same-hash payment
		// on a network where no money was accepted).
		$claim_pairs = array(); // Each: array(network, txid, role).
		$claim_seen  = array();
		$add_claim   = static function ( $claim_network, $claim_txid, $role ) use ( &$claim_pairs, &$claim_seen ) {
			foreach ( self::txid_forms_for_network( (string) $claim_txid, (string) $claim_network ) as $form ) {
				$key = $claim_network . '|' . self::canonical_txid_key( $form );
				if ( ! isset( $claim_seen[ $key ] ) ) {
					$claim_seen[ $key ] = true;
					$claim_pairs[] = array( $claim_network, $form, $role );
				}
			}
		};
		$accepted_key = '' !== $txid ? self::txid_identity_key( $payment_network, $txid ) : '';
		if ( ! $no_payment ) {
			// Explicit assertion is the one exception: the TXID the
			// admin accepts as this payment is claimed even when it
			// was pending/reserved/unlinked before.
			$add_claim( $payment_network, $txid, 'accepted' );
		}
		// Detected linked exacts: claim ONLY settled evidence or
		// already owned here (incl. owned with low confirmations,
		// which is not in evidence and must not be treated as
		// foreign). Pending-unclaimed and reserved-by-other linked
		// exacts are never claimed blind; they stay in follow-up.
		foreach ( $detected_list as $pair ) {
			if ( empty( $pair['linked'] ) ) {
				continue;
			}
			$pair_key = self::txid_identity_key( $pair['network'], $pair['txid'] );
			if ( isset( $evidence[ $pair_key ] )
				|| self::claim_owner_cached( $pair['network'], $pair['txid'] ) === (int) $order->get_id() ) {
				$add_claim( $pair['network'], $pair['txid'], 'detected_linked' );
			}
		}
		// Partials: settled evidence only (allowlist + owner rules
		// already applied there; legacy unclaimed migrates by claim).
		foreach ( $evidence as $payment ) {
			$add_claim( $payment['network'], $payment['txid'], 'settled' );
		}
		if ( $primary_is_exact ) {
			$add_claim( $network, $stored_txid, 'settled' );
		}

		// Follow set: every unlinked/pending/reserved/replay payment
		// plus a displaced primary, on its REAL network. The TXID
		// explicitly accepted now leaves follow-up on the payment
		// network only; a same-hash copy elsewhere stays followed.
		$follow_entries = array();
		foreach ( self::unlinked_payments( $order ) as $unlinked ) {
			if ( self::txid_identity_key( $unlinked['network'], $unlinked['txid'] ) === $accepted_key ) {
				continue;
			}
			$follow_entries[] = array(
				'network' => $unlinked['network'],
				'txid'    => $unlinked['txid'],
				'kind'    => $unlinked['kind'],
				'amount'  => $unlinked['amount'],
			);
		}
		if ( $follow_primary
			&& self::txid_identity_key( $network, $stored_txid ) !== $accepted_key ) {
			$follow_entries[] = array(
				'network' => $network,
				'txid'    => $stored_txid,
				'kind'    => 'displaced_primary',
				'amount'  => '',
			);
		}
		$follow_warnings = array();

		// Replay pre-check: only the accepted TXID (and settled money
		// already counted for this order) blocks acceptance. A linked
		// detected payment claimed by another order is demoted to
		// follow-up with a warning instead of blocking this payment.
		$claim_pairs_checked = array();
		foreach ( $claim_pairs as $pair ) {
			$owner = self::claim_owner( $pair[0], $pair[1] );
			if ( $owner > 0 && $owner !== $order->get_id() ) {
				if ( 'detected_linked' === $pair[2] ) {
					$follow_entries[] = array(
						'network' => $pair[0],
						'txid'    => $pair[1],
						'kind'    => 'replay_detected',
						'amount'  => '',
					);
					$follow_warnings[] = sprintf(
						/* translators: 1: txid, 2: network label, 3: claiming order id */
						__( 'Detected TXID %1$s on %2$s is already claimed by order #%3$d, so it was not counted or claimed here and stays in follow-up.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						self::shown_txid( $pair[1] ),
						USDTPay_Gateway::network_label( $pair[0] ),
						$owner
					);
					continue;
				}
				$order->add_order_note(
					sprintf(
						/* translators: 1: actor, 2: txid, 3: network label, 4: claiming order id */
						__( 'Manual acceptance REFUSED by %1$s: TXID %2$s on %3$s is already claimed by order #%4$d (replay). The order was not marked paid.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						self::actor(),
						self::shown_txid( $pair[1] ),
						USDTPay_Gateway::network_label( $pair[0] ),
						$owner
					)
				);
				self::log( sprintf( 'accept refused (replay): order #%d txid %s network %s claimed by #%d actor %s', $order->get_id(), self::shown_txid( $pair[1] ), $pair[0], $owner, self::actor() ) );
				self::notice(
					'error',
					sprintf(
						/* translators: 1: txid, 2: network label, 3: claiming order id */
						__( 'Refused: TXID %1$s on %2$s already paid order #%3$d. This order was NOT marked paid.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						self::shown_txid( $pair[1] ),
						USDTPay_Gateway::network_label( $pair[0] ),
						$owner
					)
				);
				return;
			}
			$claim_pairs_checked[] = $pair;
		}
		$claim_pairs = $claim_pairs_checked;
		$claimed = array();
		foreach ( $claim_pairs as $pair ) {
			$outcome = function_exists( 'usdtpay_claim_txid_detailed' )
				? usdtpay_claim_txid_detailed( $pair[0], $pair[1], $order->get_id() )
				: ( usdtpay_claim_txid( $pair[0], $pair[1], $order->get_id() ) ? 'inserted' : 'error' );
			if ( in_array( $outcome, array( 'inserted', 'owned' ), true ) ) {
				$claimed[] = $pair[0] . ':' . self::shown_txid( $pair[1] );
				continue;
			}
			if ( 'detected_linked' === $pair[2] ) {
				// Lost a race / DB error on a linked detected copy:
				// follow it, do not block the accepted payment.
				$follow_entries[] = array(
					'network' => $pair[0],
					'txid'    => $pair[1],
					'kind'    => 'replay' === $outcome ? 'replay_detected' : 'claim_error_detected',
					'amount'  => '',
				);
				$follow_warnings[] = sprintf(
					/* translators: 1: txid, 2: network label */
					__( 'Detected TXID %1$s on %2$s could not be claimed here, so it was not counted and stays in follow-up.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					self::shown_txid( $pair[1] ),
					USDTPay_Gateway::network_label( $pair[0] )
				);
				continue;
			}
			$partial = array() !== $claimed
				? sprintf(
					/* translators: %s: claimed network:txid list */
					__( 'Already claimed for this order before the refusal: %s.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					implode( ', ', $claimed )
				) : '';
			if ( 'replay' === $outcome ) {
				$owner = self::claim_owner( $pair[0], $pair[1] );
				$order->add_order_note(
					sprintf(
						/* translators: 1: txid, 2: network label, 3: claiming order id, 4: partial claim detail */
						__( 'Manual acceptance REFUSED: TXID %1$s on %2$s was claimed by order #%3$d first (replay). The order was not marked paid. %4$s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						self::shown_txid( $pair[1] ),
						USDTPay_Gateway::network_label( $pair[0] ),
						$owner,
						$partial
					)
				);
				self::notice( 'error', __( 'Refused: that TXID was just claimed by another order. This order was NOT marked paid.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), array( $partial ) );
			} else {
				$order->add_order_note(
					sprintf(
						/* translators: 1: txid, 2: network label, 3: partial claim detail */
						__( 'Manual acceptance stopped: the anti-replay claim for TXID %1$s on %2$s failed with a database error (not a replay). The order was not marked paid; retry. %3$s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						self::shown_txid( $pair[1] ),
						USDTPay_Gateway::network_label( $pair[0] ),
						$partial
					)
				);
				self::log( sprintf( 'accept claim error: order #%d txid %s network %s actor %s', $order->get_id(), self::shown_txid( $pair[1] ), $pair[0], self::actor() ) );
				self::notice( 'error', __( 'The anti-replay claim failed with a database error; the order was NOT marked paid. Retry in a moment.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), array( $partial ) );
			}
			return;
		}
		$has_follow = array() !== $follow_entries || array() !== self::follow_entries( $order );

		// Persist the acceptance evidence. Stored detected metas are
		// evidence of where the money arrived: never deleted here.
		if ( '' !== $txid && self::txid_identity_key( $payment_network, $txid )
			!== self::txid_identity_key( $payment_network, $stored_txid ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: previous txid, 2: new txid */
					__( 'TXID changed during manual acceptance: %1$s → %2$s.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					self::shown_txid( $stored_txid ),
					self::shown_txid( $txid )
				)
			);
			$order->update_meta_data( '_usdtpay_txid', $txid );
		}
		if ( ! $no_payment && $payment_network !== $network && '' === $stored_detected ) {
			$order->update_meta_data( '_usdtpay_detected_network', $payment_network );
			$order->update_meta_data( '_usdtpay_detected_txid', $txid );
		}
		$order->update_meta_data( '_usdtpay_accept_reason', $reason );
		$order->update_meta_data( '_usdtpay_accept_by', self::actor() );
		$order->update_meta_data( '_usdtpay_accept_at', time() );
		if ( array() !== $follow_entries ) {
			// Follow semantics: unlinked/displaced money is watched on
			// its real network without being counted or claimed here.
			self::queue_follow_payments( $order, $follow_entries );
		}
		if ( $no_payment ) {
			$order->update_meta_data( '_usdtpay_accept_no_payment', '1' );
			$order->delete_meta_data( '_usdtpay_accept_received_amount' );
			$order->delete_meta_data( '_usdtpay_accept_network' );
			$order->delete_meta_data( '_usdtpay_accepted_partial_total' );
			$order->delete_meta_data( '_usdtpay_remaining_amount' );
			$order->delete_meta_data( '_usdtpay_remaining_accepted_at' );
			$order->delete_meta_data( '_usdtpay_remaining_network' );
			$order->delete_meta_data( '_usdtpay_remaining_address' );
			$order->delete_meta_data( '_usdtpay_accept_included_txids' );
		} else {
			$order->delete_meta_data( '_usdtpay_accept_no_payment' );
			// Marked floor: identities already inside the asserted
			// total, so floors add later money by identity only.
			$included_ids = array_keys( $evidence );
			if ( '' !== $accepted_key && ! in_array( $accepted_key, $included_ids, true ) ) {
				$included_ids[] = $accepted_key;
			}
			$order->update_meta_data( '_usdtpay_accept_included_txids', wp_json_encode( $included_ids ) );
			$order->update_meta_data( '_usdtpay_accept_received_amount', $received );
			$order->update_meta_data( '_usdtpay_accept_network', $payment_network );
			$order->update_meta_data( '_usdtpay_accepted_partial_total', $received );
			if ( $as_partial ) {
				$remaining = self::amount_subtract( $expected, $received );
				$order->update_meta_data( '_usdtpay_remaining_amount', $remaining );
				$order->update_meta_data( '_usdtpay_remaining_accepted_at', time() );
				// Visible partial: only the increment this acceptance
				// adds, so a second partial never double counts.
				// Increment is only money not already evidenced: when
				// the cumulative total is already recorded (received
				// == evidence), the increment is 0, never the full
				// amount again (that double-counted the partial and
				// could auto-complete an underpaid order).
				$increment = '' !== $evidence_total && self::amount_compare( $received, $evidence_total ) > 0
					? self::amount_subtract( $received, $evidence_total )
					: ( '' !== $evidence_total ? '0' : $received );
				$partials = array();
				// Re-accepting the same TXID merges into ONE entry:
				// its already-settled amount plus this increment. A
				// zero increment therefore PRESERVES the entry
				// instead of deleting the only record of that money.
				$same_partial_amount = '0';
				foreach ( self::partial_entries( $order ) as $existing_partial ) {
					if ( $existing_partial['network'] === $payment_network
						&& self::txid_identity_key( $payment_network, $existing_partial['txid'] )
							=== self::txid_identity_key( $payment_network, $txid ) ) {
						if ( self::partial_is_settled_form( $existing_partial )
							&& '' !== $existing_partial['amount']
							&& self::amount_compare( $existing_partial['amount'], '0' ) > 0 ) {
							$same_partial_amount = self::amount_add( $same_partial_amount, $existing_partial['amount'] );
						}
						continue; // Merged below, never duplicated.
					}
					if ( '' !== $existing_partial['amount']
						&& self::amount_compare( $existing_partial['amount'], '0' ) <= 0 ) {
						continue; // Drop zero-increment artefacts.
					}
					$partials[] = array_filter( array(
						'network' => $existing_partial['network'],
						'txid' => $existing_partial['txid'],
						'amount' => $existing_partial['amount'],
						// Preserve base units: main's partial total
						// keys on them; dropping them here made
						// recorded partials invisible after a
						// re-acceptance rewrite.
						'received_base_units' => isset( $existing_partial['received_base_units'] ) ? $existing_partial['received_base_units'] : '',
						'kind' => $existing_partial['kind'],
						'state' => $existing_partial['state'],
						'at' => $existing_partial['at'],
					), static function ( $v ) { return '' !== $v && 0 !== $v; } );
				}
				$merged_amount = self::amount_add( $same_partial_amount, $increment );
				$pay_config = USDTPay_Networks::get( $payment_network );
				$increment_units = null !== $pay_config
					? USDTPay_Validator::amount_to_base_units( $merged_amount, $pay_config['decimals'] ) : null;
				// Zero increment with no prior entry creates none; with
				// a prior settled entry it re-creates that entry whole.
				if ( self::amount_compare( $merged_amount, '0' ) > 0 ) {
				$partials[] = array_filter( array(
					'network' => $payment_network,
					'txid' => $txid,
					'amount' => $merged_amount,
					'received_base_units' => null !== $increment_units ? $increment_units : '',
					'kind' => 'accepted_partial',
					'state' => 'final',
					'at' => time(),
				), static function ( $v ) { return '' !== $v; } );
				}
				if ( count( $partials ) > 100 ) {
					// Archive evicted partial identities so floors
					// never re-add an evicted partial as new money.
					$archived_ids = self::partial_archived_identities( $order );
					foreach ( array_slice( $partials, 0, count( $partials ) - 100 ) as $evicted_partial ) {
						$archived_ids[ self::txid_identity_key( $evicted_partial['network'], $evicted_partial['txid'] ) ] = true;
					}
					$order->update_meta_data( '_usdtpay_partial_archived_txids', wp_json_encode( array_keys( $archived_ids ) ) );
				}
				if ( function_exists( 'usdtpay_set_meta_list' ) ) {
					usdtpay_set_meta_list( $order, '_usdtpay_partial_payments', $partials, 100 );
				} else {
					$order->update_meta_data( '_usdtpay_partial_payments', wp_json_encode( $partials ) );
				}
			} else {
				$order->delete_meta_data( '_usdtpay_remaining_amount' );
				$order->delete_meta_data( '_usdtpay_remaining_accepted_at' );
				$order->delete_meta_data( '_usdtpay_remaining_network' );
				$order->delete_meta_data( '_usdtpay_remaining_address' );
			}
			// received_base_units is the ORDER-network cumulative: only
			// write the typed total there when no other-network money
			// is folded into it, and never decrease it.
			$other_network_money = false;
			foreach ( $evidence as $settled ) {
				if ( $settled['network'] !== $network ) {
					$other_network_money = true;
				}
			}
			if ( $payment_network === $network && ! $other_network_money ) {
				$config   = USDTPay_Networks::get( $network );
				$units    = null !== $config
					? USDTPay_Validator::amount_to_base_units( $received, $config['decimals'] ) : null;
				$existing = self::meta_string( $order, '_usdtpay_received_base_units' );
				if ( null !== $units && ( '' === $existing || ! ctype_digit( $existing )
					|| USDTPay_Validator::decimal_compare( $units, $existing ) > 0 ) ) {
					$order->update_meta_data( '_usdtpay_received_base_units', $units );
				}
			}
		}

		if ( $as_partial ) {
			$order->update_meta_data( '_usdtpay_status', 'underpaid' );
			$order->delete_meta_data( '_usdtpay_paid_at' );
			// A partial after a veto must never leave a marker that
			// rescues/completes the order without the remainder.
			$order->delete_meta_data( '_usdtpay_completion_pending' );
			$order->delete_meta_data( '_usdtpay_completion_txid' );
			$order->delete_meta_data( '_usdtpay_final_status_pending' );
			$order->delete_meta_data( '_usdtpay_completion_attempts' );
			if ( 'payment_complete_failed' === self::meta_string( $order, '_usdtpay_review_reason' ) ) {
				$order->delete_meta_data( '_usdtpay_review_reason' );
			}
			$remaining = self::amount_subtract( $expected, $received );
			// Remaining precision must be reachable: if the order
			// network cannot represent it but the payment network
			// can, the exact remainder is payable only there, to the
			// address configured for that network AT ACCEPTANCE,
			// sealed here (_usdtpay_remaining_address). The gateway
			// invites it only while the configured address still
			// matches the seal; a later rotation STOPs the remainder
			// instead of redirecting it. No configured address now
			// means no seal, and the gateway STOPs it for review.
			$remaining_warnings = array();
			$order_config = USDTPay_Networks::get( $network );
			$pay_config = USDTPay_Networks::get( $payment_network );
			$remaining_on_order = null !== $order_config
				&& null !== USDTPay_Validator::amount_to_base_units( $remaining, $order_config['decimals'] );
			$remaining_on_payment = null !== $pay_config
				&& null !== USDTPay_Validator::amount_to_base_units( $remaining, $pay_config['decimals'] );
			$remaining_round = ! self::amount_has_unique_suffix( $remaining );
			if ( $remaining_round ) {
				$remaining_warnings[] = sprintf(
					/* translators: %s: remaining amount */
					__( 'The remaining %s USDT is a round amount with no unique suffix: an exact remainder payment will be claimed for manual review and will NOT complete the order automatically. Confirm it by hand before fulfilling.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$remaining
				);
			}
			if ( $remaining_on_order ) {
				$order->delete_meta_data( '_usdtpay_remaining_network' );
				$order->delete_meta_data( '_usdtpay_remaining_address' );
			} elseif ( $remaining_on_payment ) {
				$order->update_meta_data( '_usdtpay_remaining_network', $payment_network );
				$sealed_remaining_address = self::configured_address( $payment_network );
				if ( '' !== $sealed_remaining_address ) {
					$order->update_meta_data( '_usdtpay_remaining_address', $sealed_remaining_address );
				} else {
					$order->delete_meta_data( '_usdtpay_remaining_address' );
					$remaining_warnings[] = sprintf(
						/* translators: %s: payment network label */
						__( 'No wallet address is configured for %s, so the remainder address could not be sealed; the customer will be told not to pay the remainder until the store reviews it.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						USDTPay_Gateway::network_label( $payment_network )
					);
				}
				$remaining_warnings[] = $remaining_round
					? sprintf(
						/* translators: 1: remaining amount, 2: payment network label */
						__( 'The remaining %1$s USDT cannot be represented exactly on the order network; it is payable only on %2$s and, being round, will need manual review after payment. It was not rounded.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						$remaining,
						USDTPay_Gateway::network_label( $payment_network )
					)
					: sprintf(
						/* translators: 1: remaining amount, 2: payment network label */
						__( 'The remaining %1$s USDT cannot be represented exactly on the order network; the exact remainder is auto-verifiable only on %2$s. It was not rounded.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						$remaining,
						USDTPay_Gateway::network_label( $payment_network )
					);
			} else {
				$order->update_meta_data( '_usdtpay_remaining_network', $payment_network );
				$sealed_remaining_address = self::configured_address( $payment_network );
				if ( '' !== $sealed_remaining_address ) {
					$order->update_meta_data( '_usdtpay_remaining_address', $sealed_remaining_address );
				} else {
					$order->delete_meta_data( '_usdtpay_remaining_address' );
				}
				$remaining_warnings[] = sprintf(
					/* translators: %s: remaining amount */
					__( 'The remaining %s USDT is not representable exactly on the order or payment network; it was stored unrounded and needs manual handling.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$remaining
				);
			}
			// Reserve the remainder so another order cannot take the
			// same unique amount while this one waits for it.
			if ( function_exists( 'usdtpay_reserve_unique_amount' ) ) {
				$expires = max( (int) self::meta_string( $order, '_usdtpay_expires_at' ), time() + 30 * DAY_IN_SECONDS );
				$reserve_targets = array();
				if ( $remaining_on_order ) {
					$snapshot_address = self::meta_string( $order, '_usdtpay_address' );
					if ( '' !== $snapshot_address ) {
						$reserve_targets[] = array( $network, $snapshot_address );
					}
				}
				if ( $remaining_on_payment && $payment_network !== $network ) {
					$configured = self::configured_address( $payment_network );
					if ( '' !== $configured ) {
						$reserve_targets[] = array( $payment_network, $configured );
					}
				}
				$reserve_failed = false;
				foreach ( $reserve_targets as $target ) {
					if ( ! usdtpay_reserve_unique_amount( $target[0], $target[1], $remaining, $order->get_id(), $expires ) ) {
						$reserve_failed = true;
						$order->update_meta_data( '_usdtpay_remaining_reserve_conflict', $target[0] );
						$remaining_warnings[] = sprintf(
							/* translators: 1: remaining amount, 2: network label */
							__( 'The remaining %1$s USDT could not be reserved on %2$s (another order may hold that unique amount); review before telling the customer to pay the remainder there.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
							$remaining,
							USDTPay_Gateway::network_label( $target[0] )
						);
					}
				}
				if ( array() === $reserve_targets ) {
					$remaining_warnings[] = __( 'The remainder could not be reserved on any network where it is representable with a known address.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
				} elseif ( ! $reserve_failed ) {
					$order->delete_meta_data( '_usdtpay_remaining_reserve_conflict' );
				}
				// Snapshot what was reserved (network/address hash/
				// amount/expiry) so expiry extension and release of a
				// superseded remainder reservation are possible; warn
				// when a previous remainder reservation may still hold
				// its amount until expiry (no release API here).
				$previous_targets = self::meta_string( $order, '_usdtpay_remaining_reserve_targets' );
				if ( '' !== $previous_targets && false === strpos( $previous_targets, '"' . $remaining . '"' ) ) {
					$remaining_warnings[] = __( 'A previous remainder reservation for a different amount may still hold that unique amount until it expires; it was not released.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
				}
				$target_snapshot = array();
				foreach ( $reserve_targets as $target ) {
					$target_snapshot[] = array(
						'network'      => $target[0],
						'address_hash' => hash( 'sha256', $target[1] ),
						'amount'       => $remaining,
						'expires_at'   => $expires,
					);
				}
				$order->update_meta_data( '_usdtpay_remaining_reserve_targets', wp_json_encode( $target_snapshot ) );
			}
			$sweep_queued = self::queue_accept_sweep( $order, $txid, $payment_network );
			if ( $has_follow ) {
				self::queue_follow_payments( $order, $follow_entries );
			} elseif ( ! $sweep_queued ) {
				$order->update_meta_data( '_usdtpay_next_check_at', 0 );
			}
			$follow_warnings = array_values( array_unique( array_merge( $follow_warnings, self::$follow_queue_warnings ) ) );
			$saved = $order->save();
			if ( false === $saved || 0 === (int) $saved ) {
				self::notice( 'error', __( 'The partial acceptance could not be saved; review the order before retrying.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			$order->add_order_note(
				sprintf(
					/* translators: 1: actor, 2: reason, 3: txid, 4: payment network, 5: expected, 6: total received, 7: remaining, 8: note, 9: warnings */
					__( 'USDT partial payment accepted manually by %1$s. Reason: %2$s. TXID: %3$s on %4$s. Expected: %5$s USDT. Total received so far: %6$s USDT. Remaining: %7$s USDT. The order is NOT paid yet. Note: %8$s %9$s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					self::actor(),
					$reasons[ $reason ],
					self::shown_txid( $txid ),
					USDTPay_Gateway::network_label( $payment_network ),
					$expected,
					$received,
					$remaining,
					'' !== $note_text ? self::redact_test_tokens( $note_text ) : '—',
					implode( ' ', array_merge( $remaining_warnings, $follow_warnings ) )
				)
			);
			self::log( sprintf( 'accept_partial: order #%d reason %s txid %s network %s expected %s received_total %s remaining %s actor %s', $order->get_id(), $reason, self::shown_txid( $txid ), $payment_network, $expected, $received, $remaining, self::actor() ) );
			self::notice(
				array() !== $remaining_warnings || array() !== $follow_warnings ? 'warning' : 'success',
				sprintf(
					/* translators: 1: order id, 2: remaining amount */
					__( 'Order #%1$d: partial payment accepted; %2$s USDT still due. The order was NOT marked paid.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$order->get_id(),
					$remaining
				),
				array_merge( $remaining_warnings, $follow_warnings )
			);
			return;
		}
		$saved_full = $order->save();
		if ( false === $saved_full || 0 === (int) $saved_full ) {
			self::notice( 'error', __( 'The acceptance could not be saved; the TXID claim is kept for this order so a retry is safe. Review before retrying.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			return;
		}

		// Completion. Pending/on-hold go through the shared path;
		// cancelled/failed use the same protocol here (marker +
		// completion_pending before payment_complete, try/catch, veto
		// leaves a retryable needs_review — never a paid marker over a
		// cancelled order, and final_status applied with retry).
		$completed     = false;
		$final_pending = '';
		if ( in_array( $was_status, array( 'pending', 'on-hold' ), true )
			&& function_exists( 'usdtpay_complete_paid_order' ) ) {
			try {
				$completed = (bool) usdtpay_complete_paid_order( $order, $no_payment ? 'manual-' . $order->get_id() : $txid, 'paid_manual' );
			} catch ( Throwable $e ) {
				$completed = false;
				self::log( sprintf( 'accept completion exception: order #%d %s actor %s', $order->get_id(), $e->getMessage(), self::actor() ) );
			}
			if ( $completed && $no_payment && '' !== $stored_txid ) {
				$order->update_meta_data( '_usdtpay_txid', $stored_txid );
				$order->save();
			}
		} else {
			$order->update_meta_data( '_usdtpay_status', 'paid_manual' );
			$order->update_meta_data( '_usdtpay_paid_at', time() );
			$order->update_meta_data( '_usdtpay_completion_pending', 1 );
			$order->update_meta_data( '_usdtpay_completion_txid', $no_payment ? 'manual-' . $order->get_id() : $txid );
			$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
			$order->save();
			try {
				$result = $order->payment_complete( '' !== $txid ? $txid : 'manual-' . $order->get_id() );
			} catch ( Throwable $e ) {
				$result = false;
				self::log( sprintf( 'accept payment_complete exception: order #%d %s actor %s', $order->get_id(), $e->getMessage(), self::actor() ) );
			}
			$fresh_check = self::fresh_order( $order );
			$completed = ! ( false === $result
				&& ! ( method_exists( $fresh_check, 'is_paid' ) && $fresh_check->is_paid() )
				&& ! ( method_exists( $fresh_check, 'get_date_paid' ) && $fresh_check->get_date_paid() ) );
			if ( $completed ) {
				$order = $fresh_check;
				$order->update_meta_data( '_usdtpay_status', 'paid_manual' );
				if ( (int) self::meta_string( $order, '_usdtpay_paid_at' ) <= 0 ) {
					$order->update_meta_data( '_usdtpay_paid_at', time() );
				}
				$order->delete_meta_data( '_usdtpay_completion_pending' );
				$order->delete_meta_data( '_usdtpay_completion_attempts' );
				$order->delete_meta_data( '_usdtpay_review_reason' );
				$order->delete_meta_data( '_usdtpay_remaining_amount' );
				$order->delete_meta_data( '_usdtpay_remaining_accepted_at' );
				$order->delete_meta_data( '_usdtpay_remaining_network' );
				$order->delete_meta_data( '_usdtpay_remaining_address' );
				if ( ! $has_follow ) {
					$order->update_meta_data( '_usdtpay_next_check_at', 0 );
				}
				$order->save();
				$final_pending = self::apply_final_status_admin( $order );
			}
		}
		if ( ! $completed ) {
			$fresh = self::fresh_order( $order );
			$actually_paid = ( method_exists( $fresh, 'is_paid' ) && $fresh->is_paid() )
				|| ( method_exists( $fresh, 'get_date_paid' ) && $fresh->get_date_paid() );
			if ( ! $actually_paid ) {
				$fresh->update_meta_data( '_usdtpay_status', 'needs_review' );
				$fresh->update_meta_data( '_usdtpay_review_reason', 'payment_complete_failed' );
				$fresh->delete_meta_data( '_usdtpay_paid_at' );
				$fresh->update_meta_data( '_usdtpay_completion_pending', 1 );
				$fresh->update_meta_data( '_usdtpay_completion_txid', $no_payment ? 'manual-' . $fresh->get_id() : $txid );
				$attempts = (int) self::meta_string( $fresh, '_usdtpay_completion_attempts' ) + 1;
				$fresh->update_meta_data( '_usdtpay_completion_attempts', $attempts );
				$fresh->update_meta_data( '_usdtpay_next_check_at', time() + min( 6 * HOUR_IN_SECONDS, 15 * MINUTE_IN_SECONDS * ( 2 ** min( $attempts, 5 ) ) ) );
				if ( array() !== $follow_entries ) {
					self::queue_follow_payments( $fresh, $follow_entries );
				}
				if ( ! $no_payment ) {
					self::queue_accept_sweep( $fresh, $txid, $payment_network );
				}
				// Completion retry schedule wins over follow/sweep cadence.
				$fresh->update_meta_data( '_usdtpay_next_check_at', time() + min( 6 * HOUR_IN_SECONDS, 15 * MINUTE_IN_SECONDS * ( 2 ** min( $attempts, 5 ) ) ) );
				$fresh->save();
				$fresh->add_order_note(
					sprintf(
						/* translators: %s: actor */
						__( 'Manual acceptance by %s was recorded but WooCommerce refused to complete the order. It is in needs_review with completion pending and can be retried; it was NOT marked paid.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						self::actor()
					)
				);
				self::log( sprintf( 'accept vetoed: order #%d actor %s', $order->get_id(), self::actor() ) );
				self::notice( 'error', __( 'WooCommerce refused to complete this order; it was left in needs_review with completion pending for retry, not marked paid.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				return;
			}
			$completed = true;
			$order = $fresh;
		}
		// Success cleanup (shared path included): stale review reason
		// and remaining amount never survive a completed acceptance.
		$order = self::fresh_order( $order );
		$order->delete_meta_data( '_usdtpay_review_reason' );
		$order->delete_meta_data( '_usdtpay_remaining_amount' );
		$order->delete_meta_data( '_usdtpay_remaining_accepted_at' );
		$order->delete_meta_data( '_usdtpay_remaining_network' );
		$order->delete_meta_data( '_usdtpay_remaining_address' );
		if ( array() !== $follow_entries ) {
			// Completion may have cleared the schedule: re-assert the
			// follow queue (partial/veto/cancelled/completed alike)
			// with follow semantics on the fresh copy.
			self::queue_follow_payments( $order, $follow_entries );
		}
		if ( ! $no_payment ) {
			self::queue_accept_sweep( $order, $txid, $payment_network );
		}
		$order->save();
		if ( '' === $final_pending ) {
			$final_pending = self::apply_final_status_admin( $order );
		}

		$stock_warning = '';
		if ( 'cancelled' === $was_status ) {
			$stock_warning = __( 'This order was cancelled, so its stock was restored at cancellation and may not have been reduced again: check inventory before fulfilling.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		$order->add_order_note(
			sprintf(
				/* translators: 1: actor, 2: reason, 3: txid, 4: order network, 5: payment network, 6: expected amount, 7: received amount, 8: free note, 9: stock warning */
				__( 'USDT payment accepted manually by %1$s. Reason: %2$s. TXID: %3$s. Order network: %4$s. Payment network: %5$s. Expected: %6$s USDT. Total received: %7$s. Note: %8$s %9$s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				self::actor(),
				$reasons[ $reason ],
				'' !== $txid ? self::shown_txid( $txid ) : __( '(none — no on-chain payment)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				USDTPay_Gateway::network_label( $network ),
				USDTPay_Gateway::network_label( $no_payment ? $network : $payment_network ),
				$expected,
				'' !== $received ? $received . ' USDT' : __( '(none)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'' !== $note_text ? self::redact_test_tokens( $note_text ) : '—',
				$stock_warning
			)
		);
		self::log( sprintf( 'accept: order #%d reason %s txid %s network %s payment_network %s expected %s received_total %s was %s actor %s', $order->get_id(), $reason, self::shown_txid( $txid ), $network, $payment_network, $expected, $received, $was_status, self::actor() ) );
		$follow_warnings = array_values( array_unique( array_merge( $follow_warnings, self::$follow_queue_warnings ) ) );
		$warnings = array_filter( array_merge( $follow_warnings, array(
			$stock_warning,
			'' !== $final_pending ? sprintf(
				/* translators: %s: final status */
				__( 'The configured final status (%s) could not be applied yet; it is pending and will be retried.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$final_pending
			) : '',
		) ) );
		self::notice(
			array() !== $warnings ? 'warning' : 'success',
			sprintf(
				/* translators: %d: order id */
				__( 'Order #%d marked paid manually.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$order->get_id()
			),
			array_values( $warnings )
		);
	}

	/**
	 * Apply configured final_status after a manual completion.
	 * Never degrades completed to processing; a vetoed transition is
	 * left as final_status_pending with a retry time and a note.
	 *
	 * @return string Pending final status, '' when applied/satisfied.
	 */
	private static function apply_final_status_admin( $order ) {
		$final_status = function_exists( 'usdtpay_gateway_option' )
			? (string) usdtpay_gateway_option( 'final_status', 'processing' ) : 'processing';
		$current = $order->get_status();
		// Explicit transition table. Anything outside it (unknown or
		// custom configured status, terminal current status such as
		// refunded/cancelled/failed/trash) is left pending with a
		// note: never a silent fallthrough, never resurrecting a
		// terminal order, never degrading completed.
		$allowed = array(
			'processing' => array( 'pending', 'on-hold', 'processing' ),
			'completed'  => array( 'pending', 'on-hold', 'processing', 'completed' ),
			'on-hold'    => array( 'pending', 'processing', 'on-hold' ),
		);
		$satisfied = isset( $allowed[ $final_status ] )
			&& ( $final_status === $current
				|| ( 'processing' === $final_status && 'completed' === $current ) );
		if ( $satisfied ) {
			if ( '' !== self::meta_string( $order, '_usdtpay_final_status_pending' ) ) {
				$order->delete_meta_data( '_usdtpay_final_status_pending' );
				$order->save();
			}
			return '';
		}
		if ( ! isset( $allowed[ $final_status ] ) || ! in_array( $current, $allowed[ $final_status ], true ) ) {
			$order->update_meta_data( '_usdtpay_final_status_pending', $final_status );
			$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
			$order->save();
			$order->add_order_note(
				sprintf(
					/* translators: 1: configured final status, 2: current status */
					__( 'Configured final order status %1$s was NOT applied from current status %2$s (no allowed transition; terminal orders are never resurrected). It stays pending for manual review.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$final_status,
					$current
				)
			);
			return $final_status;
		}
		$result = false;
		try {
			$result = $order->update_status( $final_status, __( 'Status set by Zorvanx Payment Gateway for USDT settings after verified payment.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		} catch ( Throwable $e ) {
			$result = false;
		}
		$fresh = self::fresh_order( $order );
		if ( false === $result || $fresh->get_status() !== $final_status ) {
			$fresh->update_meta_data( '_usdtpay_final_status_pending', $final_status );
			$fresh->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
			$fresh->save();
			$fresh->add_order_note(
				sprintf(
					/* translators: %s: final status */
					__( 'USDT payment completed but the configured final order status (%s) could not be applied. It is pending and will be retried automatically; review manually if it persists.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$final_status
				)
			);
			return $final_status;
		}
		if ( '' !== self::meta_string( $fresh, '_usdtpay_final_status_pending' ) ) {
			$fresh->delete_meta_data( '_usdtpay_final_status_pending' );
			$fresh->save();
		}
		return '';
	}

	/**
	 * Record an assisted refund: amount, customer address, network and
	 * TXID are all required, validated on the server and persisted.
	 * The refund network defaults to the detected (real) network, the
	 * amount cannot exceed what was received, the TXID can never be the
	 * payment/detected TXID or another order's payment/refund, and
	 * replacing an existing record needs explicit confirmation.
	 * Serialized under the order lock plus a per-TXID lock so the same
	 * refund TXID cannot race onto two orders.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function refund_record( $order ) {
		$back = wp_get_referer();
		$back = $back ? $back : self::return_url( $order->get_id() );
		$lock_name = 'usdtpay_o_' . $order->get_id();
		if ( ! self::acquire_lock( $lock_name, 5 ) ) {
			self::notice( 'warning', __( 'Another operation for this order is in progress; wait a moment and retry. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			self::redirect( $back );
		}
		try {
			self::refund_record_locked( self::fresh_order( $order ), $back );
		} finally {
			self::release_lock( $lock_name );
		}
	}

	/**
	 * Refund recording body. Caller holds the order lock.
	 *
	 * @param WC_Order $order Fresh order.
	 * @param string   $back  Redirect target.
	 */
	/**
	 * Validate a refund destination: format + semantic denylist +
	 * own-wallet rejection + definitive token-account rejection.
	 *
	 * @return array{address:string,error:string,warning:string}
	 */
	private static function validate_refund_address( $order, $network, $address ) {
		$fail = static function ( $message ) {
			return array( 'address' => '', 'error' => $message, 'warning' => '' );
		};
		if ( '' === $address || strlen( $address ) > 128
			|| ! USDTPay_Networks::is_valid_address( $network, $address ) ) {
			return $fail( sprintf(
				/* translators: %s: network label */
				__( 'That is not a valid customer refund address for %s.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				USDTPay_Gateway::network_label( $network )
			) );
		}
		$semantic = self::address_semantic_error( $network, $address );
		if ( '' !== $semantic ) {
			return $fail( sprintf(
				/* translators: %s: rejection reason */
				__( 'Refund address rejected: %s.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$semantic
			) );
		}
		$canonical = self::canonical_address( $network, $address );
		// Never refund to the store's own wallet on ANY network:
		// snapshot plus every configured address, compared by
		// canonical form and by EVM/TRON account bytes (the same
		// account wears a 0x form on EVM and a T form on TRON).
		$own = array();
		$order_network = self::meta_string( $order, '_usdtpay_network' );
		if ( '' !== $order_network ) {
			$own[] = array( $order_network, self::meta_string( $order, '_usdtpay_address' ) );
		}
		foreach ( self::configured_networks() as $own_network => $own_address ) {
			$own[] = array( $own_network, $own_address );
		}
		$dest_bytes = self::account_bytes_key( $network, $address );
		foreach ( $own as $own_pair ) {
			list( $own_network, $own_address ) = $own_pair;
			if ( '' === $own_address ) {
				continue;
			}
			$same = $own_network === $network && '' !== $canonical
				&& $canonical === self::canonical_address( $network, $own_address );
			if ( ! $same && '' !== $dest_bytes ) {
				$own_bytes = self::account_bytes_key( $own_network, $own_address );
				$same = '' !== $own_bytes && $own_bytes === $dest_bytes;
			}
			if ( $same ) {
				return $fail( __( 'That is the store wallet itself, not the customer refund address.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			}
		}
		$warning = '';
		$verdict = self::owner_verdict( $network, $address );
		if ( 'token_account' === $verdict ) {
			return $fail( __( 'That address is a USDT token account / jetton wallet on-chain, not a wallet owner address. Ask the customer for their wallet owner address.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		}
		if ( 'unknown' === $verdict ) {
			$warning = __( 'The refund address could not be checked on-chain to confirm it is a wallet owner (not a token account / ATA / jetton wallet). Verify it with the customer, and check exchange memo/tag requirements, before sending.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		return array(
			'address' => self::address_for_storage( $network, $address ),
			'error'   => '',
			'warning' => $warning,
		);
	}

	/**
	 * Refundable cap check shared by the link endpoint and recording.
	 *
	 * @return array{remaining:string,error:string,external:bool}
	 */
	private static function refund_cap( $order, $amount, $external_confirm ) {
		$balance = self::refund_balance( $order );
		$remaining = $balance['remaining_refundable'];
		$external_allowance = $balance['external_allowance'];
		if ( '' === $balance['refunded_total'] ) {
			return array(
				'remaining' => '',
				'error'     => __( 'Recorded refunds include a legacy record without a readable amount (or conflicting duplicates), so the refundable balance is unknown and no refund can be prepared or recorded until it is reviewed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'external'  => false,
			);
		}
		// External funds only label/cap money beyond settled evidence:
		// cap is max(known remaining, expected minus refunded).
		$cap = $remaining;
		$external = false;
		if ( $external_confirm && '' !== $external_allowance
			&& ( '' === $cap || self::amount_compare( $external_allowance, $cap ) > 0 ) ) {
			$cap = $external_allowance;
			$external = '' === $remaining || self::amount_compare( $amount, $remaining ) > 0;
		}
		if ( '' === $cap ) {
			return array(
				'remaining' => '',
				'error'     => __( 'No USDT funds are known for this order, so no refund can be prepared or recorded without explicit confirmation that funds were received outside this plugin.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'external'  => false,
			);
		}
		if ( self::amount_compare( $cap, '0' ) <= 0 ) {
			return array(
				'remaining' => $cap,
				'error'     => __( 'Nothing is left to refund: recorded refunds already reach the total received/external allowance.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'external'  => $external,
			);
		}
		if ( self::amount_compare( $amount, $cap ) > 0 ) {
			return array(
				'remaining' => $cap,
				'error'     => sprintf(
					/* translators: 1: refund amount, 2: remaining refundable */
					__( 'Refund amount %1$s USDT exceeds the %2$s USDT still refundable (settled total received, or external allowance when confirmed, minus refunds already recorded).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$amount,
					$cap
				),
				'external'  => $external,
			);
		}
		return array( 'remaining' => $cap, 'error' => '', 'external' => $external );
	}

	/** Whether refund assistance may be offered for this order at all. */
	private static function refund_block_reason( $order, $balance = null ) {
		if ( self::detected_evidence_error( $order ) ) {
			return __( 'Stored payment evidence for this order cannot be parsed, so no refund can be prepared or recorded until it is reviewed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		if ( ! self::order_is_paid( $order ) ) {
			return __( 'Refunds can only be prepared or recorded on paid USDT orders.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		// Test/no-payment markers block only when no real settled
		// money exists; real funds detected later stay refundable
		// up to the settled amount.
		$balance = is_array( $balance ) ? $balance : self::refund_balance( $order );
		$has_real = '' !== $balance['total_received']
			&& self::amount_compare( $balance['total_received'], '0' ) > 0;
		if ( 'paid_test' === self::meta_string( $order, '_usdtpay_status' ) && ! $has_real ) {
			return __( 'This order was paid in test mode (no real funds), so there is no refund to prepare or record.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		if ( '1' === self::meta_string( $order, '_usdtpay_accept_no_payment' ) && ! $has_real ) {
			return __( 'This order was accepted with no on-chain payment, so there is no USDT refund to prepare or record.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		return '';
	}

	/**
	 * Build a wallet URI for a validated refund. Equivalent to the
	 * gateway payment_uri but with canonical address/amount forms
	 * (TRON base58, TON url-safe friendly, normalized decimal), so a
	 * hex TRON or +/ TON address never produces a broken link.
	 */
	private static function refund_uri( $network, $address, $amount, $order_id ) {
		$config = USDTPay_Networks::get( $network );
		if ( null === $config ) {
			return '';
		}
		$address = self::address_for_storage( $network, $address );
		$units   = USDTPay_Validator::amount_to_base_units( $amount, (int) $config['decimals'] );
		if ( null === $units || ! USDTPay_Networks::is_valid_address( $network, $address ) ) {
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
			if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{48}$/', $address ) ) {
				return '';
			}
			// Presentation form UQ (non-bounceable) for wallets; the
			// canonical EQ form stays the internal/storage key.
			$display = USDTPay_Validator::ton_friendly_address( $address, false );
			return 'ton://transfer/' . rawurlencode( '' !== $display ? $display : $address )
				. '?jetton=' . rawurlencode( (string) $config['contract'] )
				. '&amount=' . $units
				. '&text=' . rawurlencode( 'Refund order #' . (int) $order_id );
		}
		// Unknown family: fall back to the gateway builder if present.
		if ( class_exists( 'USDTPay_Gateway' ) && method_exists( 'USDTPay_Gateway', 'payment_uri' ) ) {
			$uri = USDTPay_Gateway::payment_uri( $network, $address, $amount, 'Refund order #' . (int) $order_id );
			return is_string( $uri ) ? $uri : '';
		}
		return '';
	}

	/**
	 * AJAX: validate a refund (semantic address, own wallet, owner
	 * verdict, cumulative cap) and only then emit the wallet URI.
	 * POST order_id/network/address/amount, nonce field
	 * _usdtpay_refund_link_nonce, action usdtpay_refund_link_{order_id}.
	 */
	public static function refund_link_ajax() {
		$order_id = isset( $_POST['order_id'] ) && is_scalar( $_POST['order_id'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified below.
			? absint( wp_unslash( $_POST['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$nonce = self::post_string( '_usdtpay_refund_link_nonce' );
		if ( ! current_user_can( 'manage_woocommerce' )
			|| $order_id <= 0 || ! current_user_can( 'edit_shop_order', $order_id )
			|| '' === $nonce || ! wp_verify_nonce( $nonce, 'usdtpay_refund_link_' . $order_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ), 403 );
		}
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order || ! ( $order instanceof WC_Order ) || $order instanceof WC_Order_Refund
			|| 'usdtpay' !== $order->get_payment_method() ) {
			wp_send_json_error( array( 'message' => __( 'That is not a Zorvanx Payment Gateway for USDT order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ), 404 );
		}
		$order = self::fresh_order( $order );
		$block = self::refund_block_reason( $order );
		if ( '' !== $block ) {
			wp_send_json_error( array( 'message' => $block ), 400 );
		}
		$network = self::post_string( 'network', 32 );
		if ( null === USDTPay_Networks::get( $network ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown refund network.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ), 400 );
		}
		if ( self::post_length( 'address' ) > 128 || self::post_length( 'amount' ) > 32 ) {
			wp_send_json_error( array( 'message' => __( 'A refund field is too long.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ), 400 );
		}
		$amount = self::canonical_amount( self::post_string( 'amount', 32 ), $network );
		if ( '' === $amount ) {
			wp_send_json_error( array( 'message' => __( 'Refund amount must be a positive decimal within the precision of the refund network.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ), 400 );
		}
		$external = '1' === self::post_string( 'external_funds_confirm', 8 );
		$cap      = self::refund_cap( $order, $amount, $external );
		if ( '' !== $cap['error'] ) {
			wp_send_json_error( array( 'message' => $cap['error'] ), 400 );
		}
		// Owner-check RPC is cached and rate-limited per user.
		$rate_allowed = self::rate_sliding_allows( 'admin_refund_link_user_' . get_current_user_id(), 20 );
		if ( true !== $rate_allowed ) {
			if ( -1 === $rate_allowed ) {
				self::log( 'refund link rate table error, actor ' . self::actor() );
			}
			wp_send_json_error( array( 'message' => __( 'Too many refund link requests in the last minute; wait before retrying.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ), 429 );
		}
		$checked = self::validate_refund_address( $order, $network, self::post_string( 'address', 128 ) );
		if ( '' !== $checked['error'] ) {
			wp_send_json_error( array( 'message' => $checked['error'] ), 400 );
		}
		$uri = self::refund_uri( $network, $checked['address'], $amount, $order_id );
		if ( '' === $uri ) {
			wp_send_json_error( array( 'message' => __( 'No wallet link can be built for that address form; send manually to the canonical address shown in the order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ), 400 );
		}
		self::log( sprintf(
			'refund_link issued: order #%d network %s amount %s address_sha256 %s external %s actor %s (link does not expire; accounting counts it once)',
			$order_id,
			$network,
			$amount,
			substr( hash( 'sha256', $checked['address'] ), 0, 16 ),
			$external ? '1' : '0',
			self::actor()
		) );
		$data = array( 'uri' => $uri, 'reusable_warning' => self::refund_link_warning() );
		if ( '' !== $checked['warning'] ) {
			$data['warning'] = $checked['warning'];
		}
		wp_send_json_success( $data );
	}

	/**
	 * Archive oldest refund records beyond the 100-record cap into
	 * aggregate totals + archived TXID keys, so money and duplicate
	 * protection are never silently dropped. Mutates metas only;
	 * caller saves. Returns the kept records.
	 */
	private static function archive_refund_records( $order, $records ) {
		if ( count( $records ) <= 100 ) {
			return $records;
		}
		$archived = self::refund_archived( $order );
		$read_keys = static function ( $meta_key ) use ( $order ) {
			$keys = array();
			$raw = self::meta_string( $order, $meta_key );
			if ( '' !== $raw ) {
				$decoded = json_decode( $raw, true );
				if ( is_array( $decoded ) ) {
					foreach ( $decoded as $key ) {
						if ( is_string( $key ) ) {
							$keys[ $key ] = true;
						}
					}
				}
			}
			return $keys;
		};
		$txid_keys = $read_keys( '_usdtpay_refund_archived_txids' );
		$voided_keys = $read_keys( '_usdtpay_refund_archived_voided_txids' );
		// Prefer archiving voided records, then oldest.
		$indexed = array();
		foreach ( $records as $i => $record ) {
			$indexed[] = array( $i, $record );
		}
		usort( $indexed, static function ( $a, $b ) {
			$av = ! empty( $a[1]['voided'] ) ? 0 : 1;
			$bv = ! empty( $b[1]['voided'] ) ? 0 : 1;
			if ( $av !== $bv ) {
				return $av - $bv;
			}
			$at = ( (int) $a[1]['at'] ) - ( (int) $b[1]['at'] );
			return 0 !== $at ? $at : $a[0] - $b[0];
		} );
		$drop = array();
		$excess = count( $records ) - 100;
		foreach ( $indexed as $pair ) {
			if ( $excess <= 0 ) {
				break;
			}
			$record = $pair[1];
			if ( 'pending_record' === $record['state'] ) {
				continue;
			}
			$amount = isset( $record['amount'] ) && is_string( $record['amount'] ) ? $record['amount'] : '';
			if ( '' === $amount || 1 !== preg_match( '/^[0-9]+(\.[0-9]+)?$/', $amount ) || self::amount_compare( $amount, '0' ) <= 0 ) {
				continue; // Never archive unreadable money into a total.
			}
			$new_total = self::amount_add(
				! empty( $record['voided'] ) ? $archived['voided_total'] : $archived['total'],
				$amount
			);
			if ( '' === $new_total ) {
				continue; // Archived total unreadable: keep the record.
			}
			if ( ! empty( $record['voided'] ) ) {
				$archived['voided_total'] = $new_total;
				$archived['voided_count']++;
				$voided_keys[ self::canonical_txid_key( $record['txid'] ) ] = true;
			} else {
				$archived['total'] = $new_total;
				$archived['count']++;
				$txid_keys[ self::canonical_txid_key( $record['txid'] ) ] = true;
			}
			$drop[ $pair[0] ] = true;
			$excess--;
		}
		if ( array() === $drop ) {
			return $records;
		}
		$order->update_meta_data( '_usdtpay_refund_archived_total', $archived['total'] );
		$order->update_meta_data( '_usdtpay_refund_archived_count', $archived['count'] );
		$order->update_meta_data( '_usdtpay_refund_archived_voided_total', $archived['voided_total'] );
		$order->update_meta_data( '_usdtpay_refund_archived_voided_count', $archived['voided_count'] );
		$order->update_meta_data( '_usdtpay_refund_archived_txids', wp_json_encode( array_keys( $txid_keys ) ) );
		$order->update_meta_data( '_usdtpay_refund_archived_voided_txids', wp_json_encode( array_keys( $voided_keys ) ) );
		$kept = array();
		foreach ( $records as $i => $record ) {
			if ( ! isset( $drop[ $i ] ) ) {
				$kept[] = $record;
			}
		}
		return $kept;
	}

	/**
	 * Bare identity key of a refund TXID in any stored form: 64-hex
	 * with/without 0x in any case, TON base64/base64url of the same
	 * 32 bytes, otherwise the exact string (Solana base58).
	 */
	private static function refund_txid_bare_key( $txid ) {
		$bare = self::canonical_txid_key( $txid );
		if ( 1 === preg_match( '/^[0-9a-f]{64}$/', $bare ) ) {
			return $bare;
		}
		$ton = USDTPay_Validator::normalize_txid( trim( (string) $txid ), 'ton' );
		return '' !== $ton ? self::canonical_txid_key( $ton ) : $bare;
	}

	/** Whether a stored refund TXID form is the bare key (incl. TON). */
	private static function refund_txid_matches_key( $stored, $bare ) {
		return is_string( $stored ) && self::refund_txid_bare_key( $stored ) === $bare;
	}

	/** Whether a TXID key was archived (duplicate protection survives the cap). */
	private static function refund_txid_archived( $order, $txid ) {
		$raw = self::meta_string( $order, '_usdtpay_refund_archived_txids' );
		if ( '' === $raw ) {
			return false;
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return false;
		}
		$bare = self::refund_txid_bare_key( $txid );
		foreach ( $decoded as $key ) {
			if ( self::refund_txid_matches_key( $key, $bare ) ) {
				return true;
			}
		}
		return false;
	}

	/** Whether a TXID key was archived as VOIDED (re-recordable once). */
	private static function refund_txid_archived_voided( $order, $txid ) {
		$raw = self::meta_string( $order, '_usdtpay_refund_archived_voided_txids' );
		if ( '' === $raw ) {
			return false;
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return false;
		}
		$bare = self::refund_txid_bare_key( $txid );
		foreach ( $decoded as $key ) {
			if ( self::refund_txid_matches_key( $key, $bare ) ) {
				return true;
			}
		}
		return false;
	}

	/** Consume an archived-voided key after a successful re-record. */
	private static function consume_archived_voided_refund( $order, $txid ) {
		$raw = self::meta_string( $order, '_usdtpay_refund_archived_voided_txids' );
		$decoded = '' !== $raw ? json_decode( $raw, true ) : null;
		if ( ! is_array( $decoded ) ) {
			return;
		}
		$bare = self::refund_txid_bare_key( $txid );
		$kept = array_values( array_filter( $decoded, static function ( $key ) use ( $bare ) {
			return ! self::refund_txid_matches_key( $key, $bare );
		} ) );
		$order->update_meta_data( '_usdtpay_refund_archived_voided_txids', wp_json_encode( $kept ) );
	}

	/**
	 * Duplicate refund on ANOTHER order, any status (incl. trash/
	 * custom) and any payment method, both hash forms plus the TON
	 * base64/base64url forms, scalar (legacy), records list and
	 * archived keys. One bounded query PER clause (single meta key +
	 * form, ids only, limit 20): a single meta_query OR makes
	 * WordPress self-join the order-meta table once per clause with
	 * the key/value filter outside the joins, so the cost grows with
	 * ALL order meta (R5C-INT-01: >390 s on 86 orders). Per clause
	 * the meta_key index bounds the scan to rows carrying that key.
	 * Candidates are the union of the per-clause first 20 (a superset
	 * of the old OR query's first 20) and each is confirmed entry by
	 * entry, so a voided record elsewhere never blocks a correction.
	 *
	 * @param WC_Order $order          Order recording the refund.
	 * @param string   $normalized     Normalized refund TXID.
	 * @param string   $refund_network Refund network id.
	 * @return array{state:string,order_id:int} state: none|duplicate|
	 *         saturated (>=20 candidates, uniqueness unproven) |error
	 *         (a probe failed; uniqueness unproven). Both fail visible
	 *         at the caller, never a silent pass.
	 */
	private static function refund_duplicate_elsewhere( $order, $normalized, $refund_network ) {
		$none = array( 'state' => 'none', 'order_id' => 0 );
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return $none; // Unit harness: no order store to probe.
		}
		$bare  = self::refund_txid_bare_key( $normalized );
		$forms = array( $normalized, $bare, '0x' . $bare );
		if ( 'ton' === $refund_network && 1 === preg_match( '/^[0-9a-f]{64}$/', $bare ) ) {
			$raw_bytes = hex2bin( $bare );
			if ( false !== $raw_bytes ) {
				$forms[] = base64_encode( $raw_bytes );
				$forms[] = rtrim( strtr( base64_encode( $raw_bytes ), '+/', '-_' ), '=' );
			}
		}
		$clauses = array();
		foreach ( array_unique( $forms ) as $form ) {
			$clauses[] = array( 'key' => '_usdtpay_refund_txid', 'value' => $form );
			foreach ( array( '_usdtpay_refund_records', '_usdtpay_refund_archived_txids' ) as $like_key ) {
				$quoted    = '"' . $form . '"';
				$clauses[] = array(
					'key'     => $like_key,
					'value'   => function_exists( 'esc_like' ) ? esc_like( $quoted ) : $quoted,
					'compare' => 'LIKE',
				);
			}
		}
		$candidate_ids = array();
		foreach ( $clauses as $clause ) {
			try {
				$ids = wc_get_orders(
					array(
						// No 'exclude' (slow NOT IN): own order is filtered in
						// PHP below; limit 21 keeps the >=20 saturation test exact.
						'limit'      => 21,
						'status'     => self::all_order_statuses(),
						'orderby'    => 'ID',
						'order'      => 'ASC',
						'return'     => 'ids',
						'meta_query' => array( $clause ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- duplicate-refund guard, one key per query.
					)
				);
			} catch ( Throwable $e ) {
				return array( 'state' => 'error', 'order_id' => 0 );
			}
			if ( ! is_array( $ids ) ) {
				return array( 'state' => 'error', 'order_id' => 0 );
			}
			foreach ( $ids as $id ) {
				$id = is_object( $id ) && method_exists( $id, 'get_id' ) ? (int) $id->get_id() : (int) $id;
				if ( $id > 0 && $id !== (int) $order->get_id() ) {
					$candidate_ids[ $id ] = true;
				}
			}
		}
		$candidate_ids = array_keys( $candidate_ids );
		sort( $candidate_ids, SORT_NUMERIC );
		foreach ( $candidate_ids as $candidate_id ) {
			$other = function_exists( 'wc_get_order' ) ? wc_get_order( $candidate_id ) : false;
			if ( ! is_object( $other ) || ! method_exists( $other, 'get_id' ) ) {
				// Mentioned the TXID but cannot be read back:
				// uniqueness is unproven, fail visible.
				return array( 'state' => 'error', 'order_id' => 0 );
			}
			// LIKE can over-match: confirm a real active record
			// (legacy scalar included) or archived-active key.
			foreach ( self::refund_records( $other ) as $record ) {
				if ( ! $record['voided']
					&& self::refund_txid_matches_key( $record['txid'], $bare ) ) {
					return array( 'state' => 'duplicate', 'order_id' => $candidate_id );
				}
			}
			if ( self::refund_txid_archived( $other, $normalized ) ) {
				return array( 'state' => 'duplicate', 'order_id' => $candidate_id );
			}
		}
		if ( count( $candidate_ids ) >= 20 ) {
			// Bounded scan saturated by over-matches: fail visible
			// instead of possibly missing a duplicate past the cap.
			return array( 'state' => 'saturated', 'order_id' => 0 );
		}
		return $none;
	}

	/**
	 * Roll back claims inserted by THIS call only (never pre-existing
	 * owned claims), used when a pending refund record cannot be
	 * activated. Exact network/txid/order match in the claim ledger.
	 */
	private static function rollback_inserted_claims( $order_id, $inserted ) {
		global $wpdb;
		if ( array() === $inserted || ! isset( $wpdb ) || ! is_object( $wpdb )
			|| ! method_exists( $wpdb, 'delete' ) || ! isset( $wpdb->prefix ) ) {
			return;
		}
		foreach ( $inserted as $pair ) {
			$wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned anti-replay ledger, CAS rollback of own claims only.
				function_exists( 'usdtpay_table_name' ) ? usdtpay_table_name() : $wpdb->prefix . 'usdtpay_txids',
				array(
					'network'  => $pair[0],
					'txid'     => $pair[1],
					'order_id' => (int) $order_id,
				),
				array( '%s', '%s', '%d' )
			);
			$blog = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
			unset( self::$claim_owner_cache[ $blog . '|' . $pair[0] . '|' . self::canonical_txid_key( $pair[1] ) ] );
		}
	}

	/** Persist refund records (with archiving) + legacy last-record scalars. */
	private static function store_refund_records( $order, $records ) {
		$records = self::archive_refund_records( $order, $records );
		// Never slice silently: records that cannot be archived
		// (pending / unreadable amount) are kept beyond the cap with
		// a visible overflow marker instead of the oldest vanishing.
		$cap = max( 100, count( $records ) );
		if ( count( $records ) > 100 ) {
			$order->update_meta_data( '_usdtpay_refund_records_overflow', count( $records ) );
			self::log( sprintf( 'refund records overflow: order #%d keeps %d records (unarchivable pending/unreadable) actor %s', $order->get_id(), count( $records ), self::actor() ) );
		} else {
			$order->delete_meta_data( '_usdtpay_refund_records_overflow' );
		}
		if ( function_exists( 'usdtpay_set_meta_list' ) ) {
			usdtpay_set_meta_list( $order, '_usdtpay_refund_records', $records, $cap );
		} else {
			$order->update_meta_data( '_usdtpay_refund_records', wp_json_encode( $records ) );
		}
		$last = null;
		foreach ( $records as $record ) {
			if ( empty( $record['voided'] ) && 'pending_record' !== $record['state'] ) {
				$last = $record;
			}
		}
		if ( null !== $last ) {
			$order->update_meta_data( '_usdtpay_refund_txid', $last['txid'] );
			$order->update_meta_data( '_usdtpay_refund_network', $last['network'] );
			$order->update_meta_data( '_usdtpay_refund_amount', $last['amount'] );
			$order->update_meta_data( '_usdtpay_refund_address', $last['address'] );
			$order->update_meta_data( '_usdtpay_refund_at', $last['at'] );
			$order->update_meta_data( '_usdtpay_refund_by', $last['by'] );
			$order->update_meta_data( '_usdtpay_refund_verified', '0' );
			$order->update_meta_data( '_usdtpay_refund_external_funds', ! empty( $last['external_funds'] ) ? '1' : '0' );
		} elseif ( array() !== $records ) {
			// All voided/pending: legacy scalars must not keep
			// presenting a voided refund as the last refund in CSV /
			// privacy export. (Empty list keeps scalars: they are the
			// legacy synthesis source.)
			foreach ( array( '_usdtpay_refund_txid', '_usdtpay_refund_network', '_usdtpay_refund_amount', '_usdtpay_refund_address', '_usdtpay_refund_at', '_usdtpay_refund_by', '_usdtpay_refund_verified', '_usdtpay_refund_external_funds' ) as $scalar_key ) {
				$order->delete_meta_data( $scalar_key );
			}
		}
		return $records;
	}

	/**
	 * Void a refund record (correction path): it stops counting
	 * toward the refunded total, its TXID claim is KEPT (never freed
	 * to pay another order), and the order status is recalculated.
	 * The corrected refund is then recorded as a new record.
	 */
	private static function refund_void( $order ) {
		$back = wp_get_referer();
		$back = $back ? $back : self::return_url( $order->get_id() );
		$lock_name = 'usdtpay_o_' . $order->get_id();
		if ( ! self::acquire_lock( $lock_name, 5 ) ) {
			self::notice( 'warning', __( 'Another operation for this order is in progress; wait a moment and retry. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			self::redirect( $back );
		}
		try {
			$order = self::fresh_order( $order );
			$reason = self::post_string( 'refund_void_reason', 500 );
			$txid = self::post_string( 'refund_void_txid', 128 );
			$at = (int) self::post_string( 'refund_void_at', 32 );
			if ( '' === $reason || '' === $txid ) {
				self::notice( 'error', __( 'Voiding a refund record needs the record TXID and a reason; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				self::redirect( $back );
			}
			$records = self::refund_records( $order );
			$found = false;
			foreach ( $records as $i => $record ) {
				if ( self::txid_identity_key( $record['network'], $record['txid'] )
					!== self::txid_identity_key( $record['network'], $txid ) ) {
					continue;
				}
				if ( $at > 0 && (int) $record['at'] !== $at ) {
					continue;
				}
				if ( $record['voided'] || 'pending_record' === $record['state'] ) {
					self::notice( 'info', __( 'That refund record is already voided or still pending; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
					self::redirect( $back );
				}
				$records[ $i ]['voided'] = true;
				$records[ $i ]['state'] = 'voided';
				$records[ $i ]['voided_at'] = time();
				$records[ $i ]['voided_by'] = self::actor();
				$records[ $i ]['void_reason'] = $reason;
				$found = true;
				break;
			}
			if ( ! $found ) {
				self::notice( 'error', __( 'That refund record was not found on this order (archived records cannot be voided individually); nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				self::redirect( $back );
			}
			self::store_refund_records( $order, $records );
			$saved = $order->save();
			if ( false === $saved || 0 === (int) $saved ) {
				self::notice( 'error', __( 'The void could not be saved; nothing was changed. Review and retry.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				self::redirect( $back );
			}
			$order = self::fresh_order( $order );
			$balance = self::refund_balance( $order );
			$status_warning = '';
			if ( 'refunded' === $order->get_status()
				&& ( ( '' !== $balance['remaining_refundable']
						&& self::amount_compare( $balance['remaining_refundable'], '0' ) > 0 )
					|| ( '' !== $balance['external_allowance']
						&& self::amount_compare( $balance['external_allowance'], '0' ) > 0 ) ) ) {
				$final = function_exists( 'usdtpay_gateway_option' )
					? (string) usdtpay_gateway_option( 'final_status', 'processing' ) : 'processing';
				if ( ! in_array( $final, array( 'processing', 'completed', 'on-hold' ), true ) ) {
					$final = 'processing';
				}
				$result = false;
				try {
					$result = $order->update_status( $final, __( 'Refund record voided; refundable balance reopened.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				} catch ( Throwable $e ) {
					$result = false;
				}
				if ( false === $result || $order->get_status() !== $final ) {
					$order->update_meta_data( '_usdtpay_refund_status_pending', $final );
					$order->update_meta_data( '_usdtpay_refund_status_attempts', 0 );
					$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
					$order->save();
					$status_warning = __( 'The void is recorded and the refundable balance reopened, but the order status could not be moved back from refunded; it will be retried automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
				} else {
					$order->delete_meta_data( '_usdtpay_refund_status_pending' );
					$order->delete_meta_data( '_usdtpay_refund_status_attempts' );
					$order->save();
				}
			}
			$order->add_order_note(
				sprintf(
					/* translators: 1: actor, 2: refund txid, 3: reason, 4: refunded total, 5: remaining */
					__( 'Refund record VOIDED by %1$s. TXID: %2$s. Reason: %3$s. It no longer counts toward the refunded total, but its TXID claim is kept and can never pay another order. Recorded refunds now total %4$s USDT; refundable left: %5$s USDT. Record the corrected refund as a new record.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					self::actor(),
					self::shown_txid( $txid ),
					$reason,
					'' !== $balance['refunded_total'] ? $balance['refunded_total'] : '?',
					'' !== $balance['remaining_refundable'] ? $balance['remaining_refundable'] : '?'
				)
			);
			self::log( sprintf( 'refund_void: order #%d txid %s actor %s', $order->get_id(), self::shown_txid( $txid ), self::actor() ) );
			self::notice(
				'' !== $status_warning ? 'warning' : 'success',
				sprintf(
					/* translators: %d: order id */
					__( 'Refund record voided on order #%d; its TXID claim was kept.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$order->get_id()
				),
				array_filter( array( $status_warning ) )
			);
			self::redirect( $back );
		} finally {
			self::release_lock( $lock_name );
		}
	}


	private static function refund_record_locked( $order, $back ) {
		$fail = static function ( $message ) use ( $back ) {
			self::notice( 'error', $message );
			self::redirect( $back );
		};
		$block = self::refund_block_reason( $order );
		if ( '' !== $block ) {
			$fail( $block . ' ' . __( 'Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		}
		if ( self::post_length( 'refund_txid' ) > 128
			|| self::post_length( 'refund_address' ) > 128
			|| self::post_length( 'refund_amount' ) > 32 ) {
			$fail( __( 'A refund field is too long; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		}
		$network  = self::meta_string( $order, '_usdtpay_network' );
		$detected = self::meta_string( $order, '_usdtpay_detected_network' );
		$refund_network = self::post_string( 'refund_network', 32 );
		if ( '' === $refund_network ) {
			$balance_default = self::refund_balance( $order );
			$refund_network = '' !== $balance_default['principal_network']
				? $balance_default['principal_network'] : $network;
		}
		if ( null === USDTPay_Networks::get( $refund_network ) ) {
			$fail( __( 'Unknown refund network; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		}
		$raw = self::post_string( 'refund_txid', 128 );
		if ( '' === $raw ) {
			$fail( __( 'Refund TXID is empty; existing records were kept.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		}
		$normalized = USDTPay_Validator::normalize_txid( $raw, $refund_network );
		if ( '' === $normalized ) {
			$fail( sprintf(
				/* translators: %s: network label */
				__( 'That refund TXID does not have the right format for %s; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				USDTPay_Gateway::network_label( $refund_network )
			) );
		}
		$amount = self::canonical_amount( self::post_string( 'refund_amount', 32 ), $refund_network );
		if ( '' === $amount ) {
			$fail( __( 'Refund amount is required and must be a positive decimal within the precision of the refund network; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		}
		$external = '1' === self::post_string( 'refund_external_funds_confirm', 8 )
			|| '1' === self::post_string( 'external_funds_confirm', 8 );
		// Idempotent exact re-submit first: before the cap (which it
		// may have exhausted) and before any owner-check RPC.
		foreach ( self::refund_records( $order ) as $existing_record ) {
			if ( ! $existing_record['voided']
				&& 'pending_record' !== $existing_record['state']
				&& self::canonical_txid_key( $existing_record['txid'] ) === self::canonical_txid_key( $normalized )
				&& $existing_record['amount'] === $amount
				&& $existing_record['network'] === $refund_network
				&& self::canonical_address( $refund_network, $existing_record['address'] )
					=== self::canonical_address( $refund_network, self::post_string( 'refund_address', 128 ) ) ) {
				self::notice( 'info', __( 'That refund is already recorded exactly as submitted (not verified on-chain); nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				self::redirect( $back );
			}
		}
		// A pending_record RESERVES cap, so its exact re-submit must
		// not be blocked by its own reservation; a pending record
		// with different details is a duplicate, never cap-masked.
		$pending_exact = null;
		foreach ( self::refund_records( $order ) as $existing_record ) {
			if ( $existing_record['voided'] || 'pending_record' !== $existing_record['state']
				|| self::txid_identity_key( $existing_record['network'], $existing_record['txid'] )
					!== self::txid_identity_key( $refund_network, $normalized ) ) {
				continue;
			}
			if ( $existing_record['amount'] === $amount && $existing_record['network'] === $refund_network
				&& self::canonical_address( $refund_network, $existing_record['address'] )
					=== self::canonical_address( $refund_network, self::post_string( 'refund_address', 128 ) ) ) {
				$pending_exact = $existing_record;
			} else {
				$fail( __( 'That refund TXID is already pending record on this order with different details; records are never overwritten and a pending record cannot be voided. Re-submit the exact pending refund to resume it, or review the order manually. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			}
		}
		if ( null !== $pending_exact ) {
			$balance_now = self::refund_balance( $order );
			$cap = array(
				'remaining' => '' !== $balance_now['remaining_refundable']
					? self::amount_add( $balance_now['remaining_refundable'], $amount ) : $amount,
				'error'     => '',
				'external'  => ! empty( $pending_exact['external_funds'] ),
			);
		} else {
			$cap = self::refund_cap( $order, $amount, $external );
		}
		if ( '' !== $cap['error'] ) {
			$fail( $cap['error'] . ' ' . __( 'Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		}
		// Owner-check RPC in recording is rate-limited like the link
		// (separate bucket: link+record is one legitimate flow).
		$record_rate = self::rate_sliding_allows( 'admin_refund_record_user_' . get_current_user_id(), 20 );
		if ( true !== $record_rate ) {
			if ( -1 === $record_rate ) {
				self::log( 'refund record rate table error, actor ' . self::actor() );
			}
			$fail( __( 'Too many refund recording attempts in the last minute; wait before retrying. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		}
		$checked = self::validate_refund_address( $order, $refund_network, self::post_string( 'refund_address', 128 ) );
		if ( '' !== $checked['error'] ) {
			$fail( $checked['error'] . ' ' . __( 'Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		}
		$address = $checked['address'];

		// Never a payment TXID of this order, in any form/network.
		foreach ( self::payment_evidence( $order ) as $payment ) {
			if ( self::canonical_txid_key( $payment['txid'] ) === self::canonical_txid_key( $normalized ) ) {
				$fail( __( 'That is a payment TXID of this order, not a refund; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			}
		}
		$stored_primary = self::meta_string( $order, '_usdtpay_txid' );
		if ( '' !== $stored_primary
			&& self::canonical_txid_key( $stored_primary ) === self::canonical_txid_key( $normalized ) ) {
			$fail( __( 'That is the payment TXID of this order, not a refund; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		}

		// Idempotent exact re-submit; same TXID with different details
		// is a duplicate, never an overwrite. Partial/multiple refunds
		// accumulate as separate records.
		$records = self::refund_records( $order );
		$resume_pending = false;
		foreach ( $records as $record ) {
			if ( self::txid_identity_key( $record['network'], $record['txid'] )
				!== self::txid_identity_key( $refund_network, $normalized ) ) {
				continue; // Same hash on another network is another refund.
			}
			if ( $record['voided'] ) {
				continue; // Correction path: same TXID may be re-recorded.
			}
			$exact = $record['amount'] === $amount && $record['network'] === $refund_network
				&& self::canonical_address( $refund_network, $record['address'] ) === self::canonical_address( $refund_network, $address );
			if ( 'pending_record' === $record['state'] && $exact ) {
				$resume_pending = true;
				continue;
			}
			if ( $exact ) {
				self::notice( 'info', __( 'That refund is already recorded exactly as submitted (not verified on-chain); nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				self::redirect( $back );
			}
			$fail( __( 'That refund TXID is already recorded on this order with different details; records are never overwritten. Void it with a reason first if it is wrong. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		}
		$archived_voided = ! $resume_pending
			&& self::refund_txid_archived_voided( $order, $normalized )
			&& ! self::refund_txid_archived( $order, $normalized );
		if ( ! $resume_pending && ! $archived_voided && self::refund_txid_archived( $order, $normalized ) ) {
			$fail( __( 'That refund TXID was already recorded on this order and archived; it cannot be recorded again. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		}

		// Serialize the same refund TXID across orders by canonical
		// key (TRON bare hex and EVM 0x form are the same lock).
		$txid_lock = 'usdtpay_rf_' . substr( hash( 'sha256', self::canonical_txid_key( $normalized ) ), 0, 40 );
		if ( ! self::acquire_lock( $txid_lock, 5 ) ) {
			$fail( __( 'That refund TXID is being recorded elsewhere right now; retry in a moment. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		}
		try {
			// Claim check in EVERY network where the hash normalizes,
			// then claim it there so it can never pay another order.
			foreach ( array_keys( USDTPay_Networks::all() ) as $claim_network ) {
				foreach ( self::txid_forms_for_network( $raw, $claim_network ) as $form ) {
				$owner = self::claim_owner( $claim_network, $form );
				if ( $owner > 0 && $owner !== $order->get_id() ) {
					$fail( sprintf(
						/* translators: %d: order id */
						__( 'That TXID is recorded as the payment of order #%d, so it cannot also be a refund; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						$owner
					) );
				}
				}
			}
			// Duplicate refund on another order (bounded per-clause
			// probes, see refund_duplicate_elsewhere: R5C-INT-01).
			$bare      = self::canonical_txid_key( $normalized );
			$duplicate = self::refund_duplicate_elsewhere( $order, $normalized, $refund_network );
			if ( 'duplicate' === $duplicate['state'] ) {
				$fail( sprintf(
					/* translators: %d: order id */
					__( 'That refund TXID is already recorded on order #%d; nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$duplicate['order_id']
				) );
			}
			if ( 'saturated' === $duplicate['state'] ) {
				$fail( __( 'Too many orders mention that refund TXID to prove it is not a duplicate; review manually. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			}
			if ( 'error' === $duplicate['state'] ) {
				$fail( __( 'The duplicate-refund check could not be completed, so it cannot be proven that TXID is not already recorded elsewhere; review manually. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			}
			// Pending-record protocol (no anti-replay window, no burnt
			// claims): save a pending_record first, claim every form,
			// then activate. Claim failure rolls the pending record
			// back and releases only claims inserted by this call.
			// Activation failure leaves pending + owned claims so the
			// exact re-submit resumes instead of double-recording.
			$record = array(
				'txid'     => $normalized,
				'network'  => $refund_network,
				'amount'   => $amount,
				'address'  => $address,
				'at'       => time(),
				'by'       => self::actor(),
				'verified' => false,
				'state'    => 'pending_record',
			);
			if ( $cap['external'] ) {
				$record['external_funds'] = true;
			}
			if ( ! $resume_pending ) {
				$records[] = $record;
				self::store_refund_records( $order, $records );
				$saved = $order->save();
				if ( false === $saved || 0 === (int) $saved ) {
					$fail( __( 'The refund record could not be saved, so it was NOT recorded and no TXID claim was made. Do not send another refund based on this attempt; review the order and retry recording.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				}
				$order = self::fresh_order( $order );
				$records = self::refund_records( $order );
			}
			$inserted_claims = array();
			$claim_failure = '';
			foreach ( array_keys( USDTPay_Networks::all() ) as $claim_network ) {
				foreach ( self::txid_forms_for_network( $raw, $claim_network ) as $form ) {
					$outcome = function_exists( 'usdtpay_claim_txid_detailed' )
						? usdtpay_claim_txid_detailed( $claim_network, $form, $order->get_id() )
						: ( function_exists( 'usdtpay_claim_txid' ) && usdtpay_claim_txid( $claim_network, $form, $order->get_id() ) ? 'inserted' : 'error' );
					if ( 'inserted' === $outcome ) {
						$inserted_claims[] = array( $claim_network, $form );
						continue;
					}
					if ( 'owned' === $outcome ) {
						continue;
					}
					$claim_failure = 'replay' === $outcome ? 'replay' : 'error';
					break 2;
				}
			}
			if ( '' !== $claim_failure ) {
				// Roll back pending record + only our inserted claims.
				$kept = array();
				foreach ( self::refund_records( $order ) as $stored ) {
					if ( 'pending_record' === $stored['state']
						&& self::canonical_txid_key( $stored['txid'] ) === $bare ) {
						continue;
					}
					$kept[] = $stored;
				}
				self::store_refund_records( $order, $kept );
				$order->save();
				self::rollback_inserted_claims( $order->get_id(), $inserted_claims );
				if ( 'replay' === $claim_failure ) {
					$fail( __( 'That TXID was just claimed as the payment of another order, so it cannot also be a refund; the pending record was rolled back. Nothing was recorded.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				}
				$fail( __( 'The anti-replay claim for that refund TXID failed with a database error; the pending record was rolled back and no claim was kept. Nothing was recorded. Retry in a moment.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			}
			// Activate.
			$activated = array();
			foreach ( self::refund_records( $order ) as $stored ) {
				if ( 'pending_record' === $stored['state']
					&& self::canonical_txid_key( $stored['txid'] ) === $bare ) {
					$stored['state'] = 'recorded';
					if ( $cap['external'] ) {
						$stored['external_funds'] = true;
					}
				}
				$activated[] = $stored;
			}
			self::store_refund_records( $order, $activated );
			$saved = $order->save();
			if ( false === $saved || 0 === (int) $saved ) {
				$fail( __( 'The refund record is pending and its TXID claim is kept for this order, but activation could not be saved. Re-submit the exact same refund to resume; do not send another refund.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			}
			$fresh = self::fresh_order( $order );
			$found = false;
			foreach ( self::refund_records( $fresh ) as $stored ) {
				if ( self::canonical_txid_key( $stored['txid'] ) === $bare
					&& ! $stored['voided'] && 'pending_record' !== $stored['state'] ) {
					$found = true;
				}
			}
			if ( $found && $archived_voided ) {
				self::consume_archived_voided_refund( $fresh, $normalized );
				$fresh->save();
			}
			if ( ! $found && ! self::refund_txid_archived( $fresh, $normalized ) ) {
				$fail( __( 'The refund record did not persist on re-read; it stays pending with its TXID claim kept for this order. Re-submit the exact same refund to resume; do not send another refund.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			}
			$order = $fresh;
		} finally {
			self::release_lock( $txid_lock );
		}

		$balance_after  = self::refund_balance( $order );
		$refunded_total = $balance_after['refunded_total'];
		$remaining      = $balance_after['remaining_refundable'];
		$external_left  = $balance_after['external_allowance'];
		$fully          = '' !== $refunded_total && self::amount_compare( $refunded_total, '0' ) > 0
			&& ( ( '' !== $remaining && self::amount_compare( $remaining, '0' ) <= 0 )
				|| ( $cap['external'] && '' !== $external_left && self::amount_compare( $external_left, '0' ) <= 0 ) );
		$remaining_shown = '' !== $remaining ? $remaining
			: ( '' !== $external_left ? $external_left : '?' );
		$status_warning = '';
		if ( $fully && 'refunded' !== $order->get_status() ) {
			$result = false;
			try {
				$result = $order->update_status( 'refunded', __( 'USDT refund recorded in full (not verified on-chain).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			} catch ( Throwable $e ) {
				$result = false;
			}
			if ( false === $result || 'refunded' !== $order->get_status() ) {
				$order->update_meta_data( '_usdtpay_refund_status_pending', 'refunded' );
				$order->update_meta_data( '_usdtpay_refund_status_attempts', 0 );
				$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
				$order->save();
				$status_warning = __( 'The refund is recorded in full but the order status could not be moved to refunded; it will be retried automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
			} else {
				$order->delete_meta_data( '_usdtpay_refund_status_pending' );
				$order->delete_meta_data( '_usdtpay_refund_status_attempts' );
				$order->save();
			}
		}
		$order->add_order_note(
			sprintf(
				/* translators: 1: actor, 2: amount, 3: network label, 4: address, 5: refund txid, 6: refunded total, 7: remaining */
				__( 'Assisted refund recorded by %1$s (sent by merchant from their own wallet; NOT VERIFIED ON-CHAIN): %2$s USDT on %3$s to %4$s. Refund TXID: %5$s. Recorded refunds now total %6$s USDT; refundable left: %7$s USDT. This record does not create a WooCommerce refund or restock items; create the WooCommerce refund manually if your accounting needs it.%8$s%9$s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				self::actor(),
				$amount,
				USDTPay_Gateway::network_label( $refund_network ),
				$address,
				$normalized,
				$refunded_total,
				$remaining_shown,
				$cap['external'] ? ' ' . __( 'Funds were confirmed as received outside this plugin (external funds).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) : '',
				'' !== $checked['warning'] ? ' ' . $checked['warning'] : ''
			)
		);
		self::log( sprintf( 'refund_record: order #%d txid %s network %s amount %s address %s refunded_total %s remaining %s verified=0 actor %s', $order->get_id(), $normalized, $refund_network, $amount, $address, $refunded_total, $remaining, self::actor() ) );
		$warnings = array_filter( array( $status_warning, $checked['warning'] ) );
		self::notice(
			array() !== $warnings ? 'warning' : 'success',
			sprintf(
				/* translators: 1: order id, 2: remaining refundable */
				__( 'Refund recorded on order #%1$d (not verified on-chain). Refundable left: %2$s USDT.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$order->get_id(),
				$remaining_shown
			),
			array_values( $warnings )
		);
		self::redirect( $back );
	}

	/* ------------------------------------------------------------------
	 * CSV export
	 * ------------------------------------------------------------------ */

	/**
	 * Neutralize a spreadsheet-formula cell (OWASP CSV injection).
	 * Pure numbers (including negative totals) are left alone; any
	 * leading whitespace/control characters are skipped when probing
	 * for the first significant character, and a value starting with a
	 * control character is prefixed as well.
	 *
	 * @param mixed $value Cell value.
	 * @return string
	 */
	private static function csv_cell( $value ) {
		$value = is_scalar( $value ) ? (string) $value : '';
		if ( '' === $value ) {
			return $value;
		}
		if ( ! is_numeric( $value ) ) {
			// Probe past ASCII and Unicode whitespace/BOM/zero-width
			// characters some spreadsheets strip before evaluating.
			$probe = preg_replace( '/^[\s\p{Z}\p{Cf}\p{Mn}\x{FEFF}\x{115F}\x{3164}\x{2800}]+/u', '', $value );
			if ( null === $probe ) {
				// Non-UTF-8: probe past ASCII controls/space and
				// high bytes a spreadsheet may strip or mangle.
				$probe = $value;
				while ( '' !== $probe && ( ord( $probe[0] ) <= 32 || ord( $probe[0] ) >= 127 ) ) {
					$probe = substr( $probe, 1 );
				}
			}
			if ( '' !== $probe && ( false !== strpos( '=+-@|%', $probe[0] )
				|| in_array( substr( $probe, 0, 3 ), array( "\xEF\xBC\x9D", "\xEF\xBC\x8B", "\xEF\xBC\x8D", "\xEF\xBC\xA0" ), true ) ) ) {
				$value = "'" . $value;
			} elseif ( ord( $value[0] ) < 32 || 127 === ord( $value[0] ) ) {
				$value = "'" . $value;
			}
		}
		// Quote cells containing the comma delimiter, quotes, line
		// breaks OR ';' (the delimiter in many locales): an unquoted
		// "x;=2+5" would split into a formula cell there. csv_line()
		// joins pre-encoded cells, so this never double-quotes.
		if ( false !== strpbrk( $value, ",\";\r\n\t|\x0B\x0C\x00" )
			|| false !== strpos( $value, "\xC2\x85" )
			|| false !== strpos( $value, "\xE2\x80\xA8" )
			|| false !== strpos( $value, "\xE2\x80\xA9" ) ) {
			$value = '"' . str_replace( '"', '""', $value ) . '"';
		}
		return $value;
	}

	/** One CSV line from pre-encoded csv_cell() values. */
	private static function csv_line( $cells ) {
		return implode( ',', array_map( array( __CLASS__, 'csv_cell' ), $cells ) ) . "\r\n";
	}

	/** Write a whole CSV line, looping over partial writes. */
	private static function csv_write( $out, $line ) {
		$length = strlen( $line );
		$written = 0;
		while ( $written < $length ) {
			$result = fwrite( $out, substr( $line, $written ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streaming download.
			if ( false === $result || 0 === $result ) {
				return false;
			}
			$written += $result;
		}
		return true;
	}

	/**
	 * Keyset snapshot source for the export: direct ID queries
	 * (HPOS wc_orders or legacy posts+postmeta) so batches are
	 * ID > last AND ID <= max, never offset over a live set.
	 * Returns array{count:int,max_id:int,ids:callable}|null when the
	 * direct source is unavailable (caller then exports by offset
	 * with an honestly incomplete trailer, never a false complete).
	 */
	private static function export_keyset_source( $statuses ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->prefix )
			|| ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_results' )
			|| ! method_exists( $wpdb, 'get_row' ) ) {
			return null;
		}
		$db_statuses = array();
		foreach ( $statuses as $status ) {
			$db_statuses[] = 'trash' === $status ? 'trash' : 'wc-' . $status;
		}
		$placeholders = implode( ',', array_fill( 0, count( $db_statuses ), '%s' ) );
		$hpos = false;
		if ( class_exists( 'Automattic\\WooCommerce\\Utilities\\OrderUtil' )
			&& method_exists( 'Automattic\\WooCommerce\\Utilities\\OrderUtil', 'custom_orders_table_usage_is_enabled' ) ) {
			try {
				$hpos = (bool) Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
			} catch ( Throwable $e ) {
				$hpos = false;
			}
		} elseif ( function_exists( 'get_option' ) ) {
			$hpos = 'yes' === get_option( 'woocommerce_custom_orders_table_enabled' );
		}
		if ( $hpos ) {
			$table = $wpdb->prefix . 'wc_orders';
			$where = "payment_method = %s AND type = 'shop_order' AND status IN ({$placeholders})";
			$args = array_merge( array( 'usdtpay' ), $db_statuses );
			$id_column = 'id';
			$from = $table;
		} else {
			$posts = isset( $wpdb->posts ) ? $wpdb->posts : $wpdb->prefix . 'posts';
			$postmeta = isset( $wpdb->postmeta ) ? $wpdb->postmeta : $wpdb->prefix . 'postmeta';
			$from = "{$posts} p INNER JOIN {$postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_payment_method' AND pm.meta_value = %s";
			$where = "p.post_type = 'shop_order' AND p.post_status IN ({$placeholders})";
			$args = array_merge( array( 'usdtpay' ), $db_statuses );
			$id_column = 'p.ID';
		}
		try {
			$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- live CSV snapshot count/max, caching would falsify completeness proof.
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT {$id_column}) AS c, COALESCE(MAX({$id_column}),0) AS m FROM {$from} WHERE {$where}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders are in $where (%s list built from count), values spread below.
					...$args
				)
			);
		} catch ( Throwable $e ) {
			return null;
		}
		if ( ! is_object( $row ) || ! isset( $row->c, $row->m ) || ! is_numeric( $row->c ) ) {
			return null;
		}
		$max_id = (int) $row->m;
		$ids = static function ( $last_id, $limit ) use ( $wpdb, $from, $where, $args, $id_column, $max_id ) {
			try {
				$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- live CSV keyset batch within snapshot.
					$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where carries the %s status placeholders, args spread below.
						"SELECT DISTINCT {$id_column} AS id FROM {$from} WHERE {$where} AND {$id_column} > %d AND {$id_column} <= %d ORDER BY {$id_column} ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where carries the %s status placeholders, args spread below.
						...array_merge( $args, array( (int) $last_id, $max_id, (int) $limit ) )
					)
				);
			} catch ( Throwable $e ) {
				return null;
			}
			if ( ! is_array( $rows ) ) {
				return null;
			}
			$out = array();
			foreach ( $rows as $r ) {
				if ( is_object( $r ) && isset( $r->id ) ) {
					$out[] = (int) $r->id;
				}
			}
			return $out;
		};
		return array( 'count' => (int) $row->c, 'max_id' => $max_id, 'ids' => $ids );
	}

	/**
	 * CSV export of ALL USDT orders (all statuses incl. custom/trash,
	 * ignoring the list filter — the button says so). Snapshot
	 * count+max_id first, then keyset ID batches (ID > last AND
	 * ID <= max) fetched by post__in; orders entering after the
	 * snapshot are excluded, leaving/changing orders still paint a
	 * row or count as missing. Without the direct keyset source the
	 * export falls back to offset batches and the trailer says
	 * incomplete_snapshot_unproven — never a false complete.
	 * Memory is O(batch): duplicate check is last-seen ID, missing
	 * is a counter plus a 20-ID sample. Every write is checked;
	 * rows count only after a full line write. Global lock (with
	 * per-batch heartbeat) + cooldown after a verified header.
	 */
	private static function export_csv() {
		if ( ! current_user_can( 'manage_woocommerce' )
			|| ! current_user_can( 'edit_others_shop_orders' ) ) {
			wp_die( esc_html__( 'Forbidden.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 403 );
		}
		$lock_name = 'usdtpay_csv_export';
		if ( ! self::acquire_lock( $lock_name, 0 ) ) {
			self::notice( 'warning', __( 'A CSV export is already running; wait for it to finish.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			self::redirect( self::return_url() );
		}
		$cooldown_key = 'usdtpay_csv_cooldown';
		if ( get_transient( $cooldown_key ) ) {
			self::release_lock( $lock_name );
			self::notice( 'warning', __( 'A CSV export ran in the last minute; wait before exporting again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			self::redirect( self::return_url() );
		}
		$rows      = 0;
		$completed = false;
		register_shutdown_function(
			static function () use ( &$rows, &$completed ) {
				if ( ! $completed ) {
					self::log( sprintf( 'export aborted: %d rows written before termination, actor %s', $rows, self::actor() ) );
				}
			}
		);
		try {
			$statuses = self::all_order_statuses();
			// Bounded memory: snapshot count+max first, then ID
			// batches of 500. Keyset (ID > last AND ID <= max) when
			// the direct source is available; offset fallback is
			// exported with an incomplete trailer, never complete.
			$expected_total = null;
			$max_id = 0;
			$keyset = self::export_keyset_source( $statuses );
			$snapshot_proven = null !== $keyset;
			if ( $snapshot_proven ) {
				$expected_total = $keyset['count'];
				$max_id = $keyset['max_id'];
			} elseif ( function_exists( 'wc_get_orders' ) ) {
				$count_probe = wc_get_orders(
					array(
						'limit'          => 1,
						'payment_method' => 'usdtpay',
						'status'         => $statuses,
						'paginate'       => true,
						'return'         => 'ids',
					)
				);
				if ( is_object( $count_probe ) && isset( $count_probe->total ) ) {
					$expected_total = (int) $count_probe->total;
				}
				$max_probe = wc_get_orders(
					array(
						'limit'          => 1,
						'payment_method' => 'usdtpay',
						'status'         => $statuses,
						'orderby'        => 'ID',
						'order'          => 'DESC',
						'return'         => 'ids',
					)
				);
				if ( is_array( $max_probe ) && array() !== $max_probe ) {
					$max_id = (int) $max_probe[0];
				} elseif ( ! is_array( $max_probe ) ) {
					$expected_total = null;
				}
			}
			if ( null === $expected_total ) {
				self::log( 'export aborted before output: order count probe failed, actor ' . self::actor() );
				self::notice( 'error', __( 'CSV export could not count the orders, so nothing was exported. Retry in a moment.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				$completed = true;
				self::redirect( self::return_url() );
			}
			while ( ob_get_level() > 0 ) {
				ob_end_clean();
			}
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="usdt-payments.csv"' );
			header( 'Cache-Control: no-store, private, max-age=0' );
			header( 'Pragma: no-cache' );
			header( 'Expires: 0' );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'X-USDTPay-Export-Scope: all-usdt-orders-all-statuses' );
			$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming download.
			if ( false === $out ) {
				self::log( 'export failed: could not open php://output, actor ' . self::actor() );
				$completed = true;
				return;
			}
			$header = array(
				'order_id', 'date', 'order_status', 'payment_state', 'network', 'txid',
				'expected_usdt_amount', 'received_usdt_amount', 'detected_network',
				'detected_txid', 'paid_at', 'fiat_total', 'currency', 'refund_txid',
				'refund_amount', 'refund_network', 'accept_reason',
				'detected_received_usdt_amount', 'partial_payments_json',
				'detected_all_json', 'payments_json', 'refund_address',
				'refund_at', 'refund_by', 'refund_records_json',
				'refund_verified', 'is_test', 'accepted_partial_total',
				'remaining_amount', 'refunded_total_usdt_amount',
				// Appended: detail/trailer columns, positions above unchanged.
				'second_payments_json', 'follow_payments_json',
				'detected_received_incomplete', 'last_refund_txid',
				'last_refund_amount', 'last_refund_network',
				'last_refund_external_funds', 'refund_voided_total_usdt_amount',
				'refund_archived_total_usdt_amount', 'refund_archived_count',
				'export_status', 'export_expected_rows', 'export_written_rows',
				'export_missing_count', 'export_missing_ids_sample',
				'export_duplicate_count',
			);
			$missing = array(); // Sample only (<=20); count is separate.
			$missing_count = 0;
			$duplicates = 0;
			$chunk_error = '';
			if ( ! self::csv_write( $out, self::csv_line( $header ) ) ) {
				$chunk_error = 'write_header';
			} else {
				set_transient( $cooldown_key, 1, MINUTE_IN_SECONDS );
			}
			$batch_size = 500;
			$batch_count = $expected_total > 0 ? (int) ceil( $expected_total / $batch_size ) : 0;
			$last_id = 0;
			$last_seen_id = 0;
			for ( $batch = 1; $batch <= $batch_count && '' === $chunk_error; $batch++ ) {
				if ( function_exists( 'usdtpay_lock_still_held' )
					&& ! usdtpay_lock_still_held( $lock_name ) ) {
					$chunk_error = 'lock_lost';
					break;
				}
				if ( $snapshot_proven ) {
					$ids = call_user_func( $keyset['ids'], $last_id, $batch_size );
				} else {
					$ids = wc_get_orders(
						array(
							'limit'          => $batch_size,
							'page'           => $batch,
							'payment_method' => 'usdtpay',
							'status'         => $statuses,
							'orderby'        => 'ID',
							'order'          => 'ASC',
							'return'         => 'ids',
						)
					);
				}
				if ( ! is_array( $ids ) ) {
					$chunk_error = 'id_batch_' . $batch;
					break;
				}
				$ids = array_values( array_map( 'intval', $ids ) );
				if ( array() === $ids ) {
					if ( $snapshot_proven ) {
						break; // Keyset exhausted (deletions: trailer tells).
					}
					continue;
				}
				$last_id = max( $ids );
				// Fetch by post__in WITHOUT re-filtering method/status:
				// an order that changed inside the batch is still a row,
				// never a silent hole. post__in, not include:
				// wc_get_orders() ignores 'include' on WooCommerce
				// 11.4/HPOS, which returned the store's first orders
				// and dropped the newest USDT rows (R4-INT-03, verified
				// live; post__in filters on HPOS and legacy CPT).
				$orders = wc_get_orders(
					array(
						'limit'    => count( $ids ),
						'post__in' => $ids,
						// Snapshot IDs are fetched whatever their
						// current status (incl. draft): the row paints
						// current values, never a silent hole.
						'status'   => array_merge( $statuses, array( 'draft', 'checkout-draft', 'auto-draft' ) ),
						'orderby'  => 'ID',
						'order'    => 'ASC',
					)
				);
				if ( ! is_array( $orders ) ) {
					$chunk_error = 'fetch_batch_' . $batch;
					break;
				}
				$in_snapshot = array_fill_keys( $ids, true );
				$written_here = array();
				foreach ( $orders as $order ) {
					if ( ! is_object( $order ) || ! isset( $in_snapshot[ $order->get_id() ] ) ) {
						continue;
					}
					if ( isset( $written_here[ $order->get_id() ] )
						|| $order->get_id() <= $last_seen_id ) {
						$duplicates++;
						continue;
					}
					$last_seen_id = $order->get_id();
					$paid_at       = (int) self::meta_string( $order, '_usdtpay_paid_at' );
					$refund_at     = (int) self::meta_string( $order, '_usdtpay_refund_at' );
					$detected_list = self::detected_pairs_list( $order );
					$detected_sum  = '';
					$detected_incomplete = '0';
					foreach ( $detected_list as $pair ) {
						if ( '' !== $pair['amount'] ) {
							$detected_sum = '' === $detected_sum ? $pair['amount']
								: self::amount_add( $detected_sum, $pair['amount'] );
						} else {
							$detected_incomplete = '1';
						}
					}
					$records = self::refund_records( $order );
					$balance = self::refund_balance( $order );
					$active_records = array_filter( $records, static function ( $r ) {
						return empty( $r['voided'] ) && 'pending_record' !== $r['state'];
					} );
					$verified_count = count( array_filter( $active_records, static function ( $r ) {
						return ! empty( $r['verified'] );
					} ) );
					$refund_verified = array() === $active_records ? ''
						: ( $verified_count === count( $active_records ) ? 'verified_on_chain'
							: ( $verified_count > 0 ? 'partially_verified_on_chain' : 'not_verified_on_chain' ) );
					$last_record = array() !== $active_records ? end( $active_records ) : null;
					$voided_total = '';
					foreach ( $records as $record ) {
						if ( $record['voided'] && '' !== $record['amount'] ) {
							$voided_total = '' === $voided_total ? $record['amount']
								: self::amount_add( $voided_total, $record['amount'] );
						}
					}
					$archived = self::refund_archived( $order );
					if ( '' !== $archived['voided_total'] && '0' !== $archived['voided_total'] ) {
						$voided_total = '' === $voided_total ? $archived['voided_total']
							: self::amount_add( $voided_total, $archived['voided_total'] );
					}
					$redact = static function ( $value ) {
						return self::redact_test_tokens( is_string( $value ) ? $value : (string) wp_json_encode( $value ) );
					};
					$line_written = self::csv_write(
						$out,
						self::csv_line(
							array(
								$order->get_id(),
								$order->get_date_created() && method_exists( $order->get_date_created(), 'format' )
									? $order->get_date_created()->format( 'Y-m-d\TH:i:sP' ) : '',
								$order->get_status(),
								self::meta_string( $order, '_usdtpay_status' ),
								self::meta_string( $order, '_usdtpay_network' ),
								self::shown_txid( self::meta_string( $order, '_usdtpay_txid' ) ),
								self::meta_string( $order, '_usdtpay_expected_amount' ),
								self::received_amount( $order ),
								self::meta_string( $order, '_usdtpay_detected_network' ),
								self::shown_txid( self::meta_string( $order, '_usdtpay_detected_txid' ) ),
								$paid_at > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $paid_at ) : '',
								$order->get_total(),
								$order->get_currency(),
								self::meta_string( $order, '_usdtpay_refund_txid' ),
								self::meta_string( $order, '_usdtpay_refund_amount' ),
								self::meta_string( $order, '_usdtpay_refund_network' ),
								self::meta_string( $order, '_usdtpay_accept_reason' ),
								$detected_sum,
								$redact( self::partial_entries( $order ) ),
								$redact( $detected_list ),
								$redact( array_values( self::payment_evidence( $order ) ) ),
								self::meta_string( $order, '_usdtpay_refund_address' ),
								$refund_at > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $refund_at ) : '',
								self::meta_string( $order, '_usdtpay_refund_by' ),
								$redact( $records ),
								$refund_verified,
								'paid_test' === self::meta_string( $order, '_usdtpay_status' )
									|| in_array( self::meta_string( $order, '_usdtpay_test' ), array( 'yes', '1' ), true ) ? 'yes' : 'no',
								self::meta_string( $order, '_usdtpay_accepted_partial_total' ),
								self::meta_string( $order, '_usdtpay_remaining_amount' ),
								array() !== $records || $archived['count'] > 0 ? $balance['refunded_total'] : '',
								$redact( self::second_entries( $order ) ),
								$redact( self::follow_entries( $order ) ),
								$detected_incomplete,
								null !== $last_record ? $last_record['txid'] : '',
								null !== $last_record ? $last_record['amount'] : '',
								null !== $last_record ? $last_record['network'] : '',
								null !== $last_record ? ( ! empty( $last_record['external_funds'] ) ? '1' : '0' ) : '',
								$voided_total,
								$archived['count'] > 0 ? $archived['total'] : '',
								$archived['count'] > 0 ? $archived['count'] : '',
								'', '', '', '', '', '',
							)
						)
					);
					if ( ! $line_written ) {
						$chunk_error = 'write_row';
						break;
					}
					$written_here[ $order->get_id() ] = true;
					++$rows;
				}
				foreach ( $ids as $id ) {
					if ( ! isset( $written_here[ $id ] ) ) {
						$missing_count++;
						if ( count( $missing ) < 20 ) {
							$missing[] = $id;
						}
					}
				}
				unset( $orders, $ids );
				if ( '' === $chunk_error && false === fflush( $out ) ) {
					$chunk_error = 'write_flush';
				}
				flush();
			}
			// Trailer: holes are never silent. Status is complete only
			// when written rows reconcile with the expected total, no
			// chunk failed, and no ID went missing/duplicated.
			$complete = $snapshot_proven && '' === $chunk_error && 0 === $missing_count
				&& 0 === $duplicates && $rows === $expected_total;
			$trailer = array_fill( 0, count( $header ), '' );
			$trailer[0] = 'EXPORT_TRAILER';
			$trailer[ count( $header ) - 6 ] = $complete ? 'complete'
				: ( '' !== $chunk_error ? 'incomplete_chunk_error_' . $chunk_error
					: ( ! $snapshot_proven ? 'incomplete_snapshot_unproven' : 'incomplete' ) );
			$trailer[ count( $header ) - 5 ] = $expected_total;
			$trailer[ count( $header ) - 4 ] = $rows;
			$trailer[ count( $header ) - 3 ] = $missing_count;
			$trailer[ count( $header ) - 2 ] = implode( ' ', array_slice( $missing, 0, 20 ) );
			$trailer[ count( $header ) - 1 ] = $duplicates;
			$trailer_written = self::csv_write( $out, self::csv_line( $trailer ) );
			if ( ! $trailer_written ) {
				self::log( sprintf( 'export trailer write failed: expected %d written %d actor %s', $expected_total, $rows, self::actor() ) );
			}
			if ( ! $complete ) {
				self::log( sprintf(
					'export incomplete: expected %d written %d missing %d duplicates %d chunk_error %s actor %s',
					$expected_total,
					$rows,
					$missing_count,
					$duplicates,
					'' !== $chunk_error ? $chunk_error : '-',
					self::actor()
				) );
			}
			$closed = fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$completed = $trailer_written && false !== $closed;
			if ( ! $completed ) {
				self::log( sprintf( 'export close/trailer failed: written %d actor %s', $rows, self::actor() ) );
			}
		} finally {
			self::release_lock( $lock_name );
		}
		self::log( sprintf( 'export: %d rows (all USDT orders, all statuses) by %s', $rows, self::actor() ) );
		exit;
	}

	/* ------------------------------------------------------------------
	 * Address import (two steps: preview/diff, then confirm)
	 * ------------------------------------------------------------------ */

	/**
	 * Network aliases accepted by the importer.
	 *
	 * @return array<string,string> alias => network id
	 */
	private static function network_aliases() {
		return array(
			'trc20'    => 'trc20',
			'trc-20'   => 'trc20',
			'tron'     => 'trc20',
			'bep20'    => 'bep20',
			'bep-20'   => 'bep20',
			'bsc'      => 'bep20',
			'bnb'      => 'bep20',
			'binance'  => 'bep20',
			'ethereum' => 'ethereum',
			'erc20'    => 'ethereum',
			'erc-20'   => 'ethereum',
			'eth'      => 'ethereum',
			'polygon'  => 'polygon',
			'matic'    => 'polygon',
			'pol'      => 'polygon',
			'arbitrum' => 'arbitrum',
			'arb'      => 'arbitrum',
			'base'     => 'base',
			'solana'   => 'solana',
			'sol'      => 'solana',
			'spl'      => 'solana',
			'ton'      => 'ton',
			'jetton'   => 'ton',
			'usdt-trc20' => 'trc20', 'trc20-usdt' => 'trc20', 'usdt-tron' => 'trc20',
			'usdt-bep20' => 'bep20', 'bep20-usdt' => 'bep20', 'usdt-bsc' => 'bep20',
			'usdt-ethereum' => 'ethereum', 'ethereum-usdt' => 'ethereum',
			'usdt-erc20' => 'ethereum', 'erc20-usdt' => 'ethereum',
			'usdt-polygon' => 'polygon', 'polygon-usdt' => 'polygon',
			'usdt-arbitrum' => 'arbitrum', 'arbitrum-usdt' => 'arbitrum',
			'usdt-base' => 'base', 'base-usdt' => 'base',
			'usdt-solana' => 'solana', 'solana-usdt' => 'solana',
			'usdt-ton' => 'ton', 'ton-usdt' => 'ton',
		);
	}

	/**
	 * Semantic rejects beyond format: zero/burn addresses and the USDT
	 * contract/mint of the network itself (the address people most often
	 * copy by mistake; paying it loses the funds).
	 *
	 * @param string $network_id Network id.
	 * @param string $address    Candidate address.
	 * @return string '' when acceptable, else the rejection reason.
	 */
	/** 20-byte account key for EVM/TRON cross-family comparison. */
	private static function account_bytes_key( $network_id, $address ) {
		$address = trim( (string) $address );
		$config = USDTPay_Networks::get( $network_id );
		if ( null === $config ) {
			return '';
		}
		if ( 'evm' === $config['family'] && 1 === preg_match( '/^0x[0-9a-fA-F]{40}$/', $address ) ) {
			return strtolower( substr( $address, 2 ) );
		}
		if ( 'trc20' === $network_id && class_exists( 'USDTPay_Validator' )
			&& method_exists( 'USDTPay_Validator', 'tron_address_to_hex' ) ) {
			$hex = USDTPay_Validator::tron_address_to_hex( $address );
			if ( is_string( $hex ) && 42 === strlen( $hex ) && '41' === substr( $hex, 0, 2 ) ) {
				return strtolower( substr( $hex, 2 ) );
			}
		}
		return '';
	}

	private static function address_semantic_error( $network_id, $address ) {
		if ( 'solana' === $network_id
			&& '1nc1nerator111111111111111111111111111111111' === trim( (string) $address ) ) {
			return __( 'that is the Solana incinerator address — payments to it would be burned', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		// Shared semantic check (validator-owned, same code the
		// gateway payment URI and refund link use); this layer only
		// maps the code to a translated reason.
		$code = class_exists( 'USDTPay_Validator' ) && method_exists( 'USDTPay_Validator', 'address_semantic_error' )
			? USDTPay_Validator::address_semantic_error( $network_id, (string) $address ) : '';
		if ( 'contract' === $code ) {
			return __( 'that is the USDT contract/mint address itself, not a wallet — payments to it would be lost', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		if ( 'zero' === $code ) {
			return __( 'that is a zero/burn address — payments to it would be lost', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		}
		return '';
	}


	/**
	 * Canonical form of an address (validator-owned): EVM lowercase,
	 * TON url-safe friendly, TRON base58check, Solana exact.
	 * '' when not canonicalizable.
	 *
	 * @param string $network_id Network id.
	 * @param string $address    Address.
	 * @return string
	 */
	private static function canonical_address( $network_id, $address ) {
		$address = trim( (string) $address );
		// ONE canonicalization, validator-owned; no zone-local
		// fallback form (see gateway). Invalid stays literal.
		if ( class_exists( 'USDTPay_Validator' ) && method_exists( 'USDTPay_Validator', 'canonical_address' ) ) {
			$canonical = USDTPay_Validator::canonical_address( $network_id, $address );
			if ( is_string( $canonical ) && '' !== $canonical ) {
				return $canonical;
			}
		}
		return $address;
	}


	/** Canonical stored/display form of a validated address. */
	private static function address_for_storage( $network_id, $address ) {
		$canonical = self::canonical_address( $network_id, $address );
		return '' !== $canonical && USDTPay_Networks::is_valid_address( $network_id, $canonical )
			? $canonical : $address;
	}

	/**
	 * Parse pasted import text into a per-line report. Nothing is saved.
	 *
	 * @param string               $raw      Pasted text (already unslashed).
	 * @param array<string,string> $current  Current settings addresses by network.
	 * @return array{report:array,entries:array<string,string>,fatal:string}
	 */
	private static function parse_import( $raw, $current ) {
		$report  = array();
		$entries = array();
		$seen    = array(); // network => canonical address (or '' for clear).
		$poisoned = array(); // networks with conflicting duplicates.

		if ( strlen( $raw ) > 8192 ) {
			return array(
				'report'  => $report,
				'entries' => $entries,
				'fatal'   => __( 'Import text is too large (max 8 KB). Paste only the address lines.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			);
		}
		// Strip a UTF-8 BOM and normalize non-breaking spaces, both common
		// when pasting from a file or a web page.
		$raw   = preg_replace( '/^\xEF\xBB\xBF/', '', $raw );
		$raw   = str_replace( array( "\xC2\xA0", "\xE2\x80\xAF" ), ' ', $raw );
		$lines = preg_split( '/\r\n|\r|\n/', $raw );
		$aliases = self::network_aliases();
		$counted = 0;

		foreach ( $lines as $index => $line ) {
			$line_no = $index + 1;
			$trimmed = trim( $line );
			if ( '' === $trimmed || 0 === strpos( $trimmed, '#' ) ) {
				continue;
			}
			$row = array(
				'line'    => $line_no,
				'raw'     => '[line redacted]', // Never store/echo the paste: it may be a secret.
				'network' => '',
				'old'     => '',
				'address' => '',
				'status'  => 'error',
				'message' => '',
			);
			if ( strlen( $trimmed ) > 256 ) {
				$row['message'] = __( 'Line too long; skipped.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
				$report[]       = $row;
				continue;
			}
			// Accepted shapes: "network address", "network:address",
			// "network=address", "network,address", "network - address",
			// each with an optional trailing "# comment".
			$body = preg_replace( '/\s*#.*$/', '', $trimmed );
			if ( 1 === preg_match( '/^[\'"]?([A-Za-z0-9_-]+)[\'"]?\s*[:=]\s*(\S+)$/', $body, $m )
				|| 1 === preg_match( '/^[\'"]?([A-Za-z0-9_-]+)[\'"]?(?:\s*[-,;]\s+|\s+|[,;]\s*)(\S+)$/', $body, $m ) ) {
				$parts = array( trim( $m[1], "\"'" ), trim( $m[2], "\"'" ) );
			} else {
				$parts = array();
			}
			if ( 2 === count( $parts ) && 'network' === strtolower( $parts[0] ) && 'address' === strtolower( $parts[1] ) ) {
				continue; // CSV header: skipped and not counted.
			}
			++$counted;
			if ( $counted > 64 ) {
				return array(
					'report'  => $report,
					'entries' => $entries,
					'fatal'   => __( 'Too many lines (max 64). Paste only the address lines.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				);
			}
			if ( count( $parts ) !== 2 ) {
				$row['message'] = __( 'Expected exactly "network address" e.g. "trc20 T..." (extra or missing text); skipped.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
				$report[]       = $row;
				continue;
			}
			$network_token = strtolower( $parts[0] );
			$address       = trim( $parts[1] );
			if ( ! isset( $aliases[ $network_token ] ) ) {
				// The submitted token is never echoed: a pasted secret
				// must not land in the preview transient or the page.
				$row['message'] = __( 'Unknown network; skipped. Use e.g. "trc20 T..." (networks trc20, bep20, ethereum, polygon, arbitrum, base, solana, ton; aliases tron/bsc/erc20/matic/sol/usdt-trc20 also work).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
				$report[] = $row;
				continue;
			}
			$network_id     = $aliases[ $network_token ];
			$row['network'] = $network_id;
			$row['raw']     = $network_id . ' [redacted]';
			$row['old']     = isset( $current[ $network_id ] ) && is_string( $current[ $network_id ] ) ? $current[ $network_id ] : '';

			if ( isset( $poisoned[ $network_id ] ) ) {
				$row['message'] = __( 'Conflicting duplicate lines for this network; neither was imported. Keep one line and preview again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
				$report[]       = $row;
				continue;
			}

			if ( in_array( strtolower( $address ), array( '-', 'none', 'clear', 'disable', 'disabled' ), true ) ) {
				$address = '';
			} elseif ( strlen( $address ) > 128 ) {
				$row['message'] = __( 'Address too long; skipped.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
				$report[]       = $row;
				continue;
			} else {
				// Normalize plausible pasted forms before validating:
				// 0X prefix on EVM, TRON hex (41… / 0x41…) to base58.
				$config = USDTPay_Networks::get( $network_id );
				if ( null !== $config && 'evm' === $config['address_type'] && 0 === stripos( $address, '0x' ) ) {
					$address = '0x' . substr( $address, 2 );
				}
				if ( 'trc20' === $network_id ) {
					$canonical = USDTPay_Validator::tron_address_normalize( $address );
					if ( '' !== $canonical ) {
						$address = $canonical;
					}
				}
				if ( ! USDTPay_Networks::is_valid_address( $network_id, $address ) ) {
					$row['message'] = sprintf(
						/* translators: %s: network label */
						__( 'Not a valid %s address; skipped.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						USDTPay_Gateway::network_label( $network_id )
					);
					$report[] = $row;
					continue;
				}
				$semantic = self::address_semantic_error( $network_id, $address );
				if ( '' !== $semantic ) {
					$row['message'] = sprintf(
						/* translators: %s: rejection reason */
						__( 'Rejected: %s; skipped.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						$semantic
					);
					$report[] = $row;
					continue;
				}
				$address = self::address_for_storage( $network_id, $address );
			}

			// Only a validated public address (or an explicit clear
			// token) may be displayed/stored in the preview.
			$row['raw'] = $network_id . ' ' . ( '' === $address ? 'clear' : $address );
			$canonical = '' === $address ? '' : self::canonical_address( $network_id, $address );
			if ( isset( $seen[ $network_id ] ) ) {
				if ( $seen[ $network_id ] === $canonical ) {
					$row['address'] = $address;
					$row['status']  = 'unchanged';
					$row['message'] = __( 'Duplicate line with the same address; ignored.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
					$report[]       = $row;
					continue;
				}
				// Conflicting duplicates: neither wins silently. Drop the
				// earlier entry, flag both lines, and poison the network
				// so later lines for it are errors too.
				unset( $entries[ $network_id ] );
				$poisoned[ $network_id ] = true;
				foreach ( $report as $i => $previous ) {
					if ( $previous['network'] === $network_id && 'error' !== $previous['status'] ) {
						$report[ $i ]['status']  = 'error';
						$report[ $i ]['message'] = __( 'Conflicting duplicate lines for this network; neither was imported. Keep one line and preview again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
					}
				}
				$row['address'] = $address;
				$row['message'] = __( 'Conflicting duplicate lines for this network; neither was imported. Keep one line and preview again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
				$report[]       = $row;
				continue;
			}
			$seen[ $network_id ] = $canonical;
			$row['address']      = $address;
			if ( '' === $address ) {
				$row['status'] = '' === $row['old'] ? 'unchanged' : 'clear';
			} elseif ( $canonical === self::canonical_address( $network_id, $row['old'] ) && '' !== $row['old'] ) {
				// Same wallet in another form (EVM case, TON raw/friendly,
				// TRON hex/base58): unchanged, do not rewrite.
				$row['status'] = 'unchanged';
			} else {
				$row['status'] = 'change';
			}
			if ( 'unchanged' !== $row['status'] ) {
				$entries[ $network_id ] = $address;
			}
			$report[] = $row;
		}

		return array(
			'report'  => $report,
			'entries' => $entries,
			'fatal'   => '',
		);
	}

	/**
	 * Current settings addresses by network ('' when unset).
	 *
	 * @param mixed $settings Raw option value.
	 * @return array<string,string>
	 */
	private static function current_addresses( $settings ) {
		$current = array();
		foreach ( array_keys( USDTPay_Networks::all() ) as $network_id ) {
			$current[ $network_id ] = is_array( $settings ) && isset( $settings[ $network_id . '_address' ] ) && is_string( $settings[ $network_id . '_address' ] )
				? trim( $settings[ $network_id . '_address' ] ) : '';
		}
		return $current;
	}

	/**
	 * Owner-vs-token-account check for changed solana/ton entries.
	 * Runs BEFORE any lock (RPC latency must not hold the settings
	 * lock). Definitive token_account rejects that network; unknown
	 * proceeds with a visible warning.
	 *
	 * @return array{rejected:array,warnings:array}
	 */
	private static function import_owner_check( $entries, $old ) {
		$rejected = array();
		$warnings = array();
		foreach ( $entries as $network_id => $address ) {
			if ( '' === $address || ! in_array( $network_id, array( 'solana', 'ton' ), true ) ) {
				continue;
			}
			$old_address = isset( $old[ $network_id ] ) ? $old[ $network_id ] : '';
			if ( '' !== $old_address
				&& self::canonical_address( $network_id, $address ) === self::canonical_address( $network_id, $old_address ) ) {
				continue;
			}
			$verdict = self::owner_verdict( $network_id, $address );
			if ( 'token_account' === $verdict ) {
				$rejected[ $network_id ] = sprintf(
					/* translators: %s: network label */
					__( '%s: that address is a USDT token account / jetton wallet on-chain, not a wallet owner address; enter the owner address. It was NOT imported.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					USDTPay_Gateway::network_label( $network_id )
				);
			} elseif ( 'unknown' === $verdict ) {
				$warnings[ $network_id ] = sprintf(
					/* translators: %s: network label */
					__( 'Warning: the %s address could not be checked on-chain to confirm it is a wallet owner (not a token account / ATA / jetton wallet). Verify it is the owner address before accepting payments.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					USDTPay_Gateway::network_label( $network_id )
				);
			}
		}
		return array( 'rejected' => $rejected, 'warnings' => $warnings );
	}

	/** Hash binding a preview's entries to the diff that was shown. */
	private static function preview_hash( $entries, $old ) {
		return hash( 'sha256', (string) wp_json_encode( array( $entries, $old ) ) );
	}

	/**
	 * Import step 1: parse and stash a preview; saves nothing.
	 */
	private static function import_preview() {
		$anchor = self::return_url() . '#usdtpay-import';
		$block  = self::import_block_reason();
		if ( '' !== $block ) {
			// A blocked import must not leave a confirmable preview behind.
			delete_transient( 'usdtpay_import_preview_' . get_current_user_id() );
			self::notice( 'error', $block );
			self::redirect( $anchor );
		}
		// Length-check the raw paste before sanitizing it.
		if ( self::post_length( 'usdtpay_import' ) > 8192 ) {
			self::notice( 'error', __( 'Import text is too large (max 8 KB). Paste only the address lines.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			self::redirect( $anchor );
		}
		$missing = new stdClass();
		$settings = get_option( 'woocommerce_usdtpay_settings', $missing );
		$settings_existed = $settings !== $missing;
		if ( ! $settings_existed ) {
			$settings = array();
		}
		if ( ! is_array( $settings ) ) {
			self::notice( 'error', __( 'The gateway settings option is corrupted (not an array); import aborted so nothing is overwritten blindly. Save the gateway settings once, then retry.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			self::redirect( $anchor );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in handle_action().
		$raw = isset( $_POST['usdtpay_import'] ) && is_string( $_POST['usdtpay_import'] ) ? sanitize_textarea_field( wp_unslash( $_POST['usdtpay_import'] ) ) : '';
		$parsed = self::parse_import( $raw, self::current_addresses( $settings ) );
		if ( '' !== $parsed['fatal'] ) {
			self::notice( 'error', $parsed['fatal'] );
			self::redirect( $anchor );
		}
		if ( array() === $parsed['report'] ) {
			self::notice( 'warning', __( 'Nothing to import: paste one "network address" line per network.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			self::redirect( $anchor );
		}
		$current = self::current_addresses( $settings );
		$owner   = self::import_owner_check( $parsed['entries'], $current );
		// Unchanged solana/ton lines: a stored ATA/jetton wallet
		// re-imported as-is must still warn. Cache-only verdict (no
		// new RPC for an unchanged address); only a definitive
		// cached token_account warns, unknown stays silent here.
		if ( class_exists( 'USDTPay_Gateway' )
			&& method_exists( 'USDTPay_Gateway', 'token_account_verdict_cache_only' ) ) {
			foreach ( $parsed['report'] as $i => $row ) {
				if ( 'unchanged' !== $row['status']
					|| ! in_array( $row['network'], array( 'solana', 'ton' ), true )
					|| '' === $row['address'] ) {
					continue;
				}
				try {
					$cached = USDTPay_Gateway::token_account_verdict_cache_only( $row['network'], $row['address'] );
				} catch ( Throwable $e ) {
					$cached = 'unknown';
				}
				if ( 'token_account' === $cached ) {
					$parsed['report'][ $i ]['message'] = sprintf(
						/* translators: %s: network label */
						__( 'Warning: the %s address already configured is a USDT token account / jetton wallet on-chain, not a wallet owner address; payments to it may be unspendable. Replace it with the owner address.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						USDTPay_Gateway::network_label( $row['network'] )
					);
				}
			}
		}
		foreach ( $owner['rejected'] as $network_id => $message ) {
			unset( $parsed['entries'][ $network_id ] );
			foreach ( $parsed['report'] as $i => $row ) {
				if ( $row['network'] === $network_id && 'change' === $row['status'] ) {
					$parsed['report'][ $i ]['status']  = 'error';
					$parsed['report'][ $i ]['message'] = $message;
				}
			}
		}
		foreach ( $owner['warnings'] as $network_id => $message ) {
			foreach ( $parsed['report'] as $i => $row ) {
				if ( $row['network'] === $network_id && 'change' === $row['status'] ) {
					$parsed['report'][ $i ]['message'] = $message;
				}
			}
		}
		set_transient(
			'usdtpay_import_preview_' . get_current_user_id(),
			array(
				'token'        => wp_generate_password( 32, false ),
				'report'       => $parsed['report'],
				'entries'      => $parsed['entries'],
				'old'          => $current,
				'entries_hash' => self::preview_hash( $parsed['entries'], $current ),
				'settings_existed' => $settings_existed,
				'created'      => time(),
			),
			10 * MINUTE_IN_SECONDS
		);
		$errors = 0;
		foreach ( $parsed['report'] as $row ) {
			if ( 'error' === $row['status'] ) {
				++$errors;
			}
		}
		self::notice(
			$errors > 0 ? 'warning' : 'info',
			sprintf(
				/* translators: %d: networks that will change */
				_n( 'Import preview ready below: %d network change.', 'Import preview ready below: %d network changes.', count( $parsed['entries'] ), 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				count( $parsed['entries'] )
			) . ' ' . sprintf(
				/* translators: %d: rejected lines */
				_n( '%d rejected line. Nothing has been saved yet — review the diff and confirm.', '%d rejected lines. Nothing has been saved yet — review the diff and confirm.', $errors, 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$errors
			)
		);
		self::redirect( $anchor );
	}

	/**
	 * Import step 2: apply a confirmed preview, with backup and audit log.
	 * The whole re-read + stale check + backup + write runs under a
	 * settings lock, and every previewed address (changed or kept) must
	 * still match the stored one — a compare-and-swap on the diff the
	 * merchant confirmed, so a concurrent settings save cannot be
	 * silently overwritten.
	 */
	private static function import_confirm() {
		$anchor = self::return_url() . '#usdtpay-import';
		$block  = self::import_block_reason();
		if ( '' !== $block ) {
			delete_transient( 'usdtpay_import_preview_' . get_current_user_id() );
			self::notice( 'error', $block );
			self::redirect( $anchor );
		}
		// Owner verdict BEFORE the lock: it walks RPC endpoints and
		// must never hold the settings lock while doing so.
		$preview = self::valid_preview( get_transient( 'usdtpay_import_preview_' . get_current_user_id() ) );
		$token   = self::post_string( 'usdtpay_import_token', 128 );
		if ( null === $preview || '' === $token || ! hash_equals( $preview['token'], $token ) ) {
			self::notice( 'error', __( 'That import preview expired or does not match; paste the addresses and preview again. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			self::redirect( $anchor );
		}
		$owner = self::import_owner_check( $preview['entries'], $preview['old'] );
		if ( array() !== $owner['rejected'] ) {
			delete_transient( 'usdtpay_import_preview_' . get_current_user_id() );
			self::notice(
				'error',
				__( 'Import rejected: a previewed address is a token account, not a wallet owner. Nothing was changed; preview again with the owner address.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				array_values( $owner['rejected'] )
			);
			self::redirect( $anchor );
		}
		$owner_warnings = array_values( $owner['warnings'] );
		if ( ! self::acquire_lock( 'usdtpay_settings_import', 5 ) ) {
			self::notice( 'warning', __( 'Another address import is in progress; wait a moment and retry. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			self::redirect( $anchor );
		}
		try {
			// Re-read and re-check token + entries hash inside the lock.
			$preview = self::valid_preview( get_transient( 'usdtpay_import_preview_' . get_current_user_id() ) );
			if ( null === $preview || ! hash_equals( $preview['token'], $token )
				|| ! hash_equals( $preview['entries_hash'], self::preview_hash( $preview['entries'], $preview['old'] ) ) ) {
				self::notice( 'error', __( 'That import preview expired or does not match; paste the addresses and preview again. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				self::redirect( $anchor );
			}
			delete_transient( 'usdtpay_import_preview_' . get_current_user_id() );

			$missing = new stdClass();
			$settings = get_option( 'woocommerce_usdtpay_settings', $missing );
			if ( $settings === $missing ) {
				if ( $preview['settings_existed'] ) {
					self::notice( 'error', __( 'The gateway settings were deleted since that preview was made; import aborted so deleted settings are not resurrected. Preview again. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
					self::redirect( $anchor );
				}
				$settings = array();
			}
			if ( ! is_array( $settings ) ) {
				self::notice( 'error', __( 'The gateway settings option is corrupted (not an array); import aborted. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				self::redirect( $anchor );
			}
			$current = self::current_addresses( $settings );
			// CAS: the full address set must be exactly what was
			// previewed, not only the networks being changed.
			foreach ( $current as $network_id => $address ) {
				if ( ( $preview['old'][ $network_id ] ?? null ) !== $address ) {
					self::notice( 'error', __( 'Wallet addresses changed since that preview was made; preview again so you confirm the real diff. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
					self::redirect( $anchor );
				}
			}
			foreach ( $preview['entries'] as $network_id => $address ) {
				// Re-validate at write time; never trust the stashed preview.
				if ( '' !== $address ) {
					$preview['entries'][ $network_id ] = self::address_for_storage( $network_id, $address );
					$address = $preview['entries'][ $network_id ];
				}
				if ( '' !== $address && ( ! USDTPay_Networks::is_valid_address( $network_id, $address ) || '' !== self::address_semantic_error( $network_id, $address ) ) ) {
					self::notice( 'error', __( 'A previewed address no longer validates; import aborted. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
					self::redirect( $anchor );
				}
			}
			if ( array() === $preview['entries'] ) {
				self::notice( 'info', __( 'Nothing to save: every previewed address was already configured or rejected.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				self::redirect( $anchor );
			}

			// Verified backup with a short history: the previous backup
			// is never destroyed before the new state is known good,
			// and the write is read back before settings are touched.
			$backup = array(
				'id'        => wp_generate_password( 16, false ),
				'time'      => time(),
				'actor'     => self::actor(),
				'addresses' => $current,
			);
			// Single verified backup BEFORE applying (crash safety);
			// the history append happens only after a verified apply,
			// so failed imports cannot evict good history entries.
			update_option( 'usdtpay_addresses_backup', $backup, false );
			$stored = get_option( 'usdtpay_addresses_backup', array() );
			if ( ! is_array( $stored ) || ( $stored['id'] ?? '' ) !== $backup['id']
				|| ( $stored['addresses'] ?? null ) !== $current ) {
				self::log( sprintf( 'import aborted: backup verification failed, actor %s', self::actor() ) );
				self::notice( 'error', __( 'The backup of the previous addresses could not be verified, so the import was aborted and nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				self::redirect( $anchor );
			}

			// Merge onto a FRESH settings read at write time: only the
			// address keys come from the preview, everything else
			// (test_mode included) is whatever is stored now, so an
			// auto-expired test mode can never be resurrected by a
			// stale array. Addresses must still match the preview CAS.
			$fresh_settings = get_option( 'woocommerce_usdtpay_settings', $missing );
			if ( $fresh_settings === $missing && ! $preview['settings_existed'] ) {
				$fresh_settings = array();
			}
			if ( ! is_array( $fresh_settings )
				|| self::current_addresses( $fresh_settings ) !== $current ) {
				self::notice( 'error', __( 'Wallet addresses changed during the import; preview again so you confirm the real diff. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				self::redirect( $anchor );
			}
			// Final re-read immediately before the write, re-merging
			// onto the newest array: a test-mode expiry or TronGrid
			// key written between the CAS read and now is preserved,
			// never resurrected or stomped by a stale copy.
			for ( $attempt = 0; $attempt < 3; $attempt++ ) {
				$latest = get_option( 'woocommerce_usdtpay_settings', $missing );
				if ( $latest === $missing && ! $preview['settings_existed'] ) {
					$latest = array();
				}
				if ( ! is_array( $latest ) ) {
					// Deleted/corrupted in the window: abort, never
					// write the stale photo back over the deletion.
					self::notice( 'error', __( 'The gateway settings were deleted or corrupted during the import; import aborted so nothing is resurrected. Preview again. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
					self::redirect( $anchor );
				}
				if ( $latest === $fresh_settings ) {
					break;
				}
				if ( self::current_addresses( $latest ) !== $current ) {
					self::notice( 'error', __( 'Wallet addresses changed during the import; preview again so you confirm the real diff. Nothing was changed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
					self::redirect( $anchor );
				}
				$fresh_settings = $latest;
			}
			$settings = $fresh_settings; // Non-address keys (incl. the trongrid_api_key secret) are preserved verbatim: the importer only writes address keys and can never clear or replace the key.
			foreach ( $preview['entries'] as $network_id => $address ) {
				$settings[ $network_id . '_address' ] = $address;
			}
			if ( function_exists( 'usdtpay_lock_still_held' )
				&& ! usdtpay_lock_still_held( 'usdtpay_settings_import' ) ) {
				self::log( 'import aborted: settings lock lost before write, actor ' . self::actor() );
				self::notice( 'error', __( 'The settings lock was lost during the import, so nothing was written. Preview and confirm again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				self::redirect( $anchor );
			}
			$saved   = update_option( 'woocommerce_usdtpay_settings', $settings );
			$after_settings = get_option( 'woocommerce_usdtpay_settings', array() );
			$after   = self::current_addresses( $after_settings );
			if ( is_array( $after_settings ) ) {
				// Full read-back: a lock-free external writer racing
				// the write is detected and reported, never silently
				// re-stomped by re-writing the merged photo.
				$address_keys = array();
				foreach ( array_keys( USDTPay_Networks::all() ) as $network_id ) {
					$address_keys[ $network_id . '_address' ] = true;
				}
				foreach ( $settings as $key => $value ) {
					if ( isset( $address_keys[ $key ] ) ) {
						continue;
					}
					if ( ! array_key_exists( $key, $after_settings ) || $after_settings[ $key ] !== $value ) {
						$owner_warnings[] = __( 'Another settings change raced the import and a non-address setting differs from the merged result; check the gateway settings (test mode / TronGrid key).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
						self::log( sprintf( 'import read-back mismatch on non-address key %s, actor %s', $key, self::actor() ) );
						break;
					}
				}
			}
			$applied = array();
			$failed  = array();
			foreach ( $preview['entries'] as $network_id => $address ) {
				if ( $after[ $network_id ] === $address ) {
					$applied[] = sprintf(
						/* translators: 1: network label, 2: old address, 3: new address */
						__( '%1$s: %2$s → %3$s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						USDTPay_Gateway::network_label( $network_id ),
						'' !== $current[ $network_id ] ? $current[ $network_id ] : '—',
						'' !== $address ? $address : __( '(cleared)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
					);
				} else {
					$failed[] = USDTPay_Gateway::network_label( $network_id );
				}
			}
			if ( array() === $failed && array() !== $applied ) {
				$history = get_option( 'usdtpay_addresses_backup_history', array() );
				if ( ! is_array( $history ) ) {
					$history = array();
				}
				$history[] = $backup;
				$history   = array_slice( $history, -5 );
				update_option( 'usdtpay_addresses_backup_history', $history, false );
				$stored_history = get_option( 'usdtpay_addresses_backup_history', array() );
				$last = is_array( $stored_history ) && array() !== $stored_history
					? end( $stored_history ) : null;
				if ( ! is_array( $last ) || ( $last['id'] ?? '' ) !== $backup['id'] ) {
					$owner_warnings[] = __( 'The import applied, but the backup history entry could not be verified; the single verified backup still holds the previous addresses.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
					self::log( 'import history verification failed, actor ' . self::actor() );
				}
			}
			self::log( sprintf( 'import: applied [%s] failed [%s] update_option=%s backup=%s warnings [%s] actor %s', implode( '; ', $applied ), implode( ', ', $failed ), $saved ? 'true' : 'false', $backup['id'], implode( '; ', $owner_warnings ), self::actor() ) );
			if ( array() !== $failed ) {
				self::notice(
					'error',
					sprintf(
						/* translators: %s: network list */
						__( 'Import did not take effect for: %s. Check the gateway settings and try again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						implode( ', ', $failed )
					),
					array_merge( $applied, $owner_warnings )
				);
			} else {
				self::notice(
					array() !== $owner_warnings ? 'warning' : 'success',
					sprintf(
						/* translators: %d: number of networks */
						_n( 'Imported %d network address change. Previous addresses were backed up and the backup verified.', 'Imported %d network address changes. Previous addresses were backed up and the backup verified.', count( $applied ), 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						count( $applied )
					),
					array_merge( $applied, $owner_warnings )
				);
			}
			self::redirect( $anchor );
		} finally {
			self::release_lock( 'usdtpay_settings_import' );
		}
	}

	/* ------------------------------------------------------------------
	 * RPC health check
	 * ------------------------------------------------------------------ */

	/**
	 * Transport for the health check: the verifier's own transport, so
	 * the neutral User-Agent (no site URL / WP version), HTTPS-only
	 * assert, safe-remote variants, TLS verification and response-size
	 * cap are identical to payment verification. Delegation only:
	 * no copied fallback transport.
	 *
	 * @param string     $url  Endpoint.
	 * @param array|null $body JSON body or null for GET.
	 * @return array|null
	 */
	private static function health_transport( $url, $body ) {
		// Delegation only: the verifier is always loaded before this
		// class, and a copied fallback transport had already diverged.
		if ( class_exists( 'USDTPay_Verifier' ) ) {
			$verifier = new USDTPay_Verifier();
			if ( method_exists( $verifier, 'wp_transport' ) ) {
				$response = $verifier->wp_transport( $url, $body );
				return is_array( $response ) ? $response : null;
			}
		}
		return null;
	}

	/**
	 * Hex quantity from a JSON-RPC result as an int, or null when the
	 * shape is wrong (remote data is untrusted).
	 *
	 * @param mixed $value Result value.
	 * @return int|null
	 */
	private static function hex_quantity( $value ) {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^0x[0-9a-fA-F]{1,16}$/', $value ) ) {
			return null;
		}
		return (int) hexdec( substr( $value, 2 ) );
	}

	/**
	 * Probe one endpoint. OK means live and fresh for its block
	 * time, right chain, plausible height, finality tag answering
	 * within a time-bounded lag, and the verification method
	 * answering where probed (EVM receipt, Solana getTransaction,
	 * TRON tx-info). Anything else is DEGRADED or FAILED, never a
	 * dressed-up OK. The deadline is checked between sub-requests.
	 *
	 * @param array  $network  Network config.
	 * @param string $endpoint Endpoint URL.
	 * @param float  $deadline Overall deadline (microtime).
	 * @return array{status:string,height:int|null}
	 */
	private static function health_probe( $network, $endpoint, $deadline = 0 ) {
		$start = microtime( true );
		$ms    = static function () use ( $start ) {
			return (int) round( ( microtime( true ) - $start ) * 1000 );
		};
		$out_of_budget = static function () use ( $deadline ) {
			// Reserve 5 s for the next sub-request so the deadline
			// cannot be overrun by a full transport timeout.
			return $deadline > 0 && microtime( true ) + 5 > $deadline;
		};
		$rpc = static function ( $method, $params ) use ( $endpoint ) {
			return self::health_transport(
				$endpoint,
				array(
					'jsonrpc' => '2.0',
					'id'      => 1,
					'method'  => $method,
					'params'  => $params,
				)
			);
		};
		$skipped = array(
			'status' => __( 'SKIPPED (time budget)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'height' => null,
		);
		$network_id = isset( $network['id'] ) ? (string) $network['id'] : '';
		if ( '' === $network_id && isset( $network['family'] ) ) {
			// Caller normally stamps id; family fallback keeps the
			// per-chain thresholds if a config lacks it.
			$network_id = array( 'solana' => 'solana', 'tron' => 'trc20', 'ton' => 'ton' )[ $network['family'] ] ?? '';
		}
		// Freshness by block time, not one 300 s rule for all chains.
		$max_age = array(
			'ethereum' => 120, 'bep20' => 60, 'polygon' => 60,
			'arbitrum' => 60, 'base' => 60, 'solana' => 120,
			'trc20' => 60, 'ton' => 90,
		);
		$age_limit = isset( $max_age[ $network_id ] ) ? $max_age[ $network_id ] : 120;
		$min_height = array(
			'ethereum' => 1000000, 'bep20' => 1000000, 'polygon' => 1000000,
			'arbitrum' => 1000000, 'base' => 1000000, 'solana' => 10000000,
			'trc20' => 10000000, 'ton' => 100000,
		);
		$height_floor = isset( $min_height[ $network_id ] ) ? $min_height[ $network_id ] : 1;
		$age_verdict = static function ( $age ) use ( $age_limit ) {
			return $age > $age_limit || $age < -60 ? 'DEGRADED' : 'OK';
		};

		if ( 'evm' === $network['family'] ) {
			if ( $out_of_budget() ) {
				return $skipped;
			}
			$chain    = $rpc( 'eth_chainId', array() );
			$chain_id = is_array( $chain ) && isset( $chain['result'] )
				? self::hex_quantity( $chain['result'] ) : null;
			if ( null === $chain_id ) {
				return array( 'status' => __( 'FAILED (no chainId answer)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'height' => null );
			}
			if ( isset( $network['chain_id'] ) && null !== $network['chain_id']
				&& $chain_id !== (int) $network['chain_id'] ) {
				return array(
					'status' => sprintf(
						/* translators: 1: reported chain id, 2: expected chain id */
						__( 'FAILED (wrong chain: reports %1$d, expected %2$d)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						$chain_id,
						(int) $network['chain_id']
					),
					'height' => null,
				);
			}
			if ( $out_of_budget() ) {
				return $skipped;
			}
			$head  = $rpc( 'eth_getBlockByNumber', array( 'latest', false ) );
			$block = is_array( $head ) && isset( $head['result']['number'] )
				? self::hex_quantity( $head['result']['number'] ) : null;
			$head_ts = is_array( $head ) && isset( $head['result']['timestamp'] )
				? self::hex_quantity( $head['result']['timestamp'] ) : null;
			if ( null === $block ) {
				return array( 'status' => __( 'FAILED (no block number)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'height' => null );
			}
			if ( $block <= 0 ) {
				return array( 'status' => __( 'DEGRADED (block 0: endpoint is not synced)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'height' => $block );
			}
			$verdict = 'OK';
			if ( $block < $height_floor ) {
				$verdict = 'DEGRADED'; // Implausible height with fresh ts.
			}
			if ( null === $head_ts ) {
				$verdict = 'DEGRADED';
			} elseif ( 'DEGRADED' === $age_verdict( time() - $head_ts ) ) {
				$verdict = 'DEGRADED';
			}
			$detail  = sprintf(
				/* translators: 1: milliseconds, 2: chain id, 3: block number */
				__( '(%1$d ms, chainId %2$d, block %3$d', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$ms(),
				$chain_id,
				$block
			);
			$detail .= null === $head_ts
				? __( ', no head timestamp: freshness unknown', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
				: sprintf(
					/* translators: %d: head age seconds */
					__( ', head %d s old', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					time() - $head_ts
				);
			if ( ! empty( $network['finality_tag'] ) && is_string( $network['finality_tag'] ) ) {
				if ( $out_of_budget() ) {
					return array(
						'status' => 'DEGRADED ' . $detail . __( ', finality tag unchecked (time budget))', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						'height' => $block,
					);
				}
				$tagged    = $rpc( 'eth_getBlockByNumber', array( $network['finality_tag'], false ) );
				$tag_block = is_array( $tagged ) && isset( $tagged['result']['number'] )
					? self::hex_quantity( $tagged['result']['number'] ) : null;
				$tag_ts = is_array( $tagged ) && isset( $tagged['result']['timestamp'] )
					? self::hex_quantity( $tagged['result']['timestamp'] ) : null;
				if ( null === $tag_block ) {
					// The tag gates finality in verification: no tag,
					// no OK.
					$verdict = 'DEGRADED';
					$detail .= sprintf(
						/* translators: %s: finality tag */
						__( ', %s tag unavailable', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						$network['finality_tag']
					);
				} else {
					$lag = $block - $tag_block;
					// Lag caps in estimated time, not hours of blocks.
					$lag_caps = array( 'polygon' => 2000, 'arbitrum' => 10000, 'base' => 1500 );
					$lag_cap = isset( $lag_caps[ $network_id ] ) ? $lag_caps[ $network_id ] : 2000;
					$tag_tolerance = isset( $network['finality_tag_tolerance'] )
						? (int) $network['finality_tag_tolerance'] : 0;
					if ( $lag < -$tag_tolerance || $lag > $lag_cap
						|| null === $tag_ts || $tag_ts > time() + 60
						|| ( null !== $head_ts && $tag_ts > $head_ts + 120 ) ) {
						$verdict = 'DEGRADED';
					}
					$detail .= sprintf(
						/* translators: 1: finality tag, 2: lag in blocks */
						__( ', %1$s lag %2$d blocks', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						$network['finality_tag'],
						$lag
					);
				}
			}
			if ( $out_of_budget() ) {
				$verdict = 'DEGRADED';
				$detail .= __( ', receipt method unchecked (time budget)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
			} else {
				$receipt = $rpc( 'eth_getTransactionReceipt', array( '0x' . str_repeat( '0', 64 ) ) );
				if ( ! is_array( $receipt ) || isset( $receipt['error'] )
					|| ! array_key_exists( 'result', $receipt ) ) {
					$verdict = 'DEGRADED';
					$detail .= __( ', receipt method unavailable', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
				}
			}
			return array( 'status' => $verdict . ' ' . $detail . ')', 'height' => $block );
		}

		if ( 'solana' === $network['family'] ) {
			if ( $out_of_budget() ) {
				return $skipped;
			}
			$response = $rpc( 'getSlot', array( array( 'commitment' => 'finalized' ) ) );
			$slot = is_array( $response ) && isset( $response['result'] ) && is_numeric( $response['result'] )
				? (int) $response['result'] : null;
			if ( null === $slot || $slot <= 0 ) {
				return array( 'status' => __( 'FAILED', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'height' => null );
			}
			if ( $out_of_budget() ) {
				return array(
					'status' => sprintf(
						/* translators: 1: milliseconds, 2: finalized slot */
						__( 'DEGRADED (%1$d ms, finalized slot %2$d, freshness unchecked: time budget)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						$ms(),
						$slot
					),
					'height' => $slot,
				);
			}
			$time_response = $rpc( 'getBlockTime', array( $slot ) );
			$block_time = is_array( $time_response ) && isset( $time_response['result'] )
				&& is_numeric( $time_response['result'] ) ? (int) $time_response['result'] : null;
			if ( null === $block_time ) {
				return array(
					'status' => sprintf(
						/* translators: 1: milliseconds, 2: finalized slot */
						__( 'DEGRADED (%1$d ms, finalized slot %2$d, no block time: freshness unknown)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						$ms(),
						$slot
					),
					'height' => $slot,
				);
			}
			$age = time() - $block_time;
			$verdict = $age_verdict( $age );
			if ( $slot < $height_floor ) {
				$verdict = 'DEGRADED';
			}
			if ( $out_of_budget() ) {
				$verdict = 'DEGRADED';
			} else {
				$tx_probe = $rpc( 'getTransaction', array(
					str_repeat( '1', 64 ),
					array( 'maxSupportedTransactionVersion' => 0 ),
				) );
				if ( ! is_array( $tx_probe ) || isset( $tx_probe['error'] )
					|| ! array_key_exists( 'result', $tx_probe ) ) {
					$verdict = 'DEGRADED';
				}
			}
			return array(
				'status' => sprintf(
					/* translators: 1: verdict, 2: milliseconds, 3: finalized slot, 4: age seconds */
					__( '%1$s (%2$d ms, finalized slot %3$d, %4$d s old)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$verdict,
					$ms(),
					$slot,
					$age
				),
				'height' => $slot,
			);
		}

		if ( 'tron' === $network['family'] ) {
			if ( $out_of_budget() ) {
				return $skipped;
			}
			$response = self::health_transport( $endpoint . '/wallet/getnowblock', array() );
			$header = is_array( $response ) && isset( $response['block_header']['raw_data'] )
				&& is_array( $response['block_header']['raw_data'] )
				? $response['block_header']['raw_data'] : null;
			if ( null === $header || ! isset( $header['number'] ) || ! is_numeric( $header['number'] )
				|| (int) $header['number'] <= 0 ) {
				return array( 'status' => __( 'FAILED', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'height' => null );
			}
			$age = isset( $header['timestamp'] ) && is_numeric( $header['timestamp'] )
				? time() - (int) floor( (int) $header['timestamp'] / 1000 ) : null;
			if ( null === $age ) {
				return array(
					'status' => sprintf(
						/* translators: 1: milliseconds, 2: block number */
						__( 'DEGRADED (%1$d ms, block %2$d, no timestamp: freshness unknown)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						$ms(),
						(int) $header['number']
					),
					'height' => (int) $header['number'],
				);
			}
			$verdict = $age_verdict( $age );
			if ( (int) $header['number'] < $height_floor ) {
				$verdict = 'DEGRADED';
			}
			$detail = '';
			if ( $out_of_budget() ) {
				$verdict = 'DEGRADED';
				$detail  = __( ', solidified/events methods unchecked (time budget)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
			} else {
				$tx_probe = self::health_transport(
					$endpoint . '/walletsolidity/gettransactioninfobyid',
					array( 'value' => str_repeat( '0', 64 ) )
				);
				if ( ! is_array( $tx_probe ) || isset( $tx_probe['Error'] )
					|| isset( $tx_probe['error'] ) ) {
					$verdict = 'DEGRADED';
					$detail .= __( ', solidity tx-info unavailable', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
				}
				// Solidified height: verification finality rides on it,
				// so head-only freshness is not OK.
				if ( $out_of_budget() ) {
					$verdict = 'DEGRADED';
					$detail .= __( ', solidified height unchecked (time budget)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
				} else {
					$solid = self::health_transport( $endpoint . '/walletsolidity/getnowblock', array() );
					$solid_header = is_array( $solid ) && isset( $solid['block_header']['raw_data'] )
						&& is_array( $solid['block_header']['raw_data'] )
						? $solid['block_header']['raw_data'] : null;
					$solid_number = null !== $solid_header && isset( $solid_header['number'] )
						&& is_numeric( $solid_header['number'] ) ? (int) $solid_header['number'] : null;
					if ( null === $solid_number || $solid_number <= 0 ) {
						$verdict = 'DEGRADED';
						$detail .= __( ', solidified height unavailable', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
					} else {
						$lag = (int) $header['number'] - $solid_number;
						if ( $lag < 0 || $lag > 100 ) {
							$verdict = 'DEGRADED';
						}
						$detail .= sprintf(
							/* translators: 1: solidified block number, 2: lag in blocks */
							__( ', solidified %1$d (lag %2$d)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
							$solid_number,
							$lag
						);
					}
				}
				// Events method actually used by the verifier.
				if ( $out_of_budget() ) {
					$verdict = 'DEGRADED';
					$detail .= __( ', events method unchecked (time budget)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
				} else {
					$events = self::health_transport(
						$endpoint . '/v1/transactions/' . str_repeat( '0', 64 ) . '/events?limit=1',
						null
					);
					if ( ! is_array( $events ) || ! isset( $events['data'] ) || ! is_array( $events['data'] )
						|| isset( $events['error'] ) || isset( $events['Error'] )
						|| ( array_key_exists( 'success', $events ) && true !== $events['success'] ) ) {
						$verdict = 'DEGRADED';
						$detail .= __( ', events method unavailable', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
					}
				}
			}
			return array(
				'status' => sprintf(
					/* translators: 1: verdict, 2: milliseconds, 3: block number, 4: block age seconds, 5: method detail */
					__( '%1$s (%2$d ms, block %3$d, %4$d s old%5$s)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$verdict,
					$ms(),
					(int) $header['number'],
					$age,
					$detail
				),
				'height' => (int) $header['number'],
			);
		}

		// TON: a numeric masterchain seqno is required for any OK.
		if ( $out_of_budget() ) {
			return $skipped;
		}
		$response = self::health_transport( $endpoint . '/api/v3/masterchainInfo', null );
		$seqno = is_array( $response ) && isset( $response['last']['seqno'] ) && is_numeric( $response['last']['seqno'] )
			? (int) $response['last']['seqno'] : null;
		if ( null === $seqno || $seqno <= 0 ) {
			return array( 'status' => __( 'FAILED (no masterchain seqno)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'height' => null );
		}
		$utime = isset( $response['last']['utime'] ) && is_numeric( $response['last']['utime'] )
			? (int) $response['last']['utime'] : null;
		if ( null === $utime ) {
			return array(
				'status' => sprintf(
					/* translators: 1: milliseconds, 2: masterchain seqno */
					__( 'DEGRADED (%1$d ms, masterchain seqno %2$d, no timestamp: freshness unknown)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$ms(),
					$seqno
				),
				'height' => $seqno,
			);
		}
		$age     = time() - $utime;
		$verdict = $age_verdict( $age );
		if ( $seqno < $height_floor ) {
			$verdict = 'DEGRADED';
		}
		$detail = '';
		// Jetton-transfers method actually used by the verifier,
		// with the configured owner exactly as verification sends it.
		$owner = isset( $network['configured_address'] ) && is_string( $network['configured_address'] )
			? USDTPay_Validator::canonical_address( 'ton', $network['configured_address'] ) : '';
		if ( '' === $owner || ! isset( $network['contract'] ) ) {
			$verdict = 'DEGRADED';
			$detail  = __( ', jetton method unchecked (no configured owner)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		} elseif ( $out_of_budget() ) {
			$verdict = 'DEGRADED';
			$detail  = __( ', jetton method unchecked (time budget)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
		} else {
			$jetton = self::health_transport(
				$endpoint . '/api/v3/jetton/transfers?' . http_build_query(
					array(
						'owner_address' => $owner,
						'jetton_master' => (string) $network['contract'],
						'direction'     => 'in',
						'limit'         => 1,
						'offset'        => 0,
						'sort'          => 'desc',
					)
				),
				null
			);
			if ( ! is_array( $jetton ) || ! isset( $jetton['jetton_transfers'] )
				|| ! is_array( $jetton['jetton_transfers'] ) ) {
				$verdict = 'DEGRADED';
				$detail  = __( ', jetton transfers method unavailable', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
			}
		}
		return array(
			'status' => sprintf(
				/* translators: 1: verdict, 2: milliseconds, 3: masterchain seqno, 4: age seconds, 5: method detail */
				__( '%1$s (%2$d ms, masterchain seqno %3$d, %4$d s old%5$s)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$verdict,
				$ms(),
				$seqno,
				$age,
				$detail
			),
			'height' => $seqno,
		);
	}

	/**
	 * Test the endpoints of configured networks only, serialized with a
	 * lock plus a one-minute cooldown and an overall deadline; stash
	 * results for display.
	 */
	private static function health_check() {
		if ( ! self::acquire_lock( 'usdtpay_health', 0 ) ) {
			self::notice( 'warning', __( 'A health check is already running; wait for it to finish.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			self::redirect( self::return_url() );
		}
		try {
			$cooldown_key = 'usdtpay_health_cooldown';
			if ( get_transient( $cooldown_key ) ) {
				self::notice( 'warning', __( 'A health check ran in the last minute; wait before running it again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				self::redirect( self::return_url() );
			}
			$configured = self::configured_networks();
			if ( array() === $configured ) {
				self::notice(
					'warning',
					defined( 'USDTPAY_ADDRESSES' ) && ! is_array( USDTPAY_ADDRESSES )
						? __( 'USDTPAY_ADDRESSES is defined in wp-config.php but is not an array, so no network is configured (fail-closed) and there is nothing to test. Fix the constant or remove it.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
						: __( 'No networks are configured yet, so there is nothing to test. Add a wallet address first.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
				);
				self::redirect( self::return_url() );
			}
			set_transient( $cooldown_key, 1, MINUTE_IN_SECONDS );

			$rows     = array();
			$deadline = microtime( true ) + 45;
			foreach ( USDTPay_Networks::all() as $network_id => $network ) {
				if ( ! isset( $configured[ $network_id ] ) || ! isset( $network['rpcs'] ) || ! is_array( $network['rpcs'] ) ) {
					continue;
				}
				$network_rows = array();
				foreach ( $network['rpcs'] as $endpoint ) {
					if ( ! is_string( $endpoint ) ) {
						continue;
					}
					// Reserve one transport timeout so the last probe
					// cannot run far past the budget; the deadline is
					// also checked between sub-requests in the probe.
					if ( microtime( true ) + 5 > $deadline ) {
						$network_rows[] = array( $network['label'], $endpoint, __( 'SKIPPED (time budget)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), null );
						continue;
					}
					$network['id'] = $network_id;
					$network['configured_address'] = $configured[ $network_id ];
					$probe = self::health_probe( $network, $endpoint, $deadline );
					$network_rows[] = array( $network['label'], $endpoint, $probe['status'], $probe['height'] );
				}
				// Large height divergence between endpoints of one
				// network is DEGRADED, not OK (small divergence is
				// normal and left alone).
				$heights = array_filter( array_column( $network_rows, 3 ), 'is_int' );
				// Divergence cap by block time: 1000 masterchain/TRON
				// blocks is hours of lag, not a small divergence.
				$divergence_caps = array( 'ton' => 100, 'trc20' => 100, 'solana' => 1000 );
				$divergence_cap  = isset( $divergence_caps[ $network_id ] ) ? $divergence_caps[ $network_id ] : 1000;
				if ( count( $heights ) > 1 && max( $heights ) - min( $heights ) > $divergence_cap ) {
					foreach ( $network_rows as $i => $row ) {
						if ( 0 === strpos( $row[2], 'OK' )
							&& is_int( $row[3] ) && $row[3] < max( $heights ) - $divergence_cap ) {
							$network_rows[ $i ][2] = 'DEGRADED' . substr( $row[2], 2 )
								. ' ' . __( '[endpoint heights diverge]', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
						}
					}
				}
				foreach ( $network_rows as $row ) {
					$rows[] = array( $row[0], $row[1], $row[2] );
				}
			}
			set_transient( 'usdtpay_health_' . get_current_user_id(), $rows, 5 * MINUTE_IN_SECONDS );
			self::log( sprintf( 'health: %d endpoints on configured networks [%s] by %s', count( $rows ), implode( ', ', array_keys( $configured ) ), self::actor() ) );
			self::redirect( self::return_url() );
		} finally {
			self::release_lock( 'usdtpay_health' );
		}
	}

}
