<?php
/**
 * Uninstall: remove gateway settings, cron, rate-limit/reservation data
 * and options on every site of the current multisite network.
 *
 * The anti-replay ledger (usdtpay_txids) and the amount reservations
 * (usdtpay_amount_reservations) are deliberately KEPT by default:
 * dropping them would make every historical TXID reusable and reopen
 * unique-amount collisions if the plugin is reinstalled inside a live
 * payment window. Treat both as personal/accounting data retained for
 * anti-replay and reconciliation. Define
 * USDTPAY_DELETE_DATA_ON_UNINSTALL as true in wp-config.php to drop
 * them too. Scope: every non-deleted site (archived included) of the
 * current multisite network only; other networks of a multi-network
 * install are untouched and keep their data.
 * Order meta/notes are kept as accounting history.
 *
 * @package Zorvanx_Payment_Gateway_for_USDT
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Clean one site.
 */
function usdtpay_uninstall_site() {
	global $wpdb;

	$options = array(
		'woocommerce_usdtpay_settings',
		'usdtpay_db_version',
		'usdtpay_test_enabled_at',
		'usdtpay_addresses_backup',
		'usdtpay_schema_error',
		'usdtpay_migration_warning',
		'usdtpay_test_mint_audit',
		'usdtpay_test_token_transients',
		'usdtpay_addresses_backup_history',
		'usdtpay_settings_mail_failed',
		'usdtpay_settings_mail_failed_dismissed',
		'usdtpay_schema_last_check',
		'usdtpay_cron_collect_cursor',
		'usdtpay_reservation_backfill_cursor',
		'usdtpay_reservation_backfill_max_id',
		'usdtpay_reservation_backfill_last_scan',
		'usdtpay_solana_backfill_cycles',
		'usdtpay_solana_backfill_next_retry',
		'usdtpay_cron_last_run',
		'usdtpay_solana_backfill_pending',
		'usdtpay_solana_backfill_cursor',
		'usdtpay_solana_backfill_unresolved',
		'usdtpay_reservation_backfill_pending',
		'usdtpay_reservation_backfill_offset',
		'usdtpay_reservation_backfill_conflicts',
		'usdtpay_reservation_warning',
		'usdtpay_cron_last_completed',
		'usdtpay_cron_last_processed',
		'usdtpay_cron_zero_runs',
		'usdtpay_rate_fallback_window',
		'usdtpay_audit_log',
	);
	// Delete registered plaintext test-token transients BEFORE the
	// registry option itself is removed.
	$usdtpay_token_transients = get_option( 'usdtpay_test_token_transients', array() );
	if ( is_array( $usdtpay_token_transients ) ) {
		// The registry is a LIST of transient keys (values, not array
		// keys): iterate the values or delete_transient() receives
		// 0,1,2... and plaintext tokens survive in the object cache.
		foreach ( $usdtpay_token_transients as $usdtpay_transient_key ) {
			if ( is_string( $usdtpay_transient_key ) && '' !== $usdtpay_transient_key ) {
				delete_transient( $usdtpay_transient_key );
			}
		}
	}
	if ( defined( 'USDTPAY_DELETE_DATA_ON_UNINSTALL' ) && USDTPAY_DELETE_DATA_ON_UNINSTALL ) {
		delete_option( 'usdtpay_test_epoch' );
	} else {
		// Epoch tombstone retained by default (like the claim
		// ledger): bumped so a reinstall never re-arms old
		// test orders at epoch 0.
		update_option( 'usdtpay_test_epoch', (int) get_option( 'usdtpay_test_epoch', 0 ) + 1, false );
	}
	foreach ( $options as $option ) {
		delete_option( $option );
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $option, 'options' );
		}
	}
	wp_clear_scheduled_hook( 'usdtpay_cron' );
	delete_transient( 'usdtpay_schema_attempt' );

	foreach ( array( 'usdtpay_rate_limits', 'usdtpay_rate_limits_repair', 'usdtpay_rate_limits_old' ) as $suffix ) {
		$table = $wpdb->prefix . $suffix;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- uninstall cleanup of own table, name from $wpdb->prefix.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}
	// Per-process repair/old rate tables (suffixed names).
	foreach ( array( 'usdtpay_rate_limits_repair', 'usdtpay_rate_limits_old' ) as $suffix ) {
		$like = $wpdb->esc_like( $wpdb->prefix . $suffix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall cleanup of own tables.
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
		foreach ( (array) $tables as $orphan ) {
			if ( is_string( $orphan ) && preg_match( '/^[A-Za-z0-9_]+$/', $orphan ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- validated own table name.
				$wpdb->query( "DROP TABLE IF EXISTS {$orphan}" );
			}
		}
	}

	if ( defined( 'USDTPAY_DELETE_DATA_ON_UNINSTALL' ) && USDTPAY_DELETE_DATA_ON_UNINSTALL ) {
		foreach ( array( 'usdtpay_txids', 'usdtpay_amount_reservations' ) as $suffix ) {
			$usdtpay_table = $wpdb->prefix . $suffix;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- uninstall cleanup of own table, name from $wpdb->prefix.
			$wpdb->query( "DROP TABLE IF EXISTS {$usdtpay_table}" );
		}
	}

	// Transients and stale lock options with our prefixes: delete via API
	// for known keys (object-cache stores do not live in wp_options),
	// then sweep the options table for the rest.
	foreach ( array( 'usdtpay_schema_attempt', 'usdtpay_health', 'usdtpay_import_preview', 'usdtpay_cron_healthy', 'usdtpay_schema_backoff', 'usdtpay_multisite_wallet_shared' ) as $transient ) {
		delete_transient( $transient );
	}
	// User-suffixed transients (test tokens, mail failures, previews)
	// may live only in the object cache: flush the transient group.
	// If the flush is unsupported/fails, unknown suffixed keys survive
	// until their TTL (test tokens <= 10 minutes); known registry keys
	// were deleted above via the API.
	if ( function_exists( 'wp_cache_flush_group' ) ) {
		wp_cache_flush_group( 'transient' );
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall cleanup of own options.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_usdtpay_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_usdtpay_' ) . '%',
			$wpdb->esc_like( 'usdtpay_lock_' ) . '%'
		)
	);
	// Atomic rate-fallback counters.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall cleanup of own options.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( 'usdtpay_rate_fb_' ) . '%'
		)
	);
	if ( function_exists( 'wp_cache_flush_group' ) ) {
		wp_cache_flush_group( 'options' );
	}
}

if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_sites' ) ) {
	// Current network only, bounded pages, never deleted sites; archived
	// sites of this network are cleaned too.
	$usdtpay_offset = 0;
	do {
		$usdtpay_site_ids = get_sites(
			array(
				'number'     => 100,
				'offset'     => $usdtpay_offset,
				'fields'     => 'ids',
				'network_id' => function_exists( 'get_current_network_id' ) ? get_current_network_id() : 1,
				'deleted'    => 0,
			)
		);
		foreach ( (array) $usdtpay_site_ids as $usdtpay_site_id ) {
			switch_to_blog( (int) $usdtpay_site_id );
			try {
				usdtpay_uninstall_site();
			} finally {
				restore_current_blog();
			}
		}
		$usdtpay_offset += 100;
	} while ( is_array( $usdtpay_site_ids ) && 100 === count( $usdtpay_site_ids ) );
} else {
	usdtpay_uninstall_site();
}
