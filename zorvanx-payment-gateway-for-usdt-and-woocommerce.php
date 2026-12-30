<?php
/**
 * Plugin Name:       Zorvanx Payment Gateway for USDT and WooCommerce
 * Description:       Accept USDT to your own wallet on TRON, BNB Chain, Ethereum, Polygon, Arbitrum, Base, Solana and TON. Non-custodial, no plugin fees.
 * Version:           0.1.0
 * Author:            zorvanx
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       zorvanx-payment-gateway-for-usdt-and-woocommerce
 * Domain Path:       /languages
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * WC requires at least: 8.2
 * WC tested up to:   11.4.1
 * Requires Plugins:  woocommerce
 *
 * @package Zorvanx_Payment_Gateway_for_USDT
 */

defined( 'ABSPATH' ) || exit;

define( 'USDTPAY_VERSION', '0.1.0' );
define( 'USDTPAY_PLUGIN_FILE', __FILE__ );
define( 'USDTPAY_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
/** Schema version: 3 = v2 + unique-amount reservation table, verified migration. */
define( 'USDTPAY_DB_VERSION', 3 );
/** Test mode auto-expires this many seconds after being switched on. */
define( 'USDTPAY_TEST_MODE_TTL', 2 * HOUR_IN_SECONDS );
/** Longest TXID ever accepted (Solana signatures are 86-88 chars). */
define( 'USDTPAY_MAX_TXID_LENGTH', 128 );

require_once USDTPAY_PLUGIN_DIR . 'includes/class-usdtpay-validator.php';
require_once USDTPAY_PLUGIN_DIR . 'includes/class-usdtpay-networks.php';
require_once USDTPAY_PLUGIN_DIR . 'includes/class-usdtpay-verifier.php';
require_once USDTPAY_PLUGIN_DIR . 'includes/class-usdtpay-admin.php';
USDTPay_Admin::init();

/* -------------------------------------------------------------------------
 * Small helpers
 * ---------------------------------------------------------------------- */

/**
 * Scalar string from untrusted input; arrays/objects become '' (no TypeError).
 *
 * @param mixed $value Raw value.
 * @return string
 */
function usdtpay_scalar_string( $value ) {
	if ( is_string( $value ) ) {
		return $value;
	}
	if ( is_int( $value ) || is_float( $value ) ) {
		return (string) $value;
	}
	return '';
}

/**
 * One scalar POST field, unslashed and cleaned; arrays become ''.
 *
 * @param string $key Field name.
 * @return string
 */
function usdtpay_post_string( $key ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers verify nonce/capability.
	if ( ! isset( $_POST[ $key ] ) || ( ! is_string( $_POST[ $key ] ) && ! is_numeric( $_POST[ $key ] ) ) ) {
		return '';
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers verify nonce/capability.
	return (string) sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
}

/**
 * Gateway settings array (never assume the option is an array).
 *
 * @return array
 */
function usdtpay_settings() {
	$settings = get_option( 'woocommerce_usdtpay_settings', array() );
	return is_array( $settings ) ? $settings : array();
}

/**
 * The registered gateway instance, or null.
 *
 * @return object|null
 */
function usdtpay_gateway() {
	if ( ! function_exists( 'WC' ) || ! WC() || ! method_exists( WC(), 'payment_gateways' ) ) {
		return null;
	}
	$manager = WC()->payment_gateways();
	if ( ! $manager || ! method_exists( $manager, 'payment_gateways' ) ) {
		return null;
	}
	$gateways = $manager->payment_gateways();
	return isset( $gateways['usdtpay'] ) && is_object( $gateways['usdtpay'] ) ? $gateways['usdtpay'] : null;
}

/**
 * One gateway option with settings-array fallback (works if gateway disabled).
 *
 * @param string $key     Option key.
 * @param mixed  $default Default.
 * @return mixed
 */
function usdtpay_gateway_option( $key, $default = '' ) {
	$gateway = usdtpay_gateway();
	if ( $gateway && method_exists( $gateway, 'get_option' ) ) {
		return $gateway->get_option( $key, $default );
	}
	$settings = usdtpay_settings();
	return isset( $settings[ $key ] ) ? $settings[ $key ] : $default;
}

/**
 * Configured network => address map, from the gateway or raw settings.
 *
 * @return array<string,string>
 */
function usdtpay_configured_networks() {
	$gateway = usdtpay_gateway();
	if ( $gateway && method_exists( $gateway, 'configured_networks' ) ) {
		$networks = $gateway->configured_networks();
		return is_array( $networks ) ? $networks : array();
	}
	return usdtpay_configured_networks_from_settings( usdtpay_settings() );
}

/**
 * Configured networks from RAW settings, bypassing the gateway
 * singleton. The singleton's settings belong to the blog it was
 * constructed on; after switch_to_blog() it would report the
 * original site's addresses for every other site (multisite
 * shared-wallet warning false positives). USDTPAY_ADDRESSES is
 * still a total, fail-closed override.
 *
 * @param array $settings Raw gateway settings of the CURRENT blog.
 * @return array<string,string>
 */
function usdtpay_configured_networks_from_settings( $settings ) {
	$networks = array();
	if ( defined( 'USDTPAY_ADDRESSES' ) ) {
		// Constant wins exactly like the gateway: a malformed (non-array)
		// constant disables every network instead of resurrecting the
		// database addresses as ghost networks.
		if ( ! is_array( USDTPAY_ADDRESSES ) ) {
			return $networks;
		}
		foreach ( USDTPAY_ADDRESSES as $network_id => $address ) {
			$address = trim( usdtpay_scalar_string( $address ) );
			if ( is_string( $network_id ) && USDTPay_Networks::is_valid_address( $network_id, $address ) ) {
				$networks[ $network_id ] = $address;
			}
		}
		return $networks;
	}
	$settings = is_array( $settings ) ? $settings : array();
	foreach ( array_keys( USDTPay_Networks::all() ) as $network_id ) {
		$address = isset( $settings[ $network_id . '_address' ] ) ? trim( usdtpay_scalar_string( $settings[ $network_id . '_address' ] ) ) : '';
		if ( USDTPay_Networks::is_valid_address( $network_id, $address ) ) {
			$networks[ $network_id ] = $address;
		}
	}
	return $networks;
}

/**
 * Human network label without depending on the gateway class being loaded.
 *
 * @param string $network Network id.
 * @return string
 */
function usdtpay_network_label( $network ) {
	$network = usdtpay_scalar_string( $network );
	if ( class_exists( 'USDTPay_Gateway' ) && method_exists( 'USDTPay_Gateway', 'network_label' ) ) {
		return USDTPay_Gateway::network_label( $network );
	}
	$config = USDTPay_Networks::get( $network );
	return null !== $config ? $config['label'] : $network;
}

/**
 * Whether this order has actually been paid, regardless of Woo status.
 *
 * The persistent meta marker is authoritative: with final_status=on-hold
 * (manual review) WooCommerce is_paid() goes back to false after payment,
 * which must never re-open the payment box, a second payment, or cron
 * cancellation. date_paid is a second persistent witness.
 *
 * @param WC_Order $order Order.
 * @return bool
 */
function usdtpay_order_is_paid( $order ) {
	if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
		return false;
	}
	if ( in_array( (string) $order->get_meta( '_usdtpay_status' ), array( 'paid', 'paid_manual', 'paid_test' ), true ) ) {
		return true;
	}
	if ( (int) $order->get_meta( '_usdtpay_paid_at' ) > 0 ) {
		return true;
	}
	if ( method_exists( $order, 'is_paid' ) && $order->is_paid() ) {
		return true;
	}
	if ( method_exists( $order, 'get_date_paid' ) && $order->get_date_paid() ) {
		return true;
	}
	return false;
}

/**
 * JSON list meta as array (tolerates legacy/corrupt values).
 *
 * @param WC_Order $order Order.
 * @param string   $key   Meta key.
 * @return array
 */
function usdtpay_meta_list( $order, $key ) {
	$value = $order->get_meta( $key );
	if ( is_array( $value ) ) {
		return $value;
	}
	if ( is_string( $value ) && '' !== $value ) {
		$decoded = json_decode( $value, true );
		return is_array( $decoded ) ? $decoded : array();
	}
	return array();
}

/**
 * Store a JSON list meta, capped.
 *
 * @param WC_Order $order Order.
 * @param string   $key   Meta key.
 * @param array    $list  List.
 * @param int      $cap   Max entries (keeps the newest).
 */
function usdtpay_set_meta_list( $order, $key, $list, $cap = 20 ) {
	if ( count( $list ) > $cap ) {
		$list = array_slice( $list, -$cap );
	}
	$order->update_meta_data( $key, wp_json_encode( array_values( $list ) ) );
}

/**
 * Add an order note at most once per key (cron/retry note spam guard).
 * Caller saves the order. Returns true when the note was added.
 *
 * @param WC_Order $order Order.
 * @param string   $key   Dedupe key.
 * @param string   $note  Note text.
 * @return bool
 */
function usdtpay_add_note_once( $order, $key, $note ) {
	// A test token must never land in a permanent order note, whoever
	// built the text (admin reverify details included).
	$note = preg_replace( '/\btest_[A-Za-z0-9_-]{8,}\b/i', '(test token)', (string) $note );
	$sent = usdtpay_meta_list( $order, '_usdtpay_notes_sent' );
	if ( in_array( $key, $sent, true ) ) {
		return false;
	}
	$sent[] = $key;
	if ( count( $sent ) > 200 ) {
		// Prune non-critical dedupe keys first so a flood of bogus-TXID
		// notes cannot evict second-payment/review/paid dedupe keys.
		$critical = array( 'second_payment:', 'review:', 'paid', 'wrong_network:', 'overpaid:', 'underpaid:' );
		$kept = array();
		$overflow = count( $sent ) - 200;
		foreach ( $sent as $sent_key ) {
			$is_critical = false;
			foreach ( $critical as $prefix ) {
				if ( is_string( $sent_key ) && 0 === strpos( $sent_key, $prefix ) ) { $is_critical = true; break; }
			}
			if ( $overflow > 0 && ! $is_critical ) { $overflow--; continue; }
			$kept[] = $sent_key;
		}
		$sent = $kept;
	}
	usdtpay_set_meta_list( $order, '_usdtpay_notes_sent', $sent, 500 );
	$order->add_order_note( $note );
	return true;
}

/**
 * Record a submitted TXID in the order history (never lose a TXID, even
 * when a later bogus submission overwrites the primary meta).
 *
 * @param WC_Order $order   Order.
 * @param string   $network Network id.
 * @param string   $txid    Normalized txid.
 * @param string   $result  Latest result status.
 * @param string   $received Received base units, if known.
 * @return int first_seen timestamp for this txid.
 */
function usdtpay_record_txid_seen( $order, $network, $txid, $result = 'submitted', $received = '' ) {
	$history    = usdtpay_meta_list( $order, '_usdtpay_txids_seen' );
	$first_seen = time();
	$found      = false;
	foreach ( $history as $i => $entry ) {
		if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'] )
			&& $entry['network'] === $network && $entry['txid'] === $txid ) {
			$first_seen               = isset( $entry['first_seen'] ) ? (int) $entry['first_seen'] : $first_seen;
			$history[ $i ]['last_seen'] = time();
			if ( in_array( $result, array( 'not_found', 'unavailable' ), true ) ) {
				$history[ $i ]['attempts'] = ( isset( $entry['attempts'] ) ? (int) $entry['attempts'] : 0 ) + 1;
			} elseif ( ! in_array( $result, array( 'submitted', 'second_payment_submitted' ), true ) ) {
				$history[ $i ]['attempts'] = 0;
			}
			// A transient unavailable/not_found re-check must not degrade
			// a positively classified entry (it is what cron must follow).
			$protected_results = array( 'ok', 'pending_confirmations', 'confirming', 'wrong_amount', 'underpaid', 'overpaid', 'wrong_network', 'wrong_network_pending', 'needs_review', 'second_payment', 'already_paid' );
			if ( ! in_array( isset( $entry['result'] ) ? (string) $entry['result'] : '', $protected_results, true )
				|| ! in_array( $result, array( 'unavailable', 'not_found', 'submitted' ), true ) ) {
				$history[ $i ]['result'] = $result;
			}
			if ( '' !== $received ) {
				$history[ $i ]['received_base_units'] = $received;
			}
			$found = true;
			break;
		}
	}
	if ( ! $found ) {
		$history[] = array(
			'network'             => $network,
			'txid'                => $txid,
			'first_seen'          => $first_seen,
			'last_seen'           => $first_seen,
			'result'              => $result,
			'received_base_units' => $received,
			'attempts'            => in_array( $result, array( 'not_found', 'unavailable' ), true ) ? 1 : 0,
		);
	}
	// Cap history without evicting genuine/classified entries: a flood of
	// bogus TXIDs must not displace the confirming payment's first_seen
	// (grace) or a classified payment from the record.
	if ( count( $history ) > 100 ) {
		$protected_results = array( 'ok', 'pending_confirmations', 'confirming', 'wrong_amount', 'underpaid', 'overpaid', 'wrong_network', 'wrong_network_pending', 'needs_review', 'second_payment', 'already_paid' );
		$pinned = array_filter( array(
			(string) $order->get_meta( '_usdtpay_txid' ),
			(string) $order->get_meta( '_usdtpay_detected_txid' ),
		) );
		foreach ( usdtpay_partial_payments( $order ) as $partial_entry ) { $pinned[] = (string) $partial_entry['txid']; }
		$kept = array();
		$overflow = count( $history ) - 100;
		foreach ( $history as $entry ) {
			$result = is_array( $entry ) && isset( $entry['result'] ) ? (string) $entry['result'] : '';
			if ( $overflow > 0 && ! in_array( $result, $protected_results, true )
				&& ! ( is_array( $entry ) && isset( $entry['txid'] ) && in_array( (string) $entry['txid'], $pinned, true ) ) ) {
				$overflow--;
				continue;
			}
			$kept[] = $entry;
		}
		$history = $kept;
	}
	usdtpay_set_meta_list( $order, '_usdtpay_txids_seen', $history, 100 );
	return $first_seen;
}

/**
 * first_seen timestamp for a txid in history, or 0.
 *
 * @param WC_Order $order   Order.
 * @param string   $network Network id.
 * @param string   $txid    Normalized txid.
 * @return int
 */
function usdtpay_txid_first_seen( $order, $network, $txid ) {
	foreach ( usdtpay_meta_list( $order, '_usdtpay_txids_seen' ) as $entry ) {
		if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'], $entry['first_seen'] )
			&& $entry['network'] === $network && $entry['txid'] === $txid ) {
			return (int) $entry['first_seen'];
		}
	}
	return 0;
}

/**
 * Subtract non-negative integer strings ($a >= $b assumed; clamps at 0).
 *
 * @param string $a Minuend.
 * @param string $b Subtrahend.
 * @return string
 */
function usdtpay_decimal_subtract( $a, $b ) {
	$a = ltrim( (string) $a, '0' );
	$b = ltrim( (string) $b, '0' );
	$a = '' === $a ? '0' : $a;
	$b = '' === $b ? '0' : $b;
	if ( USDTPay_Validator::decimal_compare( $a, $b ) <= 0 ) {
		return '0';
	}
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
 * Format base units as a decimal USDT string.
 *
 * @param string $units    Base units integer string.
 * @param int    $decimals Token decimals.
 * @return string
 */
function usdtpay_format_base_units( $units, $decimals ) {
	$units    = ltrim( (string) $units, '0' );
	$units    = '' === $units ? '0' : $units;
	$decimals = max( 0, (int) $decimals );
	if ( 0 === $decimals ) {
		return $units;
	}
	$units = str_pad( $units, $decimals + 1, '0', STR_PAD_LEFT );
	$whole = substr( $units, 0, -$decimals );
	$frac  = rtrim( substr( $units, -$decimals ), '0' );
	return '' === $frac ? $whole : $whole . '.' . $frac;
}

/**
 * Canonical identity key of a partial payment: network + canonical
 * TXID form. The same payment recorded in two encodings is ONE
 * partial (EVM 0x/bare/any case, TRON 0x/bare, TON base64/hex), and
 * two different payments are never merged: Solana signatures are
 * case-sensitive base58, so lowercasing them (the old dedup key)
 * merged distinct partials and undercounted the total. Forms that
 * do not normalize (legacy/placeholder entries) keep an exact key,
 * except a bare/0x 64-hex hash, which canonicalizes to bare lower.
 *
 * @param string $network Network id.
 * @param string $txid    TXID in any recorded form.
 * @return string
 */
function usdtpay_partial_identity_key( $network, $txid ) {
	$network = (string) $network;
	$txid    = trim( (string) $txid );
	if ( 'solana' === $network ) {
		return $network . '|' . $txid; // Case-sensitive: never fold.
	}
	$normalized = null !== USDTPay_Networks::get( $network )
		? USDTPay_Validator::normalize_txid( $txid, $network ) : '';
	$candidate  = '' !== $normalized ? $normalized : $txid;
	$bare       = 0 === stripos( $candidate, '0x' ) ? substr( $candidate, 2 ) : $candidate;
	if ( 1 === preg_match( '/^[0-9a-fA-F]{64}$/', $bare ) ) {
		return $network . '|' . strtolower( $bare );
	}
	return $network . '|' . $candidate;
}

/**
 * Accumulated partial payments for an order.
 *
 * @param WC_Order $order Order.
 * @return array<int,array>
 */
function usdtpay_partial_payments( $order ) {
	$partials = array();
	foreach ( usdtpay_meta_list( $order, '_usdtpay_partial_payments' ) as $entry ) {
		if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'], $entry['received_base_units'] ) ) {
			$partials[] = $entry;
		}
	}
	// An admin-accepted partial is visible here with kind
	// accepted_partial. Zone D may persist that entry itself; when it
	// only persisted the accepted total scalar, synthesise the DELTA
	// over legacy partial entries on the accepted network, so the
	// accepted money is counted once, never legacy + accepted twice.
	$accepted = trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_accepted_partial_total' ) ) );
	if ( '' !== $accepted && '1' !== (string) $order->get_meta( '_usdtpay_accept_no_payment' ) ) {
		$has_kind = false;
		foreach ( $partials as $entry ) {
			if ( isset( $entry['kind'] ) && 'accepted_partial' === $entry['kind'] ) {
				$has_kind = true;
			}
		}
		if ( ! $has_kind ) {
			$accept_network = trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_accept_network' ) ) );
			if ( null === USDTPay_Networks::get( $accept_network ) ) {
				$accept_network = (string) $order->get_meta( '_usdtpay_network' );
			}
			$config = USDTPay_Networks::get( $accept_network );
			if ( null !== $config ) {
				$accepted_units = USDTPay_Validator::amount_to_base_units( $accepted, (int) $config['decimals'] );
				if ( null !== $accepted_units ) {
					$legacy = '0';
					foreach ( $partials as $entry ) {
						if ( $entry['network'] === $accept_network && ctype_digit( (string) $entry['received_base_units'] ) ) {
							$legacy = USDTPay_Validator::decimal_add( $legacy, (string) $entry['received_base_units'] );
						}
					}
					if ( USDTPay_Validator::decimal_compare( $accepted_units, $legacy ) > 0 ) {
						$txid = trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_detected_txid' ) ) );
						if ( '' === $txid || (string) $order->get_meta( '_usdtpay_detected_network' ) !== $accept_network ) {
							$txid = trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_txid' ) ) );
						}
						$partials[] = array(
							'network'             => $accept_network,
							'txid'                => '' !== $txid && 'test-token' !== $txid ? $txid : 'accepted-partial',
							'received_base_units' => usdtpay_decimal_subtract( $accepted_units, $legacy ),
							'kind'                => 'accepted_partial',
							'at'                  => (int) $order->get_meta( '_usdtpay_remaining_accepted_at' ) ?: (int) $order->get_meta( '_usdtpay_accept_at' ),
						);
					}
				}
			}
		}
	}
	return $partials;
}

/**
 * Sum of accumulated partial base units (same network as the order only).
 * The accepted-partial total floors the list sum (converted at this
 * network's decimals) without double-counting legacy entries: an exact
 * full payment after an accepted partial is an overpayment, not a
 * second full payment.
 *
 * @param WC_Order $order   Order.
 * @param string   $network Network id.
 * @return string
 */
function usdtpay_partials_total( $order, $network ) {
	// Malformed money floors saturate (zone A decimal contract): a
	// corrupt scalar/entry must never read as zero and let an exact
	// full payment auto-complete over money already received.
	$sentinel = str_repeat( '9', 129 );
	$config   = USDTPay_Networks::get( $network );
	$accepted = trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_accepted_partial_total' ) ) );
	$accepted_units = null;
	if ( '' !== $accepted && '1' !== (string) $order->get_meta( '_usdtpay_accept_no_payment' ) ) {
		if ( null === usdtpay_amount_units18( $accepted ) ) {
			return $sentinel; // Globally malformed accepted total.
		}
		if ( null !== $config ) {
			$accepted_units = USDTPay_Validator::amount_to_base_units( $accepted, (int) $config['decimals'] );
		}
	}
	$total = '0';
	$seen  = array();
	foreach ( usdtpay_partial_payments( $order ) as $entry ) {
		if ( $entry['network'] !== $network ) {
			continue;
		}
		$units = trim( (string) $entry['received_base_units'] );
		if ( ! ctype_digit( $units ) ) {
			return $sentinel;
		}
		// kind=accepted_partial is the increment of the cumulative
		// accepted scalar: when that scalar converts on this
		// network it floors the total below, so the entry itself
		// is excluded from the automatic sum (never counted
		// twice). Without a convertible scalar the entry is the
		// only record and stays counted (fail toward overpaid).
		if ( isset( $entry['kind'] ) && 'accepted_partial' === $entry['kind']
			&& null !== $accepted_units ) {
			continue;
		}
		$key = usdtpay_partial_identity_key( $network, (string) $entry['txid'] );
		if ( isset( $seen[ $key ] ) ) {
			if ( USDTPay_Validator::decimal_compare( $units, $seen[ $key ] ) > 0 ) {
				$total = USDTPay_Validator::decimal_add(
					$total,
					usdtpay_decimal_subtract( $units, $seen[ $key ] )
				);
				$seen[ $key ] = $units;
			}
			continue;
		}
		$seen[ $key ] = $units;
		$total = USDTPay_Validator::decimal_add( $total, $units );
	}
	if ( null !== $accepted_units && USDTPay_Validator::decimal_compare( $accepted_units, $total ) > 0 ) {
		$total = $accepted_units;
	}
	// Persistent accumulated total survives list capping/eviction.
	if ( $network === (string) $order->get_meta( '_usdtpay_network' ) ) {
		$stored = trim( (string) $order->get_meta( '_usdtpay_partials_total_base_units' ) );
		if ( '' !== $stored && ! ctype_digit( $stored ) ) {
			return $sentinel;
		}
		if ( '' !== $stored
			&& USDTPay_Validator::decimal_compare( $stored, $total ) > 0 ) {
			return $stored;
		}
	}
	return $total;
}

/**
 * Accumulated partials in 18-decimal units across ALL networks, so
 * cross-network accepted money (e.g. a BSC partial with more than
 * 6 decimals on an Ethereum order) still counts toward overpaid /
 * remainder arithmetic instead of vanishing from the order-network
 * total. Same exclusion/dedup/malformed rules as
 * usdtpay_partials_total().
 *
 * @param WC_Order $order Order.
 * @return string 18-decimal base units (sentinel when malformed).
 */
function usdtpay_partials_total_units18( $order ) {
	$sentinel = str_repeat( '9', 129 );
	$accepted = trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_accepted_partial_total' ) ) );
	$accepted_units18 = null;
	if ( '' !== $accepted && '1' !== (string) $order->get_meta( '_usdtpay_accept_no_payment' ) ) {
		$accepted_units18 = usdtpay_amount_units18( $accepted );
		if ( null === $accepted_units18 ) {
			return $sentinel;
		}
	}
	$total = '0';
	$seen  = array();
	foreach ( usdtpay_partial_payments( $order ) as $entry ) {
		$config = USDTPay_Networks::get( (string) $entry['network'] );
		if ( null === $config ) {
			return $sentinel;
		}
		$units = trim( (string) $entry['received_base_units'] );
		if ( ! ctype_digit( $units ) ) {
			return $sentinel;
		}
		if ( isset( $entry['kind'] ) && 'accepted_partial' === $entry['kind']
			&& null !== $accepted_units18 ) {
			continue;
		}
		$decimals = (int) $config['decimals'];
		$units18  = '0' === ltrim( $units, '0' ) ? '0'
			: ltrim( $units, '0' ) . str_repeat( '0', max( 0, 18 - $decimals ) );
		$key = usdtpay_partial_identity_key( (string) $entry['network'], (string) $entry['txid'] );
		if ( isset( $seen[ $key ] ) ) {
			if ( USDTPay_Validator::decimal_compare( $units18, $seen[ $key ] ) > 0 ) {
				$total = USDTPay_Validator::decimal_add(
					$total,
					usdtpay_decimal_subtract( $units18, $seen[ $key ] )
				);
				$seen[ $key ] = $units18;
			}
			continue;
		}
		$seen[ $key ] = $units18;
		$total = USDTPay_Validator::decimal_add( $total, $units18 );
	}
	if ( null !== $accepted_units18
		&& USDTPay_Validator::decimal_compare( $accepted_units18, $total ) > 0 ) {
		$total = $accepted_units18;
	}
	$order_network = (string) $order->get_meta( '_usdtpay_network' );
	$order_config  = USDTPay_Networks::get( $order_network );
	$stored        = trim( (string) $order->get_meta( '_usdtpay_partials_total_base_units' ) );
	if ( '' !== $stored ) {
		if ( ! ctype_digit( $stored ) || null === $order_config ) {
			return $sentinel;
		}
		$stored18 = '0' === ltrim( $stored, '0' ) ? '0'
			: ltrim( $stored, '0' ) . str_repeat( '0', max( 0, 18 - (int) $order_config['decimals'] ) );
		if ( USDTPay_Validator::decimal_compare( $stored18, $total ) > 0 ) {
			$total = $stored18;
		}
	}
	return $total;
}

/**
 * Whether every recorded partial entry is claimed in the ledger by
 * THIS order. Meta alone never proves money: a cloned order copies
 * the partial list (and the accepted-total scalar) of the paid
 * original, so auto-completion from an exact partial sum requires
 * each entry's (network, txid) claim to belong to this order.
 * Placeholder/synthesised entries without a real claimed TXID fail.
 *
 * @param WC_Order $order Order.
 * @return bool
 */
function usdtpay_partials_all_claimed_by_order( $order ) {
	$partials = usdtpay_partial_payments( $order );
	if ( array() === $partials ) {
		return false;
	}
	$seen = array();
	foreach ( $partials as $entry ) {
		$network    = (string) $entry['network'];
		$normalized = USDTPay_Validator::normalize_txid( (string) $entry['txid'], $network );
		if ( '' === $normalized ) {
			return false;
		}
		$key = $network . '|' . $normalized;
		if ( isset( $seen[ $key ] ) ) {
			continue;
		}
		$seen[ $key ] = true;
		if ( usdtpay_claim_owner( $network, $normalized ) !== (int) $order->get_id() ) {
			return false;
		}
	}
	return true;
}

/**
 * Sum of the recorded partial ENTRIES alone (18-decimal units,
 * deduped by network|txid keeping the max, every kind counted),
 * ignoring accepted-total/stored-total scalar floors. Null when any
 * entry is malformed. Auto-completion from an exact partial sum
 * must be proven by entries, never by a copied scalar.
 *
 * @param WC_Order $order Order.
 * @return string|null
 */
function usdtpay_partials_entries_total_units18( $order ) {
	$total = '0';
	$seen  = array();
	foreach ( usdtpay_partial_payments( $order ) as $entry ) {
		$config = USDTPay_Networks::get( (string) $entry['network'] );
		$units  = trim( (string) $entry['received_base_units'] );
		if ( null === $config || ! ctype_digit( $units ) ) {
			return null;
		}
		$decimals = (int) $config['decimals'];
		$units18  = '0' === ltrim( $units, '0' ) ? '0'
			: ltrim( $units, '0' ) . str_repeat( '0', max( 0, 18 - $decimals ) );
		$key = usdtpay_partial_identity_key( (string) $entry['network'], (string) $entry['txid'] );
		if ( isset( $seen[ $key ] ) ) {
			if ( USDTPay_Validator::decimal_compare( $units18, $seen[ $key ] ) > 0 ) {
				$total        = USDTPay_Validator::decimal_add(
					$total,
					usdtpay_decimal_subtract( $units18, $seen[ $key ] )
				);
				$seen[ $key ] = $units18;
			}
			continue;
		}
		$seen[ $key ] = $units18;
		$total        = USDTPay_Validator::decimal_add( $total, $units18 );
	}
	return $total;
}

/**
 * Whether a pending (pre-finality) exact payment may be claimed now:
 * only corroborated evidence (zone A contract key `corroborated`) or
 * finality itself. A missing key is NOT corroboration.
 *
 * @param array $entry Verifier result or detection match.
 * @return bool
 */
function usdtpay_pending_claimable( $entry ) {
	return is_array( $entry )
		&& ( ! empty( $entry['corroborated'] ) || ! empty( $entry['finality_met'] ) );
}

/**
 * Exact decimal amount to 18-decimal units, or null. Zero is '0'.
 *
 * @param mixed $amount Decimal string.
 * @return string|null
 */
function usdtpay_amount_units18( $amount ) {
	$amount = trim( usdtpay_scalar_string( $amount ) );
	if ( 1 === preg_match( '/^0+(?:\.0+)?$/', $amount ) ) {
		return '0';
	}
	return USDTPay_Validator::amount_to_base_units( $amount, 18 );
}

/**
 * Fresh copy of an order (re-read before state transitions).
 *
 * @param int      $order_id Order id.
 * @param WC_Order $fallback Fallback object.
 * @return WC_Order
 */
/**
 * Whether a remainder amount carries a unique sub-cent (micro) component.
 * A "round" remainder (exact multiple of 0.01 USDT, e.g. 4 or 4.50) has
 * no unique suffix: any unrelated income of that common amount to the
 * public wallet could be presented to steal completion after an admin
 * accepts a chosen partial. Round remainders are therefore claimed and
 * sent to manual review, never auto-completed (R5-03-01). A remainder
 * with a sub-cent component (5.000003, 4.123457, 18-decimal BSC dust)
 * keeps the gated auto-complete path.
 *
 * @param string $amount Decimal amount.
 * @return bool
 */
function usdtpay_amount_has_unique_micro_suffix( $amount ) {
	$units18 = usdtpay_amount_units18( $amount );
	if ( null === $units18 || '0' === $units18 ) {
		return false;
	}
	// 0.01 USDT in 18-decimal units is 10^16; a non-zero remainder
	// modulo that is exactly the sub-cent component.
	$tail = strlen( $units18 ) > 16 ? substr( $units18, -16 ) : $units18;
	return '' !== trim( $tail, '0' );
}

/**
 * Claim exact other-network matches as second payments after a remainder
 * completion (R5-03-02): completing by remainder must not leave an exact
 * full-amount match unclaimed/replayable. Same gates as the paid-order
 * second-payment path: pending only when corroborated/final, never when
 * reserved by another live order; claim errors queue a retry.
 * Caller saves.
 *
 * @param WC_Order $order   Order (now paid by the remainder).
 * @param array    $matches Exact detection matches.
 * @param string   $amount  Expected full amount.
 */
function usdtpay_claim_matches_as_second( $order, $matches, $amount ) {
	foreach ( (array) $matches as $match ) {
		if ( ! isset( $match['network'], $match['txid'] ) ) {
			continue;
		}
		usdtpay_record_detected_payment( $order, $match['network'], $match['txid'], $match['received_base_units'], 'second_payment' );
		$final = ! empty( $match['finality_met'] ) && 'pending_confirmations' !== ( $match['status'] ?? '' );
		if ( ! $final ) {
			$seconds = usdtpay_meta_list( $order, '_usdtpay_second_payments' );
			$found = false;
			foreach ( $seconds as $entry ) {
				if ( is_array( $entry ) && ( $entry['network'] ?? '' ) === $match['network'] && ( $entry['txid'] ?? '' ) === $match['txid'] ) {
					$found = true;
				}
			}
			if ( ! $found ) {
				$seconds[] = array( 'network' => $match['network'], 'txid' => $match['txid'], 'received_base_units' => $match['received_base_units'], 'state' => 'pending', 'at' => time() );
				usdtpay_set_second_payments( $order, $seconds );
			}
		}
		if ( ! usdtpay_pending_claimable( $match ) ) {
			continue;
		}
		$match_address = usdtpay_configured_networks()[ $match['network'] ] ?? '';
		if ( '' !== $match_address
			&& usdtpay_amount_reserved_by_other( $match['network'], $match_address, $amount, (int) $order->get_id() ) ) {
			// Reservation may lapse: marker keeps cron following it.
			usdtpay_mark_wrongnet_unsettled( $order, $match['network'], $match['txid'] );
			continue;
		}
		$claim = usdtpay_claim_txid_detailed( $match['network'], $match['txid'], $order->get_id() );
		if ( 'error' === $claim ) {
			usdtpay_queue_claim_retry( $order, $match['network'], $match['txid'] );
			continue;
		}
		usdtpay_clear_claim_retry( $order, $match['network'], $match['txid'] );
		usdtpay_clear_wrongnet_unsettled( $order, $match['network'], $match['txid'] );
		if ( 'replay' === $claim ) {
			continue;
		}
		$seconds = usdtpay_meta_list( $order, '_usdtpay_second_payments' );
		$found = false;
		foreach ( $seconds as $i => $entry ) {
			if ( is_array( $entry ) && ( $entry['network'] ?? '' ) === $match['network'] && ( $entry['txid'] ?? '' ) === $match['txid'] ) {
				$seconds[ $i ]['state'] = $final ? 'final' : 'pending';
				$seconds[ $i ]['received_base_units'] = $match['received_base_units'];
				$found = true;
			}
		}
		if ( ! $found ) {
			$seconds[] = array( 'network' => $match['network'], 'txid' => $match['txid'], 'received_base_units' => $match['received_base_units'], 'state' => $final ? 'final' : 'pending', 'at' => time() );
		}
		usdtpay_set_second_payments( $order, $seconds );
		if ( $final ) {
			$cfg = USDTPay_Networks::get( $match['network'] );
			$detail = sprintf(
				/* translators: 1: amount, 2: network, 3: txid */
				__( 'A second USDT payment of %1$s USDT on %2$s was verified for this already-paid order (TXID %3$s) and claimed for this order. Check whether it needs refunding.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				usdtpay_format_base_units( $match['received_base_units'], null !== $cfg ? (int) $cfg['decimals'] : 6 ),
				usdtpay_network_label( $match['network'] ),
				$match['txid']
			);
			if ( usdtpay_add_note_once( $order, 'second_payment:' . $match['network'] . ':' . $match['txid'], $detail ) ) {
				$order->save();
				wp_mail( get_option( 'admin_email' ), sprintf(
					/* translators: 1: site name, 2: order id */
					__( '[%1$s] Second USDT payment on paid order #%2$d', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					get_bloginfo( 'name' ), $order->get_id()
				), $detail );
			}
		}
	}
	if ( usdtpay_has_pending_second( $order ) || array() !== usdtpay_claim_retry_entries( $order )
		|| array() !== usdtpay_wrongnet_unsettled_entries( $order ) ) {
		$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
	}
}

function usdtpay_fresh_order( $order_id, $fallback = null ) {
	if ( function_exists( 'wc_get_order' ) ) {
		$fresh = wc_get_order( $order_id );
		if ( $fresh && is_object( $fresh ) ) {
			if ( method_exists( $fresh, 'read_meta_data' ) ) {
				$fresh->read_meta_data( true );
			}
			return $fresh;
		}
	}
	return $fallback;
}

/**
 * Canonical form of an address for comparison / hashing (validator-owned:
 * EVM lowercase, TRON base58, TON url-safe friendly, Solana as-is).
 *
 * @param string $network Network id.
 * @param string $address Address.
 * @return string
 */
function usdtpay_canonical_address( $network, $address ) {
	$network = usdtpay_scalar_string( $network );
	$address = trim( usdtpay_scalar_string( $address ) );
	// ONE canonicalization, validator-owned (EVM lower, TRON
	// base58, TON url-safe friendly EQ..., Solana as-is), shared
	// with gateway/admin. No raw-form fallback here: that is how
	// reservation/STOP hashes diverged between zones. Invalid
	// input stays literal so distinct invalid strings differ.
	// Legacy rows hashed under an old form are found through
	// usdtpay_address_hash_variants(), never by re-deriving a
	// second canonical form.
	if ( method_exists( 'USDTPay_Validator', 'canonical_address' ) ) {
		$canonical = USDTPay_Validator::canonical_address( $network, $address );
		if ( is_string( $canonical ) && '' !== $canonical ) {
			return $canonical;
		}
	}
	return $address;
}

/**
 * SHA-256 address hashes for every accepted encoding of an
 * address, canonical first. Reservation rows written before
 * canonicalization unified (TON raw 0:<hex>/UQ, TRON hex) carry
 * a legacy hash; ownership checks must see those rows or a live
 * legacy reservation could be duplicated under the canonical
 * hash and the same unique amount sold twice.
 *
 * @param string $network Network id.
 * @param string $address Wallet address (any accepted encoding).
 * @return string[] Hashes, canonical first.
 */
function usdtpay_address_hash_variants( $network, $address ) {
	$forms = method_exists( 'USDTPay_Validator', 'address_forms' )
		? USDTPay_Validator::address_forms( usdtpay_scalar_string( $network ), trim( usdtpay_scalar_string( $address ) ) )
		: array( usdtpay_canonical_address( $network, $address ) );
	$hashes = array();
	foreach ( $forms as $form ) {
		$hashes[] = hash( 'sha256', $form );
	}
	return array_values( array_unique( $hashes ) );
}


/**
 * Whether the order snapshot is coherent enough to auto-claim/complete.
 * Delegates to USDTPay_Gateway::snapshot_is_coherent() (public static);
 * if that contract is not available yet, fail closed: no auto-pay and
 * no claim, the payment is registered for manual review instead.
 *
 * @param WC_Order $order   Order.
 * @param string   $network Snapshot network.
 * @param string   $address Snapshot address.
 * @param string   $amount  Snapshot amount.
 * @return bool
 */
function usdtpay_snapshot_coherent( $order, $network, $address, $amount ) {
	if ( ! class_exists( 'USDTPay_Gateway' ) || ! method_exists( 'USDTPay_Gateway', 'snapshot_is_coherent' ) ) {
		return false;
	}
	$method = new ReflectionMethod( 'USDTPay_Gateway', 'snapshot_is_coherent' );
	if ( ! $method->isPublic() || ! $method->isStatic() ) {
		return false;
	}
	try {
		return (bool) USDTPay_Gateway::snapshot_is_coherent( $order, $network, $address, $amount );
	} catch ( Throwable $e ) {
		return false;
	}
}

/**
 * Whether a submitted value is a test-token form, any capitalisation.
 * Classification only: token comparison itself stays case-sensitive.
 *
 * @param string $txid Submitted value.
 * @return bool
 */
function usdtpay_is_test_form( $txid ) {
	$txid = strtolower( trim( usdtpay_scalar_string( $txid ) ) );
	return 'test' === $txid || 0 === strpos( $txid, 'test_' );
}

/**
 * Whether an order snapshot address diverges from the currently configured
 * address for its network (changed, removed, or constant malformed).
 * Divergence is the backend STOP: never auto-pay, never instruct more
 * payment to the snapshot; classify for manual reconciliation instead.
 *
 * @param string $network Snapshot network.
 * @param string $address Snapshot address.
 * @return bool
 */
function usdtpay_snapshot_mismatch( $network, $address ) {
	$network = usdtpay_scalar_string( $network );
	if ( '' === $network || '' === trim( usdtpay_scalar_string( $address ) ) ) {
		return false; // No snapshot yet: nothing to diverge from.
	}
	$configured = usdtpay_configured_networks();
	if ( ! isset( $configured[ $network ] ) ) {
		return true;
	}
	return usdtpay_canonical_address( $network, $configured[ $network ] )
		!== usdtpay_canonical_address( $network, $address );
}

/**
 * Fingerprint of the configured network=>address map. Wrong-network sweep
 * marks carry it, so adding a network or rotating an address re-sweeps.
 *
 * @return string
 */
function usdtpay_config_fingerprint() {
	$configured = usdtpay_configured_networks();
	ksort( $configured );
	$parts = array();
	foreach ( $configured as $network => $address ) {
		$parts[] = $network . '=' . usdtpay_canonical_address( $network, $address );
	}
	return hash( 'sha256', implode( '|', $parts ) );
}

/**
 * When the payment snapshot was created (unix ts, 0 unknown). Prefers an
 * explicit snapshot stamp; falls back to the order creation time, which
 * still bounds "payment predates this order" replay.
 *
 * @param WC_Order $order Order.
 * @return int
 */
function usdtpay_snapshot_created_at( $order ) {
	foreach ( array( '_usdtpay_snapshot_created_at', '_usdtpay_created_at', '_usdtpay_snapshot_at' ) as $key ) {
		$value = (int) $order->get_meta( $key );
		if ( $value > 0 ) {
			return $value;
		}
	}
	if ( method_exists( $order, 'get_date_created' ) ) {
		$created = $order->get_date_created();
		if ( $created && method_exists( $created, 'getTimestamp' ) ) {
			return (int) $created->getTimestamp();
		}
	}
	return 0;
}

/**
 * Verifier context for an order: TON expected comment from the snapshot
 * and not_before = snapshot creation (minus clock skew), so a payment
 * made before this order's instructions existed cannot satisfy it.
 *
 * @param WC_Order $order   Order.
 * @param string   $network Network being verified (may differ in a sweep).
 * @return array{expected_comment:string,not_before:int}
 */
function usdtpay_verifier_context( $order, $network, $binding_required = false ) {
	// The TON comment binds only the order's own network payment; a
	// wrong-network sweep to TON has no comment to expect.
	$comment = ( 'ton' === $network && 'ton' === (string) $order->get_meta( '_usdtpay_network' ) )
		? trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_ton_comment' ) ) ) : '';
	$created = usdtpay_snapshot_created_at( $order );
	$context = array(
		'expected_comment' => $comment,
		'not_before'       => $created > 0 ? max( 0, $created - 300 ) : 0,
	);
	if ( $binding_required ) {
		// Order-payment path (never the wrong-network sweep): the
		// verifier must enforce comment/not_before binding, not treat
		// an empty comment as "no context".
		$context['binding_required'] = true;
	}
	return $context;
}

/**
 * Set the meta status, stamping when a classification began so classified
 * orders can expire to review/cancellation instead of holding stock
 * forever. Caller saves.
 *
 * @param WC_Order $order  Order.
 * @param string   $status Meta status.
 */
function usdtpay_set_meta_status( $order, $status ) {
	$previous = (string) $order->get_meta( '_usdtpay_status' );
	$order->update_meta_data( '_usdtpay_status', $status );
	$classified = array( 'confirming', 'underpaid', 'overpaid', 'wrong_network', 'wrong_network_pending', 'needs_review' );
	if ( in_array( $status, $classified, true ) ) {
		if ( (int) $order->get_meta( '_usdtpay_classified_at' ) <= 0 ) {
			$order->update_meta_data( '_usdtpay_classified_at', time() );
		}
		if ( (int) $order->get_meta( '_usdtpay_first_classified_at' ) <= 0 ) {
			$order->update_meta_data( '_usdtpay_first_classified_at', time() );
		}
		// The amount reservation must live as long as the classified
		// order stays claimable (grace deadline), never lapse at the
		// payment-window end while reconciliation is still possible.
		if ( function_exists( 'usdtpay_extend_reservation_for_order' ) ) {
			usdtpay_extend_reservation_for_order( $order );
		}
	} elseif ( in_array( $status, array( 'paid', 'paid_manual', 'paid_test' ), true ) ) {
		$order->delete_meta_data( '_usdtpay_classified_at' );
		$order->delete_meta_data( '_usdtpay_first_classified_at' );
	}
}

/**
 * Whether an IP is inside a trusted-proxy entry (exact IP or CIDR).
 *
 * @param string $ip    Candidate IP.
 * @param string $entry Trusted IP or CIDR.
 * @return bool
 */
function usdtpay_ip_in_trusted_entry( $ip, $entry ) {
	$entry = trim( usdtpay_scalar_string( $entry ) );
	if ( '' === $entry ) {
		return false;
	}
	if ( false === strpos( $entry, '/' ) ) {
		return $ip === $entry;
	}
	list( $subnet, $bits ) = explode( '/', $entry, 2 );
	// Strict numeric bits: '10.0.0.0/', '/abc' or '/8abc' must never
	// silently become /0 or /8 (trusting everyone). Only this entry
	// is rejected, not the whole allowlist.
	if ( 1 !== preg_match( '/^(0|[1-9][0-9]{0,2})$/', trim( $bits ) ) ) {
		return false;
	}
	$bits = (int) trim( $bits );
	$ip_bin = inet_pton( $ip );
	$subnet_bin = inet_pton( trim( $subnet ) );
	if ( false === $ip_bin || false === $subnet_bin || strlen( $ip_bin ) !== strlen( $subnet_bin )
		|| $bits < 0 || $bits > strlen( $ip_bin ) * 8 ) {
		return false;
	}
	$bytes = intdiv( $bits, 8 );
	if ( $bytes > 0 && substr( $ip_bin, 0, $bytes ) !== substr( $subnet_bin, 0, $bytes ) ) {
		return false;
	}
	$rest = $bits % 8;
	if ( 0 === $rest ) {
		return true;
	}
	$mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;
	return ( ord( $ip_bin[ $bytes ] ) & $mask ) === ( ord( $subnet_bin[ $bytes ] ) & $mask );
}

/**
 * Client IP for rate limiting: REMOTE_ADDR by default. Forwarded headers
 * are honoured ONLY when the site opts in via the `usdtpay_trust_proxy`
 * filter, which must describe the trusted chain, because a proxy that
 * APPENDS to X-Forwarded-For leaves client-spoofed entries on the left:
 *
 *  - return an int N: exactly N trusted proxies append to XFF; the
 *    client is the Nth entry from the right (true = legacy, means 1);
 *  - return an array of trusted proxy IPs/CIDRs: walk XFF+REMOTE_ADDR
 *    from the right while entries are trusted; the first untrusted
 *    entry is the client. If REMOTE_ADDR is not trusted, headers are
 *    ignored entirely.
 *
 * X-Real-IP is honoured only with exactly one trusted hop (or a trusted
 * REMOTE_ADDR) and no XFF, and is safe ONLY if that proxy overwrites
 * (never appends/passes through) the header. Anything else falls back
 * to REMOTE_ADDR.
 *
 * @return string Validated IP or 'unknown'.
 */
function usdtpay_client_ip() {
	$remote = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated below.
		? trim( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated below.
	$remote = usdtpay_parse_forwarded_ip( $remote );
	$remote = null !== $remote ? $remote : '';
	$trust = function_exists( 'apply_filters' ) ? apply_filters( 'usdtpay_trust_proxy', false, $remote ) : false;
	if ( true === $trust ) {
		// Legacy boolean opt-in is FAIL-CLOSED: it never described a
		// trusted chain, so on a directly reachable origin any visitor
		// could spoof XFF. Return an int hop count (private proxy) or
		// an allowlist array instead; headers are ignored here.
		return '' !== $remote ? $remote : 'unknown';
	}
	if ( ( is_int( $trust ) && $trust > 0 ) || ( is_array( $trust ) && array() !== $trust ) ) {
		// Integer mode is only honoured behind a private/reserved/
		// loopback peer (the appending proxy itself). A public
		// REMOTE_ADDR means the origin is directly reachable and the
		// hop count proves nothing: use the allowlist array form.
		if ( is_int( $trust ) && ( '' === $remote
			|| false !== filter_var( $remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) ) {
			return '' !== $remote ? $remote : 'unknown';
		}
		// Keep EVERY XFF entry as a hop, invalid ones as null
		// placeholders: dropping "unknown"/"1.2.3.4:1234" before
		// counting shifts the client position onto a spoofed entry.
		$xff = array();
		$has_xff = ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) && is_string( $_SERVER['HTTP_X_FORWARDED_FOR'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated below.
		if ( $has_xff ) {
			foreach ( explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) ) as $candidate ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated below.
				$xff[] = usdtpay_parse_forwarded_ip( trim( $candidate ) );
			}
		}
		if ( is_int( $trust ) ) {
			if ( count( $xff ) >= $trust ) {
				$client = $xff[ count( $xff ) - $trust ];
				return null !== $client ? $client : ( '' !== $remote ? $remote : 'unknown' );
			}
			if ( 1 === $trust && ! $has_xff
				&& ! empty( $_SERVER['HTTP_X_REAL_IP'] ) && is_string( $_SERVER['HTTP_X_REAL_IP'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated below.
				$real = usdtpay_parse_forwarded_ip( trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REAL_IP'] ) ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated below.
				if ( null !== $real ) {
					return $real;
				}
			}
		} else {
			$remote_trusted = false;
			foreach ( $trust as $entry ) {
				if ( '' !== $remote && usdtpay_ip_in_trusted_entry( $remote, $entry ) ) {
					$remote_trusted = true;
					break;
				}
			}
			if ( $remote_trusted ) {
				$chain = array_merge( $xff, array( $remote ) );
				while ( count( $chain ) > 1 ) {
					$last = $chain[ count( $chain ) - 1 ];
					if ( null === $last ) {
						return '' !== $remote ? $remote : 'unknown';
					}
					$is_trusted = false;
					foreach ( $trust as $entry ) {
						if ( usdtpay_ip_in_trusted_entry( $last, $entry ) ) {
							$is_trusted = true;
							break;
						}
					}
					if ( ! $is_trusted ) {
						break;
					}
					array_pop( $chain );
				}
				if ( $has_xff ) {
					$client = $chain[ count( $chain ) - 1 ];
					return null !== $client ? $client : ( '' !== $remote ? $remote : 'unknown' );
				}
				if ( ! empty( $_SERVER['HTTP_X_REAL_IP'] ) && is_string( $_SERVER['HTTP_X_REAL_IP'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated below.
					$real = usdtpay_parse_forwarded_ip( trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REAL_IP'] ) ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated below.
					if ( null !== $real ) {
						return $real;
					}
				}
			}
		}
	}
	return '' !== $remote ? $remote : 'unknown';
}

/**
 * Parse one forwarded-for entry: bare IP, IPv4:port or [IPv6]:port.
 * Null for anything else ('unknown', garbage, zone ids) so callers
 * keep it as a hop placeholder instead of shifting positions.
 *
 * @param string $candidate Entry.
 * @return string|null
 */
function usdtpay_parse_forwarded_ip( $candidate ) {
	$candidate = trim( usdtpay_scalar_string( $candidate ) );
	if ( '' === $candidate ) {
		return null;
	}
	if ( '[' === $candidate[0] ) {
		$close = strpos( $candidate, ']' );
		if ( false === $close ) {
			return null;
		}
		$rest = substr( $candidate, $close + 1 );
		if ( '' !== $rest && 1 !== preg_match( '/^:\d{1,5}$/', $rest ) ) {
			return null;
		}
		$candidate = substr( $candidate, 1, $close - 1 );
	} elseif ( 1 === substr_count( $candidate, ':' ) ) {
		// Single colon can only be IPv4:port (bare IPv6 has several).
		list( $host, $port ) = explode( ':', $candidate, 2 );
		if ( 1 !== preg_match( '/^\d{1,5}$/', $port ) ) {
			return null;
		}
		$candidate = $host;
	}
	if ( false !== strpos( $candidate, '%' ) ) {
		return null; // Zone ids are not a rate-limit identity.
	}
	return false !== filter_var( $candidate, FILTER_VALIDATE_IP ) ? $candidate : null;
}

/* -------------------------------------------------------------------------
 * Locks (per order / cron). MySQL GET_LOCK when available (released by the
 * server if the process dies), atomic add_option with TTL as fallback.
 * ---------------------------------------------------------------------- */

/**
 * Namespaced lock identity: MySQL advisory locks are global to the
 * server, so the name carries DB + table prefix + blog id; two subsites
 * or two installs sharing one MySQL never block each other.
 *
 * @param string $name Logical lock name.
 * @return string Actual lock name (<= 64 chars).
 */
function usdtpay_lock_name( $name ) {
	global $wpdb;
	$db     = defined( 'DB_NAME' ) ? (string) DB_NAME : ( isset( $wpdb->dbname ) ? (string) $wpdb->dbname : '' );
	$prefix = isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
	$blog   = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
	return 'usdtpay_' . substr( hash( 'sha256', $db . '|' . $prefix . '|' . $blog . '|' . (string) $name ), 0, 48 );
}

/**
 * Acquire a named lock. Re-entrant within one process.
 *
 * @param string $name    Logical lock name.
 * @param int    $timeout Seconds to wait.
 * @return bool
 */
function usdtpay_acquire_lock( $name, $timeout = 3 ) {
	global $usdtpay_held_locks;
	if ( ! isset( $usdtpay_held_locks ) || ! is_array( $usdtpay_held_locks ) ) {
		$usdtpay_held_locks = array();
	}
	$held    = &$usdtpay_held_locks;
	$actual  = usdtpay_lock_name( $name );
	$timeout = max( 0, (int) $timeout );
	if ( isset( $held[ $actual ] ) ) {
		if ( ! empty( $held[ $actual ]['lost'] ) || ! usdtpay_lock_still_held( $name ) ) {
			// Poisoned: the outer holder lost the lock (session died /
			// TTL stolen); a nested acquire must not pretend otherwise.
			$held[ $actual ]['lost'] = true;
			return false;
		}
		$held[ $actual ]['count']++;
		return true;
	}
	global $wpdb;
	if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) && method_exists( $wpdb, 'prepare' ) ) {
		$suppress = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- advisory lock.
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $actual, $timeout ) );
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $suppress );
		}
		if ( '1' === (string) $result ) {
			$held[ $actual ] = array( 'type' => 'mysql', 'count' => 1, 'token' => '' );
			return true;
		}
		if ( '0' === (string) $result ) {
			return false; // Held by another process; never mix mechanisms.
		}
		// null/other: on a real MySQL connection this is an error, and
		// falling back to the option lock would break exclusion against
		// processes holding GET_LOCK. Fail closed there; the option
		// fallback is only for non-MySQL (SQLite drop-in) installs.
		// Positive SQLite evidence is required for the option fallback.
		// A dead MySQL session (dbh false/null) must NOT mix mechanisms
		// against processes holding GET_LOCK: configuration (DB_HOST /
		// dbhost / a non-SQLite db_version) decides, not connection
		// liveness.
		$dbh_class = isset( $wpdb->dbh ) && is_object( $wpdb->dbh ) ? get_class( $wpdb->dbh ) : '';
		$version   = method_exists( $wpdb, 'db_version' ) ? (string) $wpdb->db_version() : '';
		$is_sqlite = false !== stripos( $dbh_class, 'sqlite' )
			|| false !== stripos( $version, 'sqlite' )
			|| ( defined( 'DB_ENGINE' ) && 'sqlite' === strtolower( (string) DB_ENGINE ) );
		$is_mysql = ! $is_sqlite && ( ( isset( $wpdb->dbh ) && $wpdb->dbh instanceof mysqli )
			|| defined( 'DB_HOST' )
			|| ( isset( $wpdb->dbhost ) && '' !== (string) $wpdb->dbhost )
			|| ( '' !== $version && false === stripos( $version, 'sqlite' ) ) );
		if ( $is_mysql ) {
			return false;
		}
	}
	// Atomic option fallback: add_option's unique index rejects the loser;
	// stealing an expired lock is a compare-and-swap on the old value, so
	// two stealers cannot both win. Waits up to $timeout like GET_LOCK.
	$option   = 'usdtpay_lock_' . md5( $actual );
	$deadline = microtime( true ) + $timeout;
	do {
		$token = function_exists( 'wp_generate_password' ) ? wp_generate_password( 24, false ) : md5( uniqid( '', true ) );
		$value = $token . '|' . ( time() + 900 );
		if ( add_option( $option, $value, '', 'no' ) ) {
			$held[ $actual ] = array( 'type' => 'option', 'count' => 1, 'token' => $value );
			return true;
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $option, 'options' );
		}
		$existing = get_option( $option, '' );
		$parts    = is_string( $existing ) ? explode( '|', $existing ) : array();
		// A non-string stored value is malformed and stealable too;
		// otherwise one corrupt option locks the order forever.
		$malformed = ( '' !== $existing && false !== $existing && null !== $existing )
			&& ( ! is_string( $existing ) || ! isset( $parts[1] ) || ! ctype_digit( (string) $parts[1] ) );
		if ( ( $malformed || ( is_string( $existing ) && isset( $parts[1] ) && (int) $parts[1] < time() ) ) ) {
			$existing = is_string( $existing ) ? $existing : maybe_serialize( $existing );
			$stolen = false;
			if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'query' ) && isset( $wpdb->options ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- atomic lock steal (CAS).
				$rows   = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, $option, $existing ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- options table from $wpdb.
				$stolen = 1 === (int) $rows;
				if ( $stolen && function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $option, 'options' );
				}
			} else {
				delete_option( $option );
				$stolen = (bool) add_option( $option, $value, '', 'no' );
			}
			if ( $stolen ) {
				$held[ $actual ] = array( 'type' => 'option', 'count' => 1, 'token' => $value );
				return true;
			}
		}
		if ( microtime( true ) >= $deadline ) {
			return false;
		}
		usleep( 100000 );
	} while ( true );
}

/**
 * Whether this process still owns a lock it acquired (MySQL session may
 * have died/reconnected during slow RPC, silently dropping GET_LOCK).
 * True when the lock is not tracked here (caller did not acquire it).
 *
 * @param string $name Logical lock name.
 * @return bool
 */
function usdtpay_lock_still_held( $name ) {
	global $usdtpay_held_locks, $wpdb;
	$actual = usdtpay_lock_name( $name );
	if ( ! isset( $usdtpay_held_locks[ $actual ] ) ) {
		return true;
	}
	$lock = $usdtpay_held_locks[ $actual ];
	if ( ! empty( $lock['lost'] ) ) {
		return false;
	}
	if ( 'mysql' === $lock['type'] && isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) ) {
		$suppress = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- advisory lock ownership.
		$owner = $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $actual ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- advisory lock ownership.
		$mine = $wpdb->get_var( 'SELECT CONNECTION_ID()' );
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $suppress );
		}
		if ( null !== $owner && null !== $mine ) {
			return (string) $owner === (string) $mine;
		}
		return false; // Lock vanished with the session.
	}
	if ( 'option' === $lock['type'] ) {
		$option  = 'usdtpay_lock_' . md5( $actual );
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $option, 'options' );
		}
		$current = get_option( $option, '' );
		if ( $current !== $lock['token'] ) {
			return false;
		}
		// Heartbeat at checkpoints: extend a TTL that is running low,
		// CAS on our own value so a successor is never extended.
		$parts = explode( '|', (string) $current );
		if ( isset( $parts[1] ) && (int) $parts[1] < time() + 300 ) {
			$new_value = $parts[0] . '|' . ( time() + 900 );
			global $wpdb;
			if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'query' ) && isset( $wpdb->options ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- atomic lock heartbeat (CAS).
				$rows = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $new_value, $option, $current ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- options table from $wpdb.
				if ( 1 === (int) $rows ) {
					$usdtpay_held_locks[ $actual ]['token'] = $new_value;
					if ( function_exists( 'wp_cache_delete' ) ) {
						wp_cache_delete( $option, 'options' );
					}
				} else {
					// CAS did not apply (stolen under a stale cache, or
					// DB error): heartbeat must not lie about ownership.
					$usdtpay_held_locks[ $actual ]['lost'] = true;
					return false;
				}
			} else {
				$usdtpay_held_locks[ $actual ]['lost'] = true;
				return false;
			}
		}
		return true;
	}
	return true;
}

/**
 * Release a named lock acquired with usdtpay_acquire_lock().
 *
 * @param string $name Logical lock name.
 */
function usdtpay_release_lock( $name ) {
	global $usdtpay_held_locks;
	$actual = usdtpay_lock_name( $name );
	if ( ! isset( $usdtpay_held_locks[ $actual ] ) ) {
		return;
	}
	if ( --$usdtpay_held_locks[ $actual ]['count'] > 0 ) {
		return;
	}
	$lock = $usdtpay_held_locks[ $actual ];
	unset( $usdtpay_held_locks[ $actual ] );
	if ( 'mysql' === $lock['type'] ) {
		global $wpdb;
		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) ) {
			$suppress = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- advisory lock.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $actual ) );
			if ( method_exists( $wpdb, 'suppress_errors' ) ) {
				$wpdb->suppress_errors( $suppress );
			}
		}
	} elseif ( 'option' === $lock['type'] ) {
		$option = 'usdtpay_lock_' . md5( $actual );
		// Delete only our own value (CAS), never a successor's lock.
		global $wpdb;
		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'query' ) && isset( $wpdb->options ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- atomic lock release (CAS).
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $option, $lock['token'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- options table from $wpdb.
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $option, 'options' );
			}
		} elseif ( get_option( $option, '' ) === $lock['token'] ) {
			delete_option( $option );
		}
	}
}

/* -------------------------------------------------------------------------
 * Schema, migration, lifecycle (multisite aware)
 * ---------------------------------------------------------------------- */

/**
 * Anti-replay table name.
 *
 * @return string
 */
function usdtpay_table_name() {
	global $wpdb;
	return $wpdb->prefix . 'usdtpay_txids';
}

/**
 * Rate-limit table name.
 *
 * @return string
 */
function usdtpay_rate_table_name() {
	global $wpdb;
	return $wpdb->prefix . 'usdtpay_rate_limits';
}

/**
 * Unique-amount reservation table name.
 *
 * @return string
 */
function usdtpay_reservation_table_name() {
	global $wpdb;
	return $wpdb->prefix . 'usdtpay_amount_reservations';
}

/**
 * Canonical COLUMN_TYPE for schema comparisons. MariaDB reports the
 * integer display width ('bigint(20) unsigned', 'int(10) unsigned')
 * where MySQL 8 reports none ('bigint unsigned', 'int unsigned');
 * both describe the same type, so the width is stripped for integer
 * types only. String lengths are significant and kept ('varchar(16)'
 * stays 'varchar(16)'), and signedness is kept ('bigint(20)' becomes
 * 'bigint', never 'bigint unsigned').
 *
 * @param string $type Raw COLUMN_TYPE.
 * @return string
 */
function usdtpay_normalize_column_type( $type ) {
	$type = strtolower( trim( (string) $type ) );
	$type = preg_replace( '/\s+/', ' ', $type );
	$type = preg_replace( '/^(tinyint|smallint|mediumint|int|integer|bigint)\(\d+\)/', '$1', $type );
	if ( 0 === strpos( $type, 'integer' ) ) {
		$type = 'int' . substr( $type, 7 );
	}
	return $type;
}

/**
 * Live column type/collation from information_schema, or null.
 *
 * @param string $table  Table.
 * @param string $column Column.
 * @return object|null
 */
function usdtpay_schema_column( $table, $column ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema verification.
	return $wpdb->get_row(
		$wpdb->prepare(
			'SELECT COLUMN_TYPE AS type, COLLATION_NAME AS collation, EXTRA AS extra, COLUMN_KEY AS column_key, IS_NULLABLE AS is_nullable FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s',
			$table,
			$column
		)
	);
}

/**
 * Whether a unique index over exactly these columns exists.
 *
 * @param string $table   Table.
 * @param array  $columns Column names in order.
 * @return bool
 */
function usdtpay_schema_unique_index( $table, $columns ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema verification.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT INDEX_NAME AS name, COLUMN_NAME AS col, SUB_PART AS sub_part FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND NON_UNIQUE = 0 ORDER BY INDEX_NAME, SEQ_IN_INDEX',
			$table
		)
	);
	$by_index = array();
	foreach ( (array) $rows as $row ) {
		// A prefix index (txid(80)) is NOT full uniqueness: it silently
		// re-truncates Solana signatures. Any SUB_PART disqualifies it.
		if ( isset( $row->sub_part ) && null !== $row->sub_part ) {
			$by_index[ $row->name ][] = $row->col . '(' . (int) $row->sub_part . ')';
			continue;
		}
		$by_index[ $row->name ][] = $row->col;
	}
	foreach ( $by_index as $cols ) {
		if ( $cols === array_values( $columns ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Verify every schema postcondition; returns list of problems (empty=ok).
 *
 * @return array<int,string>
 */
function usdtpay_schema_problems() {
	$problems = array();
	$checks   = array(
		array( usdtpay_table_name(), 'network', 'varchar(16)', 'utf8mb4_bin' ),
		array( usdtpay_table_name(), 'txid', 'varchar(128)', 'utf8mb4_bin' ),
		array( usdtpay_rate_table_name(), 'bucket_key', 'char(64)', 'utf8mb4_bin' ),
		array( usdtpay_reservation_table_name(), 'network', 'varchar(16)', 'utf8mb4_bin' ),
		array( usdtpay_reservation_table_name(), 'address_hash', 'char(64)', 'utf8mb4_bin' ),
		array( usdtpay_reservation_table_name(), 'amount_key', 'varchar(64)', 'utf8mb4_bin' ),
	);
	foreach ( $checks as $check ) {
		$column = usdtpay_schema_column( $check[0], $check[1] );
		if ( ! $column ) {
			$problems[] = 'missing column ' . $check[0] . '.' . $check[1];
		} elseif ( usdtpay_normalize_column_type( $column->type ) !== $check[2] || (string) $column->collation !== $check[3]
			|| ( isset( $column->is_nullable ) && 'NO' !== strtoupper( (string) $column->is_nullable ) ) ) {
			$problems[] = 'wrong column ' . $check[0] . '.' . $check[1] . ' ' . $column->type . '/' . $column->collation;
		}
	}
	if ( ! usdtpay_schema_unique_index( usdtpay_table_name(), array( 'network', 'txid' ) ) ) {
		$problems[] = 'missing unique index (network,txid)';
	}
	if ( ! usdtpay_schema_unique_index( usdtpay_reservation_table_name(), array( 'network', 'address_hash', 'amount_key' ) ) ) {
		$problems[] = 'missing unique index (network,address_hash,amount_key)';
	}
	// Without the rate PK, ON DUPLICATE KEY UPDATE inserts a new row
	// every time and the counter never rises: rate limiting silently off.
	if ( ! usdtpay_schema_unique_index( usdtpay_rate_table_name(), array( 'bucket_key', 'window_start' ) ) ) {
		$problems[] = 'missing primary key (bucket_key,window_start) on rate limits';
	}
	// id must be PK + AUTO_INCREMENT and the numeric/datetime columns
	// must have their real types: without AUTO_INCREMENT the second
	// claim/reservation in the whole store silently fails while the
	// migration seals as healthy.
	foreach ( array( usdtpay_table_name(), usdtpay_reservation_table_name() ) as $id_table ) {
		$id_col = usdtpay_schema_column( $id_table, 'id' );
		if ( ! $id_col ) {
			$problems[] = 'missing column ' . $id_table . '.id';
		} elseif ( 'bigint unsigned' !== usdtpay_normalize_column_type( $id_col->type )
			|| 'PRI' !== (string) ( $id_col->column_key ?? '' )
			|| false === stripos( (string) ( $id_col->extra ?? '' ), 'auto_increment' ) ) {
			$problems[] = 'id is not BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT on ' . $id_table;
		}
	}
	foreach ( array(
		array( usdtpay_reservation_table_name(), 'expires_at', 'bigint unsigned' ),
		array( usdtpay_reservation_table_name(), 'order_id', 'bigint unsigned' ),
		array( usdtpay_reservation_table_name(), 'created_at', 'datetime' ),
		array( usdtpay_table_name(), 'order_id', 'bigint unsigned' ),
		array( usdtpay_table_name(), 'created_at', 'datetime' ),
		array( usdtpay_rate_table_name(), 'window_start', 'bigint unsigned' ),
		array( usdtpay_rate_table_name(), 'hits', 'int unsigned' ),
	) as $required ) {
		$column = usdtpay_schema_column( $required[0], $required[1] );
		if ( ! $column ) {
			$problems[] = 'missing column ' . $required[0] . '.' . $required[1];
		} elseif ( usdtpay_normalize_column_type( $column->type ) !== $required[2]
			|| ( isset( $column->is_nullable ) && 'NO' !== strtoupper( (string) $column->is_nullable ) ) ) {
			$problems[] = 'wrong column ' . $required[0] . '.' . $required[1] . ' ' . $column->type;
		}
	}
	// Exact PKs and no stricter extra uniques: UNIQUE(network) or a
	// composite PRIMARY KEY (id,network) silently breaks claims while
	// every required index exists. Extra uniques are REPORTED for
	// manual removal, never dropped automatically.
	$required_uniques = array(
		usdtpay_table_name() => array( array( 'network', 'txid' ) ),
		usdtpay_reservation_table_name() => array( array( 'network', 'address_hash', 'amount_key' ) ),
		usdtpay_rate_table_name() => array( array( 'bucket_key', 'window_start' ) ),
	);
	foreach ( $required_uniques as $tbl => $specs ) {
		$indexes = usdtpay_schema_unique_indexes( $tbl );
		if ( isset( $indexes['PRIMARY'] ) ) {
			$expected_pk = usdtpay_rate_table_name() === $tbl ? array( 'bucket_key', 'window_start' ) : array( 'id' );
			if ( $indexes['PRIMARY'] !== $expected_pk ) {
				$problems[] = 'wrong primary key (' . implode( ',', $indexes['PRIMARY'] ) . ') on ' . $tbl;
			}
		} elseif ( usdtpay_rate_table_name() === $tbl && array() !== $indexes ) {
			$problems[] = 'missing primary key (bucket_key,window_start) on rate limits';
		}
		foreach ( $indexes as $index_name => $index_cols ) {
			if ( 'PRIMARY' === $index_name ) {
				continue;
			}
			$bare = array_map( static function ( $col ) {
				return preg_replace( '/\(\d+\)$/', '', $col );
			}, $index_cols );
			foreach ( $specs as $spec ) {
				if ( $bare !== $spec && array() === array_diff( $bare, $spec ) && count( $bare ) < count( $spec ) ) {
					$problems[] = 'extra stricter unique index ' . $index_name . ' (' . implode( ',', $bare ) . ') on ' . $tbl . '; remove it manually';
				}
			}
		}
	}
	return array_values( array_unique( $problems ) );
}

/**
 * Unique indexes on a table as name => column list (prefix marked).
 *
 * @param string $table Table.
 * @return array<string,array<int,string>>
 */
function usdtpay_schema_unique_indexes( $table ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema repair.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT INDEX_NAME AS name, COLUMN_NAME AS col, SUB_PART AS sub_part FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND NON_UNIQUE = 0 ORDER BY INDEX_NAME, SEQ_IN_INDEX',
			$table
		)
	);
	$by_index = array();
	foreach ( (array) $rows as $row ) {
		$by_index[ $row->name ][] = isset( $row->sub_part ) && null !== $row->sub_part
			? $row->col . '(' . (int) $row->sub_part . ')' : $row->col;
	}
	return $by_index;
}

/**
 * Whether duplicate full-key rows would block a UNIQUE/PK repair.
 *
 * @param string $table   Table.
 * @param array  $columns Key columns (fixed identifiers).
 * @return bool
 */
function usdtpay_schema_has_duplicates( $table, $columns ) {
	global $wpdb;
	$cols = implode( ', ', $columns );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/columns are fixed plugin identifiers.
	$found = $wpdb->get_var( "SELECT 1 FROM {$table} GROUP BY {$cols} HAVING COUNT(*) > 1 LIMIT 1" );
	return null !== $found && false !== $found;
}

/**
 * Repair a damaged schema explicitly: dbDelta does not fix prefix
 * unique indexes, ci collations, a missing rate PK with duplicates, or
 * a non-AUTO_INCREMENT id. Every ALTER is guarded by a collision
 * pre-check; when rows themselves collide the repair stops and the
 * problem is reported for manual fixing instead of dropping an index
 * and leaving the table unprotected. Returns problem strings.
 *
 * @return array<int,string>
 */
function usdtpay_repair_schema() {
	global $wpdb;
	$problems = array();
	$table    = usdtpay_table_name();
	$rate     = usdtpay_rate_table_name();
	$reserve  = usdtpay_reservation_table_name();
	$alter    = static function ( $sql ) use ( $wpdb ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- fixed DDL built only from plugin table/column identifiers ($wpdb->prefix + literals, no user input); identifiers cannot be bound by prepare().
		return false !== $wpdb->query( $sql );
	};

	// 1) Column types/collations (one ALTER per table).
	$column_defs = array(
		$table   => array(
			'network'    => 'VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL',
			'txid'       => 'VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL',
			'order_id'   => 'BIGINT UNSIGNED NOT NULL',
			'created_at' => 'DATETIME NOT NULL',
		),
		$rate    => array(
			'bucket_key'   => 'CHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL',
			'window_start' => 'BIGINT UNSIGNED NOT NULL',
			'hits'         => 'INT UNSIGNED NOT NULL DEFAULT 0',
		),
		$reserve => array(
			'network'      => 'VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL',
			'address_hash' => 'CHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL',
			'amount_key'   => 'VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL',
			'order_id'     => 'BIGINT UNSIGNED NOT NULL',
			'expires_at'   => 'BIGINT UNSIGNED NOT NULL',
			'created_at'   => 'DATETIME NOT NULL',
		),
	);
	$expected_types = array(
		'network' => array( 'varchar(16)', 'utf8mb4_bin' ), 'txid' => array( 'varchar(128)', 'utf8mb4_bin' ),
		'bucket_key' => array( 'char(64)', 'utf8mb4_bin' ), 'address_hash' => array( 'char(64)', 'utf8mb4_bin' ),
		'amount_key' => array( 'varchar(64)', 'utf8mb4_bin' ), 'order_id' => array( 'bigint unsigned', null ),
		'expires_at' => array( 'bigint unsigned', null ), 'window_start' => array( 'bigint unsigned', null ),
		'hits' => array( 'int unsigned', null ), 'created_at' => array( 'datetime', null ),
	);
	// Sanitize NULLs before NOT NULL MODIFY: rate hits NULL -> 0,
	// invalid key rows removed; ledger NULL keys get a unique
	// id-derived placeholder so they cannot fuse into '' collisions.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed plugin tables.
	$wpdb->query( "UPDATE {$rate} SET hits = 0 WHERE hits IS NULL" );
	$wpdb->query( "DELETE FROM {$rate} WHERE bucket_key IS NULL OR window_start IS NULL" );
	$wpdb->query( "DELETE FROM {$reserve} WHERE network IS NULL OR address_hash IS NULL OR amount_key IS NULL" );
	$wpdb->query( "UPDATE {$table} SET network = CONCAT('null-', id) WHERE network IS NULL" );
	$wpdb->query( "UPDATE {$table} SET txid = CONCAT('null-', id) WHERE txid IS NULL" );
	// phpcs:enable
	foreach ( $column_defs as $tbl => $defs ) {
		$clauses = array();
		foreach ( $defs as $column => $definition ) {
			$live = usdtpay_schema_column( $tbl, $column );
			if ( ! $live ) {
				$clauses[] = 'ADD COLUMN ' . $column . ' ' . $definition;
			} elseif ( usdtpay_normalize_column_type( $live->type ) !== $expected_types[ $column ][0]
				|| ( null !== $expected_types[ $column ][1] && (string) $live->collation !== $expected_types[ $column ][1] )
				|| ( isset( $live->is_nullable ) && 'NO' !== strtoupper( (string) $live->is_nullable ) ) ) {
				// Narrowing a key column with duplicates present would
				// truncate/fuse rows: report instead of MODIFY.
				$live_len = preg_match( '/\((\d+)\)/', (string) $live->type, $m ) ? (int) $m[1] : 0;
				$want_len = preg_match( '/\((\d+)\)/', $expected_types[ $column ][0], $m2 ) ? (int) $m2[1] : 0;
				if ( $live_len > $want_len && $want_len > 0
					&& in_array( $column, array( 'network', 'txid', 'bucket_key', 'address_hash', 'amount_key' ), true )
					&& usdtpay_schema_has_duplicates( $tbl, array( $column ) ) ) {
					$problems[] = 'duplicate rows block narrowing ' . $tbl . '.' . $column . '; resolve them manually';
					continue;
				}
				$clauses[] = 'MODIFY ' . $column . ' ' . $definition;
			}
		}
		if ( array() !== $clauses && ! $alter( "ALTER TABLE {$tbl} " . implode( ', ', $clauses ) ) ) {
			$problems[] = 'ALTER TABLE failed repairing columns on ' . $tbl . ': ' . (string) $wpdb->last_error;
		}
	}

	// 2) Rate duplicates: aggregate SUM(hits) into a rebuilt table and
	// swap by rename, so no crash window loses the counters.
	if ( ! usdtpay_schema_unique_index( $rate, array( 'bucket_key', 'window_start' ) )
		&& usdtpay_schema_has_duplicates( $rate, array( 'bucket_key', 'window_start' ) ) ) {
		$suffix = '_' . getmypid() . '_' . substr( md5( uniqid( '', true ) ), 0, 8 );
		$new = $rate . '_repair' . $suffix;
		$old = $rate . '_old' . $suffix;
		$built = $alter( "CREATE TABLE {$new} (bucket_key CHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, window_start BIGINT UNSIGNED NOT NULL, hits INT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY (bucket_key, window_start), KEY window_start (window_start))" )
			&& $alter( "INSERT INTO {$new} (bucket_key, window_start, hits) SELECT bucket_key, window_start, SUM(hits) FROM {$rate} GROUP BY bucket_key, window_start" );
		if ( $built && $alter( "RENAME TABLE {$rate} TO {$old}, {$new} TO {$rate}" ) ) {
			$alter( "DROP TABLE IF EXISTS {$old}" );
		} else {
			$alter( "DROP TABLE IF EXISTS {$new}" );
			$problems[] = 'rate-limit duplicate repair failed: ' . (string) $wpdb->last_error;
		}
	}

	// 3) Unique indexes / PKs, single-ALTER drop+add, collision first.
	$unique_specs = array(
		array( $table, array( 'network', 'txid' ), 'network_txid' ),
		array( $reserve, array( 'network', 'address_hash', 'amount_key' ), 'network_address_amount' ),
		array( $rate, array( 'bucket_key', 'window_start' ), 'PRIMARY' ),
	);
	foreach ( $unique_specs as $spec ) {
		list( $tbl, $columns, $key_name ) = $spec;
		if ( usdtpay_schema_unique_index( $tbl, $columns ) ) {
			continue;
		}
		if ( usdtpay_schema_has_duplicates( $tbl, $columns ) ) {
			$problems[] = 'duplicate rows block unique index (' . implode( ',', $columns ) . ') on ' . $tbl . '; resolve them manually';
			continue;
		}
		$clauses = array();
		foreach ( usdtpay_schema_unique_indexes( $tbl ) as $index_name => $index_cols ) {
			$bare = array_map(
				static function ( $col ) {
					return preg_replace( '/\(\d+\)$/', '', $col );
				},
				$index_cols
			);
			if ( $bare === $columns || 'PRIMARY' === $key_name && 'PRIMARY' === $index_name ) {
				$clauses[] = 'PRIMARY' === $index_name ? 'DROP PRIMARY KEY' : 'DROP INDEX `' . $index_name . '`';
			}
		}
		if ( 'PRIMARY' !== $key_name ) {
			// A non-unique index squatting on the plugin key name over
			// other columns blocks ADD UNIQUE KEY: drop it by name.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema repair.
			$all_rows = $wpdb->get_results( $wpdb->prepare(
				'SELECT INDEX_NAME AS name, NON_UNIQUE AS non_unique FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND INDEX_NAME = %s',
				$tbl, $key_name
			) );
			foreach ( (array) $all_rows as $index_row ) {
				if ( isset( $index_row->non_unique ) && 1 === (int) $index_row->non_unique ) {
					$clauses[] = 'DROP INDEX `' . $key_name . '`';
					break;
				}
			}
		}
		$clauses[] = 'PRIMARY' === $key_name
			? 'ADD PRIMARY KEY (' . implode( ', ', $columns ) . ')'
			: 'ADD UNIQUE KEY ' . $key_name . ' (' . implode( ', ', $columns ) . ')';
		if ( ! $alter( "ALTER TABLE {$tbl} " . implode( ', ', $clauses ) ) ) {
			$problems[] = 'ALTER TABLE failed repairing unique index on ' . $tbl . ': ' . (string) $wpdb->last_error;
		}
	}

	// 4) id PK + AUTO_INCREMENT on ledger/reservations.
	foreach ( array( $table, $reserve ) as $tbl ) {
		$id_col = usdtpay_schema_column( $tbl, 'id' );
		if ( ! $id_col ) {
			if ( ! $alter( "ALTER TABLE {$tbl} ADD COLUMN id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, ADD PRIMARY KEY (id)" ) ) {
				$problems[] = 'ALTER TABLE failed adding id on ' . $tbl . ': ' . (string) $wpdb->last_error;
			}
			continue;
		}
		$is_pk  = 'PRI' === (string) ( $id_col->column_key ?? '' );
		$is_ai  = false !== stripos( (string) ( $id_col->extra ?? '' ), 'auto_increment' );
		$is_big = 'bigint unsigned' === usdtpay_normalize_column_type( $id_col->type );
		$pk_indexes = usdtpay_schema_unique_indexes( $tbl );
		$pk_exact = ! isset( $pk_indexes['PRIMARY'] ) || array( 'id' ) === $pk_indexes['PRIMARY'];
		if ( $is_pk && $is_ai && $is_big && $pk_exact ) {
			continue;
		}
		// Reassign zero/duplicate ids above the current maximum first;
		// ADD PRIMARY KEY / AUTO_INCREMENT would otherwise fail.
		if ( usdtpay_schema_has_duplicates( $tbl, array( 'id' ) )
			|| null !== $wpdb->get_var( "SELECT 1 FROM {$tbl} WHERE id = 0 LIMIT 1" ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table identifier.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table identifier.
			$wpdb->query( "SET @usdtpay_next_id := (SELECT COALESCE(MAX(id), 0) FROM {$tbl})" );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table identifier.
			$wpdb->query( "UPDATE {$tbl} SET id = (@usdtpay_next_id := @usdtpay_next_id + 1) WHERE id = 0" );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table identifier.
			$wpdb->query( "UPDATE {$tbl} t JOIN (SELECT id, MIN(id) AS keep_id FROM {$tbl} GROUP BY id HAVING COUNT(*) > 1) d ON t.id = d.id SET t.id = (@usdtpay_next_id := @usdtpay_next_id + 1)" );
		}
		$clauses = array();
		$indexes = usdtpay_schema_unique_indexes( $tbl );
		if ( isset( $indexes['PRIMARY'] ) && array( 'id' ) !== $indexes['PRIMARY'] ) {
			$clauses[] = 'DROP PRIMARY KEY';
			$is_pk     = false;
		}
		$clauses[] = 'MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT';
		if ( ! $is_pk ) {
			$clauses[] = 'ADD PRIMARY KEY (id)';
		}
		if ( ! $alter( "ALTER TABLE {$tbl} " . implode( ', ', $clauses ) ) ) {
			$problems[] = 'ALTER TABLE failed repairing id on ' . $tbl . ': ' . (string) $wpdb->last_error;
		}
	}
	return $problems;
}

/**
 * Repair truncated v1 Solana claims from order meta: a VARCHAR(80) row
 * whose full signature (86-88 chars) lives in the owner order's meta is
 * updated in place, so the historical payment cannot replay. Bounded;
 * returns unresolved count.
 *
 * @return int
 */
function usdtpay_backfill_truncated_solana_claims( $deadline = 0 ) {
	global $wpdb;
	if ( time() < (int) get_option( 'usdtpay_solana_backfill_next_retry', 0 ) ) {
		return (int) get_option( 'usdtpay_solana_backfill_unresolved', 0 );
	}
	if ( ! usdtpay_acquire_lock( 'usdtpay_schema', 0 ) ) {
		update_option( 'usdtpay_solana_backfill_pending', 1, false );
		return (int) get_option( 'usdtpay_solana_backfill_unresolved', 0 );
	}
	try {
		return usdtpay_backfill_truncated_solana_claims_locked( $deadline );
	} finally {
		usdtpay_release_lock( 'usdtpay_schema' );
	}
}

function usdtpay_backfill_truncated_solana_claims_locked( $deadline = 0 ) {
	global $wpdb;
	$table = usdtpay_table_name();
	$unresolved = (int) get_option( 'usdtpay_solana_backfill_unresolved', 0 );
	$cursor = (int) get_option( 'usdtpay_solana_backfill_cursor', 0 );
	$deadline = $deadline > 0 ? (float) $deadline : microtime( true ) + 10;
	$exhausted = false;
	// Paginate by id cursor until exhausted: a single LIMIT 500 sealed
	// the migration with rows beyond 500 (or unresolvable today) never
	// retried. The cursor advances past unresolved rows within a pass;
	// the pending flag below makes init retry them later.
	for ( $batch = 0; $batch < 200 && microtime( true ) < $deadline; $batch++ ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- migration backfill.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, txid, order_id FROM {$table} WHERE network = 'solana' AND CHAR_LENGTH(txid) = 80 AND id > %d ORDER BY id ASC LIMIT 500", $cursor ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		if ( ! is_array( $rows ) || array() === $rows ) {
			$exhausted = true;
			break;
		}
		foreach ( $rows as $row ) {
			if ( microtime( true ) >= $deadline ) {
				break 2;
			}
			$cursor = max( $cursor, (int) $row->id );
			$full = '';
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $row->order_id ) : false;
			if ( $order ) {
				$candidates = array(
					(string) $order->get_meta( '_usdtpay_txid' ),
					(string) $order->get_meta( '_usdtpay_detected_txid' ),
					(string) $order->get_meta( '_usdtpay_last_submitted_txid' ),
				);
				foreach ( usdtpay_partial_payments( $order ) as $entry ) {
					if ( 'solana' === $entry['network'] ) {
						$candidates[] = (string) $entry['txid'];
					}
				}
				foreach ( usdtpay_meta_list( $order, '_usdtpay_txids_seen' ) as $entry ) {
					if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'] ) && 'solana' === $entry['network'] ) {
						$candidates[] = (string) $entry['txid'];
					}
				}
				// Refund/second/detected/completion/follow signatures are
				// candidates too: a truncated refund claim left unrepaired
				// keeps the full signature replayable as a payment.
				$candidates[] = (string) $order->get_meta( '_usdtpay_refund_txid' );
				$candidates[] = (string) $order->get_meta( '_usdtpay_completion_txid' );
				$candidates[] = (string) $order->get_meta( '_usdtpay_follow_txid' );
				foreach ( array( '_usdtpay_refund_records', '_usdtpay_second_payments', '_usdtpay_detected_all', '_usdtpay_follow_payments' ) as $list_key ) {
					foreach ( usdtpay_meta_list( $order, $list_key ) as $entry ) {
						if ( is_array( $entry ) && isset( $entry['txid'] )
							&& ( ! isset( $entry['network'] ) || 'solana' === $entry['network'] ) ) {
							$candidates[] = (string) $entry['txid'];
						}
					}
				}
				foreach ( $candidates as $candidate ) {
					$normalized = USDTPay_Validator::normalize_txid( $candidate, 'solana' );
					if ( '' !== $normalized && strlen( $normalized ) > 80 && 0 === strpos( $normalized, (string) $row->txid ) ) {
						$full = $normalized;
						break;
					}
				}
			}
			if ( '' === $full ) {
				$unresolved++;
				continue;
			}
			$owner = usdtpay_claim_owner( 'solana', $full );
			if ( $owner === (int) $row->order_id ) {
				// Full claim already exists for this order: drop the truncated twin.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- migration backfill.
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id = %d AND txid = %s", (int) $row->id, (string) $row->txid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
				continue;
			}
			if ( 0 !== $owner ) {
				$unresolved++; // Full signature claimed by another order: manual review.
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- migration backfill.
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET txid = %s WHERE id = %d AND txid = %s", $full, (int) $row->id, (string) $row->txid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
			if ( 1 !== (int) $updated ) {
				$unresolved++;
			}
		}
		if ( count( $rows ) < 500 ) {
			$exhausted = true;
			break;
		}
	}
	if ( ! $exhausted ) {
		// Slice ended (time/batch cap) with rows possibly remaining:
		// persist cursor + pending flag; NEVER clear the warning as if
		// the 100k ceiling had proved completion.
		update_option( 'usdtpay_solana_backfill_cursor', $cursor, false );
		update_option( 'usdtpay_solana_backfill_unresolved', $unresolved, false );
		update_option( 'usdtpay_solana_backfill_pending', 1, false );
		if ( $unresolved > 0 ) {
			update_option( 'usdtpay_migration_warning', $unresolved, false );
		}
		return $unresolved;
	}
	delete_option( 'usdtpay_solana_backfill_cursor' );
	delete_option( 'usdtpay_solana_backfill_unresolved' );
	if ( $unresolved > 0 ) {
		// Exponential backoff: unresolved rows are not rescanned on
		// every init/cron forever.
		$cycles = (int) get_option( 'usdtpay_solana_backfill_cycles', 0 ) + 1;
		update_option( 'usdtpay_solana_backfill_cycles', $cycles, false );
		update_option( 'usdtpay_solana_backfill_next_retry', time() + min( 7 * DAY_IN_SECONDS, HOUR_IN_SECONDS * ( 2 ** min( $cycles, 7 ) ) ), false );
		update_option( 'usdtpay_migration_warning', $unresolved, false );
		update_option( 'usdtpay_solana_backfill_pending', 1, false );
	} else {
		delete_option( 'usdtpay_solana_backfill_cycles' );
		delete_option( 'usdtpay_solana_backfill_next_retry' );
		delete_option( 'usdtpay_migration_warning' );
		delete_option( 'usdtpay_solana_backfill_pending' );
	}
	return $unresolved;
}

/**
 * Create/migrate tables for the current site. The schema version is
 * sealed ONLY after postconditions verify (columns, collations, unique
 * indexes, reservation table); on failure the version stays behind so
 * the init self-heal retries, and an admin notice is raised.
 *
 * txid is VARCHAR(128) with a BINARY collation: Solana signatures are
 * 86-88 case-sensitive base58 chars; VARCHAR(80) truncated them and a
 * case-insensitive collation fused distinct signatures.
 *
 * @return bool True when the schema verified and was sealed.
 */
function usdtpay_install_schema() {
	if ( ! usdtpay_acquire_lock( 'usdtpay_schema', 0 ) ) {
		return false; // Another process is repairing; fail closed.
	}
	try {
		return usdtpay_install_schema_locked();
	} finally {
		usdtpay_release_lock( 'usdtpay_schema' );
	}
}

/**
 * Bounded periodic schema re-verification (daily, from cron): a
 * confirmed problem reopens schema_error so self-heal/notice act;
 * a transient information_schema failure never fail-closes.
 */
function usdtpay_maybe_reverify_schema() {
	if ( time() < (int) get_option( 'usdtpay_schema_last_check', 0 ) + DAY_IN_SECONDS ) {
		return;
	}
	update_option( 'usdtpay_schema_last_check', time(), false );
	$problems = usdtpay_schema_problems();
	// Only confirmed structural problems reopen the error; missing
	// column readings during a transient outage are retried tomorrow.
	$confirmed = array_filter( $problems, static function ( $problem ) {
		return false === strpos( $problem, 'missing column' );
	} );
	if ( array() !== $confirmed && '' === (string) get_option( 'usdtpay_schema_error', '' ) ) {
		update_option( 'usdtpay_schema_error', implode( '; ', $confirmed ), false );
	}
}

function usdtpay_install_schema_locked() {
	global $wpdb;
	if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! defined( 'ABSPATH' ) ) {
		return false;
	}
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table   = usdtpay_table_name();
	$rate    = usdtpay_rate_table_name();
	$reserve = usdtpay_reservation_table_name();
	$charset = $wpdb->get_charset_collate();
	dbDelta(
		"CREATE TABLE {$table} (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		network VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
		txid VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
		order_id BIGINT UNSIGNED NOT NULL,
		created_at DATETIME NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY network_txid (network, txid),
		KEY order_id (order_id)
	) {$charset};"
	);
	dbDelta(
		"CREATE TABLE {$rate} (
		bucket_key CHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
		window_start BIGINT UNSIGNED NOT NULL,
		hits INT UNSIGNED NOT NULL DEFAULT 0,
		PRIMARY KEY  (bucket_key, window_start),
		KEY window_start (window_start)
	) {$charset};"
	);
	dbDelta(
		"CREATE TABLE {$reserve} (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		network VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
		address_hash CHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
		amount_key VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
		order_id BIGINT UNSIGNED NOT NULL,
		expires_at BIGINT UNSIGNED NOT NULL,
		created_at DATETIME NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY network_address_amount (network, address_hash, amount_key),
		KEY order_id (order_id),
		KEY expires_at (expires_at)
	) {$charset};"
	);

	// dbDelta does not reliably repair prefix indexes, ci collations,
	// duplicate rate rows or a non-AUTO_INCREMENT id: repair explicitly
	// (collision-guarded), then verify postconditions.
	$repair_problems = usdtpay_repair_schema();
	$problems = array_values( array_unique( array_merge( $repair_problems, usdtpay_schema_problems() ) ) );
	// Backfills run in bounded slices even when an unrelated schema
	// problem remains, and keep their pending flags until exhausted:
	// install/checkout must never time out paging 5,000+ orders or
	// 100,000 claims, and a truncated slice is never sealed as done.
	$slice_deadline = microtime( true ) + 5;
	usdtpay_backfill_truncated_solana_claims( $slice_deadline );
	usdtpay_backfill_reservations( microtime( true ) + 5 );
	if ( array() !== $problems ) {
		update_option( 'usdtpay_schema_error', implode( '; ', $problems ), false );
		return false; // Not sealed: init/cron self-heal retries.
	}
	delete_option( 'usdtpay_schema_error' );
	update_option( 'usdtpay_db_version', USDTPAY_DB_VERSION, false );
	return true;
}

/**
 * Normalize a decimal amount string for reservation keys ('10.0100' and
 * '10.01' are the same amount). '' when not a positive decimal.
 *
 * @param mixed $amount Amount.
 * @return string
 */
function usdtpay_normalize_amount_key( $amount ) {
	$amount = trim( usdtpay_scalar_string( $amount ) );
	if ( ! preg_match( '/^\d+(?:\.\d+)?$/', $amount ) ) {
		return '';
	}
	if ( false !== strpos( $amount, '.' ) ) {
		$amount = rtrim( rtrim( $amount, '0' ), '.' );
	}
	$amount = ltrim( $amount, '0' );
	if ( '' === $amount || '.' === $amount[0] ) {
		$amount = '0' . $amount;
	}
	return '0' === $amount ? '' : $amount;
}

/**
 * Atomically reserve a unique expected amount for one order on one
 * network+address until $expires. The gateway iterates suffixes and
 * calls this for each candidate: true means this order now owns that
 * exact amount (idempotent for the same order), false means another
 * live order holds it (or the input/DB failed: fail closed, try the
 * next suffix). Expired reservations are reusable via compare-and-swap.
 *
 * @param string $network  Network id.
 * @param string $address  Wallet address.
 * @param string $amount   Exact decimal amount candidate.
 * @param int    $order_id Order id.
 * @param int    $expires  Unix timestamp when the reservation lapses.
 * @return bool
 */
function usdtpay_reserve_unique_amount( $network, $address, $amount, $order_id, $expires ) {
	global $wpdb, $usdtpay_reservation_write_error;
	$usdtpay_reservation_write_error = false;
	$network  = usdtpay_scalar_string( $network );
	$address  = trim( usdtpay_scalar_string( $address ) );
	$amount   = usdtpay_normalize_amount_key( $amount );
	$order_id = (int) $order_id;
	$expires  = is_numeric( $expires ) ? (int) $expires : (int) strtotime( usdtpay_scalar_string( $expires ) );
	if ( null === USDTPay_Networks::get( $network ) || ! USDTPay_Networks::is_valid_address( $network, $address )
		|| '' === $amount || $order_id <= 0 || $expires <= time()
		|| ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
		return false;
	}
	$table        = usdtpay_reservation_table_name();
	$address_hash = hash( 'sha256', usdtpay_canonical_address( $network, $address ) );
	$now          = time();
	// Legacy-encoding rows first: inserting the canonical hash
	// beside a live legacy row (TON raw/UQ, TRON hex) would sell
	// the same unique amount twice. A live legacy row held by
	// another order blocks; our own legacy row is migrated to
	// the canonical hash (ownership and expiry preserved); an
	// expired legacy row is stolen+migrated atomically.
	$existing = usdtpay_reservation_row( $network, $address, $amount, $order_id );
	if ( usdtpay_reservation_lookup_failed() ) {
		return false; // SELECT failed: absence is unproven, fail closed.
	}
	if ( $existing && isset( $existing->address_hash ) && $existing->address_hash !== $address_hash ) {
		if ( (int) $existing->expires_at >= $now && (int) $existing->order_id !== $order_id ) {
			return false; // Live legacy holder: caller tries next suffix.
		}
		$target_expiry = (int) $existing->order_id === $order_id
			? max( $expires, (int) $existing->expires_at ) : $expires;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reservation table, prepared query.
		$migrated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET address_hash = %s, order_id = %d, expires_at = %d WHERE id = %d AND address_hash = %s AND order_id = %d AND expires_at = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
				$address_hash,
				$order_id,
				$target_expiry,
				(int) $existing->id,
				$existing->address_hash,
				(int) $existing->order_id,
				(int) $existing->expires_at
			)
		);
		if ( 1 === (int) $migrated ) {
			return true;
		}
		// Migration lost a race or collided with a canonical row:
		// re-check restrictively before falling through to insert.
		$recheck = usdtpay_reservation_row( $network, $address, $amount, $order_id );
		if ( usdtpay_reservation_lookup_failed() ) {
			return false;
		}
		if ( $recheck && (int) $recheck->expires_at >= $now && (int) $recheck->order_id !== $order_id ) {
			return false;
		}
		if ( $recheck && (int) $recheck->order_id === $order_id
			&& isset( $recheck->address_hash ) && $recheck->address_hash === $address_hash
			&& (int) $recheck->expires_at >= $expires ) {
			return true;
		}
	}
	for ( $attempt = 0; $attempt < 2; $attempt++ ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reservation table, prepared query.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (network, address_hash, amount_key, order_id, expires_at, created_at) VALUES (%s, %s, %s, %d, %d, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
				$network,
				$address_hash,
				$amount,
				$order_id,
				$expires,
				current_time( 'mysql', true )
			)
		);
		if ( 1 === (int) $inserted ) {
			return true;
		}
		if ( false === $inserted ) {
			// No DDL in the client path; write error is tri-state
			// distinct from a proven live holder (R5-04-02).
			$usdtpay_reservation_write_error = true;
			if ( '' === (string) get_option( 'usdtpay_schema_error', '' ) ) {
				update_option( 'usdtpay_schema_error', 'reservation table unavailable', false );
			}
			return false;
		}
		// Duplicate: inspect the holder.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reservation table, prepared query.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, order_id, expires_at FROM {$table} WHERE network = %s AND address_hash = %s AND amount_key = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
				$network,
				$address_hash,
				$amount
			)
		);
		if ( ! $row ) {
			if ( ! empty( $wpdb->last_error ) ) {
				return false; // SELECT error is not absence.
			}
			continue; // Vanished between insert and select: retry the insert.
		}
		if ( (int) $row->order_id === $order_id ) {
			// Same order: idempotent; extend expiry if asked for longer.
			// CAS with affected-rows check: if another order stole the
			// expired row between SELECT and UPDATE, we no longer own it.
			if ( (int) $row->expires_at < $expires ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reservation table, prepared query.
				$extended = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET expires_at = %d WHERE id = %d AND order_id = %d AND expires_at = %d", $expires, (int) $row->id, $order_id, (int) $row->expires_at ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
				if ( 1 !== (int) $extended ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reservation table, prepared query.
					$now_row = $wpdb->get_row( $wpdb->prepare( "SELECT order_id, expires_at FROM {$table} WHERE id = %d", (int) $row->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
					return $now_row && (int) $now_row->order_id === $order_id && (int) $now_row->expires_at >= $expires;
				}
			}
			return true;
		}
		if ( (int) $row->expires_at < $now ) {
			// Expired holder: atomic compare-and-swap steal.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reservation table, prepared query.
			$stolen = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET order_id = %d, expires_at = %d WHERE id = %d AND order_id = %d AND expires_at < %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
					$order_id,
					$expires,
					(int) $row->id,
					(int) $row->order_id,
					$now
				)
			);
			return 1 === (int) $stolen;
		}
		return false; // Held live by another order: caller tries next suffix.
	}
	return false;
}


/**
 * Reservation row holding an amount on network+address, or null.
 * Checks the canonical hash and every legacy encoding hash (TON
 * raw/UQ, TRON hex) so an old row is never invisible to ownership
 * checks, whichever form the caller passes.
 *
 * @param string $network Network id.
 * @param string $address Wallet address (any accepted encoding).
 * @param string $amount  Decimal amount.
 * @return object|null
 */
function usdtpay_reservation_row( $network, $address, $amount, $for_order_id = 0 ) {
	global $wpdb, $usdtpay_reservation_lookup_error;
	$usdtpay_reservation_lookup_error = false;
	$amount = usdtpay_normalize_amount_key( $amount );
	if ( '' === $amount || ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
		$usdtpay_reservation_lookup_error = '' !== $amount;
		return null;
	}
	$table = usdtpay_reservation_table_name();
	$rows  = array();
	foreach ( usdtpay_address_hash_variants( $network, $address ) as $hash ) {
		if ( isset( $wpdb->last_error ) ) {
			$wpdb->last_error = '';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reservation table, prepared query.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, order_id, expires_at, address_hash FROM {$table} WHERE network = %s AND address_hash = %s AND amount_key = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
				$network,
				$hash,
				$amount
			)
		);
		// Capture the error after EACH variant: wpdb clears last_error
		// on the next query, and error-vs-absence must never merge.
		if ( ! empty( $wpdb->last_error ) ) {
			$usdtpay_reservation_lookup_error = true;
		}
		if ( $row ) {
			$rows[] = $row;
		}
	}
	if ( $usdtpay_reservation_lookup_error ) {
		return null;
	}
	if ( array() === $rows ) {
		return null;
	}
	// Most restrictive row wins: a live row held by ANOTHER order
	// (under any encoding) must never be hidden behind this
	// order's own canonical row, or the same amount auto-pays two
	// orders. Then this order's live row, then any row.
	$now = time();
	foreach ( $rows as $row ) {
		if ( (int) $row->expires_at >= $now && (int) $row->order_id !== (int) $for_order_id ) {
			return $row;
		}
	}
	foreach ( $rows as $row ) {
		if ( (int) $row->expires_at >= $now ) {
			return $row;
		}
	}
	return $rows[0];
}


/**
 * Whether a live reservation for this amount belongs to another order.
 *
 * @param string $network  Network id.
 * @param string $address  Wallet address.
 * @param string $amount   Decimal amount.
 * @param int    $order_id This order id.
 * @return bool
 */
function usdtpay_amount_reserved_by_other( $network, $address, $amount, $order_id ) {
	$row = usdtpay_reservation_row( $network, $address, $amount, (int) $order_id );
	if ( usdtpay_reservation_lookup_failed() ) {
		return true; // Unproven absence blocks the claim (fail closed).
	}
	return $row && (int) $row->order_id !== (int) $order_id && (int) $row->expires_at >= time();
}

/**
 * Whether the last reservation lookup hit a DB error (tri-state:
 * row / proven absence / error). Callers must fail closed on error.
 *
 * @return bool
 */
function usdtpay_reservation_lookup_failed() {
	global $usdtpay_reservation_lookup_error;
	return ! empty( $usdtpay_reservation_lookup_error );
}

/**
 * Last ensure-reservation outcome: '' owned, 'conflict' proven live
 * holder, 'error' DB/write failure, 'invalid'/'expired' benign.
 *
 * @return string
 */
function usdtpay_ensure_reservation_reason() {
	global $usdtpay_ensure_reservation_reason;
	return isset( $usdtpay_ensure_reservation_reason ) ? (string) $usdtpay_ensure_reservation_reason : '';
}

/**
 * How long an order's amount reservation must live: the payment window,
 * the classified reconciliation deadline, or a 30-day grace after a
 * terminal/paid state. Release (purge) only happens after that.
 *
 * @param WC_Order $order Order.
 * @return int Unix ts.
 */
function usdtpay_reservation_target_expiry( $order ) {
	$target = (int) $order->get_meta( '_usdtpay_expires_at' );
	if ( function_exists( 'usdtpay_classified_deadline' ) ) {
		$target = max( $target, usdtpay_classified_deadline( $order ) );
	}
	// Anchored to facts, never renewed by re-calling: paid/terminal
	// grace runs from paid_at / classification / window end, so a
	// cancelled order reclassified weekly cannot hold its amount
	// forever, and an expired pending order does not gain +7 days per
	// submission.
	$anchor = (int) $order->get_meta( '_usdtpay_paid_at' );
	if ( $anchor <= 0 ) {
		$anchor = (int) $order->get_meta( '_usdtpay_first_classified_at' );
	}
	if ( $anchor <= 0 ) {
		$anchor = (int) $order->get_meta( '_usdtpay_classified_at' );
	}
	if ( $anchor <= 0 ) {
		$anchor = (int) $order->get_meta( '_usdtpay_expires_at' );
	}
	if ( $anchor <= 0 ) {
		$anchor = usdtpay_snapshot_created_at( $order );
	}
	if ( usdtpay_order_is_paid( $order )
		|| in_array( $order->get_status(), array( 'cancelled', 'failed', 'refunded', 'completed' ), true ) ) {
		if ( $anchor > 0 ) {
			$target = max( $target, $anchor + 30 * DAY_IN_SECONDS );
		}
	} elseif ( in_array( $order->get_status(), array( 'pending', 'on-hold' ), true ) && $anchor > 0 ) {
		$target = max( $target, $anchor + 7 * DAY_IN_SECONDS );
	}
	return $target;
}

/**
 * Ensure this order owns its snapshot amount reservation (backfill for
 * pre-v3 orders, extension while claimable, ownership check on resume).
 * A live reservation owned by another order is a conflict: flag the
 * order for review, never steal it. Returns true when owned.
 *
 * @param WC_Order $order Order.
 * @param bool     $flag  Flag needs_review on conflict.
 * @return bool
 */
function usdtpay_ensure_reservation_for_order( $order, $flag = true ) {
	global $usdtpay_ensure_reservation_reason;
	$usdtpay_ensure_reservation_reason = '';
	$network = (string) $order->get_meta( '_usdtpay_network' );
	$address = (string) $order->get_meta( '_usdtpay_address' );
	$amount  = (string) $order->get_meta( '_usdtpay_expected_amount' );
	if ( null === USDTPay_Networks::get( $network )
		|| ! USDTPay_Networks::is_valid_address( $network, $address )
		|| '' === usdtpay_normalize_amount_key( $amount ) ) {
		$usdtpay_ensure_reservation_reason = 'invalid';
		return false;
	}
	$target = usdtpay_reservation_target_expiry( $order );
	if ( $target <= time() ) {
		$usdtpay_ensure_reservation_reason = 'expired';
		return false;
	}
	if ( usdtpay_reserve_unique_amount( $network, $address, $amount, (int) $order->get_id(), $target ) ) {
		$order->delete_meta_data( '_usdtpay_reservation_conflict' );
		usdtpay_extend_remaining_reservation( $order, $target );
		return true;
	}
	global $usdtpay_reservation_write_error;
	if ( usdtpay_reservation_lookup_failed() || ! empty( $usdtpay_reservation_write_error ) ) {
		$usdtpay_ensure_reservation_reason = 'error';
		return false; // DB/write error: retryable, not a proven conflict.
	}
	$row = usdtpay_reservation_row( $network, $address, $amount, (int) $order->get_id() );
	if ( usdtpay_reservation_lookup_failed() ) {
		$usdtpay_ensure_reservation_reason = 'error';
		return false;
	}
	if ( $row && (int) $row->order_id === (int) $order->get_id() && (int) $row->expires_at >= time() ) {
		return true;
	}
	if ( ! $row || (int) $row->expires_at < time() ) {
		// Reserve failed with no live holder explaining it: unproven
		// absence/write failure, never a benign pass (R5-04-02).
		$usdtpay_ensure_reservation_reason = 'error';
		return false;
	}
	$usdtpay_ensure_reservation_reason = 'conflict';
	if ( $row && (int) $row->expires_at >= time() ) {
		$order->update_meta_data( '_usdtpay_reservation_conflict', (int) $row->order_id );
		if ( $flag && ! usdtpay_order_is_paid( $order ) ) {
			usdtpay_flag_needs_review(
				$order,
				'reservation_conflict',
				(string) $order->get_meta( '_usdtpay_txid' ),
				sprintf(
					/* translators: 1: amount, 2: network, 3: other order id */
					__( 'The unique amount %1$s USDT on %2$s is reserved by live order #%3$d, so this order cannot auto-pay that amount. Needs manual reconciliation; do not ask the customer to pay again until reviewed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$amount,
					usdtpay_network_label( $network ),
					(int) $row->order_id
				)
			);
		}
	}
	return false;
}

/**
 * Extend (never shorten) this order's reservation while it stays
 * claimable. No-op without a valid snapshot.
 *
 * @param WC_Order $order Order.
 */
function usdtpay_extend_reservation_for_order( $order ) {
	if ( is_object( $order ) && method_exists( $order, 'get_meta' )
		&& '' !== (string) $order->get_meta( '_usdtpay_expected_amount' ) ) {
		usdtpay_ensure_reservation_for_order( $order, false );
	}
}

/**
 * Extend this order's OWN remaining-amount reservation (created by
 * the admin partial acceptance) so it cannot lapse while the remainder
 * is still payable. Never creates one here: a remainder reservation
 * that did not exist before the payment was presented must not be
 * minted retroactively to legitimise it.
 *
 * @param WC_Order $order  Order.
 * @param int      $target Target expiry.
 */
function usdtpay_extend_remaining_reservation( $order, $target ) {
	$remaining = trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_remaining_amount' ) ) );
	if ( '' === $remaining || $target <= time() ) {
		return;
	}
	// Both networks that may hold the remainder reservation: the order
	// network and the payment network the partial arrived on
	// (remaining_network, or any configured network when representable
	// in both). ONLY a row that is still LIVE and ours is extended:
	// resurrecting a lapsed row would retroactively legitimise a
	// payment that entered during the lapse (R5-03-01), in either
	// network (R5-04-10).
	$targets = array();
	$order_network = (string) $order->get_meta( '_usdtpay_network' );
	$order_address = (string) $order->get_meta( '_usdtpay_address' );
	if ( '' !== $order_network && '' !== $order_address ) {
		$targets[ $order_network ] = $order_address;
	}
	$remaining_network = trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_remaining_network' ) ) );
	$configured = usdtpay_configured_networks();
	if ( '' !== $remaining_network && isset( $configured[ $remaining_network ] ) ) {
		$targets[ $remaining_network ] = $configured[ $remaining_network ];
	} elseif ( '' === $remaining_network ) {
		// Representable in both: the admin may have reserved the
		// remainder on the payment network too without stamping
		// remaining_network. Extending only ever touches a live row
		// already owned by this order, so scanning configured
		// networks cannot mint or steal anything.
		foreach ( $configured as $net => $addr ) {
			$targets[ $net ] = $addr;
		}
	}
	foreach ( $targets as $net => $addr ) {
		$row = usdtpay_reservation_row( $net, $addr, $remaining, (int) $order->get_id() );
		if ( $row && (int) $row->order_id === (int) $order->get_id()
			&& (int) $row->expires_at > time() ) {
			usdtpay_reserve_unique_amount( $net, $addr, $remaining, (int) $order->get_id(), $target );
		}
	}
}

/**
 * Backfill amount reservations for live pre-v3 orders. Paginates by
 * payment_method + ID order and post-filters in PHP (never depends on
 * legacy meta_query). Conflicts between two legacy orders flag the
 * later one for review instead of letting both auto-pay one amount.
 *
 * @return int Conflict count.
 */
function usdtpay_backfill_reservations( $deadline = 0 ) {
	static $running = false;
	if ( $running ) {
		return 0;
	}
	if ( ! function_exists( 'wc_get_orders' ) ) {
		update_option( 'usdtpay_reservation_backfill_pending', 1, false );
		return 0;
	}
	if ( ! usdtpay_acquire_lock( 'usdtpay_schema', 0 ) ) {
		update_option( 'usdtpay_reservation_backfill_pending', 1, false );
		return (int) get_option( 'usdtpay_reservation_backfill_conflicts', 0 );
	}
	$running = true;
	$conflicts = (int) get_option( 'usdtpay_reservation_backfill_conflicts', 0 );
	// ID cursor, never a persisted offset: deleting an earlier order
	// must not skip a live one. Pages are rescanned from the start
	// and filtered id > cursor (wc_get_orders has no portable
	// id > cursor across HPOS/CPT), bounded by the deadline.
	$cursor = (int) get_option( 'usdtpay_reservation_backfill_cursor', 0 );
	$max_id = (int) get_option( 'usdtpay_reservation_backfill_max_id', 0 );
	$deadline = $deadline > 0 ? (float) $deadline : microtime( true ) + 10;
	$exhausted = false;
	$retryable_failure = false;
	try {
		$statuses = array( 'pending', 'on-hold', 'cancelled', 'failed', 'processing', 'completed', 'refunded', 'trash' );
		if ( function_exists( 'wc_get_order_statuses' ) ) {
			foreach ( array_keys( (array) wc_get_order_statuses() ) as $status ) {
				$status = preg_replace( '/^wc-/', '', (string) $status );
				if ( '' !== $status && ! in_array( $status, array( 'checkout-draft', 'draft', 'auto-draft' ), true )
					&& ! in_array( $status, $statuses, true ) ) {
					$statuses[] = $status;
				}
			}
		}
		if ( $max_id <= 0 ) {
			$top = wc_get_orders( array(
				'limit' => 1, 'orderby' => 'ID', 'order' => 'DESC',
				'status' => $statuses, 'return' => 'ids',
				'meta_query' => array( array( 'key' => '_usdtpay_expected_amount', 'compare' => 'EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery -- bounded.
			) );
			$max_id = is_array( $top ) && array() !== $top ? (int) $top[0] : 0;
			if ( $max_id > 0 ) {
				update_option( 'usdtpay_reservation_backfill_max_id', $max_id, false );
			}
		}
		$processed = 0;
		for ( $page = 1; $page <= 200 && microtime( true ) < $deadline && $processed < 200; $page++ ) {
			$orders = wc_get_orders( array(
				'limit' => 100, 'page' => $page, 'orderby' => 'ID', 'order' => 'ASC',
				'status' => $statuses, 'return' => 'objects',
				'meta_query' => array( array( 'key' => '_usdtpay_expected_amount', 'compare' => 'EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery -- bounded slice, post-filtered.
			) );
			if ( ! is_array( $orders ) || array() === $orders ) {
				$exhausted = true;
				break;
			}
			$page_max = 0;
			foreach ( $orders as $order ) {
				if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
					continue;
				}
				$id = (int) $order->get_id();
				$page_max = max( $page_max, $id );
				if ( $id <= $cursor || ( $max_id > 0 && $id > $max_id ) ) {
					continue;
				}
				if ( microtime( true ) >= $deadline || $processed >= 200 ) {
					break 2;
				}
				$processed++;
				$method = method_exists( $order, 'get_payment_method' ) ? (string) $order->get_payment_method() : '';
				$meta_status = (string) $order->get_meta( '_usdtpay_status' );
				// processing/completed with unpaid USDT meta can return
				// to pending/on-hold: still live for reservation.
				$live = in_array( $order->get_status(), array( 'pending', 'on-hold' ), true )
					|| ( in_array( $order->get_status(), array( 'processing', 'completed' ), true )
						&& ! usdtpay_order_is_paid( $order )
						&& in_array( $meta_status, array( 'awaiting_payment', 'confirming', 'underpaid', 'overpaid', 'wrong_network', 'wrong_network_pending', 'needs_review' ), true ) )
					|| ( function_exists( 'usdtpay_classified_deadline' )
						&& usdtpay_classified_deadline( $order ) > time() );
				if ( ( '' !== $method && 'usdtpay' !== $method )
					|| usdtpay_order_is_paid( $order )
					|| '' === (string) $order->get_meta( '_usdtpay_expected_amount' )
					|| ! $live ) {
					$cursor = $id;
					continue;
				}
				usdtpay_migrate_legacy_reservation_hash( $order );
				if ( ! usdtpay_ensure_reservation_for_order( $order ) ) {
					$reason = usdtpay_ensure_reservation_reason();
					if ( 'error' === $reason ) {
						// Retryable DB failure: pending stays, cursor
						// does NOT advance past this order.
						$retryable_failure = true;
						$order->save();
						break 2;
					}
					if ( 'conflict' === $reason
						|| '' !== (string) $order->get_meta( '_usdtpay_reservation_conflict' ) ) {
						$conflicts++;
					}
					// invalid/expired: definitive, skip without
					// leaving pending eternal.
					$order->save();
				}
				$cursor = $id;
			}
			if ( count( $orders ) < 100 || ( $max_id > 0 && $page_max >= $max_id && $cursor >= $max_id ) ) {
				$exhausted = ! $retryable_failure;
				break;
			}
			if ( $max_id > 0 && $page_max >= $max_id ) {
				$exhausted = ! $retryable_failure;
				break;
			}
		}
		if ( $max_id > 0 && $cursor >= $max_id && ! $retryable_failure ) {
			$exhausted = true;
		}
	} finally {
		$running = false;
		usdtpay_release_lock( 'usdtpay_schema' );
	}
	if ( ! $exhausted ) {
		update_option( 'usdtpay_reservation_backfill_cursor', $cursor, false );
		update_option( 'usdtpay_reservation_backfill_conflicts', $conflicts, false );
		update_option( 'usdtpay_reservation_backfill_pending', 1, false );
		delete_option( 'usdtpay_reservation_backfill_offset' );
	} else {
		delete_option( 'usdtpay_reservation_backfill_cursor' );
		delete_option( 'usdtpay_reservation_backfill_max_id' );
		delete_option( 'usdtpay_reservation_backfill_offset' );
		delete_option( 'usdtpay_reservation_backfill_conflicts' );
		delete_option( 'usdtpay_reservation_backfill_pending' );
		update_option( 'usdtpay_reservation_backfill_last_scan', time(), false );
	}
	if ( $conflicts > 0 ) {
		update_option( 'usdtpay_reservation_warning', $conflicts, false );
	} elseif ( $exhausted ) {
		delete_option( 'usdtpay_reservation_warning' );
	}
	return $conflicts;
}

/**
 * Migrate this order's own legacy reservation row (hash of an old
 * address encoding, e.g. TRON hex in mixed case, that address_forms
 * cannot enumerate) to the canonical hash, resolving the address from
 * the order snapshot. A canonical row held by another order is a
 * visible conflict, never overwritten.
 *
 * @param WC_Order $order Order.
 */
function usdtpay_migrate_legacy_reservation_hash( $order ) {
	global $wpdb;
	if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
		return;
	}
	$network = (string) $order->get_meta( '_usdtpay_network' );
	$address = (string) $order->get_meta( '_usdtpay_address' );
	$amount  = usdtpay_normalize_amount_key( (string) $order->get_meta( '_usdtpay_expected_amount' ) );
	if ( null === USDTPay_Networks::get( $network )
		|| ! USDTPay_Networks::is_valid_address( $network, $address ) || '' === $amount ) {
		return;
	}
	$table     = usdtpay_reservation_table_name();
	$canonical = hash( 'sha256', usdtpay_canonical_address( $network, $address ) );
	$variants  = usdtpay_address_hash_variants( $network, $address );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reservation table, prepared query.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT id, address_hash, expires_at FROM {$table} WHERE network = %s AND amount_key = %s AND order_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
			$network,
			$amount,
			(int) $order->get_id()
		)
	);
	foreach ( (array) $rows as $row ) {
		if ( in_array( $row->address_hash, $variants, true ) ) {
			continue;
		}
		// Unknown legacy hash owned by this order: re-hash canonical.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reservation table, prepared query.
		$migrated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET address_hash = %s WHERE id = %d AND address_hash = %s AND order_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
				$canonical,
				(int) $row->id,
				$row->address_hash,
				(int) $order->get_id()
			)
		);
		if ( 1 !== (int) $migrated ) {
			$order->update_meta_data( '_usdtpay_reservation_conflict', (int) $order->get_id() );
			usdtpay_add_note_once(
				$order,
				'legacy_reservation_conflict',
				__( 'A legacy unique-amount reservation for this order could not be migrated to the canonical wallet hash (a canonical row already exists). Needs manual reconciliation.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
			);
		}
	}
}

/**
 * Whether WooCommerce is present on THIS site (any version).
 *
 * Loaded class/function/constant first; during activation or on a
 * multisite subsite WooCommerce may be active without being loaded
 * in this request, so the site's active_plugins option and the
 * network-active list count too. Version is deliberately not
 * checked: with WooCommerce below 8.2 the cron must keep verifying
 * existing orders while checkout stays hidden.
 *
 * @return bool
 */
function usdtpay_woocommerce_present() {
	if ( class_exists( 'WooCommerce' ) || function_exists( 'wc_get_orders' )
		|| defined( 'WC_VERSION' ) ) {
		return true;
	}
	$active = function_exists( 'get_option' ) ? get_option( 'active_plugins', array() ) : array();
	if ( is_array( $active ) && in_array( 'woocommerce/woocommerce.php', $active, true ) ) {
		return true;
	}
	return function_exists( 'is_plugin_active_for_network' )
		&& is_plugin_active_for_network( 'woocommerce/woocommerce.php' );
}

/**
 * Ensure exactly one recurring cron, next run within one interval
 * (self-heal duplicates, wrong schedule, far-future timestamps).
 */
function usdtpay_ensure_cron() {
	// Throttle: this runs on every init of every request/site. A healthy
	// check is cached for 5 minutes; a missing/broken event is fixed at
	// once (and the cache only set after the fix).
	if ( get_transient( 'usdtpay_cron_healthy' ) ) {
		return;
	}
	$events = array();
	if ( function_exists( '_get_cron_array' ) ) {
		$cron = _get_cron_array();
		if ( is_array( $cron ) ) {
			foreach ( $cron as $timestamp => $hooks ) {
				if ( isset( $hooks['usdtpay_cron'] ) && is_array( $hooks['usdtpay_cron'] ) ) {
					foreach ( $hooks['usdtpay_cron'] as $event ) {
						$events[] = array(
							'timestamp' => (int) $timestamp,
							'schedule'  => isset( $event['schedule'] ) ? $event['schedule'] : false,
						);
					}
				}
			}
		}
	}
	$healthy = 1 === count( $events )
		&& 'usdtpay_15min' === $events[0]['schedule']
		&& $events[0]['timestamp'] <= time() + 15 * MINUTE_IN_SECONDS + MINUTE_IN_SECONDS;
	if ( $healthy ) {
		set_transient( 'usdtpay_cron_healthy', 1, 5 * MINUTE_IN_SECONDS );
		return;
	}
	// Serialize the fix so two concurrent inits cannot clear each
	// other's fresh event and postpone the run repeatedly.
	if ( ! usdtpay_acquire_lock( 'usdtpay_ensure_cron', 0 ) ) {
		return;
	}
	try {
		if ( wp_next_scheduled( 'usdtpay_cron' ) ) {
			wp_clear_scheduled_hook( 'usdtpay_cron' );
		}
		// If an event was already due, reschedule soon, not +15min.
		$was_due = false;
		foreach ( $events as $event ) {
			if ( $event['timestamp'] <= time() ) {
				$was_due = true;
			}
		}
		wp_schedule_event( time() + ( $was_due ? MINUTE_IN_SECONDS : 15 * MINUTE_IN_SECONDS ), 'usdtpay_15min', 'usdtpay_cron' );
		set_transient( 'usdtpay_cron_healthy', 1, 5 * MINUTE_IN_SECONDS );
	} finally {
		usdtpay_release_lock( 'usdtpay_ensure_cron' );
	}
}

add_filter(
	'cron_schedules',
	static function ( $schedules ) {
		if ( is_array( $schedules ) && ! isset( $schedules['usdtpay_15min'] ) ) {
			$schedules['usdtpay_15min'] = array(
				'interval' => 15 * MINUTE_IN_SECONDS,
				'display'  => __( 'Every 15 minutes (Zorvanx Payment Gateway for USDT)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			);
		}
		return $schedules;
	}
);

/**
 * Install for one site (schema + cron).
 */
function usdtpay_install_site() {
	if ( ! usdtpay_woocommerce_present() ) {
		return; // No WooCommerce: no schema, no cron, no welcome notice.
	}
	usdtpay_install_schema();
	usdtpay_ensure_cron();
	// Welcome next-step notice (gateway class renders it): only
	// when no wallet is configured yet, so reactivating a working
	// store never nags. Clears itself once a wallet is usable.
	$usdtpay_settings = get_option( 'woocommerce_usdtpay_settings', array() );
	$usdtpay_has_wallet = defined( 'USDTPAY_ADDRESSES' );
	if ( ! $usdtpay_has_wallet && is_array( $usdtpay_settings ) ) {
		foreach ( $usdtpay_settings as $usdtpay_key => $usdtpay_value ) {
			if ( is_string( $usdtpay_key ) && '_address' === substr( $usdtpay_key, -8 )
				&& is_string( $usdtpay_value ) && '' !== trim( $usdtpay_value ) ) {
				$usdtpay_has_wallet = true;
				break;
			}
		}
	}
	if ( ! $usdtpay_has_wallet && function_exists( 'set_transient' ) ) {
		set_transient( 'usdtpay_welcome', 1, 7 * DAY_IN_SECONDS );
	}
}

/**
 * Run a callback on every site of the CURRENT network when network-wide
 * (bounded pages, skipping deleted/spam/archived sites), else this site.
 *
 * @param bool     $network_wide Network activation flag.
 * @param callable $callback     Callback.
 */
function usdtpay_for_each_site( $network_wide, $callback, $include_archived = false, $include_spam = false ) {
	if ( $network_wide && function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_sites' ) ) {
		$offset = 0;
		do {
			$site_ids = get_sites(
				array(
					'number'     => 100,
					'offset'     => $offset,
					'fields'     => 'ids',
					'network_id' => function_exists( 'get_current_network_id' ) ? get_current_network_id() : 1,
				'deleted' => 0,
				'spam' => $include_spam ? null : 0,
				'archived'   => $include_archived ? null : 0,
				)
			);
			foreach ( (array) $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				try {
					call_user_func( $callback );
				} finally {
					restore_current_blog();
				}
			}
			$offset += 100;
		} while ( is_array( $site_ids ) && 100 === count( $site_ids ) );
		return;
	}
	call_user_func( $callback );
}

/**
 * Activation: anti-replay + rate tables and cron, on every site if the
 * plugin is network-activated.
 *
 * @param bool $network_wide Network activation flag.
 */
function usdtpay_activate( $network_wide = false ) {
	usdtpay_for_each_site( (bool) $network_wide, 'usdtpay_install_site' );
}
register_activation_hook( __FILE__, 'usdtpay_activate' );

/**
 * Deactivation: stop cron, keep data (every site if network-wide).
 *
 * @param bool $network_wide Network deactivation flag.
 */
function usdtpay_deactivate( $network_wide = false ) {
	usdtpay_for_each_site(
		(bool) $network_wide,
		static function () {
			wp_clear_scheduled_hook( 'usdtpay_cron' );
			delete_transient( 'usdtpay_cron_healthy' );
			// Plaintext test-token transients never survive deactivation.
			if ( function_exists( 'usdtpay_delete_test_token_transients' ) ) {
				usdtpay_delete_test_token_transients();
			}
			// Test epoch tombstone: deactivation ends the test window
			// for good. Bump the epoch, drop the stamp and switch
			// test mode off in the raw option (never the gateway
			// singleton, whose settings may belong to another blog),
			// so a quick reactivate cannot re-arm old test orders
			// or self-heal a fresh stamp with test still on.
			update_option( 'usdtpay_test_epoch', (int) get_option( 'usdtpay_test_epoch', 0 ) + 1, false );
			delete_option( 'usdtpay_test_enabled_at' );
			$settings = get_option( 'woocommerce_usdtpay_settings', array() );
			if ( is_array( $settings ) && isset( $settings['test_mode'] ) && 'yes' === $settings['test_mode'] ) {
				$settings['test_mode'] = 'no';
				update_option( 'woocommerce_usdtpay_settings', $settings );
			}
			delete_transient( 'usdtpay_multisite_wallet_shared' );
		},
		true, // Archived sites keep no event either.
		true // Spam sites neither: a leftover recurring event would fire forever.
	);
}
register_deactivation_hook( __FILE__, 'usdtpay_deactivate' );

/**
 * New multisite site: install schema/cron when network-activated.
 *
 * @param object $site New site object.
 */
add_action(
	'wp_initialize_site',
	static function ( $site ) {
		if ( ! is_object( $site ) || empty( $site->blog_id ) ) {
			return;
		}
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			$plugin_file = ABSPATH . 'wp-admin/includes/plugin.php';
			if ( file_exists( $plugin_file ) ) {
				require_once $plugin_file;
			}
		}
		if ( function_exists( 'is_plugin_active_for_network' )
			&& is_plugin_active_for_network( plugin_basename( USDTPAY_PLUGIN_FILE ) ) ) {
			switch_to_blog( (int) $site->blog_id );
			try {
				// Do not install schema/cron into sites that do not run
				// WooCommerce; the init self-heal installs when Woo appears.
				$active = (array) get_option( 'active_plugins', array() );
				$woo_network = function_exists( 'is_plugin_active_for_network' )
				&& is_plugin_active_for_network( 'woocommerce/woocommerce.php' );
				if ( $woo_network || in_array( 'woocommerce/woocommerce.php', $active, true ) ) {
					usdtpay_install_site();
				}
			} finally {
				restore_current_blog();
			}
		}
	}
);

/**
 * Self-heal on every load: schema migration after updates (activation
 * hooks do not run on update), lost cron, expired test mode.
 */
add_action(
	'init',
	static function () {
		// No load_plugin_textdomain(): WordPress loads translations just-in-time
		// from the Domain Path header since 4.6 (Plugin Check discourages the call).
		if ( ! usdtpay_woocommerce_present() ) {
			return; // No WooCommerce: no schema/cron self-heal, no garbage.
		}
		$needs_schema = (int) get_option( 'usdtpay_db_version', 0 ) < USDTPAY_DB_VERSION
			|| '' !== (string) get_option( 'usdtpay_schema_error', '' );
		$backfill_pending = get_option( 'usdtpay_solana_backfill_pending', 0 )
			|| get_option( 'usdtpay_reservation_backfill_pending', 0 );
		if ( ( $needs_schema || $backfill_pending ) && ! get_transient( 'usdtpay_schema_attempt' )
			&& usdtpay_acquire_lock( 'usdtpay_schema', 0 ) ) {
			try {
				// Short backoff: a failed migration (unverified schema) is
				// retried soon, never sealed-and-forgotten. Backfill-only
				// retries run bounded slices, not the whole install.
				set_transient( 'usdtpay_schema_attempt', 1, 5 * MINUTE_IN_SECONDS );
				if ( $needs_schema ) {
					if ( usdtpay_install_schema()
						&& ! get_option( 'usdtpay_solana_backfill_pending', 0 )
						&& ! get_option( 'usdtpay_reservation_backfill_pending', 0 ) ) {
						delete_transient( 'usdtpay_schema_attempt' );
					}
				} else {
					usdtpay_backfill_truncated_solana_claims( microtime( true ) + 3 );
					usdtpay_backfill_reservations( microtime( true ) + 3 );
					if ( ! get_option( 'usdtpay_solana_backfill_pending', 0 )
						&& ! get_option( 'usdtpay_reservation_backfill_pending', 0 ) ) {
						delete_transient( 'usdtpay_schema_attempt' );
					}
				}
			} finally {
				usdtpay_release_lock( 'usdtpay_schema' );
			}
		}
		// Orphan schema_error from a concurrent migration that later
		// sealed: clear it once the live schema verifies.
		if ( '' !== (string) get_option( 'usdtpay_schema_error', '' )
			&& (int) get_option( 'usdtpay_db_version', 0 ) >= USDTPAY_DB_VERSION
			&& array() === usdtpay_schema_problems() ) {
			delete_option( 'usdtpay_schema_error' );
		}
		usdtpay_ensure_cron();
		usdtpay_maybe_expire_test_mode();
	}
);

/**
 * Admin notice when WooCommerce is not active on this site.
 * Visible to activate_plugins: manage_woocommerce does not exist
 * without WooCommerce, so the schema notice below could never
 * explain the inactive gateway to the person who can fix it.
 */
add_action(
	'admin_notices',
	static function () {
		if ( usdtpay_woocommerce_present() || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>'
			. esc_html__( 'Zorvanx Payment Gateway for USDT requires WooCommerce, which is not active on this site, so the gateway cannot take payments and its background checks are paused. Install and activate WooCommerce 8.2 or later to use it.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
			. '</strong></p></div>';
	}
);

/**
 * Admin notice when the schema migration could not verify/seal.
 */
add_action(
	'admin_notices',
	static function () {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$error = get_option( 'usdtpay_schema_error', '' );
		$warn  = (int) get_option( 'usdtpay_migration_warning', 0 );
		if ( is_string( $error ) && '' !== $error ) {
			echo '<div class="notice notice-error"><p><strong>'
				. esc_html__( 'Zorvanx Payment Gateway for USDT database migration could not be verified and will be retried. Payments fail closed until it succeeds. Details:', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
				. '</strong> ' . esc_html( $error ) . '</p></div>';
		}
		if ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '8.2', '<' ) ) {
			echo '<div class="notice notice-error"><p><strong>'
				. esc_html__( 'Zorvanx Payment Gateway for USDT requires WooCommerce 8.2 or later. New USDT sales may not work correctly on this version; verification of orders already instructed continues. Please update WooCommerce.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
				. '</strong></p></div>';
		}
		$res_warn = (int) get_option( 'usdtpay_reservation_warning', 0 );
		if ( $res_warn > 0 ) {
			echo '<div class="notice notice-warning"><p>'
				. esc_html( sprintf(
					/* translators: %d: number of orders */
					_n( 'Zorvanx Payment Gateway for USDT: %d live order shares a unique amount with another live order and was flagged for manual reconciliation instead of auto-pay.', 'Zorvanx Payment Gateway for USDT: %d live orders share a unique amount with another live order and were flagged for manual reconciliation instead of auto-pay.', $res_warn, 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$res_warn
				) ) . '</p></div>';
		}
		// Cron-dead / cron-ineffective notice: never ran, stale, or
		// running without progress while money markers are due.
		$last_run = (int) get_option( 'usdtpay_cron_last_run', 0 );
		$zero_runs = (int) get_option( 'usdtpay_cron_zero_runs', 0 );
		$cron_suspect = 0 === $last_run || time() - $last_run > 45 * MINUTE_IN_SECONDS || $zero_runs >= 3;
		if ( $cron_suspect && function_exists( 'wc_get_orders' ) ) {
			$due_queries = array(
				array( 'status' => array( 'pending', 'on-hold', 'cancelled', 'failed', 'processing', 'completed' ),
					'meta_query' => array( array( 'key' => '_usdtpay_next_check_at', 'value' => array( 1, time() ), 'compare' => 'BETWEEN', 'type' => 'NUMERIC' ) ) ), // phpcs:ignore WordPress.DB.SlowDBQuery -- bounded admin notice check.
				array( 'status' => array( 'pending', 'on-hold' ),
					'meta_query' => array( array( 'key' => '_usdtpay_expires_at', 'value' => array( 1, time() ), 'compare' => 'BETWEEN', 'type' => 'NUMERIC' ) ) ), // phpcs:ignore WordPress.DB.SlowDBQuery -- bounded admin notice check.
			);
			foreach ( array( '_usdtpay_claim_retry', '_usdtpay_follow_txid', '_usdtpay_follow_payments', '_usdtpay_completion_pending', '_usdtpay_sweep_pending' ) as $marker ) {
				$due_queries[] = array(
					'status' => array( 'pending', 'on-hold', 'cancelled', 'failed', 'processing', 'completed' ),
					'meta_query' => array( array( 'key' => $marker, 'compare' => 'EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery -- bounded admin notice check.
				);
			}
			$due_found = false;
			foreach ( $due_queries as $due_query ) {
				$due = wc_get_orders( array_merge( $due_query, array(
					'limit' => 20, 'payment_method' => 'usdtpay', 'return' => 'ids',
				) ) );
				foreach ( (array) $due as $due_id ) {
					$due_order = wc_get_order( (int) $due_id );
					if ( $due_order && 'none' !== usdtpay_cron_candidate_action( $due_order )['action'] ) {
						$due_found = true;
						break 2;
					}
				}
			}
			if ( $due_found ) {
				echo '<div class="notice notice-warning"><p>'
					. esc_html( 0 === $last_run
						? __( 'Zorvanx Payment Gateway for USDT cron has never run while orders are due for verification/expiry. Check WP-Cron (DISABLE_WP_CRON needs a real system cron hitting wp-cron.php).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
						: ( $zero_runs >= 3 && time() - $last_run <= 45 * MINUTE_IN_SECONDS
							? __( 'Zorvanx Payment Gateway for USDT cron is running but making no progress while orders are due. Check the PHP error log for usdtpay cron errors.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
							: __( 'Zorvanx Payment Gateway for USDT cron has not run for over 45 minutes while orders are due for verification. Check WP-Cron (DISABLE_WP_CRON needs a real system cron hitting wp-cron.php).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ) )
					. '</p></div>';
			}
		}
		// Same wallet on several subsites: anti-replay/reservations are
		// per site, so one TXID could pay an order on each. Warn loudly.
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			$shared = false;
			if ( defined( 'USDTPAY_ADDRESSES' ) && is_array( USDTPAY_ADDRESSES ) && array() !== USDTPAY_ADDRESSES
				&& function_exists( 'is_plugin_active_for_network' )
				&& is_plugin_active_for_network( plugin_basename( USDTPAY_PLUGIN_FILE ) ) ) {
				$shared = true; // Constant + network activation = same wallet everywhere by construction.
			} elseif ( function_exists( 'get_sites' ) && function_exists( 'get_current_blog_id' ) ) {
				// Raw settings, never the gateway singleton: its
				// settings belong to the blog it was built on and
				// would make every other site look like this one.
				$mine = array();
				foreach ( usdtpay_configured_networks_from_settings( usdtpay_settings() ) as $net => $addr ) {
					$mine[ $net ] = usdtpay_canonical_address( $net, $addr );
				}
				ksort( $mine );
				$cache_key = 'usdtpay_multisite_wallet_shared_' . substr( hash( 'sha256', (string) wp_json_encode( $mine ) ), 0, 16 );
				$cached = get_transient( $cache_key );
				if ( false === $cached ) {
					$shared = false;
					if ( array() !== $mine ) {
						// Paginate ALL sites (not just 20), skipping
					// archived/deleted/spam, comparing EFFECTIVE
					// addresses (constant included) only where the
					// plugin is actually active.
					$site_ids = array();
					for ( $offset = 0; $offset < 10000; $offset += 100 ) {
						$page_ids = get_sites( array( 'number' => 100, 'offset' => $offset, 'fields' => 'ids', 'deleted' => 0, 'spam' => 0, 'archived' => 0 ) );
						if ( ! is_array( $page_ids ) || array() === $page_ids ) {
							break;
						}
						$site_ids = array_merge( $site_ids, $page_ids );
						if ( count( $page_ids ) < 100 ) {
							break;
						}
					}
					foreach ( (array) $site_ids as $site_id ) {
							if ( (int) $site_id === (int) get_current_blog_id() ) {
								continue;
							}
							switch_to_blog( (int) $site_id );
							try {
								$plugin_active = ! function_exists( 'is_plugin_active' )
									|| is_plugin_active( plugin_basename( USDTPAY_PLUGIN_FILE ) )
									|| ( function_exists( 'is_plugin_active_for_network' )
										&& is_plugin_active_for_network( plugin_basename( USDTPAY_PLUGIN_FILE ) ) );
								$other_settings = $plugin_active ? usdtpay_settings() : array();
								$other_effective = $plugin_active ? usdtpay_configured_networks_from_settings( $other_settings ) : array();
							} finally {
								restore_current_blog();
							}
							if ( ! $plugin_active ) {
								continue;
							}
							foreach ( $other_effective as $net => $other_addr ) {
								if ( isset( $mine[ $net ] ) && usdtpay_canonical_address( $net, $other_addr ) === $mine[ $net ] ) {
									$shared = true;
									break 2;
								}
							}
							foreach ( $mine as $net => $addr ) {
								$other = isset( $other_settings[ $net . '_address' ] )
									? trim( usdtpay_scalar_string( $other_settings[ $net . '_address' ] ) ) : '';
								if ( '' !== $other && usdtpay_canonical_address( $net, $other ) === $addr ) {
									$shared = true;
									break 2;
								}
							}
						}
					}
					// Keyed by this site's addresses (fixing the wallet
					// re-checks at once); 5 min bounds other-site changes.
					set_transient( $cache_key, $shared ? 1 : 0, 5 * MINUTE_IN_SECONDS );
				} else {
					$shared = (bool) $cached;
				}
			}
			if ( $shared ) {
				echo '<div class="notice notice-error"><p><strong>'
					. esc_html__( 'Zorvanx Payment Gateway for USDT: the same wallet address is configured on more than one site of this network. Anti-replay and unique-amount reservations are per site, so one payment could pay an order on each site. Use one wallet per site/installation.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
					. '</strong></p></div>';
			}
		}
		if ( $warn > 0 ) {
			echo '<div class="notice notice-warning"><p>'
				. esc_html(
					sprintf(
						/* translators: %d: number of claims */
						_n( 'Zorvanx Payment Gateway for USDT: %d historical Solana claim truncated by an old schema could not be repaired from order data. Review that order manually before accepting a Solana payment by hand.', 'Zorvanx Payment Gateway for USDT: %d historical Solana claims truncated by an old schema could not be repaired from order data. Review those orders manually before accepting a Solana payment by hand.', $warn, 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						$warn
					)
				)
				. '</p></div>';
		}
	}
);

/**
 * Legacy (CPT) order store bridge: wc_get_orders() meta_query is only
 * honoured natively with HPOS (Woo >= 8.2); without it the argument is
 * silently ignored and cron/reconciliation/refund queries return
 * unfiltered orders. Translate it to the WP_Query meta_query the CPT
 * store understands. Cron additionally post-filters every candidate.
 *
 * @param array $wp_query_args WP_Query args being built.
 * @param array $query_vars    Original wc_get_orders() vars.
 * @return array
 */
function usdtpay_cpt_meta_query_bridge( $wp_query_args, $query_vars ) {
	if ( ! is_array( $wp_query_args ) || ! is_array( $query_vars )
		|| empty( $query_vars['meta_query'] ) || ! is_array( $query_vars['meta_query'] ) ) {
		return $wp_query_args;
	}
	// Woo CPT already converted internal vars (e.g. _payment_method) into
	// $wp_query_args['meta_query'] before this filter, so the old
	// empty() guard made the bridge dead code. Merge by wrapping both
	// sides in an AND group: appending ours into an existing OR relation
	// would let either side match alone.
	if ( empty( $wp_query_args['meta_query'] ) || ! is_array( $wp_query_args['meta_query'] ) ) {
		$wp_query_args['meta_query'] = $query_vars['meta_query']; // phpcs:ignore WordPress.DB.SlowDBQuery -- bounded order queries, post-filtered by callers.
	} else {
		$wp_query_args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery -- bounded order queries, post-filtered by callers.
			'relation' => 'AND',
			$wp_query_args['meta_query'],
			$query_vars['meta_query'],
		);
	}
	return $wp_query_args;
}
add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', 'usdtpay_cpt_meta_query_bridge', 10, 2 );

/* -------------------------------------------------------------------------
 * Privacy: policy content, personal-data exporter and eraser.
 * TXIDs/claims are retained for anti-replay and accounting (public
 * on-chain data); the eraser removes what is not needed for that.
 * ---------------------------------------------------------------------- */

add_action(
	'admin_init',
	static function () {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content = '<p>' . esc_html__( 'When you pay with Zorvanx Payment Gateway for USDT, the store records on your order: the network and wallet address shown to you, the exact amount, the transaction ID (TXID) you submit, detected network/amount if you paid on another network, partial-payment TXIDs and amounts, and reconciliation notes. A TXID is public blockchain data; it is kept in an anti-replay ledger so one payment cannot pay two orders, and as accounting history. To verify a payment, the TXID (and for TON, the store wallet address) is sent from this site to the public blockchain endpoints listed under External services in the plugin readme; no account or registration is involved. Verification attempts are rate-limited with a keyed hash (HMAC) of your IP address, kept for at most a few hours. A unique-amount reservation row (network, a plain SHA-256 hash of the public store wallet address, amount, order id and timestamps) is kept while the order is payable/classified (payment window up to 720 hours plus a reconciliation grace of 7-30 days) and purged by cron 30 days after that extended expiry, so up to about 90 days from order creation in the worst classified case; without cron it stays until cron runs. Rate-limit rows hold a keyed hash of your IP and are purged by cron a few hours after their window; without cron they stay until cron runs. Checking whether a Solana/TON refund or configured address is a wallet owner (not a token account) sends that address to the same public blockchain endpoints. If the store configured a TronGrid API key, TRON verification sends it to api.trongrid.io. The Checkout Blocks payment method stores only the network id you selected in your browser session storage. Address-settings imports keep backup copies of previous store wallet addresses, reconciliation CSV exports include refund addresses/TXIDs, and an admin log records settings/acceptance/refund actions by store staff. Uninstalling the plugin keeps the anti-replay ledger and the amount reservations by default, so reinstalling cannot replay a payment or reuse a live unique amount; they are deleted on uninstall only if the site defines USDTPAY_DELETE_DATA_ON_UNINSTALL as true. If you paid on another network or a non-exact amount, that detected payment is recorded for manual reconciliation. Refund records (amount, refund address you provide, network, TXID, date and recording admin) are stored on the order, and opening a refund wallet link sends that refund address and amount to the wallet app provider (for TRON, Trust Wallet). When you pay on TRON, the checkout may show a Trust Wallet payment link/QR (link.trustwallet.com/send) carrying the store wallet address, exact amount and token contract; clicking or scanning it exposes your IP address and browser user-agent to Trust Wallet. If a store admin dismisses the settings-email failure notice, the plugin records who dismissed it and when; that record is removed on uninstall. Test-mode tokens are stored as a hash, plus a plaintext copy in a short-lived (10 minute) admin-only transient so the admin can read it once. Order, reconciliation and test-payment emails to the store admin may include order id, amount, network and TXID, and test-payment emails are marked TEST. Settings-change alert emails to the store admin may include the acting admin user and IP. You can request an export of the data stored on your orders; erasure removes test tokens (hash and plaintext transient) and unsubmitted/extra identifiers, while TXIDs, anti-replay claims, detected/partial/refund records, amount reservations for paid or classified orders and order accounting records are retained and reported as retained to prevent payment replay and for tax/accounting obligations.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</p>';
		wp_add_privacy_policy_content( __( 'Zorvanx Payment Gateway for USDT and WooCommerce', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), wp_kses_post( $content ) );
	}
);

/**
 * Orders belonging to an email address (billing email or account email).
 *
 * @param string $email Email.
 * @return array<int,WC_Order>
 */
function usdtpay_orders_for_email( $email, $page = 1 ) {
	$orders = array();
	if ( ! function_exists( 'wc_get_orders' ) || ! is_string( $email ) || '' === $email ) {
		return $orders;
	}
	$found = wc_get_orders(
		array(
			'limit'         => 100,
			'page'          => max( 1, (int) $page ),
			'billing_email' => $email,
			'payment_method' => 'usdtpay',
			'return'        => 'objects',
		)
	);
	foreach ( (array) $found as $order ) {
		if ( is_object( $order ) ) {
			$orders[ (int) $order->get_id() ] = $order;
		}
	}
	$user = function_exists( 'get_user_by' ) ? get_user_by( 'email', $email ) : false;
	if ( $user ) {
		$found = wc_get_orders(
			array(
				'limit'          => 100,
				'page'           => max( 1, (int) $page ),
				'customer_id'    => (int) $user->ID,
				'payment_method' => 'usdtpay',
				'return'         => 'objects',
			)
		);
		foreach ( (array) $found as $order ) {
			if ( is_object( $order ) ) {
				$orders[ (int) $order->get_id() ] = $order;
			}
		}
	}
	return array_values( $orders );
}

add_filter(
	'wp_privacy_personal_data_exporters',
	static function ( $exporters ) {
		$exporters['usdtpay'] = array(
			'exporter_friendly_name' => __( 'Zorvanx Payment Gateway for USDT payments', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'callback'               => 'usdtpay_privacy_export',
		);
		return $exporters;
	}
);

/**
 * Personal-data exporter callback.
 *
 * @param string $email Email.
 * @param int    $page  Page.
 * @return array
 */
function usdtpay_privacy_export( $email, $page = 1 ) {
	// Every stored payment-evidence key except secrets: test-token hash
	// and transient key are never exported.
	$keys = array(
		'_usdtpay_network', '_usdtpay_address', '_usdtpay_expected_amount', '_usdtpay_status',
		'_usdtpay_txid', '_usdtpay_detected_network', '_usdtpay_detected_txid',
		'_usdtpay_detected_received_base_units', '_usdtpay_detected_all',
		'_usdtpay_detected_confirmations', '_usdtpay_detected_required_confirmations',
		'_usdtpay_partial_payments', '_usdtpay_partials_total_base_units',
		'_usdtpay_accepted_partial_total', '_usdtpay_remaining_amount',
		'_usdtpay_remaining_accepted_at',
		'_usdtpay_txids_seen', '_usdtpay_last_submitted_txid',
		'_usdtpay_follow_txid', '_usdtpay_follow_since',
		'_usdtpay_follow_retired_txid', '_usdtpay_follow_retired_at',
		'_usdtpay_received_base_units', '_usdtpay_paid_at',
		'_usdtpay_expires_at', '_usdtpay_review_reason',
		'_usdtpay_classified_at', '_usdtpay_first_classified_at',
		'_usdtpay_ton_comment', '_usdtpay_wrongnet_amount_mismatch',
		'_usdtpay_wrongnet_checked', '_usdtpay_second_payments',
		'_usdtpay_claim_retry', '_usdtpay_sweep_pending',
		'_usdtpay_completion_pending', '_usdtpay_completion_txid',
		'_usdtpay_completion_attempts', '_usdtpay_final_status_pending',
		'_usdtpay_accept_reason', '_usdtpay_accept_by', '_usdtpay_accept_at',
		'_usdtpay_accept_received_amount', '_usdtpay_accept_network',
		'_usdtpay_accept_no_payment',
		'_usdtpay_refund_txid', '_usdtpay_refund_amount', '_usdtpay_refund_network',
		'_usdtpay_refund_address', '_usdtpay_refund_at', '_usdtpay_refund_by',
		'_usdtpay_refund_records', '_usdtpay_refund_verified',
		'_usdtpay_refund_status_pending',
		'_usdtpay_test', '_usdtpay_confirmations', '_usdtpay_required_confirmations',
		'_usdtpay_last_check', '_usdtpay_last_dissent', '_usdtpay_check_attempts',
		'_usdtpay_next_check_at', '_usdtpay_notes_sent',
		'_usdtpay_snapshot_created_at', '_usdtpay_created_at', '_usdtpay_snapshot_at',
		'_usdtpay_base_amount', '_usdtpay_suffix', '_usdtpay_amount_suffix',
		'_usdtpay_adjustment', '_usdtpay_adjustment_type', '_usdtpay_adjustment_value',
		'_usdtpay_contract', '_usdtpay_decimals', '_usdtpay_issuer',
		'_usdtpay_reservation_conflict',
		'_usdtpay_refund_archived_txids', '_usdtpay_refund_archived_total',
		'_usdtpay_refund_archived_count', '_usdtpay_refund_archived_voided_total',
		'_usdtpay_refund_archived_voided_count', '_usdtpay_refund_external_funds',
		'_usdtpay_follow_payments', '_usdtpay_follow_network', '_usdtpay_follow_attempts',
		'_usdtpay_remaining_network', '_usdtpay_remaining_address',
		'_usdtpay_remaining_reserve_conflict',
		'_usdtpay_wrongnet_unsettled', '_usdtpay_second_pending',
		'_usdtpay_final_status_attempts', '_usdtpay_partial_archived_txids',
		'_usdtpay_accept_included_txids',
		);
	$data = array();
	$orders = usdtpay_orders_for_email( $email, $page );
	foreach ( $orders as $order ) {
		$items = array();
		foreach ( $keys as $key ) {
			$value = $order->get_meta( $key );
			if ( '' !== $value && null !== $value && array() !== $value ) {
				$exported = is_scalar( $value ) ? (string) $value : wp_json_encode( $value );
				// A legacy/cloned test token in evidence meta is a secret,
				// never exported in clear.
				$exported = preg_replace( '/\btest_[A-Za-z0-9_-]{8,}\b/i', '(test token)', (string) $exported );
				$items[] = array(
					'name'  => $key,
					'value' => $exported,
				);
			}
		}
		// Reservation + anti-replay ledger rows for this order.
		global $wpdb;
		if ( isset( $wpdb ) && is_object( $wpdb ) ) {
			$reserve_table = usdtpay_reservation_table_name();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- privacy export of own table.
			$reservations = $wpdb->get_results( $wpdb->prepare( "SELECT network, amount_key, expires_at, created_at FROM {$reserve_table} WHERE order_id = %d", (int) $order->get_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
			if ( is_array( $reservations ) && array() !== $reservations ) {
				$items[] = array( 'name' => 'amount_reservations', 'value' => wp_json_encode( $reservations ) );
			}
			$ledger_table = usdtpay_table_name();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- privacy export of own table.
			$claims = $wpdb->get_results( $wpdb->prepare( "SELECT network, txid, created_at FROM {$ledger_table} WHERE order_id = %d", (int) $order->get_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
			if ( is_array( $claims ) && array() !== $claims ) {
				$items[] = array( 'name' => 'anti_replay_claims', 'value' => wp_json_encode( $claims ) );
			}
		}
		if ( array() !== $items ) {
			$data[] = array(
				'group_id'    => 'usdtpay-orders',
				'group_label' => __( 'Zorvanx Payment Gateway for USDT payments', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'item_id'     => 'usdtpay-order-' . $order->get_id(),
				'data'        => $items,
			);
		}
	}
	return array( 'data' => $data, 'done' => count( $orders ) < 100 );
}

add_filter(
	'wp_privacy_personal_data_erasers',
	static function ( $erasers ) {
		$erasers['usdtpay'] = array(
			'eraser_friendly_name' => __( 'Zorvanx Payment Gateway for USDT payments', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'callback'             => 'usdtpay_privacy_erase',
		);
		return $erasers;
	}
);

/**
 * Personal-data eraser callback: removes identifiers not needed for
 * anti-replay/accounting; TXID claims and payment records are retained
 * and reported as such.
 *
 * @param string $email Email.
 * @param int    $page  Page.
 * @return array
 */
function usdtpay_privacy_erase( $email, $page = 1 ) {
	$removed  = false;
	$retained = false;
	$orders   = usdtpay_orders_for_email( $email, $page );
	foreach ( $orders as $order ) {
		// Plaintext test-token transient dies with its meta.
		$transient_key = usdtpay_scalar_string( $order->get_meta( '_usdtpay_test_token_transient' ) );
		if ( '' !== $transient_key ) {
			usdtpay_delete_test_token_transients( $transient_key );
			$removed = true;
		}
		foreach ( array(
			'_usdtpay_test_token_hash', '_usdtpay_test_token_expires',
			'_usdtpay_test_token_transient', '_usdtpay_test_epoch',
			'_usdtpay_test_snapshot_epoch', '_usdtpay_test_token_epoch',
			'_usdtpay_test_mint_epoch', '_usdtpay_test_mint_count',
			// Evidence (last submitted, wrong-network mismatch, follow
			// queue) is RETAINED and declared below, never deleted:
			// it is anti-replay / anti-double-refund proof.
			// Completion markers die with erasure: a vetoed test order
			// must not complete by cron after its data was erased.
			'_usdtpay_completion_pending', '_usdtpay_completion_marker', '_usdtpay_completion_bound',
			'_usdtpay_test_completion_seed', '_usdtpay_test_completion_epoch',
			'_usdtpay_final_status_pending',
		) as $key ) {
			if ( '' !== usdtpay_scalar_string( $order->get_meta( $key ) ) ) {
				$order->delete_meta_data( $key );
				$removed = true;
			}
		}
		$order->save();
		// Any remaining payment evidence is retained for anti-replay /
		// accounting and must be reported, not only a primary TXID.
		foreach ( array(
			'_usdtpay_txid', '_usdtpay_detected_txid', '_usdtpay_detected_all',
			'_usdtpay_partial_payments', '_usdtpay_partials_total_base_units',
			'_usdtpay_accepted_partial_total', '_usdtpay_remaining_amount',
			'_usdtpay_refund_txid', '_usdtpay_refund_records', '_usdtpay_accept_received_amount',
			'_usdtpay_second_payments', '_usdtpay_txids_seen',
			'_usdtpay_completion_txid', '_usdtpay_claim_retry',
			'_usdtpay_sweep_pending', '_usdtpay_follow_retired_txid',
			'_usdtpay_received_base_units', '_usdtpay_paid_at',
			'_usdtpay_refund_archived_txids', '_usdtpay_refund_archived_total',
			'_usdtpay_refund_archived_count', '_usdtpay_refund_archived_voided_total',
			'_usdtpay_refund_archived_voided_count', '_usdtpay_refund_external_funds',
			'_usdtpay_follow_payments', '_usdtpay_follow_network', '_usdtpay_follow_attempts',
			'_usdtpay_follow_txid', '_usdtpay_follow_since',
			'_usdtpay_remaining_network', '_usdtpay_remaining_address',
		'_usdtpay_remaining_reserve_conflict',
			'_usdtpay_last_submitted_txid', '_usdtpay_wrongnet_amount_mismatch',
			'_usdtpay_wrongnet_unsettled', '_usdtpay_partial_archived_txids',
			'_usdtpay_accept_included_txids',
		) as $key ) {
			$value = $order->get_meta( $key );
			$scalar = is_array( $value ) ? wp_json_encode( $value ) : usdtpay_scalar_string( $value );
			if ( '' !== $scalar && '[]' !== $scalar && '0' !== $scalar ) {
				$retained = true;
			}
		}
		global $wpdb;
		if ( isset( $wpdb ) && is_object( $wpdb ) ) {
			$ledger_table = usdtpay_table_name();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- privacy eraser retention check.
			$claim_count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$ledger_table} WHERE order_id = %d", (int) $order->get_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
			if ( (int) $claim_count > 0 ) {
				$retained = true;
			}
			// Reservation row: erased for orders with no payment
			// evidence; retained (and reported) for paid/classified.
			$reserve_table = usdtpay_reservation_table_name();
			if ( usdtpay_order_is_paid( $order )
				|| in_array( (string) $order->get_meta( '_usdtpay_status' ), array( 'confirming', 'underpaid', 'overpaid', 'wrong_network', 'wrong_network_pending', 'needs_review' ), true ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- privacy eraser retention check.
				$res_count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$reserve_table} WHERE order_id = %d", (int) $order->get_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
				if ( (int) $res_count > 0 ) {
					$retained = true;
				}
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- privacy eraser, own table.
				$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$reserve_table} WHERE order_id = %d", (int) $order->get_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
				if ( (int) $deleted > 0 ) {
					$removed = true;
				}
			}
		}
		// Mint-audit entries for this order carry no customer data, but
		// they link order+admin; drop them on erasure.
		$audit = get_option( 'usdtpay_test_mint_audit', array() );
		if ( is_array( $audit ) && array() !== $audit ) {
			$filtered = array_values( array_filter(
				$audit,
				static function ( $entry ) use ( $order ) {
					return ! is_array( $entry ) || (int) ( $entry['order_id'] ?? 0 ) !== (int) $order->get_id();
				}
			) );
			if ( count( $filtered ) !== count( $audit ) ) {
				update_option( 'usdtpay_test_mint_audit', $filtered, false );
				$removed = true;
			}
		}
	}
	return array(
		'items_removed'  => $removed,
		'items_retained' => $retained,
		'messages'       => $retained
			? array( __( 'USDT transaction IDs, anti-replay claims, detected/partial/refund records and amount reservations on your orders were retained: they are public blockchain/accounting data needed to prevent one payment paying two orders and for tax/accounting obligations.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) )
			: array(),
		// Honest pagination: more pages may hold more orders.
		'done'           => count( $orders ) < 100,
	);
}

/**
 * Declare HPOS and Blocks compatibility.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

/**
 * Register the settings-change alert hooks early, without instantiating
 * the gateway (or WooCommerce).
 *
 * The detailed admin alert for sensitive settings changes must also fire
 * when the option changes in a request that never builds the gateway:
 * the address importer (admin-post), the test-mode auto-expire
 * (init/cron), WP-CLI or other code. plugins_loaded is after every
 * plugin file (so WooCommerce's autoloader can resolve
 * WC_Payment_Gateway when Woo is active) and before init/admin-post/
 * cron events. Only the class definitions are loaded; nothing is
 * instantiated and no gateway settings are read. If WooCommerce is
 * inactive the class does not resolve and nothing is loaded (this
 * plugin requires WooCommerce anyway). Registration is static and
 * idempotent, so the gateway constructor calling it again later in the
 * same request does not duplicate the hooks or the email.
 */
function usdtpay_register_settings_alert_hooks() {
	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		return;
	}
	require_once USDTPAY_PLUGIN_DIR . 'includes/class-usdtpay-gateway.php';
	USDTPay_Gateway::register_settings_alert_hooks();
}
add_action( 'plugins_loaded', 'usdtpay_register_settings_alert_hooks', 1 );

/**
 * Register the gateway once WooCommerce is loaded.
 *
 * @param array $gateways Existing gateways.
 * @return array
 */
function usdtpay_register_gateway( $gateways ) {
	if ( class_exists( 'WC_Payment_Gateway' ) ) {
		require_once USDTPAY_PLUGIN_DIR . 'includes/class-usdtpay-gateway.php';
		$gateways[] = 'USDTPay_Gateway';
	}
	return $gateways;
}
add_filter( 'woocommerce_payment_gateways', 'usdtpay_register_gateway' );

/**
 * "Settings" link on the Plugins screen, straight to the gateway
 * settings (WooCommerce > Settings > Payments > Zorvanx Payment Gateway for USDT).
 *
 * @param array $links Existing action links.
 * @return array
 */
function usdtpay_plugin_action_links( $links ) {
	if ( ! is_array( $links ) ) {
		$links = array();
	}
	if ( function_exists( 'admin_url' ) ) {
		$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=usdtpay' ) ) . '">'
			. esc_html__( 'Settings', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</a>';
	}
	return $links;
}
if ( function_exists( 'plugin_basename' ) ) {
	add_filter( 'plugin_action_links_' . plugin_basename( USDTPAY_PLUGIN_FILE ), 'usdtpay_plugin_action_links' );
}

/**
 * Register the Checkout Blocks payment method.
 */
add_action(
	'woocommerce_blocks_payment_method_type_registration',
	static function ( $registry ) {
		require_once USDTPAY_PLUGIN_DIR . 'includes/class-usdtpay-blocks.php';
		$registry->register( new USDTPay_Blocks() );
	}
);

/**
 * Capture the network chosen in Checkout Blocks payment data.
 *
 * Only into an order with NO snapshot yet (no address/amount), only a
 * configured network, only when the order's method is usdtpay (or not
 * set yet on a draft) and the gateway is enabled. A complete snapshot
 * is never rewritten here; process_payment resumes it unchanged.
 *
 * @param object $context Payment context (order + payment data).
 */
add_action(
	'woocommerce_rest_checkout_process_payment_with_context',
	static function ( $context ) {
		if ( ! is_object( $context ) || empty( $context->order ) || ! is_object( $context->order )
			|| 'usdtpay' !== usdtpay_scalar_string( isset( $context->payment_method ) ? $context->payment_method : '' ) ) {
			return;
		}
		$data = isset( $context->payment_data ) && is_array( $context->payment_data ) ? $context->payment_data : array();
		if ( ! isset( $data['usdtpay_network'] ) || ! is_string( $data['usdtpay_network'] ) ) {
			return; // Absent/non-string choice: capture nothing, poison nothing.
		}
		// Same strict rule as classic checkout: trim + lowercase +
		// exact id, never sanitize_key repair ('ton!' must not become
		// 'ton' in persisted meta), and only networks offered for new
		// orders (for_new: e.g. no Solana sale on 32-bit PHP).
		$network = strtolower( trim( $data['usdtpay_network'] ) );
		if ( 1 !== preg_match( '/^[a-z0-9_]+$/', $network ) ) {
			return;
		}
		$configured = usdtpay_configured_networks();
		$gateway = usdtpay_gateway();
		if ( $gateway && method_exists( $gateway, 'configured_networks' ) ) {
			$for_new = $gateway->configured_networks( true );
			if ( is_array( $for_new ) ) {
				$configured = $for_new;
			}
		}
		if ( ! isset( $configured[ $network ] )
			|| 'yes' !== usdtpay_scalar_string( usdtpay_gateway_option( 'enabled', 'no' ) ) ) {
			return; // Unconfigured network / disabled gateway: never persist.
		}
		$order    = $context->order;
		$order_id = (int) $order->get_id();
		if ( ! usdtpay_acquire_lock( 'usdtpay_o_' . $order_id, 2 ) ) {
			return;
		}
		try {
			$fresh  = usdtpay_fresh_order( $order_id, $order );
			$method = (string) $fresh->get_payment_method();
			if ( ( '' !== $method && 'usdtpay' !== $method )
				|| usdtpay_order_is_paid( $fresh )
				|| ! in_array( $fresh->get_status(), array( 'pending', 'on-hold', 'checkout-draft' ), true )
				|| '' !== (string) $fresh->get_meta( '_usdtpay_txid' )
				|| '' !== (string) $fresh->get_meta( '_usdtpay_detected_txid' )
				|| '' !== trim( (string) $fresh->get_meta( '_usdtpay_address' ) )
				|| '' !== trim( (string) $fresh->get_meta( '_usdtpay_expected_amount' ) )
				|| '' !== trim( (string) $fresh->get_meta( '_usdtpay_base_amount' ) )
				|| '' !== trim( (string) $fresh->get_meta( '_usdtpay_expires_at' ) )
				|| in_array( (string) $fresh->get_meta( '_usdtpay_status' ), array( 'confirming', 'underpaid', 'overpaid', 'wrong_network', 'wrong_network_pending', 'needs_review', 'wrong_recipient', 'no_usdt', 'failed', 'expired' ), true ) ) {
				return; // Snapshot/attempt exists: never rewrite it.
			}
			$fresh->update_meta_data( '_usdtpay_network', $network );
			// Checkout-terms fingerprint captured with the choice:
			// process_payment rejects a fresh snapshot when the
			// terms changed since render (stale Blocks form).
			$fingerprint = isset( $data['usdtpay_config_fingerprint'] ) && is_string( $data['usdtpay_config_fingerprint'] )
				? strtolower( trim( $data['usdtpay_config_fingerprint'] ) ) : '';
			if ( 1 === preg_match( '/^[0-9a-f]{64}$/', $fingerprint ) ) {
				$fresh->update_meta_data( '_usdtpay_config_fingerprint', $fingerprint );
			} else {
				$fresh->delete_meta_data( '_usdtpay_config_fingerprint' );
			}
			$fresh->save();
			if ( $fresh !== $order ) {
				$order->update_meta_data( '_usdtpay_network', $network );
				if ( 1 === preg_match( '/^[0-9a-f]{64}$/', $fingerprint ) ) {
					$order->update_meta_data( '_usdtpay_config_fingerprint', $fingerprint );
				}
			}
		} finally {
			usdtpay_release_lock( 'usdtpay_o_' . $order_id );
		}
	}
);

/* -------------------------------------------------------------------------
 * Anti-replay claims (owner-aware)
 * ---------------------------------------------------------------------- */

/**
 * Order id that claimed a TXID, or 0 when unclaimed.
 *
 * @param string $network Network key.
 * @param string $txid    Normalized txid.
 * @return int
 */
function usdtpay_claim_owner( $network, $txid ) {
	global $wpdb;
	$table = usdtpay_table_name();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom anti-replay table, prepared query.
	$owner = $wpdb->get_var( $wpdb->prepare( "SELECT order_id FROM {$table} WHERE network = %s AND txid = %s", (string) $network, (string) $txid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
	return null === $owner ? 0 : (int) $owner;
}

/**
 * Claim a TXID for an order, distinguishing the outcomes.
 *
 * @param string $network  Network key.
 * @param string $txid     Normalized txid.
 * @param int    $order_id Order id.
 * @return string 'inserted'|'owned' (already this order's: safe retry)|
 *                'replay' (another order's)|'error' (table/DB failure)
 */
function usdtpay_claim_txid_detailed( $network, $txid, $order_id, $retry_after_install = true ) {
	global $wpdb;
	$network  = (string) $network;
	$txid     = (string) $txid;
	$order_id = (int) $order_id;
	if ( '' === $network || '' === $txid || strlen( $txid ) > USDTPAY_MAX_TXID_LENGTH || $order_id <= 0 ) {
		return 'error';
	}
	// A known-broken schema (prefix unique index, ci collation, no
	// AUTO_INCREMENT) fails closed: claiming through it could fuse
	// distinct Solana signatures or seal a one-claim store. Self-heal
	// once per backoff window, then refuse until repaired.
	$schema_error = (string) get_option( 'usdtpay_schema_error', '' );
	if ( '' !== $schema_error
		&& ! in_array( $schema_error, array( 'rate table unavailable', 'reservation table unavailable' ), true ) ) {
		// No DDL in the client path: init/cron self-heal repairs.
		return 'error';
	}
	$table = usdtpay_table_name();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom anti-replay table, prepared query.
	$inserted = $wpdb->query(
		$wpdb->prepare(
			"INSERT IGNORE INTO {$table} (network, txid, order_id, created_at) VALUES (%s, %s, %d, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
			$network,
			$txid,
			$order_id,
			current_time( 'mysql', true )
		)
	);
	if ( 1 === (int) $inserted ) {
		return 'inserted';
	}
	if ( false === $inserted ) {
		if ( '' === (string) get_option( 'usdtpay_schema_error', '' ) ) {
			update_option( 'usdtpay_schema_error', 'claim table unavailable', false );
		}
		return 'error';
	}
	$owner = usdtpay_claim_owner( $network, $txid );
	if ( $owner === $order_id ) {
		return 'owned';
	}
	return 0 !== $owner ? 'replay' : 'error';
}

/**
 * Claim a TXID for an order. True when inserted or already owned by this
 * same order (idempotent retry after a crash between claim and
 * payment_complete); false on replay by another order or DB error.
 *
 * @param string $network  Network key.
 * @param string $txid     Normalized txid.
 * @param int    $order_id Order id.
 * @return bool
 */
function usdtpay_claim_txid( $network, $txid, $order_id ) {
	return in_array( usdtpay_claim_txid_detailed( $network, $txid, $order_id ), array( 'inserted', 'owned' ), true );
}

function usdtpay_claim_retry_entries( $order ) {
	$raw = usdtpay_meta_list( $order, '_usdtpay_claim_retry' );
	if ( isset( $raw['network'], $raw['txid'] ) ) {
		return array( $raw ); // Legacy single-entry format.
	}
	$entries = array();
	foreach ( $raw as $entry ) {
		if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'] )
			&& '' !== (string) $entry['txid'] ) {
			$entries[] = $entry;
		}
	}
	return $entries;
}

/**
 * Queue a failed claim for cron retry (list, deduped by network+TXID,
 * capped): two distinct exact payments with claim errors must both
 * survive. The retry is actionable by itself: cron prioritises this
 * meta and re-runs full verification (never claims without
 * re-verifying on-chain). Caller saves the order.
 *
 * @param WC_Order $order   Order.
 * @param string   $network Network of the claim.
 * @param string   $txid    Normalized txid.
 */
function usdtpay_queue_claim_retry( $order, $network, $txid ) {
	$entries  = usdtpay_claim_retry_entries( $order );
	$attempts = 0;
	$found    = false;
	foreach ( $entries as $i => $entry ) {
		if ( $entry['network'] === $network && $entry['txid'] === $txid ) {
			$attempts = isset( $entry['attempts'] ) ? (int) $entry['attempts'] : 0;
			$entries[ $i ]['attempts'] = $attempts + 1;
			// Age cap runs from the FIRST queueing, never refreshed by
			// re-queueing, or a perpetually failing claim never retires.
			if ( empty( $entries[ $i ]['at'] ) ) {
				$entries[ $i ]['at'] = time();
			}
			$found = true;
		}
	}
	if ( ! $found ) {
		$entries[] = array(
			'network'  => $network,
			'txid'     => $txid,
			'at'       => time(),
			'attempts' => 1,
		);
		$attempts = 0;
	}
	if ( count( $entries ) > 8 ) {
		// Cap: keep the least-attempted / oldest entries (most likely
		// genuine), never grow meta without bound.
		usort(
			$entries,
			static function ( $a, $b ) {
				$by_attempts = (int) ( $a['attempts'] ?? 0 ) <=> (int) ( $b['attempts'] ?? 0 );
				return 0 !== $by_attempts ? $by_attempts
					: (int) ( $a['at'] ?? 0 ) <=> (int) ( $b['at'] ?? 0 );
			}
		);
		$entries = array_slice( $entries, 0, 8 );
	}
	usdtpay_set_meta_list( $order, '_usdtpay_claim_retry', $entries, 8 );
	$order->update_meta_data( '_usdtpay_last_submitted_txid', $txid );
	$order->update_meta_data(
		'_usdtpay_next_check_at',
		time() + min( 6 * HOUR_IN_SECONDS, 15 * MINUTE_IN_SECONDS * ( 2 ** min( $attempts, 5 ) ) )
	);
}

/**
 * Clear one queued claim retry pair once it claimed/replayed/settled.
 * Caller saves the order.
 *
 * @param WC_Order $order   Order.
 * @param string   $network Network of the claim.
 * @param string   $txid    Normalized txid.
 */
function usdtpay_clear_claim_retry( $order, $network, $txid ) {
	$entries = array_values( array_filter(
		usdtpay_claim_retry_entries( $order ),
		static function ( $entry ) use ( $network, $txid ) {
			return ! ( $entry['network'] === $network && $entry['txid'] === $txid );
		}
	) );
	if ( array() === $entries ) {
		$order->delete_meta_data( '_usdtpay_claim_retry' );
	} else {
		usdtpay_set_meta_list( $order, '_usdtpay_claim_retry', $entries, 8 );
	}
}

/**
 * Displaced-primary follow-up TXID, if any.
 *
 * When an admin accepts an order with another TXID (or with no
 * on-chain payment) while an unverified stored TXID exists, that
 * stored TXID is displaced: it did not pay the order, but it may
 * still turn out to be a real exact payment for it. It stays in
 * follow-up under this explicit marker so cron keeps verifying it
 * as a possible second payment and claims it if it settles exact.
 * The marker is needed because last_submitted alone cannot express
 * it: after a no-payment acceptance the primary meta is restored to
 * the displaced TXID, so last === primary, which the paid-order
 * cron branch rightly treats as "the payment that paid the order".
 *
 * @param WC_Order $order Order.
 * @return string
 */
function usdtpay_follow_txid( $order ) {
	return trim( (string) $order->get_meta( '_usdtpay_follow_txid' ) );
}

/**
 * Whether a normalized TXID is this order's displaced primary in
 * follow-up. Also recognises the pre-marker legacy signature of a
 * no-payment acceptance (accept_no_payment + primary restored +
 * last === primary + a scheduled next check), so orders accepted
 * before the marker existed are picked up and adopted.
 *
 * @param WC_Order $order      Order.
 * @param string   $network    Order network.
 * @param string   $normalized Normalized submitted txid.
 * @return bool
 */
function usdtpay_is_follow_txid( $order, $network, $normalized ) {
	if ( '' === $normalized ) {
		return false;
	}
	// Queue-aware (zone D writes _usdtpay_follow_payments; the
	// singular marker is only its head): any queued entry counts,
	// on its real network or by raw TXID equality (same hash on
	// another EVM network, or a format the order network cannot
	// normalize but the sweep can).
	foreach ( usdtpay_follow_payments( $order ) as $entry ) {
		$entry_normalized = USDTPay_Validator::normalize_txid( $entry['txid'], $entry['network'] );
		if ( $normalized === ( '' !== $entry_normalized ? $entry_normalized : $entry['txid'] )
			|| strtolower( $normalized ) === strtolower( $entry['txid'] ) ) {
			return true;
		}
	}
	$follow = usdtpay_follow_txid( $order );
	if ( '' !== $follow ) {
		$follow_normalized = USDTPay_Validator::normalize_txid( $follow, $network );
		return $normalized === ( '' !== $follow_normalized ? $follow_normalized : $follow );
	}
	return '1' === (string) $order->get_meta( '_usdtpay_accept_no_payment' )
		&& $normalized === (string) $order->get_meta( '_usdtpay_txid' )
		&& $normalized === (string) $order->get_meta( '_usdtpay_last_submitted_txid' )
		&& (int) $order->get_meta( '_usdtpay_next_check_at' ) > 0;
}

/**
 * Follow-up queue entries: zone D's _usdtpay_follow_payments list
 * plus the legacy singular marker when it is not already queued.
 * Normalized and deduplicated by network|txid.
 *
 * @param WC_Order $order Order.
 * @return array<int,array{network:string,txid:string,kind:string,amount:string,at:int}>
 */
function usdtpay_follow_payments( $order ) {
	$entries = array();
	$seen    = array();
	$push    = static function ( $network, $txid, $kind, $amount, $at, $allow_unknown_network = false, $attempts = 0, $first_attempt_at = 0, $state = '' ) use ( &$entries, &$seen ) {
		if ( ! is_string( $network )
			|| ( null === USDTPay_Networks::get( $network ) && ! $allow_unknown_network ) ) {
			return;
		}
		$normalized = null !== USDTPay_Networks::get( $network )
			? USDTPay_Validator::normalize_txid( (string) $txid, $network )
			: trim( (string) $txid );
		if ( '' === $normalized ) {
			return;
		}
		$key = $network . '|' . strtolower( $normalized );
		if ( isset( $seen[ $key ] ) ) {
			// Duplicate identity: merge budgets, never reset them.
			$i = $seen[ $key ];
			$entries[ $i ]['attempts'] = max( (int) $entries[ $i ]['attempts'], (int) $attempts );
			$firsts = array_filter( array( (int) $entries[ $i ]['first_attempt_at'], (int) $first_attempt_at ) );
			$entries[ $i ]['first_attempt_at'] = array() !== $firsts ? min( $firsts ) : 0;
			$ats = array_filter( array( (int) $entries[ $i ]['at'], (int) $at ) );
			$entries[ $i ]['at'] = array() !== $ats ? min( $ats ) : 0;
			if ( '' === $entries[ $i ]['amount'] && is_scalar( $amount ) ) {
				$entries[ $i ]['amount'] = (string) $amount;
			}
			return;
		}
		$seen[ $key ] = count( $entries );
		$entries[]    = array(
			'network' => $network,
			'txid'    => $normalized,
			'kind'    => is_string( $kind ) && '' !== $kind ? $kind : 'follow',
			'amount'  => is_scalar( $amount ) ? (string) $amount : '',
			'at'      => (int) $at,
			'attempts' => max( 0, (int) $attempts ),
			'first_attempt_at' => max( 0, (int) $first_attempt_at ),
			'state'   => is_string( $state ) ? $state : '',
		);
	};
	foreach ( usdtpay_meta_list( $order, '_usdtpay_follow_payments' ) as $entry ) {
		if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'] ) ) {
			$push(
				$entry['network'],
				$entry['txid'],
				isset( $entry['kind'] ) ? $entry['kind'] : 'follow',
				isset( $entry['amount'] ) ? $entry['amount'] : '',
				isset( $entry['at'] ) ? $entry['at'] : 0,
				false,
				isset( $entry['attempts'] ) ? (int) $entry['attempts'] : 0,
				isset( $entry['first_attempt_at'] ) ? (int) $entry['first_attempt_at'] : 0,
				isset( $entry['state'] ) && is_string( $entry['state'] ) ? $entry['state'] : ''
			);
		}
	}
	$follow = usdtpay_follow_txid( $order );
	if ( '' !== $follow ) {
		$follow_network = trim( (string) $order->get_meta( '_usdtpay_follow_network' ) );
		if ( null === USDTPay_Networks::get( $follow_network ) ) {
			$follow_network = (string) $order->get_meta( '_usdtpay_network' );
		}
		// Legacy singular marker with no known network (pre-queue
		// orders): keep it raw so cron still follows it; phase A
		// resolves it against the order/sweep as before.
		$push(
			$follow_network,
			$follow,
			'follow',
			'',
			(int) $order->get_meta( '_usdtpay_follow_since' ),
			true,
			(int) $order->get_meta( '_usdtpay_follow_attempts' ),
			(int) $order->get_meta( '_usdtpay_follow_since' )
		);
	}
	return $entries;
}

/**
 * End follow-up for one queued entry (or all when no TXID given):
 * claimed final, replayed elsewhere or definitively not a payment
 * for this order. Remaining queue entries stay followed and the
 * singular marker advances to the next entry. Caller saves.
 *
 * @param WC_Order    $order   Order.
 * @param string|null $network Entry network (null = any).
 * @param string|null $txid    Entry TXID (null = clear all).
 */
function usdtpay_clear_follow_txid( $order, $network = null, $txid = null ) {
	if ( null === $txid || '' === (string) $txid ) {
		$order->delete_meta_data( '_usdtpay_follow_payments' );
		$order->delete_meta_data( '_usdtpay_follow_txid' );
		$order->delete_meta_data( '_usdtpay_follow_network' );
		$order->delete_meta_data( '_usdtpay_follow_since' );
		$order->delete_meta_data( '_usdtpay_follow_attempts' );
		return;
	}
	$remaining = array();
	foreach ( usdtpay_follow_payments( $order ) as $entry ) {
		$match = strtolower( $entry['txid'] ) === strtolower( (string) $txid )
			&& ( null === $network || '' === (string) $network || $entry['network'] === $network );
		if ( ! $match ) {
			$remaining[] = $entry;
		}
	}
	if ( array() === $remaining ) {
		$order->delete_meta_data( '_usdtpay_follow_payments' );
		$order->delete_meta_data( '_usdtpay_follow_txid' );
		$order->delete_meta_data( '_usdtpay_follow_network' );
		$order->delete_meta_data( '_usdtpay_follow_since' );
		$order->delete_meta_data( '_usdtpay_follow_attempts' );
		return;
	}
	usdtpay_set_meta_list( $order, '_usdtpay_follow_payments', $remaining, 32 );
	$order->update_meta_data( '_usdtpay_follow_txid', $remaining[0]['txid'] );
	$order->update_meta_data( '_usdtpay_follow_network', $remaining[0]['network'] );
	$order->update_meta_data(
		'_usdtpay_follow_since',
		$remaining[0]['at'] > 0 ? $remaining[0]['at'] : time()
	);
	// Scalar attempts mirror the new head's own budget (preserved
	// per entry), never a reset that re-arms its retire cap.
	$order->update_meta_data( '_usdtpay_follow_attempts', (int) ( $remaining[0]['attempts'] ?? 0 ) );
	if ( ! empty( $remaining[0]['first_attempt_at'] ) ) {
		$order->update_meta_data( '_usdtpay_follow_since', (int) $remaining[0]['first_attempt_at'] );
	}
}

/**
 * Retire an expired follow-up: marker cleared, evidence conserved in
 * history/detected plus a retired marker for reconciliation.
 * Caller saves.
 *
 * @param WC_Order $order Order.
 */
function usdtpay_retire_follow_txid( $order, $network = null, $txid = null ) {
	$follow = null !== $txid && '' !== (string) $txid ? (string) $txid : usdtpay_follow_txid( $order );
	if ( '' !== $follow ) {
		$order->update_meta_data( '_usdtpay_follow_retired_txid', $follow );
		$order->update_meta_data( '_usdtpay_follow_retired_at', time() );
		usdtpay_add_note_once(
			$order,
			'follow_retired:' . $follow,
			sprintf(
				/* translators: %s: txid */
				__( 'Automatic follow-up of displaced TXID %s ended (age/attempt cap). Its record is retained for manual reconciliation; it was not claimed automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$follow
			)
		);
	}
	usdtpay_clear_follow_txid( $order, $network, $txid );
	// A remaining queue keeps its schedule; only an empty queue
	// may have its next check cleared by the cron retire branch.
	if ( array() !== usdtpay_follow_payments( $order )
		&& (int) $order->get_meta( '_usdtpay_next_check_at' ) <= 0 ) {
		$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
	}
}

/**
 * Sweep-pending entries (incomplete wrong-network sweep per TXID).
 *
 * @param WC_Order $order Order.
 * @return array<int,array>
 */
function usdtpay_sweep_pending_entries( $order ) {
	$entries = array();
	foreach ( usdtpay_meta_list( $order, '_usdtpay_sweep_pending' ) as $entry ) {
		if ( is_array( $entry ) && isset( $entry['txid'] ) && '' !== (string) $entry['txid'] ) {
			$entries[] = $entry;
		}
	}
	return $entries;
}

/**
 * Mark/clear sweep-pending for one TXID. Caller saves.
 *
 * @param WC_Order $order      Order.
 * @param string   $txid       Submitted txid (raw or normalized).
 * @param bool     $incomplete Sweep still incomplete.
 * @return int Attempts for this TXID.
 */
function usdtpay_clear_sweep_pending( $order, $txid ) {
	return usdtpay_mark_sweep_pending( $order, $txid, false );
}

function usdtpay_mark_sweep_pending( $order, $txid, $incomplete, $network = '' ) {
	$entries  = usdtpay_sweep_pending_entries( $order );
	$attempts = 0;
	$kept     = array();
	foreach ( $entries as $entry ) {
		if ( (string) $entry['txid'] === (string) $txid ) {
			$attempts = isset( $entry['attempts'] ) ? (int) $entry['attempts'] : 0;
			if ( $incomplete ) {
				$entry['attempts'] = $attempts + 1;
				$entry['at'] = isset( $entry['at'] ) && (int) $entry['at'] > 0 ? (int) $entry['at'] : time();
				if ( '' !== (string) $network ) {
					$entry['network'] = (string) $network;
				}
				$kept[] = $entry;
				$attempts = $entry['attempts'];
			}
		} else {
			$kept[] = $entry;
		}
	}
	if ( $incomplete && 0 === $attempts ) {
		$kept[] = array_filter( array( 'txid' => (string) $txid, 'network' => (string) $network, 'at' => time(), 'attempts' => 1 ) );
		$attempts = 1;
	}
	// Age/attempt cap: evidence stays in history/detected, the sweep
	// marker retires instead of burning RPC forever.
	$kept = array_values( array_filter(
		$kept,
		static function ( $entry ) {
			return (int) ( $entry['attempts'] ?? 0 ) < 30
				&& (int) ( $entry['at'] ?? 0 ) > time() - 30 * DAY_IN_SECONDS;
		}
	) );
	if ( array() === $kept ) {
		$order->delete_meta_data( '_usdtpay_sweep_pending' );
	} else {
		usdtpay_set_meta_list( $order, '_usdtpay_sweep_pending', $kept, 8 );
	}
	return $attempts;
}

/**
 * Whether a claimed-but-not-final second payment still needs cron
 * follow-up (its candidate branch requires a scheduled next check,
 * so next_check_at must not be cleared while one is pending).
 *
 * @param WC_Order $order Order.
 * @return bool
 */
function usdtpay_has_pending_second( $order ) {
	foreach ( usdtpay_meta_list( $order, '_usdtpay_second_payments' ) as $entry ) {
		if ( is_array( $entry ) && isset( $entry['state'] ) && 'pending' === $entry['state'] ) {
			return true;
		}
	}
	return false;
}

/**
 * Store second-payments list: final entries are pinned against eviction
 * (refund evidence, R5-03-10) and a scalar pending marker is synced so
 * cron collect never scans the settled archive (R5-05-3). Caller saves.
 *
 * @param WC_Order $order Order.
 * @param array    $list  Entries.
 */
function usdtpay_set_second_payments( $order, $list ) {
	$list = array_values( (array) $list );
	if ( count( $list ) > 16 ) {
		// Evict oldest non-final first; final second payments are
		// refund evidence and survive a flood of pending/failed ones.
		$overflow = count( $list ) - 16;
		$kept = array();
		foreach ( $list as $entry ) {
			$is_final = is_array( $entry ) && 'final' === ( $entry['state'] ?? '' );
			if ( $overflow > 0 && ! $is_final ) {
				$overflow--;
				continue;
			}
			$kept[] = $entry;
		}
		$list = $kept;
		if ( count( $list ) > 64 ) {
			$list = array_slice( $list, -64 );
		}
	}
	usdtpay_set_meta_list( $order, '_usdtpay_second_payments', $list, 64 );
	if ( usdtpay_has_pending_second( $order ) ) {
		$order->update_meta_data( '_usdtpay_second_pending', 1 );
	} else {
		$order->delete_meta_data( '_usdtpay_second_pending' );
	}
}

/**
 * Unsettled wrong-network exact matches (pending uncorroborated or
 * reserved by another order): explicit marker so cron keeps following
 * them until claimed/retired, instead of accidental history resumption
 * with a hidden cap (R5-03-07). Caller saves.
 *
 * @param WC_Order $order Order.
 * @return array<int,array>
 */
function usdtpay_wrongnet_unsettled_entries( $order ) {
	$entries = array();
	foreach ( usdtpay_meta_list( $order, '_usdtpay_wrongnet_unsettled' ) as $entry ) {
		if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'] ) && '' !== (string) $entry['txid'] ) {
			$entries[] = $entry;
		}
	}
	return $entries;
}

function usdtpay_mark_wrongnet_unsettled( $order, $network, $txid ) {
	$entries = usdtpay_wrongnet_unsettled_entries( $order );
	foreach ( $entries as $entry ) {
		if ( $entry['network'] === $network && $entry['txid'] === $txid ) {
			return; // Keep original at/attempts: age cap runs from first mark.
		}
	}
	$entries[] = array( 'network' => $network, 'txid' => $txid, 'at' => time(), 'attempts' => 0 );
	usdtpay_set_meta_list( $order, '_usdtpay_wrongnet_unsettled', $entries, 8 );
	if ( (int) $order->get_meta( '_usdtpay_next_check_at' ) <= time() ) {
		$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
	}
}

function usdtpay_clear_wrongnet_unsettled( $order, $network, $txid ) {
	$entries = array_values( array_filter(
		usdtpay_wrongnet_unsettled_entries( $order ),
		static function ( $entry ) use ( $network, $txid ) {
			return ! ( $entry['network'] === $network && $entry['txid'] === $txid );
		}
	) );
	if ( array() === $entries ) {
		$order->delete_meta_data( '_usdtpay_wrongnet_unsettled' );
	} else {
		usdtpay_set_meta_list( $order, '_usdtpay_wrongnet_unsettled', $entries, 8 );
	}
}

/* -------------------------------------------------------------------------
 * Rate limiting (atomic counters in a dedicated table)
 * ---------------------------------------------------------------------- */

/**
 * Hashed bucket key (keyed hash: an unsalted hash of an IP is reversible
 * by brute force over the IPv4 space; wp_salt() makes buckets opaque).
 *
 * @param string $bucket Bucket identity.
 * @return string
 */
function usdtpay_rate_bucket_key( $bucket ) {
	return function_exists( 'wp_salt' ) ? hash_hmac( 'sha256', $bucket, wp_salt() ) : hash( 'sha256', $bucket );
}

/**
 * Current hits in a bucket without incrementing, or -1 when the table
 * is unavailable (caller falls back to the transient counter).
 *
 * @param string $bucket Bucket identity.
 * @param int    $window Window start timestamp.
 * @return int
 */
function usdtpay_rate_peek( $bucket, $window ) {
	global $wpdb;
	if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
		return -1;
	}
	$table = usdtpay_rate_table_name();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom rate-limit table, prepared query.
	$hits = $wpdb->get_var( $wpdb->prepare( "SELECT hits FROM {$table} WHERE bucket_key = %s AND window_start = %d", usdtpay_rate_bucket_key( $bucket ), $window ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
	if ( null === $hits ) {
		// Missing row (0) vs missing table (-1): distinguish via error.
		return ! empty( $wpdb->last_error ) ? -1 : 0;
	}
	return (int) $hits;
}

/**
 * Atomically increment a bucket ONLY if it is below $limit. Returns
 * true when this attempt counted, false when the limit was already
 * reached, -1 when the table is unavailable.
 *
 * @param string $bucket Bucket identity.
 * @param int    $window Window start timestamp.
 * @param int    $limit  Max hits allowed in the window.
 * @return bool|int
 */
function usdtpay_rate_try_increment( $bucket, $window, $limit ) {
	global $wpdb;
	if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
		return -1;
	}
	$table = usdtpay_rate_table_name();
	$key   = usdtpay_rate_bucket_key( $bucket );
	for ( $attempt = 0; $attempt < 2; $attempt++ ) {
		// Conditional increment: the WHERE hits<limit makes the cap a
		// hard ceiling under concurrency, not a peek-then-increment race.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom rate-limit table, prepared query.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET hits = hits + 1 WHERE bucket_key = %s AND window_start = %d AND hits < %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
				$key,
				$window,
				$limit
			)
		);
		if ( false === $updated ) {
			// No DDL in the client path: init/cron self-heal repairs;
			// the atomic fallback counter serves meanwhile.
			if ( '' === (string) get_option( 'usdtpay_schema_error', '' ) ) {
				update_option( 'usdtpay_schema_error', 'rate table unavailable', false );
			}
			return -1;
		}
		if ( 1 === (int) $updated ) {
			return true;
		}
		// No row yet, or row already at/over the limit.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom rate-limit table, prepared query.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (bucket_key, window_start, hits) VALUES (%s, %d, 1)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
				$key,
				$window
			)
		);
		if ( 1 === (int) $inserted ) {
			return $limit >= 1;
		}
		if ( false === $inserted ) {
			return -1;
		}
		// Row exists but conditional update missed: at limit, or a race
		// just created it below the limit (retry the update once).
		$hits = usdtpay_rate_peek( $bucket, $window );
		if ( -1 === $hits ) {
			return -1;
		}
		if ( $hits >= $limit ) {
			return false;
		}
	}
	return false;
}

function usdtpay_rate_transient( $bucket, $window, $limit, $increment, $seed_hits = 0 ) {
	global $wpdb;
	// Atomic fallback: a CAS counter in wp_options (add_option wins
	// creation, UPDATE ... WHERE option_value=old wins increments),
	// not a racy transient read-modify-write. Transient only when no
	// options table is reachable at all.
	if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'query' ) && isset( $wpdb->options ) ) {
		$option = 'usdtpay_rate_fb_' . substr( usdtpay_rate_bucket_key( $bucket ), 0, 40 );
		for ( $try = 0; $try < 5; $try++ ) {
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $option, 'options' );
			}
			$current = get_option( $option, '' );
			$parts   = is_string( $current ) ? explode( '|', $current ) : array();
			$well_formed = is_string( $current )
				&& 1 === preg_match( '/^[0-9]+\|[0-9]+$/', $current );
			$hits    = $well_formed && (int) $parts[0] === (int) $window
				? (int) $parts[1] : 0;
			if ( $well_formed && (int) $parts[0] === (int) $window ) {
				$hits = max( $hits, (int) $seed_hits );
			} elseif ( '' === $current || false === $current || ! $well_formed ) {
				// Malformed/non-string stored value is stealable and
				// seeded with the table peek known before the fall, so
				// the window limit does not reset (R5-05-6).
				$hits = max( 0, (int) $seed_hits );
			}
			if ( ! $increment ) {
				return $hits;
			}
			if ( $hits >= $limit ) {
				return false;
			}
			$new_value = $window . '|' . ( $hits + 1 );
			if ( '' === $current || false === $current ) {
				if ( add_option( $option, $new_value, '', 'no' ) ) {
					return true;
				}
				continue;
			}
			if ( ! $well_formed ) {
				// CAS-steal the malformed value.
				$stored = is_string( $current ) ? $current : maybe_serialize( $current );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- atomic rate fallback CAS.
				$rows = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $new_value, $option, $stored ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- options table from $wpdb.
				if ( 1 === (int) $rows ) {
					return true;
				}
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- atomic rate fallback CAS.
			$rows = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $new_value, $option, $current ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- options table from $wpdb.
			if ( 1 === (int) $rows ) {
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $option, 'options' );
				}
				return true;
			}
		}
		return false; // CAS contention: fail closed this attempt.
	}
	$key      = 'usdtpay_rate_' . substr( usdtpay_rate_bucket_key( $bucket . '|' . $window ), 0, 32 );
	$attempts = (int) get_transient( $key );
	if ( ! $increment ) {
		return $attempts;
	}
	if ( $attempts >= $limit ) {
		return false;
	}
	set_transient( $key, $attempts + 1, HOUR_IN_SECONDS );
	return true;
}

/**
 * Decrement a bucket (compensation when a later layer rejects in a
 * race, so rejected attempts burn nothing in any layer).
 *
 * @param string $bucket Bucket identity.
 * @param int    $window Window start.
 * @param bool   $fallback Counter lives in the fallback store.
 */
function usdtpay_rate_decrement( $bucket, $window, $fallback = false ) {
	global $wpdb;
	if ( $fallback ) {
		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'query' ) && isset( $wpdb->options ) ) {
			$option = 'usdtpay_rate_fb_' . substr( usdtpay_rate_bucket_key( $bucket ), 0, 40 );
			for ( $try = 0; $try < 5; $try++ ) {
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $option, 'options' );
				}
				$current = get_option( $option, '' );
				$parts   = is_string( $current ) ? explode( '|', $current ) : array();
				if ( ! isset( $parts[0], $parts[1] ) || (int) $parts[0] !== (int) $window || (int) $parts[1] <= 0 ) {
					return;
				}
				$new_value = $window . '|' . ( (int) $parts[1] - 1 );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- atomic rate fallback CAS.
				$rows = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $new_value, $option, $current ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- options table from $wpdb.
				if ( 1 === (int) $rows ) {
					if ( function_exists( 'wp_cache_delete' ) ) {
						wp_cache_delete( $option, 'options' );
					}
					return;
				}
			}
		}
		return;
	}
	if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'query' ) ) {
		$table = usdtpay_rate_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom rate-limit table, prepared query.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET hits = hits - 1 WHERE bucket_key = %s AND window_start = %d AND hits > 0", usdtpay_rate_bucket_key( $bucket ), $window ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
	}
}

/**
 * Increment one bucket and return the new count, or -1 when unavailable.
 * Kept for the admin reverify limiter; the customer path uses the
 * peek/conditional pair above so rejections burn nothing.
 *
 * @param string $bucket Bucket identity.
 * @param int    $window Window start timestamp.
 * @return int
 */
function usdtpay_rate_increment( $bucket, $window ) {
	$counted = usdtpay_rate_try_increment( $bucket, $window, PHP_INT_MAX );
	if ( -1 === $counted ) {
		$counted = usdtpay_rate_transient( $bucket, $window, PHP_INT_MAX, true );
		return true === $counted ? (int) usdtpay_rate_transient( $bucket, $window, PHP_INT_MAX, false ) : -1;
	}
	$hits = usdtpay_rate_peek( $bucket, $window );
	return -1 === $hits ? -1 : $hits;
}

/**
 * Rate-limit identity for an IP: IPv4-mapped IPv6 folds to IPv4 and
 * IPv6 buckets by /64, so address rotation inside one allocation
 * cannot mint fresh buckets.
 *
 * @param string $ip Client IP.
 * @return string
 */
function usdtpay_rate_ip_key( $ip ) {
	$ip = trim( usdtpay_scalar_string( $ip ) );
	if ( 1 === preg_match( '/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $m ) ) {
		return $m[1];
	}
	$bin = inet_pton( $ip );
	if ( false !== $bin && 16 === strlen( $bin ) ) {
		// IPv4-mapped in any notation (::ffff:cb00:7101 too).
		if ( str_repeat( "\0", 10 ) === substr( $bin, 0, 10 ) && "\xff\xff" === substr( $bin, 10, 2 ) ) {
			return implode( '.', array_map( 'ord', str_split( substr( $bin, 12, 4 ) ) ) );
		}
		return 'v6:' . bin2hex( substr( $bin, 0, 8 ) ) . '/64';
	}
	return '' !== $ip ? $ip : 'unknown';
}

/**
 * Layered verification rate limit. Narrow buckets (IP+order, order, IP)
 * are peeked first; counting is compensated layer-by-layer so a race
 * rejection burns nothing anywhere, and the global bucket only ever
 * counts attempts that passed every narrow bucket. Fixed hourly
 * windows. Test-token probing and invalid-format submissions use
 * their own cheap buckets, never the verify/global ones. Once the
 * table fails inside a window, that window sticks to the atomic
 * fallback store so the effective limit never doubles.
 *
 * @param string $ip       Client IP.
 * @param int    $order_id Order id.
 * @param string $scope    verify|test|invalid.
 * @return bool True when the attempt may proceed.
 */
function usdtpay_rate_limit_allows( $ip, $order_id, $scope = 'verify' ) {
	$window = (int) floor( time() / HOUR_IN_SECONDS ) * HOUR_IN_SECONDS;
	$ip_key = usdtpay_rate_ip_key( $ip );
	if ( 'invalid' === $scope ) {
		// Cheap separate bucket: format garbage is bounded without
		// touching verify buckets or the global RPC budget.
		$narrow = array(
			'invalid_ip_order|' . $ip_key . '|' . $order_id => 20,
			'invalid_ip|' . $ip_key                         => 120,
		);
		$global_bucket = '';
		$global_limit  = 0;
	} else {
		$prefix = 'test' === $scope ? 'test_' : '';
		$narrow = array(
			$prefix . 'ip_order|' . $ip_key . '|' . $order_id => 10,
			$prefix . 'order|' . $order_id                    => 30,
			$prefix . 'ip|' . $ip_key                         => 60,
		);
		$global_bucket = $prefix . 'global';
		$global_limit  = 600;
	}
	$fallback = (int) get_option( 'usdtpay_rate_fallback_window', 0 ) === $window;
	$table_peeks = array();
	$peek = static function ( $bucket, $limit ) use ( $window, &$fallback, &$table_peeks ) {
		if ( $fallback ) {
			return usdtpay_rate_transient( $bucket, $window, $limit, false, $table_peeks[ $bucket ] ?? 0 );
		}
		$hits = usdtpay_rate_peek( $bucket, $window );
		if ( -1 === $hits ) {
			$fallback = true;
			update_option( 'usdtpay_rate_fallback_window', $window, false );
			return usdtpay_rate_transient( $bucket, $window, $limit, false, $table_peeks[ $bucket ] ?? 0 );
		}
		$table_peeks[ $bucket ] = $hits;
		return $hits;
	};
	$count = static function ( $bucket, $limit ) use ( $window, &$fallback, &$table_peeks ) {
		if ( $fallback ) {
			return array( true === usdtpay_rate_transient( $bucket, $window, $limit, true, $table_peeks[ $bucket ] ?? 0 ), true );
		}
		$counted = usdtpay_rate_try_increment( $bucket, $window, $limit );
		if ( -1 === $counted ) {
			$fallback = true;
			update_option( 'usdtpay_rate_fallback_window', $window, false );
			// Seed with the table peek from this request: hits counted
			// before the table fell mid-window are inherited, not reset.
			return array( true === usdtpay_rate_transient( $bucket, $window, $limit, true, $table_peeks[ $bucket ] ?? 0 ), true );
		}
		return array( true === $counted, false );
	};
	foreach ( $narrow as $bucket => $limit ) {
		if ( $peek( $bucket, $limit ) >= $limit ) {
			return false;
		}
	}
	if ( '' !== $global_bucket && $peek( $global_bucket, $global_limit ) >= $global_limit ) {
		return false;
	}
	$counted_layers = array();
	foreach ( $narrow as $bucket => $limit ) {
		list( $ok, $used_fallback ) = $count( $bucket, $limit );
		if ( ! $ok ) {
			foreach ( $counted_layers as $layer ) {
				usdtpay_rate_decrement( $layer[0], $window, $layer[1] );
			}
			return false;
		}
		$counted_layers[] = array( $bucket, $used_fallback );
	}
	if ( '' !== $global_bucket ) {
		list( $ok, $used_fallback ) = $count( $global_bucket, $global_limit );
		if ( ! $ok ) {
			foreach ( $counted_layers as $layer ) {
				usdtpay_rate_decrement( $layer[0], $window, $layer[1] );
			}
			return false;
		}
	}
	return true;
}

/* -------------------------------------------------------------------------
 * Test mode: per-order random token (never the public word "test"),
 * epoch invalidation on toggle, TTL auto-off, admin notice + email.
 * ---------------------------------------------------------------------- */

/**
 * Whether test mode is currently usable (on, gateway enabled, not expired).
 *
 * @return bool
 */
function usdtpay_test_mode_active() {
	if ( 'yes' !== usdtpay_scalar_string( usdtpay_gateway_option( 'test_mode', 'no' ) )
		|| 'yes' !== usdtpay_scalar_string( usdtpay_gateway_option( 'enabled', 'no' ) ) ) {
		return false;
	}
	$enabled_at = (int) get_option( 'usdtpay_test_enabled_at', 0 );
	// Absent or future stamp = no trustworthy window: fail closed (the
	// init self-heal stamps/bumps epoch, starting a clean window).
	if ( $enabled_at <= 0 || $enabled_at > time() || time() > $enabled_at + USDTPAY_TEST_MODE_TTL ) {
		return false;
	}
	return true;
}

/**
 * Auto-disable test mode after its TTL; stamp legacy activations.
 */
function usdtpay_maybe_expire_test_mode() {
	// Settings lock + re-read inside impl: a check-then-save here must
	// never clobber a just-re-armed mode with a stale settings write.
	if ( ! usdtpay_acquire_lock( 'usdtpay_settings_import', 0 ) ) {
		return;
	}
	try {
		usdtpay_maybe_expire_test_mode_locked();
	} finally {
		usdtpay_release_lock( 'usdtpay_settings_import' );
	}
}

function usdtpay_maybe_expire_test_mode_locked() {
	if ( 'yes' !== usdtpay_scalar_string( usdtpay_gateway_option( 'test_mode', 'no' ) ) ) {
		return;
	}
	$enabled_at = (int) get_option( 'usdtpay_test_enabled_at', 0 );
	if ( $enabled_at <= 0 || $enabled_at > time() ) {
		// Legacy/corrupt stamp: start a clean window AND bump the epoch,
		// so orders/tokens from before the stamp cannot be re-armed.
		update_option( 'usdtpay_test_epoch', (int) get_option( 'usdtpay_test_epoch', 0 ) + 1, false );
		usdtpay_delete_test_token_transients();
		update_option( 'usdtpay_test_enabled_at', time(), false );
		return;
	}
	if ( time() <= $enabled_at + USDTPAY_TEST_MODE_TTL ) {
		return;
	}
	$settings = usdtpay_settings();
	if ( ! isset( $settings['test_mode'] ) || 'yes' !== $settings['test_mode'] ) {
		return;
	}
	$settings['test_mode'] = 'no';
	// The settings-change hook below bumps the epoch, deletes plaintext
	// token transients and clears the TTL stamp; the gateway sends the
	// (single, detailed) alert email.
	update_option( 'woocommerce_usdtpay_settings', $settings );
	usdtpay_delete_test_token_transients();
}

/**
 * Global admin notice while test mode is on.
 */
add_action(
	'admin_notices',
	static function () {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		if ( 'yes' !== usdtpay_scalar_string( usdtpay_gateway_option( 'test_mode', 'no' ) ) ) {
			return;
		}
		$enabled_at = (int) get_option( 'usdtpay_test_enabled_at', 0 );
		$remaining  = $enabled_at > 0 && $enabled_at <= time() ? max( 0, min( USDTPAY_TEST_MODE_TTL, $enabled_at + USDTPAY_TEST_MODE_TTL - time() ) ) : 0; // Absent/future stamp: inactive, never a full TTL.
		echo '<div class="notice notice-error"><p><strong>'
			. esc_html(
				sprintf(
					/* translators: %d: minutes until test mode auto-disables */
					_n( 'Zorvanx Payment Gateway for USDT TEST MODE is ON. Test orders can be completed with a per-order test token and no real payment. It auto-disables in about %d minute; turn it off before selling.', 'Zorvanx Payment Gateway for USDT TEST MODE is ON. Test orders can be completed with a per-order test token and no real payment. It auto-disables in about %d minutes; turn it off before selling.', (int) ceil( $remaining / MINUTE_IN_SECONDS ), 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					(int) ceil( $remaining / MINUTE_IN_SECONDS )
				)
			)
			. '</strong></p></div>';
	}
);

/**
 * Delete every registered plaintext test-token transient (on use,
 * rotation and test-mode toggle). Keys are registered at mint time
 * because the transient name contains the admin user id.
 *
 * @param string $only_key Delete only this key when given.
 */
function usdtpay_delete_test_token_transients( $only_key = '' ) {
	// Registry lock: a concurrent mint registering its key must not be
	// clobbered by this read-modify-write (orphaned live transient).
	$locked = usdtpay_acquire_lock( 'usdtpay_test_registry', 5 );
	try {
	$keys = get_option( 'usdtpay_test_token_transients', array() );
	$keys = is_array( $keys ) ? $keys : array();
	if ( '' !== $only_key ) {
		delete_transient( $only_key );
		$keys = array_values( array_diff( $keys, array( $only_key ) ) );
	} else {
		foreach ( $keys as $key ) {
			if ( is_string( $key ) ) {
				delete_transient( $key );
			}
		}
		$keys = array();
	}
	update_option( 'usdtpay_test_token_transients', $keys, false );
	} finally {
		if ( $locked ) {
			usdtpay_release_lock( 'usdtpay_test_registry' );
		}
	}
}

/**
 * Register a plaintext test-token transient key under the registry
 * lock (concurrent mints must not lose each other's entries).
 *
 * @param string $key Transient key.
 */
function usdtpay_register_test_token_transient( $key ) {
	$locked = usdtpay_acquire_lock( 'usdtpay_test_registry', 5 );
	try {
		$keys = get_option( 'usdtpay_test_token_transients', array() );
		$keys = is_array( $keys ) ? $keys : array();
		$keys[] = $key;
		$keys = array_values( array_unique( array_filter(
			$keys,
			static function ( $registered ) {
				return is_string( $registered ) && false !== get_transient( $registered );
			}
		) ) );
		update_option( 'usdtpay_test_token_transients', $keys, false );
	} finally {
		if ( $locked ) {
			usdtpay_release_lock( 'usdtpay_test_registry' );
		}
	}
}

/**
 * Whether an order's test snapshot belongs to the CURRENT test window.
 * The epoch stamped at snapshot/mint must match; legacy orders without
 * a stamp must have been snapshotted after this window opened, so an
 * order from a previous window can never be re-armed by toggling.
 *
 * @param WC_Order $order Order.
 * @return bool
 */
function usdtpay_test_snapshot_current( $order ) {
	$epoch = (int) get_option( 'usdtpay_test_epoch', 0 );
	foreach ( array( '_usdtpay_test_snapshot_epoch', '_usdtpay_test_epoch' ) as $key ) {
		$value = $order->get_meta( $key );
		if ( '' !== usdtpay_scalar_string( $value ) ) {
			// Strict integer form: '7.9' or '7x' is corrupt, not epoch 7.
			return 1 === preg_match( '/^\d+$/', trim( usdtpay_scalar_string( $value ) ) )
				&& (int) $value === $epoch;
		}
	}
	$enabled_at = (int) get_option( 'usdtpay_test_enabled_at', 0 );
	$created    = usdtpay_snapshot_created_at( $order );
	return $enabled_at > 0 && $created >= $enabled_at;
}

/**
 * Stored hash of a test token, bound to the order and test epoch it
 * was minted for. A clone carrying copied _usdtpay* meta presents a
 * different order id, so the copied hash can never match there and
 * the original token is not burned by the clone attempt. Tokens
 * minted before this binding (plain sha256 of the token) no longer
 * verify; the admin generates a fresh one from the order screen.
 *
 * @param int    $order_id Order the token was minted for.
 * @param int    $epoch    Test epoch at mint.
 * @param string $token    Plaintext token.
 * @return string
 */
function usdtpay_test_token_hash( $order_id, $epoch, $token ) {
	return hash( 'sha256', (int) $order_id . '|' . (int) $epoch . '|' . (string) $token );
}

/**
 * Generate (or rotate) the test token for an order. Plaintext is returned
 * once to the admin; only its hash, expiry and epoch are stored. Every
 * mint is audited (order note + capped option log, never the token) and
 * capped per order/epoch; rotation deletes the previous plaintext
 * transient.
 *
 * @param WC_Order $order Order.
 * @return string Token, or '' when not eligible.
 */
function usdtpay_mint_test_token( $order ) {
	// Mint under the order lock, re-reading fresh state inside it: two
	// concurrent mints must not both pass the per-order cap or lose
	// audit entries, and a toggle during mint must not re-arm the token.
	$lock_name = 'usdtpay_o_' . (int) $order->get_id();
	if ( ! usdtpay_acquire_lock( $lock_name, 5 ) ) {
		return '';
	}
	try {
		$order = usdtpay_fresh_order( (int) $order->get_id(), $order );
		if ( ! usdtpay_test_mode_active() || usdtpay_order_is_paid( $order )
			|| 'usdtpay' !== $order->get_payment_method()
			|| 'yes' !== (string) $order->get_meta( '_usdtpay_test' )
			|| ! usdtpay_test_snapshot_current( $order )
			|| ! usdtpay_snapshot_coherent( $order, (string) $order->get_meta( '_usdtpay_network' ), (string) $order->get_meta( '_usdtpay_address' ), (string) $order->get_meta( '_usdtpay_expected_amount' ) )
			|| ! in_array( $order->get_status(), array( 'pending', 'on-hold' ), true ) ) {
			return '';
		}
		$expires = (int) $order->get_meta( '_usdtpay_expires_at' );
		if ( $expires > 0 && time() > $expires ) {
			return '';
		}
		$epoch     = (int) get_option( 'usdtpay_test_epoch', 0 );
		$mint_meta = (int) $order->get_meta( '_usdtpay_test_mint_epoch' ) === $epoch
			? (int) $order->get_meta( '_usdtpay_test_mint_count' ) : 0;
		if ( $mint_meta >= 10 ) {
			return '';
		}
		// Rotation: any previous plaintext transient dies now.
		$previous_key = (string) $order->get_meta( '_usdtpay_test_token_transient' );
		if ( '' !== $previous_key ) {
			usdtpay_delete_test_token_transients( $previous_key );
			$order->delete_meta_data( '_usdtpay_test_token_transient' );
		}
		try {
			$token = 'test_' . bin2hex( random_bytes( 16 ) );
		} catch ( Exception $e ) {
			$token = 'test_' . wp_generate_password( 32, false );
		}
		$enabled_at    = (int) get_option( 'usdtpay_test_enabled_at', 0 );
		$token_expires = time() + 2 * HOUR_IN_SECONDS;
		if ( $enabled_at > 0 ) {
			$token_expires = min( $token_expires, $enabled_at + USDTPAY_TEST_MODE_TTL );
		}
		if ( $expires > 0 ) {
			$token_expires = min( $token_expires, $expires );
		}
		// Re-check the window/epoch immediately before writing: a toggle
		// during mint aborts instead of minting into the new window.
		if ( ! usdtpay_test_mode_active()
			|| (int) get_option( 'usdtpay_test_epoch', 0 ) !== $epoch
			|| ! usdtpay_test_snapshot_current( $order )
			|| ! usdtpay_snapshot_coherent( $order, (string) $order->get_meta( '_usdtpay_network' ), (string) $order->get_meta( '_usdtpay_address' ), (string) $order->get_meta( '_usdtpay_expected_amount' ) ) ) {
			return '';
		}
		// Snapshot provenance is its own meta, written for real and never
		// overwritten by mint; the token epoch is separate.
		if ( '' === usdtpay_scalar_string( $order->get_meta( '_usdtpay_test_snapshot_epoch' ) ) ) {
			$order->update_meta_data( '_usdtpay_test_snapshot_epoch', $epoch );
		}
		$order->update_meta_data( '_usdtpay_test_token_hash', usdtpay_test_token_hash( $order->get_id(), $epoch, $token ) );
		$order->update_meta_data( '_usdtpay_test_token_expires', $token_expires );
		$order->update_meta_data( '_usdtpay_test_token_epoch', $epoch );
		$order->update_meta_data( '_usdtpay_test_epoch', $epoch );
		$order->update_meta_data( '_usdtpay_test_mint_epoch', $epoch );
		$order->update_meta_data( '_usdtpay_test_mint_count', $mint_meta + 1 );
		$actor = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$login = '';
		if ( $actor > 0 && function_exists( 'get_userdata' ) ) {
			$user  = get_userdata( $actor );
			$login = $user ? (string) $user->user_login : '';
		}
		$order->add_order_note(
			sprintf(
				/* translators: 1: user login/id, 2: mint count, 3: amount */
				__( 'Zorvanx Payment Gateway for USDT test token generated by %1$s (mint %2$d for this test window, order amount %3$s USDT). Token value is not recorded here.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'' !== $login ? $login . ' (#' . $actor . ')' : '#' . $actor,
				$mint_meta + 1,
				(string) $order->get_meta( '_usdtpay_expected_amount' )
			)
		);
		$order->save();
		$audit   = get_option( 'usdtpay_test_mint_audit', array() );
		$audit   = is_array( $audit ) ? $audit : array();
		$audit[] = array(
			'order_id' => (int) $order->get_id(),
			'user_id'  => $actor,
			'login'    => $login,
			'amount'   => (string) $order->get_meta( '_usdtpay_expected_amount' ),
			'epoch'    => $epoch,
			'at'       => time(),
		);
		// Audit is not silently evictable at 100: order notes are the
		// durable record and this log keeps the last 1000 mints.
		update_option( 'usdtpay_test_mint_audit', array_slice( $audit, -1000 ), false );
		return $token;
	} finally {
		usdtpay_release_lock( $lock_name );
	}
}

/**
 * Admin action: mint a test token from the order meta box.
 */
add_action(
	'admin_post_usdtpay_test_token',
	static function () {
		$order_id = isset( $_POST['order_id'] ) && is_scalar( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified next.
		if ( ! $order_id || ! isset( $_POST['_wpnonce'] ) || ! is_string( $_POST['_wpnonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'usdtpay_test_token_' . $order_id )
			|| ! current_user_can( 'manage_woocommerce' )
			|| ! current_user_can( 'edit_shop_order', $order_id ) ) {
			wp_die( esc_html__( 'Invalid request.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 403 );
		}
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order ) {
			wp_die( esc_html__( 'Invalid order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 403 );
		}
		$token = usdtpay_mint_test_token( $order );
		if ( '' !== $token ) {
			// Plaintext transient + registry under the order lock, so a
			// concurrent rotation/toggle cannot orphan a live key.
			$lock_name = 'usdtpay_o_' . $order_id;
			if ( usdtpay_acquire_lock( $lock_name, 5 ) ) {
				try {
					$fresh = usdtpay_fresh_order( $order_id, $order );
					// Only store plaintext if this token is still the
					// order's current token hash in the current epoch.
					if ( hash_equals( (string) $fresh->get_meta( '_usdtpay_test_token_hash' ), usdtpay_test_token_hash( $order_id, (int) $fresh->get_meta( '_usdtpay_test_token_epoch' ), $token ) )
						&& usdtpay_test_mode_active() ) {
						$key = 'usdtpay_test_token_' . get_current_user_id() . '_' . $order_id;
						set_transient( $key, $token, 10 * MINUTE_IN_SECONDS );
						usdtpay_register_test_token_transient( $key );
						$fresh->update_meta_data( '_usdtpay_test_token_transient', $key );
						$fresh->save();
					}
				} finally {
					usdtpay_release_lock( $lock_name );
				}
			}
			wp_safe_redirect( $order->get_edit_order_url() );
		} else {
			// Never silent: tell the admin why no token was minted.
			wp_safe_redirect( add_query_arg( 'usdtpay_test_notice', 'mint_failed', $order->get_edit_order_url() ) );
		}
		exit;
	}
);

add_action(
	'admin_notices',
	static function () {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice flag.
		if ( isset( $_GET['usdtpay_test_notice'] ) && is_string( $_GET['usdtpay_test_notice'] ) && 'mint_failed' === sanitize_key( wp_unslash( $_GET['usdtpay_test_notice'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice flag.
			&& current_user_can( 'manage_woocommerce' ) ) {
			echo '<div class="notice notice-warning"><p>'
				. esc_html__( 'No test token was generated: test mode must be on, this order must belong to the current test window, be pending/on-hold, unexpired and under the per-order mint cap.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
				. '</p></div>';
		}
	}
);

/**
 * Test-mode bookkeeping when the gateway settings change: epoch
 * invalidation and TTL stamp. This deliberately sends NO email: the
 * gateway already sends one detailed settings-change alert (old/new
 * values, actor, IP) on the same add/update hooks, and a second summary
 * email from here only duplicated it.
 *
 * @param mixed $old_value Previous settings.
 * @param mixed $new_value New settings.
 */
function usdtpay_settings_test_bookkeeping( $old_value, $new_value ) {
	// A corrupted (non-array) old/new value counts as "no settings", so a
	// test-mode toggle out of corruption still bumps the epoch and stamps
	// the TTL instead of leaving test mode on with no clock.
	$old_value = is_array( $old_value ) ? $old_value : array();
	$new_value = is_array( $new_value ) ? $new_value : array();
	$old_test  = isset( $old_value['test_mode'] ) ? usdtpay_scalar_string( $old_value['test_mode'] ) : 'no';
	$new_test  = isset( $new_value['test_mode'] ) ? usdtpay_scalar_string( $new_value['test_mode'] ) : 'no';
	$old_enabled = isset( $old_value['enabled'] ) ? usdtpay_scalar_string( $old_value['enabled'] ) : 'no';
	$new_enabled = isset( $new_value['enabled'] ) ? usdtpay_scalar_string( $new_value['enabled'] ) : 'no';
	if ( $old_test === $new_test ) {
		if ( 'yes' === $old_enabled && 'yes' !== $new_enabled
			&& ( 'yes' === $old_test || 'yes' === $new_test
				|| (int) get_option( 'usdtpay_test_enabled_at', 0 ) > 0 ) ) {
			// Disabling the gateway during a test window bumps the
			// epoch: this INVALIDATES test tokens and test snapshots
			// of the window; after re-enabling, a fresh checkout/token
			// in the new window is required (declared behaviour).
			update_option( 'usdtpay_test_epoch', (int) get_option( 'usdtpay_test_epoch', 0 ) + 1, false );
			delete_option( 'usdtpay_test_enabled_at' );
			usdtpay_delete_test_token_transients();
		} elseif ( 'yes' !== $old_enabled && 'yes' === $new_enabled && 'yes' === $new_test ) {
			// Re-enabling with test still on starts a fresh window
			// (epoch was bumped at disable; old snapshots stay dead).
			update_option( 'usdtpay_test_enabled_at', time(), false );
		}
		return;
	}
	// Every toggle bumps the epoch: tokens/orders from a previous
	// test window can never be re-armed by switching test back on.
	update_option( 'usdtpay_test_epoch', (int) get_option( 'usdtpay_test_epoch', 0 ) + 1, false );
	if ( 'yes' === $new_test ) {
		update_option( 'usdtpay_test_enabled_at', time(), false );
	} else {
		delete_option( 'usdtpay_test_enabled_at' );
	}
	// Every toggle (and auto-expire through this hook) deletes every
	// registered plaintext test-token transient.
	usdtpay_delete_test_token_transients();
}
add_action( 'update_option_woocommerce_usdtpay_settings', 'usdtpay_settings_test_bookkeeping', 10, 2 );
add_action(
	'delete_option_woocommerce_usdtpay_settings',
	static function () {
		update_option( 'usdtpay_test_epoch', (int) get_option( 'usdtpay_test_epoch', 0 ) + 1, false );
		delete_option( 'usdtpay_test_enabled_at' );
		usdtpay_delete_test_token_transients();
	}
);
add_action(
	'add_option_woocommerce_usdtpay_settings',
	static function ( $option, $value ) {
		usdtpay_settings_test_bookkeeping( array(), is_array( $value ) ? $value : array() );
	},
	10,
	2
);

/* -------------------------------------------------------------------------
 * Completion / reconciliation transitions (single points)
 * ---------------------------------------------------------------------- */

/**
 * Apply the configured final status after payment_complete. Returns
 * false when the transition was vetoed/did not land (flagged for cron
 * retry via _usdtpay_final_status_pending; the payment itself stands).
 *
 * @param WC_Order $order Order.
 * @return bool
 */
function usdtpay_apply_final_status( $order ) {
	$final_status = usdtpay_scalar_string( usdtpay_gateway_option( 'final_status', 'processing' ) );
	if ( ! in_array( $final_status, array( 'processing', 'completed', 'on-hold' ), true ) ) {
		$final_status = 'processing';
	}
	$current = $order->get_status();
	if ( $final_status === $current
		|| ( 'processing' === $final_status && 'completed' === $current ) ) {
		$order->delete_meta_data( '_usdtpay_final_status_pending' );
		$order->delete_meta_data( '_usdtpay_final_status_attempts' );
		$order->save();
		return true;
	}
	// Transition table (also on this shared main path): only
	// pending/on-hold/processing may move; terminal states
	// (cancelled/failed/refunded/trash/checkout-draft/...) are never
	// resurrected by a final-status retry.
	$allowed = array(
		'processing' => array( 'pending', 'on-hold' ),
		'completed'  => array( 'pending', 'on-hold', 'processing' ),
		'on-hold'    => array( 'pending', 'processing' ),
	);
	if ( ! in_array( $current, $allowed[ $final_status ], true ) ) {
		$order->delete_meta_data( '_usdtpay_final_status_pending' );
		$order->delete_meta_data( '_usdtpay_final_status_attempts' );
		usdtpay_add_note_once(
			$order,
			'final_status_terminal:' . $current,
			__( 'The configured final order status was not applied because the order is in a terminal state. Reconcile manually; the payment record is retained.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
		);
		$order->save();
		return false;
	}
	$result = $order->update_status( $final_status, __( 'Status set by Zorvanx Payment Gateway for USDT settings after verified payment.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
	if ( false === $result || $order->get_status() !== $final_status ) {
		$attempts = (int) $order->get_meta( '_usdtpay_final_status_attempts' ) + 1;
		if ( $attempts >= 10 ) {
			$order->delete_meta_data( '_usdtpay_final_status_pending' );
			$order->delete_meta_data( '_usdtpay_final_status_attempts' );
			$order->update_meta_data( '_usdtpay_next_check_at', 0 );
			usdtpay_add_note_once(
				$order,
				'final_status_retired:' . $final_status,
				__( 'Automatic retries of the configured final order status ended (attempt cap). Apply the status manually; the payment itself stands.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
			);
			$order->save();
			return false;
		}
		$order->update_meta_data( '_usdtpay_final_status_attempts', $attempts );
		$order->update_meta_data( '_usdtpay_final_status_pending', $final_status );
		$order->update_meta_data( '_usdtpay_next_check_at', time() + min( 6 * HOUR_IN_SECONDS, 15 * MINUTE_IN_SECONDS * ( 2 ** min( $attempts, 5 ) ) ) );
		usdtpay_add_note_once(
			$order,
			'final_status_failed:' . $final_status,
			__( 'USDT payment completed but the configured final order status could not be applied. It will be retried automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
		);
		$order->save();
		return false;
	}
	$order->delete_meta_data( '_usdtpay_final_status_pending' );
	$order->delete_meta_data( '_usdtpay_final_status_attempts' );
	$order->save();
	return true;
}

/**
 * Mark an order paid exactly once and apply the configured final status.
 * Caller must hold the order lock and have claimed the TXID (real payments).
 * The meta paid marker + completion-pending flag are written before
 * payment_complete() so a crash in that window is rescuable: marker
 * without date_paid is re-completed idempotently by cron/customer retry,
 * and a payment_complete() veto leaves a retryable needs_review instead
 * of a terminal one. Snapshot divergence (STOP) never auto-completes a
 * real payment; manual/test completion is the merchant's explicit act.
 *
 * @param WC_Order $order       Fresh order.
 * @param string   $txid        Transaction id (or 'test-token').
 * @param string   $meta_status paid|paid_test|paid_manual.
 * @return bool
 */
/**
 * Whether a paid_test completion marker belongs to this order.
 * Requires the bound digest (order id + epoch + seed hash) minted at
 * token burn; copied meta on a clone (different id) cannot recompute
 * it, and a legacy unbound marker does not qualify.
 *
 * @param WC_Order $order Order.
 * @return bool
 */
/**
 * HMAC-bound test completion marker. Secret is wp_salt(); without it
 * the bound is empty and validation fails closed (never a plain
 * hash fallback). Anti accidental-copy only, not a boundary against
 * someone who can write order meta. Pre-HMAC in-flight markers are
 * invalid and go to manual review.
 *
 * @param int    $order_id  Order id.
 * @param string $epoch     Test epoch.
 * @param string $seed_hash Seed hash.
 * @return string
 */
function usdtpay_test_completion_bound( $order_id, $epoch, $seed_hash ) {
	$secret = function_exists( 'wp_salt' ) ? (string) wp_salt() : '';
	if ( '' === $secret ) {
		return '';
	}
	return hash_hmac( 'sha256', (int) $order_id . '|' . $epoch . '|' . $seed_hash, $secret );
}

function usdtpay_test_completion_marker_valid( $order ) {
	$bound     = (string) $order->get_meta( '_usdtpay_completion_bound' );
	$seed_hash = (string) $order->get_meta( '_usdtpay_test_completion_seed' );
	$epoch     = (string) $order->get_meta( '_usdtpay_test_completion_epoch' );
	if ( '' === $bound || '' === $seed_hash || '' === $epoch ) {
		return false;
	}
	$expected = usdtpay_test_completion_bound( (int) $order->get_id(), $epoch, $seed_hash );
	return '' !== $expected && hash_equals( $bound, $expected );
}

function usdtpay_complete_paid_order( $order, $txid, $meta_status = 'paid' ) {
	$status   = $order->get_status();
	$has_date = method_exists( $order, 'get_date_paid' ) && $order->get_date_paid();
	if ( $has_date ) {
		// Already completed (any status): never re-complete, but do
		// finish a pending final-status transition and clear crash
		// markers so cron does not rescue this order forever.
		$dirty = false;
		if ( '' !== (string) $order->get_meta( '_usdtpay_completion_pending' ) ) {
			$order->delete_meta_data( '_usdtpay_completion_pending' );
			$dirty = true;
		}
		if ( '' !== (string) $order->get_meta( '_usdtpay_remaining_amount' ) ) {
			$order->delete_meta_data( '_usdtpay_remaining_amount' );
			$order->delete_meta_data( '_usdtpay_remaining_accepted_at' );
			$order->delete_meta_data( '_usdtpay_remaining_network' );
			$order->delete_meta_data( '_usdtpay_remaining_address' );
			$dirty = true;
		}
		if ( '' !== (string) $order->get_meta( '_usdtpay_final_status_pending' ) ) {
			usdtpay_apply_final_status( $order );
		} elseif ( $dirty ) {
			$order->update_meta_data( '_usdtpay_next_check_at', 0 );
			$order->save();
		}
		return true;
	}
	if ( ! in_array( $status, array( 'pending', 'on-hold' ), true ) ) {
		return false; // Terminal/late orders go to reconciliation, never auto-pay.
	}
	if ( 'paid' === $meta_status
		&& usdtpay_snapshot_mismatch( (string) $order->get_meta( '_usdtpay_network' ), (string) $order->get_meta( '_usdtpay_address' ) ) ) {
		return false; // STOP divergence: caller classifies needs_review.
	}
	if ( 'paid' === $meta_status
		&& ! usdtpay_snapshot_coherent(
			$order,
			(string) $order->get_meta( '_usdtpay_network' ),
			(string) $order->get_meta( '_usdtpay_address' ),
			(string) $order->get_meta( '_usdtpay_expected_amount' )
		) ) {
		return false; // Incoherent snapshot: never auto-complete.
	}
	// A lost order lock (session died during RPC) must not complete.
	if ( ! usdtpay_lock_still_held( 'usdtpay_o_' . (int) $order->get_id() ) ) {
		return false;
	}
	usdtpay_set_meta_status( $order, $meta_status );
	if ( (int) $order->get_meta( '_usdtpay_paid_at' ) <= 0 ) {
		$order->update_meta_data( '_usdtpay_paid_at', time() );
	}
	$order->update_meta_data( '_usdtpay_completion_pending', 1 );
	$order->update_meta_data( '_usdtpay_completion_txid', $txid );
	// Record the intended final status BEFORE payment_complete, so a
	// crash between completion and applying it cannot lose it.
	$final_status = usdtpay_scalar_string( usdtpay_gateway_option( 'final_status', 'processing' ) );
	$order->update_meta_data(
		'_usdtpay_final_status_pending',
		in_array( $final_status, array( 'processing', 'completed', 'on-hold' ), true ) ? $final_status : 'processing'
	);
	$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
	if ( 'paid_test' !== $meta_status ) {
		$order->update_meta_data( '_usdtpay_txid', $txid );
	}
	$order->save();

	// Final status on-hold (manual review): payment_complete() must
	// land ON-HOLD directly via the WooCommerce filter, never pass
	// through processing/completed first (that transient state fires
	// fulfilment/email hooks before the review the merchant asked
	// for, and apply_final_status afterwards cannot un-fire them).
	// Scoped to this order and removed immediately after the call.
	$hold_filter = null;
	if ( 'on-hold' === (string) $order->get_meta( '_usdtpay_final_status_pending' )
		&& function_exists( 'add_filter' ) ) {
		$hold_order_id = (int) $order->get_id();
		$hold_filter   = static function ( $status, $order_id = 0 ) use ( $hold_order_id ) {
			return (int) $order_id === $hold_order_id ? 'on-hold' : $status;
		};
		add_filter( 'woocommerce_payment_complete_order_status', $hold_filter, PHP_INT_MAX, 2 );
	}
	try {
		$completed = $order->payment_complete( $txid );
	} catch ( Throwable $e ) {
		$completed = false;
	} finally {
		if ( null !== $hold_filter && function_exists( 'remove_filter' ) ) {
			remove_filter( 'woocommerce_payment_complete_order_status', $hold_filter, PHP_INT_MAX );
		}
	}
	if ( false === $completed && ! $order->is_paid() && ! ( method_exists( $order, 'get_date_paid' ) && $order->get_date_paid() ) ) {
		// Vetoed/failed: retryable needs_review. The TXID claim stays
		// owned by this order and completion_pending stays set, so cron
		// and customer/admin retries re-run completion with backoff.
		usdtpay_set_meta_status( $order, 'needs_review' );
		$order->update_meta_data( '_usdtpay_review_reason', 'payment_complete_failed' );
		$order->delete_meta_data( '_usdtpay_paid_at' );
		$attempts = (int) $order->get_meta( '_usdtpay_completion_attempts' ) + 1;
		$order->update_meta_data( '_usdtpay_completion_attempts', $attempts );
		if ( $attempts >= 10 ) {
			$order->delete_meta_data( '_usdtpay_completion_pending' );
			$order->delete_meta_data( '_usdtpay_final_status_pending' );
			$order->delete_meta_data( '_usdtpay_final_status_attempts' );
			$order->update_meta_data( '_usdtpay_next_check_at', 0 );
			usdtpay_add_note_once( $order, 'complete_retired:' . $txid,
				__( 'Automatic completion retries ended (attempt cap; payment_complete keeps being refused). Complete the order manually; the claim is retained.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		} else {
			$order->update_meta_data( '_usdtpay_next_check_at', time() + min( 6 * HOUR_IN_SECONDS, 15 * MINUTE_IN_SECONDS * ( 2 ** min( $attempts, 5 ) ) ) );
		}
		usdtpay_add_note_once(
			$order,
			'complete_failed:' . $txid,
			__( 'USDT payment verified but WooCommerce refused to complete the order (payment_complete returned false). Completion will be retried automatically; needs manual reconciliation if it keeps failing.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
		);
		$order->save();
		return false;
	}
	$order->delete_meta_data( '_usdtpay_completion_pending' );
	$order->delete_meta_data( '_usdtpay_completion_attempts' );
	// Remaining-amount invitation dies only now, after completion
	// actually landed: a crash/veto before this point keeps it (and
	// the accepted partial) visible instead of inviting a re-pay.
	$order->delete_meta_data( '_usdtpay_remaining_amount' );
	$order->delete_meta_data( '_usdtpay_remaining_accepted_at' );
	$order->delete_meta_data( '_usdtpay_remaining_network' );
	$order->delete_meta_data( '_usdtpay_remaining_address' );
	$order->delete_meta_data( '_usdtpay_completion_bound' );
	$order->delete_meta_data( '_usdtpay_completion_marker' );
	$order->delete_meta_data( '_usdtpay_test_completion_seed' );
	$order->delete_meta_data( '_usdtpay_test_completion_epoch' );
	$order->update_meta_data( '_usdtpay_next_check_at', 0 );
	$order->save();
	usdtpay_apply_final_status( $order );
	usdtpay_extend_reservation_for_order( $order );
	return true;
}

/**
 * Rescue a crashed/vetoed completion: paid marker (or completion flag)
 * without date_paid on a pending/on-hold order. Idempotent; caller holds
 * the order lock. Returns true when the order is now completed.
 *
 * @param WC_Order $order Fresh order.
 * @return bool
 */
/**
 * Bounded rescue retry: every rescue failure either completes,
 * clears its markers, or counts an attempt with backoff and
 * retires the markers at the cap. Nothing rescue-loops forever
 * with next_check_at=0. Caller saves.
 */
function usdtpay_rescue_retry( $order ) {
	$attempts = (int) $order->get_meta( '_usdtpay_rescue_attempts' ) + 1;
	if ( $attempts >= 10 ) {
		$order->delete_meta_data( '_usdtpay_completion_pending' );
		$order->delete_meta_data( '_usdtpay_final_status_pending' );
		$order->delete_meta_data( '_usdtpay_final_status_attempts' );
		$order->delete_meta_data( '_usdtpay_rescue_attempts' );
		$order->update_meta_data( '_usdtpay_next_check_at', 0 );
		usdtpay_add_note_once( $order, 'rescue_retired', __( 'Automatic completion rescue ended (attempt cap). Reconcile manually; the payment record and claim are retained.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		return;
	}
	$order->update_meta_data( '_usdtpay_rescue_attempts', $attempts );
	$order->update_meta_data( '_usdtpay_next_check_at', time() + min( 6 * HOUR_IN_SECONDS, 15 * MINUTE_IN_SECONDS * ( 2 ** min( $attempts, 5 ) ) ) );
}

function usdtpay_rescue_completion( $order ) {
	$has_date = method_exists( $order, 'get_date_paid' ) && $order->get_date_paid();
	if ( $has_date ) {
		// Completed in any status (incl. processing/completed): finish
		// final-status and clear markers, never re-complete.
		if ( '' !== (string) $order->get_meta( '_usdtpay_final_status_pending' )
			|| '' !== (string) $order->get_meta( '_usdtpay_completion_pending' ) ) {
			return usdtpay_complete_paid_order(
				$order,
				(string) $order->get_meta( '_usdtpay_completion_txid' ),
				in_array( (string) $order->get_meta( '_usdtpay_status' ), array( 'paid_manual', 'paid_test' ), true )
					? (string) $order->get_meta( '_usdtpay_status' ) : 'paid'
			);
		}
		return usdtpay_order_is_paid( $order );
	}
	if ( ! in_array( $order->get_status(), array( 'pending', 'on-hold' ), true ) ) {
		// Terminal with a rescue marker: clear it once with a note
		// instead of spinning every cron run; evidence retained.
		if ( '1' === (string) $order->get_meta( '_usdtpay_completion_pending' )
			|| '' !== (string) $order->get_meta( '_usdtpay_final_status_pending' ) ) {
			$order->delete_meta_data( '_usdtpay_completion_pending' );
			$order->delete_meta_data( '_usdtpay_final_status_pending' );
			$order->update_meta_data( '_usdtpay_next_check_at', 0 );
			usdtpay_add_note_once( $order, 'rescue_terminal:' . $order->get_status(),
				__( 'A completion rescue marker was cleared because the order is in a terminal state. Reconcile manually; the payment record is retained.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			$order->save();
		}
		return false;
	}
	$meta_status = (string) $order->get_meta( '_usdtpay_status' );
	$pending     = '1' === (string) $order->get_meta( '_usdtpay_completion_pending' );
	if ( ! $pending && ! in_array( $meta_status, array( 'paid', 'paid_manual', 'paid_test' ), true ) ) {
		return false;
	}
	$txid = (string) $order->get_meta( '_usdtpay_completion_txid' );
	if ( '' === $txid && ! ( 'paid_manual' === $meta_status
		&& '1' === (string) $order->get_meta( '_usdtpay_accept_no_payment' ) ) ) {
		$txid = (string) $order->get_meta( '_usdtpay_txid' );
	}
	$complete_as = in_array( $meta_status, array( 'paid_manual', 'paid_test' ), true ) ? $meta_status
		: ( 'test-token' === $txid ? 'paid_test' : 'paid' );
	if ( 'paid_test' === $complete_as && ! usdtpay_test_completion_marker_valid( $order ) ) {
		// Clone/copied meta or legacy unbound marker: never complete
		// a test order on meta alone.
		$order->delete_meta_data( '_usdtpay_completion_pending' );
		$order->delete_meta_data( '_usdtpay_final_status_pending' );
		$order->delete_meta_data( '_usdtpay_final_status_attempts' );
		$order->update_meta_data( '_usdtpay_next_check_at', 0 );
		usdtpay_flag_needs_review(
			$order,
			'test_completion_unbound',
			$txid,
			__( 'A test completion marker exists but is not bound to this order (cloned/copied meta or legacy marker), so the order was NOT auto-completed. Reconcile manually.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
		);
		$order->save();
		return false;
	}
	if ( 'paid' === $complete_as && ( '' === $txid || 'test-token' === $txid ) ) {
		// A real-payment rescue never fabricates a payment identity.
		$order->delete_meta_data( '_usdtpay_completion_pending' );
		$order->delete_meta_data( '_usdtpay_final_status_pending' );
		$order->delete_meta_data( '_usdtpay_final_status_attempts' );
		$order->update_meta_data( '_usdtpay_next_check_at', 0 );
		usdtpay_flag_needs_review(
			$order,
			'missing_txid',
			$txid,
			__( 'A completion marker exists but no real TXID is recorded, so the order was NOT auto-completed. Reconcile manually with the actual transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
		);
		$order->save();
		return false;
	}
	if ( 'paid' === $complete_as
		&& usdtpay_snapshot_mismatch( (string) $order->get_meta( '_usdtpay_network' ), (string) $order->get_meta( '_usdtpay_address' ) ) ) {
		usdtpay_flag_needs_review(
			$order,
			'address_changed',
			$txid,
			__( 'USDT payment was verified against a wallet address that no longer matches the configured address (STOP). It was NOT auto-completed; reconcile manually before fulfilment.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
		);
		usdtpay_rescue_retry( $order ); // Config may be fixed; bounded.
		$order->save();
		return false;
	}
	if ( 'paid' === $complete_as
		&& ! usdtpay_snapshot_coherent(
			$order,
			(string) $order->get_meta( '_usdtpay_network' ),
			(string) $order->get_meta( '_usdtpay_address' ),
			(string) $order->get_meta( '_usdtpay_expected_amount' )
		) ) {
		usdtpay_flag_needs_review(
			$order,
			'incoherent_snapshot',
			$txid,
			__( 'The payment snapshot no longer matches the order/configuration, so the order was NOT auto-completed. Reconcile manually before fulfilment.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
		);
		usdtpay_rescue_retry( $order ); // Snapshot may be corrected; bounded.
		$order->save();
		return false;
	}
	if ( in_array( $complete_as, array( 'paid', 'paid_manual' ), true ) ) {
		// Meta alone never proves money: a cloned order copies the
		// paid marker and TXID of the original. A real TXID rescues
		// only when the ledger claim belongs to THIS order (the
		// claim always precedes completion in the live paths, and
		// admin acceptance claims before completing). Goodwill
		// manual-<id> markers carry no on-chain identity and must
		// name this order.
		// Cross-network/manual acceptance claims the TXID on the
		// PAYMENT network, not necessarily the order network:
		// bound when ANY network form is claimed by this order.
		// A clone still fails: its forms belong to the original.
		$rescue_bound = false;
		$no_payment   = 'paid_manual' === $complete_as
			&& '1' === (string) $order->get_meta( '_usdtpay_accept_no_payment' );
		if ( $no_payment && ( '' === $txid || 'manual-' . (int) $order->get_id() === $txid ) ) {
			$rescue_bound = true;
		} elseif ( '' !== $txid && 'manual-' . (int) $order->get_id() === $txid ) {
			$rescue_bound = 'paid_manual' === $complete_as;
		} else {
			foreach ( array_keys( USDTPay_Networks::all() ) as $candidate_network ) {
				$normalized_form = USDTPay_Validator::normalize_txid( $txid, $candidate_network );
				if ( '' !== $normalized_form
					&& usdtpay_claim_owner( $candidate_network, $normalized_form ) === (int) $order->get_id() ) {
					$rescue_bound = true;
					break;
				}
			}
		}
		if ( ! $rescue_bound ) {
			$order->delete_meta_data( '_usdtpay_completion_pending' );
			$order->delete_meta_data( '_usdtpay_final_status_pending' );
			$order->delete_meta_data( '_usdtpay_final_status_attempts' );
			$order->update_meta_data( '_usdtpay_next_check_at', 0 );
			usdtpay_flag_needs_review(
				$order,
				'completion_unbound',
				$txid,
				__( 'A paid completion marker exists but its transaction is not claimed by this order (cloned/copied meta or missing claim), so the order was NOT auto-completed. Reconcile manually.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
			);
			$order->save();
			return false;
		}
	}
	$displaced_primary = '';
	if ( 'paid_manual' === $complete_as
		&& '1' === (string) $order->get_meta( '_usdtpay_accept_no_payment' )
		&& ( '' === $txid || 'manual-' . (int) $order->get_id() === $txid ) ) {
		$displaced_primary = (string) $order->get_meta( '_usdtpay_txid' );
		$txid = 'manual-' . (int) $order->get_id();
	}
	if ( '' === $txid ) {
		$txid = 'paid_test' === $complete_as ? 'test-token' : 'manual-' . (int) $order->get_id();
	}
	$completed = usdtpay_complete_paid_order( $order, $txid, $complete_as );
	if ( $completed ) {
		$order->delete_meta_data( '_usdtpay_rescue_attempts' );
		if ( '' !== $displaced_primary && $displaced_primary !== $txid ) {
			$order->update_meta_data( '_usdtpay_txid', $displaced_primary );
		}
		$order->save();
	}
	if ( $completed && 'paid_test' === $complete_as ) {
		// Rescued test payments get the same TEST note/email as the
		// immediate path (deduped by note key).
		if ( usdtpay_add_note_once(
			$order,
			'paid_test:' . $order->get_id(),
			__( 'Zorvanx Payment Gateway for USDT TEST payment (no real funds) via per-order test token.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
		) ) {
			$order->save();
			$sent = wp_mail(
				get_option( 'admin_email' ),
				sprintf(
					/* translators: 1: site name, 2: order id */
					__( '[%1$s] USDT TEST payment completed (order #%2$d)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					get_bloginfo( 'name' ),
					$order->get_id()
				),
				sprintf(
					/* translators: %s: amount */
					__( 'An order was just completed with a Zorvanx Payment Gateway for USDT test token (amount %s USDT). No real funds were received; do not ship it as a paid order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					(string) $order->get_meta( '_usdtpay_expected_amount' )
				)
			);
			if ( ! $sent ) {
				set_transient( 'usdtpay_test_mail_failed_' . (int) $order->get_id(), 1, DAY_IN_SECONDS );
			}
		}
	}
	return $completed;
}

/**
 * Register a detected payment (non-exact, wrong-network, incoherent or
 * second payment) for manual reconciliation WITHOUT claiming it: only
 * the exact unique amount binds to an order automatically; anything
 * else may be somebody else's money until an admin accepts it (the
 * admin acceptance claims it then). Caller saves / holds the lock.
 *
 * @param WC_Order $order    Order.
 * @param string   $network  Network the payment arrived on.
 * @param string   $txid     Normalized txid.
 * @param string   $received Received base units.
 * @param string   $kind     amount_mismatch|wrong_network|incoherent|second_payment|configured_address.
 */
function usdtpay_record_detected_payment( $order, $network, $txid, $received, $kind ) {
	$all = usdtpay_meta_list( $order, '_usdtpay_detected_all' );
	$found = false;
	// A bound kind (second/wrong-network/configured) is never degraded
	// to a generic mismatch by a later reclassification of the same
	// TXID: the amount is the same money, the binding evidence stands.
	$bound_kinds = array( 'second_payment', 'wrong_network', 'configured_address' );
	foreach ( $all as $i => $entry ) {
		if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'] )
			&& $entry['network'] === $network && $entry['txid'] === $txid ) {
			$all[ $i ]['received_base_units'] = $received;
			if ( ! ( in_array( (string) ( $entry['kind'] ?? '' ), $bound_kinds, true )
				&& ! in_array( $kind, $bound_kinds, true ) ) ) {
				$all[ $i ]['kind'] = $kind;
			}
			$found = true;
			break;
		}
	}
	if ( ! $found ) {
		$all[] = array(
			'network'             => $network,
			'txid'                => $txid,
			'received_base_units' => $received,
			'kind'                => $kind,
			'at'                  => time(),
		);
	}
	if ( count( $all ) > 16 ) {
		// Pin claimed/final/bound evidence and the scalar detected pair
		// against eviction (R5-03-10): a flood of distinct mismatches
		// must not expel the genuine first payment from the list the
		// refund balance sums. Evict oldest unclaimed mismatch first.
		$scalar_network = (string) $order->get_meta( '_usdtpay_detected_network' );
		$scalar_txid = (string) $order->get_meta( '_usdtpay_detected_txid' );
		$overflow = count( $all ) - 16;
		$kept = array();
		foreach ( $all as $entry ) {
			if ( $overflow > 0 && is_array( $entry ) ) {
				$is_scalar = ( $entry['network'] ?? '' ) === $scalar_network && ( $entry['txid'] ?? '' ) === $scalar_txid && '' !== $scalar_txid;
				$is_bound = in_array( (string) ( $entry['kind'] ?? '' ), $bound_kinds, true );
				$is_claimed = ! $is_scalar && ! $is_bound
					&& (int) $order->get_id() === usdtpay_claim_owner( (string) ( $entry['network'] ?? '' ), (string) ( $entry['txid'] ?? '' ) );
				if ( ! $is_scalar && ! $is_bound && ! $is_claimed ) {
					$overflow--;
					continue;
				}
			}
			$kept[] = $entry;
		}
		$all = $kept;
		if ( count( $all ) > 64 ) {
			$all = array_slice( $all, -64 );
		}
	}
	usdtpay_set_meta_list( $order, '_usdtpay_detected_all', $all, 64 );
	// Scalar detected pair: first evidence wins, never overwritten by a
	// later second/duplicate payment.
	if ( '' === (string) $order->get_meta( '_usdtpay_detected_txid' ) ) {
		$order->update_meta_data( '_usdtpay_detected_network', $network );
		$order->update_meta_data( '_usdtpay_detected_txid', $txid );
		$order->update_meta_data( '_usdtpay_detected_received_base_units', $received );
	}
	usdtpay_record_txid_seen( $order, $network, $txid, 'wrong_amount', $received );
}

/**
 * Send an order to manual reconciliation: classify, note once, email admin
 * once. Never calls payment_complete(). Caller saves / holds the lock.
 *
 * @param WC_Order $order  Fresh order.
 * @param string   $reason Machine reason.
 * @param string   $txid   TXID involved.
 * @param string   $detail Human detail for the note/email.
 */
function usdtpay_flag_needs_review( $order, $reason, $txid, $detail ) {
	// Never overwrite a money classification (underpaid/overpaid/
	// wrong-network/confirming) with a generic review flag: the
	// recorded money state is the more specific evidence (R5-03-03c).
	$existing_status = (string) $order->get_meta( '_usdtpay_status' );
	if ( in_array( $existing_status, array( 'underpaid', 'overpaid', 'wrong_network', 'wrong_network_pending', 'confirming' ), true )
		&& 'reservation_conflict' === $reason ) {
		$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
		usdtpay_add_note_once( $order, 'review:' . $reason . ':' . $txid, $detail );
		return;
	}
	usdtpay_set_meta_status( $order, 'needs_review' );
	$order->update_meta_data( '_usdtpay_review_reason', $reason );
	// Retryable reasons keep a next check; the rest are manual-only.
	if ( in_array( $reason, array( 'payment_complete_failed', 'address_changed' ), true ) ) {
		if ( (int) $order->get_meta( '_usdtpay_next_check_at' ) <= time() ) {
			$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
		}
	} else {
		$order->update_meta_data( '_usdtpay_next_check_at', 0 );
	}
	$key = 'review:' . $reason . ':' . $txid;
	if ( usdtpay_add_note_once( $order, $key, $detail ) ) {
		// Persist the dedupe key before mailing: a crash in between must
		// not duplicate note+email on retry.
		$order->save();
		wp_mail(
			get_option( 'admin_email' ),
			sprintf(
				/* translators: 1: site name, 2: order id */
				__( '[%1$s] USDT payment needs reconciliation (order #%2$d)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				get_bloginfo( 'name' ),
				$order->get_id()
			),
			$detail . "\n\n" . __( 'Review it in WooCommerce > USDT Payments. The order was NOT marked paid automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
		);
	}
}

/* -------------------------------------------------------------------------
 * Wrong-network detection
 * ---------------------------------------------------------------------- */

/**
 * Detect whether a TXID paid this order's EXACT unique amount on another
 * configured network. Only exact-amount matches are returned as matches
 * (claimable): a wrong_amount payment on another network is somebody
 * else's money until proven otherwise, so it is reported separately as
 * an amount mismatch and never claimed/classified from here. A global
 * deadline bounds the sweep; unchecked networks are reported so the
 * caller requeues instead of marking the sweep done.
 *
 * @param WC_Order $order   Order.
 * @param string   $txid    Raw submitted txid.
 * @param string   $exclude Network chosen for the order.
 * @param array    $args    Optional: deadline (float ts), only (network ids).
 * @return array{matches:array,amount_mismatches:array,unavailable:bool,budget_exhausted:bool,checked_networks:array,unavailable_networks:array}
 */
function usdtpay_detect_wrong_network_detailed( $order, $txid, $exclude, $args = array() ) {
	$matches            = array();
	$mismatches         = array();
	$checked_networks   = array();
	$unavailable_nets   = array();
	$budget_exhausted   = false;
	$deadline           = isset( $args['deadline'] ) ? (float) $args['deadline'] : microtime( true ) + 15;
	$only               = isset( $args['only'] ) && is_array( $args['only'] ) ? $args['only'] : null;
	if ( ! is_string( $txid ) || strlen( $txid ) > USDTPAY_MAX_TXID_LENGTH ) {
		return array(
			'matches'              => $matches,
			'amount_mismatches'    => $mismatches,
			'unavailable'          => false,
			'budget_exhausted'     => false,
			'checked_networks'     => $checked_networks,
			'unavailable_networks' => $unavailable_nets,
			'fingerprint'          => usdtpay_config_fingerprint(),
		);
	}
	$amount   = (string) $order->get_meta( '_usdtpay_expected_amount' );
	$verifier = isset( $args['verifier'] ) && is_object( $args['verifier'] ) ? $args['verifier'] : new USDTPay_Verifier();
	// Capture the config fingerprint NOW, while sweeping: marks written
	// later must carry the configuration actually checked, not whatever
	// an admin rotated to during the RPC calls.
	$fingerprint = usdtpay_config_fingerprint();
	// Operation deadline for the sweep: every verify() inside shares
	// this absolute cap, however many networks are swept. The caller's
	// own cap (primary verification) is saved and restored, never
	// cleared or extended by the sweep.
	$previous_deadline = method_exists( $verifier, 'operation_deadline' )
		? $verifier->operation_deadline() : null;
	if ( method_exists( $verifier, 'set_operation_deadline' ) ) {
		$verifier->set_operation_deadline(
			null !== $previous_deadline ? min( $deadline, $previous_deadline ) : $deadline
		);
	}
	try {
	foreach ( usdtpay_configured_networks() as $network_id => $address ) {
		if ( $network_id === $exclude || ( null !== $only && ! in_array( $network_id, $only, true ) ) ) {
			continue;
		}
		$normalized = USDTPay_Validator::normalize_txid( $txid, $network_id );
		if ( '' === $normalized ) {
			$checked_networks[] = $network_id; // Format cannot exist there.
			continue;
		}
		if ( microtime( true ) >= $deadline ) {
			$budget_exhausted   = true;
			$unavailable_nets[] = $network_id;
			continue;
		}
		$config   = USDTPay_Networks::get( $network_id );
		$decimals = null !== $config ? (int) $config['decimals'] : 6;
		$expected = USDTPay_Validator::amount_to_base_units( $amount, $decimals );
		// 1 confirmation requested; the verifier applies its per-network
		// finality floor and reports finality_met/required_confirmations.
		$result = $verifier->verify( $network_id, $normalized, $address, $amount, 1, usdtpay_verifier_context( $order, $network_id ) );
		if ( 'unavailable' === $result['status'] ) {
			$unavailable_nets[] = $network_id;
			continue;
		}
		$checked_networks[] = $network_id;
		$received = isset( $result['received_base_units'] ) ? (string) $result['received_base_units'] : '0';
		$exact    = null !== $expected && '0' !== $received
			&& 0 === USDTPay_Validator::decimal_compare( $received, $expected );
		if ( $exact && in_array( $result['status'], array( 'ok', 'pending_confirmations' ), true ) ) {
			$matches[] = array(
				'network'                => $network_id,
				'txid'                   => $normalized,
				'status'                 => $result['status'],
				'confirmations'          => isset( $result['confirmations'] ) ? (int) $result['confirmations'] : 0,
				'required_confirmations' => isset( $result['required_confirmations'] ) ? (int) $result['required_confirmations'] : 0,
				// Absent finality is NOT finality: fail closed.
				'finality_met'           => isset( $result['finality_met'] ) && (bool) $result['finality_met'],
				'corroborated'           => isset( $result['corroborated'] ) && (bool) $result['corroborated'],
				'tx_timestamp'           => isset( $result['tx_timestamp'] ) ? (int) $result['tx_timestamp'] : 0,
				'received_base_units'    => $received,
				'http_status'            => isset( $result['http_status'] ) ? (int) $result['http_status'] : 0,
				'retry_after'            => isset( $result['retry_after'] ) ? (int) $result['retry_after'] : 0,
			);
		} elseif ( in_array( $result['status'], array( 'wrong_amount', 'pending_confirmations' ), true )
			&& '0' !== $received && ! $exact ) {
			// Visible for reconciliation, NEVER claimed from here: not
			// this order's unique amount, so it does not bind to this
			// order. Pending mismatches ride along too: an exact
			// accepted-remainder on its payment network
			// (remaining_network) is a mismatch against the full
			// amount and must be claimable only through the gated
			// remainder path in phase B, with finality/corroboration
			// and Retry-After intact.
			$mismatches[] = array(
				'network'                => $network_id,
				'txid'                   => $normalized,
				'status'                 => $result['status'],
				'confirmations'          => isset( $result['confirmations'] ) ? (int) $result['confirmations'] : 0,
				'required_confirmations' => isset( $result['required_confirmations'] ) ? (int) $result['required_confirmations'] : 0,
				'finality_met'           => isset( $result['finality_met'] ) && (bool) $result['finality_met'],
				'corroborated'           => isset( $result['corroborated'] ) && (bool) $result['corroborated'],
				'tx_timestamp'           => isset( $result['tx_timestamp'] ) ? (int) $result['tx_timestamp'] : 0,
				'received_base_units'    => $received,
				'expected_amount'        => $amount,
				'http_status'            => isset( $result['http_status'] ) ? (int) $result['http_status'] : 0,
				'retry_after'            => isset( $result['retry_after'] ) ? (int) $result['retry_after'] : 0,
			);
		}
	}
	} finally {
		if ( method_exists( $verifier, 'set_operation_deadline' ) ) {
			$verifier->set_operation_deadline( $previous_deadline );
		}
	}
	return array(
		'matches'              => $matches,
		'amount_mismatches'    => $mismatches,
		'unavailable'          => array() !== $unavailable_nets,
		'budget_exhausted'     => $budget_exhausted,
		'checked_networks'     => $checked_networks,
		'unavailable_networks' => $unavailable_nets,
		'fingerprint'          => $fingerprint,
	);
}

/* -------------------------------------------------------------------------
 * Payment verification
 * ---------------------------------------------------------------------- */

/**
 * Verify an order's submitted TXID and complete the order when valid.
 *
 * Shared by the customer form handler, admin re-verification and cron.
 * Guards (all re-checked on a fresh order copy under a per-order lock,
 * before AND after the slow RPC call):
 *  - payment method must be usdtpay;
 *  - already-paid marker (meta/date_paid/is_paid) blocks a second payment;
 *  - only pending/on-hold inside the payment window auto-pay; cancelled,
 *    refunded, failed, other terminal states and late payments are
 *    classified for manual reconciliation, never auto-paid;
 *  - a payment submitted in-window that is still confirming may complete
 *    after the window (grace), everything else late goes to review.
 * The TXID is persisted before verification so a crash/RPC outage never
 * loses it; partial payments accumulate across TXIDs, each claimed.
 *
 * @param WC_Order $order Order.
 * @param string   $txid  Raw submitted txid (or per-order test token).
 * @param array    $args  Optional: source (customer|cron|admin), lock_timeout.
 * @return array{status:string,message:string}
 */
function usdtpay_verify_order_payment( $order, $txid, $args = array() ) {
	if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) || ! method_exists( $order, 'get_payment_method' ) ) {
		return array( 'status' => 'invalid_order', 'message' => __( 'Invalid order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
	}
	if ( 'usdtpay' !== $order->get_payment_method() ) {
		return array( 'status' => 'invalid_order', 'message' => __( 'This order was not placed with Zorvanx Payment Gateway for USDT.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
	}
	if ( ! is_string( $txid ) || strlen( trim( $txid ) ) > USDTPAY_MAX_TXID_LENGTH ) {
		return array(
			'status'  => 'invalid',
			'message' => __( 'That transaction ID does not have the right format for this network. Copy it exactly from your wallet or block explorer.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
		);
	}
	$txid         = trim( $txid );
	$order_id     = (int) $order->get_id();
	$lock_name    = 'usdtpay_o_' . $order_id;
	$lock_timeout = isset( $args['lock_timeout'] ) ? (int) $args['lock_timeout'] : 5;

	/* Phase A: guards + persist TXID, under lock. */
	if ( ! usdtpay_acquire_lock( $lock_name, $lock_timeout ) ) {
		return array(
			'status'  => 'busy',
			'message' => __( 'Another verification for this order is in progress. Please wait a moment and try again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
		);
	}
	try {
		$context = usdtpay_verify_phase_a( $order, $txid );
	} finally {
		usdtpay_release_lock( $lock_name );
	}
	if ( isset( $context['final'] ) ) {
		return $context['final'];
	}

	/* RPC verification outside the order lock (slow; must not block the
	 * order), bounded by a global in-flight semaphore so parallel
	 * submissions cannot amplify RPC without limit. */
	$slot = '';
	$slot_ids = ! empty( $args['cron'] ) ? array( 8 ) : range( 0, 7 );
	foreach ( $slot_ids as $i ) {
		if ( usdtpay_acquire_lock( 'usdtpay_verify_slot_' . $i, 0 ) ) {
			$slot = 'usdtpay_verify_slot_' . $i;
			break;
		}
	}
	if ( '' === $slot ) {
		// Busy must not postpone the provisional schedule phase A set:
		// pull it in so cron retries soon instead of in 15 minutes.
		if ( usdtpay_acquire_lock( $lock_name, 0 ) ) {
			try {
				$busy_order = usdtpay_fresh_order( $order_id, $order );
				$next = (int) $busy_order->get_meta( '_usdtpay_next_check_at' );
				$busy_order->update_meta_data( '_usdtpay_next_check_at', $next > 0 ? min( $next, time() + 2 * MINUTE_IN_SECONDS ) : time() + 2 * MINUTE_IN_SECONDS );
				$busy_order->save();
			} finally {
				usdtpay_release_lock( $lock_name );
			}
		}
		return array(
			'status'  => 'busy',
			'message' => __( 'Your transaction ID was saved and will be verified automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
		);
	}
	$verifier = null;
	try {
		$started   = microtime( true );
		$detection = null;
		$verifier  = new USDTPay_Verifier();
		// Sweep budget is reserved: even if the primary eats its whole
		// window, the sweep gets its own bounded slice (total capped),
		// so a slow primary cannot starve wrong-network detection in
		// every pass. Networks not reached are requeued, never marked.
		$cron_deadline = isset( $args['deadline'] ) ? (float) $args['deadline'] : 0;
		// One operation deadline for the whole verification (primary +
		// configured-address check + sweep), submit, admin and cron
		// alike: no verify() inside may restart a fresh budget past
		// it, and a cron pass deadline bounds it further. Cleared in
		// the finally below so no cap is ever left on the instance.
		$operation_deadline = $started + 40;
		if ( $cron_deadline > 0 ) {
			$operation_deadline = min( $operation_deadline, $cron_deadline );
		}
		$verifier->set_operation_deadline( $operation_deadline );
		$sweep = static function ( $primary_ended ) use ( $context, $txid, $started, $verifier, $cron_deadline ) {
			$only = isset( $context['sweep_remaining'] ) ? $context['sweep_remaining'] : null;
			if ( is_array( $only ) && array() === $only ) {
				return null; // Already swept under the current configuration.
			}
			$deadline = min( $started + 40, max( $started + 25, $primary_ended + 12 ) );
			if ( $cron_deadline > 0 ) {
				// Cron budget bounds the sweep too; unreached networks
				// are requeued by detection, never marked checked.
				$deadline = min( $deadline, $cron_deadline );
			}
			return usdtpay_detect_wrong_network_detailed(
				$context['order'],
				$txid,
				isset( $context['sweep_exclude'] ) && '' !== (string) $context['sweep_exclude']
					? (string) $context['sweep_exclude'] : $context['network'],
				array( 'deadline' => $deadline, 'only' => $only, 'verifier' => $verifier )
			);
		};
		if ( ! empty( $context['wrongnet_only'] ) ) {
			$detection = $sweep( $started );
			$result    = array( 'status' => 'invalid_format', 'confirmations' => 0, 'received_base_units' => '0', 'finality_met' => false );
		} else {
			$result = $verifier->verify(
				$context['network'],
				$context['normalized'],
				$context['address'],
				$context['amount'],
				$context['min_conf'],
				usdtpay_verifier_context( $context['order'], $context['network'], true )
			);
			$primary_ended = microtime( true );
			// STOP divergence: an exact payment to the CURRENT configured
			// address of the order's own network must be visible and
			// claimable for review, never invisible/wrong_recipient and
			// never auto-paid (config may have been changed by an attacker).
			if ( usdtpay_snapshot_mismatch( $context['network'], $context['address'] )
				&& in_array( $result['status'], array( 'not_found', 'no_usdt', 'wrong_recipient', 'failed', 'wrong_amount', 'needs_review', 'unavailable' ), true ) ) {
				$configured = usdtpay_configured_networks();
				if ( isset( $configured[ $context['network'] ] ) ) {
					$cfg_result = $verifier->verify(
						$context['network'],
						$context['normalized'],
						$configured[ $context['network'] ],
						$context['amount'],
						1,
						usdtpay_verifier_context( $context['order'], $context['network'], true )
					);
					$cfg_received = isset( $cfg_result['received_base_units'] ) ? (string) $cfg_result['received_base_units'] : '0';
					$cfg_config   = USDTPay_Networks::get( $context['network'] );
					$cfg_expected = null !== $cfg_config
						? USDTPay_Validator::amount_to_base_units( $context['amount'], $cfg_config['decimals'] ) : null;
					if ( null !== $cfg_expected && '0' !== $cfg_received
						&& 0 === USDTPay_Validator::decimal_compare( $cfg_received, $cfg_expected )
						&& in_array( $cfg_result['status'], array( 'ok', 'pending_confirmations' ), true ) ) {
						$detection = array(
							'matches'              => array( array(
								'network'                => $context['network'],
								'txid'                   => $context['normalized'],
								'status'                 => $cfg_result['status'],
								'confirmations'          => isset( $cfg_result['confirmations'] ) ? (int) $cfg_result['confirmations'] : 0,
								'required_confirmations' => isset( $cfg_result['required_confirmations'] ) ? (int) $cfg_result['required_confirmations'] : 0,
								'finality_met'           => isset( $cfg_result['finality_met'] ) && (bool) $cfg_result['finality_met'],
								'corroborated'           => isset( $cfg_result['corroborated'] ) && (bool) $cfg_result['corroborated'],
								'tx_timestamp'           => isset( $cfg_result['tx_timestamp'] ) ? (int) $cfg_result['tx_timestamp'] : 0,
								'received_base_units'    => $cfg_received,
								'http_status'            => isset( $cfg_result['http_status'] ) ? (int) $cfg_result['http_status'] : 0,
								'retry_after'            => isset( $cfg_result['retry_after'] ) ? (int) $cfg_result['retry_after'] : 0,
								'kind'                   => 'configured_address',
							) ),
							'amount_mismatches'    => array(),
							'unavailable'          => false,
							'budget_exhausted'     => false,
							'checked_networks'     => array(),
							'unavailable_networks' => array(),
							'fingerprint'          => usdtpay_config_fingerprint(),
						);
					}
				}
			}
			// Sweep in every case not already swept (exact primary too:
			// the same hash may also have paid another network, and that
			// exact payment must be claimed, not left replayable).
			if ( null === $detection && empty( $context['wrongnet_checked'] ) ) {
				$detection = $sweep( $primary_ended );
			}
		}
	} finally {
		if ( null !== $verifier ) {
			$verifier->set_operation_deadline( null );
		}
		usdtpay_release_lock( $slot );
	}

	/* Phase B: re-read, re-check guards, claim/complete/classify, under lock. */
	if ( ! usdtpay_acquire_lock( $lock_name, 10 ) ) {
		return array(
			'status'  => 'busy',
			'message' => __( 'Your transaction ID was saved and will be verified automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
		);
	}
	try {
		return usdtpay_verify_phase_b( $context, $txid, $result, $detection );
	} finally {
		usdtpay_release_lock( $lock_name );
	}
}

/**
 * Review reason for an order right now: '' when auto-pay is allowed.
 *
 * @param WC_Order $order      Fresh order.
 * @param string   $normalized Normalized txid (for confirming grace).
 * @return string
 */
function usdtpay_review_reason( $order, $normalized ) {
	$status = $order->get_status();
	if ( ! in_array( $status, array( 'pending', 'on-hold' ), true ) ) {
		return in_array( $status, array( 'cancelled', 'refunded', 'failed' ), true ) ? $status : 'terminal_status';
	}
	// STOP divergence: snapshot is no longer the configured wallet.
	if ( usdtpay_snapshot_mismatch( (string) $order->get_meta( '_usdtpay_network' ), (string) $order->get_meta( '_usdtpay_address' ) ) ) {
		return 'address_changed';
	}
	$expires = (int) $order->get_meta( '_usdtpay_expires_at' );
	if ( $expires > 0 && time() > $expires ) {
		// Grace: submitted inside the window and still confirming (or a
		// partial already recorded) may finish after the window.
		$network    = (string) $order->get_meta( '_usdtpay_network' );
		$first_seen = '' !== $normalized ? usdtpay_txid_first_seen( $order, $network, $normalized ) : 0;
		if ( $first_seen > 0 && $first_seen <= $expires
			&& ( 'confirming' === (string) $order->get_meta( '_usdtpay_status' )
				|| array() !== usdtpay_partial_payments( $order ) ) ) {
			return '';
		}
		return 'late';
	}
	return '';
}

/**
 * Networks still to sweep for a TXID under the current configuration.
 * Marks are `sweepkey|config_fingerprint|network|timestamp`, so adding
 * a network or rotating an address re-sweeps exactly the affected
 * networks, and the invalid-format route is marked by raw-TXID hash
 * like any other. Marks expire after one hour: a cross-network
 * payment submitted before it propagated (endpoint answered
 * not_found) must be re-swept later, never marked done forever.
 * Legacy marks without a timestamp are treated as expired.
 *
 * @param WC_Order $order     Order.
 * @param string   $sweep_key Hash of normalized (or raw) txid.
 * @param string   $exclude   Order network.
 * @return array<int,string>
 */
function usdtpay_sweep_remaining( $order, $sweep_key, $exclude ) {
	$fingerprint = usdtpay_config_fingerprint();
	$checked     = usdtpay_meta_list( $order, '_usdtpay_wrongnet_checked' );
	$remaining   = array();
	foreach ( array_keys( usdtpay_configured_networks() ) as $network_id ) {
		if ( $network_id === $exclude ) {
			continue;
		}
		$prefix   = $sweep_key . '|' . $fingerprint . '|' . $network_id . '|';
		$is_fresh = false;
		foreach ( $checked as $mark ) {
			if ( is_string( $mark ) && 0 === strpos( $mark, $prefix ) ) {
				$marked_at = (int) substr( $mark, strlen( $prefix ) );
				if ( $marked_at > 0 && time() - $marked_at < HOUR_IN_SECONDS ) {
					$is_fresh = true;
					break;
				}
			}
		}
		if ( ! $is_fresh ) {
			$remaining[] = $network_id;
		}
	}
	return $remaining;
}

/**
 * Phase A of verification (caller holds the order lock).
 *
 * @param WC_Order $order Passed order.
 * @param string   $txid  Trimmed submitted txid/token.
 * @return array Context, or array{final:array} when already decided.
 */
function usdtpay_verify_phase_a( $order, $txid ) {
	$fresh = usdtpay_fresh_order( (int) $order->get_id(), $order );
	if ( 'usdtpay' !== $fresh->get_payment_method() ) {
		return array( 'final' => array( 'status' => 'invalid_order', 'message' => __( 'This order was not placed with Zorvanx Payment Gateway for USDT.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ) );
	}
	$network = (string) $fresh->get_meta( '_usdtpay_network' );
	$address = (string) $fresh->get_meta( '_usdtpay_address' );
	$amount  = (string) $fresh->get_meta( '_usdtpay_expected_amount' );
	$config  = USDTPay_Networks::get( $network );

	/* Test token path (never the public word "test"). */
	if ( usdtpay_is_test_form( $txid ) ) {
		return array( 'final' => usdtpay_verify_test_token( $fresh, $txid ) );
	}

	$normalized = null !== $config ? USDTPay_Validator::normalize_txid( $txid, $network ) : '';
	// Adopt a legacy displaced primary into the follow marker BEFORE
	// any branch can overwrite last_submitted with a bogus TXID.
	$is_follow_submission = '' !== $normalized && usdtpay_is_follow_txid( $fresh, $network, $normalized );
	if ( $is_follow_submission && '' === usdtpay_follow_txid( $fresh ) ) {
		$fresh->update_meta_data( '_usdtpay_follow_txid', $normalized );
		$fresh->update_meta_data( '_usdtpay_follow_since', time() );
		$fresh->save();
	}
	$min_conf   = max( 1, min( 100, absint( usdtpay_gateway_option( 'confirmations', 3 ) ) ) );
	$sweep_key  = hash( 'sha256', '' !== $normalized ? $normalized : $txid );
	$base_ctx   = array(
		'order'            => $fresh,
		'network'          => $network,
		'address'          => $address,
		'amount'           => $amount,
		'normalized'       => $normalized,
		'min_conf'         => $min_conf,
		'sweep_key'        => $sweep_key,
		'previous_status'  => (string) $fresh->get_meta( '_usdtpay_status' ),
		'previous_primary' => (string) $fresh->get_meta( '_usdtpay_txid' ),
		'is_follow'        => $is_follow_submission,
	);

	/* Crash/veto rescue: paid marker or completion flag without
	 * date_paid. Re-completing is idempotent and needs no RPC. */
	$meta_status = (string) $fresh->get_meta( '_usdtpay_status' );
	if ( in_array( $fresh->get_status(), array( 'pending', 'on-hold' ), true )
		&& ( '1' === (string) $fresh->get_meta( '_usdtpay_completion_pending' )
			|| ( in_array( $meta_status, array( 'paid', 'paid_manual', 'paid_test' ), true )
				&& ! ( method_exists( $fresh, 'get_date_paid' ) && $fresh->get_date_paid() ) ) ) ) {
		if ( usdtpay_rescue_completion( $fresh ) ) {
			$primary = (string) $fresh->get_meta( '_usdtpay_txid' );
			if ( '' === $normalized || $normalized === $primary ) {
				$is_test = 'paid_test' === (string) $fresh->get_meta( '_usdtpay_status' );
				return array( 'final' => array(
					'status'  => 'ok',
					'message' => $is_test
						? __( 'Test payment accepted.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
						: __( 'Payment verified on-chain. Thank you!', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				) );
			}
			// Rescued, and a different TXID was submitted: fall through to
			// second-payment verification below on the now-paid order.
			$fresh = usdtpay_fresh_order( (int) $fresh->get_id(), $fresh );
			$base_ctx['order'] = $fresh;
		} else {
			$reason = (string) $fresh->get_meta( '_usdtpay_review_reason' );
			if ( 'address_changed' === $reason || 'payment_complete_failed' === $reason ) {
				return array(
					'final' => array(
						'status'  => 'needs_review',
						'message' => __( 'We found your payment, but this order needs manual review by the store before it can be confirmed. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					),
				);
			}
		}
	}

	/* Already paid: a different TXID is verified (primary + sweep) and an
	 * exact unique-amount second payment is claimed/registered for
	 * refund reconciliation; the order is never re-completed. The
	 * displaced primary in follow-up is the exception to "different":
	 * after a no-payment acceptance it IS the restored primary meta,
	 * yet it never paid the order and must still be verified/claimed
	 * as a possible second payment. */
	if ( usdtpay_order_is_paid( $fresh ) ) { // Refunded too: a new exact payment registers as refundable second, never re-completes.
		$primary   = (string) $fresh->get_meta( '_usdtpay_txid' );
		$detected  = (string) $fresh->get_meta( '_usdtpay_detected_txid' );
		$is_follow = usdtpay_is_follow_txid( $fresh, $network, $normalized );
		$owner     = '' !== $normalized ? usdtpay_claim_owner( $network, $normalized ) : 0;
		// Manual-accept sweep: the accepted TXID was claimed on the
		// admin-confirmed network, which may not be the order
		// network. Sweep every OTHER configured network (order
		// network included) for a same-hash exact copy instead of
		// answering already_paid from the primary meta.
		foreach ( usdtpay_sweep_pending_entries( $fresh ) as $sweep_entry ) {
			if ( '' === $normalized
				|| strtolower( (string) $sweep_entry['txid'] ) !== strtolower( $normalized ) ) {
				continue;
			}
			$sweep_exclude = isset( $sweep_entry['network'] ) && is_string( $sweep_entry['network'] )
				&& null !== USDTPay_Networks::get( $sweep_entry['network'] )
				? $sweep_entry['network'] : $network;
			$remaining = usdtpay_sweep_remaining( $fresh, $sweep_key, $sweep_exclude );
			if ( array() === $remaining ) {
				usdtpay_clear_sweep_pending( $fresh, (string) $sweep_entry['txid'] );
				$fresh->save();
				break;
			}
			usdtpay_record_txid_seen( $fresh, $network, $normalized, 'second_payment_submitted' );
			$fresh->update_meta_data( '_usdtpay_last_submitted_txid', $normalized );
			$fresh->update_meta_data( '_usdtpay_last_check', time() );
			$fresh->save();
			return array_merge(
				$base_ctx,
				array(
					'wrongnet_only'       => true,
					'wrongnet_checked'    => false,
					'sweep_remaining'     => $remaining,
					'sweep_exclude'       => $sweep_exclude,
					'already_paid_second' => true,
				)
			);
		}
		if ( '' !== $normalized && $owner === (int) $fresh->get_id() ) {
			// Already claimed for this order. Fall through only while
			// bookkeeping is unfinished: a pending second entry to
			// settle/correct, or a follow TXID whose other-network
			// sweep never completed (same hash may have paid there).
			$pending_entry = false;
			foreach ( usdtpay_meta_list( $fresh, '_usdtpay_second_payments' ) as $entry ) {
				if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'], $entry['state'] )
					&& $entry['network'] === $network && $entry['txid'] === $normalized
					&& 'pending' === $entry['state'] ) {
					$pending_entry = true;
				}
			}
			$sweep_open = array() !== usdtpay_sweep_remaining( $fresh, $sweep_key, $network );
			if ( ! $sweep_open ) {
				foreach ( usdtpay_sweep_pending_entries( $fresh ) as $sweep_entry ) {
					$entry_key = hash( 'sha256', $sweep_entry['txid'] );
					$entry_exclude = isset( $sweep_entry['network'] ) && is_string( $sweep_entry['network'] )
						&& null !== USDTPay_Networks::get( $sweep_entry['network'] )
						? $sweep_entry['network'] : $network;
					if ( array() !== usdtpay_sweep_remaining( $fresh, $entry_key, $entry_exclude ) ) {
						$sweep_open = true;
						break;
					}
				}
				if ( ! $sweep_open && array() !== usdtpay_sweep_pending_entries( $fresh ) ) {
					// Stale entries (swept everywhere): clear so they
					// cannot hold the schedule open forever (R5-03-03a).
					$fresh->delete_meta_data( '_usdtpay_sweep_pending' );
					$fresh->save();
				}
			}
			if ( ! $pending_entry && ! $sweep_open ) {
				if ( $is_follow ) {
					usdtpay_clear_follow_txid( $fresh, $network, $normalized );
					if ( ! usdtpay_has_pending_second( $fresh ) ) {
						$fresh->update_meta_data( '_usdtpay_next_check_at', 0 );
					}
					$fresh->save();
				}
				return array( 'final' => array( 'status' => 'already_paid', 'message' => __( 'This order is already paid.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ) );
			}
		} elseif ( '' !== $normalized && ! $is_follow
			&& in_array( $normalized, array( $primary, $detected ), true ) ) {
			return array( 'final' => array( 'status' => 'already_paid', 'message' => __( 'This order is already paid.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ) );
		}
		if ( null === $config || ! USDTPay_Networks::is_valid_address( $network, $address )
			|| null === USDTPay_Validator::amount_to_base_units( $amount, $config['decimals'] ) ) {
			usdtpay_record_txid_seen( $fresh, $network, '' !== $normalized ? $normalized : $txid, 'already_paid' );
			if ( $is_follow ) {
				// Snapshot unusable right now: keep following with a
				// long backoff instead of re-checking every cron run.
				$fresh->update_meta_data( '_usdtpay_next_check_at', time() + 6 * HOUR_IN_SECONDS );
			}
			$fresh->save();
			return array( 'final' => array( 'status' => 'already_paid', 'message' => __( 'This order is already paid.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ) );
		}
		if ( $is_follow && '' === usdtpay_follow_txid( $fresh ) ) {
			// Adopt a legacy (pre-marker) displaced primary so its
			// resolution is recorded exactly like a marked one.
			$fresh->update_meta_data( '_usdtpay_follow_txid', $normalized );
			$fresh->update_meta_data( '_usdtpay_follow_since', time() );
		}
		usdtpay_record_txid_seen( $fresh, $network, '' !== $normalized ? $normalized : $txid, 'second_payment_submitted' );
		$fresh->update_meta_data( '_usdtpay_last_submitted_txid', '' !== $normalized ? $normalized : $txid );
		$fresh->update_meta_data( '_usdtpay_last_check', time() );
		$fresh->save();
		$remaining = usdtpay_sweep_remaining( $fresh, $sweep_key, $network );
		return array_merge(
			$base_ctx,
			array(
				'wrongnet_only'       => '' === $normalized,
				'wrongnet_checked'    => array() === $remaining,
				'sweep_remaining'     => $remaining,
				'already_paid_second' => true,
			)
		);
	}

	if ( null === $config || ! USDTPay_Networks::is_valid_address( $network, $address )
		|| null === USDTPay_Validator::amount_to_base_units( $amount, $config['decimals'] ) ) {
		return array(
			'final' => array(
				'status'  => 'invalid',
				'message' => __( 'This order has no valid USDT payment details. Contact the store with your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			),
		);
	}

	if ( '' === $normalized ) {
		// Maybe a valid TXID for another network (e.g. Solana signature on
		// an EVM order): persist the submission, then sweep other networks.
		$fresh->update_meta_data( '_usdtpay_last_submitted_txid', $txid );
		$fresh->update_meta_data( '_usdtpay_last_check', time() );
		if ( (int) $fresh->get_meta( '_usdtpay_next_check_at' ) <= time() ) {
			$fresh->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
		}
		$fresh->save();
		$remaining = usdtpay_sweep_remaining( $fresh, $sweep_key, $network );
		return array_merge(
			$base_ctx,
			array(
				'wrongnet_only'    => true,
				'wrongnet_checked' => array() === $remaining,
				'sweep_remaining'  => $remaining,
			)
		);
	}

	/* Terminal classification for this same TXID: answer from meta, no
	 * RPC sweep and no repeated notes (cron/customer retries). Retryable
	 * reasons are exceptions: payment_complete_failed rescues above, and
	 * address_changed re-verifies once the configuration matches again. */
	$meta_status = (string) $fresh->get_meta( '_usdtpay_status' );
	if ( in_array( $meta_status, array( 'wrong_network', 'overpaid', 'needs_review' ), true )
		&& in_array( $normalized, array( (string) $fresh->get_meta( '_usdtpay_txid' ), (string) $fresh->get_meta( '_usdtpay_detected_txid' ) ), true ) ) {
		$reason = (string) $fresh->get_meta( '_usdtpay_review_reason' );
		$retry  = 'needs_review' === $meta_status && 'address_changed' === $reason
			&& ! usdtpay_snapshot_mismatch( $network, $address );
		if ( 'needs_review' === $meta_status && 'incoherent_snapshot' === $reason
			&& usdtpay_snapshot_coherent( $fresh, $network, $address, $amount ) ) {
			$retry = true; // Coherence restored: resume automatically.
		}
		if ( $is_follow_submission ) {
			$retry = true; // Follow semantics, never terminal-answer it.
		}
		foreach ( usdtpay_claim_retry_entries( $fresh ) as $claim_entry ) {
			if ( $claim_entry['txid'] === $normalized ) {
				$retry = true; // A queued claim retry always re-verifies.
			}
		}
		foreach ( usdtpay_wrongnet_unsettled_entries( $fresh ) as $claim_entry ) {
			if ( $claim_entry['txid'] === $normalized ) {
				$retry = true; // Unsettled wrong-network match re-verifies.
			}
		}
		if ( ! $retry ) {
			// A network added/rotated since classification may hold an
			// exact match for this hash: sweep-only detection, without
			// overwriting the terminal classification if none is found.
			$remaining_sweep = usdtpay_sweep_remaining( $fresh, $sweep_key, $network );
			if ( array() !== $remaining_sweep ) {
				return array_merge(
					$base_ctx,
					array(
						'wrongnet_only'       => true,
						'wrongnet_checked'    => false,
						'sweep_remaining'     => $remaining_sweep,
						'preserve_terminal'   => $meta_status,
					)
				);
			}
			$messages = array(
				'wrong_network' => __( 'That transaction looks like a payment on another network, not the network for this order. Contact the store with your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'overpaid'      => __( 'We received more than the exact order total. The store will review and confirm your order manually; keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'needs_review'  => __( 'We found your payment, but this order needs manual review by the store before it can be confirmed. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			);
			return array( 'final' => array( 'status' => $meta_status, 'message' => $messages[ $meta_status ] ) );
		}
	}
	if ( 'underpaid' === $meta_status ) {
		$expected_units = usdtpay_amount_units18( $amount );
		$total          = usdtpay_partials_total_units18( $fresh );
		// Crash after the exact-total partial was recorded: finish now
		// instead of answering "send the remaining 0". 18-decimal
		// total so a cross-network remainder counts too.
		if ( null !== $expected_units && 0 === USDTPay_Validator::decimal_compare( $total, $expected_units ) ) {
			$review_reason = usdtpay_review_reason( $fresh, $normalized );
			if ( '' === $review_reason && ! usdtpay_snapshot_coherent( $fresh, $network, $address, $amount ) ) {
				$review_reason = 'incoherent_snapshot';
			}
			if ( '' === $review_reason && ( ! usdtpay_partials_all_claimed_by_order( $fresh )
				|| usdtpay_partials_entries_total_units18( $fresh ) !== $expected_units ) ) {
				// Meta alone never proves money: cloned/copied
				// partial entries (or another order's claims)
				// summing to the total must not auto-complete.
				$review_reason = 'partials_unbound';
			}
			// Complete with a real recorded partial TXID, never with
			// whatever (possibly bogus) TXID triggered this retry.
			$partials_list = usdtpay_partial_payments( $fresh );
			$completion_txid = array() !== $partials_list
				? (string) $partials_list[ count( $partials_list ) - 1 ]['txid']
				: (string) $fresh->get_meta( '_usdtpay_txid' );
			if ( '' === $review_reason && '' !== $completion_txid
				&& usdtpay_complete_paid_order( $fresh, $completion_txid, 'paid' ) ) {
				return array( 'final' => array( 'status' => 'ok', 'message' => __( 'Payment verified on-chain. Thank you!', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ) );
			}
			if ( '' !== $review_reason ) {
				usdtpay_flag_needs_review(
					$fresh,
					$review_reason,
					$normalized,
					sprintf(
						/* translators: 1: reason, 2: amount, 3: txid */
						__( 'Partial USDT payments add up to %2$s USDT (latest TXID %3$s) but were NOT auto-applied: order is %1$s. Needs manual reconciliation. Do not send more.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						$review_reason,
						$amount,
						$normalized
					)
				);
				$fresh->save();
			}
			return array(
				'final' => array(
					'status'  => 'needs_review',
					'message' => __( 'We found your payment, but this order needs manual review by the store before it can be confirmed. Do not send more; keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				),
			);
		}
		foreach ( usdtpay_partial_payments( $fresh ) as $entry ) {
			if ( usdtpay_partial_identity_key( (string) $entry['network'], (string) $entry['txid'] )
				=== usdtpay_partial_identity_key( $network, $normalized ) ) {
				if ( isset( $entry['kind'] ) && 'accepted_partial' === $entry['kind']
					&& '' !== trim( (string) $fresh->get_meta( '_usdtpay_remaining_amount' ) ) ) {
					return array(
						'final' => array(
							'status'  => 'underpaid',
							'message' => sprintf(
								/* translators: 1: remaining, 2: network */
								__( 'Your partial payment was accepted. Send only the remaining %1$s USDT on %2$s to the same address, then submit that transaction ID here. Do not re-send the accepted partial.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
								trim( (string) $fresh->get_meta( '_usdtpay_remaining_amount' ) ),
								usdtpay_network_label( $network )
							),
						),
					);
				}
				$remaining = null !== $expected_units ? usdtpay_decimal_subtract( $expected_units, $total ) : '0';
				// Never invite more payment into a terminal/late/diverged order.
				if ( '' !== usdtpay_review_reason( $fresh, $normalized ) ) {
					return array(
						'final' => array(
							'status'  => 'underpaid',
							'message' => sprintf(
								/* translators: 1: received, 2: expected */
								__( 'We received %1$s of %2$s USDT. This order needs manual review by the store; do not send more until they contact you. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
								usdtpay_format_base_units( $total, 18 ),
								$amount
							),
						),
					);
				}
				return array(
					'final' => array(
						'status'  => 'underpaid',
						'message' => sprintf(
							/* translators: 1: received, 2: expected, 3: remaining, 4: network */
							__( 'We received %1$s of %2$s USDT. Send the remaining %3$s USDT on %4$s to the same address, then submit that transaction ID here.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
							usdtpay_format_base_units( $total, 18 ),
							$amount,
							usdtpay_format_base_units( $remaining, 18 ),
							usdtpay_network_label( $network )
						),
					),
				);
			}
		}
	}

	/* Anti-replay pre-check with owner: another order's claim is replay;
	 * this order's own claim is a safe retry and continues. */
	$owner = usdtpay_claim_owner( $network, $normalized );
	if ( 0 !== $owner && $owner !== (int) $fresh->get_id() ) {
		usdtpay_record_txid_seen( $fresh, $network, $normalized, 'replay' );
		usdtpay_add_note_once(
			$fresh,
			'replay:' . $normalized,
			sprintf(
				/* translators: 1: txid, 2: other order id */
				__( 'TXID %1$s was submitted here but already paid order #%2$d. Rejected as replay.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$normalized,
				$owner
			)
		);
		$fresh->save();
		return array(
			'final' => array(
				'status'  => 'replay',
				'message' => __( 'This transaction was already used to pay an order. Each payment can only pay one order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			),
		);
	}

	/* Reservation ownership: backfill/extend for live orders; a live
	 * reservation owned by another order is STOP/needs_review, never a
	 * steal and never auto-pay. */
	if ( ! usdtpay_order_is_paid( $fresh )
		&& in_array( $fresh->get_status(), array( 'pending', 'on-hold' ), true )
		&& ! usdtpay_ensure_reservation_for_order( $fresh )
		&& in_array( usdtpay_ensure_reservation_reason(), array( 'conflict', 'error' ), true ) ) {
		// Conflict or unproven write error: bounded retry schedule,
		// follow attempts counted, classification preserved.
		$fresh->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
		$fresh->update_meta_data( '_usdtpay_last_submitted_txid', $normalized );
		if ( usdtpay_is_follow_txid( $fresh, $network, $normalized ) ) {
			usdtpay_follow_backoff( $fresh );
		}
		$fresh->save();
		return array(
			'final' => array(
				'status'  => 'needs_review',
				'message' => __( 'We found your payment, but this order needs manual review by the store before it can be confirmed. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			),
		);
	}

	/* Persist the TXID BEFORE verifying (crash/RPC-outage safe). A new
	 * submission never displaces an existing primary unless that primary
	 * was definitively classified as no-payment; positive classification
	 * in phase B is what promotes a corrected TXID to primary. The
	 * genuine TXID also stays in protected history either way. */
	$previous_status  = (string) $fresh->get_meta( '_usdtpay_status' );
	$previous_primary = (string) $fresh->get_meta( '_usdtpay_txid' );
	$known_before     = usdtpay_txid_first_seen( $fresh, $network, $normalized ) > 0;
	usdtpay_record_txid_seen( $fresh, $network, $normalized, 'submitted' );
	$fresh->update_meta_data( '_usdtpay_last_submitted_txid', $normalized );
	$fresh->update_meta_data( '_usdtpay_last_check', time() );
	$displace = '' === $previous_primary || $normalized === $previous_primary
		|| in_array( $previous_status, array( 'failed', 'no_usdt', 'wrong_recipient', 'expired', 'invalid_format' ), true );
	if ( $displace ) {
		$fresh->update_meta_data( '_usdtpay_txid', $normalized );
		if ( ! $known_before ) {
			$fresh->update_meta_data( '_usdtpay_check_attempts', 0 );
		}
	}
	// Provisional retry time so a crash mid-RPC still gets re-verified,
	// without degrading a protected primary's existing schedule.
	$existing_next = (int) $fresh->get_meta( '_usdtpay_next_check_at' );
	$provisional   = time() + 15 * MINUTE_IN_SECONDS;
	$fresh->update_meta_data( '_usdtpay_next_check_at', $existing_next > time() ? min( $existing_next, $provisional ) : $provisional );
	$fresh->save();

	$remaining = usdtpay_sweep_remaining( $fresh, $sweep_key, $network );
	return array_merge(
		$base_ctx,
		array(
			'wrongnet_only'    => false,
			'wrongnet_checked' => array() === $remaining,
			'sweep_remaining'  => $remaining,
			'previous_status'  => $previous_status,
			'previous_primary' => $previous_primary,
		)
	);
}

/**
 * Test-token verification (caller holds the order lock, fresh order).
 *
 * @param WC_Order $order Fresh order.
 * @param string   $token Submitted token.
 * @return array{status:string,message:string}
 */
function usdtpay_verify_test_token( $order, $token ) {
	$invalid = array(
		'status'  => 'invalid',
		'message' => __( 'That test token is not valid for this order. Ask the store admin to generate a new one from the order screen.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
	);
	if ( usdtpay_order_is_paid( $order ) ) {
		return array( 'status' => 'already_paid', 'message' => __( 'This order is already paid.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
	}
	if ( ! usdtpay_test_mode_active()
		|| 'yes' !== (string) $order->get_meta( '_usdtpay_test' )
		|| ! usdtpay_test_snapshot_current( $order )
		|| ! usdtpay_snapshot_coherent( $order, (string) $order->get_meta( '_usdtpay_network' ), (string) $order->get_meta( '_usdtpay_address' ), (string) $order->get_meta( '_usdtpay_expected_amount' ) )
		|| ! in_array( $order->get_status(), array( 'pending', 'on-hold' ), true ) ) {
		return $invalid;
	}
	$expires = (int) $order->get_meta( '_usdtpay_expires_at' );
	if ( $expires > 0 && time() > $expires ) {
		return $invalid;
	}
	// The stored hash is bound to order id + epoch (see
	// usdtpay_test_token_hash): a clone with copied meta fails here,
	// before any burn, so the original token stays live.
	$hash          = (string) $order->get_meta( '_usdtpay_test_token_hash' );
	$token_expires = (int) $order->get_meta( '_usdtpay_test_token_expires' );
	$epoch_meta    = usdtpay_scalar_string( $order->get_meta( '_usdtpay_test_token_epoch' ) );
	$epoch         = '' !== $epoch_meta ? (int) $epoch_meta : (int) $order->get_meta( '_usdtpay_test_epoch' );
	if ( '' === $hash || $token_expires <= time()
		|| $epoch !== (int) get_option( 'usdtpay_test_epoch', 0 )
		|| ! hash_equals( $hash, usdtpay_test_token_hash( $order->get_id(), $epoch, $token ) ) ) {
		return $invalid;
	}
	// Re-check window/epoch immediately before burning/completing.
	if ( ! usdtpay_test_mode_active() || ! usdtpay_test_snapshot_current( $order )
		|| ! usdtpay_snapshot_coherent( $order, (string) $order->get_meta( '_usdtpay_network' ), (string) $order->get_meta( '_usdtpay_address' ), (string) $order->get_meta( '_usdtpay_expected_amount' ) )
		|| $epoch !== (int) get_option( 'usdtpay_test_epoch', 0 ) ) {
		return $invalid;
	}
	// Single use: burn the token and its plaintext transient before completing.
	$transient_key = (string) $order->get_meta( '_usdtpay_test_token_transient' );
	if ( '' !== $transient_key ) {
		usdtpay_delete_test_token_transients( $transient_key );
		$order->delete_meta_data( '_usdtpay_test_token_transient' );
	}
	$order->delete_meta_data( '_usdtpay_test_token_hash' );
	$order->delete_meta_data( '_usdtpay_test_token_expires' );
	$order->delete_meta_data( '_usdtpay_test_token_epoch' );
	// Bound completion marker (order id + epoch + seed): rescue after
	// a veto/crash completes only this order, never a clone carrying
	// copied meta. Test mode need not still be active at rescue.
	$seed = wp_generate_password( 32, false, false );
	$order->update_meta_data( '_usdtpay_test_completion_seed', hash( 'sha256', $seed ) );
	$order->update_meta_data( '_usdtpay_test_completion_epoch', $epoch );
	$order->update_meta_data(
		'_usdtpay_completion_bound',
		usdtpay_test_completion_bound( (int) $order->get_id(), (string) $epoch, hash( 'sha256', $seed ) )
	);
	$order->update_meta_data( '_usdtpay_txid', 'test-token' );
	$order->save();
	if ( ! usdtpay_complete_paid_order( $order, 'test-token', 'paid_test' ) ) {
		return array(
			'status'  => 'needs_review',
			'message' => __( 'Test payment recorded but the order could not be completed automatically. Contact the store.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
		);
	}
	usdtpay_add_note_once(
		$order,
		'paid_test:' . $order->get_id(),
		__( 'Zorvanx Payment Gateway for USDT TEST payment (no real funds) via per-order test token.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
	);
	$order->save();
	$sent = wp_mail(
		get_option( 'admin_email' ),
		sprintf(
			/* translators: 1: site name, 2: order id */
			__( '[%1$s] USDT TEST payment completed (order #%2$d)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			get_bloginfo( 'name' ),
			$order->get_id()
		),
		sprintf(
			/* translators: %s: amount */
			__( 'TEST: an order was just completed with a Zorvanx Payment Gateway for USDT test token (amount %s USDT). No real funds were received; do not ship it as a paid order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			(string) $order->get_meta( '_usdtpay_expected_amount' )
		)
	);
	if ( ! $sent ) {
		set_transient( 'usdtpay_test_mail_failed_' . (int) $order->get_id(), 1, DAY_IN_SECONDS );
	}
	return array(
		'status'  => 'ok',
		'message' => __( 'Test payment accepted.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
	);
}

/**
 * Phase B of verification (caller holds the order lock): re-read the
 * order, re-check every guard, then claim/complete/classify.
 *
 * @param array      $context   Phase A context.
 * @param string     $txid      Raw submitted txid.
 * @param array      $result    Verifier result.
 * @param array|null $detection Wrong-network detection, if run.
 * @return array{status:string,message:string}
 */
/**
 * Growing follow backoff; increments attempts. Caller saves.
 *
 * @param WC_Order $order Order.
 * @return int Next check timestamp.
 */
function usdtpay_follow_backoff( $order, $result = array() ) {
	$attempts = (int) $order->get_meta( '_usdtpay_follow_attempts' ) + 1;
	$order->update_meta_data( '_usdtpay_follow_attempts', $attempts );
	// Per-entry age/attempts: retire runs from first attempt on the
	// entry being followed, not from enqueue or a sibling entry.
	$follow_txid = usdtpay_follow_txid( $order );
	if ( '' !== $follow_txid ) {
		$queue = usdtpay_follow_payments( $order );
		foreach ( $queue as $i => $entry ) {
			if ( strtolower( $entry['txid'] ) === strtolower( $follow_txid ) ) {
				if ( empty( $queue[ $i ]['first_attempt_at'] ) ) {
					$queue[ $i ]['first_attempt_at'] = time();
				}
				$queue[ $i ]['attempts'] = max( (int) ( $entry['attempts'] ?? 0 ) + 1, $attempts );
			}
		}
		usdtpay_set_meta_list( $order, '_usdtpay_follow_payments', $queue, 32 );
	}
	$base = min( 6 * HOUR_IN_SECONDS, 15 * MINUTE_IN_SECONDS * ( 2 ** min( $attempts - 1, 5 ) ) );
	// Provider Retry-After (403/429) raises the follow schedule too:
	// a rate-limited endpoint is never hammered on the base cadence.
	if ( is_array( $result ) && array() !== $result
		&& method_exists( 'USDTPay_Verifier', 'retry_delay_seconds' ) ) {
		$base = max( $base, USDTPay_Verifier::retry_delay_seconds( $result, $attempts - 1 ) );
	}
	return time() + $base;
}

/**
 * Latest provider-driven retry instant across detection entries
 * (exact matches / amount mismatches carrying http_status +
 * retry_after from the verifier), or 0 when none applies.
 *
 * @param array $entries Detection entries.
 * @param int   $attempts Previous check attempts.
 * @return int Unix timestamp or 0.
 */
function usdtpay_detection_retry_at( $entries, $attempts = 0 ) {
	$latest = 0;
	foreach ( (array) $entries as $entry ) {
		if ( ! is_array( $entry ) || ! method_exists( 'USDTPay_Verifier', 'retry_delay_seconds' ) ) {
			continue;
		}
		$http = isset( $entry['http_status'] ) ? (int) $entry['http_status'] : 0;
		if ( 403 !== $http && 429 !== $http ) {
			continue;
		}
		$latest = max( $latest, time() + USDTPay_Verifier::retry_delay_seconds( $entry, $attempts ) );
	}
	return $latest;
}

function usdtpay_verify_phase_b( $context, $txid, $result, $detection ) {
	$order      = usdtpay_fresh_order( (int) $context['order']->get_id(), $context['order'] );
	$network    = $context['network'];
	$amount     = $context['amount'];
	$normalized = $context['normalized'];
	$min_conf   = (int) $context['min_conf'];
	$config     = USDTPay_Networks::get( $network );
	$decimals   = null !== $config ? (int) $config['decimals'] : 6;
	$expected   = null !== $config ? USDTPay_Validator::amount_to_base_units( $amount, $decimals ) : null;
	$status     = isset( $result['status'] ) ? (string) $result['status'] : 'unavailable';
	$conf       = isset( $result['confirmations'] ) ? (int) $result['confirmations'] : 0;
	$received   = isset( $result['received_base_units'] ) ? (string) $result['received_base_units'] : '0';
	$matches    = is_array( $detection ) && isset( $detection['matches'] ) ? $detection['matches'] : array();
	$mismatches = is_array( $detection ) && isset( $detection['amount_mismatches'] ) ? $detection['amount_mismatches'] : array();
	// Finality contract: an 'ok' without finality is still confirming.
	// Absent finality is NOT finality: fail closed to confirming.
	$finality_met = isset( $result['finality_met'] ) && (bool) $result['finality_met'];
	$required_conf = isset( $result['required_confirmations'] ) && (int) $result['required_confirmations'] > 0
		? (int) $result['required_confirmations'] : $min_conf;
	if ( 'ok' === $status && ! $finality_met ) {
		$status = 'pending_confirmations';
	}

	// Lock ownership + snapshot revalidation after the slow RPC: if the
	// MySQL session died (lock lost) or the snapshot changed under us,
	// do not claim/complete on stale authority; requeue.
	if ( ! usdtpay_lock_still_held( 'usdtpay_o_' . (int) $order->get_id() )
		|| (string) $order->get_meta( '_usdtpay_network' ) !== $network
		|| (string) $order->get_meta( '_usdtpay_address' ) !== (string) $context['address']
		|| (string) $order->get_meta( '_usdtpay_expected_amount' ) !== $amount ) {
		$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
		$order->save();
		return array(
			'status'  => 'busy',
			'message' => __( 'Your transaction ID was saved and will be verified automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
		);
	}

	$order->update_meta_data( '_usdtpay_last_check', time() );
	if ( '' !== $normalized ) {
		usdtpay_record_txid_seen( $order, $network, $normalized, $status, $received );
	}
	// Sweep incompleteness is a persistent marker, resumed by cron in
	// every state (paid/overpaid/needs_review included), not just a
	// next_check_at that terminal branches clear.
	$sweep_txid = '' !== $normalized ? $normalized : $txid;
	if ( is_array( $detection ) && ( ! empty( $detection['unavailable'] ) || ! empty( $detection['budget_exhausted'] ) ) ) {
		usdtpay_mark_sweep_pending( $order, $sweep_txid, true );
	} elseif ( is_array( $detection ) ) {
		usdtpay_mark_sweep_pending( $order, $sweep_txid, false );
	}
	// Sweep marks per network + config fingerprint, only for networks
	// actually checked and only when no exact match is pending claim/
	// finality (a claim error must re-sweep, never mark done).
	$pending_match = false;
	foreach ( $matches as $match ) {
		if ( empty( $match['finality_met'] ) || 'pending_confirmations' === $match['status'] ) {
			$pending_match = true;
		}
	}
	if ( is_array( $detection ) && isset( $context['sweep_key'] ) && array() === $matches ) {
		// Marks carry the fingerprint captured while sweeping, not a
		// recalculation after a possible config rotation during RPC.
		$fingerprint = isset( $detection['fingerprint'] ) ? (string) $detection['fingerprint'] : usdtpay_config_fingerprint();
		$checked     = usdtpay_meta_list( $order, '_usdtpay_wrongnet_checked' );
		foreach ( (array) ( isset( $detection['checked_networks'] ) ? $detection['checked_networks'] : array() ) as $checked_net ) {
			$checked[] = $context['sweep_key'] . '|' . $fingerprint . '|' . $checked_net . '|' . time();
		}
		$checked = array_values( array_unique( $checked ) );
		if ( count( $checked ) > 500 ) {
			// Prune other TXIDs' marks first; keep this TXID's marks.
			$mine = array_filter( $checked, static function ( $mark ) use ( $context ) {
				return is_string( $mark ) && 0 === strpos( $mark, $context['sweep_key'] . '|' );
			} );
			$others = array_values( array_diff( $checked, $mine ) );
			$checked = array_merge( array_slice( $others, -max( 0, 500 - count( $mine ) ) ), array_values( $mine ) );
		}
		usdtpay_set_meta_list( $order, '_usdtpay_wrongnet_checked', $checked, 500 );
	}
	// Exact accepted remainder on its payment network arrives as a
	// sweep mismatch against the full amount; it is NOT registered
	// as a generic mismatch here (the gated remainder path below
	// owns it, and a completed remainder must not leave mismatch
	// evidence behind).
	$remaining_amount_meta  = trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_remaining_amount' ) ) );
	$remaining_network_meta = trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_remaining_network' ) ) );
	$remaining_mismatch     = null;
	if ( '' !== $remaining_amount_meta ) {
		// Remainder exact on another network: the stamped payment
		// network, or ANY configured network where this order holds a
		// live reservation for the remainder (representable in both:
		// admin reserves on the payment network without stamping
		// remaining_network, R5-03-02c). Without an own live row it
		// stays a generic mismatch, never claimed.
		foreach ( $mismatches as $mismatch_entry ) {
			if ( $mismatch_entry['network'] === $network ) {
				continue;
			}
			$rem_cfg = USDTPay_Networks::get( $mismatch_entry['network'] );
			$rem_units = null !== $rem_cfg
				? USDTPay_Validator::amount_to_base_units( $remaining_amount_meta, (int) $rem_cfg['decimals'] ) : null;
			if ( null === $rem_units
				|| 0 !== USDTPay_Validator::decimal_compare( (string) $mismatch_entry['received_base_units'], $rem_units ) ) {
				continue;
			}
			if ( $mismatch_entry['network'] === $remaining_network_meta ) {
				$remaining_mismatch = $mismatch_entry;
				break;
			}
			$rem_addr = usdtpay_configured_networks()[ $mismatch_entry['network'] ] ?? '';
			if ( '' !== $rem_addr ) {
				$row = usdtpay_reservation_row( $mismatch_entry['network'], $rem_addr, $remaining_amount_meta, (int) $order->get_id() );
				if ( $row && (int) $row->order_id === (int) $order->get_id() && (int) $row->expires_at > time() ) {
					$remaining_mismatch = $mismatch_entry;
					break;
				}
			}
		}
	}
	$record_mismatches = array();
	foreach ( $mismatches as $mismatch_entry ) {
		if ( null !== $remaining_mismatch
			&& $mismatch_entry['network'] === $remaining_mismatch['network']
			&& $mismatch_entry['txid'] === $remaining_mismatch['txid'] ) {
			continue;
		}
		$record_mismatches[] = $mismatch_entry;
	}
	// Wrong-amount payment on another network: registered detected for
	// manual acceptance, never claimed or auto-credited.
	if ( array() !== $record_mismatches ) {
		usdtpay_set_meta_list( $order, '_usdtpay_wrongnet_amount_mismatch', $record_mismatches, 8 );
		foreach ( $record_mismatches as $mismatch_entry ) {
			usdtpay_record_detected_payment( $order, $mismatch_entry['network'], $mismatch_entry['txid'], $mismatch_entry['received_base_units'], 'amount_mismatch' );
		}
		$first_mismatch = $record_mismatches[0];
		$mismatch_cfg   = USDTPay_Networks::get( $first_mismatch['network'] );
		usdtpay_add_note_once(
			$order,
			'wrongnet_amount_mismatch:' . $first_mismatch['network'] . ':' . $first_mismatch['txid'],
			sprintf(
				/* translators: 1: received, 2: network, 3: expected, 4: txid */
				__( 'A USDT payment of %1$s was found on %2$s (TXID %4$s) but this order expects exactly %3$s USDT, so it was NOT claimed for this order. If it is yours, contact the store; do not send more until they confirm.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				usdtpay_format_base_units( $first_mismatch['received_base_units'], null !== $mismatch_cfg ? (int) $mismatch_cfg['decimals'] : 6 ),
				usdtpay_network_label( $first_mismatch['network'] ),
				$amount,
				$first_mismatch['txid']
			)
		);
	}

	$attempts = (int) $order->get_meta( '_usdtpay_check_attempts' );
	// Consume the verifier's dissent/http_status/retry_after: a
	// 429 provider delay raises the backoff (never lowers it),
	// and dissent is recorded for the admin instead of vanishing.
	if ( ! empty( $result['dissent'] ) ) {
		$order->update_meta_data( '_usdtpay_last_dissent', time() );
		usdtpay_add_note_once(
			$order,
			'verifier_dissent:' . $network . ':' . $normalized,
			__( 'USDT verification endpoints disagreed about this transaction; no credit was given on disputed evidence and verification will retry.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
		);
	}
	$backoff = static function () use ( $attempts, $result ) {
		return time() + ( method_exists( 'USDTPay_Verifier', 'retry_delay_seconds' )
			? USDTPay_Verifier::retry_delay_seconds( is_array( $result ) ? $result : array(), $attempts )
			: min( 6 * HOUR_IN_SECONDS, 15 * MINUTE_IN_SECONDS * ( 2 ** min( max( 0, $attempts ), 5 ) ) ) );
	};

	$coherent = usdtpay_snapshot_coherent( $order, $network, (string) $context['address'], $amount );
	$exact_primary = '' !== $normalized && in_array( $status, array( 'ok', 'pending_confirmations' ), true )
		&& null !== $expected && 0 === USDTPay_Validator::decimal_compare( $received, $expected );
	// Displaced primary in follow-up: on a paid order it is a possible
	// second payment even when it equals the restored primary meta.
	$is_follow = usdtpay_is_follow_txid( $order, $network, $normalized );
	// Coherence gate: before ANY auto-claim/complete/rescue/second-payment
	// claim, the snapshot must be coherent. Incoherent money evidence is
	// registered detected + needs_review, never claimed.
	if ( ! $coherent && ( $exact_primary || array() !== $matches
		|| ( 'wrong_amount' === $status && '0' !== $received ) ) ) {
		if ( '' !== $normalized && '0' !== $received ) {
			usdtpay_record_detected_payment( $order, $network, $normalized, $received, 'incoherent' );
		}
		foreach ( $matches as $match ) {
			usdtpay_record_detected_payment( $order, $match['network'], $match['txid'], $match['received_base_units'], 'incoherent' );
		}
		if ( usdtpay_order_is_paid( $order ) ) {
			usdtpay_add_note_once(
				$order,
				'second_payment_incoherent:' . $normalized,
				__( 'A further USDT payment was detected for this already-paid order but the snapshot is incoherent, so it was registered without claiming. Reconcile manually.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
			);
			if ( $is_follow ) {
				// Registered, never claimed while incoherent; keep
				// following at a long backoff in case the snapshot is
				// corrected, instead of re-checking every cron run.
				$order->update_meta_data( '_usdtpay_next_check_at', time() + 6 * HOUR_IN_SECONDS );
			}
			$order->save();
			return array( 'status' => 'already_paid', 'message' => __( 'This order is already paid.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		}
		if ( $is_follow ) {
			// Follow semantics: registered above, never claimed while
			// incoherent, and the order classification is NOT
			// overwritten by a follow TXID; keep following in case
			// the snapshot is corrected.
			$order->update_meta_data( '_usdtpay_next_check_at', usdtpay_follow_backoff( $order, $result ) );
			$order->save();
			return array(
				'status'  => 'needs_review',
				'message' => __( 'We found your payment, but this order needs manual review by the store before it can be confirmed. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			);
		}
		usdtpay_flag_needs_review(
			$order,
			'incoherent_snapshot',
			'' !== $normalized ? $normalized : ( isset( $matches[0]['txid'] ) ? $matches[0]['txid'] : '' ),
			__( 'A USDT payment was detected but the order snapshot no longer matches the order/configuration (total, currency, contract, comment or expiry), so it was NOT claimed or auto-applied. Needs manual reconciliation before fulfilment.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
		);
		$order->save();
		return array(
			'status'  => 'needs_review',
			'message' => __( 'We found your payment, but this order needs manual review by the store before it can be confirmed. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
		);
	}
	// Terminal classification preserved during a sweep-only re-check:
	// no new exact match means answer from the existing classification.
	if ( ! empty( $context['preserve_terminal'] ) && array() === $matches ) {
		$order->save();
		$terminal_messages = array(
			'wrong_network' => __( 'That transaction looks like a payment on another network, not the network for this order. Contact the store with your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'overpaid'      => __( 'We received more than the exact order total. The store will review and confirm your order manually; keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'needs_review'  => __( 'We found your payment, but this order needs manual review by the store before it can be confirmed. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
		);
		$terminal_status = (string) $context['preserve_terminal'];
		return array(
			'status'  => $terminal_status,
			'message' => isset( $terminal_messages[ $terminal_status ] ) ? $terminal_messages[ $terminal_status ] : $terminal_messages['needs_review'],
		);
	}

	/* Paid (already, or while RPC ran): claim/register an exact second
	 * payment, never re-complete. Non-exact money is registered detected
	 * for manual reconciliation, never claimed. The order's own primary
	 * payment (completed between phases) is not a second payment. */
	if ( usdtpay_order_is_paid( $order ) ) {
		$claim_failed = false;
		$pending_second = false;
		$follow_resolved = false;
		$follow_retry = false;
		$second_retry = false;
		$primary_txid  = (string) $order->get_meta( '_usdtpay_txid' );
		$detected_txid = (string) $order->get_meta( '_usdtpay_detected_txid' );
		$exact_second = array();
		if ( $exact_primary
			&& ( $is_follow || ( $normalized !== $primary_txid && $normalized !== $detected_txid ) ) ) {
			$exact_second[] = array(
				'network'             => $network,
				'txid'                => $normalized,
				'received_base_units' => $received,
				'decimals'            => $decimals,
				'finality_met'        => $finality_met && 'ok' === $status,
				'corroborated'        => ! empty( $result['corroborated'] ),
			);
		}
		$accept_network = (string) $order->get_meta( '_usdtpay_accept_network' );
		$detected_network = (string) $order->get_meta( '_usdtpay_detected_network' );
		foreach ( $matches as $match ) {
			// Exclude by network+txid: the same hash exact on another
			// network can still be a real duplicate payment. A follow
			// TXID is never excluded: it did not pay this order. The
			// payment that paid the order is excluded on ITS network:
			// accept_network+primary, or the detected pair only when it
			// is also the primary (never detected alone, which may be
			// earlier evidence of a genuine second, R5-03-06b).
			$paying_network = '' !== $accept_network ? $accept_network : $network;
			if ( ! $is_follow && $match['txid'] === $primary_txid
				&& ( $match['network'] === $paying_network
					|| ( $match['network'] === $detected_network && $detected_txid === $primary_txid
						&& $match['network'] === $paying_network ) ) ) {
				continue;
			}
			if ( ! $is_follow && $match['network'] === $network && $match['txid'] === $detected_txid ) {
				continue;
			}
			$match_cfg      = USDTPay_Networks::get( $match['network'] );
			$exact_second[] = array(
				'network'             => $match['network'],
				'txid'                => $match['txid'],
				'received_base_units' => $match['received_base_units'],
				'decimals'            => null !== $match_cfg ? (int) $match_cfg['decimals'] : 6,
				'finality_met'        => ! empty( $match['finality_met'] ) && 'pending_confirmations' !== $match['status'],
				'corroborated'        => ! empty( $match['corroborated'] ),
			);
		}
		// A previously pending second payment that now failed: correct
		// the record instead of leaving a "verified" claim standing.
		if ( in_array( $status, array( 'failed', 'wrong_recipient', 'no_usdt' ), true ) && '' !== $normalized ) {
			$seconds = usdtpay_meta_list( $order, '_usdtpay_second_payments' );
			foreach ( $seconds as $i => $entry ) {
				if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'], $entry['state'] )
					&& $entry['network'] === $network && $entry['txid'] === $normalized
					&& 'pending' === $entry['state'] ) {
					$seconds[ $i ]['state'] = $status;
					usdtpay_set_second_payments( $order, $seconds );
					usdtpay_add_note_once(
						$order,
						'second_payment_failed:' . $network . ':' . $normalized,
						sprintf(
							/* translators: 1: classification, 2: txid */
							__( 'The previously pending second payment (TXID %2$s) is now classified as %1$s on-chain. It did not settle; no refund is due for it.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
							$status,
							$normalized
						)
					);
					$order->update_meta_data( '_usdtpay_next_check_at', 0 );
				}
			}
		}
		foreach ( $exact_second as $second ) {
			if ( ! usdtpay_pending_claimable( $second ) ) {
				// Pending exact, uncorroborated: register pending +
				// detected, claim nothing, cron follows to finality.
				usdtpay_record_detected_payment( $order, $second['network'], $second['txid'], $second['received_base_units'], 'second_payment' );
				$seconds = usdtpay_meta_list( $order, '_usdtpay_second_payments' );
				$found_pending = false;
				foreach ( $seconds as $i => $entry ) {
					if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'] )
						&& $entry['network'] === $second['network'] && $entry['txid'] === $second['txid'] ) {
						if ( ! isset( $entry['state'] ) || 'final' !== $entry['state'] ) {
							$seconds[ $i ]['state'] = 'pending';
						}
						$found_pending = true;
					}
				}
				if ( ! $found_pending ) {
					$seconds[] = array( 'network' => $second['network'], 'txid' => $second['txid'], 'received_base_units' => $second['received_base_units'], 'state' => 'pending', 'at' => time() );
				}
				usdtpay_set_second_payments( $order, $seconds );
				$pending_second = true;
				if ( $is_follow && strtolower( $second['txid'] ) === strtolower( $normalized ) ) {
					$follow_retry = true;
				}
				continue;
			}
			// Reserved by another live order on that network/address:
			// register, never claim somebody else's unique amount.
			$second_address = $second['network'] === $network
				? (string) $context['address']
				: ( usdtpay_configured_networks()[ $second['network'] ] ?? '' );
			if ( '' !== $second_address
				&& usdtpay_amount_reserved_by_other( $second['network'], $second_address, $amount, (int) $order->get_id() ) ) {
				usdtpay_record_detected_payment( $order, $second['network'], $second['txid'], $second['received_base_units'], 'second_payment' );
				usdtpay_add_note_once(
					$order,
					'second_payment_reserved:' . $second['network'] . ':' . $second['txid'],
					__( 'A second exact USDT payment was detected for this already-paid order but its amount is reserved by another live order, so it was registered without claiming. Reconcile manually.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
				);
				// The reservation may expire: re-check later instead of
				// abandoning an exact payment unclaimed forever.
				$second_retry = true;
				if ( $is_follow && strtolower( $second['txid'] ) === strtolower( $normalized ) ) {
					$follow_retry = true;
				}
				continue;
			}
			$claim = usdtpay_claim_txid_detailed( $second['network'], $second['txid'], $order->get_id() );
			if ( 'error' === $claim ) {
				$claim_failed = true;
				usdtpay_queue_claim_retry( $order, $second['network'], $second['txid'] );
				continue;
			}
			usdtpay_clear_claim_retry( $order, $second['network'], $second['txid'] );
			usdtpay_record_txid_seen( $order, $second['network'], $second['txid'], 'second_payment', $second['received_base_units'] );
			// Register in the second-payments list; never overwrite the
			// detected pair of the payment that paid the order.
			$seconds = usdtpay_meta_list( $order, '_usdtpay_second_payments' );
			$found_second = false;
			foreach ( $seconds as $i => $entry ) {
				if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'] )
					&& $entry['network'] === $second['network'] && $entry['txid'] === $second['txid'] ) {
					$seconds[ $i ]['state'] = $second['finality_met'] ? 'final' : 'pending';
					$seconds[ $i ]['received_base_units'] = $second['received_base_units'];
					$found_second = true;
					break;
				}
			}
			if ( ! $found_second ) {
				$seconds[] = array(
					'network'             => $second['network'],
					'txid'                => $second['txid'],
					'received_base_units' => $second['received_base_units'],
					'state'               => $second['finality_met'] ? 'final' : 'pending',
					'at'                  => time(),
				);
			}
			usdtpay_set_second_payments( $order, $seconds );
			if ( 'replay' === $claim ) {
				if ( $is_follow && strtolower( $second['txid'] ) === strtolower( $normalized ) ) {
					$follow_resolved = true; // Claimed elsewhere: nothing to follow here.
				}
				usdtpay_add_note_once(
					$order,
					'second_payment_replay:' . $second['network'] . ':' . $second['txid'],
					sprintf(
						/* translators: 1: network, 2: txid */
						__( 'A second TXID submitted for this already-paid order (%2$s on %1$s) already paid another order. It was not claimed here.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						usdtpay_network_label( $second['network'] ),
						$second['txid']
					)
				);
				continue;
			}
			if ( ! $second['finality_met'] ) {
				// Claimed early, followed to finality by cron, but never
				// announced as verified before it settles.
				$pending_second = true;
				usdtpay_add_note_once(
					$order,
					'second_payment_pending:' . $second['network'] . ':' . $second['txid'],
					sprintf(
						/* translators: 1: amount, 2: network, 3: txid */
						__( 'A second USDT payment of %1$s USDT on %2$s is pending confirmations for this already-paid order (TXID %3$s) and was claimed for this order. It is not settled yet; it will be followed automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						usdtpay_format_base_units( $second['received_base_units'], $second['decimals'] ),
						usdtpay_network_label( $second['network'] ),
						$second['txid']
					)
				);
				continue;
			}
			$detail = sprintf(
				/* translators: 1: amount, 2: network, 3: txid */
				__( 'A second USDT payment of %1$s USDT on %2$s was verified for this already-paid order (TXID %3$s) and claimed for this order. Check whether it needs refunding.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				usdtpay_format_base_units( $second['received_base_units'], $second['decimals'] ),
				usdtpay_network_label( $second['network'] ),
				$second['txid']
			);
			if ( usdtpay_add_note_once( $order, 'second_payment:' . $second['network'] . ':' . $second['txid'], $detail ) ) {
				$order->save();
				wp_mail(
					get_option( 'admin_email' ),
					sprintf(
						/* translators: 1: site name, 2: order id */
						__( '[%1$s] Second USDT payment on paid order #%2$d', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						get_bloginfo( 'name' ),
						$order->get_id()
					),
					$detail
				);
			}
			if ( $is_follow && strtolower( $second['txid'] ) === strtolower( $normalized ) ) {
				// Exact and final, claimed for this order: follow-up done.
				$follow_resolved = true;
			}
		}
		// Non-exact second payment: registered detected, never claimed.
		if ( array() === $exact_second && '' !== $normalized
			&& ( $is_follow || $normalized !== $primary_txid )
			&& 'wrong_amount' === $status && '0' !== $received ) {
			usdtpay_record_detected_payment( $order, $network, $normalized, $received, 'second_payment' );
			usdtpay_add_note_once(
				$order,
				'second_payment_amount_mismatch:' . $network . ':' . $normalized,
				sprintf(
					/* translators: 1: amount, 2: network, 3: expected, 4: txid */
					__( 'A further USDT payment of %1$s USDT on %2$s was detected for this already-paid order (expected exactly %3$s, TXID %4$s). It was registered for manual reconciliation and NOT claimed, because a non-exact amount does not bind to this order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					usdtpay_format_base_units( $received, $decimals ),
					usdtpay_network_label( $network ),
					$amount,
					$normalized
				)
			);
		} elseif ( array() === $exact_second && '' !== $normalized
			&& ( $is_follow || $normalized !== $primary_txid ) && array() === $mismatches ) {
			usdtpay_add_note_once(
				$order,
				'second_payment_unverified:' . $normalized,
				sprintf(
					/* translators: %s: txid */
					__( 'A second TXID was submitted for this already-paid order: %s. No exact second payment was verified for it.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$normalized
				)
			);
		}
		// Displaced-primary follow-up resolution. Exact+final claimed
		// (or replayed elsewhere) resolved it in the loop above; a
		// definitively-not-a-payment classification or a final
		// non-exact amount (registered detected for manual
		// reconciliation) resolves it here. Anything unresolved
		// (not found yet, RPC down, confirming, reserved, claim or
		// sweep incomplete) keeps following with backoff: the payment
		// may still appear/settle, and the order is never re-completed.
		$sweep_unavailable = is_array( $detection ) && ! empty( $detection['unavailable'] );
		if ( $is_follow && ! $follow_resolved && ! $claim_failed && ! $pending_second ) {
			if ( in_array( $status, array( 'failed', 'wrong_recipient', 'no_usdt' ), true )
				&& array() === $matches ) {
				$follow_resolved = true;
			} elseif ( 'wrong_amount' === $status && $finality_met && '0' !== $received ) {
				$follow_resolved = true;
			} elseif ( in_array( $status, array( 'not_found', 'unavailable', 'invalid_format', 'pending_confirmations' ), true ) ) {
				$follow_retry = true;
			} else {
				$follow_owner = usdtpay_claim_owner( $network, $normalized );
				if ( 0 !== $follow_owner && $follow_owner !== (int) $order->get_id() ) {
					$follow_resolved = true; // Claimed by another order.
				} else {
					$follow_retry = true;
				}
			}
		}
		if ( $sweep_unavailable && $is_follow ) {
			// Same hash may still pay another network exact: do not
			// end follow-up until the sweep actually completes.
			$follow_resolved = false;
			$follow_retry = true;
		}
		if ( $follow_resolved ) {
			usdtpay_clear_follow_txid( $order, $network, $normalized );
		}
		if ( $claim_failed || $pending_second || $second_retry || $follow_retry
			|| $sweep_unavailable ) {
			// Claim/sweep/finality/follow incomplete: requeue so cron
			// finishes. Unresolved follow/reserved checks back off
			// exponentially instead of burning RPC every cron run.
			if ( ! $claim_failed ) {
				$order->update_meta_data(
					'_usdtpay_next_check_at',
					$follow_retry && ! $pending_second && ! $sweep_unavailable
						? usdtpay_follow_backoff( $order, $result )
						: ( $second_retry && ! $pending_second && ! $sweep_unavailable
							? $backoff() : time() + 15 * MINUTE_IN_SECONDS )
				);
			}
			$order->update_meta_data( '_usdtpay_last_submitted_txid', '' !== $normalized ? $normalized : $txid );
		} elseif ( array() === $exact_second && ! usdtpay_has_pending_second( $order )
			&& array() === usdtpay_follow_payments( $order )
			&& array() === usdtpay_claim_retry_entries( $order )
			&& array() === usdtpay_sweep_pending_entries( $order ) ) {
			// Bogus/non-exact second submission classified: clear the
			// schedule instead of re-verifying it every cron run and
			// starving a pending second behind it (R5-03-06a).
			$order->update_meta_data( '_usdtpay_next_check_at', 0 );
		} elseif ( ( $follow_resolved || array() !== $exact_second )
			&& ! usdtpay_has_pending_second( $order ) ) {
			// Settled second payment / finished follow-up: clear the
			// schedule so cron does not re-verify it every run (the
			// last_submitted branch keys on a scheduled next check).
			$order->update_meta_data( '_usdtpay_next_check_at', 0 );
		}
		$order->save();
		return array( 'status' => 'already_paid', 'message' => __( 'This order is already paid.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
	}
	$review_reason = usdtpay_review_reason( $order, $normalized );
	// A payment actually made inside the window is not late, even when it
	// was submitted/confirmed after it (verifier may report tx timestamp).
	if ( 'late' === $review_reason && ! empty( $result['tx_timestamp'] ) ) {
		$expires = (int) $order->get_meta( '_usdtpay_expires_at' );
		if ( $expires > 0 && (int) $result['tx_timestamp'] <= $expires ) {
			$review_reason = '';
		}
	}

	/* Exact accepted remainder on its payment network
	 * (remaining_network: precision only reachable there). It arrives
	 * as an amount mismatch against the full amount in the sweep;
	 * claim + complete ONLY with every remainder gate (own live
	 * reservation on that network/address, not reserved by another,
	 * acceptance-time link, coherence, arithmetic, finality).
	 * Pending claims only when corroborated/final. */
	if ( null !== $remaining_mismatch && ! $exact_primary ) {
		$rem_network  = $remaining_mismatch['network'];
		$rem_txid     = $remaining_mismatch['txid'];
		$rem_received = (string) $remaining_mismatch['received_base_units'];
		$rem_config   = USDTPay_Networks::get( $rem_network );
		$rem_decimals = null !== $rem_config ? (int) $rem_config['decimals'] : 6;
		$rem_address  = usdtpay_configured_networks()[ $rem_network ] ?? '';
		$accepted_at  = (int) $order->get_meta( '_usdtpay_remaining_accepted_at' );
		$tx_ts        = isset( $remaining_mismatch['tx_timestamp'] ) ? (int) $remaining_mismatch['tx_timestamp'] : 0;
		$own_row      = '' !== $rem_address
			? usdtpay_reservation_row( $rem_network, $rem_address, $remaining_amount_meta, (int) $order->get_id() ) : null;
		$own_live     = $own_row && (int) $own_row->order_id === (int) $order->get_id()
			&& (int) $own_row->expires_at > time();
		$accepted_total = trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_accepted_partial_total' ) ) );
		$received18     = usdtpay_amount_units18(
			usdtpay_format_base_units( $rem_received, $rem_decimals )
		);
		$arithmetic = null !== $received18
			&& 0 === USDTPay_Validator::decimal_compare(
				USDTPay_Validator::decimal_add( usdtpay_partials_total_units18( $order ), $received18 ),
				usdtpay_amount_units18( $amount )
			)
			&& ( '' === $accepted_total || 0 === USDTPay_Validator::decimal_compare(
				USDTPay_Validator::decimal_add(
					usdtpay_amount_units18( $accepted_total ),
					usdtpay_amount_units18( $remaining_amount_meta )
				),
				usdtpay_amount_units18( $amount )
			) );
		$rem_review = $review_reason;
		if ( 'late' === $rem_review && $accepted_at > 0 && $tx_ts >= $accepted_at - 300
			&& $tx_ts <= $accepted_at + 7 * DAY_IN_SECONDS && $own_live ) {
			$rem_review = '';
		}
		$gate_reason = '';
		if ( '' !== $rem_review ) {
			$gate_reason = $rem_review;
		} elseif ( ! $coherent ) {
			$gate_reason = 'incoherent_snapshot';
		} elseif ( '' === $rem_address
			|| ! USDTPay_Networks::is_valid_address( $rem_network, $rem_address )
			|| ( class_exists( 'USDTPay_Gateway' )
				&& method_exists( 'USDTPay_Gateway', 'token_account_verdict_cache_only' )
				&& 'token_account' === USDTPay_Gateway::token_account_verdict_cache_only( $rem_network, $rem_address ) ) ) {
			$gate_reason = 'remaining_unreserved';
		} elseif ( $accepted_at <= 0 ) {
			$gate_reason = 'remaining_unbound';
		} elseif ( ! $own_live ) {
			$gate_reason = 'remaining_unreserved';
		} elseif ( usdtpay_amount_reserved_by_other( $rem_network, $rem_address, $remaining_amount_meta, (int) $order->get_id() ) ) {
			$gate_reason = 'reservation_conflict';
		} elseif ( $tx_ts <= 0 || $tx_ts < $accepted_at - 300 ) {
			$gate_reason = 'remaining_predates_acceptance';
		} elseif ( ! $arithmetic ) {
			$gate_reason = 'remaining_arithmetic';
		} elseif ( ! usdtpay_amount_has_unique_micro_suffix( $remaining_amount_meta ) ) {
			// Round remainder: no unique suffix binds it to this order;
			// claimed for manual review below, never auto-completed.
			$gate_reason = 'remaining_round_amount';
		}
		$rem_final = ! empty( $remaining_mismatch['finality_met'] )
			&& 'pending_confirmations' !== $remaining_mismatch['status'];
		if ( ! $rem_final ) {
			// Pending remainder: claim early only on corroborated
			// evidence with every gate green; never complete.
			if ( in_array( $gate_reason, array( '', 'remaining_round_amount', 'address_changed' ), true )
				&& usdtpay_pending_claimable( $remaining_mismatch ) ) {
				$claim = usdtpay_claim_txid_detailed( $rem_network, $rem_txid, $order->get_id() );
				if ( 'error' === $claim ) {
					usdtpay_queue_claim_retry( $order, $rem_network, $rem_txid );
				} elseif ( 'replay' !== $claim ) {
					usdtpay_clear_claim_retry( $order, $rem_network, $rem_txid );
				}
			} else {
				usdtpay_record_detected_payment( $order, $rem_network, $rem_txid, $rem_received, 'amount_mismatch' );
			}
			$retry_at = max( $backoff(), usdtpay_detection_retry_at( array( $remaining_mismatch ), $attempts ) );
			$order->update_meta_data( '_usdtpay_next_check_at', $retry_at );
			$order->update_meta_data( '_usdtpay_last_submitted_txid', $rem_txid );
			$order->save();
			return array(
				'status'  => 'pending_confirmations',
				'message' => __( 'Payment found. It is still confirming; we will keep checking automatically. Do not send the accepted partial again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			);
		}
		if ( '' !== $gate_reason ) {
			// Round remainder / STOP with every other gate green: CLAIM
			// it for manual review so it cannot be presented to another
			// order when the reservation lapses; never auto-complete.
			// Other gate failures stay unclaimed (money may not be ours).
			$rem_claimed = false;
			if ( in_array( $gate_reason, array( 'remaining_round_amount', 'address_changed' ), true ) ) {
				$round_claim = usdtpay_claim_txid_detailed( $rem_network, $rem_txid, $order->get_id() );
				if ( 'error' === $round_claim ) {
					usdtpay_queue_claim_retry( $order, $rem_network, $rem_txid );
				} elseif ( 'replay' !== $round_claim ) {
					$rem_claimed = true;
					usdtpay_clear_claim_retry( $order, $rem_network, $rem_txid );
					usdtpay_record_detected_payment( $order, $rem_network, $rem_txid, $rem_received, 'second_payment' );
				}
				if ( array() !== $matches ) {
					usdtpay_claim_matches_as_second( $order, $matches, $amount );
				}
			} else {
				usdtpay_record_detected_payment( $order, $rem_network, $rem_txid, $rem_received, 'amount_mismatch' );
			}
			usdtpay_flag_needs_review(
				$order,
				$gate_reason,
				$rem_txid,
				$rem_claimed
					? __( 'An exact remaining-amount payment was detected on the payment network and claimed for this order for manual review (round remainder or changed wallet address): it was NOT auto-applied and the order was not completed automatically. Confirm it by hand before fulfilling; do not ask the customer to pay the accepted partial again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
					: __( 'An exact remaining-amount payment was detected on the payment network but a remainder requirement is missing (own reservation, acceptance time link, coherence or arithmetic), so it was registered without claiming or auto-applying. Needs manual reconciliation; do not ask the customer to pay the accepted partial again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
			);
			$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
			$order->save();
			return array(
				'status'  => 'needs_review',
				'message' => __( 'We found your payment, but this order needs manual review by the store before it can be confirmed. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			);
		}
		$claim = usdtpay_claim_txid_detailed( $rem_network, $rem_txid, $order->get_id() );
		if ( 'replay' === $claim ) {
			$order->save();
			return array( 'status' => 'replay', 'message' => __( 'This transaction was already used to pay an order. Each payment can only pay one order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		}
		if ( 'error' === $claim ) {
			usdtpay_queue_claim_retry( $order, $rem_network, $rem_txid );
			$order->save();
			return array( 'status' => 'unavailable', 'message' => __( 'We could not record the payment right now. Your transaction ID was saved and we will verify it automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		}
		usdtpay_clear_claim_retry( $order, $rem_network, $rem_txid );
		usdtpay_add_partial_entry(
			$order,
			$rem_network,
			$rem_txid,
			$rem_received,
			isset( $remaining_mismatch['confirmations'] ) ? (int) $remaining_mismatch['confirmations'] : 0
		);
		if ( null !== $expected ) {
			$order->update_meta_data( '_usdtpay_received_base_units', $expected );
		}
		if ( $is_follow ) {
			usdtpay_clear_follow_txid( $order, $rem_network, $rem_txid );
		}
		$order->save();
		if ( ! usdtpay_complete_paid_order( $order, $rem_txid, 'paid' ) ) {
			return array(
				'status'  => 'needs_review',
				'message' => __( 'We found your payment, but this order needs manual review by the store before it can be confirmed. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			);
		}
		usdtpay_add_note_once(
			$order,
			'paid_remaining:' . $rem_txid,
			sprintf(
				/* translators: 1: remaining amount, 2: network, 3: txid */
				__( 'USDT remaining amount verified on-chain: %1$s USDT on %2$s (TXID %3$s), completing an admin-accepted partial payment.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$remaining_amount_meta,
				usdtpay_network_label( $rem_network ),
				$rem_txid
			)
		);
		if ( array() !== $matches ) {
			// Exact full-amount match elsewhere: claim as second, never
			// leave it replayable after completing by remainder.
			usdtpay_claim_matches_as_second( $order, $matches, $amount );
		}
		$order->save();
		return array( 'status' => 'ok', 'message' => __( 'Payment verified on-chain. Thank you!', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
	}

	/* Follow queue on an UNPAID order (zone D semantics): register
	 * and claim settled exact money for reconciliation, but never
	 * complete or reclassify the order from a follow TXID. The only
	 * exception is the exact accepted remainder, handled above
	 * (cross-network) or by the wrong-amount path (order network). */
	$remainder_exact_primary = 'wrong_amount' === $status && '' !== $remaining_amount_meta
		&& null !== USDTPay_Validator::amount_to_base_units( $remaining_amount_meta, $decimals )
		&& 0 === USDTPay_Validator::decimal_compare(
			$received,
			USDTPay_Validator::amount_to_base_units( $remaining_amount_meta, $decimals )
		);
	if ( $is_follow && ! $remainder_exact_primary ) {
		$exact_entries = array();
		if ( $exact_primary ) {
			$exact_entries[] = array(
				'network'             => $network,
				'txid'                => $normalized,
				'received_base_units' => $received,
				'finality_met'        => $finality_met && 'ok' === $status,
				'corroborated'        => ! empty( $result['corroborated'] ),
				'http_status'         => isset( $result['http_status'] ) ? (int) $result['http_status'] : 0,
				'retry_after'         => isset( $result['retry_after'] ) ? (int) $result['retry_after'] : 0,
			);
		}
		foreach ( $matches as $match ) {
			$exact_entries[] = array(
				'network'             => $match['network'],
				'txid'                => $match['txid'],
				'received_base_units' => $match['received_base_units'],
				'finality_met'        => ! empty( $match['finality_met'] ) && 'pending_confirmations' !== $match['status'],
				'corroborated'        => ! empty( $match['corroborated'] ),
				'http_status'         => isset( $match['http_status'] ) ? (int) $match['http_status'] : 0,
				'retry_after'         => isset( $match['retry_after'] ) ? (int) $match['retry_after'] : 0,
			);
		}
		$follow_resolved = false;
		$follow_retry    = false;
		$claim_failed    = false;
		foreach ( $exact_entries as $entry ) {
			usdtpay_record_detected_payment( $order, $entry['network'], $entry['txid'], $entry['received_base_units'], 'second_payment' );
			$entry_address = $entry['network'] === $network
				? (string) $context['address']
				: ( usdtpay_configured_networks()[ $entry['network'] ] ?? '' );
			if ( ! usdtpay_pending_claimable( $entry )
				|| ( '' !== $entry_address
					&& usdtpay_amount_reserved_by_other( $entry['network'], $entry_address, $amount, (int) $order->get_id() ) ) ) {
				$follow_retry = true;
				continue;
			}
			$claim = usdtpay_claim_txid_detailed( $entry['network'], $entry['txid'], $order->get_id() );
			if ( 'error' === $claim ) {
				$claim_failed = true;
				usdtpay_queue_claim_retry( $order, $entry['network'], $entry['txid'] );
				continue;
			}
			usdtpay_clear_claim_retry( $order, $entry['network'], $entry['txid'] );
			// Settled/pending second-payment record: evidence counts
			// it only when final + claimed here (admin definition).
			$seconds = usdtpay_meta_list( $order, '_usdtpay_second_payments' );
			$found_second = false;
			foreach ( $seconds as $i => $second_entry ) {
				if ( is_array( $second_entry ) && isset( $second_entry['network'], $second_entry['txid'] )
					&& $second_entry['network'] === $entry['network']
					&& strtolower( (string) $second_entry['txid'] ) === strtolower( $entry['txid'] ) ) {
					$seconds[ $i ]['state'] = $entry['finality_met'] ? 'final' : 'pending';
					$seconds[ $i ]['received_base_units'] = $entry['received_base_units'];
					$found_second = true;
				}
			}
			if ( ! $found_second ) {
				$seconds[] = array(
					'network'             => $entry['network'],
					'txid'                => $entry['txid'],
					'received_base_units' => $entry['received_base_units'],
					'state'               => $entry['finality_met'] ? 'final' : 'pending',
					'at'                  => time(),
				);
			}
			usdtpay_set_second_payments( $order, $seconds );
			if ( strtolower( $entry['txid'] ) === strtolower( $normalized )
				&& ( $entry['finality_met'] || 'replay' === $claim ) ) {
				$follow_resolved = true;
			} elseif ( ! $entry['finality_met'] ) {
				$follow_retry = true;
			}
		}
		$sweep_unavailable = is_array( $detection ) && ! empty( $detection['unavailable'] );
		if ( array() === $exact_entries ) {
			// Final mismatch on the follow entry's own network (or a
			// complete sweep with only final mismatches) is definitive:
			// resolve instead of retrying to the cap. A mismatch on an
			// unrelated network with an incomplete sweep does not close
			// a follow whose exact payment may live elsewhere.
			$follow_entry_network = '';
			foreach ( usdtpay_follow_payments( $order ) as $follow_entry ) {
				if ( strtolower( $follow_entry['txid'] ) === strtolower( $normalized ) ) {
					$follow_entry_network = $follow_entry['network'];
					break;
				}
			}
			$final_mismatch_resolves = false;
			foreach ( $mismatches as $mismatch_entry ) {
				if ( ! empty( $mismatch_entry['finality_met'] )
					&& strtolower( (string) $mismatch_entry['txid'] ) === strtolower( $normalized )
					&& ( $mismatch_entry['network'] === $follow_entry_network
						|| ( is_array( $detection ) && empty( $detection['unavailable'] ) && empty( $detection['budget_exhausted'] ) ) ) ) {
					$final_mismatch_resolves = true;
				}
			}
			if ( $final_mismatch_resolves && 'not_found' === $status ) {
				$follow_resolved = true;
			} elseif ( 'wrong_amount' === $status && $finality_met && '0' !== $received ) {
				usdtpay_record_detected_payment( $order, $network, $normalized, $received, 'amount_mismatch' );
				$follow_resolved = true;
			} elseif ( in_array( $status, array( 'failed', 'wrong_recipient', 'no_usdt' ), true )
				&& array() === $matches && ! $sweep_unavailable ) {
				$follow_resolved = true;
			} elseif ( 'invalid_format' === $status && array() === $matches && ! $sweep_unavailable
				&& is_array( $detection ) ) {
				$follow_resolved = true;
			} else {
				$follow_retry = true;
			}
		}
		if ( $sweep_unavailable || $claim_failed ) {
			$follow_resolved = false;
			$follow_retry    = true;
		}
		if ( $follow_resolved ) {
			// Clear only this network's entry: the same hash queued on
			// another network is a different payment (R5-03-05).
			usdtpay_clear_follow_txid( $order, $network, $normalized );
		}
		if ( $follow_retry ) {
			$retry_at = max(
				usdtpay_follow_backoff( $order, $result ),
				usdtpay_detection_retry_at( array_merge( $matches, $mismatches ), $attempts )
			);
			$order->update_meta_data( '_usdtpay_next_check_at', $retry_at );
		} elseif ( array() !== usdtpay_follow_payments( $order ) ) {
			$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
		} elseif ( array() === usdtpay_sweep_pending_entries( $order )
			&& array() === usdtpay_claim_retry_entries( $order ) ) {
			$order->update_meta_data( '_usdtpay_next_check_at', 0 );
		}
		$order->update_meta_data( '_usdtpay_last_submitted_txid', '' !== $normalized ? $normalized : $txid );
		$order->save();
		if ( array() !== $exact_entries || 'wrong_amount' === $status ) {
			return array(
				'status'  => 'needs_review',
				'message' => __( 'We found a payment, but this order needs manual review by the store before it can be confirmed. Keep your transaction ID; do not pay again until they confirm.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			);
		}
		return array(
			'status'  => 'unavailable' === $status ? 'unavailable' : $status,
			'message' => __( 'Your transaction ID was saved and will be verified automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
		);
	}

	/* Exact payment on another network (or to the configured address
	 * under STOP) while the primary is not exact: wrong-network path
	 * claims every exact match for manual reconciliation. */
	// Exact remainder on the order network routes BEFORE wrong-network:
	// a same-hash exact full payment elsewhere must not preempt the
	// remainder (it is claimed as a second payment instead, R5-03-02a).
	if ( $remainder_exact_primary && $finality_met && array() !== $matches ) {
		$remainder_result = usdtpay_handle_wrong_amount( $order, $network, $normalized, $received, $expected, $decimals, $conf, $required_conf, $review_reason, $amount, $finality_met, $result );
		if ( in_array( $remainder_result['status'], array( 'ok', 'needs_review' ), true ) ) {
			usdtpay_claim_matches_as_second( $order, $matches, $amount );
			$order->save();
		}
		return $remainder_result;
	}
	if ( array() !== $matches && in_array( $status, array( 'not_found', 'no_usdt', 'wrong_recipient', 'failed', 'invalid_format', 'wrong_amount', 'needs_review', 'unavailable' ), true ) ) {
		if ( 'wrong_amount' === $status && '0' !== $received ) {
			usdtpay_record_detected_payment( $order, $network, $normalized, $received, 'amount_mismatch' );
		}
		return usdtpay_handle_wrong_network( $order, $matches, $review_reason, is_array( $detection ) && ! empty( $detection['unavailable'] ) );
	}
	// Non-exact other-network money with no exact primary: needs_review.
	if ( array() !== $mismatches && in_array( $status, array( 'not_found', 'no_usdt', 'wrong_recipient', 'failed', 'invalid_format' ), true ) ) {
		usdtpay_flag_needs_review(
			$order,
			'amount_mismatch',
			$mismatches[0]['txid'],
			__( 'A non-exact USDT payment was detected on another network and registered without claiming, because only the exact unique amount binds to this order. Needs manual reconciliation; do not ask the customer to pay again until reviewed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
		);
		$order->save();
		return array(
			'status'  => 'needs_review',
			'message' => __( 'We found a payment, but it needs manual review by the store before it can be confirmed. Keep your transaction ID; do not pay again until they confirm.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
		);
	}
	/* Same hash also paid another network while this one is exact:
	 * claim the other-network exact payment too so it cannot pay a
	 * second order. Note text reflects each claim outcome honestly. */
	$also_other_pending = false;
	if ( array() !== $matches && in_array( $status, array( 'ok', 'pending_confirmations' ), true ) ) {
		$claimed_networks = array();
		$failed_networks  = array();
		foreach ( $matches as $match ) {
			usdtpay_record_detected_payment( $order, $match['network'], $match['txid'], $match['received_base_units'], 'also_other_network' );
			// Pending entry either way (claimed early or not yet
			// claimable) so cron follows it after the primary completes.
			if ( empty( $match['finality_met'] ) || 'pending_confirmations' === $match['status'] ) {
				$also_other_pending = true;
				$seconds = usdtpay_meta_list( $order, '_usdtpay_second_payments' );
				$found_entry = false;
				foreach ( $seconds as $entry ) {
					if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'] )
						&& $entry['network'] === $match['network'] && $entry['txid'] === $match['txid'] ) {
						$found_entry = true;
					}
				}
				if ( ! $found_entry ) {
					$seconds[] = array( 'network' => $match['network'], 'txid' => $match['txid'], 'received_base_units' => $match['received_base_units'], 'state' => 'pending', 'at' => time() );
					usdtpay_set_second_payments( $order, $seconds );
				}
			}
			if ( ! usdtpay_pending_claimable( $match ) ) {
				$failed_networks[] = usdtpay_network_label( $match['network'] ) . ' (pending, uncorroborated, not yet claimed)';
				continue;
			}
			$match_address = usdtpay_configured_networks()[ $match['network'] ] ?? '';
			if ( '' !== $match_address
				&& usdtpay_amount_reserved_by_other( $match['network'], $match_address, $amount, (int) $order->get_id() ) ) {
				$also_other_pending = true;
				$failed_networks[] = usdtpay_network_label( $match['network'] ) . ' (reserved by another live order, not claimed)';
				continue;
			}
			$other_claim = usdtpay_claim_txid_detailed( $match['network'], $match['txid'], $order->get_id() );
			if ( 'error' === $other_claim ) {
				usdtpay_queue_claim_retry( $order, $match['network'], $match['txid'] );
				$failed_networks[] = usdtpay_network_label( $match['network'] ) . ' (claim failed, retry queued)';
			} elseif ( 'replay' === $other_claim ) {
				usdtpay_clear_claim_retry( $order, $match['network'], $match['txid'] );
				$failed_networks[] = usdtpay_network_label( $match['network'] ) . ' (already claimed by another order)';
			} else {
				usdtpay_clear_claim_retry( $order, $match['network'], $match['txid'] );
				$claimed_networks[] = usdtpay_network_label( $match['network'] );
			}
		}
		usdtpay_add_note_once(
			$order,
			'also_other_network:' . $normalized . ':' . implode( ',', $claimed_networks ) . ':' . implode( ',', $failed_networks ),
			sprintf(
				/* translators: 1: claimed networks, 2: unclaimed networks */
				__( 'This TXID also appears as an exact USDT payment to the store on another network. Claimed for this order: %1$s. Not claimed: %2$s. Check for a duplicate payment.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				array() !== $claimed_networks ? implode( ', ', $claimed_networks ) : '—',
				array() !== $failed_networks ? implode( ', ', $failed_networks ) : '—'
			)
		);
	}

	switch ( $status ) {
		case 'ok':
			$total = USDTPay_Validator::decimal_add( usdtpay_partials_total( $order, $network ), $received );
			$total18 = USDTPay_Validator::decimal_add(
				usdtpay_partials_total_units18( $order ),
				usdtpay_amount_units18( usdtpay_format_base_units( $received, $decimals ) )
			);
			if ( null !== $expected && USDTPay_Validator::decimal_compare( $total18, usdtpay_amount_units18( $amount ) ) > 0 ) {
				if ( usdtpay_amount_reserved_by_other( $network, (string) $context['address'], $amount, (int) $order->get_id() ) ) {
					usdtpay_record_detected_payment( $order, $network, $normalized, $received, 'amount_mismatch' );
					usdtpay_flag_needs_review( $order, 'reservation_conflict', $normalized, __( 'An exact USDT payment was detected but its amount is reserved by another live order, so it was registered without claiming. Needs manual reconciliation.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
					$order->save();
					return array( 'status' => 'needs_review', 'message' => __( 'We found your payment, but this order needs manual review by the store before it can be confirmed. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				}
				// Received itself is the exact unique amount (legacy
				// partials pushed the total over): claiming it is safe.
				// Total/expected in 18-decimal units so cross-network
				// partial money is in the recorded total, not dropped
				// by the order-network sum; the received meta keeps
				// order-network units (its stored contract).
				return usdtpay_record_overpaid( $order, $network, $normalized, $received, $total18, usdtpay_amount_units18( $amount ), 18, $conf, true, $total );
			}
			if ( usdtpay_amount_reserved_by_other( $network, (string) $context['address'], $amount, (int) $order->get_id() ) ) {
				usdtpay_record_detected_payment( $order, $network, $normalized, $received, 'incoherent' );
				usdtpay_flag_needs_review( $order, 'reservation_conflict', $normalized, __( 'An exact USDT payment was detected but its amount is reserved by another live order, so it was registered without claiming. Needs manual reconciliation.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				$order->save();
				return array( 'status' => 'needs_review', 'message' => __( 'We found your payment, but this order needs manual review by the store before it can be confirmed. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			}
			$claim = usdtpay_claim_txid_detailed( $network, $normalized, $order->get_id() );
			if ( 'replay' === $claim ) {
				$order->save();
				return array( 'status' => 'replay', 'message' => __( 'This transaction was already used to pay an order. Each payment can only pay one order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			}
			if ( 'error' === $claim ) {
				usdtpay_queue_claim_retry( $order, $network, $normalized );
				$order->save();
				return array( 'status' => 'unavailable', 'message' => __( 'We could not record the payment right now. Your transaction ID was saved and we will verify it automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			}
			usdtpay_clear_claim_retry( $order, $network, $normalized );
			if ( $is_follow ) {
				usdtpay_clear_follow_txid( $order, $network, $normalized ); // Exact final claimed.
			}
			$order->update_meta_data( '_usdtpay_confirmations', $conf );
			$order->update_meta_data( '_usdtpay_received_base_units', $total );
			if ( '' !== $review_reason ) {
				usdtpay_flag_needs_review(
					$order,
					$review_reason,
					$normalized,
					sprintf(
						/* translators: 1: reason, 2: amount, 3: network, 4: txid */
						__( 'USDT payment verified (%2$s USDT on %3$s, TXID %4$s) but NOT auto-applied: order is %1$s. Needs manual reconciliation before fulfilment.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						$review_reason,
						$amount,
						usdtpay_network_label( $network ),
						$normalized
					)
				);
				$order->save();
				return array(
					'status'  => 'needs_review',
					'message' => __( 'We found your payment, but this order needs manual review by the store before it can be confirmed. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				);
			}
			$order->save();
			if ( ! usdtpay_complete_paid_order( $order, $normalized, 'paid' ) ) {
				return array(
					'status'  => 'needs_review',
					'message' => __( 'We found your payment, but this order needs manual review by the store before it can be confirmed. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				);
			}
			if ( $also_other_pending || array() !== usdtpay_sweep_pending_entries( $order )
				|| array() !== usdtpay_follow_payments( $order ) ) {
				$order->update_meta_data( '_usdtpay_next_check_at', max( time() + 15 * MINUTE_IN_SECONDS, usdtpay_detection_retry_at( $matches, $attempts ) ) );
			}
			usdtpay_add_note_once(
				$order,
				'paid:' . $normalized,
				sprintf(
					/* translators: 1: amount, 2: network, 3: confirmations, 4: txid */
					__( 'USDT payment verified on-chain: %1$s USDT on %2$s, %3$d confirmations. TXID: %4$s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$amount,
					usdtpay_network_label( $network ),
					$conf,
					$normalized
				)
			);
			$order->save();
			return array( 'status' => 'ok', 'message' => __( 'Payment verified on-chain. Thank you!', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );

		case 'pending_confirmations':
			// Exact amount still confirming: claim now so it cannot be
			// presented to another order while finality is pending.
			if ( null !== $expected && 0 === USDTPay_Validator::decimal_compare( $received, $expected )
				&& usdtpay_pending_claimable( $result )
				&& ! usdtpay_amount_reserved_by_other( $network, (string) $context['address'], $amount, (int) $order->get_id() ) ) {
				$claim = usdtpay_claim_txid_detailed( $network, $normalized, $order->get_id() );
				if ( 'replay' === $claim ) {
					$order->save();
					return array( 'status' => 'replay', 'message' => __( 'This transaction was already used to pay an order. Each payment can only pay one order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				}
				if ( 'error' === $claim ) {
					usdtpay_queue_claim_retry( $order, $network, $normalized );
					$order->save();
					return array( 'status' => 'unavailable', 'message' => __( 'We could not record the payment right now. Your transaction ID was saved and we will verify it automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				}
				usdtpay_clear_claim_retry( $order, $network, $normalized );
			}
			usdtpay_set_meta_status( $order, 'confirming' );
			$order->update_meta_data( '_usdtpay_txid', $normalized );
			$order->update_meta_data( '_usdtpay_confirmations', $conf );
			$order->update_meta_data( '_usdtpay_required_confirmations', $required_conf );
			$order->update_meta_data( '_usdtpay_check_attempts', $attempts + 1 );
			$order->update_meta_data( '_usdtpay_next_check_at', max( $backoff(), time() + min( 6 * HOUR_IN_SECONDS, 15 * MINUTE_IN_SECONDS * ( 2 ** min( $attempts, 3 ) ) ) ) );
			if ( '' !== $review_reason ) {
				$order->update_meta_data( '_usdtpay_review_reason', $review_reason );
			}
			$order->save();
			return array(
				'status'  => 'pending_confirmations',
				'message' => sprintf(
					/* translators: 1: current confirmations, 2: required confirmations */
					_n( 'Payment found. It has %1$d of %2$d confirmation; we will keep checking automatically.', 'Payment found. It has %1$d of %2$d confirmations; we will keep checking automatically.', $required_conf, 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$conf,
					$required_conf
				),
			);

		case 'wrong_amount':
			return usdtpay_handle_wrong_amount( $order, $network, $normalized, $received, $expected, $decimals, $conf, $required_conf, $review_reason, $amount, $finality_met, $result );

		case 'not_found':
		case 'no_usdt':
		case 'wrong_recipient':
		case 'failed':
		case 'invalid_format':
			if ( 'invalid_format' === $status ) {
				$order->save();
				return array(
					'status'  => 'invalid',
					'message' => __( 'That transaction ID does not have the right format for this network. Copy it exactly from your wallet or block explorer.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				);
			}
			$has_money_evidence = '0' !== usdtpay_partials_total_units18( $order )
				|| '' !== (string) $order->get_meta( '_usdtpay_detected_txid' );
			$protected = ( in_array( $context['previous_status'], array( 'confirming', 'underpaid', 'overpaid', 'wrong_network', 'wrong_network_pending', 'needs_review' ), true )
				&& '' !== $context['previous_primary'] && $normalized !== $context['previous_primary'] )
				|| $has_money_evidence;
			$sweep_incomplete = is_array( $detection ) && ! empty( $detection['unavailable'] );
			if ( ! $protected ) {
				$meta_status = ( 'not_found' === $status || $sweep_incomplete ) ? 'awaiting_payment' : $status;
				usdtpay_set_meta_status( $order, $meta_status );
				$order->update_meta_data( '_usdtpay_txid', $normalized );
			} elseif ( $has_money_evidence
				&& ! in_array( (string) $order->get_meta( '_usdtpay_status' ), array( 'underpaid', 'overpaid', 'wrong_network', 'wrong_network_pending', 'needs_review' ), true ) ) {
				// Money already recorded: classification never drops
				// below needs_review because a later TXID vanished.
				usdtpay_set_meta_status( $order, 'needs_review' );
				$order->update_meta_data( '_usdtpay_review_reason', 'amount_mismatch' );
			}
			if ( $is_follow && in_array( $status, array( 'not_found', 'no_usdt', 'wrong_recipient', 'failed' ), true )
				&& array() === $matches ) {
				if ( 'not_found' === $status ) {
					$order->update_meta_data( '_usdtpay_next_check_at', usdtpay_follow_backoff( $order, $result ) );
				} else {
					usdtpay_clear_follow_txid( $order, $network, $normalized ); // Definitive non-payment.
					$order->update_meta_data( '_usdtpay_next_check_at', $sweep_incomplete ? time() + 15 * MINUTE_IN_SECONDS : 0 );
				}
			} elseif ( $sweep_incomplete ) {
				// Wrong-network sweep did not finish (RPC/budget): requeue
				// instead of terminally classifying on partial evidence.
				$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
			} elseif ( 'not_found' === $status ) {
				if ( ! $protected ) {
					$order->update_meta_data( '_usdtpay_check_attempts', $attempts + 1 );
					$order->update_meta_data( '_usdtpay_next_check_at', $backoff() );
				} elseif ( 'wrong_network_pending' === $context['previous_status']
					&& $normalized === $context['previous_primary'] ) {
					// The wrong-network payment itself vanished: count
					// attempts with backoff and retire to review at the
					// cap instead of spinning due every run (R5-03-03b).
					$order->update_meta_data( '_usdtpay_check_attempts', $attempts + 1 );
					if ( $attempts + 1 >= 30 ) {
						usdtpay_flag_needs_review( $order, 'wrong_network_unsettled', $normalized,
							__( 'A wrong-network payment could not be re-verified after repeated attempts. Needs manual reconciliation; keep the transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
						$order->update_meta_data( '_usdtpay_next_check_at', 0 );
					} else {
						$order->update_meta_data( '_usdtpay_next_check_at', $backoff() );
					}
				}
				// Protected primary: a bogus TXID never degrades its schedule.
			} else {
				$order->update_meta_data( '_usdtpay_next_check_at', 0 );
				usdtpay_add_note_once(
					$order,
					$status . ':' . $normalized,
					sprintf(
						/* translators: 1: classification, 2: txid */
						__( 'Submitted TXID classified as %1$s (TXID %2$s). No payment was applied.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						$status,
						$normalized
					)
				);
			}
			$order->save();
			$messages = array(
				'not_found'       => __( 'Transaction not found on this network yet. If you just paid, wait a minute and try again; also check you paid on the network shown above.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'no_usdt'         => __( 'That transaction contains no USDT transfer on this network.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'wrong_recipient' => __( 'That transaction did not pay our wallet address. Check the address and network you sent to.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'failed'          => __( 'That transaction failed on-chain, so no payment was made.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			);
			return array( 'status' => $status, 'message' => $messages[ $status ] );

		case 'needs_review':
			// Verifier needs_review: classify + register detected,
			// never vanish into the unavailable loop.
			if ( '' !== $normalized && '0' !== $received ) {
				usdtpay_record_detected_payment( $order, $network, $normalized, $received, 'amount_mismatch' );
			}
			usdtpay_flag_needs_review(
				$order,
				'' !== $review_reason ? $review_reason : 'verifier_needs_review',
				$normalized,
				__( 'The blockchain verifier flagged this transaction for manual review; it was registered without claiming or auto-applying. Needs manual reconciliation.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
			);
			$order->update_meta_data( '_usdtpay_check_attempts', $attempts + 1 );
			$order->update_meta_data( '_usdtpay_next_check_at', $attempts >= 20 ? 0 : $backoff() );
			$order->save();
			return array(
				'status'  => 'needs_review',
				'message' => __( 'We found your payment, but this order needs manual review by the store before it can be confirmed. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			);

		default: // unavailable / invalid config / unknown: fail closed, retry with backoff.
			// Terminal orders requeue too: cron follows next_check_at even
			// for cancelled/failed/refunded so a genuine TXID submitted
			// during an RPC outage is eventually classified.
			if ( '' === (string) $order->get_meta( '_usdtpay_status' ) ) {
				usdtpay_set_meta_status( $order, 'awaiting_payment' );
			}
			$order->update_meta_data( '_usdtpay_check_attempts', $attempts + 1 );
			$order->update_meta_data( '_usdtpay_next_check_at', $is_follow ? usdtpay_follow_backoff( $order, $result ) : $backoff() );
			$order->save();
			return array(
				'status'  => 'unavailable',
				'message' => __( 'We could not reach the blockchain right now. Your transaction ID was saved and we will verify it automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			);
	}
}

/**
 * Wrong-network classification: persist the detected network/TXID/amount
 * (all matches) and claim the exact payment under the REAL network so it
 * cannot pay another order. Stays wrong_network_pending (rechecked by
 * cron) until every match reaches finality, the sweep completes and
 * every claim succeeds; only then is it terminal wrong_network.
 *
 * @param WC_Order $order            Fresh order (lock held).
 * @param array    $matches          Exact detection matches.
 * @param string   $review_reason    Existing review reason, if any.
 * @param bool     $sweep_incomplete Some network could not be checked.
 * @return array{status:string,message:string}
 */
function usdtpay_handle_wrong_network( $order, $matches, $review_reason, $sweep_incomplete = false ) {
	$first = $matches[0];
	$order->update_meta_data( '_usdtpay_detected_network', $first['network'] );
	$order->update_meta_data( '_usdtpay_detected_txid', $first['txid'] );
	$order->update_meta_data( '_usdtpay_detected_received_base_units', $first['received_base_units'] );
	$order->update_meta_data( '_usdtpay_detected_confirmations', isset( $first['confirmations'] ) ? (int) $first['confirmations'] : 0 );
	$order->update_meta_data( '_usdtpay_detected_required_confirmations', isset( $first['required_confirmations'] ) ? (int) $first['required_confirmations'] : 0 );
	$order->update_meta_data( '_usdtpay_txid', $first['txid'] );
	foreach ( $matches as $match ) {
		usdtpay_record_detected_payment(
			$order,
			$match['network'],
			$match['txid'],
			$match['received_base_units'],
			isset( $match['kind'] ) ? (string) $match['kind'] : 'wrong_network'
		);
		usdtpay_record_txid_seen( $order, $match['network'], $match['txid'], 'wrong_network', $match['received_base_units'] );
	}

	$settled = ! $sweep_incomplete;
	$any_replay = false;
	$configured = usdtpay_configured_networks();
	// Claim EVERY exact match before classifying/returning: a replay on
	// the first match must not leave the second exact match replayable
	// in another order.
	foreach ( $matches as $match ) {
		if ( empty( $match['finality_met'] ) || 'pending_confirmations' === $match['status'] ) {
			$settled = false; // Claim early, but keep following to finality.
		}
		if ( ! usdtpay_pending_claimable( $match ) ) {
			$settled = false; // Pending uncorroborated: registered, not claimed.
			continue;
		}
		$match_address = $configured[ $match['network'] ] ?? '';
		if ( '' !== $match_address
			&& usdtpay_amount_reserved_by_other(
				$match['network'],
				$match_address,
				(string) $order->get_meta( '_usdtpay_expected_amount' ),
				(int) $order->get_id()
			) ) {
			$any_replay = true; // Registered, not claimed: manual review.
			$settled = false;
			continue;
		}
		$claim = usdtpay_claim_txid_detailed( $match['network'], $match['txid'], $order->get_id() );
		if ( 'replay' === $claim ) {
			$any_replay = true;
			usdtpay_clear_claim_retry( $order, $match['network'], $match['txid'] );
			continue;
		}
		if ( 'error' === $claim ) {
			$settled = false; // Retryable: never terminal without the claim.
			usdtpay_queue_claim_retry( $order, $match['network'], $match['txid'] );
			continue;
		}
		usdtpay_clear_claim_retry( $order, $match['network'], $match['txid'] );
	}
	if ( $any_replay ) {
		usdtpay_flag_needs_review(
			$order,
			'wrong_network_replay',
			$first['txid'],
			sprintf(
				/* translators: 1: network, 2: txid */
				__( 'Customer transaction is a USDT payment on %1$s (TXID %2$s) but part of it already paid another order or is reserved by another live order. All exact matches were checked and every claimable one was claimed. Needs manual reconciliation.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				usdtpay_network_label( $first['network'] ),
				$first['txid']
			)
		);
		// Keep following claim retries / finality.
		if ( ! $settled || array() !== usdtpay_follow_payments( $order ) ) {
			$order->update_meta_data( '_usdtpay_next_check_at', max( time() + 15 * MINUTE_IN_SECONDS, usdtpay_detection_retry_at( $matches, (int) $order->get_meta( '_usdtpay_check_attempts' ) ) ) );
		}
		$order->save();
		return array(
			'status'  => 'needs_review',
			'message' => __( 'We found a payment on another network, but it needs manual review by the store. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
		);
	}

	$configured_kind = isset( $first['kind'] ) && 'configured_address' === $first['kind'];
	if ( ! $settled ) {
		usdtpay_set_meta_status( $order, 'wrong_network_pending' );
		$order->update_meta_data( '_usdtpay_review_reason', '' !== $review_reason ? $review_reason : ( $configured_kind ? 'address_changed' : 'wrong_network' ) );
		if ( '' === (string) $order->get_meta( '_usdtpay_claim_retry' ) ) {
			$order->update_meta_data( '_usdtpay_next_check_at', max( time() + 15 * MINUTE_IN_SECONDS, usdtpay_detection_retry_at( $matches, (int) $order->get_meta( '_usdtpay_check_attempts' ) ) ) );
		}
	} elseif ( $configured_kind ) {
		// Exact payment to the configured address under STOP: claimed
		// and classified for review, never auto-paid.
		usdtpay_flag_needs_review(
			$order,
			'address_changed',
			$first['txid'],
			sprintf(
				/* translators: 1: amount, 2: network, 3: txid */
				__( 'An exact USDT payment of %1$s USDT on %2$s (TXID %3$s) was paid to the currently configured wallet address, not the order snapshot address. It was claimed for this order and needs manual reconciliation; it was NOT auto-applied.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				(string) $order->get_meta( '_usdtpay_expected_amount' ),
				usdtpay_network_label( $first['network'] ),
				$first['txid']
			)
		);
		$order->save();
		return array(
			'status'  => 'needs_review',
			'message' => __( 'We found your payment, but this order needs manual review by the store before it can be confirmed. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
		);
	} else {
		usdtpay_set_meta_status( $order, 'wrong_network' );
		$order->update_meta_data( '_usdtpay_review_reason', '' !== $review_reason ? $review_reason : 'wrong_network' );
		$order->update_meta_data( '_usdtpay_next_check_at', array() !== usdtpay_follow_payments( $order ) ? time() + 15 * MINUTE_IN_SECONDS : 0 );
	}
	$first_cfg = USDTPay_Networks::get( $first['network'] );
	// One sprintf per branch so each __() carries its own translators
	// comment in the position PHPCS/WP-CLI recognise (a comment over
	// the ternary covered neither branch: Plugin Check R4).
	$detail_args = array(
		usdtpay_network_label( $first['network'] ),
		$first['txid'],
		usdtpay_network_label( (string) $order->get_meta( '_usdtpay_network' ) ),
		usdtpay_format_base_units( $first['received_base_units'], null !== $first_cfg ? (int) $first_cfg['decimals'] : 6 ),
		(string) $order->get_meta( '_usdtpay_expected_amount' ),
		isset( $first['confirmations'] ) ? (int) $first['confirmations'] : 0,
		isset( $first['required_confirmations'] ) ? (int) $first['required_confirmations'] : 0,
	);
	$detail = $settled
		? sprintf(
			/* translators: 1: detected network, 2: txid, 3: order network, 4: detected amount, 5: expected amount, 6: confirmations, 7: required confirmations */
			__( 'Customer transaction is a USDT payment of %4$s USDT on %1$s, not the network chosen for this order (%3$s, expected %5$s USDT). TXID %2$s was claimed under %1$s (%6$d of %7$d confirmations). Needs manual reconciliation; do not ask the customer to pay again until reviewed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			...$detail_args
		)
		: sprintf(
			/* translators: 1: detected network, 2: txid, 3: order network, 4: detected amount, 5: expected amount, 6: confirmations, 7: required confirmations */
			__( 'Customer transaction is a USDT payment of %4$s USDT on %1$s, not the network chosen for this order (%3$s, expected %5$s USDT). TXID %2$s is pending/unsettled (%6$d of %7$d confirmations) and not yet claimed; it will be followed automatically. Needs manual reconciliation; do not ask the customer to pay again until reviewed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			...$detail_args
		);
	if ( count( $matches ) > 1 ) {
		$detail .= ' ' . sprintf(
			/* translators: %d: number of networks */
			_n( 'The same TXID matched the exact amount on %d network; all are recorded in the detected list.', 'The same TXID matched the exact amount on %d networks; all are recorded in the detected list.', count( $matches ), 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			count( $matches )
		);
	}
	if ( usdtpay_add_note_once( $order, 'wrong_network:' . $first['network'] . ':' . $first['txid'], $detail ) && $settled ) {
		$order->save();
		wp_mail(
			get_option( 'admin_email' ),
			sprintf(
				/* translators: 1: site name, 2: order id */
				__( '[%1$s] USDT wrong-network payment needs reconciliation (order #%2$d)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				get_bloginfo( 'name' ),
				$order->get_id()
			),
			$detail
		);
	}
	$order->save();
	return array(
		'status'  => 'wrong_network',
		'message' => sprintf(
			/* translators: %s: detected network label */
			__( 'That transaction looks like a payment on %s, not the network for this order. Contact the store with your transaction ID; do not pay again until they confirm.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			usdtpay_network_label( $first['network'] )
		),
	);
}

/**
 * Record an overpayment (claimed, classified, never auto-applied).
 *
 * @param WC_Order $order      Fresh order.
 * @param string   $network    Network.
 * @param string   $normalized TXID.
 * @param string   $received   This TXID's base units.
 * @param string   $total      Accumulated total base units.
 * @param string   $expected   Expected base units.
 * @param int      $decimals   Decimals of $total/$expected (18 when
 *                             the total spans networks).
 * @param int      $conf       Confirmations.
 * @param bool     $claim_exact Claim the exact payment.
 * @param string|null $received_meta Value for _usdtpay_received_base_units
 *                             (order-network units, its stored contract)
 *                             when $total is denominated elsewhere.
 * @return array{status:string,message:string}
 */
function usdtpay_record_overpaid( $order, $network, $normalized, $received, $total, $expected, $decimals, $conf, $claim_exact = false, $received_meta = null ) {
	// Only an exact unique-amount payment is claimed automatically. A
	// non-exact overpayment is registered detected + needs_review for
	// manual acceptance (which claims it), never auto-claimed: it may
	// be somebody else's money.
	if ( $claim_exact ) {
		$claim = usdtpay_claim_txid_detailed( $network, $normalized, $order->get_id() );
		if ( 'replay' === $claim ) {
			$order->save();
			return array( 'status' => 'replay', 'message' => __( 'This transaction was already used to pay an order. Each payment can only pay one order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		}
		if ( 'error' === $claim ) {
			usdtpay_queue_claim_retry( $order, $network, $normalized );
			$order->save();
			return array( 'status' => 'unavailable', 'message' => __( 'We could not record the payment right now. Your transaction ID was saved and we will verify it automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		}
		usdtpay_clear_claim_retry( $order, $network, $normalized );
		usdtpay_add_partial_entry( $order, $network, $normalized, $received, $conf );
	} else {
		usdtpay_record_detected_payment( $order, $network, $normalized, $received, 'amount_mismatch' );
	}
	usdtpay_set_meta_status( $order, 'overpaid' );
	$order->update_meta_data( '_usdtpay_review_reason', 'overpaid' );
	$order->update_meta_data( '_usdtpay_received_base_units', null !== $received_meta ? $received_meta : $total );
	// Keep schedule while follow/claim/sweep/second/unsettled work lives.
	$order->update_meta_data( '_usdtpay_next_check_at',
		( array() !== usdtpay_sweep_pending_entries( $order )
			|| array() !== usdtpay_follow_payments( $order )
			|| array() !== usdtpay_claim_retry_entries( $order )
			|| usdtpay_has_pending_second( $order )
			|| array() !== usdtpay_wrongnet_unsettled_entries( $order ) )
			? time() + 15 * MINUTE_IN_SECONDS : 0 );
	$detail = sprintf(
		/* translators: 1: received total, 2: expected, 3: txid, 4: claimed note */
		__( 'USDT overpayment: received %1$s USDT in total, expected %2$s (latest TXID %3$s). %4$s Needs manual reconciliation in WooCommerce > USDT Payments.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
		usdtpay_format_base_units( $total, $decimals ),
		usdtpay_format_base_units( $expected, $decimals ),
		$normalized,
		$claim_exact
			? __( 'The exact-amount payment was claimed for this order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
			: __( 'It was registered without claiming, because a non-exact amount does not bind to this order; accepting it manually will claim it.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
	);
	if ( usdtpay_add_note_once( $order, 'overpaid:' . $normalized, $detail ) ) {
		$order->save();
		wp_mail(
			get_option( 'admin_email' ),
			sprintf(
				/* translators: 1: site name, 2: order id */
				__( '[%1$s] USDT overpayment needs reconciliation (order #%2$d)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				get_bloginfo( 'name' ),
				$order->get_id()
			),
			$detail
		);
	}
	$order->save();
	return array(
		'status'  => 'overpaid',
		'message' => __( 'We received more than the exact order total. The store will review and confirm your order manually; keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
	);
}

/**
 * Add a partial-payment entry if this TXID is not recorded yet.
 * Only for claimed payments (legacy partials / exact-total completion).
 *
 * @param WC_Order $order      Order.
 * @param string   $network    Network.
 * @param string   $normalized TXID.
 * @param string   $received   Base units.
 * @param int      $conf       Confirmations.
 */
function usdtpay_add_partial_entry( $order, $network, $normalized, $received, $conf ) {
	$partials = usdtpay_partial_payments( $order );
	foreach ( $partials as $entry ) {
		// Canonical identity: the same payment already recorded in
		// another encoding (TON base64 vs hex, TRON/EVM 0x vs bare)
		// is not a second partial.
		if ( usdtpay_partial_identity_key( (string) $entry['network'], (string) $entry['txid'] )
			=== usdtpay_partial_identity_key( $network, $normalized ) ) {
			return;
		}
	}
	$before_total = usdtpay_partials_total( $order, $network );
	$partials[] = array(
		'network'             => $network,
		'txid'                => $normalized,
		'received_base_units' => $received,
		'confirmations'       => $conf,
		'at'                  => time(),
	);
	usdtpay_set_meta_list( $order, '_usdtpay_partial_payments', $partials, 100 );
	if ( $network === (string) $order->get_meta( '_usdtpay_network' ) ) {
		$order->update_meta_data(
			'_usdtpay_partials_total_base_units',
			USDTPay_Validator::decimal_add( $before_total, (string) $received )
		);
	}
}

/**
 * Wrong-amount handling. A non-exact payment NEVER auto-credits and is
 * NEVER claimed: it is registered detected + needs_review for manual
 * acceptance by the admin (who claims it then). The single exception
 * is an admin-accepted partial: when _usdtpay_remaining_amount is set
 * and this payment is exact to that remainder with finality and every
 * gate green, a unique-suffix remainder claims and auto-completes,
 * while a round remainder (or changed wallet) is claimed for manual
 * review and never auto-completes. A second non-exact payment is
 * likewise only registered.
 *
 * @param WC_Order    $order         Fresh order.
 * @param string      $network       Network.
 * @param string      $normalized    TXID.
 * @param string      $received      Received base units.
 * @param string|null $expected      Expected base units.
 * @param int         $decimals      Decimals.
 * @param int         $conf          Confirmations.
 * @param int         $min_conf      Required confirmations.
 * @param string      $review_reason Review reason, if any.
 * @param string      $amount        Expected decimal amount.
 * @param bool        $finality_met  Finality reached.
 * @return array{status:string,message:string}
 */
function usdtpay_handle_wrong_amount( $order, $network, $normalized, $received, $expected, $decimals, $conf, $min_conf, $review_reason, $amount, $finality_met = false, $result = array() ) {
	$partials_total = usdtpay_partials_total( $order, $network );
	// Cross-network partial money (e.g. an 18-decimal BSC partial on
	// a 6-decimal order network) is invisible to the same-network
	// sum: classification and totals judge on 18-decimal units.
	$partials_total18 = usdtpay_partials_total_units18( $order );
	if ( null === $expected || '0' === $received ) {
		// Net-zero / unreadable: not "underpaid", never overwrite the
		// recorded received total with zero, never invite a remainder.
		$order->update_meta_data( '_usdtpay_received_base_units', $partials_total );
		if ( '0' !== $partials_total18 ) {
			usdtpay_set_meta_status( $order, 'needs_review' );
			$order->update_meta_data( '_usdtpay_review_reason', 'amount_mismatch' );
		}
		$order->update_meta_data( '_usdtpay_next_check_at', 0 );
		usdtpay_add_note_once(
			$order,
			'wrong_amount_zero:' . $normalized,
			sprintf(
				/* translators: %s: txid */
				__( 'Submitted TXID %s has a net USDT amount of zero for our wallet, so no payment was applied or claimed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$normalized
			)
		);
		$order->save();
		return array(
			'status'  => 'wrong_amount',
			'message' => __( 'That transaction did not pay the exact order total to our wallet. Contact the store with your transaction ID; do not pay again until they confirm.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
		);
	}
	if ( $conf < $min_conf || ! $finality_met ) {
		// Corroborated pending exact remainder with gates green (incl.
		// round / STOP): claim early so it cannot be presented
		// elsewhere while confirming; completion waits for finality.
		$pending_remaining = trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_remaining_amount' ) ) );
		if ( '' !== $pending_remaining && usdtpay_pending_claimable( $result )
			&& ( '' === $review_reason || 'address_changed' === $review_reason ) ) {
			$pending_units = USDTPay_Validator::amount_to_base_units( $pending_remaining, $decimals );
			$pending_row = usdtpay_reservation_row( $network, (string) $order->get_meta( '_usdtpay_address' ), $pending_remaining, (int) $order->get_id() );
			if ( null !== $pending_units
				&& 0 === USDTPay_Validator::decimal_compare( $received, $pending_units )
				&& (int) $order->get_meta( '_usdtpay_remaining_accepted_at' ) > 0
				&& $pending_row && (int) $pending_row->order_id === (int) $order->get_id()
				&& (int) $pending_row->expires_at > time() ) {
				$pending_claim = usdtpay_claim_txid_detailed( $network, $normalized, $order->get_id() );
				if ( 'error' === $pending_claim ) {
					usdtpay_queue_claim_retry( $order, $network, $normalized );
				} elseif ( 'replay' !== $pending_claim ) {
					usdtpay_clear_claim_retry( $order, $network, $normalized );
					usdtpay_record_detected_payment( $order, $network, $normalized, $received, 'second_payment' );
				}
			}
		}
		// Pre-finality: follow it, claim/credit nothing yet. Existing
		// money evidence keeps its classification (never degraded).
		if ( '0' === $partials_total18
			&& '' === (string) $order->get_meta( '_usdtpay_detected_txid' ) ) {
			usdtpay_set_meta_status( $order, 'confirming' );
			$order->update_meta_data( '_usdtpay_txid', $normalized );
		}
		$order->update_meta_data( '_usdtpay_confirmations', $conf );
		$order->update_meta_data( '_usdtpay_last_submitted_txid', $normalized );
		$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
		$order->save();
		return array(
			'status'  => 'pending_confirmations',
			'message' => sprintf(
				/* translators: 1: current confirmations, 2: required confirmations */
				_n( 'Payment found. It has %1$d of %2$d confirmation; we will keep checking automatically.', 'Payment found. It has %1$d of %2$d confirmations; we will keep checking automatically.', $min_conf, 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$conf,
				$min_conf
			),
		);
	}
	// Admin-accepted partial remainder, paid exactly: claim + complete
	// ONLY with its own live reservation, temporal link to the
	// acceptance, coherence, arithmetic and finality. Anything
	// missing is needs_review without claiming (a remainder amount is
	// not unique by itself: it may be another order's payment).
	$remaining_amount = trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_remaining_amount' ) ) );
	if ( '' !== $remaining_amount ) {
		$remaining_units = USDTPay_Validator::amount_to_base_units( $remaining_amount, $decimals );
		if ( null !== $remaining_units
			&& 0 === USDTPay_Validator::decimal_compare( $received, $remaining_units ) ) {
			$accepted_at = (int) $order->get_meta( '_usdtpay_remaining_accepted_at' );
			$tx_ts = isset( $result['tx_timestamp'] ) ? (int) $result['tx_timestamp'] : 0;
			$address = (string) $order->get_meta( '_usdtpay_address' );
			$own_row = usdtpay_reservation_row( $network, $address, $remaining_amount, (int) $order->get_id() );
			$own_live = $own_row && (int) $own_row->order_id === (int) $order->get_id()
				&& (int) $own_row->expires_at > time();
			$accepted_total = trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_accepted_partial_total' ) ) );
			$arithmetic = 0 === USDTPay_Validator::decimal_compare(
				USDTPay_Validator::decimal_add(
					usdtpay_partials_total_units18( $order ),
					usdtpay_amount_units18( usdtpay_format_base_units( $received, $decimals ) )
				),
				usdtpay_amount_units18( $amount )
			) && ( '' === $accepted_total || 0 === USDTPay_Validator::decimal_compare(
				USDTPay_Validator::decimal_add( usdtpay_amount_units18( $accepted_total ), usdtpay_amount_units18( $remaining_amount ) ),
				usdtpay_amount_units18( $amount )
			) );
			// Late grace: the store invited this remainder after the
			// window; a TX inside acceptance+7d with a live own
			// reservation is not "late".
			if ( 'late' === $review_reason && $accepted_at > 0 && $tx_ts >= $accepted_at - 300
				&& $tx_ts <= $accepted_at + 7 * DAY_IN_SECONDS && $own_live ) {
				$review_reason = '';
			}
			$gate_reason = '';
			if ( '' !== $review_reason ) {
				$gate_reason = $review_reason;
			} elseif ( ! usdtpay_snapshot_coherent( $order, $network, $address, (string) $order->get_meta( '_usdtpay_expected_amount' ) ) ) {
				$gate_reason = 'incoherent_snapshot';
			} elseif ( $accepted_at <= 0 ) {
				$gate_reason = 'remaining_unbound';
			} elseif ( ! $own_live ) {
				$gate_reason = 'remaining_unreserved';
			} elseif ( usdtpay_amount_reserved_by_other( $network, $address, $remaining_amount, (int) $order->get_id() ) ) {
				$gate_reason = 'reservation_conflict';
			} elseif ( $tx_ts <= 0 || $tx_ts < $accepted_at - 300 ) {
				$gate_reason = 'remaining_predates_acceptance';
			} elseif ( ! $arithmetic ) {
				$gate_reason = 'remaining_arithmetic';
			}
			if ( '' === $gate_reason && ! usdtpay_amount_has_unique_micro_suffix( $remaining_amount ) ) {
				$gate_reason = 'remaining_round_amount';
			}
			if ( '' !== $gate_reason ) {
				// Round remainder / STOP, other gates green: CLAIMED for
				// manual review, never auto-completed (R5-03-01).
				$rem_claimed = false;
				if ( in_array( $gate_reason, array( 'remaining_round_amount', 'address_changed' ), true ) ) {
					$round_claim = usdtpay_claim_txid_detailed( $network, $normalized, $order->get_id() );
					if ( 'error' === $round_claim ) {
						usdtpay_queue_claim_retry( $order, $network, $normalized );
					} elseif ( 'replay' !== $round_claim ) {
						$rem_claimed = true;
						usdtpay_clear_claim_retry( $order, $network, $normalized );
						usdtpay_record_detected_payment( $order, $network, $normalized, $received, 'second_payment' );
					}
				} else {
					usdtpay_record_detected_payment( $order, $network, $normalized, $received, 'amount_mismatch' );
				}
				usdtpay_flag_needs_review(
					$order,
					$gate_reason,
					$normalized,
					$rem_claimed
						? __( 'An exact remaining-amount payment was detected and claimed for this order for manual review (round remainder or changed wallet address): it was NOT auto-applied and the order was not completed automatically. Confirm it by hand before fulfilling; do not ask the customer to pay the accepted partial again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
						: __( 'An exact remaining-amount payment was detected but a remainder requirement is missing (own reservation, acceptance time link, coherence or arithmetic), so it was registered without claiming or auto-applying. Needs manual reconciliation; do not ask the customer to pay the accepted partial again.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
				);
				$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
				$order->save();
				return array(
					'status'  => 'needs_review',
					'message' => __( 'We found your payment, but this order needs manual review by the store before it can be confirmed. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				);
			}
			$claim = usdtpay_claim_txid_detailed( $network, $normalized, $order->get_id() );
			if ( 'replay' === $claim ) {
				$order->save();
				return array( 'status' => 'replay', 'message' => __( 'This transaction was already used to pay an order. Each payment can only pay one order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			}
			if ( 'error' === $claim ) {
				usdtpay_queue_claim_retry( $order, $network, $normalized );
				$order->save();
				return array( 'status' => 'unavailable', 'message' => __( 'We could not record the payment right now. Your transaction ID was saved and we will verify it automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			}
			usdtpay_clear_claim_retry( $order, $network, $normalized );
			usdtpay_add_partial_entry( $order, $network, $normalized, $received, $conf );
			$order->update_meta_data( '_usdtpay_received_base_units', $expected );
			// remaining_amount stays until completion lands (cleared in
			// usdtpay_complete_paid_order): a crash/veto here must not
			// invite re-paying the accepted partial.
			$order->save();
			if ( ! usdtpay_complete_paid_order( $order, $normalized, 'paid' ) ) {
				return array(
					'status'  => 'needs_review',
					'message' => __( 'We found your payment, but this order needs manual review by the store before it can be confirmed. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				);
			}
			usdtpay_add_note_once(
				$order,
				'paid_remaining:' . $normalized,
				sprintf(
					/* translators: 1: remaining amount, 2: network, 3: txid */
					__( 'USDT remaining amount verified on-chain: %1$s USDT on %2$s (TXID %3$s), completing an admin-accepted partial payment.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					$remaining_amount,
					usdtpay_network_label( $network ),
					$normalized
				)
			);
			$order->save();
			return array( 'status' => 'ok', 'message' => __( 'Payment verified on-chain. Thank you!', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		}
	}
	// Follow TXID, final non-exact: register detected, keep the
	// order's classification (underpaid/veto/cancelled), end follow.
	if ( usdtpay_is_follow_txid( $order, $network, $normalized ) ) {
		usdtpay_record_detected_payment( $order, $network, $normalized, $received, 'amount_mismatch' );
		usdtpay_clear_follow_txid( $order, $network, $normalized );
		$order->update_meta_data( '_usdtpay_next_check_at', array() !== usdtpay_sweep_pending_entries( $order ) ? time() + 15 * MINUTE_IN_SECONDS : 0 );
		$order->save();
		return array(
			'status'  => 'needs_review',
			'message' => __( 'We found your payment, but this order needs manual review by the store before it can be confirmed. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
		);
	}
	// Non-exact final payment: register detected + needs_review only.
	// Overpayment judged on accepted partials + this payment vs
	// expected (60 + 50 on a 100 order IS overpaid, R5-03-09), in
	// 18-decimal units so a cross-network partial counts too.
	$total18    = USDTPay_Validator::decimal_add(
		$partials_total18,
		usdtpay_amount_units18( usdtpay_format_base_units( $received, $decimals ) )
	);
	$expected18 = usdtpay_amount_units18( $amount );
	$is_over    = null !== $expected18
		&& USDTPay_Validator::decimal_compare( $total18, $expected18 ) > 0;
	usdtpay_record_detected_payment( $order, $network, $normalized, $received, 'amount_mismatch' );
	$order->update_meta_data( '_usdtpay_txid', $normalized );
	$order->update_meta_data( '_usdtpay_confirmations', $conf );
	if ( $is_over ) {
		return usdtpay_record_overpaid(
			$order,
			$network,
			$normalized,
			$received,
			$total18,
			$expected18,
			18,
			$conf,
			false,
			USDTPay_Validator::decimal_add( $partials_total, $received )
		);
	}
	usdtpay_flag_needs_review(
		$order,
		'' !== $review_reason ? $review_reason : 'underpaid',
		$normalized,
		sprintf(
			/* translators: 1: received, 2: expected, 3: network, 4: txid */
			__( 'A non-exact USDT payment of %1$s USDT (expected exactly %2$s) on %3$s (TXID %4$s) was registered for manual reconciliation and NOT claimed or auto-credited, because only the exact unique amount binds to this order. Accepting it manually will claim it; the customer must not send more until reviewed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			usdtpay_format_base_units( $received, $decimals ),
			$amount,
			usdtpay_network_label( $network ),
			$normalized
		)
	);
	$order->save();
	return array(
		'status'  => 'needs_review',
		'message' => sprintf(
			/* translators: 1: received, 2: expected */
			__( 'We received %1$s of %2$s USDT. This order needs manual review by the store; do not send more until they contact you. Keep your transaction ID.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			usdtpay_format_base_units( $received, $decimals ),
			$amount
		),
	);
}

/**
 * Store a one-time TXID-submission notice and return the redirect
 * URL carrying its token. wc_add_notice() must NOT be used in the
 * admin-post handler: WooCommerce only initializes its session on
 * the frontend, so WC()->session is null there and wc_add_notice()
 * fatals. The message lives in a short-lived transient keyed by
 * the hash of an unguessable token bound to the order; the render
 * hooks below consume it exactly once on the redirect target
 * (thank-you / view-order / admin order edit).
 *
 * @param string $redirect Target URL.
 * @param int    $order_id Order the notice belongs to.
 * @param string $message  Notice text.
 * @param string $type     success|notice|error.
 * @return string Redirect URL with the notice token.
 */
function usdtpay_txid_notice_redirect( $redirect, $order_id, $message, $type ) {
	try {
		$token = bin2hex( random_bytes( 16 ) );
	} catch ( Throwable $e ) {
		$token = hash( 'sha256', wp_generate_password( 32, false ) . '|' . $order_id . '|' . microtime( true ) );
		$token = substr( $token, 0, 32 );
	}
	set_transient(
		'usdtpay_notice_' . hash( 'sha256', $token ),
		array(
			'order_id' => (int) $order_id,
			'message'  => (string) $message,
			'type'     => in_array( $type, array( 'success', 'notice', 'error' ), true ) ? $type : 'notice',
		),
		5 * MINUTE_IN_SECONDS
	);
	return add_query_arg( 'usdtpay_notice', $token, $redirect );
}

/**
 * Render (and consume) a TXID-submission notice from its transient.
 * Only on the order it was bound to; a token presented on another
 * order renders nothing and is left to expire.
 *
 * @param int  $order_id Order being rendered (0 = admin screen).
 * @param bool $admin    Admin notice styling.
 */
function usdtpay_render_txid_notice( $order_id = 0, $admin = false ) {
	if ( $admin && ! current_user_can( 'edit_shop_orders' ) ) {
		return; // Admin branch: staff only, even with a valid token.
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- one-time unguessable token, read-only render.
	$token = isset( $_GET['usdtpay_notice'] ) && is_string( $_GET['usdtpay_notice'] )
		? sanitize_text_field( wp_unslash( $_GET['usdtpay_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
		return;
	}
	$key    = 'usdtpay_notice_' . hash( 'sha256', $token );
	$notice = get_transient( $key );
	if ( ! is_array( $notice ) || ! isset( $notice['order_id'], $notice['message'], $notice['type'] ) ) {
		return;
	}
	if ( $admin ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- order id only scopes the render.
		$order_id = isset( $_GET['id'] ) && is_scalar( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			: ( isset( $_GET['post'] ) && is_scalar( $_GET['post'] ) ? absint( wp_unslash( $_GET['post'] ) ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}
	if ( (int) $notice['order_id'] !== (int) $order_id ) {
		return;
	}
	delete_transient( $key ); // One-time: consumed by this render.
	$type = in_array( $notice['type'], array( 'success', 'notice', 'error' ), true ) ? $notice['type'] : 'notice';
	if ( $admin ) {
		$class = 'error' === $type ? 'notice-error' : ( 'success' === $type ? 'notice-success' : 'notice-info' );
		echo '<div class="notice ' . esc_attr( $class ) . '"><p>' . esc_html( $notice['message'] ) . '</p></div>';
		return;
	}
	$class = 'error' === $type ? 'woocommerce-error' : ( 'success' === $type ? 'woocommerce-message' : 'woocommerce-info' );
	echo '<div class="' . esc_attr( $class ) . '" role="alert">' . esc_html( $notice['message'] ) . '</div>';
}
add_action( 'woocommerce_thankyou_usdtpay', 'usdtpay_render_txid_notice', 5 );
add_action( 'woocommerce_view_order', 'usdtpay_render_txid_notice', 5 );
add_action(
	'admin_notices',
	static function () {
		usdtpay_render_txid_notice( 0, true );
	}
);

/**
 * Customer TXID submission handler (thank-you / view-order form).
 * Authorization: nonce + (order key OR order owner OR shop manager).
 * State/expiry guards live in usdtpay_verify_order_payment(): terminal or
 * late orders are recorded for reconciliation, never auto-paid.
 */
function usdtpay_handle_txid_submission() {
	$order_id = isset( $_POST['order_id'] ) && is_scalar( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified next.
	$nonce    = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified next.
	if ( ! $order_id || '' === $nonce || ! wp_verify_nonce( $nonce, 'usdtpay_submit_txid_' . $order_id ) ) {
		wp_die( esc_html__( 'Invalid request.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 403 );
	}
	$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
	if ( ! $order || 'usdtpay' !== $order->get_payment_method() ) {
		wp_die( esc_html__( 'Invalid order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 403 );
	}

	$order_key = usdtpay_post_string( 'order_key' );
	$is_owner  = get_current_user_id() > 0 && get_current_user_id() === $order->get_customer_id();
	$has_key   = '' !== $order_key && hash_equals( (string) $order->get_order_key(), $order_key );
	$is_staff  = current_user_can( 'edit_shop_orders' ) && current_user_can( 'edit_shop_order', $order_id );
	if ( ! $has_key && ! $is_owner && ! $is_staff ) {
		wp_die( esc_html__( 'You are not allowed to verify this order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 403 );
	}

	$redirect = $is_staff && ! $is_owner ? $order->get_edit_order_url()
		: ( $is_owner ? $order->get_view_order_url() : $order->get_checkout_order_received_url() );

	$txid = usdtpay_post_string( 'usdtpay_txid' );
	if ( strlen( trim( $txid ) ) > USDTPAY_MAX_TXID_LENGTH ) {
		wp_safe_redirect( usdtpay_txid_notice_redirect( $redirect, $order_id, __( 'That transaction ID does not have the right format for this network. Copy it exactly from your wallet or block explorer.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' ) );
		exit;
	}

	// Invalid format burns no rate-limit bucket at all: a value that
	// cannot exist on the order network or any configured network is
	// rejected before counting. Test forms (any capitalisation) go to
	// the test bucket, never the real one.
	$scope = usdtpay_is_test_form( $txid ) ? 'test' : 'verify';
	if ( 'verify' === $scope ) {
		$order_network = (string) $order->get_meta( '_usdtpay_network' );
		$valid_somewhere = '' !== USDTPay_Validator::normalize_txid( trim( $txid ), $order_network );
		if ( ! $valid_somewhere ) {
			foreach ( array_keys( usdtpay_configured_networks() ) as $candidate_network ) {
				if ( '' !== USDTPay_Validator::normalize_txid( trim( $txid ), $candidate_network ) ) {
					$valid_somewhere = true;
					break;
				}
			}
		}
		if ( ! $valid_somewhere ) {
			// Cheap invalid-format bucket: bounded, never touches
			// verify/global buckets.
			if ( ! usdtpay_rate_limit_allows( usdtpay_client_ip(), $order_id, 'invalid' ) ) {
				wp_safe_redirect( usdtpay_txid_notice_redirect( $redirect, $order_id, __( 'Too many verification attempts. Please wait and try again later.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' ) );
				exit;
			}
			wp_safe_redirect( usdtpay_txid_notice_redirect( $redirect, $order_id, __( 'That transaction ID does not have the right format for this network. Copy it exactly from your wallet or block explorer.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' ) );
			exit;
		}
		// Same TXID already in backoff: answer from meta, no RPC, no
		// bucket burn. Cron follows it at next_check_at.
		$normalized_submitted = USDTPay_Validator::normalize_txid( trim( $txid ), $order_network );
		if ( '' !== $normalized_submitted
			&& $normalized_submitted === (string) $order->get_meta( '_usdtpay_last_submitted_txid' )
			&& (int) $order->get_meta( '_usdtpay_next_check_at' ) > time()
			&& in_array( (string) $order->get_meta( '_usdtpay_status' ), array( 'confirming', 'wrong_network_pending', 'awaiting_payment' ), true ) ) {
			wp_safe_redirect( usdtpay_txid_notice_redirect( $redirect, $order_id, __( 'Your transaction ID was saved and will be verified automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'notice' ) );
			exit;
		}
	}
	// Layered rate limit: narrow buckets before the conditional global.
	$ip = usdtpay_client_ip();
	if ( ! usdtpay_rate_limit_allows( $ip, $order_id, $scope ) ) {
		wp_safe_redirect( usdtpay_txid_notice_redirect( $redirect, $order_id, __( 'Too many verification attempts. Please wait and try again later.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), 'error' ) );
		exit;
	}

	$result = usdtpay_verify_order_payment( $order, $txid, array( 'source' => 'customer' ) );
	$type   = 'ok' === $result['status'] ? 'success'
		: ( in_array( $result['status'], array( 'pending_confirmations', 'needs_review', 'underpaid', 'busy' ), true ) ? 'notice' : 'error' );
	wp_safe_redirect( usdtpay_txid_notice_redirect( $redirect, $order_id, $result['message'], $type ) );
	exit;
}
add_action( 'admin_post_usdtpay_submit_txid', 'usdtpay_handle_txid_submission' );
add_action( 'admin_post_nopriv_usdtpay_submit_txid', 'usdtpay_handle_txid_submission' );

/* -------------------------------------------------------------------------
 * Cron: expiry first (no RPC), then re-verification ordered by expiry,
 * batched with a time budget, backoff via _usdtpay_next_check_at.
 * ---------------------------------------------------------------------- */

/**
 * Deadline after which a classified order stops holding stock: grace
 * after the payment window (or classification time when no window).
 *
 * @param WC_Order $order Order.
 * @return int Unix ts, 0 when not classified.
 */
function usdtpay_classified_deadline( $order ) {
	$meta_status = (string) $order->get_meta( '_usdtpay_status' );
	$grace_days  = array(
		'confirming'            => 7,
		'wrong_network_pending' => 7,
		'underpaid'             => 7,
		'overpaid'              => 30,
		'wrong_network'         => 30,
		'needs_review'          => 30,
	);
	if ( ! isset( $grace_days[ $meta_status ] ) ) {
		return 0;
	}
	$days = function_exists( 'apply_filters' )
		? (int) apply_filters( 'usdtpay_classified_grace_days', $grace_days[ $meta_status ], $meta_status, $order )
		: $grace_days[ $meta_status ];
	$base = (int) $order->get_meta( '_usdtpay_expires_at' );
	if ( $base <= 0 ) {
		$base = (int) $order->get_meta( '_usdtpay_classified_at' );
	}
	if ( $base <= 0 ) {
		$base = usdtpay_snapshot_created_at( $order );
	}
	return $base > 0 ? $base + max( 1, $days ) * DAY_IN_SECONDS : 0;
}

/**
 * Whether expiry would cancel this order right now (no lock; the real
 * transition re-checks under the order lock on a fresh copy).
 *
 * @param WC_Order $order Order.
 * @return bool
 */
/**
 * In-window unresolved TXIDs still inside their follow budget:
 * submitted/unavailable/not-found history first seen inside the
 * payment window, attempts under the cap, and no later than
 * expires+7d. A bogus post-expiry TXID never holds stock.
 *
 * @return array<int,array> History entries.
 */
function usdtpay_unresolved_in_window( $order ) {
	$expires = (int) $order->get_meta( '_usdtpay_expires_at' );
	if ( $expires <= 0 || time() > $expires + 7 * DAY_IN_SECONDS ) {
		return array();
	}
	$out = array();
	foreach ( usdtpay_meta_list( $order, '_usdtpay_txids_seen' ) as $entry ) {
		if ( ! is_array( $entry ) || ! isset( $entry['txid'], $entry['result'] )
			|| ! in_array( $entry['result'], array( 'submitted', 'unavailable', 'not_found', 'second_payment_submitted' ), true )
			|| (int) ( $entry['attempts'] ?? 0 ) >= 30
			|| '' === (string) $entry['txid'] || 'test-token' === (string) $entry['txid'] ) {
			continue;
		}
		$first = isset( $entry['first_seen'] ) ? (int) $entry['first_seen'] : (int) ( $entry['last_seen'] ?? 0 );
		if ( $first > 0 && $first <= $expires ) {
			$out[] = $entry;
		}
	}
	// Legacy primary without history form.
	$txid = (string) $order->get_meta( '_usdtpay_txid' );
	if ( array() === $out && '' !== $txid ) {
		$first = usdtpay_txid_first_seen( $order, (string) $order->get_meta( '_usdtpay_network' ), $txid );
		if ( $first > 0 && $first <= $expires
			&& in_array( (string) $order->get_meta( '_usdtpay_status' ), array( '', 'awaiting_payment', 'confirming', 'wrong_network_pending' ), true ) ) {
			$out[] = array( 'txid' => $txid, 'result' => 'submitted', 'attempts' => 0, 'first_seen' => $first );
		}
	}
	return $out;
}

function usdtpay_expire_decision( $order ) {
	if ( ! $order || 'usdtpay' !== $order->get_payment_method() || usdtpay_order_is_paid( $order ) ) {
		return false;
	}
	if ( ! in_array( $order->get_status(), array( 'pending', 'on-hold' ), true ) ) {
		return false;
	}
	$meta_status = (string) $order->get_meta( '_usdtpay_status' );
	$deadline    = usdtpay_classified_deadline( $order );
	if ( $deadline > 0 ) {
		// Never abandon an in-window unresolved TXID at the
		// classified deadline while its follow budget remains.
		return time() > $deadline && array() === usdtpay_unresolved_in_window( $order );
	}
	$expires = (int) $order->get_meta( '_usdtpay_expires_at' );
	// Recorded money (partials/detected) never cancels silently at
	// window+grace: it gets the classified deadline instead.
	if ( '0' !== usdtpay_partials_total_units18( $order )
		|| '' !== (string) $order->get_meta( '_usdtpay_detected_txid' ) ) {
		$base = $expires > 0 ? $expires : usdtpay_snapshot_created_at( $order );
		return $base > 0 && time() > $base + 7 * DAY_IN_SECONDS;
	}
	if ( $expires <= 0 || time() <= $expires ) {
		return false;
	}
	// Submitted in-window but unresolved (RPC down / not found):
	// followed up to expires+7d / attempt cap, never abandoned
	// at 48h with the schedule cleared.
	if ( array() !== usdtpay_unresolved_in_window( $order ) ) {
		return false;
	}
	return true;
}

/**
 * What cron should do with an order now: rescue|verify|none, plus the
 * TXID to verify. History is consulted so a genuine TXID displaced by a
 * later bogus submission (or submitted during an RPC outage on a
 * terminal order) is still the one re-verified.
 *
 * @param WC_Order $order Order.
 * @return array{action:string,txid:string}
 */
/**
 * Retry a refund-driven status transition that failed in admin
 * (to refunded after a full refund record, or back to the final
 * status after a void). Bounded attempts with backoff; at the
 * cap the marker retires with a note instead of spinning.
 * Caller holds the order lock and saves via this function.
 *
 * @return bool Whether the target status now holds.
 */
function usdtpay_retry_refund_status( $order ) {
	$target = (string) $order->get_meta( '_usdtpay_refund_status_pending' );
	if ( ! in_array( $target, array( 'refunded', 'processing', 'completed', 'on-hold' ), true ) ) {
		$order->delete_meta_data( '_usdtpay_refund_status_pending' );
		$order->delete_meta_data( '_usdtpay_refund_status_attempts' );
		$order->save();
		return false;
	}
	$current = $order->get_status();
	if ( $current === $target ) {
		$order->delete_meta_data( '_usdtpay_refund_status_pending' );
		$order->delete_meta_data( '_usdtpay_refund_status_attempts' );
		$order->save();
		return true;
	}
	$allowed = 'refunded' === $target
		? in_array( $current, array( 'processing', 'completed', 'on-hold', 'pending' ), true )
		: 'refunded' === $current;
	$result = false;
	if ( $allowed ) {
		try {
			$result = $order->update_status( $target, __( 'Status set by Zorvanx Payment Gateway for USDT after a recorded refund change (automatic retry).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		} catch ( Throwable $e ) {
			$result = false;
		}
	}
	if ( false !== $result && $order->get_status() === $target ) {
		$order->delete_meta_data( '_usdtpay_refund_status_pending' );
		$order->delete_meta_data( '_usdtpay_refund_status_attempts' );
		$order->save();
		return true;
	}
	$attempts = (int) $order->get_meta( '_usdtpay_refund_status_attempts' ) + 1;
	if ( $attempts >= 30 || ! $allowed ) {
		$order->delete_meta_data( '_usdtpay_refund_status_pending' );
		$order->delete_meta_data( '_usdtpay_refund_status_attempts' );
		usdtpay_add_note_once( $order, 'refund_status_retired:' . $target, __( 'Automatic retries of the refund-driven order status ended. Move the order status manually; the refund record itself stands.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
		$order->save();
		return false;
	}
	$order->update_meta_data( '_usdtpay_refund_status_attempts', $attempts );
	$order->update_meta_data( '_usdtpay_next_check_at', time() + min( 6 * HOUR_IN_SECONDS, 15 * MINUTE_IN_SECONDS * ( 2 ** min( $attempts, 5 ) ) ) );
	$order->save();
	return false;
}

function usdtpay_cron_candidate_action( $order ) {
	$none = array( 'action' => 'none', 'txid' => '' );
	if ( ! $order || 'usdtpay' !== $order->get_payment_method() ) {
		return $none;
	}
	$next_check  = (int) $order->get_meta( '_usdtpay_next_check_at' );
	$meta_status = (string) $order->get_meta( '_usdtpay_status' );
	$primary     = (string) $order->get_meta( '_usdtpay_txid' );
	$last        = (string) $order->get_meta( '_usdtpay_last_submitted_txid' );
	$first_classified = (int) $order->get_meta( '_usdtpay_first_classified_at' );
	if ( 0 === $first_classified ) {
		$first_classified = (int) $order->get_meta( '_usdtpay_classified_at' );
	}

	/* Completion rescue (crash marker / veto / final status), in any
	 * Woo status: processing/completed with final_status_pending must
	 * be seen too. Bounded in the rescue itself (attempt caps). */
	if ( $next_check <= time()
		&& ( '1' === (string) $order->get_meta( '_usdtpay_completion_pending' )
			|| '' !== (string) $order->get_meta( '_usdtpay_final_status_pending' )
			|| ( in_array( $meta_status, array( 'paid', 'paid_manual', 'paid_test' ), true )
				&& in_array( $order->get_status(), array( 'pending', 'on-hold' ), true )
				&& ! ( method_exists( $order, 'get_date_paid' ) && $order->get_date_paid() ) ) ) ) {
		return array( 'action' => 'rescue', 'txid' => $primary );
	}

	if ( $next_check <= time()
		&& '' !== (string) $order->get_meta( '_usdtpay_refund_status_pending' ) ) {
		return array( 'action' => 'refund_status', 'txid' => $primary );
	}

	if ( $next_check > time() ) {
		return $none; // Backoff.
	}

	/* Money queues first: claim/follow/sweep/second/wrongnet are
	 * consumed (or retired at their own caps) before any age retire,
	 * so retire can never mask a queue behind it (R5-05-12). Every
	 * queue entry carries attempts + first-seen age: consumption
	 * either resolves it, increments attempts with backoff, or the
	 * cap retires it with evidence conserved. */
	$claim_entries = usdtpay_claim_retry_entries( $order );
	if ( array() !== $claim_entries ) {
		usort(
			$claim_entries,
			static function ( $a, $b ) {
				$by_attempts = (int) ( $a['attempts'] ?? 0 ) <=> (int) ( $b['attempts'] ?? 0 );
				return 0 !== $by_attempts ? $by_attempts
					: (int) ( $a['at'] ?? 0 ) <=> (int) ( $b['at'] ?? 0 );
			}
		);
		$oldest = $claim_entries[0];
		if ( (int) ( $oldest['attempts'] ?? 0 ) >= 30
			|| ( (int) ( $oldest['at'] ?? 0 ) > 0 && time() > (int) $oldest['at'] + 30 * DAY_IN_SECONDS ) ) {
			return array( 'action' => 'retire_claim', 'txid' => (string) $oldest['txid'], 'network' => (string) ( $oldest['network'] ?? '' ) );
		}
		return array( 'action' => 'verify_claim', 'txid' => (string) $oldest['txid'], 'network' => (string) ( $oldest['network'] ?? '' ) );
	}
	$follow_queue = usdtpay_follow_payments( $order );
	if ( array() !== $follow_queue ) {
		usort(
			$follow_queue,
			static function ( $a, $b ) {
				return (int) $a['at'] <=> (int) $b['at'];
			}
		);
		$follow_entry = $follow_queue[0];
		// Age runs from the first cron attempt on THIS entry, not
		// from enqueue (a long backoff must not retire unseen money).
		$follow_since = (int) ( $follow_entry['first_attempt_at'] ?? 0 );
		if ( 0 === $follow_since && (int) ( $follow_entry['attempts'] ?? 0 ) > 0 ) {
			$follow_since = (int) $follow_entry['at'];
		}
		if ( 0 === $follow_since ) {
			$follow_since = (int) $order->get_meta( '_usdtpay_follow_since' );
			// Legacy scalar since only binds the scalar follow txid.
			if ( (string) $order->get_meta( '_usdtpay_follow_txid' ) !== $follow_entry['txid'] ) {
				$follow_since = 0;
			}
		}
		$scalar_follow_txid = (string) $order->get_meta( '_usdtpay_follow_txid' );
		$follow_attempts = max(
			(int) ( $follow_entry['attempts'] ?? 0 ),
			( $scalar_follow_txid === $follow_entry['txid']
				|| ( '' === $scalar_follow_txid && 1 === count( $follow_queue ) ) )
				? (int) $order->get_meta( '_usdtpay_follow_attempts' ) : 0
		);
		if ( $follow_attempts >= 30
			|| ( $follow_since > 0 && $follow_attempts > 0 && time() > $follow_since + 30 * DAY_IN_SECONDS ) ) {
			return array( 'action' => 'retire_follow', 'txid' => $follow_entry['txid'], 'network' => (string) $follow_entry['network'] );
		}
		return array( 'action' => 'verify', 'txid' => $follow_entry['txid'] );
	}
	$sweep_entries = usdtpay_sweep_pending_entries( $order );
	if ( array() !== $sweep_entries ) {
		$sweep_entry = $sweep_entries[0];
		$sweep_network = isset( $sweep_entry['network'] ) && is_string( $sweep_entry['network'] )
			&& null !== USDTPay_Networks::get( $sweep_entry['network'] )
			? $sweep_entry['network'] : (string) $order->get_meta( '_usdtpay_network' );
		$remaining = usdtpay_sweep_remaining( $order, hash( 'sha256', (string) $sweep_entry['txid'] ), $sweep_network );
		if ( array() === $remaining ) {
			return array( 'action' => 'retire_sweep', 'txid' => (string) $sweep_entry['txid'] );
		}
		if ( (int) ( $sweep_entry['attempts'] ?? 0 ) >= 30
			|| ( (int) ( $sweep_entry['at'] ?? 0 ) > 0 && time() > (int) $sweep_entry['at'] + 30 * DAY_IN_SECONDS ) ) {
			return array( 'action' => 'retire_sweep', 'txid' => (string) $sweep_entry['txid'] );
		}
		return array( 'action' => 'verify', 'txid' => (string) $sweep_entry['txid'] );
	}
	$wrongnet_entries = usdtpay_wrongnet_unsettled_entries( $order );
	if ( array() !== $wrongnet_entries ) {
		$wrongnet_entry = $wrongnet_entries[0];
		if ( (int) ( $wrongnet_entry['attempts'] ?? 0 ) >= 30
			|| ( (int) ( $wrongnet_entry['at'] ?? 0 ) > 0 && time() > (int) $wrongnet_entry['at'] + 30 * DAY_IN_SECONDS ) ) {
			return array( 'action' => 'retire_wrongnet', 'txid' => (string) $wrongnet_entry['txid'], 'network' => (string) $wrongnet_entry['network'] );
		}
		return array( 'action' => 'verify', 'txid' => (string) $wrongnet_entry['txid'] );
	}
	// Pending second payment before any bogus last-submitted entry.
	$seconds = usdtpay_meta_list( $order, '_usdtpay_second_payments' );
	foreach ( $seconds as $entry ) {
		if ( is_array( $entry ) && isset( $entry['txid'], $entry['state'] ) && 'pending' === $entry['state'] ) {
			if ( (int) ( $entry['attempts'] ?? 0 ) >= 30
				|| ( (int) ( $entry['at'] ?? 0 ) > 0 && time() > (int) $entry['at'] + 30 * DAY_IN_SECONDS ) ) {
				return array( 'action' => 'retire_second', 'txid' => (string) $entry['txid'], 'network' => (string) ( $entry['network'] ?? '' ) );
			}
			return array( 'action' => 'verify', 'txid' => (string) $entry['txid'] );
		}
	}

	/* Age retire only after money queues are empty. */
	if ( $first_classified > 0 && time() > $first_classified + 30 * DAY_IN_SECONDS
		&& in_array( $order->get_status(), array( 'cancelled', 'failed' ), true )
		&& ! usdtpay_order_is_paid( $order ) ) {
		return array( 'action' => 'retire', 'txid' => $primary );
	}

	/* Paid: finish registering a second payment / follow pending. */
	if ( usdtpay_order_is_paid( $order ) ) {
		if ( '1' === (string) $order->get_meta( '_usdtpay_accept_no_payment' )
			&& '' !== $primary && $last === $primary && $next_check > 0 ) {
			return array( 'action' => 'verify', 'txid' => $primary );
		}
		if ( '' !== $last && $last !== $primary && $next_check > 0 ) {
			// Bogus last entry: bounded by history attempts/age, then
			// cleanup instead of re-verifying forever.
			$last_attempts = 0;
			$last_seen = 0;
			foreach ( usdtpay_meta_list( $order, '_usdtpay_txids_seen' ) as $history_entry ) {
				if ( is_array( $history_entry ) && ( $history_entry['txid'] ?? '' ) === $last ) {
					$last_attempts = max( $last_attempts, (int) ( $history_entry['attempts'] ?? 0 ) );
					$last_seen = max( $last_seen, (int) ( $history_entry['last_seen'] ?? 0 ) );
				}
			}
			if ( $last_attempts >= 30
				|| ( $last_seen > 0 && time() > $last_seen + 30 * DAY_IN_SECONDS && $last_attempts > 0 ) ) {
				return array( 'action' => 'cleanup', 'txid' => '' );
			}
			return array( 'action' => 'verify', 'txid' => $last );
		}
		$has_second = false;
		foreach ( $seconds as $entry ) {
			if ( is_array( $entry ) && isset( $entry['txid'], $entry['state'] ) ) {
				$has_second = true;
			}
		}
		if ( $has_second && $next_check > 0 ) {
			return array( 'action' => 'cleanup', 'txid' => '' );
		}
		return $none;
	}

	$history = usdtpay_meta_list( $order, '_usdtpay_txids_seen' );
	$classified_at = (int) $order->get_meta( '_usdtpay_classified_at' );
	$new_after_classification = '';
	foreach ( $history as $entry ) {
		if ( is_array( $entry ) && isset( $entry['txid'], $entry['result'] )
			&& in_array( $entry['result'], array( 'submitted', 'unavailable', 'second_payment_submitted', 'not_found' ), true )
			&& (int) ( $entry['attempts'] ?? 0 ) < 10
			&& '' !== (string) $entry['txid'] && 'test-token' !== (string) $entry['txid']
			&& ( 0 === $classified_at || (int) ( $entry['last_seen'] ?? 0 ) >= $classified_at ) ) {
			$new_after_classification = (string) $entry['txid'];
		}
	}
	if ( in_array( $meta_status, array( 'overpaid', 'wrong_network' ), true ) ) {
		return '' !== $new_after_classification && $next_check > 0
			? array( 'action' => 'verify', 'txid' => $new_after_classification ) : $none;
	}
	if ( 'needs_review' === $meta_status ) {
		$reason = (string) $order->get_meta( '_usdtpay_review_reason' );
		if ( 'address_changed' === $reason
			&& ! usdtpay_snapshot_mismatch( (string) $order->get_meta( '_usdtpay_network' ), (string) $order->get_meta( '_usdtpay_address' ) )
			&& '' !== $primary ) {
			return array( 'action' => 'verify', 'txid' => $primary );
		}
		if ( 'incoherent_snapshot' === $reason && '' !== $primary
			&& usdtpay_snapshot_coherent( $order, (string) $order->get_meta( '_usdtpay_network' ), (string) $order->get_meta( '_usdtpay_address' ), (string) $order->get_meta( '_usdtpay_expected_amount' ) ) ) {
			return array( 'action' => 'verify', 'txid' => $primary );
		}
		if ( '' !== $new_after_classification && $next_check > 0 ) {
			return array( 'action' => 'verify', 'txid' => $new_after_classification );
		}
		if ( in_array( $order->get_status(), array( 'cancelled', 'failed' ), true )
			&& $next_check > 0 && '' !== $primary
			&& ( 0 === $first_classified || time() < $first_classified + 30 * DAY_IN_SECONDS ) ) {
			return array( 'action' => 'verify', 'txid' => $primary );
		}
		return $none;
	}
	if ( 'underpaid' === $meta_status ) {
		if ( '' !== $new_after_classification && $next_check > 0 ) {
			return array( 'action' => 'verify', 'txid' => $new_after_classification );
		}
		$network = (string) $order->get_meta( '_usdtpay_network' );
		$config  = USDTPay_Networks::get( $network );
		if ( null !== $config ) {
			$expected = USDTPay_Validator::amount_to_base_units(
				(string) $order->get_meta( '_usdtpay_expected_amount' ),
				(int) $config['decimals']
			);
			if ( null !== $expected
				&& 0 === USDTPay_Validator::decimal_compare(
					usdtpay_partials_total_units18( $order ),
					usdtpay_amount_units18( (string) $order->get_meta( '_usdtpay_expected_amount' ) )
				)
				&& '' !== $primary ) {
				return array( 'action' => 'verify', 'txid' => $primary );
			}
		}
		return $none;
	}
	if ( in_array( $meta_status, array( 'failed', 'no_usdt', 'wrong_recipient', 'expired' ), true )
		&& 0 === $next_check && '' === $new_after_classification ) {
		return $none;
	}

	if ( in_array( $meta_status, array( 'confirming', 'wrong_network_pending' ), true )
		&& '' !== $primary && 'test-token' !== $primary ) {
		// Long-age + attempts cap: a genuine slow finality is not
		// retired on attempts alone.
		if ( (int) $order->get_meta( '_usdtpay_check_attempts' ) >= 30
			&& $first_classified > 0 && time() > $first_classified + 30 * DAY_IN_SECONDS ) {
			return array( 'action' => 'retire', 'txid' => $primary );
		}
		return array( 'action' => 'verify', 'txid' => $primary );
	}
	$unresolved = array();
	foreach ( $history as $entry ) {
		if ( is_array( $entry ) && isset( $entry['txid'], $entry['result'] )
			&& in_array( $entry['result'], array( 'submitted', 'unavailable', 'not_found', 'second_payment_submitted' ), true )
			&& (int) ( $entry['attempts'] ?? 0 ) < 30
			&& '' !== (string) $entry['txid'] && 'test-token' !== (string) $entry['txid'] ) {
			$unresolved[] = $entry;
		}
	}
	if ( array() !== $unresolved ) {
		usort(
			$unresolved,
			static function ( $a, $b ) {
				$by_attempts = (int) ( $a['attempts'] ?? 0 ) <=> (int) ( $b['attempts'] ?? 0 );
				return 0 !== $by_attempts ? $by_attempts
					: (int) ( $a['last_seen'] ?? 0 ) <=> (int) ( $b['last_seen'] ?? 0 );
			}
		);
		return array( 'action' => 'verify', 'txid' => (string) $unresolved[0]['txid'] );
	}
	if ( '' !== $primary && 'test-token' !== $primary ) {
		if ( (int) $order->get_meta( '_usdtpay_check_attempts' ) >= 30
			&& in_array( $order->get_status(), array( 'cancelled', 'failed' ), true ) ) {
			return array( 'action' => 'retire', 'txid' => $primary );
		}
		if ( (int) $order->get_meta( '_usdtpay_check_attempts' ) >= 60
			&& in_array( $meta_status, array( 'awaiting_payment', '' ), true ) ) {
			return array( 'action' => 'retire', 'txid' => $primary );
		}
		return array( 'action' => 'verify', 'txid' => $primary );
	}
	if ( '' !== $last && 'test-token' !== $last ) {
		return array( 'action' => 'verify', 'txid' => $last );
	}
	return $none;
}

/**
 * Paginate wc_get_orders until $want post-filtered candidates are
 * collected, results run out, or the time budget ends. This is the
 * head-of-line fix: unprocessable oldest orders cannot starve the
 * actionable ones behind them, with or without HPOS meta_query.
 *
 * @param array    $query_args Base wc_get_orders args.
 * @param int      $want       Candidates wanted.
 * @param float    $deadline   Microtime deadline for collecting.
 * @param callable $filter     Order => bool.
 * @return array<int,WC_Order>
 */
/**
 * Consume one cron verification for queue bookkeeping: every queue
 * entry either resolved during verify, or its attempts increase with
 * backoff here, or a definitive result clears it. Nothing spins due
 * unchanged (R5-03-03/04, R5-05-1/2). Runs under the order lock.
 *
 * @param int   $order_id Order id.
 * @param array $action   Candidate action.
 * @param array $result   Verify result.
 * @param int   $claim_attempts_before Claim attempts before verify.
 */
function usdtpay_cron_consume_result( $order_id, $action, $result, $claim_attempts_before = -1 ) {
	$lock_name = 'usdtpay_o_' . (int) $order_id;
	if ( ! usdtpay_acquire_lock( $lock_name, 0 ) ) {
		return;
	}
	try {
		$order = usdtpay_fresh_order( (int) $order_id );
		if ( ! $order ) {
			return;
		}
		$txid = (string) ( $action['txid'] ?? '' );
		$status = is_array( $result ) ? (string) ( $result['status'] ?? '' ) : '';
		$changed = false;
		if ( 'verify_claim' === ( $action['action'] ?? '' ) ) {
			foreach ( usdtpay_claim_retry_entries( $order ) as $entry ) {
				if ( $entry['txid'] !== $txid
					|| ( '' !== (string) ( $action['network'] ?? '' ) && $entry['network'] !== $action['network'] ) ) {
					continue;
				}
				if ( $claim_attempts_before >= 0 && (int) ( $entry['attempts'] ?? 0 ) > $claim_attempts_before ) {
					break; // A fresh claim error already counted it.
				}
				$owner = usdtpay_claim_owner( $entry['network'], $entry['txid'] );
				$definitive = 0 !== $owner
					|| in_array( $status, array( 'ok', 'already_paid', 'replay', 'wrong_amount', 'failed', 'no_usdt', 'wrong_recipient', 'invalid' ), true )
					|| ( 'invalid_format' === $status && array() === usdtpay_sweep_pending_entries( $order ) );
				if ( $definitive ) {
					usdtpay_clear_claim_retry( $order, $entry['network'], $entry['txid'] );
					usdtpay_add_note_once( $order, 'claim_retry_resolved:' . $entry['txid'],
						__( 'Automatic claim retry ended: the payment was claimed or definitively classified. The record is retained for manual reconciliation.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
				} else {
					// reserved_by_other / pending uncorroborated /
					// needs_review / unavailable / not_found: count
					// the attempt, back off, never clear.
					usdtpay_queue_claim_retry( $order, $entry['network'], $entry['txid'] );
					$backoff = time() + min( 6 * HOUR_IN_SECONDS, 15 * MINUTE_IN_SECONDS * ( 2 ** min( (int) ( $entry['attempts'] ?? 0 ), 4 ) ) );
					if ( (int) $order->get_meta( '_usdtpay_next_check_at' ) < $backoff ) {
						$order->update_meta_data( '_usdtpay_next_check_at', $backoff );
					}
				}
				$changed = true;
				break;
			}
		}
		// Wrong-network unsettled still present: count + backoff.
		foreach ( usdtpay_wrongnet_unsettled_entries( $order ) as $i => $entry ) {
			if ( strtolower( (string) $entry['txid'] ) === strtolower( $txid ) ) {
				$entries = usdtpay_wrongnet_unsettled_entries( $order );
				$entries[ $i ]['attempts'] = (int) ( $entry['attempts'] ?? 0 ) + 1;
				if ( empty( $entries[ $i ]['at'] ) ) {
					$entries[ $i ]['at'] = time();
				}
				usdtpay_set_meta_list( $order, '_usdtpay_wrongnet_unsettled', $entries, 8 );
				if ( (int) $order->get_meta( '_usdtpay_next_check_at' ) <= time() ) {
					$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
				}
				$changed = true;
			}
		}
		// Pending second still pending: count + backoff.
		$seconds = usdtpay_meta_list( $order, '_usdtpay_second_payments' );
		foreach ( $seconds as $i => $entry ) {
			if ( is_array( $entry ) && 'pending' === ( $entry['state'] ?? '' )
				&& strtolower( (string) ( $entry['txid'] ?? '' ) ) === strtolower( $txid ) ) {
				$seconds[ $i ]['attempts'] = (int) ( $entry['attempts'] ?? 0 ) + 1;
				if ( empty( $seconds[ $i ]['at'] ) ) {
					$seconds[ $i ]['at'] = time();
				}
				usdtpay_set_second_payments( $order, $seconds );
				if ( (int) $order->get_meta( '_usdtpay_next_check_at' ) <= time() ) {
					$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
				}
				$changed = true;
			}
		}
		// Sweep entry still present with no stamp: stamp age once.
		foreach ( usdtpay_sweep_pending_entries( $order ) as $entry ) {
			if ( strtolower( (string) $entry['txid'] ) === strtolower( $txid )
				&& empty( $entry['at'] ) ) {
				usdtpay_mark_sweep_pending( $order, $entry['txid'], true );
				$changed = true;
			}
		}
		if ( $changed ) {
			$order->save();
		}
	} finally {
		usdtpay_release_lock( $lock_name );
	}
}

function usdtpay_cron_collect( $query_args, $want, $deadline, $filter, &$seen = null ) {
	$collected = array();
	if ( ! is_array( $seen ) ) {
		$seen = array();
	}
	for ( $page = 1; $page <= 30 && count( $collected ) < $want && microtime( true ) < $deadline; $page++ ) {
		$ids = wc_get_orders(
			array_merge(
				$query_args,
				array(
					'limit'   => 100,
					'page'    => $page,
					'orderby' => 'ID',
					// Rotate scan direction between runs (cursor): a
					// settled archive at one end cannot permanently
					// hide actionable orders at the other.
					'order'   => 0 === ( (int) get_option( 'usdtpay_cron_collect_cursor', 0 ) % 2 ) ? 'ASC' : 'DESC',
					'return'  => 'ids',
				)
			)
		);
		if ( ! is_array( $ids ) || array() === $ids ) {
			break;
		}
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			try {
				$order = wc_get_order( $id );
				$keep = $order && call_user_func( $filter, $order );
			} catch ( Throwable $e ) {
				usdtpay_log_throwable( 'cron collect', $e, $id );
				$keep = false;
			}
			if ( $keep ) {
				$collected[] = $order;
				if ( count( $collected ) >= $want ) {
					break;
				}
			}
			if ( microtime( true ) >= $deadline ) {
				break;
			}
		}
		if ( count( $ids ) < 100 ) {
			break;
		}
	}
	return $collected;
}

/**
 * Cron run: expiry/classified-expiry first (no RPC), then completion
 * rescue and re-verification, paginating past unprocessable head-of-line
 * orders, with backoff via _usdtpay_next_check_at.
 */
/**
 * Log a cron throwable without sensitive payloads.
 *
 * @param string    $where    Context.
 * @param Throwable $e        Exception.
 * @param int       $order_id Order id.
 */
function usdtpay_log_throwable( $where, $e, $order_id = 0 ) {
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- bounded operational log.
	error_log( sprintf( 'usdtpay %s order %d: %s: %s', $where, $order_id, get_class( $e ), substr( $e->getMessage(), 0, 200 ) ) );
}

function usdtpay_cron_run() {
	if ( ! function_exists( 'wc_get_orders' ) ) {
		return; // No WooCommerce: do not reschedule or expire anything.
	}
	usdtpay_ensure_cron();
	usdtpay_maybe_expire_test_mode();
	if ( ! usdtpay_acquire_lock( 'usdtpay_cron', 0 ) ) {
		return; // Another run in progress.
	}
	try {
		update_option( 'usdtpay_cron_last_run', time(), false );
		update_option( 'usdtpay_cron_collect_cursor', (int) get_option( 'usdtpay_cron_collect_cursor', 0 ) + 1, false );
		$started = microtime( true );
		// Phase budgets below are scaled to the PHP time limit when it
		// is finite and tighter than the usual ~55 s envelope, so a
		// 30 s host finishes phases instead of dying mid-verification
		// at the same point every run. Scale 1 = unchanged behaviour.
		$cron_budget = 55.0;
		$max_exec    = (int) ini_get( 'max_execution_time' );
		if ( $max_exec > 0 ) {
			$cron_budget = max( 5.0, min( 55.0, $max_exec - 5.0 ) );
		}
		$cron_scale = $cron_budget / 55.0;

		/* 1) Expiry first: cheap, no RPC. Bounded AND queries only
		 * (an OR meta_query cross-products meta rows): window passed,
		 * or classified with an old enough window/classification that
		 * its grace deadline may have passed. */
		$expiry_seen = array();
		$expiry_candidates = array();
		foreach ( array(
			array( array( 'key' => '_usdtpay_expires_at', 'value' => array( 1, time() ), 'compare' => 'BETWEEN', 'type' => 'NUMERIC' ) ),
			array(
				array( 'key' => '_usdtpay_status', 'value' => array( 'confirming', 'underpaid', 'overpaid', 'wrong_network', 'wrong_network_pending', 'needs_review' ), 'compare' => 'IN' ),
				array( 'key' => '_usdtpay_expires_at', 'value' => array( 1, time() - 7 * DAY_IN_SECONDS ), 'compare' => 'BETWEEN', 'type' => 'NUMERIC' ),
			),
			array(
				array( 'key' => '_usdtpay_status', 'value' => array( 'confirming', 'underpaid', 'overpaid', 'wrong_network', 'wrong_network_pending', 'needs_review' ), 'compare' => 'IN' ),
				array( 'key' => '_usdtpay_classified_at', 'value' => array( 1, time() - 7 * DAY_IN_SECONDS ), 'compare' => 'BETWEEN', 'type' => 'NUMERIC' ),
			),
			// Classified without expires/classified stamps: the
			// snapshot creation stamps are deadline bases too.
			array(
				array( 'key' => '_usdtpay_status', 'value' => array( 'confirming', 'underpaid', 'overpaid', 'wrong_network', 'wrong_network_pending', 'needs_review' ), 'compare' => 'IN' ),
				array( 'key' => '_usdtpay_snapshot_created_at', 'value' => array( 1, time() - 7 * DAY_IN_SECONDS ), 'compare' => 'BETWEEN', 'type' => 'NUMERIC' ),
			),
			array(
				array( 'key' => '_usdtpay_status', 'value' => array( 'confirming', 'underpaid', 'overpaid', 'wrong_network', 'wrong_network_pending', 'needs_review' ), 'compare' => 'IN' ),
				array( 'key' => '_usdtpay_created_at', 'value' => array( 1, time() - 7 * DAY_IN_SECONDS ), 'compare' => 'BETWEEN', 'type' => 'NUMERIC' ),
			),
			array(
				array( 'key' => '_usdtpay_status', 'value' => array( 'confirming', 'underpaid', 'overpaid', 'wrong_network', 'wrong_network_pending', 'needs_review' ), 'compare' => 'IN' ),
				array( 'key' => '_usdtpay_snapshot_at', 'value' => array( 1, time() - 7 * DAY_IN_SECONDS ), 'compare' => 'BETWEEN', 'type' => 'NUMERIC' ),
			),
		) as $expiry_meta ) {
			foreach ( usdtpay_cron_collect(
				array(
					'status' => array( 'pending', 'on-hold' ),
					'payment_method' => 'usdtpay',
					'meta_query' => array_merge( array( 'relation' => 'AND' ), $expiry_meta ), // phpcs:ignore WordPress.DB.SlowDBQuery -- bounded AND, post-filtered.
				),
				100,
				$started + 10 * $cron_scale,
				'usdtpay_expire_decision',
				$expiry_seen
			) as $expiry_candidate ) {
				$expiry_candidates[] = $expiry_candidate;
			}
			if ( microtime( true ) > $started + 10 * $cron_scale ) {
				break;
			}
		}
		// Classified with NO deadline base at all (legacy/clone):
		// stamp the classification time once, bounded, so the
		// grace deadline exists and stock is not held forever.
		// Never expires in the same pass that stamps it.
		if ( microtime( true ) <= $started + 10 * $cron_scale ) {
			usdtpay_cron_collect(
				array(
					'status' => array( 'pending', 'on-hold' ),
					'payment_method' => 'usdtpay',
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery -- bounded AND, post-filtered.
						'relation' => 'AND',
						array( 'key' => '_usdtpay_status', 'value' => array( 'confirming', 'underpaid', 'overpaid', 'wrong_network', 'wrong_network_pending', 'needs_review' ), 'compare' => 'IN' ),
						array( 'key' => '_usdtpay_classified_at', 'compare' => 'NOT EXISTS' ),
					),
				),
				25,
				$started + 10 * $cron_scale,
				static function ( $order ) {
					if ( 0 !== usdtpay_classified_deadline( $order ) ) {
						return false; // A base exists; expiry queries own it.
					}
					$order->update_meta_data( '_usdtpay_classified_at', time() );
					if ( (int) $order->get_meta( '_usdtpay_first_classified_at' ) <= 0 ) {
						$order->update_meta_data( '_usdtpay_first_classified_at', time() );
					}
					$order->save();
					return false;
				},
				$expiry_seen
			);
		}
		usort(
			$expiry_candidates,
			static function ( $a, $b ) {
				return (int) $a->get_meta( '_usdtpay_expires_at' ) <=> (int) $b->get_meta( '_usdtpay_expires_at' );
			}
		);
		$cancelled = 0;
		foreach ( $expiry_candidates as $candidate ) {
			if ( $cancelled >= 100 || microtime( true ) - $started > 15 * $cron_scale || ! usdtpay_lock_still_held( 'usdtpay_cron' ) ) {
				break;
			}
			try {
				if ( usdtpay_expire_order( (int) $candidate->get_id() ) ) {
					$cancelled++;
				}
			} catch ( Throwable $e ) {
				// One poison candidate never stops expiry/verify/housekeeping.
				usdtpay_log_throwable( 'cron expiry', $e, (int) $candidate->get_id() );
			}
		}

		/* 2) Rescue + re-verification, paginating to actionable orders.
		 * Collected as one bounded AND query per marker, never as an OR
		 * meta_query: WP/Woo generate one unconstrained meta JOIN per OR
		 * clause, so the candidate query cross-products every meta row
		 * of an order once per clause (measured >55s on 18 orders /
		 * 437 meta rows in MariaDB, i.e. cron never reached the orders
		 * it was supposed to follow). AND clauses carry their meta_key
		 * condition and stay indexable. */
		$candidates = array();
		$known      = array();
		$collect_seen = array();
		$actionable = static function ( $order ) {
			return 'none' !== usdtpay_cron_candidate_action( $order )['action'];
		};
		$collect_into = static function ( $query_args, $want, $deadline ) use ( &$candidates, &$known, &$collect_seen, $actionable ) {
			if ( count( $candidates ) >= 75 ) {
				return; // Busy refill pool is full.
			}
			foreach ( usdtpay_cron_collect( $query_args, $want, $deadline, $actionable, $collect_seen ) as $candidate ) {
				$id = (int) $candidate->get_id();
				if ( ! isset( $known[ $id ] ) ) {
					$known[ $id ] = true;
					$candidates[] = $candidate;
				}
			}
		};
		$all_statuses = array( 'pending', 'on-hold', 'cancelled', 'failed', 'refunded', 'processing', 'completed' );
		// Actionable-value filters in SQL (never EXISTS on a settled
		// archive), per-marker budget + deadline, rotating order, and
		// a reserved slice of the pool for due/follow/sweep/second so
		// claim/completion/final cannot fill all 75 (R5-05-3).
		$money_queries = array(
			array( 'key' => '_usdtpay_claim_retry', 'value' => array( '', '[]' ), 'compare' => 'NOT IN' ),
			array( 'key' => '_usdtpay_completion_pending', 'value' => '1' ),
			array( 'key' => '_usdtpay_final_status_pending', 'value' => '', 'compare' => '!=' ),
			array( 'key' => '_usdtpay_refund_status_pending', 'value' => '', 'compare' => '!=' ),
			array( 'key' => '_usdtpay_follow_txid', 'value' => '', 'compare' => '!=' ),
			array( 'key' => '_usdtpay_follow_payments', 'value' => array( '', '[]' ), 'compare' => 'NOT IN' ),
			array( 'key' => '_usdtpay_sweep_pending', 'value' => array( '', '[]' ), 'compare' => 'NOT IN' ),
			array( 'key' => '_usdtpay_second_pending', 'value' => '1' ),
			array( 'key' => '_usdtpay_wrongnet_unsettled', 'value' => array( '', '[]' ), 'compare' => 'NOT IN' ),
		);
		$rotation = (int) get_option( 'usdtpay_cron_collect_cursor', 0 ) % count( $money_queries );
		$money_queries = array_merge( array_slice( $money_queries, $rotation ), array_slice( $money_queries, 0, $rotation ) );
		foreach ( $money_queries as $money_query ) {
			if ( count( $candidates ) >= 40 ) {
				break; // Reserved slice stays for due work below.
			}
			$collect_into(
				array(
					'status' => $all_statuses,
					'payment_method' => 'usdtpay',
					'meta_query' => array( $money_query ), // phpcs:ignore WordPress.DB.SlowDBQuery -- bounded actionable marker only.
				),
				10,
				min( $started + 30 * $cron_scale, microtime( true ) + 4 )
			);
		}
		// Legacy second payments without the scalar marker: due query.
		$collect_into(
			array(
				'status' => $all_statuses,
				'payment_method' => 'usdtpay',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery -- bounded AND, post-filtered.
					'relation' => 'AND',
					array( 'key' => '_usdtpay_next_check_at', 'value' => array( 1, time() ), 'compare' => 'BETWEEN', 'type' => 'NUMERIC' ),
					array( 'key' => '_usdtpay_second_payments', 'value' => array( '', '[]' ), 'compare' => 'NOT IN' ),
				),
			),
			10,
			min( $started + 32 * $cron_scale, microtime( true ) + 4 )
		);
		foreach ( array(
			array( 'key' => '_usdtpay_txid', 'compare' => 'EXISTS' ),
			array( 'key' => '_usdtpay_status', 'value' => array( 'confirming', 'wrong_network_pending', 'underpaid', 'needs_review', 'awaiting_payment' ), 'compare' => 'IN' ),
		) as $marker ) {
			$collect_into(
				array(
					'status' => $all_statuses,
					'payment_method' => 'usdtpay',
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery -- bounded AND, post-filtered.
						'relation' => 'AND',
						array( 'key' => '_usdtpay_next_check_at', 'value' => array( 1, time() ), 'compare' => 'BETWEEN', 'type' => 'NUMERIC' ),
						$marker,
					),
				),
				25,
				min( $started + 36 * $cron_scale, microtime( true ) + 5 )
			);
		}
		$collect_into(
			array(
				'status' => array( 'processing', 'completed', 'on-hold' ),
				'payment_method' => 'usdtpay',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery -- bounded markers only.
					'relation' => 'AND',
					array( 'key' => '_usdtpay_accept_no_payment', 'value' => '1' ),
					array( 'key' => '_usdtpay_next_check_at', 'value' => array( 1, time() ), 'compare' => 'BETWEEN', 'type' => 'NUMERIC' ),
				),
			),
			10,
			min( $started + 38 * $cron_scale, microtime( true ) + 4 )
		);
		usort(
			$candidates,
			static function ( $a, $b ) {
				$priority = static function ( $order ) {
					if ( array() !== usdtpay_claim_retry_entries( $order )
						|| '1' === (string) $order->get_meta( '_usdtpay_completion_pending' ) ) {
						return 0;
					}
					if ( array() !== usdtpay_follow_payments( $order )
						|| array() !== usdtpay_sweep_pending_entries( $order ) ) {
						return 1;
					}
					return 2;
				};
				$pa = $priority( $a );
				$pb = $priority( $b );
				if ( $pa !== $pb ) {
					return $pa <=> $pb;
				}
				$na = (int) $a->get_meta( '_usdtpay_next_check_at' );
				$nb = (int) $b->get_meta( '_usdtpay_next_check_at' );
				$na = $na > 0 ? $na : PHP_INT_MAX;
				$nb = $nb > 0 ? $nb : PHP_INT_MAX;
				if ( $na !== $nb ) {
					return $na <=> $nb;
				}
				return (int) $a->get_meta( '_usdtpay_last_check' ) <=> (int) $b->get_meta( '_usdtpay_last_check' );
			}
		);
		$verified = 0;
		$progress = 0;
		$processed_nonbusy = 0;
		foreach ( $candidates as $candidate ) {
			if ( $verified >= 25 || microtime( true ) - $started > 45 * $cron_scale
				|| ! usdtpay_lock_still_held( 'usdtpay_cron' ) ) {
				break; // Rest next run; pagination prevents starvation.
			}
			try {
				$action = usdtpay_cron_candidate_action( $candidate );
				if ( 'refund_status' === $action['action'] ) {
					$lock_name = 'usdtpay_o_' . (int) $candidate->get_id();
					if ( ! usdtpay_acquire_lock( $lock_name, 0 ) ) {
						continue;
					}
					try {
						$fresh = usdtpay_fresh_order( (int) $candidate->get_id(), $candidate );
						if ( $fresh ) {
							usdtpay_retry_refund_status( $fresh );
						}
					} finally {
						usdtpay_release_lock( $lock_name );
					}
				} elseif ( 'rescue' === $action['action'] ) {
					$lock_name = 'usdtpay_o_' . (int) $candidate->get_id();
					if ( ! usdtpay_acquire_lock( $lock_name, 0 ) ) {
						continue; // Busy does not consume the budget.
					}
					try {
						$fresh = usdtpay_fresh_order( (int) $candidate->get_id(), $candidate );
						usdtpay_rescue_completion( $fresh );
					} finally {
						usdtpay_release_lock( $lock_name );
					}
				} elseif ( in_array( $action['action'], array( 'retire', 'retire_follow', 'retire_claim', 'retire_sweep', 'retire_second', 'retire_wrongnet', 'cleanup' ), true ) ) {
					$lock_name = 'usdtpay_o_' . (int) $candidate->get_id();
					if ( ! usdtpay_acquire_lock( $lock_name, 0 ) ) {
						continue;
					}
					try {
						$fresh = usdtpay_fresh_order( (int) $candidate->get_id(), $candidate );
						if ( $fresh ) {
							if ( 'retire_follow' === $action['action'] ) {
								usdtpay_retire_follow_txid( $fresh, $action['network'] ?? null, $action['txid'] );
							} elseif ( 'retire_sweep' === $action['action'] ) {
								usdtpay_clear_sweep_pending( $fresh, $action['txid'] );
								usdtpay_add_note_once( $fresh, 'sweep_retired:' . $action['txid'], __( 'Automatic wrong-network sweep ended (age/attempt cap or already swept). The payment record is retained for manual reconciliation.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
							} elseif ( 'retire_second' === $action['action'] ) {
								$seconds = usdtpay_meta_list( $fresh, '_usdtpay_second_payments' );
								foreach ( $seconds as $i => $entry ) {
									if ( is_array( $entry ) && 'pending' === ( $entry['state'] ?? '' ) && ( $entry['txid'] ?? '' ) === $action['txid'] ) {
										$seconds[ $i ]['state'] = 'retired';
									}
								}
								usdtpay_set_second_payments( $fresh, $seconds );
								usdtpay_add_note_once( $fresh, 'second_retired:' . $action['txid'], __( 'Automatic follow-up of a pending second payment ended (age/attempt cap). Its record is retained for manual reconciliation; check whether it needs refunding.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
							} elseif ( 'retire_wrongnet' === $action['action'] ) {
								usdtpay_clear_wrongnet_unsettled( $fresh, $action['network'] ?? '', $action['txid'] );
								usdtpay_add_note_once( $fresh, 'wrongnet_retired:' . $action['txid'], __( 'Automatic follow-up of an unsettled wrong-network payment ended (age/attempt cap). Its record is retained for manual reconciliation.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
							} elseif ( 'retire_claim' === $action['action'] ) {
								foreach ( usdtpay_claim_retry_entries( $fresh ) as $entry ) {
									if ( $entry['txid'] === $action['txid'] ) {
										usdtpay_clear_claim_retry( $fresh, $entry['network'], $entry['txid'] );
									}
								}
								usdtpay_add_note_once( $fresh, 'claim_retry_retired:' . $action['txid'], __( 'Automatic claim retry ended (age/attempt cap). The payment record is retained for manual reconciliation; it was not claimed automatically.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
							} elseif ( 'retire' === $action['action'] ) {
								usdtpay_add_note_once(
									$fresh,
									'cron_retired',
									__( 'Automatic USDT follow-up for this classified order ended after 30 days. The payment record is retained for manual reconciliation.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
								);
							}
							// cleanup: settled second/follow, schedule only.
							if ( array() === usdtpay_claim_retry_entries( $fresh )
								&& '' === (string) $fresh->get_meta( '_usdtpay_refund_status_pending' )
								&& array() === usdtpay_follow_payments( $fresh )
								&& array() === usdtpay_sweep_pending_entries( $fresh )
								&& ! usdtpay_has_pending_second( $fresh )
								&& array() === usdtpay_wrongnet_unsettled_entries( $fresh ) ) {
								$fresh->update_meta_data( '_usdtpay_next_check_at', 0 );
							} elseif ( (int) $fresh->get_meta( '_usdtpay_next_check_at' ) <= time() ) {
								$fresh->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
							}
							$fresh->save();
						}
					} finally {
						usdtpay_release_lock( $lock_name );
					}
				} elseif ( in_array( $action['action'], array( 'verify', 'verify_claim' ), true ) && '' !== $action['txid'] ) {
					$claim_attempts_before = -1;
					if ( 'verify_claim' === $action['action'] ) {
						foreach ( usdtpay_claim_retry_entries( $candidate ) as $entry ) {
							if ( $entry['txid'] === $action['txid'] ) {
								$claim_attempts_before = (int) ( $entry['attempts'] ?? 0 );
							}
						}
					}
					$result = usdtpay_verify_order_payment(
						$candidate,
						$action['txid'],
						array( 'source' => 'cron', 'lock_timeout' => 0, 'cron' => true, 'deadline' => $started + 50 * $cron_scale )
					);
					if ( is_array( $result ) && 'busy' === ( $result['status'] ?? '' ) ) {
						continue; // Busy does not consume the budget.
					}
					usdtpay_cron_consume_result( (int) $candidate->get_id(), $action, $result, $claim_attempts_before );
				} else {
					continue;
				}
				$verified++;
				$processed_nonbusy++;
				$progress++;
			} catch ( Throwable $e ) {
				usdtpay_log_throwable( 'cron verify', $e, (int) $candidate->get_id() );
				try {
					$poison = usdtpay_fresh_order( (int) $candidate->get_id() );
					if ( $poison ) {
						$poison->update_meta_data( '_usdtpay_next_check_at', time() + HOUR_IN_SECONDS );
						$poison->save();
					}
				} catch ( Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- best effort backoff.
				}
				$verified++;
			}
		}

		/* 3) Housekeeping in bounded batches. Reservations are purged
		 * only 30 days after their (extended) expiry: terminal+grace. */
		global $wpdb;
		$housekeeping_deadline = min( $started + $cron_budget, microtime( true ) + 8 );
		if ( usdtpay_lock_still_held( 'usdtpay_cron' ) && microtime( true ) < $housekeeping_deadline ) {
			usdtpay_maybe_reverify_schema();
			// Periodic reservation rescan for imported/cloned orders.
			if ( ! get_option( 'usdtpay_reservation_backfill_pending', 0 )
				&& time() > (int) get_option( 'usdtpay_reservation_backfill_last_scan', 0 ) + 7 * DAY_IN_SECONDS
				&& (int) get_option( 'usdtpay_reservation_backfill_last_scan', 0 ) > 0 ) {
				update_option( 'usdtpay_reservation_backfill_pending', 1, false );
			}
			if ( get_option( 'usdtpay_solana_backfill_pending', 0 ) ) {
				usdtpay_backfill_truncated_solana_claims( min( $housekeeping_deadline, microtime( true ) + 4 ) );
			}
			if ( get_option( 'usdtpay_reservation_backfill_pending', 0 ) && microtime( true ) < $housekeeping_deadline ) {
				usdtpay_backfill_reservations( min( $housekeeping_deadline, microtime( true ) + 4 ) );
			}
			// Purge stale rate-limit fallback options (esc_like).
			if ( isset( $wpdb->options ) && method_exists( $wpdb, 'esc_like' ) ) {
				$like = $wpdb->esc_like( 'usdtpay_rate_fb_' ) . '%';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own option cleanup.
				$current_window = ( (int) floor( time() / HOUR_IN_SECONDS ) * HOUR_IN_SECONDS ) . '|%';
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value NOT LIKE %s LIMIT 500", $like, $current_window ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- options table from $wpdb.
			}
		}
		$rate_table = usdtpay_rate_table_name();
		for ( $batch = 0; $batch < 10 && microtime( true ) < $housekeeping_deadline; $batch++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table cleanup.
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$rate_table} WHERE window_start < %d LIMIT 500", time() - 2 * HOUR_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
			if ( false === $deleted || (int) $deleted < 500 ) {
				break;
			}
		}
		$reserve_table = usdtpay_reservation_table_name();
		for ( $batch = 0; $batch < 10 && microtime( true ) < $housekeeping_deadline; $batch++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table cleanup.
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$reserve_table} WHERE expires_at < %d LIMIT 500", time() - 30 * DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
			if ( false === $deleted || (int) $deleted < 500 ) {
				break;
			}
		}
		// Progress record: completed run, processed count, and a
		// zero-progress streak while candidates were due (admin notice).
		if ( usdtpay_lock_still_held( 'usdtpay_cron' ) ) {
			update_option( 'usdtpay_cron_last_completed', time(), false );
			update_option( 'usdtpay_cron_last_processed', $verified + $cancelled, false );
			if ( array() !== $candidates && $processed_nonbusy > 0 && 0 === $progress && 0 === $cancelled ) {
				update_option( 'usdtpay_cron_zero_runs', (int) get_option( 'usdtpay_cron_zero_runs', 0 ) + 1, false );
			} elseif ( $progress > 0 || $cancelled > 0 || array() === $candidates ) {
				delete_option( 'usdtpay_cron_zero_runs' );
			}
		}
	} finally {
		usdtpay_release_lock( 'usdtpay_cron' );
	}
}
add_action( 'usdtpay_cron', 'usdtpay_cron_run' );

/**
 * Cancel one expired unpaid order under its lock, on a fresh copy.
 * Classified orders (money may have arrived) expire after their grace
 * deadline to review/cancellation so stock is released, with claims and
 * partials retained for reconciliation. Paid orders are never touched.
 *
 * @param int $order_id Order id.
 * @return bool True when cancelled.
 */
function usdtpay_expire_order( $order_id ) {
	$lock_name = 'usdtpay_o_' . (int) $order_id;
	if ( ! usdtpay_acquire_lock( $lock_name, 0 ) ) {
		return false;
	}
	try {
		$order = usdtpay_fresh_order( (int) $order_id );
		if ( ! $order || ! usdtpay_expire_decision( $order ) ) {
			return false;
		}
		$meta_status = (string) $order->get_meta( '_usdtpay_status' );
		$deadline    = usdtpay_classified_deadline( $order );
		if ( $deadline > 0 && time() > $deadline ) {
			// Classified expiry: release stock, keep the money record.
			if ( in_array( $meta_status, array( 'confirming', 'wrong_network_pending', 'underpaid' ), true ) ) {
				usdtpay_flag_needs_review(
					$order,
					'classified_expired',
					(string) $order->get_meta( '_usdtpay_txid' ),
					sprintf(
						/* translators: %s: previous classification */
						__( 'USDT order classified as %s passed its reconciliation grace period and was cancelled to release stock. Any payment claim/partials are retained; reconcile manually before accepting or refunding. Do not ask the customer to pay again until reviewed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						$meta_status
					)
				);
				// Keep following a possibly-confirming payment briefly.
				$order->update_meta_data( '_usdtpay_next_check_at', time() + 15 * MINUTE_IN_SECONDS );
			} else {
				$order->update_meta_data( '_usdtpay_next_check_at', 0 );
				if ( usdtpay_add_note_once(
					$order,
					'classified_expired:' . $meta_status,
					sprintf(
						/* translators: %s: classification */
						__( 'USDT order classified as %s passed its reconciliation grace period and was cancelled to release stock. The payment record is retained for manual reconciliation.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						$meta_status
					)
				) ) {
					wp_mail(
						get_option( 'admin_email' ),
						sprintf(
							/* translators: 1: site name, 2: order id */
							__( '[%1$s] USDT classified order cancelled after grace period (order #%2$d)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
							get_bloginfo( 'name' ),
							$order->get_id()
						),
						__( 'A classified USDT order was cancelled to release stock after its reconciliation grace period. Its payment record is retained in WooCommerce > USDT Payments.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
					);
				}
			}
			$order->save();
			$order->update_status( 'cancelled', __( 'USDT reconciliation grace period expired; cancelled to release stock. Payment record retained for manual reconciliation.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
			usdtpay_extend_reservation_for_order( $order ); // Terminal+grace only.
			return true;
		}
		$has_money = '0' !== usdtpay_partials_total_units18( $order )
			|| '' !== (string) $order->get_meta( '_usdtpay_detected_txid' );
		$unresolved_history = array();
		foreach ( usdtpay_meta_list( $order, '_usdtpay_txids_seen' ) as $history_entry ) {
			if ( is_array( $history_entry ) && isset( $history_entry['result'] )
				&& in_array( $history_entry['result'], array( 'submitted', 'unavailable', 'not_found', 'second_payment_submitted' ), true ) ) {
				$unresolved_history[] = $history_entry;
			}
		}
		if ( array() !== $unresolved_history && ! $has_money ) {
			// Cancelled after the bounded follow budget: evidence
			// retained and flagged, never silently abandoned.
			usdtpay_flag_needs_review(
				$order,
				'unresolved_txid_expired',
				(string) ( $unresolved_history[0]['txid'] ?? '' ),
				__( 'This USDT order expired with an unresolved submitted TXID after its follow-up budget. The payment record is retained; reconcile manually before accepting or refunding.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
			);
			$has_money = true;
		}
		if ( $has_money ) {
			usdtpay_flag_needs_review(
				$order,
				'amount_mismatch',
				(string) $order->get_meta( '_usdtpay_txid' ),
				__( 'This USDT order expired with recorded payment evidence and was cancelled to release stock. The payment record is retained; reconcile manually before accepting or refunding.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
			);
		} elseif ( ! in_array( $meta_status, array( 'failed', 'no_usdt', 'wrong_recipient' ), true ) ) {
			usdtpay_set_meta_status( $order, 'expired' );
		}
		$order->update_meta_data( '_usdtpay_next_check_at', 0 );
		$order->save();
		$order->update_status(
			'cancelled',
			$has_money
				? __( 'USDT payment window expired with recorded payment evidence; payment record retained for manual reconciliation.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
				: __( 'USDT payment window expired without a verified payment.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
		);
		usdtpay_extend_reservation_for_order( $order );
		return true;
	} finally {
		usdtpay_release_lock( $lock_name );
	}
}

/* -------------------------------------------------------------------------
 * Payment-box authorization.
 *
 * The gateway box/email decide payable state themselves
 * (USDTPay_Gateway::payment_state()) and authorize the render
 * (request_can_view_order(): owner, staff, or order key via
 * GET/POST 'key'/'order_key'). There is deliberately NO output-
 * buffering regex guard here: the former guard re-decided with
 * narrower rules and mutilated legitimate output — it stripped
 * the underpaid-in-grace remainder instructions/address, dropped
 * whole email hook segments for paid/terminal orders (including
 * other plugins' content), and removed the TXID form from
 * guests who arrived with the key by POST/order_key. One
 * authorization, one payable-state decision, in the gateway.
 * ---------------------------------------------------------------------- */

/**
 * Whether the current request may see the TXID form for this
 * order. Delegates to the gateway's shared criterion so every
 * surface agrees exactly; fail-closed without the gateway.
 *
 * @param WC_Order $order Order.
 * @return bool
 */
function usdtpay_render_authorized( $order ) {
	if ( class_exists( 'USDTPay_Gateway' ) && method_exists( 'USDTPay_Gateway', 'request_can_view_order' ) ) {
		return (bool) USDTPay_Gateway::request_can_view_order( $order );
	}
	return false;
}

/* -------------------------------------------------------------------------
 * Admin order meta box (HPOS + legacy screens), gated by edit_shop_orders.
 * ---------------------------------------------------------------------- */

add_action(
	'add_meta_boxes',
	static function ( $screen ) {
		if ( ! in_array( $screen, array( 'shop_order', 'woocommerce_page_wc-orders' ), true ) ) {
			return;
		}
		add_meta_box(
			'usdtpay-order-box',
			__( 'Zorvanx Payment Gateway for USDT', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			'usdtpay_render_order_box',
			$screen,
			'side',
			'default'
		);
	}
);

/**
 * Render the admin meta box.
 *
 * @param mixed $post_or_order WP_Post (legacy) or WC_Order (HPOS).
 */
function usdtpay_render_order_box( $post_or_order ) {
	if ( is_object( $post_or_order ) && method_exists( $post_or_order, 'get_payment_method' ) ) {
		$order = $post_or_order;
	} elseif ( is_object( $post_or_order ) && isset( $post_or_order->ID ) ) {
		$order = wc_get_order( (int) $post_or_order->ID );
	} else {
		return;
	}
	// Object-level capability: edit_shop_orders alone never exposes
	// another shop's / restricted order's payment data.
	if ( ! $order || ! current_user_can( 'edit_shop_orders' )
		|| ! current_user_can( 'edit_shop_order', (int) $order->get_id() ) ) {
		return;
	}
	if ( ! $order || 'usdtpay' !== $order->get_payment_method() ) {
		echo '<p>' . esc_html__( 'Not a Zorvanx Payment Gateway for USDT order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</p>';
		return;
	}
	$network  = (string) $order->get_meta( '_usdtpay_network' );
	$config   = USDTPay_Networks::get( $network );
	$decimals = null !== $config ? (int) $config['decimals'] : 6;
	$partials = usdtpay_partial_payments( $order );
	// ONE shared evidence definition (admin refund_balance: settled
	// evidence, floors, evidence_error) for partials, totals and
	// refunds here, identical to the reconciliation list and CSV.
	// Without the helper the amounts below stay unknown, never a
	// locally invented sum.
	$shared_balance = null;
	if ( class_exists( 'USDTPay_Admin' ) && method_exists( 'USDTPay_Admin', 'refund_balance' ) ) {
		$balance_ref = new ReflectionMethod( 'USDTPay_Admin', 'refund_balance' );
		if ( $balance_ref->isPublic() && $balance_ref->isStatic() ) {
			$shared_balance = USDTPay_Admin::refund_balance( $order );
		}
	}
	$rows     = array(
		_x( 'Network', 'order meta box label', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )         => usdtpay_network_label( $network ),
		__( 'Expected amount', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) => $order->get_meta( '_usdtpay_expected_amount' ) . ' USDT',
		_x( 'Wallet', 'order meta box label', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )          => (string) $order->get_meta( '_usdtpay_address' ),
		_x( 'Status', 'order meta box label', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )          => class_exists( 'USDTPay_Gateway' ) ? USDTPay_Gateway::payment_state_label( (string) $order->get_meta( '_usdtpay_status' ) ) . ( '' !== (string) $order->get_meta( '_usdtpay_status' ) ? ' (' . (string) $order->get_meta( '_usdtpay_status' ) . ')' : '' ) : (string) $order->get_meta( '_usdtpay_status' ),
		_x( 'Paid', 'order meta box label', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )            => usdtpay_order_is_paid( $order ) ? _x( 'yes', 'order paid or not', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) : _x( 'no', 'order paid or not', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
		__( 'TXID', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )            => (string) $order->get_meta( '_usdtpay_txid' ),
	);
	$detected = (string) $order->get_meta( '_usdtpay_detected_network' );
	if ( '' !== $detected ) {
		$detected_cfg = USDTPay_Networks::get( $detected );
		$detected_dec = null !== $detected_cfg ? (int) $detected_cfg['decimals'] : 6;
		$rows[ __( 'Detected network', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ] = usdtpay_network_label( $detected );
		$rows[ __( 'Detected TXID', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ]    = (string) $order->get_meta( '_usdtpay_detected_txid' );
		$detected_units = (string) $order->get_meta( '_usdtpay_detected_received_base_units' );
		if ( '' !== $detected_units ) {
			$rows[ __( 'Detected amount', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ] = usdtpay_format_base_units( $detected_units, $detected_dec ) . ' USDT';
		}
		$detected_conf = (int) $order->get_meta( '_usdtpay_detected_confirmations' );
		$detected_req  = (int) $order->get_meta( '_usdtpay_detected_required_confirmations' );
		if ( $detected_req > 0 ) {
			$rows[ __( 'Detected confirmations', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ] = $detected_conf . ' / ' . $detected_req;
		}
		$detected_all = usdtpay_meta_list( $order, '_usdtpay_detected_all' );
		if ( count( $detected_all ) > 1 ) {
			$labels = array();
			foreach ( $detected_all as $match ) {
				if ( is_array( $match ) && isset( $match['network'] ) ) {
					$labels[] = usdtpay_network_label( (string) $match['network'] );
				}
			}
			$rows[ __( 'Also detected on', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ] = implode( ', ', $labels );
		}
	}
	$mismatches = usdtpay_meta_list( $order, '_usdtpay_wrongnet_amount_mismatch' );
	if ( array() !== $mismatches && is_array( $mismatches[0] ) ) {
		$mismatch_cfg = USDTPay_Networks::get( (string) $mismatches[0]['network'] );
		$rows[ __( 'Wrong-network amount (not claimed)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ] = sprintf(
			/* translators: 1: amount, 2: network, 3: txid */
			__( '%1$s USDT on %2$s (TXID %3$s) — not the exact order amount, not claimed', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
			usdtpay_format_base_units( (string) $mismatches[0]['received_base_units'], null !== $mismatch_cfg ? (int) $mismatch_cfg['decimals'] : 6 ),
			usdtpay_network_label( (string) $mismatches[0]['network'] ),
			(string) $mismatches[0]['txid']
		);
	}
	if ( usdtpay_snapshot_mismatch( $network, (string) $order->get_meta( '_usdtpay_address' ) ) ) {
		$rows[ __( 'Address divergence', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ] = __( 'STOP: snapshot address no longer matches the configured wallet. Auto-pay is blocked; reconcile manually.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
	}
	$reason = (string) $order->get_meta( '_usdtpay_review_reason' );
	if ( '' !== $reason ) {
		$rows[ __( 'Review reason', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ] = $reason;
	}
	if ( is_array( $shared_balance ) && ! empty( $shared_balance['evidence_error'] ) ) {
		$rows[ __( 'Payment evidence', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ] = __( 'Unreadable or conflicting: totals are unknown and acceptance and refunds are blocked until reviewed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
	}
	if ( array() !== $partials || ( is_array( $shared_balance ) && (int) ( $shared_balance['settled_partials_count'] ?? 0 ) > 0 ) ) {
		$settled_total = is_array( $shared_balance )
			? trim( usdtpay_scalar_string( $shared_balance['settled_partials_total'] ?? '' ) ) : '';
		$settled_count = is_array( $shared_balance )
			? (int) ( $shared_balance['settled_partials_count'] ?? 0 ) : 0;
		$rows[ __( 'Partial payments', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ] = '' !== $settled_total
			? sprintf(
				/* translators: 1: count, 2: total received */
				_n( '%1$d settled partial payment totalling %2$s USDT', '%1$d settled partial payments totalling %2$s USDT', $settled_count, 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				$settled_count,
				$settled_total
			)
			: __( 'Partial payment evidence present; settled total unknown (see Payment evidence).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' );
	}
	$remaining_meta = trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_remaining_amount' ) ) );
	if ( '' !== $remaining_meta ) {
		$rows[ __( 'Remaining amount', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ] = $remaining_meta . ' USDT'
			. ( usdtpay_amount_has_unique_micro_suffix( $remaining_meta )
				? ''
				: ' — ' . __( 'round remainder: an exact payment is claimed for manual review, not auto-completed', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) );
	}
	if ( 'paid_test' === (string) $order->get_meta( '_usdtpay_status' ) ) {
		echo '<p style="background:#fcf9e8;border-left:4px solid #dba617;padding:8px"><strong>'
			. esc_html__( 'TEST PAYMENT — no real USDT was received for this order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
			. '</strong></p>';
	}
	$detected_all_rows = usdtpay_meta_list( $order, '_usdtpay_detected_all' );
	foreach ( $detected_all_rows as $entry ) {
		if ( is_array( $entry ) && isset( $entry['network'], $entry['txid'], $entry['kind'] ) ) {
			$rows[ __( 'Detected payment', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . ' (' . (string) $entry['kind'] . ')' ] =
				usdtpay_network_label( (string) $entry['network'] ) . ' · ' . (string) $entry['txid'];
		}
	}
	echo '<table class="widefat striped"><tbody>';
	foreach ( $rows as $label => $value ) {
		$value = usdtpay_scalar_string( $value );
		echo '<tr><th>' . esc_html( $label ) . '</th><td style="word-break:break-all">' . esc_html( '' !== $value ? $value : '—' ) . '</td></tr>';
	}
	echo '</tbody></table>';

	/* Test token generation (admin only, token shown briefly). */
	$test_eligible = usdtpay_test_mode_active() && 'yes' === (string) $order->get_meta( '_usdtpay_test' )
		&& usdtpay_test_snapshot_current( $order )
		&& in_array( $order->get_status(), array( 'pending', 'on-hold' ), true )
		&& ! usdtpay_order_is_paid( $order )
		&& (int) $order->get_meta( '_usdtpay_expires_at' ) > time()
		&& ( (int) $order->get_meta( '_usdtpay_test_mint_epoch' ) !== (int) get_option( 'usdtpay_test_epoch', 0 )
			|| (int) $order->get_meta( '_usdtpay_test_mint_count' ) < 10 )
		&& current_user_can( 'manage_woocommerce' );
	if ( $test_eligible ) {
		$token = get_transient( 'usdtpay_test_token_' . get_current_user_id() . '_' . $order->get_id() );
		// Show the plaintext only while it is still the live token.
		if ( is_string( $token ) && '' !== $token ) {
			$live_hash = (string) $order->get_meta( '_usdtpay_test_token_hash' );
			$live_epoch_meta = usdtpay_scalar_string( $order->get_meta( '_usdtpay_test_token_epoch' ) );
			$live_epoch = '' !== $live_epoch_meta ? (int) $live_epoch_meta : (int) $order->get_meta( '_usdtpay_test_epoch' );
			$live_expiry = (int) $order->get_meta( '_usdtpay_test_token_expires' );
			if ( $live_expiry <= 0 ) {
				$live_expiry = (int) $order->get_meta( '_usdtpay_test_token_expires_at' ); // Legacy meta name.
			}
			if ( '' === $live_hash || $live_expiry <= time()
				|| ! hash_equals( $live_hash, usdtpay_test_token_hash( $order->get_id(), $live_epoch, $token ) ) ) {
				$token = '';
			}
		}
		echo '<hr><p><strong>' . esc_html__( 'Test mode', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</strong></p>';
		if ( is_string( $token ) && '' !== $token ) {
			echo '<p>' . esc_html__( 'Submit this token as the transaction ID to complete this test order (single use, expires soon):', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
				. '<br><code style="word-break:break-all">' . esc_html( $token ) . '</code></p>';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="usdtpay_test_token">
			<input type="hidden" name="order_id" value="<?php echo esc_attr( $order->get_id() ); ?>">
			<?php wp_nonce_field( 'usdtpay_test_token_' . $order->get_id() ); ?>
			<button class="button"><?php esc_html_e( 'Generate test token', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></button>
		</form>
		<?php
	}

	if ( usdtpay_order_is_paid( $order ) ) {
		/* Refund records (contract: _usdtpay_refund_records list;
		 * legacy scalars are the last record). Cumulative refunds are
		 * capped server-side at total received; the assisted link is
		 * issued ONLY by the server AJAX action usdtpay_refund_link
		 * after semantic validation. JS never builds a link locally. */
		$records = array();
		foreach ( usdtpay_meta_list( $order, '_usdtpay_refund_records' ) as $entry ) {
			if ( is_array( $entry ) && isset( $entry['txid'] ) && '' !== (string) $entry['txid'] ) {
				$records[] = $entry;
			}
		}
		if ( array() === $records && '' !== trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_refund_txid' ) ) ) ) {
			$records[] = array(
				'amount'  => trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_refund_amount' ) ) ),
				'address' => trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_refund_address' ) ) ),
				'network' => trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_refund_network' ) ) ),
				'txid'    => trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_refund_txid' ) ) ),
				'at'      => (int) $order->get_meta( '_usdtpay_refund_at' ),
				'by'      => trim( usdtpay_scalar_string( $order->get_meta( '_usdtpay_refund_by' ) ) ),
			);
		}
		// Balance identical to the reconciliation list and CSV: the
		// ONE shared helper from the admin class (settled evidence,
		// BSC 18 decimals, duplicate/voided/external refund rules).
		$balance = $shared_balance;
		if ( is_array( $balance ) ) {
			$total_received = trim( usdtpay_scalar_string( $balance['total_received'] ?? ( $balance['received'] ?? '' ) ) );
			$refunded_total = trim( usdtpay_scalar_string( $balance['refunded_total'] ?? ( $balance['refunded'] ?? '' ) ) );
			$remaining = trim( usdtpay_scalar_string( $balance['remaining_refundable'] ?? ( $balance['remaining'] ?? '' ) ) );
			$external_remaining = trim( usdtpay_scalar_string( $balance['external_remaining'] ?? ( $balance['external_allowance'] ?? '' ) ) );
			$default_network = trim( usdtpay_scalar_string( $balance['default_network'] ?? ( $balance['network'] ?? '' ) ) );
		} else {
			// No shared balance helper: show UNKNOWN, never a locally
			// invented saldo. The admin class is always loaded by the
			// plugin bootstrap, so this is a fail-closed guard only;
			// a second evidence definition here (detected/second sums,
			// duplicate/voided refund records) would diverge from
			// the reconciliation list and CSV.
			$total_received     = '';
			$refunded_total     = '';
			$remaining          = '';
			$external_remaining = '';
			$default_network    = $network;
		}
		$can_manage = current_user_can( 'manage_woocommerce' );
		// ONE shared refund UI state with the reconciliation panel
		// (z2 / 08-2 + 08-4): block reason (evidence error, paid_test
		// or no-payment without real funds), pending_record records,
		// labelled records and archived totals. The meta box must not
		// invent its own fully-refunded/no-payment logic or offer a
		// form the server will reject; without the admin helper it
		// fails closed with totals unknown and no form.
		$refund_state = null;
		if ( class_exists( 'USDTPay_Admin' ) && method_exists( 'USDTPay_Admin', 'refund_ui_state' ) ) {
			$refund_state = USDTPay_Admin::refund_ui_state( $order, is_array( $balance ) ? $balance : null );
			$records      = $refund_state['records'];
		} else {
			$refund_state = array(
				'block_reason'    => __( 'Recorded refunds include a legacy record without a readable amount, so the refundable balance is unknown and no refund assistant is offered until it is reviewed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'has_pending'     => false,
				'can_record_new'  => false,
				'fully_refunded'  => false,
				'refunded_total'  => $refunded_total,
				'archived'        => array( 'count' => 0, 'total' => '0', 'voided_count' => 0, 'voided_total' => '0' ),
			);
		}
		$archived_refunds = $refund_state['archived'];
		if ( '' === $remaining || '0' === usdtpay_amount_units18( $remaining ) ) {
			// Reachable allowance for the form default/JS cap: the
			// external-funds allowance when no settled remainder is left.
			$remaining = '' !== $external_remaining ? $external_remaining : $remaining;
		}
		echo '<hr><p><strong>' . esc_html__( 'Assisted refund (no keys)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</strong></p>';
		if ( array() !== $records || (int) $archived_refunds['count'] > 0 || (int) $archived_refunds['voided_count'] > 0 ) {
			echo '<p><strong>' . esc_html__( 'Recorded refunds (recorded, not verified on-chain):', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</strong></p><ul>';
			foreach ( $records as $entry ) {
				echo '<li><strong>' . esc_html( class_exists( 'USDTPay_Admin' ) && method_exists( 'USDTPay_Admin', 'refund_record_label' )
					? USDTPay_Admin::refund_record_label( $entry )
					: __( 'Refund recorded (not verified on-chain):', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ) . '</strong> ' . esc_html(
					sprintf(
						/* translators: 1: amount, 2: network, 3: address, 4: txid */
						__( '%1$s USDT on %2$s to %3$s (TXID %4$s)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						(string) ( $entry['amount'] ?? '' ),
						usdtpay_network_label( (string) ( $entry['network'] ?? '' ) ),
						(string) ( $entry['address'] ?? '' ),
						(string) ( $entry['txid'] ?? '' )
					)
				);
				if ( ! empty( $entry['external_funds'] ) ) {
					echo '<br><em>' . esc_html__( 'External funds (received outside this plugin).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</em>';
				}
				if ( ! empty( $entry['voided'] ) ) {
					echo '<br><em>' . esc_html( sprintf(
						/* translators: 1: voided by, 2: void reason */
						__( 'Voided by %1$s: %2$s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
						(string) ( $entry['voided_by'] ?? '' ),
						(string) ( $entry['void_reason'] ?? '' )
					) ) . '</em>';
				}
				if ( ! empty( $entry['at'] ) ) {
					echo '<br>' . esc_html(
						sprintf(
							/* translators: 1: date, 2: user */
							__( 'Recorded %1$s by %2$s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
							wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $entry['at'] ),
							(string) ( $entry['by'] ?? '' )
						)
					);
				}
				echo '</li>';
			}
			if ( (int) $archived_refunds['count'] > 0 || (int) $archived_refunds['voided_count'] > 0 ) {
				echo '<li><em>' . esc_html( sprintf(
					/* translators: 1: archived refund count, 2: archived refund total, 3: archived voided count, 4: archived voided total */
					__( 'Archived refund records beyond the list cap: %1$d totalling %2$s USDT (%3$d voided, %4$s USDT, not counted).', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
					(int) $archived_refunds['count'],
					'' !== $archived_refunds['total'] ? $archived_refunds['total'] : '?',
					(int) $archived_refunds['voided_count'],
					'' !== $archived_refunds['voided_total'] ? $archived_refunds['voided_total'] : '?'
				) ) . '</em></li>';
			}
			echo '</ul>';
		}
		// Pending first: a pending_record reserving the whole balance
		// is not "fully refunded" and its exact re-submit is the exit.
		if ( $can_manage && ! empty( $refund_state['has_pending'] ) && '' === $refund_state['block_reason']
			&& class_exists( 'USDTPay_Admin' ) && method_exists( 'USDTPay_Admin', 'render_pending_refund_resume_forms' ) ) {
			USDTPay_Admin::render_pending_refund_resume_forms( $order );
		}
		if ( '' !== $refund_state['block_reason'] ) {
			echo '<p><strong>' . esc_html( $refund_state['block_reason'] ) . '</strong></p>';
		} elseif ( ! empty( $refund_state['fully_refunded'] ) ) {
			echo '<p><strong>' . esc_html__( 'Fully refunded (recorded total reached the received total). Do not send another refund for this order.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) . '</strong></p>';
		} elseif ( $can_manage && ! empty( $refund_state['can_record_new'] ) ) {
			if ( null === USDTPay_Networks::get( $default_network ) ) {
				$default_network = $network;
			}
			if ( null === USDTPay_Networks::get( $default_network ) ) {
				$all_networks    = array_keys( USDTPay_Networks::all() );
				$default_network = array() !== $all_networks ? $all_networks[0] : '';
			}
			?>
			<p><?php printf( /* translators: %s: remaining refundable USDT */ esc_html__( 'Refundable left: %s USDT. Records are not verified on-chain and do not create a WooCommerce refund or restock items. Check exchange memo/tag requirements and that the address is the customer wallet owner (not a token account / jetton wallet) before sending. Recording does not send any funds.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ), esc_html( $remaining ) ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-usdtpay-confirm="<?php echo esc_attr( __( 'Record this refund? It does not send any funds; it only records a refund you already sent from your own wallet.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ); ?>">
				<input type="hidden" name="action" value="usdtpay_admin_action">
				<input type="hidden" name="usdtpay_action" value="refund_record">
				<input type="hidden" name="order_id" value="<?php echo esc_attr( $order->get_id() ); ?>">
				<?php wp_nonce_field( 'usdtpay_admin_refund_record_' . $order->get_id() ); ?>
				<p>
					<label><?php esc_html_e( 'Refund amount (USDT)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?><br>
					<input type="text" id="usdtpay-refund-amount" name="refund_amount" value="<?php echo esc_attr( $remaining ); ?>" maxlength="32" required inputmode="decimal" autocomplete="off" spellcheck="false"></label><br>
					<label><?php esc_html_e( 'Customer refund address', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?><br>
					<input type="text" id="usdtpay-refund-address" name="refund_address" value="" maxlength="128" required autocomplete="off" spellcheck="false" style="width:100%"></label><br><small><?php esc_html_e( 'For Solana/TON, requesting a wallet link or recording the refund sends the candidate refund address to that network\'s public endpoints for the wallet-owner check, even if no link is issued or the address is then rejected.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></small><br>
					<label><?php esc_html_e( 'Network the refund was sent on', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?><br>
					<select id="usdtpay-refund-network" name="refund_network" style="width:100%">
						<?php foreach ( USDTPay_Networks::all() as $network_id => $network_config ) : ?>
							<option value="<?php echo esc_attr( $network_id ); ?>" <?php selected( $default_network, $network_id ); ?>><?php echo esc_html( $network_config['label'] ); ?></option>
						<?php endforeach; ?>
					</select></label>
				</p>
				<p>
					<label><input type="checkbox" id="usdtpay-refund-external" name="refund_external_funds_confirm" value="1"> <?php esc_html_e( 'This refund is paid from funds outside this order (external funds)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></label>
				</p>
				<p>
					<button type="button" class="button" id="usdtpay-refund-link-btn" data-usdtpay-refund-link data-order-id="<?php echo esc_attr( $order->get_id() ); ?>" data-usdtpay-remaining="<?php echo esc_attr( $remaining ); ?>"><?php esc_html_e( 'Get wallet link (server-validated)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></button>
				</p>
				<?php wp_nonce_field( 'usdtpay_refund_link_' . $order->get_id(), '_usdtpay_refund_link_nonce' ); ?>
				<p id="usdtpay-refund-uri" data-usdtpay-refund-uri style="word-break:break-all"></p>
				<p>
					<label><?php esc_html_e( 'Refund TXID', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?><br>
					<input type="text" name="refund_txid" placeholder="<?php esc_attr_e( 'Refund TXID', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?>" maxlength="128" required autocomplete="off" spellcheck="false" style="width:100%"></label>
				</p>
				<button class="button"><?php esc_html_e( 'Record refund', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ); ?></button>
			</form>
			<?php
		} elseif ( $can_manage && empty( $refund_state['has_pending'] ) ) {
			// No block and not fully refunded, yet nothing recordable:
			// unknown refunded total or no known funds/allowance.
			echo '<p><strong>' . esc_html( '' === $refund_state['refunded_total']
				? __( 'Recorded refunds include a legacy record without a readable amount, so the refundable balance is unknown and no refund assistant is offered until it is reviewed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' )
				: __( 'No refundable balance is known for this order, so no refund assistant is offered until it is reviewed.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ) ) . '</strong></p>';
		}
	}

}
