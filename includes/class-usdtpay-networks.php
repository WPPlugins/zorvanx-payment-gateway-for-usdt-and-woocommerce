<?php
/**
 * Multi-network registry for Zorvanx Payment Gateway for USDT.
 *
 * Contract/mint addresses checked 2026-12-20 against Tether's supported
 * protocols list (native deployments) and the canonical bridged/USDT0
 * deployments for chains Tether does not issue on directly. Issuer status
 * is surfaced to merchants; every network is opt-in by entering an address.
 *
 * Finality policy per network (enforced by USDTPay_Verifier, the merchant
 * setting can only raise it, never lower it):
 * - min_confirmations: floor on (latest head - tx block), or the family
 *   equivalent. Ethereum 12, BSC 15, Polygon 64 are reorg-depth floors.
 *   TRON 19 is only an approximation: the real gate is a solidified
 *   receipt (19-of-27 SR), the floor just keeps the reported count sane.
 *   Solana/TON floor 1 because the gate is the commitment itself
 *   (finalized slot / indexed transfer age), not a block count.
 * - finality_tag: when set, eth_getBlockByNumber(tag) must also have
 *   reached the tx block before `ok`. Arbitrum/Base use `safe` (batch
 *   derived from L1; `latest` there is a single sequencer's soft
 *   promise and even 100 blocks can be seconds). Polygon uses
 *   `finalized` (Heimdall milestone). Ethereum/BSC have no tag gate:
 *   Ethereum `safe`/`finalized` lag ~an epoch or two (far beyond the
 *   12-block floor merchants expect), and BSC public endpoints do not
 *   reliably serve `finalized`, so gating on it could stall every BSC
 *   payment; the 15-block floor is the documented trade-off.
 *
 * Endpoint policy (checked 2026-12-20): keyless public endpoints only,
 * distinct operators per network so the >=2 quorum is operator-level.
 * LlamaRPC (525/no answer on every chain) and polygon-rpc.com (401,
 * keyless access retired 2026-07-31) were removed; dRPC public
 * endpoints and Tenderly's public Polygon gateway replaced them.
 * cloudflare-eth.com is a deprecated legacy gateway kept only as a
 * third Ethereum fallback. dRPC is an aggregator: it load-balances
 * across underlying node providers, so independence is at operator
 * level, not a guarantee about the final node. Public endpoints are
 * rate-limited per server IP and can die without notice; verification
 * fails closed when fewer than two agree.
 *
 * @package Zorvanx_Payment_Gateway_for_USDT
 */

defined( 'ABSPATH' ) || exit;

/**
 * Single source of truth for supported networks.
 */
class USDTPay_Networks {

	/**
	 * All networks keyed by id.
	 *
	 * family: evm|tron|solana|ton. address_type drives validation.
	 *
	 * @return array<string,array>
	 */
	public static function all() {
		return array(
			'trc20'    => array(
				'label'               => __( 'USDT on TRON (TRC-20)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'family'              => 'tron',
				'chain_id'            => null,
				'native'              => 'TRX',
				'contract'            => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
				'decimals'            => 6,
				'issuer'              => __( 'Tether native', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'address_type'        => 'tron',
				'min_confirmations'   => 19,
				'finality_tag'        => null,
				'rpcs'                => array( 'https://api.trongrid.io' ),
			),
			'bep20'    => array(
				'label'               => __( 'USDT on BNB Smart Chain (BEP-20)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'family'              => 'evm',
				'chain_id'            => 56,
				'native'              => 'BNB',
				'contract'            => '0x55d398326f99059ff775485246999027b3197955',
				'decimals'            => 18, // Verified on-chain; BSC USDT is NOT 6 decimals.
				'issuer'              => __( 'Binance-Peg (bridged, not issued by Tether)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'address_type'        => 'evm',
				'min_confirmations'   => 15,
				'finality_tag'        => null,
				'rpcs'                => array(
					'https://bsc-dataseed.binance.org/',
					'https://bsc-rpc.publicnode.com',
					'https://bsc.drpc.org',
				),
			),
			'ethereum' => array(
				'label'               => __( 'USDT on Ethereum (ERC-20)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'family'              => 'evm',
				'chain_id'            => 1,
				'native'              => 'ETH',
				'contract'            => '0xdac17f958d2ee523a2206206994597c13d831ec7',
				'decimals'            => 6,
				'issuer'              => __( 'Tether native', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'address_type'        => 'evm',
				'min_confirmations'   => 12,
				'finality_tag'        => null,
				'rpcs'                => array(
					'https://ethereum-rpc.publicnode.com',
					'https://eth.drpc.org',
					'https://cloudflare-eth.com',
				),
			),
			'polygon'  => array(
				'label'               => __( 'USDT on Polygon (PoS)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'family'              => 'evm',
				'chain_id'            => 137,
				'native'              => 'POL',
				'contract'            => '0xc2132d05d31c914a87c6611c10748aeb04b58e8f',
				'decimals'            => 6,
				'issuer'              => __( 'USDT0 (backed by USDT locked on Ethereum)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'address_type'        => 'evm',
				'min_confirmations'   => 64,
				'finality_tag'        => 'finalized',
				// Tag may lead the head read seconds earlier by this
				// many blocks on a fast chain before it is insane.
				'finality_tag_tolerance' => 32,
				'rpcs'                => array(
					'https://polygon-bor-rpc.publicnode.com',
					'https://polygon.drpc.org',
					'https://gateway.tenderly.co/public/polygon',
				),
			),
			'arbitrum' => array(
				'label'               => __( 'USDT on Arbitrum One', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'family'              => 'evm',
				'chain_id'            => 42161,
				'native'              => 'ETH',
				'contract'            => '0xfd086bc7cd5c481dcc9c85ebe478a1c0b69fcbb9',
				'decimals'            => 6,
				'issuer'              => __( 'USDT0 (backed by USDT locked on Ethereum)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'address_type'        => 'evm',
				'min_confirmations'   => 1,
				'finality_tag'        => 'safe',
				'finality_tag_tolerance' => 128, // ~0.25 s blocks.
				'rpcs'                => array(
					'https://arb1.arbitrum.io/rpc',
					'https://arbitrum-one-rpc.publicnode.com',
					'https://arbitrum.drpc.org',
				),
			),
			'base'     => array(
				'label'               => __( 'USDT on Base (bridged)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'family'              => 'evm',
				'chain_id'            => 8453,
				'native'              => 'ETH',
				'contract'            => '0xfde4c96c8593536e31f229ea8f37b2ada2699bb2',
				'decimals'            => 6,
				'issuer'              => __( 'Bridged via Base standard bridge (Tether does not issue on Base)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'address_type'        => 'evm',
				'min_confirmations'   => 1,
				'finality_tag'        => 'safe',
				'finality_tag_tolerance' => 32, // ~2 s blocks.
				'rpcs'                => array(
					'https://mainnet.base.org',
					'https://base-rpc.publicnode.com',
					'https://base.drpc.org',
				),
			),
			'solana'   => array(
				'label'               => __( 'USDT on Solana (SPL)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'family'              => 'solana',
				'chain_id'            => null,
				'native'              => 'SOL',
				'contract'            => 'Es9vMFrzaCERmJfrF4H2FYD4KCoNkY11McCe8BenwNYB',
				'decimals'            => 6,
				'issuer'              => __( 'Tether native', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'address_type'        => 'solana',
				'min_confirmations'   => 1,
				'finality_tag'        => null,
				'rpcs'                => array(
					'https://api.mainnet-beta.solana.com',
					'https://solana-rpc.publicnode.com',
				),
			),
			'ton'      => array(
				'label'               => __( 'USDT on TON (Jetton)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'family'              => 'ton',
				'chain_id'            => null,
				'native'              => 'TON',
				'contract'            => 'EQCxE6mUtQJKFnGfaROTKOt1lZbDiiX1kCixRv7Nw2Id_sDs',
				'decimals'            => 6,
				'issuer'              => __( 'Tether native', 'zorvanx-payment-gateway-for-usdt-and-woocommerce' ),
				'address_type'        => 'ton',
				// Age floor: confirmations are 1 + age/5s and TON has
				// no finality tag, so floor 3 keeps a fresh transfer
				// (age < ~10s) pending even when the merchant setting
				// is 1 (z2 / 03-H3).
				'min_confirmations'   => 3,
				'finality_tag'        => null,
				'rpcs'                => array( 'https://toncenter.com' ),
			),
		);
	}

	/**
	 * One network config or null.
	 *
	 * @param string $id Network id.
	 * @return array|null
	 */
	public static function get( $id ) {
		if ( ! is_string( $id ) ) {
			return null; // isset($all[array()]) is a TypeError on PHP 8.
		}
		$all = self::all();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * Validate a merchant address for a network.
	 *
	 * Format validation lives in USDTPay_Validator; this layer also
	 * rejects addresses that are well-formed but can never be a merchant
	 * wallet: the USDT contract/mint/master itself (pasting the token
	 * address from an explorer strands funds in a nested token account),
	 * a finite denylist of known program/sysvar/mint addresses, and the
	 * zero/system address (rejected in the validator). EVM contracts of
	 * every supported chain are rejected on every EVM network, not just
	 * its own. A token account (Solana ATA / TON jetton wallet) of some
	 * owner cannot be enumerated here; that needs an RPC check at save
	 * time, outside this pure registry.
	 *
	 * @param string $id      Network id.
	 * @param string $address Candidate address.
	 * @return bool
	 */
	public static function is_valid_address( $id, $address ) {
		$network = self::get( $id );
		if ( null === $network || ! is_string( $address ) ) {
			return false;
		}
		$address = trim( $address );
		switch ( $network['address_type'] ) {
			case 'evm':
				if ( ! USDTPay_Validator::is_evm_address( $address ) ) {
					return false;
				}
				$lower = strtolower( $address );
				// Burn address, precompiles / system contracts below
				// 0x1000 (0x01-0x0a core precompiles and the low L2
				// system ranges), and the USDC contracts of every
				// supported EVM chain (Circle native on Ethereum,
				// Base, Polygon PoS and Arbitrum; Binance-Peg on
				// BSC; checked against Circle's published list):
				// pasting any of these strands or misroutes funds.
				// Finite list of frequent paste errors, not a proof
				// of ownership; applied on every EVM network, like
				// the USDT contracts below. Chain-specific system
				// addresses are rejected ONLY on their own chain (the
				// same address can be a legitimate EOA elsewhere):
				// Polygon validator/state-receiver/native-token
				// system contracts 0x...1000/1001/1010 (Polygon docs /
				// heimdall-v2 chainmanager defaults), and the OP-Stack
				// predeploy namespace on Base (specs.optimism.io:
				// proxies at the first 2048 addresses of
				// 0x4200...0xxx, incl. WETH 0x4200...0006 and
				// L2StandardBridge 0x4200...0010).
				$forbidden = array(
					'0x000000000000000000000000000000000000dead',
					'0xa0b86991c6218b36c1d19d4a2e9eb0ce3606eb48', // USDC Ethereum.
					'0x833589fcd6edb6e08f4c7c32d4f71b54bda02913', // USDC Base.
					'0x3c499c542cef5e3811e1192ce70d8cc03d5c3359', // USDC Polygon PoS.
					'0xaf88d065e77c8cc2239327c5edb3a432268e5831', // USDC Arbitrum.
					'0x8ac76a51cc950d9822d68b83fe1ad97b32cd580d', // USDC BSC (Binance-Peg).
				);
				if ( 'polygon' === $id ) {
					$forbidden[] = '0x0000000000000000000000000000000000001000';
					$forbidden[] = '0x0000000000000000000000000000000000001001';
					$forbidden[] = '0x0000000000000000000000000000000000001010';
				}
				if ( in_array( $lower, $forbidden, true )
					|| str_repeat( '0', 37 ) === substr( $lower, 2, 37 ) ) {
					return false;
				}
				if ( 'base' === $id
					&& '4200000000000000000000000000000000000' === substr( $lower, 2, 37 )
					&& hexdec( substr( $lower, 39, 3 ) ) < 2048 ) {
					return false; // OP-Stack predeploy namespace (Base only).
				}
				foreach ( self::all() as $candidate ) {
					if ( 'evm' === $candidate['address_type']
						&& $lower === strtolower( $candidate['contract'] ) ) {
						return false;
					}
				}
				return true;
			case 'tron':
				// Accept base58check and the hex (41… / 0x41…) form;
				// comparisons go through the canonical base58 form, so
				// the USDT contract is rejected in either encoding.
				$canonical = USDTPay_Validator::tron_address_normalize( $address );
				// USDT contract and the legacy USDC contract, either encoding.
				return '' !== $canonical && $canonical !== $network['contract']
					&& 'TEkxiTehnzSmSe2XqrBj4w32RUN966rdz8' !== $canonical;
			case 'solana':
				if ( ! USDTPay_Validator::is_solana_address( $address ) ) {
					return false;
				}
				return ! in_array( $address, self::solana_forbidden_addresses(), true );
			case 'ton':
				if ( ! USDTPay_Validator::is_ton_address( $address ) ) {
					return false;
				}
				return USDTPay_Validator::ton_address_to_raw( $address )
					!== USDTPay_Validator::ton_address_to_raw( $network['contract'] );
		}
		return false;
	}


	/**
	 * Solana addresses that can never be a merchant wallet: mints,
	 * token/ATA/system/native programs, precompiles and sysvars.
	 *
	 * @return string[]
	 */
	private static function solana_forbidden_addresses() {
		return array(
				'Es9vMFrzaCERmJfrF4H2FYD4KCoNkY11McCe8BenwNYB', // USDT mint.
				'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v', // USDC mint.
				'So11111111111111111111111111111111111111112', // Wrapped SOL mint.
				// Incinerator: anything sent to its ATA is burned.
				// Denylisted here (not only in admin) so every surface
				// inherits it: classic/REST save, constant, DB,
				// snapshot, payment URI and the semantic check. It
				// also stays in solana_non_wallet_owner_ids(), so an
				// account owned by it verdicts unknown, never ok.
				'1nc1nerator111111111111111111111111111111111',
				USDTPay_Validator::SOLANA_TOKEN_PROGRAM,
				USDTPay_Validator::SOLANA_TOKEN_2022_PROGRAM,
				USDTPay_Validator::SOLANA_ATA_PROGRAM,
				USDTPay_Validator::SOLANA_SYSTEM_PROGRAM,
				// Native programs and precompiles (finite runtime list).
				'Vote111111111111111111111111111111111111111',
				'Stake11111111111111111111111111111111111111',
				'StakeConfig11111111111111111111111111111111',
				'Config1111111111111111111111111111111111111',
				'ComputeBudget111111111111111111111111111111',
				'AddressLookupTab1e1111111111111111111111111',
				'BPFLoader1111111111111111111111111111111111',
				'BPFLoader2111111111111111111111111111111111',
				'BPFLoaderUpgradeab1e11111111111111111111111',
				'MemoSq4gqABAXKb96qnH8TysNcWxMyWCqXgDLGmfcHr',
				'Memo1UhkJRfHyvLMcVucJwxXeuD728EqVDDwQDxFMNo',
				'Ed25519SigVerify111111111111111111111111111',
				'KeccakSecp256k11111111111111111111111111111',
				// Sysvars and their owner.
				'Sysvar1111111111111111111111111111111111111',
				'SysvarC1ock11111111111111111111111111111111',
				'SysvarRent111111111111111111111111111111111',
				'SysvarEpochSchedu1e111111111111111111111111',
				'SysvarFees111111111111111111111111111111111',
				'Sysvar1nstructions1111111111111111111111111',
				'SysvarRecentB1ockHashes11111111111111111111',
				'SysvarS1otHashes111111111111111111111111111',
				'SysvarS1otHistory11111111111111111111111111',
				'SysvarStakeHistory1111111111111111111111111',
				// Reserved builtin/sysvar ids (Solana SIMD reserved
				// account keys list): native loader, feature gate,
				// loader-v4, epoch-rewards / last-restart sysvars,
				// deprecated rewards sysvar, ZK token proof program.
				'NativeLoader1111111111111111111111111111111',
				'Feature111111111111111111111111111111111111',
				'LoaderV411111111111111111111111111111111111',
				'SysvarEpochRewards1111111111111111111111111',
				'SysvarLastRestartS1ot1111111111111111111111',
				'SysvarRewards111111111111111111111111111111',
				'ZkTokenProof1111111111111111111111111111111',
		);
	}

	/**
	 * Solana program ids that can never own a merchant wallet
	 * account. Contract for the gateway owner verdict: an account
	 * whose owner is in this list (stake/vote/config accounts,
	 * programdata owned by the upgradeable loader, sysvars, token
	 * accounts, ...) is not a wallet -- verdict unknown/reject,
	 * never ok; the same applies when `executable` is not strictly
	 * boolean false. Owner = System Program is the normal wallet;
	 * a non-native program owner (e.g. a multisig PDA) is not in
	 * this list and must not be rejected by it alone.
	 *
	 * @return string[]
	 */
	public static function solana_non_wallet_owner_ids() {
		$mints = array(
			'Es9vMFrzaCERmJfrF4H2FYD4KCoNkY11McCe8BenwNYB',
			'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v',
			'So11111111111111111111111111111111111111112',
			USDTPay_Validator::SOLANA_SYSTEM_PROGRAM,
		);
		return array_values( array_diff( self::solana_forbidden_addresses(), $mints ) );
	}

}
