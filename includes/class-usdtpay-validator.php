<?php
/**
 * Pure validation helpers (no WordPress dependency, unit-testable).
 *
 * Fail-closed by design: every parser caps input length before doing any
 * super-linear work (base58, hex conversion), mixed-case EVM addresses must
 * carry a valid EIP-55 checksum, TON testnet/masterchain forms are rejected,
 * and the zero address is never a valid merchant address on any family.
 *
 * @package Zorvanx_Payment_Gateway_for_USDT
 */

defined( 'ABSPATH' ) || exit;

/**
 * Format validation and exact decimal arithmetic for USDT amounts.
 */
class USDTPay_Validator {

	const TRANSFER_TOPIC     = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

	/** SPL Token program (classic). */
	const SOLANA_TOKEN_PROGRAM = 'TokenkegQfeZyiNwAJbNbGKPFXCWuBvf9Ss623VQ5DA';
	/** SPL Token-2022 program. */
	const SOLANA_TOKEN_2022_PROGRAM = 'TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb';
	/** Associated Token Account program. */
	const SOLANA_ATA_PROGRAM = 'ATokenGPvbdGVxr1b2hvZbsiqW5xWH25efTNsLJA8knL';
	/** Solana System Program (also the all-zero key). */
	const SOLANA_SYSTEM_PROGRAM = '11111111111111111111111111111111';

	/**
	 * Canonical form of a merchant address for a network, or '' when the
	 * address is not a valid address for that network. This is the one
	 * form reservation/STOP/refund comparisons must hash and compare:
	 * EVM lowercase 0x form (checksum-normalized), TRON base58check
	 * (T..., hex 41.../0x41... input normalized), TON user-friendly
	 * url-safe bounceable (EQ...; raw 0:<hex> and non-bounceable UQ...
	 * input normalized to the same account -- EQ is the internal
	 * key only; presentation surfaces that prefer the non-bounceable
	 * form must use ton_friendly_address($addr, false), never
	 * re-derive identity from the presented form), Solana base58 as-is
	 * (case-sensitive). Format validity only: the denylist of
	 * contracts/programs lives in USDTPay_Networks::is_valid_address().
	 *
	 * @param string $network_id Network id from USDTPay_Networks.
	 * @param string $address    Candidate address.
	 * @return string Canonical address or empty string.
	 */
	public static function canonical_address( $network_id, $address ) {
		if ( ! is_string( $network_id ) || ! is_string( $address ) ) {
			return '';
		}
		$address = trim( $address );
		switch ( $network_id ) {
			case 'bep20':
			case 'ethereum':
			case 'polygon':
			case 'arbitrum':
			case 'base':
				return self::is_evm_address( $address )
					? '0x' . strtolower( substr( $address, 2 ) ) : '';
			case 'trc20':
				return self::tron_address_normalize( $address );
			case 'solana':
				return self::is_solana_address( $address ) ? $address : '';
			case 'ton':
				$raw = self::ton_address_to_raw( $address );
				if ( '' === $raw ) {
					return '';
				}
				// Bounceable mainnet basechain friendly form:
				// tag 0x11, workchain 0, account, CRC16-XMODEM.
				$payload = "\x11\x00" . hex2bin( substr( $raw, 2 ) );
				$friendly = base64_encode( $payload . pack( 'n', self::crc16_xmodem( $payload ) ) );
				return strtr( $friendly, '+/', '-_' );
		}
		return '';
	}

	/**
	 * Every accepted encoding of one address, canonical first. Legacy
	 * rows/transients hashed under a pre-canonical form (TON raw
	 * 0:<hex> or UQ..., TRON hex, EVM upper) stay findable through
	 * this list; new writes always use element 0 (canonical_address).
	 *
	 * Declared residuals (not enumerable from a hash, like the TRON
	 * mixed-case hex below): a legacy row hashed under a TON raw
	 * address in arbitrary mixed case (0:aBaB...; only the uniform
	 * lower/upper raw forms are listed), under a TON base64 hybrid
	 * with more than 8 special characters (only the two pure
	 * alphabets are listed then), or under an EVM EIP-55 checksum
	 * form read back on 32-bit PHP (Keccak lanes are 64-bit, so the
	 * checksum form cannot be derived there). Such a row is
	 * invisible to a forms lookup; the anti-replay claim still
	 * prevents double credit.
	 *
	 * @param string $network_id Network id.
	 * @param string $address    Address in any accepted form.
	 * @return string[] Distinct forms, canonical first; literal only when invalid.
	 */
	public static function address_forms( $network_id, $address ) {
		if ( ! is_string( $network_id ) || ! is_string( $address ) ) {
			return array();
		}
		$address   = trim( $address );
		$canonical = self::canonical_address( $network_id, $address );
		if ( '' === $canonical ) {
			return '' === $address ? array() : array( $address );
		}
		$forms = array( $canonical, $address );
		if ( 'ton' === $network_id ) {
			$raw = self::ton_address_to_raw( $address );
			$forms[] = $raw;
			$forms[] = '0:' . strtoupper( substr( $raw, 2 ) );
			foreach ( array( "\x11\x00", "\x51\x00" ) as $prefix ) {
				$payload  = $prefix . hex2bin( substr( $raw, 2 ) );
				$friendly = base64_encode( $payload . pack( 'n', self::crc16_xmodem( $payload ) ) );
				// Standard (+/), url-safe (-_) and every hybrid mix of
				// the two alphabets (is_ton_address accepts hybrids, so
				// a legacy row may be hashed under one). Enumeration is
				// 2^k over the special-char positions, capped: a crafted
				// address with >8 specials falls back to the two pure
				// alphabets (declared residual).
				$special = array();
				for ( $i = 0; $i < strlen( $friendly ); $i++ ) {
					if ( '+' === $friendly[ $i ] || '/' === $friendly[ $i ] ) {
						$special[] = $i;
					}
				}
				if ( count( $special ) > 8 ) {
					$forms[] = $friendly;
					$forms[] = strtr( $friendly, '+/', '-_' );
				} else {
					$combos = 1 << count( $special );
					for ( $mask = 0; $mask < $combos; $mask++ ) {
						$variant = $friendly;
						foreach ( $special as $bit => $pos ) {
							if ( $mask & ( 1 << $bit ) ) {
								$variant[ $pos ] = '+' === $friendly[ $pos ] ? '-' : '_';
							}
						}
						$forms[] = $variant;
					}
				}
			}
		} elseif ( 'trc20' === $network_id ) {
			$hex = self::tron_address_to_hex( $address );
			$forms[] = $hex;
			$forms[] = strtoupper( $hex );
			$forms[] = '0x' . $hex;
			$forms[] = '0x' . strtoupper( $hex );
			$forms[] = '0X' . $hex;
			$forms[] = '0X' . strtoupper( $hex );
			// Arbitrary mixed-case hex is not enumerable (2^40) and
			// cannot be recovered from a hash: a legacy row in such a
			// form is a declared residual, findable only by scanning
			// live orders, not by forms.
		} elseif ( in_array( $network_id, array( 'bep20', 'ethereum', 'polygon', 'arbitrum', 'base' ), true ) ) {
			$body    = substr( $canonical, 2 );
			$forms[] = '0x' . strtoupper( $body );
			$forms[] = '0X' . $body;
			$forms[] = '0X' . strtoupper( $body );
			$checksum = self::eip55_checksum_form( $body );
			if ( '' !== $checksum ) {
				$forms[] = '0x' . $checksum;
				$forms[] = '0X' . $checksum;
			}
		}
		return array_values( array_unique( array_filter( $forms, 'strlen' ) ) );
	}

	/**
	 * EIP-55 checksummed body (40 hex chars, mixed case) for a
	 * lowercase body, or '' on 32-bit PHP (Keccak lanes are 64-bit).
	 *
	 * @param string $lower Lowercase 40-char hex body.
	 * @return string
	 */
	private static function eip55_checksum_form( $lower ) {
		if ( PHP_INT_SIZE < 8 || 1 !== preg_match( '/^[0-9a-f]{40}$/', $lower ) ) {
			return '';
		}
		$hash = self::keccak256( $lower );
		$out  = '';
		for ( $i = 0; $i < 40; $i++ ) {
			$char = $lower[ $i ];
			$out .= ctype_alpha( $char ) && hexdec( $hash[ $i ] ) >= 8
				? strtoupper( $char ) : $char;
		}
		return $out;
	}

	/**
	 * TON user-friendly form of an address, bounceable (EQ...) or
	 * non-bounceable (UQ...), url-safe. Presentation only: identity
	 * comparisons stay on canonical_address()/raw. '' when invalid.
	 *
	 * @param string $address    TON address in any accepted form.
	 * @param bool   $bounceable Bounceable flag.
	 * @return string
	 */
	public static function ton_friendly_address( $address, $bounceable = true ) {
		$raw = is_string( $address ) ? self::ton_address_to_raw( $address ) : '';
		if ( '' === $raw ) {
			return '';
		}
		$payload  = ( $bounceable ? "\x11\x00" : "\x51\x00" ) . hex2bin( substr( $raw, 2 ) );
		$friendly = base64_encode( $payload . pack( 'n', self::crc16_xmodem( $payload ) ) );
		return strtr( $friendly, '+/', '-_' );
	}

	/**
	 * Semantic reject code beyond format, shared by gateway payment
	 * URIs, refund links and the address importer so no surface can
	 * build a link to the token contract/mint/master or a zero/burn
	 * address. Pure (no translation): callers map the code to text.
	 * Covers every encoding of the contract (TON raw, TRON hex,
	 * masterchain zero) AND the full USDTPay_Networks denylist
	 * (burn, USDC, system/predeploy/program addresses): a
	 * format-valid address that is_valid_address() rejects is
	 * 'contract' here, so this function alone is sufficient for a
	 * caller building a payment URI. (Owner verdicts -- Solana ATA /
	 * TON jetton wallet -- still need the gateway RPC check.)
	 *
	 * @param string $network_id Network id.
	 * @param string $address    Candidate address.
	 * @return string '' acceptable, 'contract' or 'zero'.
	 */
	public static function address_semantic_error( $network_id, $address ) {
		if ( ! is_string( $network_id ) || ! is_string( $address ) ) {
			return 'zero';
		}
		$address = trim( $address );
		$zero    = array(
			'0x0000000000000000000000000000000000000000',
			'11111111111111111111111111111111',
			't9yd14nj9j7xab4dbgeix9h8unkkhxuwwb', // TRON zero, lowercased.
			'410000000000000000000000000000000000000000',
			'0x410000000000000000000000000000000000000000',
			'0:0000000000000000000000000000000000000000000000000000000000000000',
			'-1:0000000000000000000000000000000000000000000000000000000000000000',
		);
		if ( in_array( strtolower( $address ), $zero, true ) ) {
			return 'zero';
		}
		if ( class_exists( 'USDTPay_Networks' ) ) {
			$config = USDTPay_Networks::get( $network_id );
			if ( null !== $config && isset( $config['contract'] ) ) {
				$canonical = self::canonical_address( $network_id, $address );
				$contract  = self::canonical_address( $network_id, (string) $config['contract'] );
				if ( '' !== $canonical && '' !== $contract && $canonical === $contract ) {
					return 'contract';
				}
				if ( 0 === strcasecmp( $address, (string) $config['contract'] ) ) {
					return 'contract';
				}
				if ( '' !== $canonical
					&& ! USDTPay_Networks::is_valid_address( $network_id, $address ) ) {
					return 'contract'; // Denylisted system/program/burn address.
				}
			}
		}
		return '';
	}

	/**
	 * Whether a Solana address lies on the ed25519 curve: true for a
	 * normal keypair wallet, false for an off-curve PDA (every ATA is
	 * one), null when undecidable (invalid address or 32-bit PHP,
	 * where the field arithmetic cannot run). Callers use this only
	 * as a warning signal, never as proof of ownership.
	 *
	 * @param string $address Candidate address.
	 * @return bool|null
	 */
	public static function solana_address_on_curve( $address ) {
		if ( PHP_INT_SIZE < 8 || ! self::is_solana_address( $address ) ) {
			return null;
		}
		$bytes = self::base58_decode( trim( $address ) );
		return null === $bytes ? null : self::ed25519_on_curve( $bytes );
	}

	/**
	 * Validate an EVM address.
	 *
	 * Uniform-case (all lower / all upper) addresses are accepted as
	 * unchecksummed; a mixed-case address must carry a valid EIP-55
	 * checksum, so a single mistyped character is caught instead of
	 * silently pointing at a different wallet. The zero address is
	 * rejected: it can never be a merchant wallet.
	 *
	 * @param string $address Candidate address.
	 * @return bool
	 */
	public static function is_evm_address( $address ) {
		if ( ! is_string( $address ) ) {
			return false;
		}
		$address = trim( $address );
		if ( 1 !== preg_match( '/^0[xX][0-9a-fA-F]{40}$/', $address ) ) {
			return false;
		}
		$hex = substr( $address, 2 );
		if ( 0 === strcasecmp( $hex, str_repeat( '0', 40 ) ) ) {
			return false;
		}
		$has_lower = 1 === preg_match( '/[a-f]/', $hex );
		$has_upper = 1 === preg_match( '/[A-F]/', $hex );
		if ( $has_lower && $has_upper ) {
			return self::eip55_checksum_valid( $hex );
		}
		return true;
	}

	/**
	 * Check the EIP-55 mixed-case checksum of a 40-char hex address body.
	 *
	 * @param string $hex Address without the 0x prefix.
	 * @return bool
	 */
	private static function eip55_checksum_valid( $hex ) {
		if ( PHP_INT_SIZE < 8 ) {
			// Keccak lanes are 64-bit; on 32-bit PHP the checksum
			// cannot be verified, so mixed-case fails closed
			// (uniform-case addresses remain accepted upstream).
			return false;
		}
		$lower = strtolower( $hex );
		$hash  = self::keccak256( $lower );
		for ( $i = 0; $i < 40; $i++ ) {
			$char = $hex[ $i ];
			if ( ctype_alpha( $char ) ) {
				$should_be_upper = hexdec( $hash[ $i ] ) >= 8;
				if ( $should_be_upper !== ctype_upper( $char ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Keccak-256 (original Keccak padding, NOT FIPS SHA3-256).
	 *
	 * PHP's hash('sha3-256') uses the NIST suffix and produces different
	 * digests, so EIP-55 needs a real Keccak-f[1600] implementation.
	 * Input here is always a 40-char address body, but the sponge is
	 * general. Returns lowercase hex.
	 *
	 * @param string $data Input bytes.
	 * @return string 64-char hex digest.
	 */
	private static function keccak256( $data ) {
		$round_constants_hex = array(
			'0000000000000001', '0000000000008082', '800000000000808a', '8000000080008000',
			'000000000000808b', '0000000080000001', '8000000080008081', '8000000000008009',
			'000000000000008a', '0000000000000088', '0000000080008009', '000000008000000a',
			'000000008000808b', '800000000000008b', '8000000000008089', '8000000000008003',
			'8000000000008002', '8000000000000080', '000000000000800a', '800000008000000a',
			'8000000080008081', '8000000000008080', '0000000080000001', '8000000080008008',
		);
		$round_constants     = array();
		foreach ( $round_constants_hex as $hex ) {
			// Assemble as signed 64-bit lanes; PHP shifts wrap modulo 2^64.
			$round_constants[] = ( hexdec( substr( $hex, 0, 8 ) ) << 32 ) | hexdec( substr( $hex, 8, 8 ) );
		}
		// Rotation offsets r[x][y].
		$rotations = array(
			array( 0, 36, 3, 41, 18 ),
			array( 1, 44, 10, 45, 2 ),
			array( 62, 6, 43, 15, 61 ),
			array( 28, 55, 25, 21, 56 ),
			array( 27, 20, 39, 8, 14 ),
		);
		$rate   = 136; // 1088-bit rate for 256-bit output.
		$length = strlen( $data );
		$pad    = $rate - ( $length % $rate );
		if ( 1 === $pad ) {
			$padded = $data . "\x81";
		} else {
			$padded = $data . "\x01" . str_repeat( "\x00", $pad - 2 ) . "\x80";
		}
		$state        = array_fill( 0, 25, 0 );
		$padded_len   = strlen( $padded );
		for ( $offset = 0; $offset < $padded_len; $offset += $rate ) {
			for ( $i = 0; $i < $rate; $i++ ) {
				$state[ intdiv( $i, 8 ) ] ^= ord( $padded[ $offset + $i ] ) << ( 8 * ( $i % 8 ) );
			}
			for ( $round = 0; $round < 24; $round++ ) {
				$column = array();
				$delta  = array();
				for ( $x = 0; $x < 5; $x++ ) {
					$column[ $x ] = $state[ $x ] ^ $state[ $x + 5 ] ^ $state[ $x + 10 ] ^ $state[ $x + 15 ] ^ $state[ $x + 20 ];
				}
				for ( $x = 0; $x < 5; $x++ ) {
					$delta[ $x ] = $column[ ( $x + 4 ) % 5 ] ^ self::rotl64( $column[ ( $x + 1 ) % 5 ], 1 );
				}
				for ( $x = 0; $x < 5; $x++ ) {
					for ( $y = 0; $y < 5; $y++ ) {
						$state[ $x + 5 * $y ] ^= $delta[ $x ];
					}
				}
				$permuted = array_fill( 0, 25, 0 );
				for ( $x = 0; $x < 5; $x++ ) {
					for ( $y = 0; $y < 5; $y++ ) {
						$permuted[ $y + 5 * ( ( 2 * $x + 3 * $y ) % 5 ) ] = self::rotl64( $state[ $x + 5 * $y ], $rotations[ $x ][ $y ] );
					}
				}
				for ( $x = 0; $x < 5; $x++ ) {
					for ( $y = 0; $y < 5; $y++ ) {
						$state[ $x + 5 * $y ] = $permuted[ $x + 5 * $y ]
							^ ( ( ~$permuted[ ( ( $x + 1 ) % 5 ) + 5 * $y ] ) & $permuted[ ( ( $x + 2 ) % 5 ) + 5 * $y ] );
					}
				}
				$state[0] ^= $round_constants[ $round ];
			}
		}
		$out = '';
		for ( $i = 0; $i < 32; $i++ ) {
			$out .= chr( ( $state[ intdiv( $i, 8 ) ] >> ( 8 * ( $i % 8 ) ) ) & 0xff );
		}
		return bin2hex( $out );
	}

	/**
	 * Rotate a signed 64-bit lane left by $n bits (1..63).
	 *
	 * @param int $value Lane.
	 * @param int $n     Rotation.
	 * @return int
	 */
	private static function rotl64( $value, $n ) {
		if ( 0 === $n ) {
			return $value;
		}
		// PHP >> sign-extends; mask the wrapped bits back to $n bits.
		return ( $value << $n ) | ( ( $value >> ( 64 - $n ) ) & ( ( 1 << $n ) - 1 ) );
	}

	/**
	 * Validate a TRON base58check address (prefix 0x41 + double-SHA256 checksum).
	 * The all-zero payload address is rejected.
	 *
	 * @param string $address Candidate address.
	 * @return bool
	 */
	public static function is_tron_address( $address ) {
		if ( ! is_string( $address ) ) {
			return false;
		}
		$address = trim( $address );
		if ( 34 !== strlen( $address ) || 'T' !== $address[0] ) {
			return false;
		}
		$decoded = self::base58_decode( $address );
		if ( null === $decoded || 25 !== strlen( $decoded ) ) {
			return false;
		}
		if ( 0x41 !== ord( $decoded[0] ) ) {
			return false;
		}
		if ( str_repeat( "\x00", 20 ) === substr( $decoded, 1, 20 ) ) {
			return false; // Zero address.
		}
		$payload  = substr( $decoded, 0, 21 );
		$checksum = substr( $decoded, 21, 4 );
		$expected = substr( hash( 'sha256', hash( 'sha256', $payload, true ), true ), 0, 4 );
		return hash_equals( $expected, $checksum );
	}

	/**
	 * Normalize a TRON address from base58check or hex (41… / 0x41…) form
	 * to canonical base58check, or '' when neither form is valid.
	 *
	 * Remote APIs mix both forms (TronGrid events use base58, raw logs use
	 * hex), so comparisons must go through one canonical form.
	 *
	 * @param string $address Candidate address.
	 * @return string Canonical base58check address or empty string.
	 */
	public static function tron_address_normalize( $address ) {
		if ( ! is_string( $address ) ) {
			return '';
		}
		$address = trim( $address );
		if ( self::is_tron_address( $address ) ) {
			return $address;
		}
		$hex = preg_replace( '/^0x/', '', strtolower( $address ) );
		if ( 1 !== preg_match( '/^41[0-9a-f]{40}$/', $hex ) ) {
			return '';
		}
		if ( str_repeat( '0', 40 ) === substr( $hex, 2 ) ) {
			return ''; // Zero address.
		}
		$payload  = hex2bin( $hex );
		$checksum = substr( hash( 'sha256', hash( 'sha256', $payload, true ), true ), 0, 4 );
		return self::base58_encode( $payload . $checksum );
	}

	/**
	 * Hex form (41 + 40 hex, no 0x) of a TRON base58check address, or ''.
	 *
	 * @param string $address Base58check address.
	 * @return string
	 */
	public static function tron_address_to_hex( $address ) {
		$canonical = self::tron_address_normalize( $address );
		if ( '' === $canonical ) {
			return '';
		}
		$decoded = self::base58_decode( $canonical );
		return null === $decoded ? '' : bin2hex( substr( $decoded, 0, 21 ) );
	}

	/**
	 * Decode base58 (Bitcoin alphabet) to raw bytes, or null on bad input.
	 *
	 * Length is capped before decoding: base58 decoding is O(n^2), and an
	 * uncapped attacker-supplied string (e.g. a Solana TXID) is a CPU DoS.
	 * The longest legitimate input here is an 88-char Solana signature.
	 *
	 * @param string $input Base58 string.
	 * @return string|null
	 */
	public static function base58_decode( $input ) {
		if ( ! is_string( $input ) || strlen( $input ) > 128 ) {
			return null;
		}
		$alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
		$bytes    = array( 0 );
		$length   = strlen( $input );
		for ( $i = 0; $i < $length; $i++ ) {
			$carry = strpos( $alphabet, $input[ $i ] );
			if ( false === $carry ) {
				return null;
			}
			$count = count( $bytes );
			for ( $j = 0; $j < $count; $j++ ) {
				$carry      += $bytes[ $j ] * 58;
				$bytes[ $j ] = $carry & 0xff;
				$carry       = intdiv( $carry, 256 );
			}
			while ( $carry > 0 ) {
				$bytes[] = $carry & 0xff;
				$carry   = intdiv( $carry, 256 );
			}
		}
		// Leading '1' characters encode leading zero bytes.
		$leading = 0;
		while ( $leading < $length && '1' === $input[ $leading ] ) {
			$leading++;
		}
		$out = str_repeat( "\x00", $leading );
		for ( $i = count( $bytes ) - 1; $i >= 0; $i-- ) {
			if ( 0 === $i && 0 === $bytes[ $i ] && $leading > 0 ) {
				continue;
			}
			$out .= chr( $bytes[ $i ] );
		}
		return $out;
	}

	/**
	 * Encode raw bytes as base58 (Bitcoin alphabet).
	 *
	 * @param string $bytes Raw bytes (capped; internal use).
	 * @return string
	 */
	public static function base58_encode( $bytes ) {
		$alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
		$length   = strlen( $bytes );
		if ( 0 === $length || $length > 128 ) {
			return '';
		}
		$leading = 0;
		while ( $leading < $length && "\x00" === $bytes[ $leading ] ) {
			$leading++;
		}
		$digits = array( 0 );
		for ( $i = $leading; $i < $length; $i++ ) {
			$carry = ord( $bytes[ $i ] );
			$count = count( $digits );
			for ( $j = 0; $j < $count; $j++ ) {
				$carry        += $digits[ $j ] * 256;
				$digits[ $j ]  = $carry % 58;
				$carry         = intdiv( $carry, 58 );
			}
			while ( $carry > 0 ) {
				$digits[] = $carry % 58;
				$carry    = intdiv( $carry, 58 );
			}
		}
		$out = str_repeat( '1', $leading );
		if ( ! ( 1 === count( $digits ) && 0 === $digits[0] ) ) {
			for ( $i = count( $digits ) - 1; $i >= 0; $i-- ) {
				$out .= $alphabet[ $digits[ $i ] ];
			}
		}
		return '' === $out ? '1' : $out;
	}

	/**
	 * Validate a Solana address: base58 decoding to exactly 32 bytes.
	 *
	 * Length is capped at 44 chars (the longest 32-byte base58 form)
	 * before decoding, and the all-zero System Program key is rejected.
	 *
	 * @param string $address Candidate address.
	 * @return bool
	 */
	public static function is_solana_address( $address ) {
		if ( ! is_string( $address ) ) {
			return false;
		}
		$address = trim( $address );
		if ( strlen( $address ) < 32 || strlen( $address ) > 44 ) {
			return false;
		}
		$decoded = self::base58_decode( $address );
		return null !== $decoded && 32 === strlen( $decoded )
			&& str_repeat( "\x00", 32 ) !== $decoded;
	}

	/**
	 * Derive the Associated Token Account address for (owner, mint) under
	 * the classic SPL Token program, or '' on invalid input.
	 *
	 * Pure-PHP PDA derivation: sha256(seeds || bump || program ||
	 * "ProgramDerivedAddress") with the first bump whose hash is off the
	 * ed25519 curve. Results are cached per request; derivation involves
	 * 255-bit modular arithmetic implemented with 26-bit limbs because
	 * neither GMP nor BCMath can be assumed on shared hosting.
	 *
	 * @param string $owner Owner (wallet) address, base58.
	 * @param string $mint  Token mint address, base58.
	 * @return string ATA address, base58, or empty string.
	 */
	public static function solana_ata_address( $owner, $mint ) {
		static $cache = array();
		if ( ! is_string( $owner ) || ! is_string( $mint ) || PHP_INT_SIZE < 8 ) {
			// Field arithmetic assumes signed 64-bit limbs; on 32-bit
			// PHP the derived ATA would be wrong, so fail closed.
			return '';
		}
		$owner = trim( $owner );
		$mint  = trim( $mint );
		$key   = $owner . '|' . $mint;
		if ( isset( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}
		$result       = '';
		$owner_bytes  = self::is_solana_address( $owner ) ? self::base58_decode( $owner ) : null;
		$mint_bytes   = self::is_solana_address( $mint ) ? self::base58_decode( $mint ) : null;
		$token_bytes  = self::base58_decode( self::SOLANA_TOKEN_PROGRAM );
		$ata_bytes    = self::base58_decode( self::SOLANA_ATA_PROGRAM );
		if ( null !== $owner_bytes && null !== $mint_bytes && null !== $token_bytes && null !== $ata_bytes ) {
			$seeds = $owner_bytes . $token_bytes . $mint_bytes;
			for ( $bump = 255; $bump >= 0; $bump-- ) {
				$hash = hash( 'sha256', $seeds . chr( $bump ) . $ata_bytes . 'ProgramDerivedAddress', true );
				if ( ! self::ed25519_on_curve( $hash ) ) {
					$result = self::base58_encode( $hash );
					break;
				}
			}
		}
		if ( '' !== $result && count( $cache ) < 128 ) {
			$cache[ $key ] = $result;
		}
		return $result;
	}

	/**
	 * Whether a 32-byte compressed ed25519 point lies on the curve.
	 *
	 * x^2 = (y^2 - 1) / (d*y^2 + 1) must have a solution modulo
	 * p = 2^255 - 19; checked via Legendre symbols of numerator and
	 * denominator. Non-canonical y >= p is not a valid point.
	 *
	 * @param string $bytes Compressed point.
	 * @return bool
	 */
	private static function ed25519_on_curve( $bytes ) {
		$sign       = ( ord( $bytes[31] ) >> 7 ) & 1;
		$y_bytes    = $bytes;
		$y_bytes[31] = chr( ord( $y_bytes[31] ) & 0x7f );
		$y          = self::fe_from_bytes( $y_bytes );
		$p          = self::fe_prime();
		$ge         = true;
		for ( $i = 9; $i >= 0; $i-- ) {
			if ( $y[ $i ] !== $p[ $i ] ) {
				$ge = $y[ $i ] > $p[ $i ];
				break;
			}
		}
		if ( $ge ) {
			return false;
		}
		$one = self::fe_from_bytes( str_pad( "\x01", 32, "\x00" ) );
		$y2  = self::fe_mul( $y, $y );
		$u   = self::fe_sub( $y2, $one );
		// d = -121665/121666 mod p, little-endian bytes.
		$d = self::fe_from_bytes( hex2bin( 'a3785913ca4deb75abd841414d0a700098e879777940c78c73fe6f2bee6c0352' ) );
		$v = self::fe_add( self::fe_mul( $d, $y2 ), $one );
		if ( self::fe_is_zero( $u ) ) {
			return 0 === $sign;
		}
		// legendre(u) * legendre(v) === legendre(u * v): one
		// exponentiation instead of two. The u === 0 branch above is
		// kept (sign decides); v === 0 gives legendre(0) === 0, not
		// on curve, exactly as the two-symbol form did.
		return 1 === self::fe_legendre( self::fe_mul( $u, $v ) );
	}

	/**
	 * Field prime p = 2^255 - 19 as 26-bit limbs.
	 *
	 * @return int[]
	 */
	private static function fe_prime() {
		static $p = null;
		if ( null === $p ) {
			$p = self::fe_from_bytes( hex2bin( 'ed' . str_repeat( 'ff', 30 ) . '7f' ) );
		}
		return $p;
	}

	/**
	 * Little-endian bytes to 10 limbs of 26 bits.
	 *
	 * @param string $bytes 32 bytes.
	 * @return int[]
	 */
	private static function fe_from_bytes( $bytes ) {
		$limbs = array_fill( 0, 10, 0 );
		for ( $i = 0; $i < 32; $i++ ) {
			$bit   = $i * 8;
			$limb  = intdiv( $bit, 26 );
			$shift = $bit % 26;
			$value = ord( $bytes[ $i ] );
			$limbs[ $limb ] |= ( $value << $shift ) & 0x3ffffff;
			if ( $shift > 18 && $limb + 1 < 10 ) {
				$limbs[ $limb + 1 ] |= $value >> ( 26 - $shift );
			}
		}
		return self::fe_normalize( $limbs );
	}

	/**
	 * Carry-propagate limbs to 26 bits each.
	 *
	 * @param int[] $limbs Limbs (may exceed 26 bits, must fit PHP int).
	 * @return int[]
	 */
	private static function fe_normalize( $limbs ) {
		$count = count( $limbs );
		for ( $i = 0; $i < $count; $i++ ) {
			$carry = intdiv( $limbs[ $i ], 1 << 26 );
			if ( 0 !== $carry ) {
				$limbs[ $i ] -= $carry * ( 1 << 26 );
				if ( $i + 1 >= $count ) {
					$limbs[] = 0;
					$count++;
				}
				$limbs[ $i + 1 ] += $carry;
			}
		}
		while ( count( $limbs ) > 10 && 0 === end( $limbs ) ) {
			array_pop( $limbs );
		}
		return $limbs;
	}

	/**
	 * Reduce modulo p = 2^255 - 19 by folding bits >= 255 (2^255 = 19).
	 *
	 * @param int[] $limbs Non-negative limbs.
	 * @return int[] 10 limbs, value in [0, p).
	 */
	private static function fe_reduce( $limbs ) {
		$limbs = self::fe_normalize( $limbs );
		for ( $iter = 0; $iter < 4; $iter++ ) {
			$high    = array_fill( 0, 10, 0 );
			$has_high = false;
			for ( $k = 0; $k < 10; $k++ ) {
				$bit   = 255 + 26 * $k;
				$limb  = intdiv( $bit, 26 );
				$shift = $bit % 26;
				$value = 0;
				if ( isset( $limbs[ $limb ] ) ) {
					$value |= $limbs[ $limb ] >> $shift;
				}
				if ( $shift > 0 && isset( $limbs[ $limb + 1 ] ) ) {
					$value |= ( $limbs[ $limb + 1 ] << ( 26 - $shift ) ) & 0x3ffffff;
				}
				$high[ $k ] = $value & 0x3ffffff;
				if ( 0 !== $value ) {
					$has_high = true;
				}
			}
			if ( ! $has_high ) {
				break;
			}
			$low = $limbs;
			for ( $i = 10; $i < count( $low ); $i++ ) {
				$low[ $i ] = 0;
			}
			if ( isset( $low[9] ) ) {
				$low[9] &= ( 1 << 21 ) - 1; // Limb 9 covers bits 234..259; keep < 255.
			}
			for ( $k = 0; $k < 10; $k++ ) {
				if ( ! isset( $low[ $k ] ) ) {
					$low[ $k ] = 0;
				}
				$low[ $k ] += 19 * $high[ $k ];
			}
			$limbs = self::fe_normalize( $low );
		}
		$limbs = array_pad( array_slice( $limbs, 0, 10 ), 10, 0 );
		$p     = self::fe_prime();
		$ge    = true;
		for ( $i = 9; $i >= 0; $i-- ) {
			if ( $limbs[ $i ] !== $p[ $i ] ) {
				$ge = $limbs[ $i ] > $p[ $i ];
				break;
			}
		}
		if ( $ge ) {
			$borrow = 0;
			for ( $i = 0; $i < 10; $i++ ) {
				$value = $limbs[ $i ] - $p[ $i ] - $borrow;
				if ( $value < 0 ) {
					$value += 1 << 26;
					$borrow = 1;
				} else {
					$borrow = 0;
				}
				$limbs[ $i ] = $value;
			}
		}
		return $limbs;
	}

	/**
	 * Multiply two field elements.
	 *
	 * @param int[] $a First.
	 * @param int[] $b Second.
	 * @return int[]
	 */
	private static function fe_mul( $a, $b ) {
		$product = array_fill( 0, 20, 0 );
		for ( $i = 0; $i < 10; $i++ ) {
			if ( 0 === $a[ $i ] ) {
				continue;
			}
			for ( $j = 0; $j < 10; $j++ ) {
				// Each term < 2^52, ten terms < 2^56: fits signed 64-bit.
				$product[ $i + $j ] += $a[ $i ] * $b[ $j ];
			}
		}
		return self::fe_reduce( $product );
	}

	/**
	 * Add two field elements.
	 *
	 * @param int[] $a First.
	 * @param int[] $b Second.
	 * @return int[]
	 */
	private static function fe_add( $a, $b ) {
		$result = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$result[ $i ] = $a[ $i ] + $b[ $i ];
		}
		return self::fe_reduce( $result );
	}

	/**
	 * Subtract two field elements (a - b mod p).
	 *
	 * @param int[] $a Minuend.
	 * @param int[] $b Subtrahend.
	 * @return int[]
	 */
	private static function fe_sub( $a, $b ) {
		$p      = self::fe_prime();
		$result = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$result[ $i ] = $a[ $i ] + 2 * $p[ $i ] - $b[ $i ];
		}
		return self::fe_reduce( $result );
	}

	/**
	 * Raise a field element to a 32-byte little-endian exponent.
	 *
	 * @param int[]  $a        Base.
	 * @param string $exponent Exponent bytes.
	 * @return int[]
	 */
	private static function fe_pow( $a, $exponent ) {
		$result = self::fe_from_bytes( str_pad( "\x01", 32, "\x00" ) );
		for ( $i = 254; $i >= 0; $i-- ) {
			$result = self::fe_mul( $result, $result );
			if ( 1 === ( ( ord( $exponent[ intdiv( $i, 8 ) ] ) >> ( $i % 8 ) ) & 1 ) ) {
				$result = self::fe_mul( $result, $a );
			}
		}
		return $result;
	}

	/**
	 * Whether a field element is zero.
	 *
	 * @param int[] $a Element.
	 * @return bool
	 */
	private static function fe_is_zero( $a ) {
		foreach ( $a as $limb ) {
			if ( 0 !== $limb ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Legendre symbol: 0, 1 or -1.
	 *
	 * @param int[] $a Element.
	 * @return int
	 */
	private static function fe_legendre( $a ) {
		// Exponent (p - 1) / 2, little-endian.
		$result = self::fe_pow( $a, hex2bin( 'f6' . str_repeat( 'ff', 30 ) . '3f' ) );
		if ( self::fe_is_zero( $result ) ) {
			return 0;
		}
		$one = self::fe_from_bytes( str_pad( "\x01", 32, "\x00" ) );
		for ( $i = 0; $i < 10; $i++ ) {
			if ( $result[ $i ] !== $one[ $i ] ) {
				return -1;
			}
		}
		return 1;
	}

	/**
	 * Validate a TON address: user-friendly base64 or base64url (48
	 * chars, CRC16 checksum; both alphabets are valid friendly form
	 * and normalize to the same raw account) or raw "0:<64 hex>".
	 *
	 * Mainnet basechain only: testnet tag bytes (0x91/0xd1, i.e. the
	 * 0x80 flag set) and masterchain workchain -1 are rejected, as is
	 * the all-zero account. A testnet form of the same account would
	 * normalize to the mainnet account but bounce in customer wallets,
	 * and a masterchain address can never hold a jetton wallet.
	 *
	 * @param string $address Candidate address.
	 * @return bool
	 */
	public static function is_ton_address( $address ) {
		if ( ! is_string( $address ) ) {
			return false;
		}
		$address = trim( $address );
		if ( 1 === preg_match( '/^0:([0-9a-fA-F]{64})$/', $address, $matches ) ) {
			return str_repeat( '0', 64 ) !== strtolower( $matches[1] );
		}
		if ( 48 !== strlen( $address ) || 1 !== preg_match( '/^[A-Za-z0-9_+\/-]{48}$/', $address ) ) {
			return false;
		}
		$raw = base64_decode( strtr( $address, '-_', '+/' ), true );
		if ( false === $raw || 36 !== strlen( $raw ) ) {
			return false;
		}
		$tag = ord( $raw[0] );
		if ( 0x11 !== $tag && 0x51 !== $tag ) {
			return false; // Bounceable/non-bounceable mainnet only; 0x80 = testnet.
		}
		if ( 0 !== ord( $raw[1] ) ) {
			return false; // Basechain only; 0xff = masterchain.
		}
		if ( str_repeat( "\x00", 32 ) === substr( $raw, 2, 32 ) ) {
			return false; // Zero account.
		}
		$crc = self::crc16_xmodem( substr( $raw, 0, 34 ) );
		return hash_equals( pack( 'n', $crc ), substr( $raw, 34, 2 ) );
	}

	/**
	 * Normalize a TON address to raw "0:hex" for comparison.
	 *
	 * @param string $address TON address in any accepted form.
	 * @return string Raw form or empty string.
	 */
	public static function ton_address_to_raw( $address ) {
		if ( ! self::is_ton_address( $address ) ) {
			return '';
		}
		$address = trim( $address );
		if ( false !== strpos( $address, ':' ) ) {
			$parts = explode( ':', $address, 2 );
			return '0:' . strtolower( $parts[1] );
		}
		$raw = base64_decode( strtr( $address, '-_', '+/' ), true );
		return '0:' . bin2hex( substr( $raw, 2, 32 ) );
	}

	/**
	 * CRC16-XMODEM used by TON user-friendly addresses.
	 *
	 * @param string $data Bytes.
	 * @return int
	 */
	private static function crc16_xmodem( $data ) {
		$crc    = 0;
		$length = strlen( $data );
		for ( $i = 0; $i < $length; $i++ ) {
			$crc ^= ord( $data[ $i ] ) << 8;
			for ( $bit = 0; $bit < 8; $bit++ ) {
				$crc = ( $crc & 0x8000 ) ? ( ( $crc << 1 ) ^ 0x1021 ) : ( $crc << 1 );
				$crc &= 0xffff;
			}
		}
		return $crc;
	}

	/**
	 * Validate a transaction id for a network. Returns normalized txid or ''.
	 *
	 * Length is capped before any decoding (base58 is O(n^2)): a Solana
	 * signature is at most 88 chars, hashes are fixed-size.
	 *
	 * @param string $txid    Candidate txid.
	 * @param string $network Network id from USDTPay_Networks.
	 * @return string Normalized txid or empty string.
	 */
	public static function normalize_txid( $txid, $network ) {
		if ( ! is_string( $txid ) ) {
			return '';
		}
		$txid = trim( $txid );
		if ( strlen( $txid ) > 128 ) {
			return '';
		}
		if ( in_array( $network, array( 'bep20', 'ethereum', 'polygon', 'arbitrum', 'base' ), true ) ) {
			$txid = strtolower( $txid );
			return 1 === preg_match( '/^0x[0-9a-f]{64}$/', $txid ) ? $txid : '';
		}
		if ( 'trc20' === $network ) {
			$txid = preg_replace( '/^0x/', '', strtolower( $txid ) );
			return 1 === preg_match( '/^[0-9a-f]{64}$/', $txid ) ? $txid : '';
		}
		if ( 'solana' === $network ) {
			// Signature: base58 encoding of 64 bytes (case-sensitive).
			if ( strlen( $txid ) > 88 ) {
				return '';
			}
			$decoded = self::base58_decode( $txid );
			return null !== $decoded && 64 === strlen( $decoded ) ? $txid : '';
		}
		if ( 'ton' === $network ) {
			$hex = preg_replace( '/^0x/', '', strtolower( $txid ) );
			if ( 1 === preg_match( '/^[0-9a-f]{64}$/', $hex ) ) {
				return $hex;
			}
			// Base64/base64url hash form (44 chars with padding variants).
			if ( strlen( $txid ) > 48 ) {
				return '';
			}
			$raw = base64_decode( strtr( $txid, '-_', '+/' ), true );
			if ( false !== $raw && 32 === strlen( $raw ) ) {
				return bin2hex( $raw );
			}
			return '';
		}
		return '';
	}

	/**
	 * Convert a decimal amount string to base units string, exactly.
	 * Returns null for zero/negative, malformed, or excess precision.
	 *
	 * @param string $amount   Decimal string, e.g. "10.50".
	 * @param int    $decimals Token decimals.
	 * @return string|null Integer string in base units.
	 */
	public static function amount_to_base_units( $amount, $decimals ) {
		if ( ! is_string( $amount ) && ! is_numeric( $amount ) ) {
			return null;
		}
		$decimals = (int) $decimals;
		if ( $decimals < 0 || $decimals > 36 ) {
			return null;
		}
		$amount = trim( (string) $amount );
		if ( strlen( $amount ) > 80 || 1 !== preg_match( '/^(\d+)(?:\.(\d+))?$/', $amount, $m ) ) {
			return null;
		}
		$whole = ltrim( $m[1], '0' );
		$frac  = isset( $m[2] ) ? $m[2] : '';
		if ( strlen( $whole ) > 32 || strlen( $frac ) > 64 ) {
			return null;
		}
		if ( strlen( $frac ) > $decimals ) {
			// Excess precision is only acceptable if the extra digits are zeros.
			if ( '' !== trim( substr( $frac, $decimals ), '0' ) ) {
				return null;
			}
			$frac = substr( $frac, 0, $decimals );
		}
		$frac  = str_pad( $frac, $decimals, '0' );
		$units = ltrim( ( '' === $whole ? '0' : $whole ) . $frac, '0' );
		if ( '' === $units ) {
			return null; // Zero is not a payable amount.
		}
		return $units;
	}

	/**
	 * Convert a hex quantity (with or without 0x) to a decimal integer string.
	 *
	 * Capped at 64 hex digits (uint256): conversion cost grows
	 * super-quadratically with length, so an uncapped remote `data`
	 * field is a CPU DoS. Longer input returns null (fail closed).
	 *
	 * @param string $hex Hex string.
	 * @return string|null
	 */
	public static function hex_to_decimal_string( $hex ) {
		if ( ! is_string( $hex ) ) {
			return null;
		}
		$hex = strtolower( trim( $hex ) );
		$hex = preg_replace( '/^0x/', '', $hex );
		if ( '' === $hex || strlen( $hex ) > 64 || 1 !== preg_match( '/^[0-9a-f]+$/', $hex ) ) {
			return null;
		}
		$decimal = '0';
		$length  = strlen( $hex );
		for ( $i = 0; $i < $length; $i++ ) {
			$decimal = self::decimal_multiply_add( $decimal, 16, hexdec( $hex[ $i ] ) );
		}
		return $decimal;
	}

	/**
	 * Normalize a non-negative integer string for decimal arithmetic,
	 * or null when malformed. Digits only, so garbage can never become
	 * a plausible amount. Leading zeros are insignificant however many
	 * there are (a meta value padded with hundreds of zeros is still
	 * the same number, never a reset to '0'). A numeric value with
	 * more than 128 significant digits (uint256 is 78; a sum of capped
	 * logs stays well under 128) saturates to a 129-digit all-nines
	 * sentinel instead of becoming invalid: it compares above every
	 * real expected amount and further additions stay saturated, so
	 * corrupt/huge partials can never wrap a sum back to '0' or
	 * compare equal to a payable amount.
	 *
	 * @param mixed $value Candidate integer string (or int).
	 * @return string|null Canonical form without leading zeros, or the
	 *                     saturation sentinel for over-cap numerics.
	 */
	private static function decimal_normalize( $value ) {
		if ( is_int( $value ) ) {
			$value = (string) $value;
		}
		if ( ! is_string( $value ) || '' === $value || ! ctype_digit( $value ) ) {
			return null;
		}
		$value = ltrim( $value, '0' );
		if ( strlen( $value ) > 128 ) {
			return str_repeat( '9', 129 );
		}
		return '' === $value ? '0' : $value;
	}

	/**
	 * Add two non-negative integer strings. Malformed input
	 * saturates to the all-nines sentinel (never '0': a corrupt
	 * partial entry must not reset an accumulated total back to
	 * zero, and the sentinel compares above every payable amount
	 * without ever equalling one); an over-cap numeric operand or
	 * result saturates too (see decimal_normalize).
	 *
	 * @param string $a First integer string.
	 * @param string $b Second integer string.
	 * @return string
	 */
	public static function decimal_add( $a, $b ) {
		$a = self::decimal_normalize( $a );
		$b = self::decimal_normalize( $b );
		if ( null === $a || null === $b ) {
			return str_repeat( '9', 129 );
		}
		$i      = strlen( $a ) - 1;
		$j      = strlen( $b ) - 1;
		$carry  = 0;
		$digits = array();
		while ( $i >= 0 || $j >= 0 || $carry > 0 ) {
			$sum      = $carry + ( $i >= 0 ? (int) $a[ $i ] : 0 ) + ( $j >= 0 ? (int) $b[ $j ] : 0 );
			$digits[] = (string) ( $sum % 10 );
			$carry    = intdiv( $sum, 10 );
			$i--;
			$j--;
		}
		$result = implode( '', array_reverse( $digits ) );
		return strlen( $result ) > 128 ? str_repeat( '9', 129 ) : $result;
	}

	/**
	 * Subtract two non-negative integer strings; signed result ("-123",
	 * "0", "123"). Used for net in-minus-out transfer accounting.
	 * Malformed input saturates in the direction that cannot pose
	 * as a payable net (malformed minuend: +sentinel, malformed
	 * subtrahend: -sentinel, both malformed: '0'); over-cap
	 * numerics saturate via decimal_normalize.
	 *
	 * @param string $a Minuend.
	 * @param string $b Subtrahend.
	 * @return string
	 */
	public static function decimal_subtract_signed( $a, $b ) {
		$a = self::decimal_normalize( $a );
		$b = self::decimal_normalize( $b );
		if ( null === $a && null === $b ) {
			return '0';
		}
		if ( null === $a ) {
			return str_repeat( '9', 129 );
		}
		if ( null === $b ) {
			return '-' . str_repeat( '9', 129 );
		}
		$compare = self::decimal_compare( $a, $b );
		if ( 0 === $compare ) {
			return '0';
		}
		$negative = $compare < 0;
		$big      = $negative ? $b : $a;
		$small    = $negative ? $a : $b;
		$i        = strlen( $big ) - 1;
		$j        = strlen( $small ) - 1;
		$borrow   = 0;
		$digits   = array();
		while ( $i >= 0 ) {
			$digit    = (int) $big[ $i ] - $borrow - ( $j >= 0 ? (int) $small[ $j ] : 0 );
			$borrow   = $digit < 0 ? 1 : 0;
			$digit   += $borrow * 10;
			$digits[] = (string) $digit;
			$i--;
			$j--;
		}
		$result = ltrim( implode( '', array_reverse( $digits ) ), '0' );
		$result = '' === $result ? '0' : $result;
		return $negative && '0' !== $result ? '-' . $result : $result;
	}

	/**
	 * Compare two non-negative integer strings: -1, 0 or 1. A malformed
	 * operand compares ABOVE every valid value (and equal to another
	 * malformed one), like the saturation sentinel, so corrupt
	 * accumulated amounts never compare as small or payable; an
	 * over-cap numeric saturates above every real amount. Neither
	 * can compare equal to a real expected amount.
	 *
	 * @param string $a First integer string.
	 * @param string $b Second integer string.
	 * @return int
	 */
	public static function decimal_compare( $a, $b ) {
		$a = self::decimal_normalize( $a );
		$b = self::decimal_normalize( $b );
		if ( null === $a || null === $b ) {
			return null === $a && null === $b ? 0 : ( null === $a ? 1 : -1 );
		}
		if ( strlen( $a ) !== strlen( $b ) ) {
			return strlen( $a ) < strlen( $b ) ? -1 : 1;
		}
		return $a === $b ? 0 : ( strcmp( $a, $b ) < 0 ? -1 : 1 );
	}

	/**
	 * $decimal * $multiplier + $addend for small ints, exact string math.
	 *
	 * @param string $decimal    Integer string.
	 * @param int    $multiplier Small multiplier.
	 * @param int    $addend     Small addend.
	 * @return string
	 */
	private static function decimal_multiply_add( $decimal, $multiplier, $addend ) {
		$carry  = $addend;
		$digits = array();
		for ( $i = strlen( $decimal ) - 1; $i >= 0; $i-- ) {
			$value    = (int) $decimal[ $i ] * $multiplier + $carry;
			$digits[] = (string) ( $value % 10 );
			$carry    = intdiv( $value, 10 );
		}
		while ( $carry > 0 ) {
			$digits[] = (string) ( $carry % 10 );
			$carry    = intdiv( $carry, 10 );
		}
		$result = ltrim( implode( '', array_reverse( $digits ) ), '0' );
		return '' === $result ? '0' : $result;
	}
}
