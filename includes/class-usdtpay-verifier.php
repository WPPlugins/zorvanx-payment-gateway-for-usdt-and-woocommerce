<?php
/**
 * On-chain payment verification for USDT across networks.
 *
 * Exact amount, exact recipient, per-network finality floor, fail-closed
 * on any doubt. Remote responses are untrusted input: every field used
 * for a verdict is schema-validated with length/cardinality caps before
 * it is parsed, and no single endpoint can decide `ok` where the network
 * has two or more endpoints.
 *
 * Families: EVM (Ethereum, BSC, Polygon, Arbitrum, Base) via JSON-RPC
 * receipt logs with a >=2-endpoint quorum bound by eth_chainId,
 * transactionHash and blockHash; TRON via TronGrid events cross-checked
 * against the solidified receipt; Solana via finalized JSON-RPC token
 * balance delta on the merchant ATA with a 2-endpoint quorum; TON via
 * Toncenter jetton transfers (single indexer, strict row schema).
 *
 * Result contract: every return carries status (string),
 * confirmations (int >= 0), received_base_units (string of digits,
 * net in-minus-out base units credited to the merchant, never
 * negative), detected_network (string network id the verdict
 * belongs to, null only for an unknown network), tx_timestamp
 * (int unix seconds when the chain provides it, else null),
 * finality_met (bool: the verdict was reached at/after the effective
 * finality gate), required_confirmations (int >= 1: effective gate,
 * merchant setting raised to the per-network floor), dissent (bool:
 * an endpoint definitively disagreed with the agreeing quorum; the
 * verdict is then pending_confirmations, never ok -- unanimity
 * against dissent, tolerance only for null/error/lag),
 * corroborated (bool: the evidence package is corroborated --
 * true ONLY when a quorum of independent endpoints agrees on the
 * package (an EVM agreeing pair, two Solana endpoints) or when
 * finality is settled by the chain itself as verified here (a
 * TRON solidified receipt cross-checked / deciding alone, a TON
 * transfer whose age gate is met AND whose expected comment is
 * proven). A pending exact payment seen by a single endpoint, or
 * with dissent, is corroborated=false: the caller must not claim
 * (reserve) a pending payment unless corroborated or
 * finality_met. RESIDUAL single-provider trust: TRON (TronGrid)
 * and TON (Toncenter) have one provider each; an unsolidified
 * TRON pending and a fresh/uncommented TON pending are therefore
 * never corroborated and stay unclaimed until solidification /
 * age+comment settle them -- that replay window until settlement
 * is the declared residual, not a silent claim. A coordinated
 * EVM pair can still outvote an honest endpoint that only answers
 * null/error/malformed: null/malformed never dissents (only a
 * well-formed different summary does), so 2-of-3 is not proof
 * against two coordinated operators) and
 * http_status / retry_after (int|null: last non-2xx transport
 * status seen during the operation, e.g. TronGrid 429, and its
 * Retry-After seconds, so the caller can back off instead of
 * retrying at the same rate; it is NOT cleared by a later success
 * or a definitive verdict, so backoff must only be applied to
 * non-definitive results, via retry_delay_seconds()).
 * Definitive
 * verdicts (ok/wrong_amount/wrong_recipient/no_usdt/failed) are only
 * issued once finality is met; before that the same evidence returns
 * pending_confirmations with the received amount, so a reorg can
 * never leave a terminal classification behind. `needs_review` is
 * returned (after finality) when a payment that would otherwise
 * credit or accumulate violates the caller context (not_before /
 * expected_comment), when the caller declared binding_required but
 * the binding context (not_before, and expected_comment on TON) is
 * missing, or when it carries a merchant-side outflow on Solana:
 * it must never auto-credit or accumulate. Without
 * binding_required an empty context disables binding (the
 * wrong-network sweep relies on that); the payment path must pass
 * binding_required=true so corrupt/legacy order meta can never
 * silently unbind a payment.
 *
 * @package Zorvanx_Payment_Gateway_for_USDT
 */

defined( 'ABSPATH' ) || exit;

/**
 * Verifies that a transaction paid an exact USDT amount to an address.
 *
 * The transport is injectable for unit tests: a callable receiving
 * ($url, $json_body_or_null) and returning the decoded JSON array, or null
 * on transport failure.
 */
class USDTPay_Verifier {

	/** Per-request transport timeout, seconds. */
	const TRANSPORT_TIMEOUT = 5;
	/** Hard cap on a single remote response body, bytes. */
	const MAX_RESPONSE_BYTES = 1048576;
	/** Overall wall-clock budget for one verify() call, seconds. */
	const VERIFY_BUDGET_SECONDS = 25;
	/** Cap on counted USDT Transfer logs / TRON events processed. */
	const MAX_LOGS = 1000;
	/** Cap on total receipt logs scanned (irrelevant logs are skipped). */
	const MAX_TOTAL_LOGS = 10000;
	/** Cap on decimal digit strings accepted from remote APIs. */
	const MAX_DIGITS = 32;

	/**
	 * Transport callable.
	 *
	 * @var callable
	 */
	private $transport;

	/**
	 * Network id of the verification in progress (result contract).
	 *
	 * @var string|null
	 */
	private $current_network_id = null;

	/**
	 * Transaction timestamp of the verification in progress, if known.
	 *
	 * @var int|null
	 */
	private $tx_timestamp = null;

	/**
	 * Wall-clock deadline (microtime) for the current operation.
	 *
	 * @var float
	 */
	private $deadline = 0.0;

	/**
	 * Absolute deadline (microtime) for a whole caller operation
	 * (primary verification + config check + wrong-network sweep),
	 * set via set_operation_deadline() or the verify() context key
	 * 'operation_deadline'. verify() never extends past it: an
	 * expired per-verify budget may restart only up to this cap, so
	 * the operation total is the declared one instead of stacking
	 * fresh 25 s windows. Null = no operation cap (legacy restart).
	 *
	 * @var float|null
	 */
	private $operation_deadline = null;

	/**
	 * eth_chainId successes cached per endpoint URL with a short
	 * TTL, so an endpoint that flips chain mid-request is re-probed
	 * instead of trusted for the instance's whole life.
	 *
	 * @var array<string,array{time:int}>
	 */
	private $chain_id_cache = array();

	/**
	 * Effective confirmation gate of the verification in progress.
	 *
	 * @var int
	 */
	private $required_confirmations = 1;

	/**
	 * Caller context: expected TON comment (exact) or null.
	 *
	 * @var string|null
	 */
	private $context_expected_comment = null;

	/**
	 * Caller context: earliest acceptable tx timestamp or null.
	 *
	 * @var int|null
	 */
	private $context_not_before = null;

	/**
	 * Caller declared the binding context mandatory for this verify().
	 *
	 * @var bool
	 */
	private $context_binding_required = false;

	/**
	 * Binding was required but not_before (or the TON comment) is absent.
	 *
	 * @var bool
	 */
	private $context_binding_missing = false;

	/**
	 * An endpoint definitively disagreed with the agreeing quorum.
	 *
	 * @var bool
	 */
	private $dissent = false;

	/**
	 * Evidence package corroborated (see file header contract).
	 *
	 * @var bool
	 */
	private $corroborated = false;

	/**
	 * Last transport latency per endpoint URL (seconds, instance
	 * scope): slow endpoints are tried last in pair evaluation so
	 * one slow RPC cannot exhaust the budget before a good pair.
	 *
	 * @var array<string,float>
	 */
	private $endpoint_latency = array();

	/**
	 * Last non-2xx HTTP status seen by wp_transport, if any.
	 *
	 * @var int|null
	 */
	private $last_http_status = null;

	/**
	 * Retry-After seconds from that response, if sent and sane.
	 *
	 * @var int|null
	 */
	private $last_retry_after = null;

	/**
	 * EVM block/head answers memoized within one verify() call, so
	 * trying every agreeing pair does not repeat RPC calls.
	 *
	 * @var array<string,mixed>
	 */
	private $evm_call_cache = array();

	/**
	 * TRON head cached briefly per base URL (instance scope).
	 *
	 * @var array<string,array{time:int,value:int}>
	 */
	private $tron_head_cache = array();

	/**
	 * TON transfer pages cached briefly per URL (instance scope), so a
	 * wrong-network sweep / cron batch reusing this instance does not
	 * re-download the same pages against the 1 RPS keyless limit.
	 *
	 * @var array<string,array{time:int,value:array}>
	 */
	private $ton_page_cache = array();

	/**
	 * Constructor.
	 *
	 * @param callable|null $transport Optional transport for tests.
	 */
	public function __construct( $transport = null ) {
		if ( null === $transport ) {
			$this->transport = array( $this, 'wp_transport' );
		} elseif ( is_callable( $transport ) ) {
			$this->transport = $transport;
		} else {
			// Non-callable injected transport: fail closed, never fatal.
			$this->transport = static function () {
				return null;
			};
		}
	}

	/**
	 * Fix the absolute deadline for one caller operation (primary
	 * verification + config check + wrong-network sweep on this
	 * instance). verify() never extends past it, however many times
	 * it is called inside the operation. Pass null to clear it for
	 * the next operation; a deadline left set also auto-clears when
	 * a verify() starts more than one budget after it expired, so a
	 * reused instance is never dead for the next order/cron pass.
	 * Values are capped at four budgets from now so a bogus far
	 * future value cannot unbound the operation.
	 *
	 * @param float|int|null $deadline Microtime deadline, or null to clear.
	 * @return void
	 */
	public function set_operation_deadline( $deadline = null ) {
		if ( null === $deadline ) {
			$this->operation_deadline = null;
			return;
		}
		if ( ! is_int( $deadline ) && ! is_float( $deadline ) ) {
			return; // Non-numeric: ignore, never fatal, never unbound.
		}
		$this->operation_deadline = min(
			(float) $deadline,
			microtime( true ) + 4 * self::VERIFY_BUDGET_SECONDS
		);
		if ( $this->deadline > $this->operation_deadline ) {
			$this->deadline = $this->operation_deadline;
		}
	}

	/**
	 * Current operation deadline, or null when none is fixed. Lets a
	 * nested operation (wrong-network sweep inside a verification)
	 * save and restore the caller's cap instead of clearing it.
	 *
	 * @return float|null
	 */
	public function operation_deadline() {
		return $this->operation_deadline;
	}

	/**
	 * Default transport using the WordPress HTTP API.
	 *
	 * Short timeout, no redirects, TLS verification on, response size
	 * capped, HTTPS destinations only. Uses the safe HTTP variants when
	 * available so a DNS answer pointing at a private address is refused.
	 *
	 * @param string     $url  URL to request.
	 * @param array|null $body JSON body for POST, null for GET.
	 * @return array|null Decoded JSON or null on failure.
	 */
	public function wp_transport( $url, $body ) {
		if ( ! is_string( $url ) || ( null !== $body && ! is_array( $body ) )
			|| 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
			return null;
		}
		$timeout = self::TRANSPORT_TIMEOUT;
		if ( $this->deadline > 0 ) {
			// Never let one slow call overshoot the shared budget by
			// a full transport timeout (minimum 1 s to make progress).
			$timeout = max( 1, min( $timeout, (int) ceil( $this->deadline - microtime( true ) ) ) );
		}
		$args = array(
			'timeout'             => $timeout,
			'redirection'         => 0,
			'sslverify'           => true,
			'limit_response_size' => self::MAX_RESPONSE_BYTES,
			// Neutral agent string: no site URL or version disclosed to RPCs.
			'user-agent'          => 'Zorvanx-Payment-Gateway-for-USDT',
			'headers'             => array( 'Accept' => 'application/json' ),
		);
		// Optional merchant TronGrid API key, sent ONLY to
		// api.trongrid.io (exact host), never logged or returned.
		// Sources, first VALID wins: the usdtpay_trongrid_api_key
		// filter, the USDTPAY_TRONGRID_API_KEY constant, or the
		// 'trongrid_api_key' gateway setting. An invalid value in
		// one source no longer blocks a valid key in the next (note:
		// a filter can therefore no longer disable the key by
		// returning garbage; return '' and clear the other sources).
		// Without a key the keyless behaviour is unchanged.
		if ( 'api.trongrid.io' === strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) ) {
			$candidates = array();
			if ( function_exists( 'apply_filters' ) ) {
				$candidates[] = apply_filters( 'usdtpay_trongrid_api_key', '' );
			}
			if ( defined( 'USDTPAY_TRONGRID_API_KEY' ) ) {
				$candidates[] = USDTPAY_TRONGRID_API_KEY;
			}
			if ( function_exists( 'get_option' ) ) {
				$settings = get_option( 'woocommerce_usdtpay_settings', array() );
				if ( is_array( $settings ) && isset( $settings['trongrid_api_key'] ) ) {
					$candidates[] = $settings['trongrid_api_key'];
				}
			}
			foreach ( $candidates as $candidate ) {
				if ( is_string( $candidate ) ) {
					$candidate = trim( $candidate );
					if ( '' !== $candidate && strlen( $candidate ) <= 128
						&& 1 === preg_match( '/^[A-Za-z0-9._-]+$/', $candidate ) ) {
						$args['headers']['TRON-PRO-API-KEY'] = $candidate;
						break;
					}
				}
			}
		}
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
			// Surface 429/403 etc. in the result contract so the
			// caller backs off (Retry-After honoured when sane)
			// instead of retrying a rate-limited provider blindly.
			$this->last_http_status = $code > 0 ? $code : null;
			$this->last_retry_after = null;
			if ( function_exists( 'wp_remote_retrieve_header' ) ) {
				$retry = wp_remote_retrieve_header( $response, 'retry-after' );
				if ( is_string( $retry ) && 1 === preg_match( '/^\d{1,10}$/', trim( $retry ) ) ) {
					$this->last_retry_after = min( 6 * 3600, (int) trim( $retry ) );
				}
			}
			return null;
		}
		$content_type = function_exists( 'wp_remote_retrieve_header' )
			? (string) wp_remote_retrieve_header( $response, 'content-type' ) : '';
		if ( false !== stripos( $content_type, 'text/html' ) ) {
			return null;
		}
		$raw_body = wp_remote_retrieve_body( $response );
		if ( ! is_string( $raw_body ) || strlen( $raw_body ) > self::MAX_RESPONSE_BYTES ) {
			return null;
		}
		$decoded = json_decode( $raw_body, true );
		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Call the transport within the overall time budget.
	 *
	 * Sequential quorum checks against slow endpoints must not hold a
	 * PHP worker indefinitely: once the budget is spent, further calls
	 * fail as transport errors and the verdict fails closed.
	 *
	 * @param string     $url  URL to request.
	 * @param array|null $body JSON body for POST, null for GET.
	 * @return array|null
	 */
	private function call_transport( $url, $body ) {
		if ( $this->deadline > 0 && microtime( true ) > $this->deadline ) {
			return null;
		}
		$started  = microtime( true );
		$response = call_user_func( $this->transport, $url, $body );
		if ( is_string( $url ) ) {
			$this->endpoint_latency[ $url ] = microtime( true ) - $started;
		}
		return is_array( $response ) ? $response : null;
	}

	/**
	 * Whether the shared budget is already spent (so a null answer
	 * is a deadline artefact that must not be cached as evidence).
	 *
	 * @return bool
	 */
	private function deadline_spent() {
		return $this->deadline > 0 && microtime( true ) > $this->deadline;
	}

	/**
	 * Seconds to wait before re-checking after a non-final result
	 * (pending/unavailable -- the caller must apply this to pending
	 * too, not only to unavailable): exponential base (15 min
	 * doubling, capped 6 h) raised to the provider's Retry-After on
	 * HTTP 429 or 403 (quota / invalid key; capped 6 h, floor 60 s),
	 * so a rate-limited endpoint is never hammered on the base
	 * schedule. Pure; main owns the actual scheduling meta.
	 *
	 * @param array $result   Verifier result (dissent/http_status/retry_after).
	 * @param int   $attempts Previous check attempts.
	 * @return int Delay seconds.
	 */
	public static function retry_delay_seconds( $result, $attempts ) {
		$delay = min( 6 * 3600, 15 * 60 * ( 2 ** min( max( 0, (int) $attempts ), 5 ) ) );
		if ( is_array( $result ) ) {
			$retry_after = isset( $result['retry_after'] ) ? (int) $result['retry_after'] : 0;
			$http        = isset( $result['http_status'] ) ? (int) $result['http_status'] : 0;
			if ( $retry_after > 0 && ( 429 === $http || 403 === $http || 0 === $http ) ) {
				$delay = max( $delay, min( 6 * 3600, max( 60, $retry_after ) ) );
			} elseif ( 429 === $http ) {
				$delay = max( $delay, 3600 ); // Rate-limited, no header: back off an hour.
			}
		}
		return (int) $delay;
	}

	/**
	 * Verify a payment on any supported network.
	 *
	 * The merchant's confirmation setting can only raise the per-network
	 * finality floor from USDTPay_Networks, never lower it.
	 *
	 * @param string $network_id        Network id from USDTPay_Networks.
	 * @param string $txid              Transaction id/signature/hash.
	 * @param string $expected_address  Merchant wallet address.
	 * @param string $expected_amount   Decimal USDT amount string.
	 * @param int    $min_confirmations Minimum confirmations requested.
	 * @param array  $context           Optional caller context:
	 *                                  'expected_comment' (string, exact
	 *                                  TON forward-payload comment; when
	 *                                  given, a TON row without that exact
	 *                                  comment never auto-credits) and
	 *                                  'not_before' (int unix seconds;
	 *                                  a tx timestamped before it never
	 *                                  auto-credits or accumulates) and
	 *                                  'binding_required' (bool; the
	 *                                  payment path passes true: then a
	 *                                  missing not_before, or a missing
	 *                                  expected_comment on TON, makes a
	 *                                  crediting verdict needs_review,
	 *                                  never ok. Absent/false keeps the
	 *                                  empty-context sweep behaviour) and
	 *                                  'operation_deadline' (float
	 *                                  microtime; absolute cap for the
	 *                                  whole caller operation, see
	 *                                  set_operation_deadline()).
	 * @return array{status:string,confirmations:int,received_base_units:string,detected_network:string|null,tx_timestamp:int|null,finality_met:bool,required_confirmations:int,dissent:bool,corroborated:bool,http_status:int|null,retry_after:int|null}
	 */
	public function verify( $network_id, $txid, $expected_address, $expected_amount, $min_confirmations, $context = array() ) {
		$this->current_network_id       = is_string( $network_id ) ? $network_id : null;
		$this->tx_timestamp             = null;
		$this->evm_call_cache           = array();
		$this->context_expected_comment = null;
		$this->context_not_before       = null;
		$this->context_binding_required = false;
		$this->context_binding_missing  = false;
		$this->dissent                  = false;
		$this->corroborated             = false;
		$this->last_http_status         = null;
		$this->last_retry_after         = null;
		$min_confirmations              = is_int( $min_confirmations ) ? $min_confirmations
			: ( is_string( $min_confirmations ) && 1 === preg_match( '/^\d{1,9}$/', $min_confirmations )
				? (int) $min_confirmations : 0 );
		$this->required_confirmations   = max( 1, $min_confirmations );
		if ( is_array( $context ) && array_key_exists( 'operation_deadline', $context )
			&& null !== $context['operation_deadline'] ) {
			if ( ! is_int( $context['operation_deadline'] )
				&& ! is_float( $context['operation_deadline'] ) ) {
				return $this->make_result( 'invalid', 0, '0' );
			}
			$this->set_operation_deadline( $context['operation_deadline'] );
		}
		// Shared budget: a still-running deadline is not extended, so a
		// principal verification plus a wrong-network sweep on the same
		// instance share one budget instead of multiplying it. When the
		// caller fixed an operation deadline, an expired per-verify
		// budget may restart only up to that absolute cap (the sweep
		// reserve), never a fresh full window past it. Without an
		// operation deadline an expired budget starts fresh (next
		// order / next cron pass). An operation deadline left set
		// auto-clears once a verify() starts more than one budget
		// after it expired: that is a new operation on a reused
		// instance, which must never stay dead.
		$now = microtime( true );
		if ( null !== $this->operation_deadline
			&& $this->operation_deadline < $now - self::VERIFY_BUDGET_SECONDS ) {
			$this->operation_deadline = null;
			$this->deadline           = 0.0;
		}
		if ( null !== $this->operation_deadline ) {
			if ( $this->deadline <= $now || $this->deadline > $this->operation_deadline ) {
				$this->deadline = min(
					$now + self::VERIFY_BUDGET_SECONDS,
					$this->operation_deadline
				);
			}
		} elseif ( $this->deadline <= $now ) {
			$this->deadline = $now + self::VERIFY_BUDGET_SECONDS;
		}
		$network = USDTPay_Networks::get( $network_id );
		if ( null === $network ) {
			$this->current_network_id = null;
			return $this->make_result( 'invalid', 0, '0' );
		}
		$floor                         = isset( $network['min_confirmations'] ) ? (int) $network['min_confirmations'] : 1;
		$min_confirmations             = max( 1, $floor, $min_confirmations );
		$this->required_confirmations  = $min_confirmations;
		if ( ! is_array( $context ) ) {
			return $this->make_result( 'invalid', 0, '0' );
		}
		if ( array_key_exists( 'expected_comment', $context ) && null !== $context['expected_comment']
			&& '' !== $context['expected_comment'] ) {
			$comment = $context['expected_comment'];
			if ( ! is_string( $comment ) || '' === $comment || strlen( $comment ) > 512
				|| false !== strpos( $comment, "\0" ) ) {
				return $this->make_result( 'invalid', 0, '0' );
			}
			$this->context_expected_comment = $comment;
		}
		if ( array_key_exists( 'not_before', $context ) && null !== $context['not_before']
			&& 0 !== $context['not_before'] && '0' !== $context['not_before'] ) {
			$not_before = $context['not_before'];
			if ( is_string( $not_before ) && 1 === preg_match( '/^\d{1,10}$/', $not_before ) ) {
				$not_before = (int) $not_before;
			}
			if ( ! is_int( $not_before ) || $not_before <= 0 ) {
				return $this->make_result( 'invalid', 0, '0' );
			}
			// Plausibility: a not_before of 1 (or any pre-2020 /
			// far-future value) is corrupt or legacy meta, not a
			// binding. It must not silently unbind the payment:
			// treat it as absent, so binding_required turns a
			// crediting verdict into needs_review. Without
			// binding_required (sweep) it is simply ignored. The
			// future bound is only clock skew (+300 s, matching the
			// snapshot coherence window): a not_before tomorrow
			// combined with a future-dated blockTime must not let a
			// "future" tx satisfy a future bound.
			if ( $not_before >= 1577836800 && $not_before <= time() + 300 ) {
				$this->context_not_before = $not_before;
			}
		}
		if ( array_key_exists( 'binding_required', $context ) ) {
			if ( ! is_bool( $context['binding_required'] ) ) {
				return $this->make_result( 'invalid', 0, '0' );
			}
			$this->context_binding_required = $context['binding_required'];
		}
		if ( $this->context_binding_required
			&& ( null === $this->context_not_before
				|| ( 'ton' === $network['family'] && null === $this->context_expected_comment ) ) ) {
			// Payment path without its binding context (corrupt or
			// legacy order meta): judge() turns any crediting or
			// accumulating verdict into needs_review, never ok.
			$this->context_binding_missing = true;
		}
		if ( ! is_string( $expected_address ) || ! USDTPay_Networks::is_valid_address( $network_id, $expected_address ) ) {
			return $this->make_result( 'invalid', 0, '0' );
		}
		$expected_address = trim( $expected_address );
		if ( 'tron' === $network['family'] ) {
			// Accept the hex (41…) merchant form, compare in base58.
			$expected_address = USDTPay_Validator::tron_address_normalize( $expected_address );
			if ( '' === $expected_address ) {
				return $this->make_result( 'invalid', 0, '0' );
			}
		}
		$normalized     = USDTPay_Validator::normalize_txid( is_string( $txid ) ? $txid : '', $network_id );
		$expected_units = USDTPay_Validator::amount_to_base_units( $expected_amount, $network['decimals'] );
		if ( '' === $normalized || null === $expected_units ) {
			return $this->make_result( 'invalid', 0, '0' );
		}

		switch ( $network['family'] ) {
			case 'evm':
				return $this->verify_evm( $network, $normalized, strtolower( $expected_address ), $expected_units, $min_confirmations );
			case 'tron':
				return $this->verify_tron( $network, $normalized, $expected_address, $expected_units, $min_confirmations );
			case 'solana':
				return $this->verify_solana( $network, $normalized, $expected_address, $expected_units, $min_confirmations );
			case 'ton':
				return $this->verify_ton( $network, $normalized, $expected_address, $expected_units, $min_confirmations );
		}
		return $this->make_result( 'invalid', 0, '0' );
	}

	// ------------------------------------------------------------------
	// EVM
	// ------------------------------------------------------------------

	/**
	 * EVM verification via JSON-RPC receipt logs with endpoint quorum.
	 *
	 * Every endpoint is consulted. A definitive verdict requires at
	 * least two endpoints to agree on the receipt summary AND to pass
	 * the full package together (eth_chainId, transactionHash binding,
	 * canonical blockHash + timestamp, head height, finality tag with
	 * hash coherence). EVERY agreeing pair is evaluated and the best
	 * package wins (effective finality first, then finality tag, then
	 * most confirmations; timestamp and confirmations always come
	 * from that same winning pair), so one endpoint with a lagging
	 * head/finality tag or a partial failure cannot veto a payment
	 * the other two prove. A definitive disagreement from any
	 * endpoint (a different receipt summary, not merely
	 * null/error/lag) blocks the verdict as pending with
	 * dissent=true in the result: unanimity against dissent, the
	 * pair is never a fixed, predictable quorum.
	 * `not_found` requires every endpoint to answer null.
	 *
	 * @param array  $network           Network config.
	 * @param string $txid              Transaction hash with 0x.
	 * @param string $expected_address  Lowercase merchant address.
	 * @param string $expected_units    Expected base units.
	 * @param int    $min_confirmations Minimum confirmations (floor applied).
	 * @return array
	 */
	private function verify_evm( $network, $txid, $expected_address, $expected_units, $min_confirmations ) {
		$rpcs     = $network['rpcs'];
		// Consult known-fast endpoints first (latency learned on this
		// instance); every endpoint is still consulted for dissent,
		// but a known-slow RPC no longer burns the budget first.
		usort(
			$rpcs,
			function ( $a, $b ) {
				$la = isset( $this->endpoint_latency[ $a ] ) ? $this->endpoint_latency[ $a ] : 0.5;
				$lb = isset( $this->endpoint_latency[ $b ] ) ? $this->endpoint_latency[ $b ] : 0.5;
				return $la <=> $lb;
			}
		);
		$required = min( 2, count( $rpcs ) );
		$groups           = array(); // Agreement key => array(summary, urls).
		$nulls            = 0;
		$malformed_dissent = false;

		foreach ( $rpcs as $rpc_url ) {
			if ( ! $this->evm_chain_id_ok( $rpc_url, $network ) ) {
				continue;
			}
			$response = $this->json_rpc_endpoint( $rpc_url, 'eth_getTransactionReceipt', array( $txid ) );
			if ( 'null' === $response['kind'] ) {
				$nulls++;
				continue;
			}
			if ( 'result' !== $response['kind'] ) {
				continue;
			}
			$summary = $this->parse_evm_receipt( $response['value'], $network, $txid, $expected_address );
			if ( null === $summary ) {
				// A removed (reorged) counted log or a non-canonical
				// status encoding is definitive dissent evidence,
				// not noise: it must veto an agreeing pair.
				$raw = $response['value'];
				if ( is_array( $raw ) && isset( $raw['status'] )
					&& in_array( $raw['status'], array( '0x00', '0x01' ), true ) ) {
					$malformed_dissent = true;
				}
				if ( is_array( $raw ) && isset( $raw['logs'] ) && is_array( $raw['logs'] ) ) {
					foreach ( $raw['logs'] as $raw_log ) {
						if ( is_array( $raw_log ) && ! empty( $raw_log['removed'] )
							&& isset( $raw_log['address'] ) && is_string( $raw_log['address'] )
							&& strtolower( $raw_log['address'] ) === strtolower( $network['contract'] )
							&& isset( $raw_log['topics'][0] ) && is_string( $raw_log['topics'][0] )
							&& strtolower( $raw_log['topics'][0] ) === USDTPay_Validator::TRANSFER_TOPIC ) {
							$malformed_dissent = true;
						}
					}
				}
				continue; // Malformed receipt: endpoint does not count.
			}
			$key = $summary['agreement_key'];
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'summary' => $summary,
					'urls'    => array(),
				);
			}
			$groups[ $key ]['urls'][] = $rpc_url;
		}

		$agreeing = null;
		foreach ( $groups as $group ) {
			if ( count( $group['urls'] ) >= $required
				&& ( null === $agreeing || count( $group['urls'] ) > count( $agreeing['urls'] ) ) ) {
				$agreeing = $group;
			}
		}
		if ( null === $agreeing ) {
			if ( $nulls === count( $rpcs ) ) {
				return $this->make_result( 'not_found', 0, '0' );
			}
			foreach ( $groups as $group ) {
				if ( $this->summary_is_exact_payment( $group['summary'], $expected_units ) ) {
					// Seen but uncorroborated: keep waiting, never `ok`.
					return $this->make_result( 'pending_confirmations', 0, $group['summary']['received'], false );
				}
			}
			return $this->make_result( 'unavailable', 0, '0' );
		}

		$summary = $agreeing['summary'];
		if ( $malformed_dissent ) {
			$this->dissent = true;
			return $this->make_result( 'pending_confirmations', 0, $summary['received'], false );
		}
		// Definitive disagreement: another endpoint serves a different
		// receipt for this txid. Null/error is lag, not disagreement.
		foreach ( $groups as $group ) {
			if ( $group['summary']['agreement_key'] !== $summary['agreement_key'] ) {
				$this->dissent = true;
				return $this->make_result( 'pending_confirmations', 0, $summary['received'], false );
			}
		}

		// Evaluate agreeing pairs, fastest endpoints first, so a
		// slow RPC cannot exhaust the budget before the good pair is
		// tried; the best package wins and a definitive package
		// stops the search (its pair already corroborates).
		$urls         = $agreeing['urls'];
		usort(
			$urls,
			function ( $a, $b ) {
				$la = isset( $this->endpoint_latency[ $a ] ) ? $this->endpoint_latency[ $a ] : 0.5;
				$lb = isset( $this->endpoint_latency[ $b ] ) ? $this->endpoint_latency[ $b ] : 0.5;
				return $la <=> $lb;
			}
		);
		$pairs        = array();
		if ( 1 === $required ) {
			foreach ( $urls as $url ) {
				$pairs[] = array( $url );
			}
		} else {
			$count = count( $urls );
			for ( $i = 0; $i < $count; $i++ ) {
				for ( $j = $i + 1; $j < $count; $j++ ) {
					$pairs[] = array( $urls[ $i ], $urls[ $j ] );
				}
			}
		}
		$best         = null;
		$best_pending = null;
		$packages     = array();
		foreach ( $pairs as $pair ) {
			// Every pair is evaluated: a definitive pair must not
			// hide a well-formed dissent (head/timestamp/tag) from
			// the remaining endpoint, whose pair packages use the
			// minimum head and require equal timestamps.
			$package    = $this->evm_package( $pair, $network, $summary );
			$packages[] = $package;
			if ( 'ok' === $package['kind'] ) {
				// Rank: effective finality, then tag, then depth.
				$rank = array(
					( $package['finality_ok'] && $package['confirmations'] >= $min_confirmations ) ? 1 : 0,
					$package['finality_ok'] ? 1 : 0,
					$package['confirmations'],
				);
				if ( null === $best || $rank > $best['rank'] ) {
					$package['rank'] = $rank;
					$best            = $package;
				}
			}
			if ( 'pending' === $package['kind']
				&& ( null === $best_pending || $package['confirmations'] > $best_pending['confirmations'] ) ) {
				$best_pending = $package;
			}
		}
		// Well-formed package dissent vetoes unconditionally: an
		// endpoint serving a different canonical block/timestamp/tag
		// hash is definitive disagreement, not lag, so the agreeing
		// pair proves nothing while it stands (2-of-3 is not proof).
		// Null/error/malformed packages ('fail') never veto.
		$package_timestamps = array();
		$well_formed_dissent = false;
		foreach ( $packages as $package ) {
			if ( 'dissent' === $package['kind'] ) {
				$well_formed_dissent = true;
			}
			if ( 'ok' === $package['kind'] || 'pending' === $package['kind'] ) {
				$package_timestamps[ $package['timestamp'] ] = true;
			}
		}
		if ( $well_formed_dissent || count( $package_timestamps ) > 1 ) {
			$this->dissent      = true;
			$this->corroborated = false;
			$veto_package       = null !== $best ? $best : $best_pending;
			if ( null !== $veto_package ) {
				$this->tx_timestamp = $veto_package['timestamp'];
			}
			return $this->make_result(
				'pending_confirmations',
				null !== $veto_package ? $veto_package['confirmations'] : 0,
				! empty( $summary['failed'] ) ? '0' : $summary['received'],
				false
			);
		}
		if ( null !== $best && $best['finality_ok']
			&& $best['confirmations'] >= $min_confirmations ) {
			foreach ( $packages as $package ) {
				$dissenting = ( 'ok' === $package['kind'] || 'pending' === $package['kind'] )
					&& ( $package['confirmations'] < $min_confirmations
						|| ! $package['finality_ok']
						|| $package['timestamp'] !== $best['timestamp'] );
				if ( $dissenting ) {
					$this->dissent      = true;
					$this->corroborated = false;
					$this->tx_timestamp = $package['timestamp'];
					return $this->make_result(
						'pending_confirmations',
						$package['confirmations'],
						! empty( $summary['failed'] ) ? '0' : $summary['received'],
						false
					);
				}
			}
		}
		// An agreeing pair corroborates the package (a single-RPC
		// network never does); dissent/single-endpoint paths above
		// return before here with corroborated=false.
		$this->corroborated = $required >= 2 && ( null !== $best || null !== $best_pending );
		// Failed summary: pending received is 0 (see judge()), so a
		// 0x0 receipt with an exact log is never claimable pending.
		$pending_received = ! empty( $summary['failed'] ) ? '0' : $summary['received'];
		if ( null !== $best
			&& ( $best['finality_ok'] && $best['confirmations'] >= $min_confirmations ) ) {
			$this->tx_timestamp = $best['timestamp'];
			return $this->judge( $summary, $expected_units, $best['confirmations'], $min_confirmations, $best['finality_ok'] );
		}
		if ( null !== $best_pending
			&& ( null === $best || $best_pending['confirmations'] > $best['confirmations'] ) ) {
			// A pending package (tag unknown) proved more depth than
			// the best ok package: report ITS confirmations with ITS
			// timestamp, never a mixture of two packages.
			$this->tx_timestamp = $best_pending['timestamp'];
			return $this->make_result( 'pending_confirmations', $best_pending['confirmations'], $pending_received, false );
		}
		if ( null !== $best ) {
			$this->tx_timestamp = $best['timestamp'];
			return $this->judge( $summary, $expected_units, $best['confirmations'], $min_confirmations, $best['finality_ok'] );
		}
		if ( null !== $best_pending ) {
			// Receipt + canonical block + head proven, finality tag
			// unknown on every pair: pending, not unavailable.
			$this->tx_timestamp = $best_pending['timestamp'];
			return $this->make_result( 'pending_confirmations', $best_pending['confirmations'], $pending_received, false );
		}
		$this->corroborated = false;
		return $this->make_result( 'unavailable', 0, $summary['received'], false );
	}

	/**
	 * Prove the full package on one agreeing pair: canonical block
	 * binding (number, hash, sane equal timestamp), head height, and
	 * the finality tag with hash coherence between the endpoints.
	 *
	 * @param string[] $pair    Endpoint URLs.
	 * @param array    $network Network config.
	 * @param array    $summary Agreed receipt summary.
	 * @return array kind: ok|pending|fail|dissent (dissent = a
	 *               well-formed package definitively disagrees and
	 *               vetoes any agreeing pair), plus confirmations,
	 *               timestamp and finality_ok when not fail.
	 */
	private function evm_package( $pair, $network, $summary ) {
		$timestamp  = null;
		$head       = null;
		$heads      = array();
		$head_times = array();
		foreach ( $pair as $rpc_url ) {
			$block = $this->evm_block( $rpc_url, '0x' . dechex( $summary['block_number'] ) );
			if ( null === $block ) {
				return array( 'kind' => 'fail' ); // Unavailable/malformed: lag, not dissent.
			}
			if ( $block['number'] !== $summary['block_number']
				|| $block['hash'] !== $summary['block_hash']
				|| $block['timestamp'] > time() + 300 ) {
				// Well-formed block that definitively disagrees with
				// the agreed receipt: dissent, and it vetoes the pair
				// that agrees (unanimity against dissent).
				return array( 'kind' => 'dissent' );
			}
			if ( null === $timestamp ) {
				$timestamp = $block['timestamp'];
			} elseif ( $timestamp !== $block['timestamp'] ) {
				return array( 'kind' => 'dissent' ); // Two well-formed, different timestamps.
			}
			$height = $this->evm_head( $rpc_url );
			if ( null === $height ) {
				return array( 'kind' => 'fail' );
			}
			$heads[ $rpc_url ]      = $height;
			$head_times[ $rpc_url ] = microtime( true );
			$head = null === $head ? $height : min( $head, $height );
		}
		$confirmations = max( 0, $head - $summary['block_number'] );
		$result        = array(
			'kind'          => 'ok',
			'confirmations' => $confirmations,
			'timestamp'     => $timestamp,
			'finality_ok'   => true,
		);
		if ( empty( $network['finality_tag'] ) ) {
			return $result;
		}
		$tag_blocks  = array();
		$insane_urls = array();
		foreach ( $pair as $rpc_url ) {
			$block = $this->evm_block( $rpc_url, $network['finality_tag'] );
			if ( null === $block ) {
				$result['kind']        = 'pending';
				$result['finality_ok'] = false;
				return $result;
			}
			if ( $block['number'] === $summary['block_number']
				&& $block['hash'] !== $summary['block_hash'] ) {
				return array( 'kind' => 'dissent' );
			}
			// Tag sanity: a finality tag cannot be from the future,
			// nor ahead of the same endpoint's head (beyond the
			// per-network tolerance for fast chains, where the head
			// was read seconds before the tag), nor timestamped
			// incoherently against the canonical tx block. An insane
			// tag is discarded, not allowed to inflate finality and
			// not allowed to veto a sane partner tag either: the
			// sane tag decides, provided the insane endpoint serves
			// the same block at the sane tag height (cross-check
			// below). If every tag is insane the pair is pending.
			// Ancestry (parentHash) beyond the equal-height and
			// cross-height hash checks is a documented residual.
			$tolerance = isset( $network['finality_tag_tolerance'] )
				? max( 0, (int) $network['finality_tag_tolerance'] ) : 16;
			$insane = $block['timestamp'] > time() + 300
				|| ( $block['number'] >= $summary['block_number']
					&& $block['timestamp'] < $timestamp )
				|| ( $block['number'] < $summary['block_number']
					&& $block['timestamp'] > $timestamp );
			if ( ! $insane && isset( $heads[ $rpc_url ] )
				&& $block['number'] > $heads[ $rpc_url ] + $tolerance ) {
				// Re-read the head fresh before condemning the tag:
				// on a fast chain it may legitimately have caught up.
				// The fresh head may only advance by the tolerance
				// plus a per-second margin for the time elapsed
				// since the original head read (4 blocks/s covers
				// the fastest supported chain): an endpoint that
				// flips its head by thousands of blocks inside one
				// verification (or an aggregator balancing between
				// wildly disparate nodes) cannot validate its own
				// insane tag. A legitimately stale head simply
				// stays pending until the next retry, when the
				// first head read is already current.
				$fresh   = $this->evm_head( $rpc_url, true );
				$elapsed = isset( $head_times[ $rpc_url ] )
					? max( 0.0, microtime( true ) - $head_times[ $rpc_url ] ) : 0.0;
				$max_jump = $tolerance + 4 + (int) ceil( $elapsed ) * 4;
				if ( null === $fresh || $block['number'] > $fresh + $tolerance
					|| $fresh > $heads[ $rpc_url ] + $max_jump ) {
					$insane = true;
				} else {
					$heads[ $rpc_url ] = $fresh;
					// Confirmations follow the minimum head of the
					// pair, fresh heads included, never the stale
					// minimum from before the re-read.
					$result['confirmations'] = max(
						0,
						min( $heads ) - $summary['block_number']
					);
				}
			}
			if ( $insane ) {
				$insane_urls[] = $rpc_url;
				continue;
			}
			$tag_blocks[ $rpc_url ] = $block;
		}
		if ( array() === $tag_blocks ) {
			$result['kind']        = 'pending';
			$result['finality_ok'] = false;
			return $result;
		}
		$tag_numbers = array_column( $tag_blocks, 'number' );
		$tag_head    = min( $tag_numbers );
		if ( count( $pair ) > 1 && max( $tag_numbers ) !== $tag_head ) {
			// Hash coherence: the endpoint with the higher tag must
			// serve the same block at the lower tag height.
			$lower = null;
			$upper = null;
			foreach ( $tag_blocks as $rpc_url => $block ) {
				if ( $block['number'] === $tag_head && null === $lower ) {
					$lower = $block;
				} else {
					$upper = array( $rpc_url, $block );
				}
			}
			if ( null !== $lower && null !== $upper ) {
				$cross = $this->evm_block( $upper[0], '0x' . dechex( $tag_head ) );
				if ( null === $cross ) {
					$result['kind']        = 'pending';
					$result['finality_ok'] = false;
					return $result;
				}
				if ( $cross['number'] !== $tag_head || $cross['hash'] !== $lower['hash'] ) {
					return array( 'kind' => 'dissent' );
				}
			}
		} elseif ( count( $pair ) > 1 ) {
			$hashes = array_unique( array_column( $tag_blocks, 'hash' ) );
			if ( count( $hashes ) > 1 ) {
				return array( 'kind' => 'dissent' );
			}
		}
		foreach ( $insane_urls as $rpc_url ) {
			// The endpoint with the insane tag must still serve the
			// sane tag block identically, or finality is unproven.
			$lower_block = null;
			foreach ( $tag_blocks as $block ) {
				if ( $block['number'] === $tag_head ) {
					$lower_block = $block;
					break;
				}
			}
			$cross = $this->evm_block( $rpc_url, '0x' . dechex( $tag_head ) );
			if ( null === $cross || null === $lower_block ) {
				$result['kind']        = 'pending';
				$result['finality_ok'] = false;
				return $result;
			}
			if ( $cross['number'] !== $tag_head || $cross['hash'] !== $lower_block['hash'] ) {
				return array( 'kind' => 'dissent' );
			}
		}
		$result['finality_ok'] = $tag_head >= $summary['block_number'];
		return $result;
	}

	/**
	 * Head height from one endpoint (memoized per verify()).
	 *
	 * @param string $rpc_url Endpoint URL.
	 * @param bool   $fresh   Bypass the memo (tag-sanity re-read).
	 * @return int|null
	 */
	private function evm_head( $rpc_url, $fresh = false ) {
		$key = 'head|' . $rpc_url;
		if ( ! $fresh && array_key_exists( $key, $this->evm_call_cache ) ) {
			return $this->evm_call_cache[ $key ];
		}
		$response = $this->json_rpc_endpoint( $rpc_url, 'eth_blockNumber', array() );
		$height   = 'result' === $response['kind'] ? $this->parse_hex_quantity( $response['value'] ) : null;
		if ( null === $height || $height <= 0 ) {
			$height = null;
		}
		// A null produced by the spent deadline is not evidence and
		// must not poison later pairs in this verify(). A fresh
		// re-read never writes the memo either: if its jump is
		// rejected as insane by the caller, later pairs must still
		// see the original head and re-judge the flip, not inherit
		// the flipped height as if it were the first read.
		if ( ! $fresh && ( null !== $height || ! $this->deadline_spent() ) ) {
			$this->evm_call_cache[ $key ] = $height;
		}
		return $height;
	}

	/**
	 * Whether an endpoint reports the network's chain id (cached).
	 *
	 * @param string $rpc_url Endpoint URL.
	 * @param array  $network Network config.
	 * @return bool
	 */
	private function evm_chain_id_ok( $rpc_url, $network ) {
		$cache_key = $rpc_url . '|' . $network['chain_id'];
		if ( isset( $this->chain_id_cache[ $cache_key ]['time'] )
			&& time() - $this->chain_id_cache[ $cache_key ]['time'] < 60 ) {
			return true;
		}
		$response = $this->json_rpc_endpoint( $rpc_url, 'eth_chainId', array() );
		$chain_id = 'result' === $response['kind'] ? $this->parse_hex_quantity( $response['value'] ) : null;
		$ok       = null !== $chain_id && $chain_id === (int) $network['chain_id'];
		// Only cache success, and only for 60 s: a transient failure
		// must not blacklist an endpoint, and an endpoint that flips
		// chain mid-operation must be re-probed, not trusted forever.
		if ( $ok ) {
			$this->chain_id_cache[ $cache_key ] = array( 'time' => time() );
		} else {
			unset( $this->chain_id_cache[ $cache_key ] );
		}
		return $ok;
	}

	/**
	 * Fetch and strictly validate an EVM block header summary.
	 *
	 * @param string $rpc_url Endpoint URL.
	 * @param string $tag     Block tag or hex quantity.
	 * @return array{number:int,hash:string,timestamp:int}|null
	 */
	private function evm_block( $rpc_url, $tag ) {
		$cache_key = 'block|' . $rpc_url . '|' . $tag;
		if ( array_key_exists( $cache_key, $this->evm_call_cache ) ) {
			return $this->evm_call_cache[ $cache_key ];
		}
		$result = $this->evm_block_uncached( $rpc_url, $tag );
		if ( null !== $result || ! $this->deadline_spent() ) {
			$this->evm_call_cache[ $cache_key ] = $result;
		}
		return $result;
	}

	/**
	 * Fetch and strictly validate an EVM block header summary.
	 *
	 * @param string $rpc_url Endpoint URL.
	 * @param string $tag     Block tag or hex quantity.
	 * @return array{number:int,hash:string,timestamp:int}|null
	 */
	private function evm_block_uncached( $rpc_url, $tag ) {
		$response = $this->json_rpc_endpoint( $rpc_url, 'eth_getBlockByNumber', array( $tag, false ) );
		if ( 'result' !== $response['kind'] || ! is_array( $response['value'] ) ) {
			return null;
		}
		$block     = $response['value'];
		$number    = isset( $block['number'] ) ? $this->parse_hex_quantity( $block['number'] ) : null;
		$timestamp = isset( $block['timestamp'] ) ? $this->parse_hex_quantity( $block['timestamp'] ) : null;
		$hash      = isset( $block['hash'] ) && is_string( $block['hash'] ) ? strtolower( $block['hash'] ) : '';
		if ( null === $number || $number <= 0 || null === $timestamp || $timestamp <= 0
			|| 1 !== preg_match( '/^0x[0-9a-f]{64}$/', $hash ) ) {
			return null;
		}
		return array(
			'number'    => $number,
			'hash'      => $hash,
			'timestamp' => $timestamp,
		);
	}

	/**
	 * Strictly validate an EVM receipt and summarize its USDT movement.
	 *
	 * Net accounting: incoming minus outgoing Transfer value for the
	 * merchant inside the same transaction, so in-and-out and
	 * self-transfers net to zero instead of counting as payment.
	 *
	 * Only counted logs (USDT contract + Transfer topic, or a log that
	 * could be one with malformed address/topics) are schema-validated
	 * with full severity. Irrelevant logs from other contracts in the
	 * same contract/batch transaction (anonymous LOG0, large data,
	 * duplicated logIndex) are skipped under a generous total cap, so
	 * they cannot poison an otherwise exact payment; the 1 MB
	 * response cap remains the real CPU/memory bound.
	 *
	 * @param mixed  $receipt          Raw receipt result.
	 * @param array  $network          Network config.
	 * @param string $txid             Requested transaction hash.
	 * @param string $expected_address Lowercase merchant address.
	 * @return array|null Summary, or null when malformed (fail closed).
	 */
	private function parse_evm_receipt( $receipt, $network, $txid, $expected_address ) {
		if ( ! is_array( $receipt ) ) {
			return null;
		}
		$status = isset( $receipt['status'] ) && is_string( $receipt['status'] )
			? strtolower( $receipt['status'] ) : '';
		if ( '0x0' !== $status && '0x1' !== $status ) {
			return null;
		}
		$tx_hash = isset( $receipt['transactionHash'] ) && is_string( $receipt['transactionHash'] )
			? strtolower( $receipt['transactionHash'] ) : '';
		if ( $tx_hash !== $txid ) {
			return null;
		}
		$block_hash = isset( $receipt['blockHash'] ) && is_string( $receipt['blockHash'] )
			? strtolower( $receipt['blockHash'] ) : '';
		if ( 1 !== preg_match( '/^0x[0-9a-f]{64}$/', $block_hash )
			|| str_repeat( '0', 64 ) === substr( $block_hash, 2 ) ) {
			return null;
		}
		$block_number = isset( $receipt['blockNumber'] ) ? $this->parse_hex_quantity( $receipt['blockNumber'] ) : null;
		if ( null === $block_number || $block_number <= 0 ) {
			return null;
		}
		if ( ! isset( $receipt['logs'] ) || ! is_array( $receipt['logs'] )
			|| count( $receipt['logs'] ) > self::MAX_TOTAL_LOGS ) {
			return null;
		}

		$contract  = strtolower( $network['contract'] );
		$incoming  = '0';
		$outgoing  = '0';
		$has_usdt  = false;
		$counted   = 0;
		$log_index = array();
		foreach ( $receipt['logs'] as $log ) {
			if ( ! is_array( $log ) ) {
				continue; // Irrelevant malformed entry; counted logs are strict.
			}
			$address = isset( $log['address'] ) && is_string( $log['address'] )
				? strtolower( $log['address'] ) : '';
			$address_ok = 1 === preg_match( '/^0x[0-9a-f]{40}$/', $address );
			$topics_raw = isset( $log['topics'] ) && is_array( $log['topics'] ) ? $log['topics'] : null;
			$topic0     = null !== $topics_raw && isset( $topics_raw[0] ) && is_string( $topics_raw[0] )
				? strtolower( $topics_raw[0] ) : '';
			$is_transfer_topic = USDTPay_Validator::TRANSFER_TOPIC === $topic0;
			$is_contract       = $address_ok && $address === $contract;
			if ( ! $is_transfer_topic && ! $is_contract ) {
				continue; // Other contract / other event: irrelevant.
			}
			if ( $is_transfer_topic && $address_ok && ! $is_contract ) {
				continue; // Fake-token Transfer: not USDT, never counted.
			}
			if ( $is_contract && null !== $topics_raw && count( $topics_raw ) >= 1
				&& ! $is_transfer_topic
				&& 1 === preg_match( '/^0x[0-9a-f]{64}$/', $topic0 ) ) {
				continue; // Other USDT event (Approval etc.): irrelevant.
			}
			// Counted (or possibly-counted malformed) log: full severity.
			if ( ! $address_ok || ! $is_contract || ! $is_transfer_topic ) {
				return null;
			}
			if ( isset( $log['removed'] ) && false !== $log['removed'] ) {
				return null; // Reorged log: this view is not canonical.
			}
			if ( null === $topics_raw || 3 !== count( $topics_raw ) ) {
				return null;
			}
			$topics = array();
			foreach ( $topics_raw as $topic ) {
				if ( ! is_string( $topic ) || 1 !== preg_match( '/^0x[0-9a-fA-F]{64}$/', $topic ) ) {
					return null;
				}
				$topics[] = strtolower( $topic );
			}
			if ( ! isset( $log['data'] ) || ! is_string( $log['data'] )
				|| 66 !== strlen( $log['data'] )
				|| 1 !== preg_match( '/^0x[0-9a-fA-F]{64}$/', $log['data'] ) ) {
				return null;
			}
			$index = isset( $log['logIndex'] ) ? $this->parse_hex_quantity( $log['logIndex'] ) : null;
			if ( null === $index || isset( $log_index[ $index ] ) ) {
				return null; // Missing or duplicated counted logIndex.
			}
			$log_index[ $index ] = true;
			if ( isset( $log['transactionHash'] )
				&& ( ! is_string( $log['transactionHash'] ) || strtolower( $log['transactionHash'] ) !== $txid ) ) {
				return null;
			}
			if ( isset( $log['blockHash'] )
				&& ( ! is_string( $log['blockHash'] ) || strtolower( $log['blockHash'] ) !== $block_hash ) ) {
				return null;
			}
			if ( isset( $log['blockNumber'] )
				&& $this->parse_hex_quantity( $log['blockNumber'] ) !== $block_number ) {
				return null;
			}
			foreach ( array( $topics[1], $topics[2] ) as $topic ) {
				if ( 1 !== preg_match( '/^0x0{24}[0-9a-f]{40}$/', $topic ) ) {
					return null; // Dirty address padding.
				}
			}
			$value = USDTPay_Validator::hex_to_decimal_string( $log['data'] );
			if ( null === $value ) {
				return null;
			}
			$counted++;
			if ( $counted > self::MAX_LOGS ) {
				return null;
			}
			$has_usdt = true;
			$from     = '0x' . substr( $topics[1], -40 );
			$to       = '0x' . substr( $topics[2], -40 );
			if ( $to === $expected_address && $from !== $expected_address ) {
				$incoming = USDTPay_Validator::decimal_add( $incoming, $value );
			}
			if ( $from === $expected_address && $to !== $expected_address ) {
				$outgoing = USDTPay_Validator::decimal_add( $outgoing, $value );
			}
			// Self-transfer (from === to === merchant) counts neither way.
		}

		$summary           = $this->make_summary( $status, $block_number, $block_hash, $has_usdt, $incoming, $outgoing );
		$summary['failed'] = '0x0' === $status;
		return $summary;
	}

	// ------------------------------------------------------------------
	// TRON
	// ------------------------------------------------------------------

	/**
	 * TRON verification: TronGrid events (paginated, bound to the txid)
	 * cross-checked against the solidified receipt.
	 *
	 * The solidified receipt is the finality gate: once it proves
	 * SUCCESS with the same net movement as the events, a failed or
	 * stale head view cannot block the verdict (confirmations are
	 * reported as at least the 19 floor; a merchant setting above the
	 * floor still needs a head proving the excess). An unsolidified
	 * transaction with events is always pending_confirmations with
	 * the net received amount, whatever the amount/recipient, never
	 * disguised as a network outage and never terminal. Single
	 * provider (TronGrid) is a residual trust assumption; the two
	 * views at least bind each other, including block timestamp.
	 *
	 * @param array  $network           Network config.
	 * @param string $txid              Transaction id without 0x.
	 * @param string $expected_address  Merchant base58 address.
	 * @param string $expected_units    Expected base units.
	 * @param int    $min_confirmations Minimum confirmations (floor applied).
	 * @return array
	 */
	private function verify_tron( $network, $txid, $expected_address, $expected_units, $min_confirmations ) {
		$base = $network['rpcs'][0];
		// Solidity first (one call, the view that settles), events
		// second (up to 50 paginated calls): a slow/many-page events
		// listing can no longer burn the shared budget before the
		// deciding view is even asked -- if events then dies on the
		// budget it is `down` and solidity decides alone, which is
		// the declared semantics. The events cross-check below is
		// unchanged whenever events does answer, including its veto
		// on a solidified FAILED and on a net discrepancy. When the
		// merchant gate exceeds the solidified floor, the head is
		// also read before events so pagination cannot starve it
		// into an eternal pending at the floor.
		$solidity      = $this->tron_solidity_receipt( $base, $txid, $network, $expected_address );
		$confirmations = null;
		if ( $min_confirmations > 19
			&& in_array( $solidity['kind'], array( 'ok', 'failed', 'discrepancy' ), true ) ) {
			$block_number  = 'ok' === $solidity['kind']
				? $solidity['summary']['block_number'] : $solidity['block_number'];
			$confirmations = $this->tron_solid_confirmations( $base, $block_number );
		}
		$events = $this->tron_events( $base, $txid, $network, $expected_address );
		if ( 'error' === $solidity['kind'] ) {
			// Solidity view down: report what events proved (never
			// corroborated, never claimable) instead of losing it.
			$received = 'ok' === $events['kind'] ? $events['summary']['received'] : '0';
			if ( 'ok' === $events['kind'] ) {
				$this->tx_timestamp = $events['summary']['timestamp'];
			}
			return $this->make_result( 'unavailable', 0, $received, false );
		}
		if ( 'error' === $events['kind'] ) {
			// Malformed counted events are discrepancy evidence, not an
			// outage: never classify past them from solidity alone.
			return $this->make_result( 'unavailable', 0, '0' );
		}
		if ( 'discrepancy' === $solidity['kind'] ) {
			// Solidity payload contradicts itself (FAILED with a
			// SUCCESS receipt and/or counted logs): never terminal,
			// never credit. With events proving the movement it is
			// the same needs_review as the events-vs-FAILED veto;
			// without that proof it stays unavailable for retry.
			$this->dissent      = true;
			$this->tx_timestamp = $solidity['timestamp'];
			if ( 'ok' === $events['kind']
				&& ( $events['summary']['has_usdt']
					|| '0' !== $events['summary']['incoming']
					|| '0' !== $events['summary']['outgoing'] ) ) {
				$confirmations = null !== $confirmations ? $confirmations
					: $this->tron_solid_confirmations( $base, $solidity['block_number'] );
				if ( $confirmations < $min_confirmations ) {
					return $this->make_result( 'pending_confirmations', $confirmations, $events['summary']['received'], false );
				}
				return $this->make_result( 'needs_review', $confirmations, $events['summary']['received'], true );
			}
			$received = 'ok' === $events['kind'] ? $events['summary']['received'] : '0';
			return $this->make_result( 'unavailable', 0, $received, false );
		}
		if ( 'down' === $events['kind'] ) {
			// The redundant events view is down / unusable (rate
			// limit, oversized page, cyclic fingerprint, malformed
			// irrelevant rows): the solidified receipt alone decides,
			// with the same strict log decoding. Unsolidified with no
			// events view proves nothing: unavailable, never a
			// fabricated received amount. When both views exist the
			// cross-check below still applies.
			if ( 'unsolidified' === $solidity['kind'] ) {
				return $this->make_result( 'unavailable', 0, '0' );
			}
			$this->corroborated = true; // Solidified: settled by the chain.
			if ( 'failed' === $solidity['kind'] ) {
				// Declared residual: a CLEAN solidified FAILED (no
				// counted logs, no SUCCESS receipt -- an internally
				// inconsistent payload never reaches here, see
				// tron_solidity_receipt) is terminal even when the
				// events view is down: solidity is the settling
				// view and there is no contrary evidence. When
				// events does answer with a USDT movement, the
				// branch below still vetoes this into needs_review.
				$this->tx_timestamp = $solidity['timestamp'];
				$confirmations      = null !== $confirmations ? $confirmations : $this->tron_solid_confirmations( $base, $solidity['block_number'] );
				if ( $confirmations < $min_confirmations ) {
					return $this->make_result( 'pending_confirmations', $confirmations, '0', false );
				}
				return $this->make_result( 'failed', $confirmations, '0', true );
			}
			$solid              = $solidity['summary'];
			$this->tx_timestamp = $solid['timestamp'];
			$confirmations      = null !== $confirmations ? $confirmations : $this->tron_solid_confirmations( $base, $solid['block_number'] );
			return $this->judge( $solid, $expected_units, $confirmations, $min_confirmations, true );
		}
		if ( 'failed' === $solidity['kind'] ) {
			$this->tx_timestamp = $solidity['timestamp'];
			$confirmations      = null !== $confirmations ? $confirmations : $this->tron_solid_confirmations( $base, $solidity['block_number'] );
			if ( 'ok' === $events['kind']
				&& ( $events['summary']['has_usdt']
					|| '0' !== $events['summary']['incoming']
					|| '0' !== $events['summary']['outgoing'] ) ) {
				// Solidified FAILED but events prove a USDT movement:
				// the two views definitively disagree. Never a blind
				// terminal `failed` (and never claimable): pending
				// until the merchant gate, then needs_review with the
				// amount events proved.
				$this->dissent = true;
				if ( $confirmations < $min_confirmations ) {
					return $this->make_result( 'pending_confirmations', $confirmations, $events['summary']['received'], false );
				}
				return $this->make_result( 'needs_review', $confirmations, $events['summary']['received'], true );
			}
			$this->corroborated = true;
			if ( $confirmations < $min_confirmations ) {
				return $this->make_result( 'pending_confirmations', $confirmations, '0', false );
			}
			return $this->make_result( 'failed', $confirmations, '0', true );
		}

		if ( 'empty' === $events['kind'] ) {
			if ( 'unsolidified' === $solidity['kind'] ) {
				return $this->make_result( 'not_found', 0, '0' );
			}
			// Solidified success but no events: only consistent when the
			// receipt itself carries no USDT transfer.
			$solid              = $solidity['summary'];
			$this->tx_timestamp = $solid['timestamp'];
			if ( $solid['has_usdt'] ) {
				$this->dissent = true;
				return $this->make_result( 'unavailable', 0, $solid['received'], false );
			}
			$this->corroborated = true;
			$confirmations      = null !== $confirmations ? $confirmations : $this->tron_solid_confirmations( $base, $solid['block_number'] );
			return $this->judge( $solid, $expected_units, $confirmations, $min_confirmations, true );
		}

		$summary            = $events['summary'];
		$this->tx_timestamp = $summary['timestamp'];

		if ( 'unsolidified' === $solidity['kind'] ) {
			// Single provider, not settled: pending, corroborated=false.
			$head          = $this->tron_head( $base );
			$confirmations = null === $head ? 0 : max( 0, $head - $summary['block_number'] );
			return $this->make_result( 'pending_confirmations', $confirmations, $summary['received'], false );
		}

		$solid = $solidity['summary'];
		if ( $solid['block_number'] !== $summary['block_number']
			|| $solid['timestamp'] !== $summary['timestamp']
			|| $solid['has_usdt'] !== $summary['has_usdt']
			|| $solid['incoming'] !== $summary['incoming']
			|| $solid['outgoing'] !== $summary['outgoing'] ) {
			$this->dissent = true;
			return $this->make_result( 'unavailable', 0, $summary['received'], false );
		}
		// Receipt timestamp is authoritative (already cross-checked).
		$this->tx_timestamp = $solid['timestamp'];
		$this->corroborated = true;
		$confirmations      = null !== $confirmations ? $confirmations : $this->tron_solid_confirmations( $base, $summary['block_number'] );
		return $this->judge( $summary, $expected_units, $confirmations, $min_confirmations, true );
	}

	/**
	 * Confirmations for a solidified TRON block: at least the floor,
	 * more when a fresh head proves it. Head failure never lowers a
	 * solidified verdict below the floor.
	 *
	 * @param string $base         TronGrid base URL.
	 * @param int    $block_number Solidified block number.
	 * @return int
	 */
	private function tron_solid_confirmations( $base, $block_number ) {
		$floor = 19;
		$head  = $this->tron_head( $base );
		if ( null === $head ) {
			return $floor;
		}
		return max( $floor, $head - $block_number );
	}

	/**
	 * Fetch all TronGrid events for a transaction, following fingerprint
	 * pagination, and summarize the USDT movement strictly.
	 *
	 * Fingerprint semantics: presence means another page exists,
	 * absence means the listing is complete, whatever the page size.
	 * `success === false` is an error, event_index must be contiguous
	 * from 0, and every event must bind to the txid/block/timestamp.
	 *
	 * @param string $base             TronGrid base URL.
	 * @param string $txid             Transaction id.
	 * @param array  $network          Network config.
	 * @param string $expected_address Merchant base58 address.
	 * @return array kind: down (transport/cap: solidity may decide
	 *               alone)|error (malformed rows: discrepancy, fail
	 *               closed)|empty|ok, plus summary when ok.
	 */
	private function tron_events( $base, $txid, $network, $expected_address ) {
		$limit       = 200;
		$max_pages   = 50; // 50 x 200 = MAX_TOTAL_LOGS total events.
		$fingerprint = null;
		$seen_prints = array();
		$all_events  = array();
		for ( $page = 0; $page < $max_pages; $page++ ) {
			$url = $base . '/v1/transactions/' . rawurlencode( $txid ) . '/events?limit=' . $limit;
			if ( null !== $fingerprint ) {
				$url .= '&fingerprint=' . rawurlencode( $fingerprint );
			}
			$response = $this->call_transport( $url, null );
			if ( null === $response
				|| ( is_array( $response ) && array_key_exists( 'success', $response )
					&& true !== $response['success'] ) ) {
				return array( 'kind' => 'down' ); // Outage / rate limit envelope.
			}
			if ( ! isset( $response['data'] ) || ! is_array( $response['data'] ) ) {
				// No listing at all: the events view is unusable,
				// not discrepancy evidence -- solidity decides.
				return array( 'kind' => 'down' );
			}
			if ( count( $response['data'] ) > $limit ) {
				// Oversized page: the events view is unusable, but the
				// solidified receipt may still decide (down, not veto).
				return array( 'kind' => 'down' );
			}
			$all_events = array_merge( $all_events, $response['data'] );
			if ( count( $all_events ) > self::MAX_TOTAL_LOGS ) {
				return array( 'kind' => 'down' ); // Cap: solidity logs decide.
			}
			$next = isset( $response['meta']['fingerprint'] ) ? $response['meta']['fingerprint'] : null;
			if ( null === $next || '' === $next ) {
				break; // No fingerprint: listing complete, full page or not.
			}
			if ( ! is_string( $next ) || strlen( $next ) > 512 ) {
				// Malformed fingerprint: the listing is incomplete
				// and cannot be followed, which is an unusable
				// view (down), not evidence about the net.
				return array( 'kind' => 'down' );
			}
			if ( isset( $seen_prints[ $next ] ) || $next === $fingerprint ) {
				// Repeated/cyclic fingerprint (A/B/A...): bounded --
				// stop after the first repeat and let solidity decide
				// instead of paging to the cap.
				return array( 'kind' => 'down' );
			}
			if ( $page === $max_pages - 1 ) {
				return array( 'kind' => 'down' ); // Page cap: solidity decides.
			}
			$seen_prints[ $next ] = true;
			$fingerprint          = $next;
		}

		if ( array() === $all_events ) {
			return array( 'kind' => 'empty' );
		}

		$incoming    = '0';
		$outgoing    = '0';
		$has_usdt    = false;
		$counted     = 0;
		$block       = null;
		$timestamp   = null;
		$event_index = array();
		$down        = false; // Irrelevant-row noise: solidity must decide.
		$index_bad   = false; // An index could not be read at all.
		$index_dup   = false; // A duplicated index downgraded to down.
		foreach ( $all_events as $event ) {
			// Classify first: a row that clearly cannot be a USDT
			// Transfer (other event name, or Transfer of another
			// readable contract) is irrelevant; its malformed binding
			// must not veto a solidified verdict. A row with neither
			// a readable name nor a readable contract (null/string
			// row, garbage fields) also cannot be a decodable USDT
			// Transfer: it is noise (down, solidity decides), not a
			// veto. A row that could be a disguised USDT Transfer
			// (Transfer name with unreadable contract, or USDT
			// contract with unreadable name) stays strict (error).
			// Counted rows are always strict.
			$name     = is_array( $event ) && isset( $event['event_name'] ) && is_string( $event['event_name'] )
				? $event['event_name'] : null;
			$contract = is_array( $event ) && isset( $event['contract_address'] ) && is_string( $event['contract_address'] )
				? USDTPay_Validator::tron_address_normalize( $event['contract_address'] ) : '';
			$is_counted = 'Transfer' === $name && $contract === $network['contract'];
			$irrelevant = ( null !== $name && 'Transfer' !== $name )
				|| ( '' !== $contract && $contract !== $network['contract'] )
				|| ( null === $name && '' === $contract );
			if ( ! $is_counted && ! $irrelevant ) {
				return array( 'kind' => 'error' ); // Could be disguised USDT.
			}
			$binding_ok = is_array( $event )
				&& isset( $event['transaction_id'] ) && is_string( $event['transaction_id'] )
				&& $txid === strtolower( $event['transaction_id'] )
				&& isset( $event['block_number'] ) && is_int( $event['block_number'] )
				&& $event['block_number'] > 0
				&& isset( $event['block_timestamp'] ) && is_int( $event['block_timestamp'] )
				&& $event['block_timestamp'] > 0
				&& $event['block_timestamp'] <= ( time() + 300 ) * 1000;
			$index_ok = is_array( $event ) && isset( $event['event_index'] )
				&& is_int( $event['event_index'] ) && $event['event_index'] >= 0;
			if ( $index_ok ) {
				if ( isset( $event_index[ $event['event_index'] ] ) ) {
					// Duplicate index (pagination overlap): only two
					// DISTINCT counted rows sharing an index are
					// structural discrepancy (error) -- the net
					// cannot be judged. A duplicate involving an
					// irrelevant/garbage row, or an identical repeat,
					// cannot hide a Transfer from solidity: the
					// events view is unusable (down) and solidity
					// decides. The repeated row is skipped, never
					// double-counted.
					$prior = $event_index[ $event['event_index'] ];
					if ( $prior['counted'] && $is_counted
						&& $prior['hash'] !== hash( 'sha256', serialize( $event ) ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- hashing only, never unserialized.
						return array( 'kind' => 'error' );
					}
					$down      = true;
					$index_dup = true;
					continue;
				}
				$event_index[ $event['event_index'] ] = array(
					'counted' => $is_counted,
					'hash'    => hash( 'sha256', serialize( $event ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- hashing only, never unserialized.
				);
			} else {
				$index_bad = true;
			}
			if ( $irrelevant ) {
				if ( ! $binding_ok || ! $index_ok ) {
					$down = true; // Noise row: events view unusable.
					continue;
				}
				if ( null === $block ) {
					$block     = $event['block_number'];
					$timestamp = intdiv( $event['block_timestamp'], 1000 );
				} elseif ( $block !== $event['block_number']
					|| $timestamp !== intdiv( $event['block_timestamp'], 1000 ) ) {
					$down = true; // Irrelevant row from another block.
				}
				continue;
			}
			// Counted row: full severity.
			if ( ! $binding_ok || ! $index_ok ) {
				return array( 'kind' => 'error' );
			}
			if ( null === $block ) {
				$block     = $event['block_number'];
				$timestamp = intdiv( $event['block_timestamp'], 1000 );
			} elseif ( $block !== $event['block_number']
				|| $timestamp !== intdiv( $event['block_timestamp'], 1000 ) ) {
				// Counted rows disagreeing on block/timestamp with an
				// earlier (possibly irrelevant) row: if only irrelevant
				// rows set the block, adopt the counted one and let
				// solidity decide; counted-vs-counted is an error.
				if ( 0 === $counted && ! $has_usdt ) {
					$down      = true;
					$block     = $event['block_number'];
					$timestamp = intdiv( $event['block_timestamp'], 1000 );
				} else {
					return array( 'kind' => 'error' );
				}
			}
			$result = isset( $event['result'] ) && is_array( $event['result'] ) ? $event['result'] : null;
			if ( null === $result || ! isset( $result['from'], $result['to'], $result['value'] ) ) {
				return array( 'kind' => 'error' );
			}
			// TronGrid serves event addresses as 0x + 40 hex (no 41
			// prefix); verified against mainnet 2026-12-21. Convert
			// that exact shape here only -- the merchant-address
			// validator keeps rejecting bare EVM addresses.
			$tron_event_address = static function ( $value ) {
				if ( is_string( $value ) && 1 === preg_match( '/^0x[0-9a-fA-F]{40}$/', trim( $value ) ) ) {
					$value = '41' . substr( trim( $value ), 2 );
				}
				return USDTPay_Validator::tron_address_normalize( is_string( $value ) ? $value : '' );
			};
			$from  = $tron_event_address( $result['from'] );
			$to    = $tron_event_address( $result['to'] );
			$value = is_string( $result['value'] ) || is_int( $result['value'] ) ? (string) $result['value'] : '';
			if ( '' === $from || '' === $to
				|| strlen( $value ) > self::MAX_DIGITS || 1 !== preg_match( '/^\d+$/', $value ) ) {
				return array( 'kind' => 'error' );
			}
			$counted++;
			if ( $counted > self::MAX_LOGS ) {
				// Counted cap stays error (declared residual for
				// batch txs): a real tx this large also exceeds the
				// solidity log cap, so a matching net here would be
				// provider inconsistency, not noise.
				return array( 'kind' => 'error' );
			}
			$has_usdt = true;
			if ( $to === $expected_address && $from !== $expected_address ) {
				$incoming = USDTPay_Validator::decimal_add( $incoming, $value );
			}
			if ( $from === $expected_address && $to !== $expected_address ) {
				$outgoing = USDTPay_Validator::decimal_add( $outgoing, $value );
			}
		}
		// No gaps among readable indices: unique, non-negative and
		// covering 0..n-1 exactly, otherwise an event is missing from
		// the sum. A gap is structural (error) even when irrelevant
		// noise is present; only an unreadable index, or a duplicate
		// already downgraded to down above, skips this check,
		// because completeness then cannot be judged at all and
		// solidity is the deciding view.
		if ( ! $index_bad && ! $index_dup
			&& ( count( $event_index ) !== count( $all_events )
				|| ( array() !== $event_index
					&& max( array_keys( $event_index ) ) !== count( $all_events ) - 1 ) ) ) {
			return array( 'kind' => 'error' );
		}
		if ( $down || $index_bad || null === $block ) {
			return array( 'kind' => 'down' );
		}

		$summary              = $this->make_summary( '0x1', $block, '', $has_usdt, $incoming, $outgoing );
		$summary['timestamp'] = $timestamp;
		return array(
			'kind'    => 'ok',
			'summary' => $summary,
		);
	}

	/**
	 * Fetch the solidified TRON receipt and decode its Transfer logs.
	 *
	 * A non-contract transaction (plain TRX transfer, freeze, ...) has
	 * a receipt without receipt.result and no logs: that classifies
	 * as success-without-USDT, and a top-level result=FAILED classifies
	 * as failed, instead of unavailable forever. Logs or a
	 * contractResult without an execution result stay fail-closed.
	 * Only counted USDT Transfer logs are strict; irrelevant logs are
	 * skipped under a total cap, as on EVM.
	 *
	 * @param string $base             TronGrid base URL.
	 * @param string $txid             Transaction id.
	 * @param array  $network          Network config.
	 * @param string $expected_address Merchant base58 address.
	 * @return array kind: error|unsolidified|failed|discrepancy|ok,
	 *               plus summary/timestamp/block_number as applicable.
	 */
	private function tron_solidity_receipt( $base, $txid, $network, $expected_address ) {
		$response = $this->call_transport(
			$base . '/walletsolidity/gettransactioninfobyid',
			array( 'value' => $txid )
		);
		if ( null === $response ) {
			return array( 'kind' => 'error' );
		}
		if ( array() === $response ) {
			return array( 'kind' => 'unsolidified' ); // Not solidified yet (or unknown).
		}
		if ( ! isset( $response['id'] ) || ! is_string( $response['id'] )
			|| $txid !== strtolower( $response['id'] )
			|| ! isset( $response['blockNumber'] ) || ! is_int( $response['blockNumber'] )
			|| $response['blockNumber'] <= 0
			|| ! isset( $response['blockTimeStamp'] ) || ! is_int( $response['blockTimeStamp'] )
			|| $response['blockTimeStamp'] <= 0
			|| $response['blockTimeStamp'] > ( time() + 300 ) * 1000
			|| ( isset( $response['receipt'] ) && ! is_array( $response['receipt'] ) )
			|| ( isset( $response['result'] ) && ! is_string( $response['result'] ) )
			|| ( isset( $response['log'] ) && ! is_array( $response['log'] ) )
			|| ( isset( $response['contractResult'] ) && ! is_array( $response['contractResult'] ) ) ) {
			return array( 'kind' => 'error' );
		}
		$timestamp   = intdiv( $response['blockTimeStamp'], 1000 );
		$logs        = isset( $response['log'] ) ? $response['log'] : array();
		$receipt     = isset( $response['receipt'] ) ? $response['receipt'] : array();
		$exec_result = isset( $receipt['result'] ) ? $receipt['result'] : null;
		if ( null !== $exec_result && ! is_string( $exec_result ) ) {
			return array( 'kind' => 'error' );
		}
		// A FAILED claim is not classified until its own payload has
		// been decoded below: top-level result=FAILED together with
		// receipt.result=SUCCESS, or any counted USDT log under a
		// failed execution, is an internally inconsistent payload
		// (a revert leaves no Transfer logs) and must never become
		// a terminal `failed` -- it is discrepancy evidence (error,
		// so verify_tron reports unavailable/needs-review territory
		// with the events amount, never credit and never terminal).
		$failed_claim = ( isset( $response['result'] ) && 'FAILED' === $response['result'] )
			|| ( null !== $exec_result && 'SUCCESS' !== $exec_result );
		if ( null === $exec_result && ! $failed_claim
			&& ( array() !== $logs
				|| ( isset( $response['contractResult'] ) && array() !== $response['contractResult'] ) ) ) {
			// Contract execution evidence without its result: fail closed.
			return array( 'kind' => 'error' );
		}
		if ( count( $logs ) > self::MAX_TOTAL_LOGS ) {
			return array( 'kind' => 'error' );
		}
		$contract_hex = substr( USDTPay_Validator::tron_address_to_hex( $network['contract'] ), 2 );
		$topic        = substr( USDTPay_Validator::TRANSFER_TOPIC, 2 );
		$incoming     = '0';
		$outgoing     = '0';
		$has_usdt     = false;
		$counted      = 0;
		foreach ( $logs as $log ) {
			if ( ! is_array( $log )
				|| ! isset( $log['address'] ) || ! is_string( $log['address'] )
				|| ! isset( $log['topics'] ) || ! is_array( $log['topics'] )
				|| array() === $log['topics'] ) {
				// A mangled log could hide an outgoing Transfer;
				// with events down solidity decides alone, so a
				// garbage log is discrepancy evidence, never skipped.
				return array( 'kind' => 'error' );
			}
			$address = isset( $log['address'] ) && is_string( $log['address'] )
				? strtolower( $log['address'] ) : '';
			$address = preg_replace( '/^0x/', '', $address );
			if ( 42 === strlen( $address ) && '41' === substr( $address, 0, 2 ) ) {
				$address = substr( $address, 2 );
			}
			$address_ok = 1 === preg_match( '/^[0-9a-f]{40}$/', $address );
			$topics_raw = isset( $log['topics'] ) && is_array( $log['topics'] ) ? $log['topics'] : null;
			$topic0     = null !== $topics_raw && isset( $topics_raw[0] ) && is_string( $topics_raw[0] )
				? strtolower( $topics_raw[0] ) : '';
			$is_transfer_topic = $topic === $topic0;
			$is_contract       = $address_ok && $address === $contract_hex;
			if ( ! $is_transfer_topic && ! $is_contract ) {
				continue;
			}
			if ( $is_transfer_topic && $address_ok && ! $is_contract ) {
				continue; // Fake-token Transfer.
			}
			if ( $is_contract && null !== $topics_raw && count( $topics_raw ) >= 1
				&& ! $is_transfer_topic
				&& 1 === preg_match( '/^[0-9a-f]{64}$/', $topic0 ) ) {
				continue; // Other USDT event.
			}
			if ( ! $address_ok || ! $is_contract || ! $is_transfer_topic
				|| null === $topics_raw || 3 !== count( $topics_raw )
				|| ! isset( $log['data'] ) || ! is_string( $log['data'] )
				|| 64 !== strlen( $log['data'] )
				|| 1 !== preg_match( '/^[0-9a-fA-F]{64}$/', $log['data'] ) ) {
				return array( 'kind' => 'error' );
			}
			$topics = array();
			foreach ( $topics_raw as $entry ) {
				if ( ! is_string( $entry ) || 1 !== preg_match( '/^[0-9a-fA-F]{64}$/', $entry ) ) {
					return array( 'kind' => 'error' );
				}
				$topics[] = strtolower( $entry );
			}
			foreach ( array( $topics[1], $topics[2] ) as $entry ) {
				if ( 1 !== preg_match( '/^0{24}[0-9a-f]{40}$/', $entry ) ) {
					return array( 'kind' => 'error' );
				}
			}
			$from  = USDTPay_Validator::tron_address_normalize( '41' . substr( $topics[1], -40 ) );
			$to    = USDTPay_Validator::tron_address_normalize( '41' . substr( $topics[2], -40 ) );
			$value = USDTPay_Validator::hex_to_decimal_string( $log['data'] );
			if ( '' === $from || '' === $to || null === $value ) {
				return array( 'kind' => 'error' );
			}
			$counted++;
			if ( $counted > self::MAX_LOGS ) {
				return array( 'kind' => 'error' );
			}
			$has_usdt = true;
			if ( $to === $expected_address && $from !== $expected_address ) {
				$incoming = USDTPay_Validator::decimal_add( $incoming, $value );
			}
			if ( $from === $expected_address && $to !== $expected_address ) {
				$outgoing = USDTPay_Validator::decimal_add( $outgoing, $value );
			}
		}
		if ( $failed_claim ) {
			if ( 'SUCCESS' === $exec_result || $has_usdt
				|| ( isset( $response['result'] ) && 'FAILED' !== $response['result'] ) ) {
				// Self-contradicting payload: discrepancy, never
				// terminal and never credit. verify_tron maps it to
				// needs_review when events prove the movement and
				// unavailable otherwise.
				return array(
					'kind'         => 'discrepancy',
					'timestamp'    => $timestamp,
					'block_number' => $response['blockNumber'],
				);
			}
			return array(
				'kind'         => 'failed',
				'timestamp'    => $timestamp,
				'block_number' => $response['blockNumber'],
			);
		}
		$summary              = $this->make_summary( '0x1', $response['blockNumber'], '', $has_usdt, $incoming, $outgoing );
		$summary['timestamp'] = $timestamp;
		return array(
			'kind'    => 'ok',
			'summary' => $summary,
		);
	}

	/**
	 * Current TRON head block number, strictly validated, cached for a
	 * few seconds per instance so a batch does not repeat getnowblock.
	 *
	 * @param string $base TronGrid base URL.
	 * @return int|null
	 */
	private function tron_head( $base ) {
		if ( isset( $this->tron_head_cache[ $base ] )
			&& time() - $this->tron_head_cache[ $base ]['time'] < 5 ) {
			return $this->tron_head_cache[ $base ]['value'];
		}
		$response = $this->call_transport( $base . '/wallet/getnowblock', array() );
		if ( null === $response
			|| ! isset( $response['block_header']['raw_data']['number'] )
			|| ! is_int( $response['block_header']['raw_data']['number'] )
			|| $response['block_header']['raw_data']['number'] <= 0 ) {
			return null;
		}
		$value                          = $response['block_header']['raw_data']['number'];
		$this->tron_head_cache[ $base ] = array(
			'time'  => time(),
			'value' => $value,
		);
		return $value;
	}

	// ------------------------------------------------------------------
	// Solana
	// ------------------------------------------------------------------

	/**
	 * Solana verification via finalized token balance delta.
	 *
	 * Every endpoint is consulted; both must agree on the summary
	 * (slot, blockTime, error state, delta) before any definitive
	 * verdict, and a definitive disagreement is pending, never a
	 * verdict from one side. `not_found` requires null from every
	 * endpoint at finalized commitment. The delta is taken on the
	 * merchant Associated Token Account derived from (owner, mint)
	 * under the classic SPL Token program with 6 decimals. Another
	 * merchant USDT account in the same tx does not poison the
	 * verdict when it does not decrease; if it does decrease, the
	 * payment is needs_review (an outflow must not net silently
	 * against the payment, nor be retried as an RPC outage).
	 * getSlot only needs one of the agreeing endpoints.
	 *
	 * @param array  $network           Network config.
	 * @param string $signature         Transaction signature (base58).
	 * @param string $expected_address  Merchant owner address.
	 * @param string $expected_units    Expected base units.
	 * @param int    $min_confirmations Minimum slot distance (floor applied).
	 * @return array
	 */
	private function verify_solana( $network, $signature, $expected_address, $expected_units, $min_confirmations ) {
		$rpcs     = $network['rpcs'];
		$required = min( 2, count( $rpcs ) );
		$ata      = USDTPay_Validator::solana_ata_address( $expected_address, $network['contract'] );
		if ( '' === $ata ) {
			// Includes 32-bit PHP, where PDA derivation cannot run:
			// Solana verification fails closed, never guesses an ATA.
			return $this->make_result( 'unavailable', 0, '0' );
		}
		$groups      = array();
		$nulls       = 0;
		$unsupported = 0;
		foreach ( $rpcs as $rpc_url ) {
			$response = $this->json_rpc_endpoint(
				$rpc_url,
				'getTransaction',
				array(
					$signature,
					array(
						'encoding'                       => 'jsonParsed',
						'commitment'                     => 'finalized',
						'maxSupportedTransactionVersion' => 1,
					),
				)
			);
			if ( 'null' === $response['kind'] ) {
				$nulls++;
				continue;
			}
			if ( 'result' !== $response['kind'] ) {
				if ( isset( $response['code'] ) && -32015 === $response['code'] ) {
					$unsupported++; // Transaction version not supported.
				}
				continue;
			}
			$summary = $this->parse_solana_tx( $response['value'], $network, $signature, $expected_address, $ata );
			if ( null === $summary ) {
				continue;
			}
			$key = $summary['agreement_key'];
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'summary' => $summary,
					'urls'    => array(),
				);
			}
			$groups[ $key ]['urls'][] = $rpc_url;
		}

		$agreeing = null;
		foreach ( $groups as $group ) {
			if ( count( $group['urls'] ) >= $required ) {
				$agreeing = $group;
				break;
			}
		}
		if ( null === $agreeing ) {
			if ( $nulls === count( $rpcs ) ) {
				return $this->make_result( 'not_found', 0, '0' );
			}
			if ( $unsupported >= $required && $required >= 2 ) {
				// Both endpoints refuse the tx version: distinguishable
				// from an outage, for manual reconciliation.
				$this->corroborated = true;
				return $this->make_result( 'needs_review', 0, '0', false );
			}
			foreach ( $groups as $group ) {
				if ( $this->summary_is_exact_payment( $group['summary'], $expected_units )
					|| ( $group['summary']['has_usdt'] && '0' !== $group['summary']['received'] ) ) {
					return $this->make_result( 'pending_confirmations', 0, $group['summary']['received'], false );
				}
			}
			return $this->make_result( 'unavailable', 0, '0' );
		}
		$summary = $agreeing['summary'];
		foreach ( $groups as $group ) {
			if ( $group['summary']['agreement_key'] !== $summary['agreement_key'] ) {
				$this->dissent = true;
				return $this->make_result( 'pending_confirmations', 0, $summary['received'], false );
			}
		}
		$this->tx_timestamp = $summary['timestamp'];
		// Two endpoints agreed on the summary with no dissent.
		$this->corroborated = $required >= 2;

		$head       = null;
		$head_count = 0;
		foreach ( $agreeing['urls'] as $rpc_url ) {
			$response = $this->json_rpc_endpoint(
				$rpc_url,
				'getSlot',
				array( array( 'commitment' => 'finalized' ) )
			);
			$slot     = 'result' === $response['kind'] && is_int( $response['value'] ) ? $response['value'] : null;
			if ( null === $slot || $slot <= 0 ) {
				continue; // One agreeing endpoint's head is enough.
			}
			$head = null === $head ? $slot : min( $head, $slot );
			$head_count++;
		}
		if ( null === $head ) {
			return $this->make_result( 'unavailable', 0, $summary['received'], false );
		}
		$confirmations = max( 0, $head - $summary['block_number'] );
		if ( $required >= 2 && $head_count < 2 ) {
			// One endpoint's getSlot alone cannot prove a merchant
			// gate above the finalized floor: cap at 1 so an
			// inflated single head never satisfies min > 1.
			$confirmations = min( $confirmations, 1 );
		}
		return $this->judge( $summary, $expected_units, $confirmations, $min_confirmations, true );
	}

	/**
	 * Strictly validate a Solana getTransaction result and summarize it.
	 *
	 * blockTime may legitimately be null (archival history); it is
	 * then part of the agreement key as an explicit null and
	 * tx_timestamp stays null (a not_before context then fails closed
	 * to needs_review, since the bound cannot be proven).
	 *
	 * @param mixed  $tx               Raw result.
	 * @param array  $network          Network config.
	 * @param string $signature        Requested signature.
	 * @param string $expected_address Merchant owner address.
	 * @param string $ata              Derived merchant ATA address.
	 * @return array|null Summary, or null when malformed.
	 */
	private function parse_solana_tx( $tx, $network, $signature, $expected_address, $ata ) {
		if ( ! is_array( $tx )
			|| ! isset( $tx['slot'] ) || ! is_int( $tx['slot'] ) || $tx['slot'] <= 0
			|| ! array_key_exists( 'blockTime', $tx )
			|| ( null !== $tx['blockTime']
				&& ( ! is_int( $tx['blockTime'] ) || $tx['blockTime'] <= 0
					|| $tx['blockTime'] > time() + 300 ) )
			|| ! isset( $tx['meta'] ) || ! is_array( $tx['meta'] )
			|| ! array_key_exists( 'err', $tx['meta'] )
			|| ! isset( $tx['transaction'] ) || ! is_array( $tx['transaction'] ) ) {
			return null;
		}
		$meta        = $tx['meta'];
		$transaction = $tx['transaction'];
		if ( ! isset( $transaction['signatures'] ) || ! is_array( $transaction['signatures'] )
			|| count( $transaction['signatures'] ) < 1 || count( $transaction['signatures'] ) > 16
			|| ! isset( $transaction['message'] ) || ! is_array( $transaction['message'] )
			|| ! isset( $transaction['message']['accountKeys'] )
			|| ! is_array( $transaction['message']['accountKeys'] )
			|| count( $transaction['message']['accountKeys'] ) < 1
			|| count( $transaction['message']['accountKeys'] ) > 256 ) {
			return null;
		}
		foreach ( $transaction['signatures'] as $entry ) {
			if ( ! is_string( $entry ) || strlen( $entry ) > 88
				|| '' === USDTPay_Validator::normalize_txid( $entry, 'solana' ) ) {
				return null;
			}
		}
		// The identity of a Solana transaction is its first signature; a
		// secondary signature must not claim the same payment.
		if ( $transaction['signatures'][0] !== $signature ) {
			return null;
		}
		// We request maxSupportedTransactionVersion=1: a response
		// claiming any other version is incoherent, never ok.
		if ( isset( $tx['version'] )
			&& ! in_array( $tx['version'], array( 'legacy', 0, 1 ), true ) ) {
			return null;
		}
		$keys          = array();
		$keys_writable = array();
		$merged_alt    = false;
		foreach ( $transaction['message']['accountKeys'] as $entry ) {
			$pubkey = is_array( $entry ) && isset( $entry['pubkey'] ) ? $entry['pubkey'] : $entry;
			if ( is_array( $entry ) && isset( $entry['source'] ) ) {
				if ( 'lookupTable' === $entry['source'] ) {
					// Provider already merged ALT keys into
					// accountKeys (jsonParsed form): loadedAddresses
					// would duplicate them and shift indices.
					$merged_alt = true;
				} elseif ( 'static' !== $entry['source'] && 'transaction' !== $entry['source'] ) {
					// Real jsonParsed RPCs label static keys 'transaction'
					// (verified mainnet 2026-12-21); 'static' kept for
					// providers/fixtures that use it.
					return null;
				}
			}
			if ( ! is_string( $pubkey ) || ! USDTPay_Validator::is_solana_address( $pubkey ) ) {
				// The System Program key is a legitimate account key but
				// is_solana_address rejects the all-zero key as a wallet.
				if ( USDTPay_Validator::SOLANA_SYSTEM_PROGRAM !== $pubkey ) {
					return null;
				}
			}
			$keys[]          = $pubkey;
			$keys_writable[] = is_array( $entry ) && isset( $entry['writable'] )
				? (bool) $entry['writable'] : true;
			if ( is_array( $entry ) && isset( $entry['writable'] )
				&& ! is_bool( $entry['writable'] ) ) {
				return null;
			}
		}
		if ( isset( $meta['loadedAddresses'] ) ) {
			if ( ! is_array( $meta['loadedAddresses'] )
				|| ! isset( $meta['loadedAddresses']['writable'] )
				|| ! isset( $meta['loadedAddresses']['readonly'] ) ) {
				return null; // Both buckets, or indices would shift.
			}
			if ( ( array() !== $meta['loadedAddresses']['writable']
					|| array() !== $meta['loadedAddresses']['readonly'] )
				&& ( ! isset( $tx['version'] ) || 0 !== $tx['version'] ) ) {
				return null; // Only v0 transactions load ALT addresses.
			}
			foreach ( array( 'writable', 'readonly' ) as $bucket ) {
				if ( ! is_array( $meta['loadedAddresses'][ $bucket ] )
					|| count( $meta['loadedAddresses'][ $bucket ] ) > 256 ) {
					return null;
				}
				foreach ( $meta['loadedAddresses'][ $bucket ] as $pubkey ) {
					if ( ! is_string( $pubkey )
						|| ( ! USDTPay_Validator::is_solana_address( $pubkey )
							&& USDTPay_Validator::SOLANA_SYSTEM_PROGRAM !== $pubkey ) ) {
						return null;
					}
					if ( ! $merged_alt ) {
						$keys[]          = $pubkey;
						$keys_writable[] = 'writable' === $bucket;
					} elseif ( ! in_array( $pubkey, $keys, true ) ) {
						// Merged form claims loadedAddresses repeats
						// keys already in accountKeys; a loaded key
						// absent there is an inconsistent (partially
						// merged) response and the balance indices
						// cannot be trusted: malformed, unavailable.
						// Subset only -- no count equality, since
						// readonly/writable buckets need not mirror
						// the lookupTable entries 1:1.
						return null;
					}
					if ( $merged_alt && 'readonly' === $bucket ) {
						$loaded_index = array_search( $pubkey, $keys, true );
						if ( false !== $loaded_index ) {
							$keys_writable[ $loaded_index ] = false;
						}
					}
					// Merged form: never append loadedAddresses
					// (duplicates would shift pre/postTokenBalances
					// indices). A duplicate inside accountKeys
					// itself still fails below.
				}
			}
			if ( count( $keys ) > 512 ) {
				return null;
			}
		}
		if ( count( $keys ) !== count( array_unique( $keys ) ) ) {
			return null; // Duplicated account keys shift balance indices.
		}
		if ( ! isset( $meta['preTokenBalances'], $meta['postTokenBalances'] )
			|| ! is_array( $meta['preTokenBalances'] ) || ! is_array( $meta['postTokenBalances'] )
			|| count( $meta['preTokenBalances'] ) > 256 || count( $meta['postTokenBalances'] ) > 256 ) {
			return null;
		}

		$pre  = $this->solana_token_balances( $meta['preTokenBalances'], $network, count( $keys ) );
		$post = $this->solana_token_balances( $meta['postTokenBalances'], $network, count( $keys ) );
		if ( null === $pre || null === $post ) {
			return null;
		}
		// Identity pre/post: the same accountIndex must be the same
		// account (mint, owner, program, decimals) on both sides.
		foreach ( $pre as $index => $entry ) {
			if ( isset( $post[ $index ] )
				&& ( $post[ $index ]['mint'] !== $entry['mint']
					|| $post[ $index ]['owner'] !== $entry['owner']
					|| $post[ $index ]['program'] !== $entry['program']
					|| $post[ $index ]['decimals'] !== $entry['decimals'] ) ) {
				return null;
			}
		}

		// A readonly account cannot change token balance on-chain:
		// any delta at a readonly index is a fabricated response.
		foreach ( array_unique( array_merge( array_keys( $pre ), array_keys( $post ) ) ) as $index ) {
			if ( isset( $keys_writable[ $index ] ) && ! $keys_writable[ $index ] ) {
				$before = isset( $pre[ $index ] ) ? $pre[ $index ]['amount'] : '0';
				$after  = isset( $post[ $index ] ) ? $post[ $index ]['amount'] : '0';
				if ( $before !== $after ) {
					return null;
				}
			}
		}

		$ata_index = array_search( $ata, $keys, true );
		$has_usdt  = false;
		$review    = false;
		foreach ( array( $pre, $post ) as $balances ) {
			foreach ( $balances as $index => $entry ) {
				if ( $entry['mint'] === $network['contract'] ) {
					$has_usdt = true;
				}
				if ( false !== $ata_index && $index === $ata_index
					&& $entry['mint'] === $network['contract']
					&& $entry['owner'] !== $expected_address ) {
					// A USDT balance at the derived ATA under a foreign
					// owner is a fabricated response. A different mint
					// at that index is simply not USDT (no_usdt).
					return null;
				}
			}
		}
		// Other merchant USDT accounts: an outflow there must not net
		// silently against the ATA payment (needs_review); no change
		// or an inflow does not poison the verdict.
		$other_indices = array();
		foreach ( array( $pre, $post ) as $balances ) {
			foreach ( $balances as $index => $entry ) {
				if ( $entry['mint'] === $network['contract']
					&& $entry['owner'] === $expected_address
					&& $index !== $ata_index ) {
					$other_indices[ $index ] = true;
				}
			}
		}
		$other_inflow = false;
		foreach ( array_keys( $other_indices ) as $index ) {
			$before = isset( $pre[ $index ] ) ? $pre[ $index ]['amount'] : '0';
			$after  = isset( $post[ $index ] ) ? $post[ $index ]['amount'] : '0';
			if ( USDTPay_Validator::decimal_compare( $after, $before ) < 0 ) {
				$review = true;
			} elseif ( USDTPay_Validator::decimal_compare( $after, $before ) > 0 ) {
				$other_inflow = true;
			}
		}

		$incoming = '0';
		$outgoing = '0';
		// The delta counts only when every existing pre/post entry at
		// the ATA index is the USDT mint under the merchant owner. A
		// different mint there (fabricated RPC; on-chain that PDA can
		// only hold USDT) contributes nothing, so its delta can never
		// pose as USDT because another entry set has_usdt.
		$ata_is_usdt = true;
		if ( false !== $ata_index ) {
			foreach ( array( $pre, $post ) as $balances ) {
				if ( isset( $balances[ $ata_index ] )
					&& ( $balances[ $ata_index ]['mint'] !== $network['contract']
						|| $balances[ $ata_index ]['owner'] !== $expected_address ) ) {
					$ata_is_usdt = false;
				}
			}
		}
		if ( $ata_is_usdt && false !== $ata_index
			&& ( isset( $pre[ $ata_index ] ) || isset( $post[ $ata_index ] ) ) ) {
			$before = isset( $pre[ $ata_index ] ) ? $pre[ $ata_index ]['amount'] : '0';
			// Absent from post = account closed in this tx: balance 0.
			$after = isset( $post[ $ata_index ] ) ? $post[ $ata_index ]['amount'] : '0';
			$delta = USDTPay_Validator::decimal_subtract_signed( $after, $before );
			if ( '-' === substr( $delta, 0, 1 ) ) {
				$outgoing = substr( $delta, 1 );
			} else {
				$incoming = $delta;
			}
		}

		if ( $other_inflow && '0' !== $incoming ) {
			// Exact ATA payment plus extra merchant inflow in the
			// same tx is a split overpayment: manual review so the
			// extra money is recorded, never silently ok.
			$review = true;
		}
		if ( $other_inflow && '0' === $incoming ) {
			// Paid into another merchant USDT account, not the ATA:
			// real money, wrong account; manual review, never a
			// terminal wrong_recipient and never auto-credit. (With
			// an ATA inflow the ATA delta alone decides, as before.)
			$review = true;
		}
		$summary                = $this->make_summary( '0x1', $tx['slot'], '', $has_usdt, $incoming, $outgoing );
		$summary['failed']      = null !== $meta['err'];
		$summary['review']      = $review;
		$summary['other_inflow'] = $other_inflow;
		$summary['timestamp']    = $tx['blockTime'];
		// Re-key agreement on the fields both endpoints must share.
		$summary['agreement_key'] = implode(
			'|',
			array(
				$tx['slot'],
				null === $tx['blockTime'] ? 'null' : $tx['blockTime'],
				$summary['failed'] ? 'err' : 'ok',
				$has_usdt ? '1' : '0',
				$incoming,
				$outgoing,
				$review ? 'review' : 'clean',
				$other_inflow ? 'other_in' : 'no_other_in',
			)
		);
		return $summary;
	}

	/**
	 * Strictly validate Solana token balance entries, keyed by accountIndex.
	 *
	 * @param array $balances   Raw entries.
	 * @param array $network    Network config.
	 * @param int   $key_count  Number of account keys available.
	 * @return array<int,array>|null
	 */
	private function solana_token_balances( $balances, $network, $key_count ) {
		$out = array();
		foreach ( $balances as $entry ) {
			if ( ! is_array( $entry )
				|| ! isset( $entry['accountIndex'] ) || ! is_int( $entry['accountIndex'] )
				|| $entry['accountIndex'] < 0 || $entry['accountIndex'] >= $key_count
				|| isset( $out[ $entry['accountIndex'] ] )
				|| ! isset( $entry['mint'] ) || ! is_string( $entry['mint'] )
				|| ! USDTPay_Validator::is_solana_address( $entry['mint'] )
				|| ! isset( $entry['owner'] ) || ! is_string( $entry['owner'] )
				|| ! USDTPay_Validator::is_solana_address( $entry['owner'] )
				|| ! isset( $entry['programId'] ) || ! is_string( $entry['programId'] )
				|| ! isset( $entry['uiTokenAmount'] ) || ! is_array( $entry['uiTokenAmount'] )
				|| ! isset( $entry['uiTokenAmount']['amount'] )
				|| ! isset( $entry['uiTokenAmount']['decimals'] )
				|| ! is_int( $entry['uiTokenAmount']['decimals'] )
				|| $entry['uiTokenAmount']['decimals'] < 0
				|| $entry['uiTokenAmount']['decimals'] > 18 ) {
				return null;
			}
			$amount = $entry['uiTokenAmount']['amount'];
			if ( ! is_string( $amount ) || strlen( $amount ) > self::MAX_DIGITS
				|| 1 !== preg_match( '/^\d+$/', $amount ) ) {
				return null;
			}
			if ( $entry['mint'] === $network['contract'] ) {
				// USDT is a classic SPL token with 6 decimals; anything
				// else claiming the mint is a fabricated response.
				if ( USDTPay_Validator::SOLANA_TOKEN_PROGRAM !== $entry['programId']
					|| (int) $network['decimals'] !== $entry['uiTokenAmount']['decimals'] ) {
					return null;
				}
			} elseif ( USDTPay_Validator::SOLANA_TOKEN_PROGRAM !== $entry['programId']
				&& USDTPay_Validator::SOLANA_TOKEN_2022_PROGRAM !== $entry['programId'] ) {
				return null;
			}
			$out[ $entry['accountIndex'] ] = array(
				'mint'     => $entry['mint'],
				'owner'    => $entry['owner'],
				'amount'   => $amount,
				'program'  => $entry['programId'],
				'decimals' => $entry['uiTokenAmount']['decimals'],
			);
		}
		return $out;
	}

	// ------------------------------------------------------------------
	// TON
	// ------------------------------------------------------------------

	/**
	 * TON verification via Toncenter jetton transfers for the merchant.
	 *
	 * Single indexer, so the matched row schema is strict: destination,
	 * jetton master, source and source_wallet must be present and
	 * coherent in raw form (source is neither the destination nor the
	 * master itself), transaction_lt numeric, transaction_aborted
	 * boolean, amount/timestamp well-formed and not from the future.
	 * Malformed non-matching rows are skipped (counted; a page that
	 * is mostly malformed with no match is unavailable), so one bad
	 * row cannot poison every verification. Pages are 100 rows, at
	 * most 10 (1,000 transfers) and cached briefly per instance
	 * against the keyless 1 RPS limit; exhausting the cap without
	 * finding the hash is unavailable, not not_found.
	 *
	 * Declared residual (z2 / 03-H2): Toncenter jetton/transfers rows
	 * carry no destination_wallet (the recorded mainnet fixture in the
	 * suite has none), so the receiving jetton wallet is NOT verified
	 * here and no dead "when present" check pretends otherwise. The
	 * barrier is Toncenter's own owner_address/direction=in
	 * classification plus destination == merchant owner, master,
	 * source/source_wallet coherence and the exact comment. Requiring
	 * destination_wallet would put TON in permanent unavailable with
	 * the real API; verifying the wallet by another route
	 * (jetton/wallets + transaction by hash) is separate work.
	 *
	 * Caller context: with expected_comment, the row must carry that
	 * exact comment in decoded_forward_payload.comment, otherwise
	 * the verdict is needs_review (fail-closed when the field is
	 * absent or undecodable). With not_before, an older transfer is
	 * needs_review. The confirmation setting is a minimum transfer
	 * age: confirmations are 1 + age/5s, reported capped.
	 *
	 * @param array  $network           Network config.
	 * @param string $txid_hex          Transaction hash, lowercase hex.
	 * @param string $expected_address  Merchant TON address.
	 * @param string $expected_units    Expected base units.
	 * @param int    $min_confirmations Minimum confirmations (floor applied).
	 * @return array
	 */
	private function verify_ton( $network, $txid_hex, $expected_address, $expected_units, $min_confirmations ) {
		$limit        = 100;
		$max_pages    = 10;
		$expected_raw = USDTPay_Validator::ton_address_to_raw( $expected_address );
		// Toncenter always receives the one canonical friendly form
		// (EQ...), whatever encoding the merchant saved (raw 0:...,
		// UQ..., base64 hybrid): identity comparisons stay on raw,
		// only the provider parameter is canonicalized, like the
		// jetton master already is.
		$owner_param = USDTPay_Validator::canonical_address( 'ton', $expected_address );
		if ( '' === $owner_param ) {
			$owner_param = $expected_address;
		}
		$master_raw   = USDTPay_Validator::ton_address_to_raw( $network['contract'] );
		$match        = null;
		$exhausted    = false;
		$malformed    = 0;
		$seen         = 0;
		for ( $page = 0; $page < $max_pages; $page++ ) {
			$url      = $network['rpcs'][0] . '/api/v3/jetton/transfers?' . http_build_query(
				array(
					'owner_address' => $owner_param,
					'jetton_master' => $network['contract'],
					'direction'     => 'in',
					'limit'         => $limit,
					'offset'        => $page * $limit,
					'sort'          => 'desc',
				)
			);
			$response = $this->ton_page( $url );
			if ( null === $response || ! isset( $response['jetton_transfers'] )
				|| ! is_array( $response['jetton_transfers'] )
				|| count( $response['jetton_transfers'] ) > $limit ) {
				return $this->make_result( 'unavailable', 0, '0' );
			}
			foreach ( $response['jetton_transfers'] as $transfer ) {
				$seen++;
				if ( ! is_array( $transfer )
					|| ! isset( $transfer['transaction_hash'] )
					|| ! is_string( $transfer['transaction_hash'] )
					|| strlen( $transfer['transaction_hash'] ) > 128 ) {
					$malformed++;
					continue;
				}
				if ( USDTPay_Validator::normalize_txid( $transfer['transaction_hash'], 'ton' ) !== $txid_hex ) {
					continue;
				}
				if ( null !== $match ) {
					return $this->make_result( 'unavailable', 0, '0' ); // Duplicate hash rows.
				}
				$match = $transfer;
			}
			if ( null !== $match ) {
				if ( count( $response['jetton_transfers'] ) < $limit ) {
					break; // Short page: listing complete, no duplicate beyond.
				}
				// Match on a full page: a duplicate hash row could sit
				// on a following page (offset shift from new transfers
				// inserted at the head). Read up to TWO more pages
				// solely to look for it (a shift of more than two
				// pages between fetches is the declared residual);
				// any fetch failure there is unavailable, never ok on
				// an unchecked duplicate. Even on the last allowed
				// page the duplicate check reads beyond the search cap.
				// Malformed alien rows on those pages are skipped,
				// exactly as on normal pages: they cannot veto.
				for ( $extra = 1; $extra <= 2; $extra++ ) {
					$next_url = $network['rpcs'][0] . '/api/v3/jetton/transfers?' . http_build_query(
						array(
							'owner_address' => $owner_param,
							'jetton_master' => $network['contract'],
							'direction'     => 'in',
							'limit'         => $limit,
							'offset'        => ( $page + $extra ) * $limit,
							'sort'          => 'desc',
						)
					);
					$next = $this->ton_page( $next_url );
					if ( null === $next || ! isset( $next['jetton_transfers'] )
						|| ! is_array( $next['jetton_transfers'] )
						|| count( $next['jetton_transfers'] ) > $limit ) {
						return $this->make_result( 'unavailable', 0, '0' );
					}
					foreach ( $next['jetton_transfers'] as $transfer ) {
						if ( ! is_array( $transfer )
							|| ! isset( $transfer['transaction_hash'] )
							|| ! is_string( $transfer['transaction_hash'] )
							|| strlen( $transfer['transaction_hash'] ) > 128 ) {
							continue; // Alien malformed row: skip, as normal pages.
						}
						if ( USDTPay_Validator::normalize_txid( $transfer['transaction_hash'], 'ton' ) === $txid_hex ) {
							return $this->make_result( 'unavailable', 0, '0' ); // Duplicate across pages.
						}
					}
					if ( count( $next['jetton_transfers'] ) < $limit ) {
						break; // Listing complete: no duplicate beyond.
					}
				}
				break;
			}
			if ( count( $response['jetton_transfers'] ) < $limit ) {
				$exhausted = true;
				break;
			}
			if ( $page === $max_pages - 1 ) {
				$exhausted = false;
			}
		}
		if ( null === $match ) {
			if ( $seen > 0 && $malformed * 2 > $seen ) {
				return $this->make_result( 'unavailable', 0, '0' ); // Schema broken.
			}
			return $this->make_result( $exhausted ? 'not_found' : 'unavailable', 0, '0' );
		}

		if ( ! array_key_exists( 'transaction_aborted', $match )
			|| ! is_bool( $match['transaction_aborted'] ) ) {
			return $this->make_result( 'unavailable', 0, '0' );
		}
		$destination = isset( $match['destination'] ) && is_string( $match['destination'] )
			? USDTPay_Validator::ton_address_to_raw( $match['destination'] ) : '';
		$master      = isset( $match['jetton_master'] ) && is_string( $match['jetton_master'] )
			? USDTPay_Validator::ton_address_to_raw( $match['jetton_master'] ) : '';
		$source      = isset( $match['source'] ) && is_string( $match['source'] )
			? USDTPay_Validator::ton_address_to_raw( $match['source'] ) : '';
		$source_wallet = isset( $match['source_wallet'] ) && is_string( $match['source_wallet'] )
			? USDTPay_Validator::ton_address_to_raw( $match['source_wallet'] ) : '';
		if ( '' === $destination || '' === $master || '' === $source || '' === $source_wallet
			|| $source_wallet === $source || $source_wallet === $master_raw
			|| $source_wallet === $expected_raw || $source_wallet === $destination ) {
			// source_wallet is the sender's jetton wallet: it can be
			// neither an owner (source / merchant) nor the
			// destination jetton wallet nor the master.
			return $this->make_result( 'unavailable', 0, '0' );
		}
		if ( $master !== $master_raw ) {
			return $this->make_result( 'unavailable', 0, '0' );
		}
		$lt = isset( $match['transaction_lt'] ) ? $match['transaction_lt'] : null;
		if ( is_int( $lt ) ) {
			$lt = (string) $lt;
		}
		// Canonical positive integer: '000' and '0123' are not lt values.
		if ( ! is_string( $lt ) || strlen( $lt ) > 20
			|| 1 !== preg_match( '/^[1-9]\d*$/', $lt ) ) {
			return $this->make_result( 'unavailable', 0, '0' );
		}
		if ( isset( $match['query_id'] ) && null !== $match['query_id'] ) {
			$query_id = $match['query_id'];
			if ( is_int( $query_id ) ) {
				$query_id = (string) $query_id;
			}
			// Canonical non-negative integer: -5 and '007' are invalid.
			if ( ! is_string( $query_id ) || strlen( $query_id ) > 20
				|| 1 !== preg_match( '/^(0|[1-9]\d*)$/', $query_id ) ) {
				return $this->make_result( 'unavailable', 0, '0' );
			}
		}
		if ( isset( $match['trace_id'] ) && null !== $match['trace_id']
			&& ( ! is_string( $match['trace_id'] ) || strlen( $match['trace_id'] ) > 128 ) ) {
			return $this->make_result( 'unavailable', 0, '0' );
		}
		if ( ! isset( $match['transaction_now'] ) || ! is_int( $match['transaction_now'] )
			|| $match['transaction_now'] <= 0 || $match['transaction_now'] > time() + 60 ) {
			return $this->make_result( 'unavailable', 0, '0' );
		}
		$this->tx_timestamp = $match['transaction_now'];
		$amount             = isset( $match['amount'] ) && ( is_string( $match['amount'] ) || is_int( $match['amount'] ) )
			? (string) $match['amount'] : '';
		if ( strlen( $amount ) > self::MAX_DIGITS || 1 !== preg_match( '/^\d+$/', $amount ) ) {
			return $this->make_result( 'unavailable', 0, '0' );
		}
		$age           = max( 0, time() - $match['transaction_now'] );
		$confirmations = 1 + intdiv( $age, 5 );
		// Corroborated only when settled: age gate met AND the
		// expected comment proven (checked below for the crediting
		// path; wrong-recipient/aborted rows never prove a comment).
		$comment_proven = false;
		if ( null !== $this->context_expected_comment ) {
			$decoded0 = isset( $match['decoded_forward_payload'] )
				? $match['decoded_forward_payload'] : null;
			$comment0 = is_array( $decoded0 ) && isset( $decoded0['comment'] )
				&& is_string( $decoded0['comment'] ) ? $decoded0['comment'] : null;
			$comment_proven = null !== $comment0
				&& hash_equals( $this->context_expected_comment, $comment0 );
		}
		$this->corroborated = $confirmations >= $min_confirmations && $comment_proven;
		if ( $destination !== $expected_raw || $source === $destination
			|| $source === $expected_raw || $source === $master_raw ) {
			// Wrong recipient / self-credit / mint from the master:
			// classified only after the age gate, via judge.
			$summary = $this->make_summary( '0x1', 0, '', true, '0', '0' );
			return $this->judge( $summary, $expected_units, $confirmations, $min_confirmations, true );
		}
		if ( $match['transaction_aborted'] ) {
			$summary           = $this->make_summary( '0x1', 0, '', true, '0', '0' );
			$summary['failed'] = true;
			return $this->judge( $summary, $expected_units, $confirmations, $min_confirmations, true );
		}
		$summary = $this->make_summary( '0x1', 0, '', true, $amount, '0' );
		if ( null !== $this->context_expected_comment ) {
			$decoded = isset( $match['decoded_forward_payload'] )
				? $match['decoded_forward_payload'] : null;
			$comment = is_array( $decoded ) && isset( $decoded['comment'] )
				&& is_string( $decoded['comment'] ) ? $decoded['comment'] : null;
			if ( null === $comment || ! hash_equals( $this->context_expected_comment, $comment ) ) {
				$summary['review'] = true; // Fail closed: comment not proven.
			}
		}
		return $this->judge( $summary, $expected_units, $confirmations, $min_confirmations, true );
	}

	/**
	 * One Toncenter page, cached briefly per instance.
	 *
	 * @param string $url Page URL.
	 * @return array|null
	 */
	private function ton_page( $url ) {
		if ( isset( $this->ton_page_cache[ $url ] )
			&& time() - $this->ton_page_cache[ $url ]['time'] < 30 ) {
			return $this->ton_page_cache[ $url ]['value'];
		}
		$response = $this->call_transport( $url, null );
		if ( null !== $response ) {
			$this->ton_page_cache[ $url ] = array(
				'time'  => time(),
				'value' => $response,
			);
		}
		return $response;
	}

	// ------------------------------------------------------------------
	// Shared
	// ------------------------------------------------------------------

	/**
	 * Build a movement summary with net received and an agreement key.
	 *
	 * @param string $status       Receipt status ('0x1' for non-EVM).
	 * @param int    $block_number Block/slot number.
	 * @param string $block_hash   Block hash or empty.
	 * @param bool   $has_usdt     Whether any USDT transfer exists.
	 * @param string $incoming     Gross incoming base units.
	 * @param string $outgoing     Gross outgoing base units.
	 * @return array
	 */
	private function make_summary( $status, $block_number, $block_hash, $has_usdt, $incoming, $outgoing ) {
		$net      = USDTPay_Validator::decimal_subtract_signed( $incoming, $outgoing );
		$received = '-' === substr( $net, 0, 1 ) ? '0' : $net;
		return array(
			'status'        => $status,
			'block_number'  => (int) $block_number,
			'block_hash'    => $block_hash,
			'has_usdt'      => (bool) $has_usdt,
			'incoming'      => $incoming,
			'outgoing'      => $outgoing,
			'received'      => $received,
			'failed'        => false,
			'review'        => false,
			'other_inflow'  => false,
			'timestamp'     => null,
			'agreement_key' => implode(
				'|',
				array( $status, (int) $block_number, $block_hash, $has_usdt ? '1' : '0', $incoming, $outgoing )
			),
		);
	}

	/**
	 * Whether a summary is an exact payment to the merchant.
	 *
	 * @param array  $summary        Movement summary.
	 * @param string $expected_units Expected base units.
	 * @return bool
	 */
	private function summary_is_exact_payment( $summary, $expected_units ) {
		return $summary['has_usdt'] && ! $summary['failed']
			&& '0' !== $summary['incoming']
			&& 0 === USDTPay_Validator::decimal_compare( $summary['received'], $expected_units );
	}

	/**
	 * Shared verdict logic: finality first, classification second.
	 *
	 * No definitive verdict (failed/no_usdt/wrong_recipient/
	 * wrong_amount/ok) is issued before the effective gate
	 * (confirmations >= required AND finality tag/solidity/finalized/
	 * age): before it, the same evidence is pending_confirmations
	 * with the net received amount, so partials cannot accumulate and
	 * terminal classifications cannot be left behind by a reorg.
	 * A verdict that would credit or accumulate (ok/wrong_amount)
	 * becomes needs_review when the summary is flagged for review
	 * (TON comment not proven, Solana merchant outflow) or the tx
	 * predates the caller not_before bound (or its timestamp is
	 * unknown, so the bound cannot be proven).
	 *
	 * @param array  $summary           Movement summary.
	 * @param string $expected_units    Expected base units.
	 * @param int    $confirmations     Current confirmations.
	 * @param int    $min_confirmations Required confirmations.
	 * @param bool   $finality_ok       Whether the finality gate passed.
	 * @return array
	 */
	private function judge( $summary, $expected_units, $confirmations, $min_confirmations, $finality_ok ) {
		if ( $confirmations < $min_confirmations || ! $finality_ok ) {
			// A failed summary (EVM status 0x0 / Solana err / TON
			// aborted) carrying an exact movement is an internally
			// inconsistent receipt: a revert leaves no logs. Its
			// pending received is 0, exactly as its final `failed`
			// received is, so it can never be claimed as an exact
			// corroborated pending payment. The summary itself
			// stays countable, so the final failed classification
			// is preserved.
			$received = ! empty( $summary['failed'] ) ? '0' : $summary['received'];
			return $this->make_result( 'pending_confirmations', $confirmations, $received, false );
		}
		if ( ! empty( $summary['failed'] ) ) {
			return $this->make_result( 'failed', $confirmations, '0', true );
		}
		if ( ! $summary['has_usdt'] ) {
			return $this->make_result( 'no_usdt', $confirmations, $summary['received'], true );
		}
		$exact = 0 === USDTPay_Validator::decimal_compare( $summary['received'], $expected_units );
		if ( ! empty( $summary['review'] )
			|| ( $this->context_time_violation()
				&& ( '0' !== $summary['incoming'] || '0' !== $summary['outgoing'] ) )
			|| ( $this->context_binding_missing
				&& ( $exact || '0' !== $summary['incoming'] ) )
			|| ( ! empty( $summary['other_inflow'] ) && ! $exact
				&& '0' !== $summary['incoming'] ) ) {
			// Binding required but absent: never ok / never an
			// accumulable wrong_amount. Solana inflow into another
			// merchant account plus a non-exact ATA delta: the total
			// may already be complete across accounts, so it must
			// not invite paying the remainder (exact ATA + extra
			// elsewhere stays ok above this branch by $exact).
			return $this->make_result( 'needs_review', $confirmations, $summary['received'], true );
		}
		if ( '0' === $summary['incoming'] && '0' === $summary['outgoing'] ) {
			return $this->make_result( 'wrong_recipient', $confirmations, $summary['received'], true );
		}
		if ( ! $exact ) {
			return $this->make_result( 'wrong_amount', $confirmations, $summary['received'], true );
		}
		return $this->make_result( 'ok', $confirmations, $summary['received'], true );
	}

	/**
	 * Whether the tx timestamp violates the caller not_before bound.
	 *
	 * @return bool
	 */
	private function context_time_violation() {
		if ( null === $this->context_not_before ) {
			return false;
		}
		return null === $this->tx_timestamp
			|| $this->tx_timestamp < $this->context_not_before;
	}

	/**
	 * One JSON-RPC call to one endpoint, classified.
	 *
	 * Malformed envelopes (missing result, error object, mismatched id
	 * or jsonrpc version when present) are transport-class errors: they
	 * never count as a verdict and never stop the quorum search.
	 *
	 * @param string $rpc_url Endpoint URL.
	 * @param string $method  RPC method.
	 * @param array  $params  RPC params.
	 * @return array{kind:string,value:mixed} kind: result|null|error.
	 */
	private function json_rpc_endpoint( $rpc_url, $method, $params ) {
		$response = $this->call_transport(
			$rpc_url,
			array(
				'jsonrpc' => '2.0',
				'id'      => 1,
				'method'  => $method,
				'params'  => $params,
			)
		);
		if ( null === $response
			|| ( isset( $response['jsonrpc'] ) && '2.0' !== $response['jsonrpc'] )
			|| ( isset( $response['id'] ) && 1 !== $response['id'] )
			|| ! array_key_exists( 'result', $response )
			|| ( isset( $response['error'] ) && null !== $response['error'] ) ) {
			$code = null;
			if ( is_array( $response ) && isset( $response['error']['code'] )
				&& is_int( $response['error']['code'] ) ) {
				$code = $response['error']['code'];
			}
			return array(
				'kind'  => 'error',
				'value' => null,
				'code'  => $code,
			);
		}
		if ( null === $response['result'] ) {
			return array(
				'kind'  => 'null',
				'value' => null,
			);
		}
		return array(
			'kind'  => 'result',
			'value' => $response['result'],
		);
	}

	/**
	 * Parse a strict EVM hex quantity to int, or null.
	 *
	 * Rejects missing 0x, empty, non-hex, and over-long values instead
	 * of letting hexdec() guess (hexdec('garbage') is a number in PHP).
	 * Capped at 15 hex digits so the value always fits a PHP int.
	 *
	 * @param mixed $value Raw value.
	 * @return int|null
	 */
	private function parse_hex_quantity( $value ) {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^0x[0-9a-fA-F]{1,15}$/', $value ) ) {
			return null;
		}
		return (int) hexdec( $value );
	}


	/**
	 * Build a result array (stable contract; see file header).
	 *
	 * @param string    $status        Status code.
	 * @param int       $confirmations Confirmations.
	 * @param string    $received      Net received base units.
	 * @param bool|null $finality_met  Explicit finality flag; derived
	 *                                 from the status when null
	 *                                 (definitive verdicts only).
	 * @return array
	 */
	private function make_result( $status, $confirmations, $received, $finality_met = null ) {
		if ( null === $finality_met ) {
			$finality_met = in_array(
				$status,
				array( 'ok', 'wrong_amount', 'wrong_recipient', 'no_usdt', 'failed' ),
				true
			);
		}
		// Cap the reported count (age/head arithmetic on old txs is
		// astronomical); the cap never hides the required gate.
		$cap = max( 100000, $this->required_confirmations );
		// Typed contract on EVERY return: no key may be absent or
		// change type, whatever path produced the verdict.
		$received = is_string( $received ) && 1 === preg_match( '/^\d+$/', $received )
			? ltrim( $received, '0' ) : '0';
		return array(
			'status'                 => is_string( $status ) ? $status : 'unavailable',
			'confirmations'          => max( 0, min( (int) $confirmations, $cap ) ),
			'received_base_units'    => '' === $received ? '0' : $received,
			'detected_network'       => is_string( $this->current_network_id ) ? $this->current_network_id : null,
			'tx_timestamp'           => is_int( $this->tx_timestamp ) && $this->tx_timestamp > 0 ? $this->tx_timestamp : null,
			'finality_met'           => (bool) $finality_met,
			'required_confirmations' => max( 1, (int) $this->required_confirmations ),
			'dissent'                => (bool) $this->dissent,
			'corroborated'           => (bool) $this->corroborated && ! $this->dissent,
			'http_status'            => is_int( $this->last_http_status ) ? $this->last_http_status : null,
			'retry_after'            => is_int( $this->last_retry_after ) ? $this->last_retry_after : null,
		);
	}
}
